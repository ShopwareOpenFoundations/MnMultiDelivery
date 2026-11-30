<?php declare(strict_types=1);

namespace Mn\MultiDelivery\Tests\Integration\SeparateOrder;

use Doctrine\DBAL\Connection;
use Mn\MultiDelivery\Cart\DeliveryPlan;
use Mn\MultiDelivery\Event\SeparateOrdersPlacedEvent;
use Mn\MultiDelivery\SeparateOrder\SeparateOrderCartOrderRoute;
use Mn\MultiDelivery\Tests\Integration\IntegrationTestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Order\CartConvertedEvent;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Places real separate orders (countryMode = separateOrders) through the
 * container's CartOrderRoute, i.e. the plugin's decorator in front of
 * Shopware's route: the seed customer orders the seed product with one item
 * going to the seeded abroad address. Taxes come from the seed's own tax
 * "MD CI standard" (home rate, a different rate for the abroad country), so
 * nothing depends on the shop's tax setup. Every order the tests place is
 * deleted in tearDown (cleanUpOrdersOf()). Order mails and flows are the
 * shop's own (Shopware's order route runs them for every order); Shopware's
 * flow executor logs a failing flow, a mail included, instead of throwing
 * (6.7.14.0 and 6.7.16.0).
 *
 * The failure test makes the main order fail in a CartConvertedEvent
 * listener, recognised by the customer's context token: the main cart itself
 * has a throwaway token, and each separate order has a context of its own.
 * The main order is therefore never written.
 */
class SeparateOrderPlacementTest extends IntegrationTestCase
{
    private const QUANTITY = 3;
    private const ABROAD_QUANTITY = 1;

    /** Highest order auto increment before the test placed anything. */
    private int $ordersBefore = 0;

    protected function tearDown(): void
    {
        $failure = null;
        try {
            parent::tearDown();
        } catch (\Throwable $e) {
            $failure = $e;
        }

        // Shopware's CartOrderEventSubscriber saves the context of every placed order. A separate
        // order's context carries the customer, and the persister keeps one row per customer and
        // sales channel, so the customer's row moves to the separate order's (never used) token.
        // The main order moves it back; after a failure it stays there, out of the helpers' reach.
        $salesChannelId = getenv('MN_MULTI_DELIVERY_SALES_CHANNEL_ID');
        $customerId = getenv('MN_MULTI_DELIVERY_CUSTOMER_ID');
        if (\is_string($salesChannelId) && $salesChannelId !== '' && \is_string($customerId) && $customerId !== '') {
            try {
                static::service(Connection::class)->executeStatement(
                    'DELETE FROM sales_channel_api_context WHERE customer_id = UNHEX(:customer) AND sales_channel_id = UNHEX(:channel)',
                    ['customer' => $customerId, 'channel' => $salesChannelId],
                );
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    public function testDeliveriesToTwoCountriesBecomeOneOrderPerCountryWithItsTaxes(): void
    {
        $customerId = static::env('MN_MULTI_DELIVERY_CUSTOMER_ID');
        $context = $this->checkoutContext($customerId);
        $cart = $this->splitCart($context);

        $events = [];
        $listener = static function (SeparateOrdersPlacedEvent $event) use (&$events): void {
            $events[] = $event;
        };
        $dispatcher = static::dispatcher();
        $dispatcher->addListener(SeparateOrdersPlacedEvent::class, $listener);
        try {
            $response = $this->route()->order($cart, $context, new RequestDataBag());
        } finally {
            $dispatcher->removeListener(SeparateOrdersPlacedEvent::class, $listener);
        }

        $orders = $this->placedOrders();
        static::assertCount(2, $orders, 'one order per country');
        [$homeIso, $abroadIso] = [$this->homeCountryIso(), $this->abroadCountryIso()];
        $main = $this->orderShippingTo($orders, $homeIso);
        $separate = $this->orderShippingTo($orders, $abroadIso);

        static::assertSame($main->getId(), $response->getOrder()->getId(), 'the response is the main order');
        static::assertSame(self::QUANTITY - self::ABROAD_QUANTITY, $this->productQuantity($main));
        static::assertSame(self::ABROAD_QUANTITY, $this->productQuantity($separate));

        [$homeRate, $abroadRate] = $this->seededRates();
        static::assertNotEquals($homeRate, $abroadRate, 'the seed gives the abroad country its own rate');
        static::assertSame([$homeRate], $this->productTaxRates($main), 'main order: home tax rate');
        static::assertSame([$abroadRate], $this->productTaxRates($separate), 'separate order: the abroad tax rule');
        static::assertContains($homeRate, $this->orderTaxRates($main));
        static::assertContains($abroadRate, $this->orderTaxRates($separate));

        $expected = [$main->getId(), $separate->getId()];
        sort($expected);
        $groups = [];
        foreach ([$main, $separate] as $order) {
            $link = $order->getCustomFields()[SeparateOrderCartOrderRoute::CUSTOM_FIELD] ?? null;
            static::assertIsArray($link, 'order ' . $order->getOrderNumber() . ' carries the link');
            static::assertIsArray($link['orders'] ?? null);
            $linked = array_column($link['orders'], 'id');
            sort($linked);
            static::assertSame($expected, $linked, 'order ' . $order->getOrderNumber() . ' lists both orders');
            $groups[] = $link['group'] ?? null;
        }
        static::assertCount(1, array_unique($groups), 'one link group');

        static::assertCount(1, $events, 'SeparateOrdersPlacedEvent once');
        $eventOrders = array_map(static fn (OrderEntity $order): string => $order->getId(), $events[0]->getOrders());
        static::assertSame([$separate->getId(), $main->getId()], $eventOrders, 'the main order last');
    }

    public function testAFailingMainOrderCancelsThePlacedSeparateOrderAndItsPayment(): void
    {
        $customerId = static::env('MN_MULTI_DELIVERY_CUSTOMER_ID');
        $context = $this->checkoutContext($customerId);
        $cart = $this->splitCart($context);

        $failure = new \RuntimeException('Multi Delivery test: the main order fails');
        $listener = static function (CartConvertedEvent $event) use ($context, $failure): void {
            if ($event->getSalesChannelContext()->getToken() === $context->getToken()) {
                throw $failure;
            }
        };
        $dispatcher = static::dispatcher();
        $dispatcher->addListener(CartConvertedEvent::class, $listener);
        try {
            $this->route()->order($cart, $context, new RequestDataBag());
            static::fail('The route rethrows the failure of the main order.');
        } catch (\RuntimeException $e) {
            static::assertSame($failure, $e, $e::class . ': ' . $e->getMessage());
        } finally {
            $dispatcher->removeListener(CartConvertedEvent::class, $listener);
        }

        $orders = $this->placedOrders();
        static::assertCount(1, $orders, 'only the separate order exists, no main order');
        $separate = $this->orderShippingTo($orders, $this->abroadCountryIso());
        static::assertSame('cancelled', $separate->getStateMachineState()?->getTechnicalName(), 'separate order cancelled');
        $transactions = $separate->getTransactions();
        static::assertNotNull($transactions);
        static::assertGreaterThan(0, $transactions->count());
        foreach ($transactions as $transaction) {
            static::assertSame('cancelled', $transaction->getStateMachineState()?->getTechnicalName(), 'its payment cancelled');
        }
    }

    /**
     * A logged-in context of the seed customer with the seed's offline payment
     * method, and the settings separate orders need (nothing from the shop).
     */
    private function checkoutContext(string $customerId): SalesChannelContext
    {
        $paymentMethodId = static::env('MN_MULTI_DELIVERY_PAYMENT_METHOD_ID');
        static::env('MN_MULTI_DELIVERY_PRODUCT_ID');
        static::env('MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID');

        $handler = static::service(Connection::class)->fetchOne(
            'SELECT handler_identifier FROM payment_method WHERE id = UNHEX(:id)',
            ['id' => $paymentMethodId],
        );
        static::assertIsString($handler);
        foreach ([
            'enabled' => true,
            'countryMode' => 'separateOrders',
            'separateOrderPaymentHandlers' => $handler,
            'blockedPaymentHandlers' => '',
            'strategies' => [],
            'defaultStrategy' => 'manual',
            'autoSplit' => false,
            'extraDeliveryCosts' => 'each',
        ] as $key => $value) {
            $this->setSetting($key, $value);
        }

        $this->ordersBefore = (int) static::service(Connection::class)->fetchOne('SELECT COALESCE(MAX(auto_increment), 0) FROM `order`');
        $this->cleanUpOrdersOf($customerId);
        $token = $this->loggedInToken($customerId);
        static::json($this->storeApi('PATCH', '/store-api/context', ['paymentMethodId' => $paymentMethodId], $token));

        // the context as a request with this token sees it (the persisted options of the token)
        $context = static::service(SalesChannelContextFactory::class)->create($token, static::salesChannelId(), [
            SalesChannelContextService::CUSTOMER_ID => $customerId,
            SalesChannelContextService::PAYMENT_METHOD_ID => $paymentMethodId,
        ]);
        static::assertSame($customerId, $context->getCustomer()?->getId());
        static::assertSame($paymentMethodId, $context->getPaymentMethod()->getId());

        return $context;
    }

    /**
     * The customer's cart: the seed product, one item of it planned for a
     * second delivery to the abroad address.
     */
    private function splitCart(SalesChannelContext $context): Cart
    {
        $productId = static::env('MN_MULTI_DELIVERY_PRODUCT_ID');
        $cartService = static::service(CartService::class);
        $cart = $cartService->getCart($context->getToken(), $context);
        $plan = new DeliveryPlan(true, 'manual');
        $group = $plan->addManualGroup();
        $plan->setGroupSettings($group, static::env('MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID'), null);
        $plan->setAssignments($productId, [$group => self::ABROAD_QUANTITY]);
        $cart->addExtension(DeliveryPlan::EXTENSION, $plan);

        $lineItem = new LineItem($productId, LineItem::PRODUCT_LINE_ITEM_TYPE, $productId, self::QUANTITY);
        $lineItem->setStackable(true);
        $lineItem->setRemovable(true);
        $cart = $cartService->add($cart, $lineItem, $context);

        static::assertFalse($cart->getErrors()->blockOrder(), 'cart can be ordered: ' . json_encode($cart->getErrors()->getElements()));
        static::assertCount(2, $cart->getDeliveries(), 'the plan splits the cart into two deliveries');

        return $cart;
    }

    private function route(): AbstractCartOrderRoute
    {
        $route = static::container()->get(CartOrderRoute::class);
        \assert($route instanceof AbstractCartOrderRoute);

        // the plugin's decorator is somewhere in the chain (other plugins may decorate too)
        for ($inner = $route; !$inner instanceof SeparateOrderCartOrderRoute; $inner = $inner->getDecorated()) {
            static::assertNotInstanceOf(CartOrderRoute::class, $inner, 'the plugin decorates CartOrderRoute');
        }

        return $route;
    }

    /**
     * Orders of the seed customer placed by this test, with what the assertions need.
     *
     * @return list<OrderEntity>
     */
    private function placedOrders(): array
    {
        $ids = static::service(Connection::class)->fetchFirstColumn(
            'SELECT LOWER(HEX(o.id)) FROM `order` o
             INNER JOIN order_customer oc ON oc.order_id = o.id AND oc.order_version_id = o.version_id
             WHERE o.version_id = UNHEX(:live) AND oc.customer_id = UNHEX(:customer) AND o.auto_increment > :after',
            [
                'live' => Defaults::LIVE_VERSION,
                'customer' => static::env('MN_MULTI_DELIVERY_CUSTOMER_ID'),
                'after' => $this->ordersBefore,
            ],
        );
        if ($ids === []) {
            return [];
        }
        $criteria = new Criteria(array_values(array_map('strval', $ids)));
        $criteria->addAssociations(['deliveries.shippingOrderAddress.country', 'lineItems', 'stateMachineState', 'transactions.stateMachineState']);
        $repository = static::container()->get('order.repository');
        \assert($repository instanceof EntityRepository);
        $orders = $repository->search($criteria, Context::createDefaultContext())->getEntities();
        \assert($orders instanceof OrderCollection);

        return array_values($orders->getElements());
    }

    /**
     * @param list<OrderEntity> $orders
     */
    private function orderShippingTo(array $orders, string $iso): OrderEntity
    {
        $matching = array_values(array_filter($orders, static function (OrderEntity $order) use ($iso): bool {
            $isos = [];
            foreach ($order->getDeliveries() ?? [] as $delivery) {
                $isos[] = $delivery->getShippingOrderAddress()?->getCountry()?->getIso();
            }

            return array_unique($isos) === [$iso];
        }));
        static::assertCount(1, $matching, 'one order ships to ' . $iso);

        return $matching[0];
    }

    private function productQuantity(OrderEntity $order): int
    {
        $quantity = 0;
        foreach ($order->getLineItems() ?? [] as $lineItem) {
            if ($lineItem->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE) {
                $quantity += $lineItem->getQuantity();
            }
        }

        return $quantity;
    }

    /**
     * Tax rates of the order's product line items (their tax rules and calculated taxes).
     *
     * @return list<float>
     */
    private function productTaxRates(OrderEntity $order): array
    {
        $rates = [];
        foreach ($order->getLineItems() ?? [] as $lineItem) {
            if ($lineItem->getType() !== LineItem::PRODUCT_LINE_ITEM_TYPE) {
                continue;
            }
            foreach ($lineItem->getPrice()?->getTaxRules() ?? [] as $rule) {
                $rates[] = $rule->getTaxRate();
            }
            foreach ($lineItem->getPrice()?->getCalculatedTaxes() ?? [] as $tax) {
                $rates[] = $tax->getTaxRate();
            }
        }

        return array_values(array_unique($rates, \SORT_REGULAR));
    }

    /**
     * @return list<float>
     */
    private function orderTaxRates(OrderEntity $order): array
    {
        $rates = [];
        foreach ($order->getPrice()->getCalculatedTaxes() as $tax) {
            $rates[] = $tax->getTaxRate();
        }

        return $rates;
    }

    /**
     * Home rate of the seed product's tax and the rate of its rule for the abroad address's country.
     *
     * @return array{float, float}
     */
    private function seededRates(): array
    {
        $connection = static::service(Connection::class);
        $home = $connection->fetchOne(
            'SELECT t.tax_rate FROM product p INNER JOIN tax t ON t.id = p.tax_id WHERE p.id = UNHEX(:product) AND p.version_id = UNHEX(:live)',
            ['product' => static::env('MN_MULTI_DELIVERY_PRODUCT_ID'), 'live' => Defaults::LIVE_VERSION],
        );
        $abroad = $connection->fetchOne(
            'SELECT tr.tax_rate FROM product p
             INNER JOIN tax_rule tr ON tr.tax_id = p.tax_id
             INNER JOIN customer_address a ON a.country_id = tr.country_id
             WHERE p.id = UNHEX(:product) AND p.version_id = UNHEX(:live) AND a.id = UNHEX(:address)',
            ['product' => static::env('MN_MULTI_DELIVERY_PRODUCT_ID'), 'live' => Defaults::LIVE_VERSION, 'address' => static::env('MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID')],
        );
        static::assertNotFalse($home, 'the seed product has a tax');
        static::assertNotFalse($abroad, 'the seed tax has a rule for the abroad country');

        return [(float) $home, (float) $abroad];
    }

    private function homeCountryIso(): string
    {
        $iso = static::service(Connection::class)->fetchOne(
            'SELECT c.iso FROM sales_channel sc INNER JOIN country c ON c.id = sc.country_id WHERE sc.id = UNHEX(:id)',
            ['id' => static::salesChannelId()],
        );
        static::assertIsString($iso);

        return $iso;
    }

    private function abroadCountryIso(): string
    {
        $iso = static::service(Connection::class)->fetchOne(
            'SELECT c.iso FROM customer_address a INNER JOIN country c ON c.id = a.country_id WHERE a.id = UNHEX(:id)',
            ['id' => static::env('MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID')],
        );
        static::assertIsString($iso);

        return $iso;
    }
}
