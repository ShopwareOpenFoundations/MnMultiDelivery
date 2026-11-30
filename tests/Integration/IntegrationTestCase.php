<?php declare(strict_types=1);

namespace Mn\MultiDelivery\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Mn\MultiDelivery\Cart\DeliveryPlan;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartCalculator;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Framework\Adapter\Kernel\KernelFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannel\ContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\MemoizedSystemConfigLoader;
use Shopware\Core\System\SystemConfig\Store\MemoizedSystemConfigStore;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Runs against a real Shopware installation with the plugin active.
 * Tests depend only on what tests/ci/seed.php creates (never on a local
 * shop's catalogue, domains or languages) and clean up what they write.
 *
 * Two ways to change plugin settings:
 *
 * - configure(): in this process only (memoized config store), on top of the
 *   config loaded at the first test. It also holds for storeApi() requests:
 *   Shopware's Kernel::handle() doesn't reset services between requests
 *   (checked on 6.7.16.0, APP_ENV dev and test). It is lost when the memoized
 *   store is cleared: by any SystemConfigService write for the sales channel
 *   (setSetting() included) or by a services reset (services_resetter).
 * - setSetting(): persisted through SystemConfigService for the test sales
 *   channel, restored in tearDown. Holds whatever happens to the process.
 *   It clears configure()'s overrides, including setUp()'s defaults
 *   (enabled = true, ...): a test that uses setSetting() sets every setting
 *   it relies on with setSetting(), "enabled" included (a shop may have the
 *   plugin disabled globally).
 *
 * Don't call configure() after setSetting() in one test: configure() starts
 * from the config loaded at the first test and would hide the persisted value
 * in this process.
 *
 * Cleanup in tearDown (every step runs, the first failure is rethrown):
 * orders registered with trackOrders() or found by cleanUpOrdersOf(), carts
 * of calculate(), contexts and carts of loggedInToken(), then the settings of
 * setSetting().
 *
 * Seed variables (tests/ci/seed.php prints them; env() skips without them,
 * and CI's skip check turns such a skip red):
 *
 *   MN_MULTI_DELIVERY_SALES_CHANNEL_ID   storefront sales channel to test with (required)
 *   MN_MULTI_DELIVERY_CUSTOMER_ID        the seed customer (two home addresses, one abroad)
 *   MN_MULTI_DELIVERY_PRODUCT_ID         seeded product with plenty of stock (tax "MD CI standard")
 *   MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID  the seed customer's address in the second country
 *   MN_MULTI_DELIVERY_PAYMENT_METHOD_ID  offline payment method assigned to the sales channel
 *   APP_ENV                              defaults to prod (CI runs the suite with test)
 */
abstract class IntegrationTestCase extends TestCase
{
    private static ?KernelInterface $kernel = null;

    /**
     * Setting key (with prefix) => previous value of the sales channel (null: none).
     *
     * @var array<string, mixed>
     */
    private array $previousSettings = [];

    /**
     * Context tokens of loggedInToken() => customer id.
     *
     * @var array<string, string>
     */
    private array $tokens = [];

    /**
     * Tokens of carts calculate() created (the rule loader persists a cart
     * when the calculation changed it), deleted in tearDown.
     *
     * @var list<string>
     */
    private array $cartTokens = [];

    /**
     * @var array<string, true>
     */
    private array $trackedOrders = [];

    /**
     * Customer id => highest order auto_increment before the test registered it.
     *
     * @var array<string, int>
     */
    private array $ordersOf = [];

    protected static function salesChannelId(): string
    {
        return static::env('MN_MULTI_DELIVERY_SALES_CHANNEL_ID');
    }

    /**
     * A seed variable (see tests/ci/seed.php); skips the test when it is unset.
     */
    protected static function env(string $name): string
    {
        $value = getenv($name);
        if (!\is_string($value) || $value === '') {
            static::markTestSkipped('Set ' . $name . ' to run this test (php tests/ci/seed.php <shop root> prints it).');
        }

        return $value;
    }

    /**
     * A service from the container, typed.
     *
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    protected static function service(string $id): object
    {
        $service = static::container()->get($id);
        \assert($service instanceof $id);

        return $service;
    }

    protected static function dispatcher(): \Symfony\Component\EventDispatcher\EventDispatcherInterface
    {
        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof \Symfony\Component\EventDispatcher\EventDispatcherInterface);

        return $dispatcher;
    }

    protected static function container(): ContainerInterface
    {
        return static::kernel()->getContainer();
    }

    protected static function kernel(): KernelInterface
    {
        if (self::$kernel === null) {
            $shopwareDir = getenv('SHOPWARE_DIR') ?: \dirname(__DIR__, 5);
            // a Shopware checkout in CI has no .env: the variables come from the environment
            if (is_file($shopwareDir . '/.env') || is_file($shopwareDir . '/.env.dist')) {
                (new Dotenv())->usePutenv()->bootEnv($shopwareDir . '/.env');
            }
            $classLoader = require $shopwareDir . '/vendor/autoload.php';
            $kernel = KernelFactory::create(environment: getenv('APP_ENV') ?: 'prod', debug: false, classLoader: $classLoader);
            \assert($kernel instanceof KernelInterface);
            self::$kernel = $kernel;
            self::$kernel->boot();
        }

        return self::$kernel;
    }

    protected function setUp(): void
    {
        static::salesChannelId();
        $this->configure([]);
    }

    protected function tearDown(): void
    {
        // Skipped tests never touched the settings.
        if (!\is_string(getenv('MN_MULTI_DELIVERY_SALES_CHANNEL_ID')) || getenv('MN_MULTI_DELIVERY_SALES_CHANNEL_ID') === '') {
            return;
        }

        $failure = null;
        $steps = [
            fn () => $this->deleteOrders(...array_keys($this->trackedOrders), ...$this->foundOrders()),
            fn () => $this->deleteCartsAndContexts(),
            fn () => $this->restoreSettings(),
            fn () => $this->memoizedConfig()->setConfig(static::salesChannelId(), $this->baseConfig()),
        ];
        foreach ($steps as $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }
        $this->trackedOrders = $this->ordersOf = $this->tokens = $this->previousSettings = $this->cartTokens = [];
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * A real Store API request through the kernel (routing, login check, JSON
     * encoding), for the test sales channel. Without a context token the route
     * gets a new guest context; the plugin's routes then answer 403
     * (FRAMEWORK__ROUTING_CUSTOMER_NOT_LOGGED_IN). Carts and contexts a request
     * creates for a token of loggedInToken() are deleted in tearDown.
     *
     * @param array<string, mixed> $body JSON body (ignored for GET)
     */
    protected function storeApi(string $method, string $path, array $body = [], ?string $contextToken = null): Response
    {
        $server = [
            'HTTP_SW_ACCESS_KEY' => $this->accessKey(),
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
        ];
        if ($contextToken !== null) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', PlatformRequest::HEADER_CONTEXT_TOKEN))] = $contextToken;
        }
        $content = $method === 'GET' ? null : json_encode((object) $body, \JSON_THROW_ON_ERROR);

        return static::kernel()->handle(Request::create($path, $method, [], [], [], $server, $content));
    }

    /**
     * The decoded JSON body of a response, failing the test on another status.
     *
     * @return array<string, mixed>
     */
    protected static function json(Response $response, int $expectedStatus = 200): array
    {
        $content = (string) $response->getContent();
        static::assertSame($expectedStatus, $response->getStatusCode(), $content);
        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * A context token of the test sales channel with the customer logged in.
     * The context and its cart are deleted in tearDown. Shopware keeps one
     * context per customer and sales channel: a second call for the same
     * customer invalidates the first token.
     */
    protected function loggedInToken(string $customerId): string
    {
        $token = Uuid::randomHex();
        $this->contextPersister()->save($token, [SalesChannelContextService::CUSTOMER_ID => $customerId], static::salesChannelId(), $customerId);
        $this->tokens[$token] = $customerId;

        return $token;
    }

    /**
     * Persists a plugin setting for the test sales channel; the previous value
     * is restored in tearDown. Key without the "MnMultiDelivery.config." prefix
     * (a key with a dot is taken as it is).
     */
    protected function setSetting(string $key, mixed $value): void
    {
        $key = str_contains($key, '.') ? $key : 'MnMultiDelivery.config.' . $key;
        if (!\array_key_exists($key, $this->previousSettings)) {
            $previous = static::service(Connection::class)->fetchOne(
                'SELECT configuration_value FROM system_config WHERE configuration_key = :key AND sales_channel_id = UNHEX(:channel)',
                ['key' => $key, 'channel' => static::salesChannelId()],
            );
            $this->previousSettings[$key] = \is_string($previous) ? (json_decode($previous, true, 512, \JSON_THROW_ON_ERROR)['_value'] ?? null) : null;
        }
        static::service(SystemConfigService::class)->set($key, $value, static::salesChannelId());
    }

    /**
     * Orders to delete in tearDown, e.g. the ids a placement returned.
     */
    protected function trackOrders(string ...$orderIds): void
    {
        foreach ($orderIds as $id) {
            $this->trackedOrders[strtolower($id)] = true;
        }
    }

    /**
     * Deletes in tearDown every order of the customer placed after this call
     * (by the order's auto increment, so independent of time zones). Call it
     * before placing orders, so failed tests leave nothing behind.
     */
    protected function cleanUpOrdersOf(string $customerId): void
    {
        $this->ordersOf[strtolower($customerId)] = (int) static::service(Connection::class)->fetchOne('SELECT COALESCE(MAX(auto_increment), 0) FROM `order`');
    }

    /**
     * Deletes orders now (live version, with their deliveries, transactions,
     * line items and state history). Shopware gives the stock back when the
     * line items go; the seed also resets the seeded products' stock.
     */
    protected function deleteOrders(string ...$orderIds): void
    {
        $orderIds = array_values(array_unique(array_map('strtolower', $orderIds)));
        if ($orderIds === []) {
            return;
        }
        $connection = static::service(Connection::class);
        $bytes = array_map(static fn (string $id): string => Uuid::fromHexToBytes($id), $orderIds);
        $referenced = [
            ...$bytes,
            ...$connection->fetchFirstColumn('SELECT id FROM order_delivery WHERE order_id IN (:ids)', ['ids' => $bytes], ['ids' => \Doctrine\DBAL\ArrayParameterType::BINARY]),
            ...$connection->fetchFirstColumn('SELECT id FROM order_transaction WHERE order_id IN (:ids)', ['ids' => $bytes], ['ids' => \Doctrine\DBAL\ArrayParameterType::BINARY]),
        ];

        $orders = static::container()->get('order.repository');
        \assert($orders instanceof EntityRepository);
        $orders->delete(array_map(static fn (string $id): array => ['id' => $id], $orderIds), Context::createDefaultContext());
        $connection->executeStatement(
            'DELETE FROM state_machine_history WHERE referenced_id IN (:ids)',
            ['ids' => $referenced],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::BINARY],
        );
    }
    /**
     * Plugin settings for this process only (without the "MnMultiDelivery.config." prefix).
     *
     * @param array<string, mixed> $settings
     */
    protected function configure(array $settings): void
    {
        $config = $this->baseConfig();
        foreach ($settings + ['enabled' => true, 'blockedPaymentHandlers' => '', 'strategies' => [], 'autoSplit' => false, 'extraDeliveryCosts' => 'each'] as $key => $value) {
            $config['MnMultiDelivery']['config'][$key] = $value;
        }
        $this->memoizedConfig()->setConfig(static::salesChannelId(), $config);
    }

    protected function context(?string $customerId = null): SalesChannelContext
    {
        $options = $customerId !== null ? ['customerId' => $customerId] : [];

        return static::service(SalesChannelContextFactory::class)->create(Uuid::randomHex(), static::salesChannelId(), $options);
    }

    /**
     * @param array<string, int> $products product id => quantity
     */
    protected function calculate(array $products, ?DeliveryPlan $plan, SalesChannelContext $context): Cart
    {
        $cart = new Cart(Uuid::randomHex());
        $this->cartTokens[] = $cart->getToken();
        foreach ($products as $id => $quantity) {
            $lineItem = new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE, $id, $quantity);
            $lineItem->setStackable(true);
            $lineItem->setRemovable(true);
            $cart->add($lineItem);
        }
        if ($plan !== null) {
            $cart->addExtension(DeliveryPlan::EXTENSION, $plan);
        }

        return $this->calculator()->calculate($cart, $context);
    }

    /**
     * A visible simple product of the sales channel matching the stock condition.
     */
    protected function product(string $stockCondition): string
    {
        $id = static::service(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(p.id)) FROM product p
             INNER JOIN product_visibility pv ON pv.product_id = p.id AND pv.sales_channel_id = UNHEX(:salesChannel)
             WHERE p.parent_id IS NULL AND p.child_count = 0 AND p.active = 1 AND COALESCE(p.is_closeout, 0) = 0 AND ' . $stockCondition . '
             ORDER BY p.created_at LIMIT 1',
            ['salesChannel' => static::salesChannelId()]
        );
        if (!\is_string($id)) {
            static::markTestSkipped('No product with ' . $stockCondition . ' in the sales channel.');
        }

        return $id;
    }

    protected function calculator(): CartCalculator
    {
        return $this->property(static::service(CartService::class), 'calculator');
    }

    protected function property(object $object, string $name): mixed
    {
        $reflection = new \ReflectionObject($object);
        while (!$reflection->hasProperty($name)) {
            $reflection = $reflection->getParentClass() ?: throw new \LogicException("No property {$name}");
        }

        return $reflection->getProperty($name)->getValue($object);
    }

    /**
     * @return array<string, mixed>
     */
    private function baseConfig(): array
    {
        static $base = [];

        return $base[static::salesChannelId()] ??= $this->loader()->load(static::salesChannelId());
    }

    private function memoizedConfig(): MemoizedSystemConfigStore
    {
        $store = $this->property($this->loader(), 'memoizedSystemConfigStore');
        \assert($store instanceof MemoizedSystemConfigStore);

        return $store;
    }

    private function loader(): MemoizedSystemConfigLoader
    {
        $loader = $this->property(static::container()->get(SystemConfigService::class), 'loader');
        while (!$loader instanceof MemoizedSystemConfigLoader) {
            $loader = $this->property($loader, 'decorated');
        }

        return $loader;
    }

    private function accessKey(): string
    {
        static $keys = [];

        return $keys[static::salesChannelId()] ??= (string) static::service(Connection::class)->fetchOne(
            'SELECT access_key FROM sales_channel WHERE id = UNHEX(:id)',
            ['id' => static::salesChannelId()],
        );
    }

    private function contextPersister(): SalesChannelContextPersister
    {
        // not a public service; the public context switch route holds it (possibly under decorators)
        $route = static::service(ContextSwitchRoute::class);
        while (!(new \ReflectionObject($route))->hasProperty('contextPersister') && $route instanceof AbstractContextSwitchRoute) {
            $route = $route->getDecorated();
        }
        $persister = $this->property($route, 'contextPersister');
        \assert($persister instanceof SalesChannelContextPersister);

        return $persister;
    }

    /**
     * @return list<string>
     */
    private function foundOrders(): array
    {
        $ids = [];
        foreach ($this->ordersOf as $customerId => $after) {
            array_push($ids, ...static::service(Connection::class)->fetchFirstColumn(
                'SELECT LOWER(HEX(o.id)) FROM `order` o
                 INNER JOIN order_customer oc ON oc.order_id = o.id AND oc.order_version_id = o.version_id
                 WHERE o.version_id = UNHEX(:live) AND o.auto_increment > :after AND oc.customer_id = UNHEX(:customer)',
                ['live' => \Shopware\Core\Defaults::LIVE_VERSION, 'after' => $after, 'customer' => $customerId],
            ));
        }

        /** @var list<string> $ids */
        return $ids;
    }

    private function deleteCartsAndContexts(): void
    {
        if ($this->cartTokens === [] && $this->tokens === []) {
            return;
        }
        // the persister directly: CartService::deleteCart() would persist a new context
        $persister = $this->property(static::service(CartService::class), 'persister');
        \assert($persister instanceof AbstractCartPersister);
        $context = $this->context();
        foreach ([...$this->cartTokens, ...array_keys($this->tokens)] as $token) {
            $persister->delete((string) $token, $context);
        }
        foreach ($this->tokens as $token => $customerId) {
            $this->contextPersister()->delete((string) $token, static::salesChannelId(), $customerId);
        }
    }

    private function restoreSettings(): void
    {
        $config = static::service(SystemConfigService::class);
        foreach ($this->previousSettings as $key => $value) {
            if ($value === null) {
                $config->delete($key, static::salesChannelId());
            } else {
                $config->set($key, $value, static::salesChannelId());
            }
        }
    }
}
