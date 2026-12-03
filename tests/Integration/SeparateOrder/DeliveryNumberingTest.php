<?php declare(strict_types=1);

namespace Mn\MultiDelivery\Tests\Integration\SeparateOrder;

use Doctrine\DBAL\Connection;
use Mn\MultiDelivery\Tests\Integration\IntegrationTestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * With every delivery as its own order (countryMode allSeparate, a payment
 * method that allows separate orders), "Delivery n" of the planner
 * (groupNumbers), "Order n" of the summary (separateOrders.orders) and the
 * n-th order number the checkout places are the same delivery: for the
 * manual rule after the customer's own split, with the first delivery
 * abroad, and for the availability rule (no "main" delivery). Everything
 * goes through the Store API, the checkout included. The test creates its
 * own two products (plenty in stock, one in stock) and deletes them in
 * tearDown, after the orders.
 */
class DeliveryNumberingTest extends IntegrationTestCase
{
    private const PATH = '/store-api/checkout/multi-delivery';

    private string $plenty = '';

    private string $few = '';

    private string $token = '';

    protected function setUp(): void
    {
        parent::setUp();
        $paymentMethodId = static::env('MN_MULTI_DELIVERY_PAYMENT_METHOD_ID');
        $handler = static::service(Connection::class)->fetchOne('SELECT handler_identifier FROM payment_method WHERE id = UNHEX(:id)', ['id' => $paymentMethodId]);
        static::assertIsString($handler);
        foreach ([
            'enabled' => true,
            'countryMode' => 'allSeparate',
            'separateOrderPaymentHandlers' => $handler,
            'blockedPaymentHandlers' => '',
            'strategies' => [],
            'defaultStrategy' => 'manual',
            'autoSplit' => false,
            'extraDeliveryCosts' => 'each',
        ] as $key => $value) {
            $this->setSetting($key, $value);
        }
        $this->plenty = $this->createProduct(50);
        $this->few = $this->createProduct(1);

        $customerId = static::env('MN_MULTI_DELIVERY_CUSTOMER_ID');
        $this->cleanUpOrdersOf($customerId);
        $this->token = $this->loggedInToken($customerId);
        static::json($this->storeApi('PATCH', '/store-api/context', ['paymentMethodId' => $paymentMethodId], $this->token));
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
            $ids = array_values(array_filter([$this->plenty, $this->few]));
            if ($ids !== []) {
                $products = static::container()->get('product.repository');
                \assert($products instanceof EntityRepository);
                $products->delete(array_map(static fn (string $id): array => ['id' => $id], $ids), Context::createDefaultContext());
            }
            $customerId = getenv('MN_MULTI_DELIVERY_CUSTOMER_ID');
            if (\is_string($customerId) && $customerId !== '') {
                // the contexts of the separate orders (moved back by the main order; removed in case a test failed before)
                static::service(Connection::class)->executeStatement(
                    'DELETE FROM sales_channel_api_context WHERE customer_id = UNHEX(:customer) AND sales_channel_id = UNHEX(:channel)',
                    ['customer' => $customerId, 'channel' => static::salesChannelId()],
                );
            }
        } catch (\Throwable $e) {
            $failure ??= $e;
        }
        $this->plenty = $this->few = $this->token = '';
        if ($failure !== null) {
            throw $failure;
        }
    }

    public function testTheCustomersOwnSplitIsNumberedAsItIsPlaced(): void
    {
        $this->addProducts([$this->plenty => 2, $this->few => 1]);
        $this->change('toggle', ['enabled' => true]);
        $this->change('add-group');
        $this->change('move', ['lineItemId' => $this->few, 'fromGroupId' => 'main', 'toGroupId' => 'delivery-2', 'quantity' => 1]);

        // "main" stays in the main order, which is placed last.
        $this->assertNumbersMatchTheOrders(['delivery-2', 'main']);
    }

    public function testWithTheFirstDeliveryAbroadTheFirstHomeDeliveryIsPlacedLast(): void
    {
        $this->addProducts([$this->plenty => 3, $this->few => 1]);
        $this->change('toggle', ['enabled' => true]);
        $this->change('add-group');
        $this->change('add-group');
        $this->change('move', ['lineItemId' => $this->plenty, 'fromGroupId' => 'main', 'toGroupId' => 'delivery-2', 'quantity' => 2]);
        $this->change('move', ['lineItemId' => $this->few, 'fromGroupId' => 'main', 'toGroupId' => 'delivery-3', 'quantity' => 1]);
        $this->change('group', ['groupId' => 'main', 'addressId' => static::env('MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID')]);

        $this->assertNumbersMatchTheOrders(['main', 'delivery-3', 'delivery-2']);
    }

    public function testTheAvailabilityRuleIsNumberedAsItIsPlaced(): void
    {
        $this->addProducts([$this->plenty => 1, $this->few => 3]);
        $this->change('toggle', ['enabled' => true]);
        $this->change('strategy', ['strategy' => 'availability']);

        // No "main" delivery: the first one in the shipping country ("now") stays in the main order.
        $this->assertNumbersMatchTheOrders(['later', 'now']);
    }

    /**
     * The planner's numbers, the summary's orders and the placed orders (by
     * order number) list the same deliveries in the same order.
     *
     * @param list<string> $expected group ids in the order of their numbers
     */
    private function assertNumbersMatchTheOrders(array $expected): void
    {
        $cart = static::json($this->storeApi('GET', '/store-api/checkout/cart', [], $this->token));
        static::assertSame([], array_filter($cart['errors'] ?? [], static fn ($error): bool => \is_array($error) && ($error['level'] ?? 0) >= 20), 'cart can be ordered: ' . json_encode($cart['errors']));
        $layout = [];
        foreach ($cart['deliveries'] as $delivery) {
            $groupId = $delivery['extensions']['mnDeliveryGroup']['groupId'] ?? 'main';
            foreach ($delivery['positions'] as $position) {
                $layout[$groupId][$position['identifier']] = $position['quantity'];
            }
            ksort($layout[$groupId]);
        }
        static::assertEqualsCanonicalizing($expected, array_keys($layout), 'the deliveries of the cart');

        $state = static::json($this->storeApi('GET', self::PATH, [], $this->token));
        $numbers = $state['groupNumbers'];
        asort($numbers);
        static::assertSame($expected, array_keys($numbers), 'planner: delivery n');
        static::assertSame(range(1, \count($expected)), array_values($numbers));

        $expectedItems = array_map(static fn (string $groupId): array => $layout[$groupId], $expected);
        $summary = array_map(static function (array $order): array {
            $items = $order['lineItems'];
            ksort($items);

            return $items;
        }, $state['separateOrders']['orders']);
        static::assertSame($expectedItems, $summary, 'summary: order n is delivery n');

        static::json($this->storeApi('POST', '/store-api/checkout/order', [], $this->token));

        $placed = $this->placedOrders();
        $numbersPlaced = array_keys($placed);
        $sorted = $numbersPlaced;
        usort($sorted, static fn (string $a, string $b): int => strnatcmp($a, $b));
        static::assertSame($sorted, $numbersPlaced, 'order numbers rise in placing order');
        static::assertSame($expectedItems, array_values($placed), 'the n-th order number is delivery n');
    }

    /**
     * Product quantities per order the customer placed in this test, by order number in placing order.
     *
     * @return array<string, array<string, int>>
     */
    private function placedOrders(): array
    {
        $rows = static::service(Connection::class)->fetchAllAssociative(
            'SELECT LOWER(HEX(o.id)) order_id, o.order_number, LOWER(HEX(li.product_id)) product_id, li.quantity
             FROM `order` o
             INNER JOIN order_customer oc ON oc.order_id = o.id AND oc.order_version_id = o.version_id
             INNER JOIN order_line_item li ON li.order_id = o.id AND li.order_version_id = o.version_id AND li.type = :type
             WHERE o.version_id = UNHEX(:live) AND oc.customer_id = UNHEX(:customer) AND li.product_id IN (UNHEX(:a), UNHEX(:b))
             ORDER BY o.auto_increment',
            ['type' => LineItem::PRODUCT_LINE_ITEM_TYPE, 'live' => Defaults::LIVE_VERSION, 'customer' => static::env('MN_MULTI_DELIVERY_CUSTOMER_ID'), 'a' => $this->plenty, 'b' => $this->few],
        );
        $orders = [];
        foreach ($rows as $row) {
            $this->trackOrders((string) $row['order_id']);
            $orders[(string) $row['order_number']][(string) $row['product_id']] = (int) $row['quantity'];
        }
        foreach ($orders as &$order) {
            ksort($order);
        }
        unset($order);

        return $orders;
    }

    /**
     * @param array<string, int> $quantities product id => quantity
     */
    private function addProducts(array $quantities): void
    {
        $items = [];
        foreach ($quantities as $id => $quantity) {
            $items[] = ['id' => $id, 'referencedId' => $id, 'type' => 'product', 'quantity' => $quantity];
        }
        static::json($this->storeApi('POST', '/store-api/checkout/cart/line-item', ['items' => $items], $this->token));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function change(string $action, array $body = []): void
    {
        $cart = static::json($this->storeApi('POST', self::PATH . '/' . $action, $body, $this->token));
        static::assertSame('cart', $cart['apiAlias'] ?? null, $action);
    }

    /**
     * A product of the sales channel with the seed product's tax and price.
     */
    private function createProduct(int $stock): string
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
            'productNumber' => 'MD-CI-NUM-' . $id,
            'name' => 'MD CI numbering ' . $stock,
            'stock' => $stock,
            'restockTime' => 5,
            'active' => true,
            'taxId' => $seed['tax_id'],
            'price' => array_values(json_decode((string) $seed['price'], true, 512, \JSON_THROW_ON_ERROR)),
            'visibilities' => [['salesChannelId' => static::salesChannelId(), 'visibility' => 30]],
        ]], Context::createDefaultContext());

        return $id;
    }
}
