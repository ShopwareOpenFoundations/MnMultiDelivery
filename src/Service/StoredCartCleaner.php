<?php declare(strict_types=1);

namespace Mn\MultiDelivery\Service;

use Doctrine\DBAL\Connection;
use Mn\MultiDelivery\Cart\DeliveryGroupInfo;
use Mn\MultiDelivery\Cart\DeliveryPlan;
use Mn\MultiDelivery\Cart\SplitDeliveryProcessor;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartCompressor;
use Shopware\Core\Framework\Struct\Struct;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Removes the plugin's extensions from the carts Shopware stores in the
 * `cart` table, so the carts stay usable once the plugin's code is gone.
 *
 * Run by MnMultiDelivery::uninstall(). A stored cart holds the plugin's objects
 * (the plan on the cart, the group info on each delivery); without the
 * plugin's classes they unserialize as __PHP_Incomplete_Class, and Shopware's
 * Store API encoder fails on them (500) until the cart is ordered, deleted or
 * expires. The plugin's classes are still loaded during uninstall, so each
 * cart is unserialized, the extensions are removed and the cart is written
 * back with Shopware's own CartCompressor, as CartPersister writes it. Only
 * `payload` and `compressed` change: `created_at` (Shopware's cart expiry)
 * and `rule_ids` stay, and a cart saved again in the meantime isn't
 * overwritten. Carts that can't be read or written are skipped and logged;
 * nothing here throws.
 *
 * Not reached: carts stored in Redis (`shopware.cart.storage.type: redis`);
 * they expire after Shopware's cart lifetime.
 *
 * @internal
 */
class StoredCartCleaner
{
    public const BATCH_SIZE = 100;

    /** Extensions the plugin adds to the cart. */
    private const CART_EXTENSIONS = [DeliveryPlan::EXTENSION, SplitDeliveryProcessor::SINGLE_DELIVERY_EXTENSION];

    /** Extensions the plugin adds to the cart's deliveries. */
    private const DELIVERY_EXTENSIONS = [DeliveryGroupInfo::EXTENSION];

    /** Objects of the plugin's classes are removed wherever they are attached as an extension or error. */
    private const PLUGIN_NAMESPACE = 'Mn\\MultiDelivery\\';

    /** A serialized object of one of the plugin's classes. */
    private const PLUGIN_OBJECT_PATTERN = '/[OCE]:\d+:"Mn\\\\MultiDelivery\\\\/';

    /**
     * Rows that may hold the plugin's data: compressed rows can't be searched,
     * uncompressed ones hold a class name of the plugin or the array
     * extension's name.
     */
    private const SELECT = <<<'SQL'
        SELECT `auto_increment`, `token`, `payload`, `compressed`, `created_at`
        FROM `cart`
        WHERE `auto_increment` > :lastId
          AND (`compressed` <> 0 OR `payload` LIKE :classPattern OR `payload` LIKE :extensionPattern)
        ORDER BY `auto_increment`
        LIMIT %d
        SQL;

    private const UPDATE = <<<'SQL'
        UPDATE `cart` SET `payload` = :payload, `compressed` = :compressed
        WHERE `token` = :token AND `auto_increment` = :id AND `created_at` = :createdAt
        SQL;

    public function __construct(
        private readonly Connection $connection,
        private readonly CartCompressor $compressor,
        private readonly LoggerInterface $logger,
        private readonly int $batchSize = self::BATCH_SIZE,
    ) {
    }

    /**
     * Built from the public parts of a booted shop's container: the database
     * connection and the cart settings (the plugin's own services and
     * Shopware's CartCompressor service aren't available during uninstall).
     * Null, logged, when that isn't possible.
     */
    public static function fromContainer(ContainerInterface $container, LoggerInterface $logger): ?self
    {
        try {
            $connection = $container->get(Connection::class);
            if (!$connection instanceof Connection) {
                throw new \RuntimeException('no database connection in the container');
            }

            $compress = $container->hasParameter('shopware.cart.compress') && (bool) $container->getParameter('shopware.cart.compress');
            $method = $container->hasParameter('shopware.cart.compression_method') ? $container->getParameter('shopware.cart.compression_method') : 'gzip';
            $compressor = new CartCompressor($compress, \is_string($method) ? $method : 'gzip');

            if ($container->hasParameter('shopware.cart.storage.type') && $container->getParameter('shopware.cart.storage.type') === 'redis') {
                $logger->notice('Multi Delivery: carts are stored in Redis; only carts in the cart table are cleaned. Carts in Redis keep the Multi Delivery data until they expire.');
            }

            return new self($connection, $compressor, $logger);
        } catch (\Throwable $e) {
            $logger->error('Multi Delivery: stored carts not cleaned, the cleanup could not start: ' . $e->getMessage(), ['exception' => $e::class]);

            return null;
        }
    }

    /**
     * @return array{checked: int, cleaned: int, skipped: int}
     */
    public function clean(): array
    {
        $result = ['checked' => 0, 'cleaned' => 0, 'skipped' => 0];
        $lastId = 0;

        // An uninstall from the administration runs in a web request: a large (compressed) cart
        // table must not hit max_execution_time halfway. Not restored afterwards: the previous
        // limit's elapsed time can't be restored portably, and the request ends after the uninstall.
        set_time_limit(0);

        try {
            do {
                $rows = $this->connection->fetchAllAssociative(
                    \sprintf(self::SELECT, max(1, $this->batchSize)),
                    ['lastId' => $lastId, 'classPattern' => '%MultiDelivery%', 'extensionPattern' => '%' . SplitDeliveryProcessor::SINGLE_DELIVERY_EXTENSION . '%'],
                );

                foreach ($rows as $row) {
                    $lastId = max($lastId, (int) $row['auto_increment']);
                    ++$result['checked'];
                    $outcome = $this->cleanRow($row);
                    if ($outcome !== null) {
                        ++$result[$outcome];
                    }
                }
            } while (\count($rows) >= max(1, $this->batchSize));
        } catch (\Throwable $e) {
            $this->logger->error('Multi Delivery: cleaning stored carts stopped after cart #' . $lastId . ': ' . $e->getMessage(), ['exception' => $e::class]);
        }

        if ($result['cleaned'] > 0 || $result['skipped'] > 0) {
            $this->logger->info(\sprintf(
                'Multi Delivery: removed the delivery plan from %d stored carts (%d checked, %d skipped).',
                $result['cleaned'],
                $result['checked'],
                $result['skipped'],
            ));
        }

        return $result;
    }

    /**
     * Removes the plugin's extensions and errors from a cart.
     *
     * @return bool whether anything was removed
     */
    public static function strip(Cart $cart): bool
    {
        $changed = self::stripExtensions($cart, self::CART_EXTENSIONS);

        foreach ($cart->getDeliveries() as $delivery) {
            $changed = self::stripExtensions($delivery, self::DELIVERY_EXTENSIONS) || $changed;
        }

        $errors = $cart->getErrors();
        foreach ($errors->getElements() as $key => $error) {
            if (self::isPluginObject($error)) {
                $errors->remove($key);
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return 'cleaned'|'skipped'|null null: nothing of the plugin's in it
     */
    private function cleanRow(array $row): ?string
    {
        $id = (int) $row['auto_increment'];

        try {
            $cart = $this->compressor->unserialize((string) $row['payload'], (int) $row['compressed']);
            if (!$cart instanceof Cart) {
                throw new \UnexpectedValueException('the payload is not a cart');
            }

            if (!self::strip($cart)) {
                return null;
            }

            if (preg_match(self::PLUGIN_OBJECT_PATTERN, serialize($cart)) === 1) {
                $this->logger->warning('Multi Delivery: stored cart #' . $id . ' still holds objects of the plugin after the cleanup.');
            }

            [$compressed, $payload] = $this->compressor->serialize($cart);

            $updated = $this->connection->executeStatement(self::UPDATE, [
                'payload' => $payload,
                'compressed' => $compressed,
                'token' => (string) $row['token'],
                'id' => $id,
                'createdAt' => (string) $row['created_at'],
            ]);

            if ($updated !== 1) {
                $this->logger->warning('Multi Delivery: stored cart #' . $id . ' was not cleaned: it changed or was removed during the cleanup.');

                return 'skipped';
            }

            return 'cleaned';
        } catch (\Throwable $e) {
            // The cart's token is the customer's context token: only the row number is logged.
            $this->logger->warning('Multi Delivery: stored cart #' . $id . ' skipped: ' . $e->getMessage(), ['exception' => $e::class]);

            return 'skipped';
        }
    }

    /**
     * @param list<string> $names
     */
    private static function stripExtensions(Struct $struct, array $names): bool
    {
        $changed = false;
        foreach ($struct->getExtensions() as $name => $extension) {
            if (\in_array($name, $names, true) || self::isPluginObject($extension)) {
                $struct->removeExtension($name);
                $changed = true;
            }
        }

        return $changed;
    }

    private static function isPluginObject(mixed $value): bool
    {
        if (!\is_object($value)) {
            return false;
        }

        $class = $value::class;
        if ($value instanceof \__PHP_Incomplete_Class) {
            // a class that no longer exists: its original name is kept in the object
            $class = (string) ((array) $value)['__PHP_Incomplete_Class_Name'];
        }

        return str_starts_with($class, self::PLUGIN_NAMESPACE);
    }
}
