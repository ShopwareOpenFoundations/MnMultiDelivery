<?php declare(strict_types=1);

/*
 * Test data for the integration tests, in a shop with the plugin active
 * (a fresh CI shop or a local test shop). Idempotent: rows are looked up by
 * fixed numbers and technical names, only what's missing is created, and the
 * seeded products get their stock and tax back on every run. Running it twice
 * prints the same values and adds no rows.
 *
 * In the first storefront sales channel it ensures:
 *
 * - a second country ("abroad"): the first active, shippable country of AT,
 *   NL, FR, BE other than the sales channel's own country, assigned to it;
 * - the tax "MD CI standard" (rate of the shop's first tax) with a tax rule
 *   for the abroad country at a different rate; the seeded products use it;
 * - two products: MD-CI-PLENTY (50 in stock) and MD-CI-FEW (2 in stock,
 *   restock time 5 days);
 * - an active offline payment method (invoice, else prepayment) and an active
 *   shipping method whose availability rule matches both countries, both
 *   assigned to the sales channel;
 * - the customer MD-CI-1 with two home addresses and a third one abroad.
 *
 * It needs no theme, domain or language beyond what a fresh installation has.
 * It prints the variables the integration tests read as KEY=value lines, and
 * only after every fixture exists (append them to $GITHUB_ENV, or export them):
 *
 *   php tests/ci/seed.php /path/to/shopware >> "$GITHUB_ENV"
 *
 *   MN_MULTI_DELIVERY_SALES_CHANNEL_ID   the first storefront sales channel
 *   MN_MULTI_DELIVERY_CUSTOMER_ID        the customer MD-CI-1
 *   MN_MULTI_DELIVERY_PRODUCT_ID         MD-CI-PLENTY
 *   MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID  the customer's address abroad
 *   MN_MULTI_DELIVERY_PAYMENT_METHOD_ID  the offline payment method
 *
 * A fixture that can't be created ends the seed with a message on stderr and
 * exit code 1; nothing is printed to stdout then.
 */

use Doctrine\DBAL\Connection;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\InvoicePayment;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PrePayment;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Kernel\KernelFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Symfony\Component\Dotenv\Dotenv;

$root = $argv[1] ?? dirname(__DIR__, 5);
$classLoader = require $root . '/vendor/autoload.php';
// errors to the log, not into $GITHUB_ENV with the output
ini_set('display_errors', 'stderr');
// a Shopware checkout in CI has no .env: the variables come from the environment
if (is_file($root . '/.env') || is_file($root . '/.env.dist')) {
    (new Dotenv())->usePutenv()->bootEnv($root . '/.env');
}

final class SeedFailed extends RuntimeException
{
}

/** Abroad candidates in order of preference, with a standard VAT rate for the tax rule. */
const MD_CI_ABROAD = ['AT' => 20.0, 'NL' => 21.0, 'FR' => 20.0, 'BE' => 21.0];
/** A plausible address per candidate (DAL writes don't check postal codes; the storefront does). */
const MD_CI_ABROAD_ADDRESS = [
    'AT' => ['street' => 'Testgasse 3', 'zipcode' => '1010', 'city' => 'Wien'],
    'NL' => ['street' => 'Teststraat 3', 'zipcode' => '1012 AB', 'city' => 'Amsterdam'],
    'FR' => ['street' => '3 rue de Test', 'zipcode' => '75001', 'city' => 'Paris'],
    'BE' => ['street' => 'Teststraat 3', 'zipcode' => '1000', 'city' => 'Brussel'],
];
const MD_CI_TAX_NAME = 'MD CI standard';
const MD_CI_CUSTOMER_NUMBER = 'MD-CI-1';

try {
    $kernel = KernelFactory::create(environment: getenv('APP_ENV') ?: 'prod', debug: false, classLoader: $classLoader);
    assert($kernel instanceof Symfony\Component\HttpKernel\KernelInterface);
    $kernel->boot();
    $container = $kernel->getContainer();
    $connection = $container->get(Connection::class);
    assert($connection instanceof Connection);
    $context = Context::createCLIContext();

    $variables = seed($container, $connection, $context);
} catch (Throwable $e) {
    fwrite(STDERR, 'Seed failed: ' . $e->getMessage() . PHP_EOL);
    if (!$e instanceof SeedFailed) {
        fwrite(STDERR, $e->getTraceAsString() . PHP_EOL);
    }
    exit(1);
}

foreach ($variables as $key => $value) {
    echo $key . '=' . $value . PHP_EOL;
}

/**
 * @return array<string, string>
 */
function seed(Symfony\Component\DependencyInjection\ContainerInterface $container, Connection $connection, Context $context): array
{
    $hex = static fn (mixed $value, string $what): string => is_string($value) && $value !== ''
        ? strtolower($value)
        : throw new SeedFailed('Missing in the installation: ' . $what . '.');
    $repository = static function (string $entity) use ($container): EntityRepository {
        $repository = $container->get($entity . '.repository');
        assert($repository instanceof EntityRepository);

        return $repository;
    };

    $salesChannelId = $hex($connection->fetchOne(
        'SELECT LOWER(HEX(id)) FROM sales_channel WHERE type_id = UNHEX(:type) ORDER BY created_at LIMIT 1',
        ['type' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT],
    ), 'a storefront sales channel');
    $channel = $connection->fetchAssociative(
        'SELECT LOWER(HEX(country_id)) country_id, LOWER(HEX(customer_group_id)) customer_group_id,
                LOWER(HEX(shipping_method_id)) shipping_method_id
         FROM sales_channel WHERE id = UNHEX(:id)',
        ['id' => $salesChannelId],
    );
    assert(is_array($channel));
    $homeCountryId = $hex($channel['country_id'], 'the sales channel\'s country');

    // Abroad country: first active, shippable preference other than home; assigned to the channel.
    $candidates = $connection->fetchAllKeyValue(
        'SELECT iso, LOWER(HEX(id)) FROM country
         WHERE iso IN (:isos) AND active = 1 AND shipping_available = 1 AND id <> UNHEX(:home)',
        ['isos' => array_keys(MD_CI_ABROAD), 'home' => $homeCountryId],
        ['isos' => Doctrine\DBAL\ArrayParameterType::STRING],
    );
    $abroadIso = null;
    foreach (array_keys(MD_CI_ABROAD) as $iso) {
        if (isset($candidates[$iso])) {
            $abroadIso = $iso;
            break;
        }
    }
    if ($abroadIso === null) {
        throw new SeedFailed('No active, shippable country of ' . implode(', ', array_keys(MD_CI_ABROAD)) . ' other than the sales channel\'s country.');
    }
    $abroadCountryId = strtolower((string) $candidates[$abroadIso]);
    $repository('sales_channel')->update([[
        'id' => $salesChannelId,
        'countries' => [['id' => $homeCountryId], ['id' => $abroadCountryId]],
    ]], $context);

    // Own tax with a different rate abroad.
    $homeRate = (float) $connection->fetchOne('SELECT tax_rate FROM tax ORDER BY position, tax_rate DESC LIMIT 1');
    $abroadRate = MD_CI_ABROAD[$abroadIso];
    if (abs($abroadRate - $homeRate) < 0.001) {
        $abroadRate += 1.0;
    }
    $taxId = $connection->fetchOne('SELECT LOWER(HEX(id)) FROM tax WHERE name = :name ORDER BY created_at LIMIT 1', ['name' => MD_CI_TAX_NAME]);
    $taxId = is_string($taxId) ? $taxId : Uuid::randomHex();
    $ruleTypeId = $hex($connection->fetchOne(
        'SELECT LOWER(HEX(id)) FROM tax_rule_type WHERE technical_name = :name',
        ['name' => 'entire_country'],
    ), 'the tax rule type "entire_country"');
    $taxRuleId = $connection->fetchOne(
        'SELECT LOWER(HEX(id)) FROM tax_rule WHERE tax_id = UNHEX(:tax) AND country_id = UNHEX(:country) AND tax_rule_type_id = UNHEX(:type) LIMIT 1',
        ['tax' => $taxId, 'country' => $abroadCountryId, 'type' => $ruleTypeId],
    );
    $repository('tax')->upsert([[
        'id' => $taxId,
        'name' => MD_CI_TAX_NAME,
        'taxRate' => $homeRate,
        'position' => 100,
        'rules' => [[
            'id' => is_string($taxRuleId) ? $taxRuleId : Uuid::randomHex(),
            'taxRuleTypeId' => $ruleTypeId,
            'countryId' => $abroadCountryId,
            'taxRate' => $abroadRate,
        ]],
    ]], $context);

    // Products: looked up by number; stock, tax and visibility restored on every run.
    $deliveryTimeId = $hex($connection->fetchOne('SELECT LOWER(HEX(id)) FROM delivery_time ORDER BY min LIMIT 1'), 'a delivery time');
    $productIds = [];
    $products = [];
    foreach (['MD-CI-PLENTY' => 50, 'MD-CI-FEW' => 2] as $number => $stock) {
        $id = $connection->fetchOne('SELECT LOWER(HEX(id)) FROM product WHERE product_number = :number AND version_id = UNHEX(:version)', ['number' => $number, 'version' => Defaults::LIVE_VERSION]);
        $id = is_string($id) ? $id : Uuid::randomHex();
        $visibilityId = $connection->fetchOne(
            'SELECT LOWER(HEX(id)) FROM product_visibility WHERE product_id = UNHEX(:product) AND sales_channel_id = UNHEX(:channel)',
            ['product' => $id, 'channel' => $salesChannelId],
        );
        $productIds[$number] = $id;
        $products[] = [
            'id' => $id,
            'productNumber' => $number,
            'name' => 'CI ' . $number,
            'stock' => $stock,
            'restockTime' => 5,
            'active' => true,
            'isCloseout' => false,
            'taxId' => $taxId,
            'deliveryTimeId' => $deliveryTimeId,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 19.99, 'net' => round(19.99 / (1 + $homeRate / 100), 2), 'linked' => true]],
            'visibilities' => [['id' => is_string($visibilityId) ? $visibilityId : Uuid::randomHex(), 'salesChannelId' => $salesChannelId, 'visibility' => 30]],
        ];
    }
    $repository('product')->upsert($products, $context);

    // Offline payment method: invoice, else prepayment; assigned to the channel.
    $paymentMethods = $connection->fetchAllKeyValue(
        'SELECT handler_identifier, LOWER(HEX(id)) FROM payment_method WHERE active = 1 AND handler_identifier IN (:handlers)',
        ['handlers' => [InvoicePayment::class, PrePayment::class]],
        ['handlers' => Doctrine\DBAL\ArrayParameterType::STRING],
    );
    $paymentMethodId = $paymentMethods[InvoicePayment::class] ?? $paymentMethods[PrePayment::class]
        ?? throw new SeedFailed('No active invoice or prepayment method.');
    $paymentMethodId = strtolower((string) $paymentMethodId);
    $repository('sales_channel')->update([[
        'id' => $salesChannelId,
        'paymentMethods' => [['id' => $paymentMethodId]],
    ]], $context);

    // Customer: looked up by number; created with two home addresses.
    $salutationId = $hex($connection->fetchOne('SELECT LOWER(HEX(id)) FROM salutation ORDER BY salutation_key = \'not_specified\' DESC LIMIT 1'), 'a salutation');
    $customerId = $connection->fetchOne(
        'SELECT LOWER(HEX(id)) FROM customer WHERE customer_number = :number AND sales_channel_id = UNHEX(:channel) LIMIT 1',
        ['number' => MD_CI_CUSTOMER_NUMBER, 'channel' => $salesChannelId],
    );
    $address = static fn (string $countryId, string $street, string $zipcode, string $city): array => [
        'id' => Uuid::randomHex(),
        'salutationId' => $salutationId,
        'firstName' => 'Ci',
        'lastName' => 'Customer',
        'street' => $street,
        'zipcode' => $zipcode,
        'city' => $city,
        'countryId' => $countryId,
    ];
    if (!is_string($customerId)) {
        $customerId = Uuid::randomHex();
        $first = $address($homeCountryId, 'Teststraße 1', '10115', 'Berlin');
        // Older 6.7 releases still require a default payment method on the customer.
        $customerDefinition = $container->get(CustomerDefinition::class);
        assert($customerDefinition instanceof CustomerDefinition);
        $payment = $customerDefinition->getField('defaultPaymentMethodId') !== null ? ['defaultPaymentMethodId' => $paymentMethodId] : [];
        $repository('customer')->create([[
            'id' => $customerId,
            'salesChannelId' => $salesChannelId,
            'groupId' => $hex($channel['customer_group_id'], 'the sales channel\'s customer group'),
            'customerNumber' => MD_CI_CUSTOMER_NUMBER,
            'salutationId' => $salutationId,
            'firstName' => 'Ci',
            'lastName' => 'Customer',
            'email' => 'md-ci@example.com',
            'password' => 'shopware-ci',
            'defaultBillingAddressId' => $first['id'],
            'defaultShippingAddressId' => $first['id'],
            'addresses' => [$first, $address($homeCountryId, 'Beispielweg 2', '20095', 'Hamburg')],
            ...$payment,
        ]], $context);
    }
    $customerId = strtolower($customerId);

    // Third address, abroad.
    $abroad = MD_CI_ABROAD_ADDRESS[$abroadIso];
    $abroadAddressId = $connection->fetchOne(
        'SELECT LOWER(HEX(id)) FROM customer_address WHERE customer_id = UNHEX(:customer) AND country_id = UNHEX(:country) AND street = :street ORDER BY created_at LIMIT 1',
        ['customer' => $customerId, 'country' => $abroadCountryId, 'street' => $abroad['street']],
    );
    if (!is_string($abroadAddressId)) {
        $new = $address($abroadCountryId, $abroad['street'], $abroad['zipcode'], $abroad['city']);
        $repository('customer_address')->create([['customerId' => $customerId, ...$new]], $context);
        $abroadAddressId = $new['id'];
    }
    $abroadAddressId = strtolower($abroadAddressId);

    // Shipping method available in both countries (the shop's rules decide): the channel's
    // default first, then the other active ones by position; assigned to the channel.
    $shippingMethods = $connection->fetchAllAssociative(
        'SELECT LOWER(HEX(id)) id, LOWER(HEX(availability_rule_id)) rule_id FROM shipping_method WHERE active = 1
         ORDER BY id = UNHEX(:default) DESC, position, created_at',
        ['default' => (string) $channel['shipping_method_id']],
    );
    $rulesAt = static function (?string $addressId) use ($container, $connection, $customerId, $salesChannelId): array {
        $factory = $container->get(SalesChannelContextFactory::class);
        assert($factory instanceof SalesChannelContextFactory);
        $token = Uuid::randomHex();
        $options = [SalesChannelContextService::CUSTOMER_ID => $customerId];
        if ($addressId !== null) {
            $options[SalesChannelContextService::SHIPPING_ADDRESS_ID] = $addressId;
        }
        $salesChannelContext = $factory->create($token, $salesChannelId, $options);
        // Loading a cart evaluates the shop's rules for this context (as a request would).
        $cartService = $container->get(CartService::class);
        assert($cartService instanceof CartService);
        $cartService->getCart($token, $salesChannelContext);
        $cartService->deleteCart($salesChannelContext);
        // loading the cart persists a context for the customer; leave none behind
        $connection->executeStatement('DELETE FROM sales_channel_api_context WHERE token = :token', ['token' => $token]);

        return $salesChannelContext->getRuleIds();
    };
    $homeRules = $rulesAt(null);
    $abroadRules = $rulesAt($abroadAddressId);
    $shippingMethodId = null;
    foreach ($shippingMethods as $method) {
        $rule = $method['rule_id'];
        if ($rule === null || (\in_array($rule, $homeRules, true) && \in_array($rule, $abroadRules, true))) {
            $shippingMethodId = (string) $method['id'];
            break;
        }
    }
    if ($shippingMethodId === null) {
        throw new SeedFailed('No active shipping method whose availability rule matches both the home country and ' . $abroadIso . '.');
    }
    $repository('sales_channel')->update([[
        'id' => $salesChannelId,
        'shippingMethods' => [['id' => $shippingMethodId]],
    ]], $context);

    return [
        'MN_MULTI_DELIVERY_SALES_CHANNEL_ID' => $salesChannelId,
        'MN_MULTI_DELIVERY_CUSTOMER_ID' => $customerId,
        'MN_MULTI_DELIVERY_PRODUCT_ID' => $productIds['MD-CI-PLENTY'],
        'MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID' => $abroadAddressId,
        'MN_MULTI_DELIVERY_PAYMENT_METHOD_ID' => $paymentMethodId,
    ];
}
