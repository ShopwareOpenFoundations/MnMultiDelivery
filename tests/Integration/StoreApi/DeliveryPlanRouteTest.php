<?php declare(strict_types=1);

namespace Mn\MultiDelivery\Tests\Integration\StoreApi;

use Doctrine\DBAL\Connection;
use Mn\MultiDelivery\Cart\Error\DeliveryAddressBlockedError;
use Mn\MultiDelivery\Tests\Integration\IntegrationTestCase;

/**
 * The Store API of the delivery planner (src/Resources/Schema/StoreApi), through
 * real requests: GET /store-api/checkout/multi-delivery and every action of
 * POST /store-api/checkout/multi-delivery/{action}. Each test checks the
 * documented response and at least one refused input with the outcome the
 * schema descriptions document (a refused input answers 200 with the
 * recalculated cart and leaves the plan as it was).
 *
 * Data: the seed customer (logged in with a context token of its own), the
 * seed products MD-CI-PLENTY (MN_MULTI_DELIVERY_PRODUCT_ID) and MD-CI-FEW
 * (stock 2, so the availability rule splits it into "now" and "later"), the
 * seed customer's addresses. Every setting the tests rely on is persisted
 * with setSetting() and restored afterwards; the context and its cart are
 * deleted in tearDown.
 */
class DeliveryPlanRouteTest extends IntegrationTestCase
{
    private const PATH = '/store-api/checkout/multi-delivery';
    private const SCHEMA = __DIR__ . '/../../../src/Resources/Schema/StoreApi/components/schemas/MnMultiDelivery.json';
    private const BUILT_IN = ['manual', 'availability', 'deliveryTime', 'warehouse'];

    /**
     * Maps (schema type object) that arrive as [] when empty: PHP encodes an
     * empty array as a JSON list. Found by running every test with a check
     * that logged each such case; anywhere else an object must be a JSON
     * object, and these must be one when they hold anything.
     * "*" stands for a key of additionalProperties.
     */
    private const EMPTY_MAPS_AS_LISTS = ['plan.groups', 'plan.assignments', 'plan.assignments.*', 'plan.adjustments'];

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = [
            'enabled' => true,
            'blockedPaymentHandlers' => '',
            'strategies' => ['manual', 'availability', 'deliveryTime'],
            'defaultStrategy' => 'manual',
            'autoSplit' => false,
            'countryMode' => 'sameCountry',
            'extraDeliveryCosts' => 'each',
        ];
        foreach ($settings as $key => $value) {
            $this->setSetting($key, $value);
        }
        $this->token = $this->loggedInToken(static::env('MN_MULTI_DELIVERY_CUSTOMER_ID'));
    }

    public function testStateHasEveryDocumentedPropertyAndNeedsACustomer(): void
    {
        $this->addProduct(static::env('MN_MULTI_DELIVERY_PRODUCT_ID'), 2);

        // state() checks every response against MnMultiDelivery.json
        $state = $this->state();

        static::assertNotEmpty(self::schemas()['MnMultiDelivery']['required']);
        static::assertNull($state['blockReason']);
        // the built-in rules the setting allows; other plugins' rules are always offered (ADR-0010)
        static::assertSame(['manual', 'availability', 'deliveryTime'], array_values(array_intersect($state['strategies'], self::BUILT_IN)));
        static::assertNotContains('warehouse', $state['strategies']);
        static::assertSame('manual', $state['strategy']);
        static::assertFalse($state['plan']['enabled']);
        // the address policies (countryMode sameCountry): the two home addresses, not the one abroad
        static::assertCount(2, $state['addressIds']);
        static::assertNotContains(static::env('MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID'), $state['addressIds']);

        // Refused: no customer. Shopware's login check answers before the route.
        $error = static::json($this->storeApi('GET', self::PATH), 403);
        static::assertSame('FRAMEWORK__ROUTING_CUSTOMER_NOT_LOGGED_IN', $error['errors'][0]['code'] ?? null);

        // An action that isn't in the list doesn't match the route.
        static::assertSame(404, $this->storeApi('POST', self::PATH . '/split-everything', [], $this->token)->getStatusCode());
    }

    public function testToggleTurnsTheSplitOnAndAMissingValueCountsAsOff(): void
    {
        $this->setSetting('defaultStrategy', 'availability');
        [$few, $stock] = $this->fewProduct();
        $this->addProduct($few, $stock + 1);

        $cart = $this->change('toggle', ['enabled' => true]);

        static::assertSame(['now' => $stock, 'later' => 1], $this->distribution($cart, $few));
        static::assertTrue($this->state()['plan']['enabled']);

        // Refused: no "enabled" is taken as false.
        $cart = $this->change('toggle');

        static::assertCount(1, $cart['deliveries']);
        static::assertFalse($this->state()['plan']['enabled']);
    }

    public function testStrategyChoosesAnOfferedRuleOnly(): void
    {
        [$few, $stock] = $this->fewProduct();
        $this->addProduct($few, $stock + 1);
        $this->change('toggle', ['enabled' => true]);

        $cart = $this->change('strategy', ['strategy' => 'availability']);

        static::assertSame(['now' => $stock, 'later' => 1], $this->distribution($cart, $few));
        static::assertSame('availability', $this->state()['strategy']);

        // Refused: a rule not in "strategies" (the setting leaves out warehouse), and an unknown one.
        foreach (['warehouse', 'no-such-rule'] as $refused) {
            $cart = $this->change('strategy', ['strategy' => $refused]);

            static::assertSame(['now' => $stock, 'later' => 1], $this->distribution($cart, $few), $refused);
            static::assertSame('availability', $this->state()['plan']['strategy'], $refused);
        }
    }

    public function testGroupStoresAddressOfAShownDeliveryOnly(): void
    {
        $product = static::env('MN_MULTI_DELIVERY_PRODUCT_ID');
        $this->addProduct($product, 2);
        $this->manualSplit($product, 1);
        $otherHome = $this->otherHomeAddress();

        $cart = $this->change('group', ['groupId' => 'delivery-2', 'addressId' => $otherHome]);

        static::assertSame(['main' => 1, 'delivery-2' => 1], $this->distribution($cart, $product));
        static::assertSame($otherHome, $this->delivery($cart, 'delivery-2')['location']['address']['id'] ?? null);
        static::assertSame(['addressId' => $otherHome, 'shippingMethodId' => null], $this->state()['plan']['groups']['delivery-2'] ?? null);
        static::assertSame([], $this->errorKeys($cart));

        // Refused: a group id the planner doesn't show stores nothing.
        $before = $this->state()['plan'];
        $this->change('group', ['groupId' => 'delivery-9', 'addressId' => $otherHome]);
        static::assertSame($before, $this->state()['plan']);

        // Refused: an id that isn't 32-character lowercase hex is stored as null.
        $this->change('group', ['groupId' => 'delivery-2', 'addressId' => strtoupper($otherHome)]);
        static::assertSame(['addressId' => null, 'shippingMethodId' => null], $this->state()['plan']['groups']['delivery-2'] ?? null);

        // Stored, but reported: an address the policies reject (abroad, countryMode sameCountry).
        $abroad = static::env('MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID');
        $cart = $this->change('group', ['groupId' => 'delivery-2', 'addressId' => $abroad]);
        static::assertSame($abroad, $this->state()['plan']['groups']['delivery-2']['addressId'] ?? null);
        static::assertContains(DeliveryAddressBlockedError::KEY, $this->errorKeys($cart));
    }

    public function testAddGroupAddsUpToFiveDeliveries(): void
    {
        $product = static::env('MN_MULTI_DELIVERY_PRODUCT_ID');
        $this->addProduct($product, 2);
        $this->manualSplit($product, 1);

        $cart = $this->change('add-group');

        static::assertSame(['main' => 1, 'delivery-2' => 1], $this->distribution($cart, $product));
        $state = $this->state();
        static::assertSame(['delivery-2', 'delivery-3'], $state['manualGroups']);
        static::assertSame(['main', 'delivery-2', 'delivery-3'], $state['moveTargets']);

        for ($i = 0; $i < 3; ++$i) {
            $this->change('add-group');
        }
        $five = ['delivery-2', 'delivery-3', 'delivery-4', 'delivery-5', 'delivery-6'];
        static::assertSame($five, $this->state()['manualGroups']);

        // Refused: a sixth added delivery.
        $cart = $this->change('add-group');

        static::assertSame($five, $this->state()['manualGroups']);
        static::assertSame(['main' => 1, 'delivery-2' => 1], $this->distribution($cart, $product));
    }

    public function testRemoveGroupRemovesAnAddedDeliveryOnly(): void
    {
        $product = static::env('MN_MULTI_DELIVERY_PRODUCT_ID');
        $this->addProduct($product, 3);
        $this->manualSplit($product, 1);
        $this->change('add-group');
        $this->change('move', ['lineItemId' => $product, 'fromGroupId' => 'main', 'toGroupId' => 'delivery-3', 'quantity' => 1]);
        $this->change('group', ['groupId' => 'main', 'addressId' => $this->otherHomeAddress()]);
        $this->change('group', ['groupId' => 'delivery-2', 'addressId' => $this->otherHomeAddress()]);

        // Refused: ids that aren't deliveries the customer added (main, unknown).
        $before = $this->state()['plan'];
        static::assertArrayHasKey('main', $before['groups'], 'the first delivery has its own address');
        foreach (['main', 'delivery-9'] as $refused) {
            $cart = $this->change('remove-group', ['groupId' => $refused]);

            static::assertSame($before, $this->state()['plan'], $refused);
            static::assertSame(['main' => 1, 'delivery-2' => 1, 'delivery-3' => 1], $this->distribution($cart, $product), $refused);
        }

        $cart = $this->change('remove-group', ['groupId' => 'delivery-2']);

        // its item goes back to the first delivery, its settings go with it
        static::assertSame(['main' => 2, 'delivery-3' => 1], $this->distribution($cart, $product));
        $plan = $this->state()['plan'];
        static::assertSame(['delivery-3'], $plan['manualGroups']);
        static::assertArrayNotHasKey('delivery-2', $plan['groups']);
        static::assertSame($before['groups']['main'], $plan['groups']['main']);

        // Refused: a delivery of an automatic rule (availability splits MD-CI-FEW into now and later).
        [$few, $stock] = $this->fewProduct();
        $this->addProduct($few, $stock + 1);
        $cart = $this->change('strategy', ['strategy' => 'availability']);
        static::assertSame(['now' => $stock, 'later' => 1], $this->distribution($cart, $few));
        $this->change('group', ['groupId' => 'now', 'addressId' => $this->otherHomeAddress()]);
        $before = $this->state()['plan'];
        static::assertArrayHasKey('now', $before['groups'], 'the automatic delivery has its own address');

        $cart = $this->change('remove-group', ['groupId' => 'now']);

        static::assertSame($before, $this->state()['plan']);
        static::assertSame(['now' => $stock, 'later' => 1], $this->distribution($cart, $few));
    }

    public function testMoveMovesCappedQuantitiesToAShownTarget(): void
    {
        $product = static::env('MN_MULTI_DELIVERY_PRODUCT_ID');
        $this->addProduct($product, 4);
        $this->change('toggle', ['enabled' => true]);
        $this->change('add-group');

        $cart = $this->change('move', ['lineItemId' => $product, 'fromGroupId' => 'main', 'toGroupId' => 'delivery-2', 'quantity' => 1]);

        static::assertSame(['main' => 3, 'delivery-2' => 1], $this->distribution($cart, $product));
        static::assertSame([$product => ['delivery-2' => 1]], $this->state()['plan']['assignments']);

        // Refused: a target not in moveTargets, a delivery that doesn't hold the item,
        // the same delivery, an unknown line item: the distribution stays.
        $before = $this->state()['plan'];
        $refused = [
            ['lineItemId' => $product, 'fromGroupId' => 'main', 'toGroupId' => 'delivery-9', 'quantity' => 1],
            ['lineItemId' => $product, 'fromGroupId' => 'delivery-3', 'toGroupId' => 'main', 'quantity' => 1],
            ['lineItemId' => $product, 'fromGroupId' => 'main', 'toGroupId' => 'main', 'quantity' => 1],
            ['lineItemId' => str_repeat('0', 32), 'fromGroupId' => 'main', 'toGroupId' => 'delivery-2', 'quantity' => 1],
        ];
        foreach ($refused as $body) {
            $cart = $this->change('move', $body);

            static::assertSame(['main' => 3, 'delivery-2' => 1], $this->distribution($cart, $product), json_encode($body, \JSON_THROW_ON_ERROR));
            static::assertSame($before, $this->state()['plan']);
        }

        // More than the delivery holds is capped; a missing quantity moves all of it.
        $this->change('move', ['lineItemId' => $product, 'fromGroupId' => 'delivery-2', 'toGroupId' => 'main', 'quantity' => 50]);
        static::assertSame([$product => []], $this->state()['plan']['assignments']);
        $this->change('move', ['lineItemId' => $product, 'fromGroupId' => 'main', 'toGroupId' => 'delivery-2']);
        static::assertSame([$product => ['delivery-2' => 4]], $this->state()['plan']['assignments']);
    }

    public function testResetDropsTheAdjustmentsOfTheActiveRuleOnly(): void
    {
        $this->setSetting('defaultStrategy', 'availability');
        [$few, $stock] = $this->fewProduct();
        $this->addProduct($few, $stock + 1);
        $this->change('toggle', ['enabled' => true]);
        $this->change('move', ['lineItemId' => $few, 'fromGroupId' => 'now', 'toGroupId' => 'later', 'quantity' => 1]);
        static::assertTrue($this->state()['adjusted']);

        // Refused: adjustments of another rule stay when the active rule is reset.
        $this->change('strategy', ['strategy' => 'deliveryTime']);
        $adjustments = $this->state()['plan']['adjustments'];
        static::assertArrayHasKey('availability', $adjustments);
        $this->change('reset');
        static::assertSame($adjustments, $this->state()['plan']['adjustments']);

        $this->change('strategy', ['strategy' => 'availability']);
        $cart = $this->change('reset');

        static::assertSame(['now' => $stock, 'later' => 1], $this->distribution($cart, $few));
        $state = $this->state();
        static::assertFalse($state['adjusted']);
        static::assertArrayNotHasKey('availability', $state['plan']['adjustments']);
    }

    /**
     * Manual rule, splitting on, one added delivery holding $quantity of the item.
     */
    private function manualSplit(string $product, int $quantity): void
    {
        $this->change('toggle', ['enabled' => true]);
        $this->change('add-group');
        $cart = $this->change('move', ['lineItemId' => $product, 'fromGroupId' => 'main', 'toGroupId' => 'delivery-2', 'quantity' => $quantity]);
        static::assertSame($quantity, $this->distribution($cart, $product)['delivery-2'] ?? null);
    }

    /**
     * The planner state now (a new request on every call).
     *
     * @phpstan-impure
     *
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $response = $this->storeApi('GET', self::PATH, [], $this->token);
        $state = static::json($response);
        // decoded once more with objects as stdClass, so an empty map ({}) and an empty list ([]) differ
        $strict = json_decode((string) $response->getContent(), false, 512, \JSON_THROW_ON_ERROR);
        self::assertMatchesSchema($strict, ['$ref' => '#/components/schemas/MnMultiDelivery'], 'state', '');

        return $state;
    }

    /**
     * @return array<string, mixed> components.schemas of MnMultiDelivery.json
     */
    private static function schemas(): array
    {
        static $schemas = null;
        if ($schemas === null) {
            $file = json_decode((string) file_get_contents(self::SCHEMA), true, 512, \JSON_THROW_ON_ERROR);
            static::assertIsArray($file);
            $schemas = $file['components']['schemas'];
            static::assertIsArray($schemas);
        }

        return $schemas;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed> the cart of the response
     *
     * @phpstan-impure
     */
    private function change(string $action, array $body = []): array
    {
        $cart = static::json($this->storeApi('POST', self::PATH . '/' . $action, $body, $this->token));
        static::assertSame('cart', $cart['apiAlias'] ?? null, $action);

        return $cart;
    }

    private function addProduct(string $productId, int $quantity): void
    {
        $cart = static::json($this->storeApi('POST', '/store-api/checkout/cart/line-item', ['items' => [
            ['id' => $productId, 'referencedId' => $productId, 'type' => 'product', 'quantity' => $quantity],
        ]], $this->token));
        static::assertSame($quantity, $cart['lineItems'][0]['quantity'] ?? null, (string) json_encode($cart['errors'] ?? null));
    }

    /**
     * The seed's MD-CI-FEW and its stock (two after every seed run).
     *
     * @return array{string, int}
     */
    private function fewProduct(): array
    {
        $row = static::service(Connection::class)->fetchAssociative(
            'SELECT LOWER(HEX(id)) id, stock FROM product WHERE product_number = :number AND version_id = UNHEX(:live)',
            ['number' => 'MD-CI-FEW', 'live' => \Shopware\Core\Defaults::LIVE_VERSION],
        );
        static::assertIsArray($row, 'MD-CI-FEW is missing: run tests/ci/seed.php');
        static::assertGreaterThanOrEqual(2, (int) $row['stock'], 'MD-CI-FEW needs a stock of at least 2: run tests/ci/seed.php');

        return [(string) $row['id'], (int) $row['stock']];
    }

    /**
     * The seed customer's home address that isn't the default shipping address.
     */
    private function otherHomeAddress(): string
    {
        $id = static::service(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(a.id)) FROM customer_address a INNER JOIN customer c ON c.id = a.customer_id
             WHERE c.id = UNHEX(:customer) AND a.id <> c.default_shipping_address_id AND a.id <> UNHEX(:abroad)
             ORDER BY a.created_at, a.id LIMIT 1',
            ['customer' => static::env('MN_MULTI_DELIVERY_CUSTOMER_ID'), 'abroad' => static::env('MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID')],
        );
        static::assertIsString($id, 'the seed customer has a second home address');

        return $id;
    }

    /**
     * Quantity of a line item per delivery group. Every delivery of a split
     * cart carries extensions.mnDeliveryGroup.groupId; an unsplit cart has
     * one delivery without it ("main").
     *
     * @param array<string, mixed> $cart
     *
     * @return array<string, int>
     */
    private function distribution(array $cart, string $lineItemId): array
    {
        $deliveries = $cart['deliveries'];
        static::assertIsArray($deliveries);
        $quantities = [];
        foreach ($deliveries as $delivery) {
            $groupId = $delivery['extensions']['mnDeliveryGroup']['groupId'] ?? null;
            if (\count($deliveries) > 1) {
                static::assertIsString($groupId, 'every delivery of a split cart carries extensions.mnDeliveryGroup.groupId');
            }
            $groupId ??= 'main';
            foreach ($delivery['positions'] as $position) {
                if (($position['identifier'] ?? null) === $lineItemId) {
                    $quantities[$groupId] = ($quantities[$groupId] ?? 0) + (int) $position['quantity'];
                }
            }
        }

        return $quantities;
    }

    /**
     * @param array<string, mixed> $cart
     *
     * @return array<string, mixed>
     */
    private function delivery(array $cart, string $groupId): array
    {
        foreach ($cart['deliveries'] as $delivery) {
            if (($delivery['extensions']['mnDeliveryGroup']['groupId'] ?? null) === $groupId) {
                return $delivery;
            }
        }
        static::fail('No delivery ' . $groupId);
    }

    /**
     * @param array<string, mixed> $cart
     *
     * @return list<string>
     */
    private function errorKeys(array $cart): array
    {
        return array_values(array_map(static fn (array $error): string => (string) ($error['messageKey'] ?? ''), (array) $cart['errors']));
    }

    /**
     * A small JSON-schema check for the keywords the plugin's schema uses:
     * $ref (to components), type (also a list), enum, pattern, required,
     * properties, additionalProperties, items. $value is decoded with JSON
     * objects as stdClass. $shape is $path with "*" for additionalProperties
     * keys and "[]" for list items (see EMPTY_MAPS_AS_LISTS).
     *
     * @param array<string, mixed> $schema
     */
    private static function assertMatchesSchema(mixed $value, array $schema, string $path, string $shape): void
    {
        if (isset($schema['$ref'])) {
            $name = substr((string) $schema['$ref'], \strlen('#/components/schemas/'));
            static::assertArrayHasKey($name, self::schemas(), $path . ': $ref');
            $schema = self::schemas()[$name];
        }

        if (isset($schema['type'])) {
            $types = (array) $schema['type'];
            $matches = array_filter($types, static fn (string $type): bool => match ($type) {
                'null' => $value === null,
                'string' => \is_string($value),
                'integer' => \is_int($value),
                'number' => \is_int($value) || \is_float($value),
                'boolean' => \is_bool($value),
                'array' => \is_array($value),
                'object' => $value instanceof \stdClass || ($value === [] && \in_array(ltrim($shape, '.'), self::EMPTY_MAPS_AS_LISTS, true)),
                default => false,
            });
            static::assertNotEmpty($matches, $path . ': expected ' . implode('|', $types) . ', got ' . get_debug_type($value));
        }
        if (isset($schema['enum'])) {
            static::assertContains($value, $schema['enum'], $path);
        }
        if (isset($schema['pattern']) && \is_string($value)) {
            static::assertMatchesRegularExpression('~' . $schema['pattern'] . '~', $value, $path);
        }
        if ($value instanceof \stdClass) {
            $properties = get_object_vars($value);
            foreach ($schema['required'] ?? [] as $property) {
                static::assertArrayHasKey($property, $properties, $path . ': required property ' . $property);
            }
            foreach ($schema['properties'] ?? [] as $property => $propertySchema) {
                if (\array_key_exists($property, $properties)) {
                    self::assertMatchesSchema($properties[$property], $propertySchema, $path . '.' . $property, $shape . '.' . $property);
                }
            }
            if (isset($schema['additionalProperties']) && \is_array($schema['additionalProperties'])) {
                foreach (array_diff_key($properties, $schema['properties'] ?? []) as $key => $item) {
                    self::assertMatchesSchema($item, $schema['additionalProperties'], $path . '.' . $key, $shape . '.*');
                }
            }
        }
        if (isset($schema['items']) && \is_array($value)) {
            foreach ($value as $index => $item) {
                self::assertMatchesSchema($item, $schema['items'], $path . '[' . $index . ']', $shape . '[]');
            }
        }
    }
}
