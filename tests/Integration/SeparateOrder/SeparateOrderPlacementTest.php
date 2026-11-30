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
 *
 * Every test checks that the customer's own context token still resolves to
 * the customer with the same payment and shipping method afterwards (Shopware
 * saves each separate order's context, which moves the customer's stored
 * context; see SeparateOrderContextFactory), and tearDown that no stored
 * context of the seed customer is left under another token. The guest cases
 * mark the seed customer as a guest for the test (restored in tearDown).
 */
class SeparateOrderPlacementTest extends IntegrationTestCase
{
    private const QUANTITY = 3;
    private const ABROAD_QUANTITY = 1;

    /** Highest order auto increment before the test placed anything. */
    private int $ordersBefore = 0;

    /** The seed customer's guest flag before asGuest(), restored in tearDown (null: not changed). */
    private ?int $guestBefore = null;

    protected function tearDown(): void
    {
        $failure = null;
        try {
            parent::tearDown();
        } catch (\Throwable $e) {
            $failure = $e;
        }

        $salesChannelId = getenv('MN_MULTI_DELIVERY_SALES_CHANNEL_ID');
        $customerId = getenv('MN_MULTI_DELIVERY_CUSTOMER_ID');
        if (\is_string($customerId) && $customerId !== '' && $this->guestBefore !== null) {
            try {
                static::service(Connection::class)->executeStatement(
                    'UPDATE customer SET guest = :guest WHERE id = UNHEX(:customer)',
                    ['guest' => $this->guestBefore, 'customer' => $customerId],
                );
                $this->guestBefore = null;
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }

        // The parent deleted the stored context of the test's own token. A stored context of the seed
        // customer under any other token (a separate order's) means the customer was logged out.
        if (\is_string($salesChannelId) && $salesChannelId !== '' && \is_string($customerId) && $customerId !== '') {
            try {
                $connection = static::service(Connection::class);
                $params = ['customer' => $customerId, 'channel' => $salesChannelId];
                $left = (int) $connection->fetchOne(
                    'SELECT COUNT(*) FROM sales_channel_api_context WHERE customer_id = UNHEX(:customer) AND sales_channel_id = UNHEX(:channel)',
                    $params,
                );
                if ($left > 0) {
                    // removed first, so a failure here leaves the shop clean
                    $connection->executeStatement(
                        'DELETE FROM sales_channel_api_context WHERE customer_id = UNHEX(:customer) AND sales_channel_id = UNHEX(:channel)',
                        $params,
                    );
                }
                static::assertSame(0, $left, 'no stored context of the customer is left under another token');
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function customerKinds(): iterable
    {
        yield 'customer' => [false];
        yield 'guest' => [true];
    }

    public function testDeliveriesToTwoCountriesBecomeOneOrderPerCountryWithItsTaxes(): void
    {
        $customerId = static::env('MN_MULTI_DELIVERY_CUSTOMER_ID');
        $context = $this->checkoutContext($customerId);
        $cart = $this->splitCart($context);
        $selection = $this->selection($context->getToken());
        $stored = $this->storedPayload($context->getToken());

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

        static::assertSame($selection, $this->selection($context->getToken()), 'the customer\'s token still resolves to the customer, same selection');
        static::assertSame($this->withoutAddresses($stored), $this->storedPayload($context->getToken()), 'the stored context, addresses reset as after any order');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('customerKinds')]
    public function testEverythingAbroadKeepsTheCustomerLoggedIn(bool $guest): void
    {
        $customerId = static::env('MN_MULTI_DELIVERY_CUSTOMER_ID');
        if ($guest) {
            $this->asGuest($customerId);
        }
        $context = $this->checkoutContext($customerId);
        // two deliveries (one delivery isn't split), both to the abroad address: nothing stays home
        $cart = $this->splitCart($context, [self::ABROAD_QUANTITY, self::QUANTITY - self::ABROAD_QUANTITY]);
        $selection = $this->selection($context->getToken());
        static::assertSame($guest, $selection['guest']);
        $stored = $this->storedPayload($context->getToken());

        $response = $this->route()->order($cart, $context, new RequestDataBag());

        $orders = $this->placedOrders();
        static::assertCount(2, $orders, 'two separate orders, no main order');
        $abroadIso = $this->abroadCountryIso();
        $quantities = [];
        foreach ($orders as $order) {
            $isos = [];
            foreach ($order->getDeliveries() ?? [] as $delivery) {
                $isos[] = $delivery->getShippingOrderAddress()?->getCountry()?->getIso();
            }
            static::assertSame([$abroadIso], array_values(array_unique($isos)), 'order ' . $order->getOrderNumber() . ' ships abroad');
            $quantities[] = $this->productQuantity($order);
        }
        sort($quantities);
        static::assertSame([self::ABROAD_QUANTITY, self::QUANTITY - self::ABROAD_QUANTITY], $quantities);
        static::assertContains($response->getOrder()->getId(), array_map(static fn (OrderEntity $order): string => $order->getId(), $orders), 'the response is a separate order');

        static::assertSame($selection, $this->selection($context->getToken()), 'the customer\'s token still resolves to the customer, same selection');
        static::assertSame($this->withoutAddresses($stored), $this->storedPayload($context->getToken()), 'the stored context, addresses reset as after any order');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('customerKinds')]
    public function testAFailingMainOrderCancelsThePlacedSeparateOrderAndItsPayment(bool $guest): void
    {
        $customerId = static::env('MN_MULTI_DELIVERY_CUSTOMER_ID');
        if ($guest) {
            $this->asGuest($customerId);
        }
        $context = $this->checkoutContext($customerId);
        $cart = $this->splitCart($context);
        $selection = $this->selection($context->getToken());
        static::assertSame($guest, $selection['guest']);
        $stored = $this->storedPayload($context->getToken());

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

        static::assertSame($selection, $this->selection($context->getToken()), 'the customer\'s token still resolves to the customer, same selection');
        static::assertSame($stored, $this->storedPayload($context->getToken()), 'the stored context is as before, its address included');
    }

    /**
     * What a Store API request with this token sees.
     *
     * @return array{customer: mixed, guest: mixed, paymentMethod: mixed, shippingMethod: mixed}
     */
    private function selection(string $token): array
    {
        $context = static::json($this->storeApi('GET', '/store-api/context', [], $token));
        $customer = \is_array($context['customer'] ?? null) ? $context['customer'] : [];
        $payment = \is_array($context['paymentMethod'] ?? null) ? $context['paymentMethod'] : [];
        $shipping = \is_array($context['shippingMethod'] ?? null) ? $context['shippingMethod'] : [];

        return [
            'customer' => $customer['id'] ?? null,
            'guest' => $customer['guest'] ?? null,
            'paymentMethod' => $payment['id'] ?? null,
            'shippingMethod' => $shipping['id'] ?? null,
        ];
    }

    /**
     * The stored context of the token as Shopware reads it (empty values and
     * its own "expired" flag left out), null when none is stored under it.
     *
     * @return array<string, mixed>|null
     */
    private function storedPayload(string $token): ?array
    {
        $payload = static::service(Connection::class)->fetchOne(
            'SELECT payload FROM sales_channel_api_context WHERE token = :token AND sales_channel_id = UNHEX(:channel)',
            ['token' => $token, 'channel' => static::salesChannelId()],
        );
        if (!\is_string($payload)) {
            return null;
        }
        $data = json_decode($payload, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);
        $data = array_filter($data, static fn ($value): bool => $value !== null && $value !== '');
        unset($data['expired']);
        ksort($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @param array<string, mixed>|null $stored
     *
     * @return array<string, mixed>
     */
    private function withoutAddresses(?array $stored): array
    {
        static::assertIsArray($stored, 'a stored context before placing');
        static::assertArrayHasKey(SalesChannelContextService::BILLING_ADDRESS_ID, $stored, 'the chosen billing address is stored before placing');
        unset($stored[SalesChannelContextService::BILLING_ADDRESS_ID], $stored[SalesChannelContextService::SHIPPING_ADDRESS_ID]);

        return $stored;
    }

    /**
     * Marks the seed customer as a guest for this test (restored in tearDown).
     */
    private function asGuest(string $customerId): void
    {
        $connection = static::service(Connection::class);
        $before = $connection->fetchOne('SELECT guest FROM customer WHERE id = UNHEX(:customer)', ['customer' => $customerId]);
        static::assertNotFalse($before, 'the seed customer exists');
        $this->guestBefore = (int) $before;
        $connection->executeStatement('UPDATE customer SET guest = 1 WHERE id = UNHEX(:customer)', ['customer' => $customerId]);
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
        $billingAddressId = static::service(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(default_billing_address_id)) FROM customer WHERE id = UNHEX(:customer)',
            ['customer' => $customerId],
        );
        static::assertIsString($billingAddressId);
        // a chosen address in the stored context: Shopware resets it after an order, a failed checkout keeps it
        static::json($this->storeApi('PATCH', '/store-api/context', ['paymentMethodId' => $paymentMethodId, 'billingAddressId' => $billingAddressId], $token));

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
     * The customer's cart: the seed product, of which each number in $abroad
     * is planned for a delivery of its own to the abroad address; the rest
     * stays in the main delivery.
     *
     * @param list<int> $abroad
     */
    private function splitCart(SalesChannelContext $context, array $abroad = [self::ABROAD_QUANTITY]): Cart
    {
        $productId = static::env('MN_MULTI_DELIVERY_PRODUCT_ID');
        $cartService = static::service(CartService::class);
        $cart = $cartService->getCart($context->getToken(), $context);
        $plan = new DeliveryPlan(true, 'manual');
        $assignments = [];
        foreach ($abroad as $quantity) {
            $group = $plan->addManualGroup();
            $plan->setGroupSettings($group, static::env('MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID'), null);
            $assignments[$group] = $quantity;
        }
        $plan->setAssignments($productId, $assignments);
        $cart->addExtension(DeliveryPlan::EXTENSION, $plan);

        $lineItem = new LineItem($productId, LineItem::PRODUCT_LINE_ITEM_TYPE, $productId, self::QUANTITY);
        $lineItem->setStackable(true);
        $lineItem->setRemovable(true);
        $cart = $cartService->add($cart, $lineItem, $context);

        static::assertFalse($cart->getErrors()->blockOrder(), 'cart can be ordered: ' . json_encode($cart->getErrors()->getElements()));
        $home = array_sum($abroad) < self::QUANTITY ? 1 : 0;
        static::assertCount(\count($abroad) + $home, $cart->getDeliveries(), 'one delivery per planned group');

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
