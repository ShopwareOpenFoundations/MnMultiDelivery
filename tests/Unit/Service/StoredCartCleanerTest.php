<?php declare(strict_types=1);

namespace Mn\MultiDelivery\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use Mn\MultiDelivery\Cart\DeliveryGroupInfo;
use Mn\MultiDelivery\Cart\DeliveryPlan;
use Mn\MultiDelivery\Cart\Error\DeliveryShippingMethodChangedError;
use Mn\MultiDelivery\Cart\SplitDeliveryProcessor;
use Mn\MultiDelivery\Service\StoredCartCleaner;
use Mn\MultiDelivery\Tests\Fixtures;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartCompressor;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryCollection;
use Shopware\Core\Checkout\Cart\Error\IncompleteLineItemError;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Symfony\Component\DependencyInjection\Container;

/**
 * Uninstall removes the plugin's extensions from stored carts (T9c): the
 * rest of each cart stays, compressed and uncompressed rows are handled
 * with Shopware's CartCompressor, unreadable carts are skipped and logged,
 * and nothing throws.
 */
#[CoversClass(StoredCartCleaner::class)]
class StoredCartCleanerTest extends TestCase
{
    private const TOKEN = 'customer-context-token';

    private TestHandler $log;

    /** @var list<array<string, mixed>> parameters of every UPDATE */
    private array $updates = [];

    /** @var list<array<string, mixed>> parameters of every SELECT */
    private array $selects = [];

    protected function setUp(): void
    {
        $this->log = new TestHandler();
        $this->updates = [];
        $this->selects = [];
    }

    public function testRemovesThePluginsExtensionsAndErrorsAndKeepsTheRestOfTheCart(): void
    {
        $compressor = new CartCompressor(false, 'gzip');
        [$compressed, $payload] = $compressor->serialize($this->splitCart());

        $result = $this->cleaner([$this->row(7, $payload, $compressed)], $compressor)->clean();

        static::assertSame(['checked' => 1, 'cleaned' => 1, 'skipped' => 0], $result);
        static::assertCount(1, $this->updates);
        $update = $this->updates[0];
        static::assertSame(self::TOKEN, $update['token']);
        static::assertSame(7, $update['id']);
        static::assertSame('2026-11-30 10:00:00.000', $update['createdAt'], 'only a cart unchanged since it was read is written');
        static::assertSame(CartCompressor::COMPRESSION_TYPE_NONE, $update['compressed']);
        static::assertIsString($update['payload']);
        static::assertDoesNotMatchRegularExpression('/Mn\\\\MultiDelivery\\\\/', $update['payload'], 'no object of the plugin is left');

        $cart = $compressor->unserialize($update['payload'], CartCompressor::COMPRESSION_TYPE_NONE);
        static::assertInstanceOf(Cart::class, $cart);
        static::assertFalse($cart->hasExtension(DeliveryPlan::EXTENSION));
        static::assertFalse($cart->hasExtension(SplitDeliveryProcessor::SINGLE_DELIVERY_EXTENSION));
        static::assertTrue($cart->hasExtension('otherPlugin'), 'other extensions stay');
        static::assertSame(['a', 'b'], array_values($cart->getLineItems()->getKeys()), 'the line items stay');
        static::assertSame(3, $cart->getLineItems()->get('a')?->getQuantity());
        static::assertCount(2, $cart->getDeliveries(), 'the deliveries stay until Shopware recalculates the cart');
        foreach ($cart->getDeliveries() as $delivery) {
            static::assertFalse($delivery->hasExtension(DeliveryGroupInfo::EXTENSION));
        }
        static::assertSame(['b'], array_values(array_map(static fn ($error) => $error->getId(), $cart->getErrors()->getElements())), 'only the plugin\'s errors are removed');
    }

    public function testCompressedCartsAreReadAndWrittenWithShopwaresCompression(): void
    {
        $compressor = new CartCompressor(true, 'gzip');
        [$compressed, $payload] = $compressor->serialize($this->splitCart());
        static::assertSame(CartCompressor::COMPRESSION_TYPE_GZIP, $compressed);

        $result = $this->cleaner([$this->row(1, $payload, $compressed)], $compressor)->clean();

        static::assertSame(1, $result['cleaned']);
        static::assertSame(CartCompressor::COMPRESSION_TYPE_GZIP, $this->updates[0]['compressed']);
        $cart = $compressor->unserialize((string) $this->updates[0]['payload'], CartCompressor::COMPRESSION_TYPE_GZIP);
        static::assertInstanceOf(Cart::class, $cart);
        static::assertFalse($cart->hasExtension(DeliveryPlan::EXTENSION));
        static::assertCount(2, $cart->getLineItems());
    }

    public function testUnreadableCartsAreSkippedAndLoggedWithoutTheirToken(): void
    {
        $compressor = new CartCompressor(false, 'gzip');
        [, $good] = $compressor->serialize($this->splitCart());

        $result = $this->cleaner([
            $this->row(1, 'not gzip data', CartCompressor::COMPRESSION_TYPE_GZIP),
            $this->row(2, serialize(['no' => 'cart']), CartCompressor::COMPRESSION_TYPE_NONE),
            $this->row(3, $good, CartCompressor::COMPRESSION_TYPE_NONE),
        ], $compressor)->clean();

        static::assertSame(['checked' => 3, 'cleaned' => 1, 'skipped' => 2], $result);
        static::assertCount(1, $this->updates, 'the readable cart after them is still cleaned');
        static::assertSame(3, $this->updates[0]['id']);
        static::assertTrue($this->log->hasWarningThatContains('stored cart #1 skipped'));
        static::assertTrue($this->log->hasWarningThatContains('stored cart #2 skipped'));
        foreach ($this->log->getRecords() as $record) {
            static::assertStringNotContainsString(self::TOKEN, $record->message);
        }
    }

    public function testACartWithoutThePluginsDataIsNotWritten(): void
    {
        $compressor = new CartCompressor(false, 'gzip');
        $cart = new Cart(self::TOKEN);
        $cart->add(new LineItem('a', LineItem::PRODUCT_LINE_ITEM_TYPE, 'a', 1));
        [, $payload] = $compressor->serialize($cart);

        $result = $this->cleaner([$this->row(1, $payload, 0)], $compressor)->clean();

        static::assertSame(['checked' => 1, 'cleaned' => 0, 'skipped' => 0], $result);
        static::assertSame([], $this->updates);
    }

    public function testReadsInBatchesAfterTheLastRow(): void
    {
        $compressor = new CartCompressor(false, 'gzip');
        [, $payload] = $compressor->serialize($this->splitCart());
        $rows = [$this->row(4, $payload, 0), $this->row(9, $payload, 0), $this->row(12, $payload, 0)];

        $result = $this->cleaner($rows, $compressor, 2)->clean();

        static::assertSame(3, $result['cleaned']);
        static::assertSame([0, 9], array_column($this->selects, 'lastId'), 'a full batch is followed by the next one, a short one ends the run');
        static::assertSame('%MultiDelivery%', $this->selects[0]['classPattern']);
        static::assertSame('%mnSingleDelivery%', $this->selects[0]['extensionPattern']);
    }

    public function testACartSavedAgainDuringTheCleanupIsNotOverwritten(): void
    {
        $compressor = new CartCompressor(false, 'gzip');
        [, $payload] = $compressor->serialize($this->splitCart());

        $result = $this->cleaner([$this->row(5, $payload, 0)], $compressor, 100, 0)->clean();

        static::assertSame(['checked' => 1, 'cleaned' => 0, 'skipped' => 1], $result);
        static::assertTrue($this->log->hasWarningThatContains('stored cart #5 was not cleaned'));
    }

    public function testADatabaseFailureIsLoggedAndNeverThrown(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willThrowException(new \RuntimeException('database gone'));

        $result = (new StoredCartCleaner($connection, new CartCompressor(false, 'gzip'), new Logger('test', [$this->log])))->clean();

        static::assertSame(['checked' => 0, 'cleaned' => 0, 'skipped' => 0], $result);
        static::assertTrue($this->log->hasErrorThatContains('database gone'));
    }

    public function testObjectsOfClassesThatNoLongerExistAreRecognisedByTheirName(): void
    {
        $cart = new Cart(self::TOKEN);
        $gone = unserialize('O:33:"Mn\MultiDelivery\Cart\RemovedPlan":0:{}');
        $foreign = unserialize('O:21:"Other\Plugin\Removed1":0:{}');
        static::assertInstanceOf(\__PHP_Incomplete_Class::class, $gone);
        // as unserialize() restores them from a stored cart
        $cart->setExtensions(['renamed' => $gone, 'foreign' => $foreign]); // @phpstan-ignore argument.type

        static::assertTrue(StoredCartCleaner::strip($cart));
        static::assertSame(['foreign'], array_keys($cart->getExtensions()), 'another removed plugin\'s object stays as it was');
    }

    public function testFromContainerUsesTheShopsConnectionAndCartSettings(): void
    {
        // an uncompressed row, written with the shop's setting (gzip)
        [, $payload] = (new CartCompressor(false, 'gzip'))->serialize($this->splitCart());
        $container = new Container();
        $container->set(Connection::class, $this->connection([$this->row(1, $payload, CartCompressor::COMPRESSION_TYPE_NONE)]));
        $container->setParameter('shopware.cart.compress', true);
        $container->setParameter('shopware.cart.compression_method', 'gzip');
        $container->setParameter('shopware.cart.storage.type', 'redis');

        $cleaner = StoredCartCleaner::fromContainer($container, new Logger('test', [$this->log]));
        static::assertInstanceOf(StoredCartCleaner::class, $cleaner);
        static::assertTrue($this->log->hasNoticeThatContains('Redis'));

        static::assertSame(1, $cleaner->clean()['cleaned']);
        static::assertSame(CartCompressor::COMPRESSION_TYPE_GZIP, $this->updates[0]['compressed'], 'the shop\'s compression settings reach the compressor');
        static::assertIsString(gzuncompress((string) $this->updates[0]['payload']));
    }

    public function testFromContainerWithoutAConnectionLogsAndReturnsNull(): void
    {
        static::assertNull(StoredCartCleaner::fromContainer(new Container(), new Logger('test', [$this->log])));
        static::assertTrue($this->log->hasErrorThatContains('stored carts not cleaned'));
    }

    private function splitCart(): Cart
    {
        $cart = new Cart(self::TOKEN);
        $cart->add(new LineItem('a', LineItem::PRODUCT_LINE_ITEM_TYPE, 'a', 3));
        $cart->add(new LineItem('b', LineItem::PRODUCT_LINE_ITEM_TYPE, 'b', 1));

        $plan = new DeliveryPlan(true, 'manual');
        $plan->addManualGroup();
        $plan->setAssignments('a', ['delivery-2' => 2]);
        $cart->addExtension(DeliveryPlan::EXTENSION, $plan);
        $cart->addArrayExtension(SplitDeliveryProcessor::SINGLE_DELIVERY_EXTENSION, ['shippingCosts' => 4.9]);
        $cart->addArrayExtension('otherPlugin', ['kept' => true]);

        $cart->setDeliveries(new DeliveryCollection([
            Fixtures::delivery(DeliveryPlan::MAIN_GROUP, ['a' => 1, 'b' => 1]),
            Fixtures::delivery('delivery-2', ['a' => 2]),
        ]));

        $cart->getErrors()->add(new DeliveryShippingMethodChangedError('delivery-2', 2, 'Standard'));
        $cart->getErrors()->add(new IncompleteLineItemError('b', 'price'));

        return $cart;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id, string $payload, int $compressed): array
    {
        return ['auto_increment' => (string) $id, 'token' => self::TOKEN, 'payload' => $payload, 'compressed' => (string) $compressed, 'created_at' => '2026-11-30 10:00:00.000'];
    }

    /**
     * A cleaner on a connection serving $rows (ordered by id) in batches.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function cleaner(array $rows, CartCompressor $compressor, int $batchSize = 100, int $updated = 1): StoredCartCleaner
    {
        return new StoredCartCleaner($this->connection($rows, $batchSize, $updated), $compressor, new Logger('test', [$this->log]), $batchSize);
    }

    /**
     * A connection serving $rows (ordered by id) in batches and recording the UPDATEs.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function connection(array $rows, int $batchSize = 100, int $updated = 1): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(function (string $sql, array $params) use ($rows, $batchSize): array {
            $this->selects[] = $params;
            $after = array_values(array_filter($rows, static fn (array $row): bool => (int) $row['auto_increment'] > $params['lastId']));

            return \array_slice($after, 0, $batchSize);
        });
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params) use ($updated): int {
            $this->updates[] = $params;

            return $updated;
        });

        return $connection;
    }
}
