<?php declare(strict_types=1);

namespace Mn\MultiDelivery\Tests\Integration;

use Doctrine\DBAL\Connection;
use Mn\MultiDelivery\Cart\DeliveryGroupInfo;
use Mn\MultiDelivery\Service\DeliverySeparation;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Delivery separation (DeliverySeparationInterface) in a real shop, through
 * the example plugin's ShipSeparatelyPolicy: products with the custom field
 * "example_ship_separately" never share a delivery with other products. Needs
 * the example plugin installed and active (CI installs it); the test creates
 * its own three products (one shipped separately) and deletes them in
 * tearDown, after the orders.
 */
class DeliverySeparationTest extends IntegrationTestCase
{
    private const PATH = '/store-api/checkout/multi-delivery';

    private string $separate = '';

    private string $regular = '';

    private string $other = '';

    protected function setUp(): void
    {
        parent::setUp();
        $active = static::service(Connection::class)->fetchOne("SELECT active FROM plugin WHERE name = 'MnMultiDeliveryExample'");
        if ((int) $active !== 1) {
            static::markTestSkipped('Install and activate examples/MnMultiDeliveryExample to run this test.');
        }
        foreach ([
            'enabled' => true,
            'countryMode' => 'allSeparate',
            'separateOrderPaymentHandlers' => $this->paymentHandler(),
            'blockedPaymentHandlers' => '',
            'strategies' => [],
            'defaultStrategy' => 'manual',
            'autoSplit' => true,
            'extraDeliveryCosts' => 'each',
        ] as $key => $value) {
            $this->setSetting($key, $value);
        }
        $this->regular = $this->createProduct(false);
        $this->other = $this->createProduct(false);
        $this->separate = $this->createProduct(true);
    }

    protected function tearDown(): void
    {
        $failure = null;
        try {
            parent::tearDown();
        } catch (\Throwable $e) {
            $failure = $e;
        }
        try {
            $ids = array_values(array_filter([$this->separate, $this->regular, $this->other]));
            if ($ids !== []) {
                $products = static::container()->get('product.repository');
                \assert($products instanceof EntityRepository);
                $products->delete(array_map(static fn (string $id): array => ['id' => $id], $ids), Context::createDefaultContext());
            }
            $customerId = getenv('MN_MULTI_DELIVERY_CUSTOMER_ID');
            if (\is_string($customerId) && $customerId !== '') {
                // contexts the separate orders of the checkout test left (the placement test checks they don't)
                static::service(Connection::class)->executeStatement(
                    'DELETE FROM sales_channel_api_context WHERE customer_id = UNHEX(:customer) AND sales_channel_id = UNHEX(:channel)',
                    ['customer' => $customerId, 'channel' => static::salesChannelId()],
                );
            }
        } catch (\Throwable $e) {
            $failure ??= $e;
        }
        $this->separate = $this->regular = $this->other = '';
        if ($failure !== null) {
            throw $failure;
        }
    }

    public function testASeparatelyShippedProductBecomesItsOwnDeliveryAndOrder(): void
    {
        $customerId = static::env('MN_MULTI_DELIVERY_CUSTOMER_ID');
        $context = $this->checkoutContext($customerId);
        $cartService = static::service(CartService::class);
        $cart = $cartService->getCart($context->getToken(), $context);
        foreach ([$this->regular => 1, $this->other => 2, $this->separate => 1] as $id => $quantity) {
            $cart = $cartService->add($cart, $this->lineItem($id, $quantity), $context);
        }

        static::assertSame([
            'main' => [$this->regular => 1, $this->other => 2],
            DeliverySeparation::derivedId('main', 'separate') => [$this->separate => 1],
        ], $this->layout($cart), 'split without the customer touching the planner');
        static::assertFalse($cart->getErrors()->blockOrder(), (string) json_encode($cart->getErrors()->getElements()));

        $this->route()->order($cart, $context, new RequestDataBag());

        $orders = $this->placedOrders($customerId);
        usort($orders, static fn (array $a, array $b): int => \count($b) <=> \count($a));
        $expected = [$this->regular => 1, $this->other => 2];
        ksort($expected);
        static::assertSame([$expected, [$this->separate => 1]], $orders, 'one order per delivery');
    }

    public function testWithAutoSplitOffAndThePlanOffNothingIsSplit(): void
    {
        $this->setSetting('autoSplit', false);
        $token = $this->loggedInToken(static::env('MN_MULTI_DELIVERY_CUSTOMER_ID'));

        $cart = $this->addProducts($token);

        static::assertCount(1, $cart['deliveries']);
        static::assertSame([], $cart['errors'], 'no error added');
        static::assertFalse($this->state($token)['splitRequired']);
    }

    public function testTheCustomerCantSwitchTheSplitOff(): void
    {
        $token = $this->loggedInToken(static::env('MN_MULTI_DELIVERY_CUSTOMER_ID'));
        static::assertCount(2, $this->addProducts($token)['deliveries']);

        $cart = static::json($this->storeApi('POST', self::PATH . '/toggle', ['enabled' => false], $token));

        static::assertCount(2, $cart['deliveries'], 'still split');
        $state = $this->state($token);
        static::assertTrue($state['plan']['enabled']);
        static::assertTrue($state['splitRequired']);
    }

    public function testAMoveAcrossKeysLeavesThePlanUnchanged(): void
    {
        $token = $this->loggedInToken(static::env('MN_MULTI_DELIVERY_CUSTOMER_ID'));
        $this->addProducts($token);
        static::json($this->storeApi('POST', self::PATH . '/add-group', [], $token));
        static::json($this->storeApi('POST', self::PATH . '/move', ['lineItemId' => $this->regular, 'fromGroupId' => 'main', 'toGroupId' => 'delivery-2'], $token));
        $before = $this->state($token);
        static::assertSame([$this->regular => ['delivery-2' => 1]], $before['plan']['assignments'], 'an empty added delivery accepts');
        static::assertSame(['main'], $before['moveTargetsByItem'][$this->separate], 'not into the delivery of the other products');

        $cart = static::json($this->storeApi('POST', self::PATH . '/move', [
            'lineItemId' => $this->separate,
            'fromGroupId' => DeliverySeparation::derivedId('main', 'separate'),
            'toGroupId' => 'delivery-2',
        ], $token));

        static::assertSame($before['plan'], $this->state($token)['plan']);
        static::assertSame([], $cart['errors']);
    }

    public function testWithMultiDeliverySwitchedOffNothingIsSplit(): void
    {
        $this->setSetting('enabled', false);
        $token = $this->loggedInToken(static::env('MN_MULTI_DELIVERY_CUSTOMER_ID'));

        $cart = $this->addProducts($token);

        static::assertCount(1, $cart['deliveries']);
        static::assertSame([], $cart['errors'], 'no error added');
    }

    /**
     * Adds one regular and one separately shipped product through the Store API.
     *
     * @return array<string, mixed> the cart
     */
    private function addProducts(string $token): array
    {
        return static::json($this->storeApi('POST', '/store-api/checkout/cart/line-item', ['items' => [
            ['id' => $this->regular, 'referencedId' => $this->regular, 'type' => 'product', 'quantity' => 1],
            ['id' => $this->separate, 'referencedId' => $this->separate, 'type' => 'product', 'quantity' => 1],
        ]], $token));
    }

    /**
     * @return array<string, mixed>
     */
    private function state(string $token): array
    {
        return static::json($this->storeApi('GET', self::PATH, [], $token));
    }

    /**
     * A product of the sales channel with plenty of stock and the seed product's tax and price.
     */
    private function createProduct(bool $shipSeparately): string
    {
        $seed = static::service(Connection::class)->fetchAssociative(
            'SELECT LOWER(HEX(tax_id)) tax_id, price FROM product WHERE id = UNHEX(:id) AND version_id = UNHEX(:live)',
            ['id' => static::env('MN_MULTI_DELIVERY_PRODUCT_ID'), 'live' => Defaults::LIVE_VERSION],
        );
        static::assertIsArray($seed, 'the seed product exists: run tests/ci/seed.php');
        $id = Uuid::randomHex();
        $products = static::container()->get('product.repository');
        \assert($products instanceof EntityRepository);
        $products->create([[
            'id' => $id,
            'productNumber' => 'MD-CI-SEP-' . $id,
            'name' => 'MD CI separation ' . ($shipSeparately ? 'separate' : 'regular'),
            'stock' => 50,
            'active' => true,
            'taxId' => $seed['tax_id'],
            'price' => array_values(json_decode((string) $seed['price'], true, 512, \JSON_THROW_ON_ERROR)),
            'visibilities' => [['salesChannelId' => static::salesChannelId(), 'visibility' => 30]],
            'customFields' => $shipSeparately ? ['example_ship_separately' => true] : [],
        ]], Context::createDefaultContext());

        return $id;
    }

    private function lineItem(string $productId, int $quantity): LineItem
    {
        $lineItem = new LineItem($productId, LineItem::PRODUCT_LINE_ITEM_TYPE, $productId, $quantity);
        $lineItem->setStackable(true);
        $lineItem->setRemovable(true);

        return $lineItem;
    }

    private function paymentHandler(): string
    {
        $handler = static::service(Connection::class)->fetchOne(
            'SELECT handler_identifier FROM payment_method WHERE id = UNHEX(:id)',
            ['id' => static::env('MN_MULTI_DELIVERY_PAYMENT_METHOD_ID')],
        );
        static::assertIsString($handler);

        return $handler;
    }

    /**
     * A logged-in context of the seed customer with the seed's offline payment method.
     */
    private function checkoutContext(string $customerId): SalesChannelContext
    {
        $paymentMethodId = static::env('MN_MULTI_DELIVERY_PAYMENT_METHOD_ID');
        $this->cleanUpOrdersOf($customerId);
        $token = $this->loggedInToken($customerId);
        static::json($this->storeApi('PATCH', '/store-api/context', ['paymentMethodId' => $paymentMethodId], $token));

        return static::service(SalesChannelContextFactory::class)->create($token, static::salesChannelId(), [
            SalesChannelContextService::CUSTOMER_ID => $customerId,
            SalesChannelContextService::PAYMENT_METHOD_ID => $paymentMethodId,
        ]);
    }

    private function route(): AbstractCartOrderRoute
    {
        $route = static::container()->get(CartOrderRoute::class);
        \assert($route instanceof AbstractCartOrderRoute);

        return $route;
    }

    /**
     * Product quantities per delivery group.
     *
     * @return array<string, array<string, int>>
     */
    private function layout(Cart $cart): array
    {
        $layout = [];
        foreach ($cart->getDeliveries() as $delivery) {
            $groupId = $delivery->getExtensionOfType(DeliveryGroupInfo::EXTENSION, DeliveryGroupInfo::class)?->getGroupId() ?? '-';
            foreach ($delivery->getPositions() as $position) {
                $layout[$groupId][$position->getIdentifier()] = $position->getQuantity();
            }
        }

        return $layout;
    }

    /**
     * Product quantities of each order the customer placed in this test.
     *
     * @return list<array<string, int>>
     */
    private function placedOrders(string $customerId): array
    {
        $rows = static::service(Connection::class)->fetchAllAssociative(
            'SELECT LOWER(HEX(o.id)) order_id, LOWER(HEX(li.product_id)) product_id, li.quantity
             FROM `order` o
             INNER JOIN order_customer oc ON oc.order_id = o.id AND oc.order_version_id = o.version_id
             INNER JOIN order_line_item li ON li.order_id = o.id AND li.order_version_id = o.version_id AND li.type = :type
             WHERE o.version_id = UNHEX(:live) AND oc.customer_id = UNHEX(:customer) AND li.product_id IN (UNHEX(:a), UNHEX(:b), UNHEX(:c))',
            ['type' => LineItem::PRODUCT_LINE_ITEM_TYPE, 'live' => Defaults::LIVE_VERSION, 'customer' => $customerId, 'a' => $this->regular, 'b' => $this->other, 'c' => $this->separate],
        );
        $orders = [];
        foreach ($rows as $row) {
            $orders[(string) $row['order_id']][(string) $row['product_id']] = (int) $row['quantity'];
        }
        $this->trackOrders(...array_keys($orders));
        foreach ($orders as &$order) {
            ksort($order);
        }
        unset($order);

        return array_values($orders);
    }
}
