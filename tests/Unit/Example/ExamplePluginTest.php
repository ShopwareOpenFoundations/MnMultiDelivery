<?php declare(strict_types=1);

namespace Mn\MultiDelivery\Tests\Unit\Example;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Mn\MultiDelivery\Cart\DeliveryPlan;
use Mn\MultiDelivery\Event\DeliveryAllocationEvent;
use Mn\MultiDelivery\Event\SplitOrderConvertedEvent;
use Mn\MultiDelivery\Strategy\Allocation;
use Mn\MultiDelivery\Strategy\DeliveryGroup;
use Mn\MultiDelivery\Tests\Fixtures;
use Mn\MultiDeliveryExample\Blocker\PreorderBlocker;
use Mn\MultiDeliveryExample\Policy\ShipSeparatelyPolicy;
use Mn\MultiDeliveryExample\Strategy\BulkyGoodsStrategy;
use Mn\MultiDeliveryExample\Subscriber\ErpShipmentReference;
use Mn\MultiDeliveryExample\Subscriber\KeepGiftCardsWithFirstDelivery;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryInformation;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Test\Generator;

/**
 * The example project plugin, built only on the public extension points.
 */
#[CoversNothing]
class ExamplePluginTest extends TestCase
{
    public function testBulkyItemsShipByFreight(): void
    {
        $sofa = Fixtures::root('sofa', 1);
        $sofa->lineItem->setDeliveryInformation(new DeliveryInformation(10, 45.0, false));
        $lamp = Fixtures::root('lamp', 2);
        $lamp->lineItem->setDeliveryInformation(new DeliveryInformation(10, 2.0, false));

        $allocation = (new BulkyGoodsStrategy())->allocate(['sofa' => $sofa, 'lamp' => $lamp], new DeliveryPlan(true, 'bulky'), Generator::generateSalesChannelContext());

        static::assertSame(['freight' => 1], $allocation->quantities['sofa']);
        static::assertSame(['parcel' => 2], $allocation->quantities['lamp']);
    }

    public function testGiftCardsMoveToTheFirstDelivery(): void
    {
        $card = Fixtures::root('card', 1);
        $card->lineItem->setPayloadValue('productNumber', 'GIFT-CARD');
        $event = new DeliveryAllocationEvent(
            new Allocation([new DeliveryGroup('parcel'), new DeliveryGroup('freight')], ['card' => ['freight' => 1]]),
            ['card' => $card],
            'bulky',
            new DeliveryPlan(true, 'bulky'),
            new Cart('token'),
            Generator::generateSalesChannelContext(),
        );

        (new KeepGiftCardsWithFirstDelivery())->onAllocation($event);

        static::assertSame(['parcel' => 1], $event->getAllocation()->quantities['card']);
    }

    public function testPreordersBlockTheSplit(): void
    {
        $cart = new Cart('token');
        $item = new LineItem('ps6', LineItem::PRODUCT_LINE_ITEM_TYPE, 'ps6', 1);
        $item->setPayloadValue('customFields', ['example_preorder' => true]);
        $cart->add($item);

        static::assertSame('preorder', (new PreorderBlocker())->blockReason($cart, Generator::generateSalesChannelContext(), new CartBehavior()));
    }

    public function testDangerousGoodsShipSeparately(): void
    {
        $cart = new Cart('token');
        $cart->add(new LineItem('paint', LineItem::PRODUCT_LINE_ITEM_TYPE, 'paint', 1));
        $cart->add(new LineItem('brush', LineItem::PRODUCT_LINE_ITEM_TYPE, 'brush', 2));
        $cart->add(new LineItem('voucher', LineItem::PROMOTION_LINE_ITEM_TYPE, 'voucher', 1));
        $policy = new ShipSeparatelyPolicy();
        $context = Generator::generateSalesChannelContext();

        static::assertSame([], $policy->separationKeys($cart, $context), 'inert without the custom field');

        $paint = $cart->get('paint');
        static::assertNotNull($paint);
        $paint->setPayloadValue('customFields', ['example_ship_separately' => true]);

        static::assertSame(['paint' => 'separate', 'brush' => 'regular'], $policy->separationKeys($cart, $context));
    }

    public function testEveryDeliveryGetsAnErpReference(): void
    {
        $event = new SplitOrderConvertedEvent(
            ['deliveries' => [['customFields' => ['mn_multi_delivery' => ['group' => 'parcel']]], ['customFields' => ['mn_multi_delivery' => ['group' => 'freight']]]]],
            new Cart('token'),
            Generator::generateSalesChannelContext(),
        );

        (new ErpShipmentReference())->onConverted($event);

        static::assertSame(['SHIP-PARCEL-1', 'SHIP-FREIGHT-2'], array_map(
            static fn (array $delivery) => $delivery['customFields']['example_erp_shipment'],
            $event->getConvertedCart()['deliveries'],
        ));
    }

    /**
     * The example may only use what the compatibility policy promises: every class of this plugin it
     * imports carries the public docblock and is listed in docs/compatibility.md, and so is every tag.
     *
     * Imports are read with plain, aliased (`as`) and group (`{…}`) syntax; any other reference to this
     * plugin's namespace (fully qualified names in code, class names in strings) fails the test, so it
     * has to become an import first. Limits: only the example's PHP files are read (not Twig, snippets or
     * JS), only tags set with `->tag('mn.multi_delivery.…')` are found, and a class is "listed" when its
     * name relative to `Mn\MultiDelivery\` appears in backticks somewhere in compatibility.md.
     */
    public function testTheExampleUsesOnlyPublicApi(): void
    {
        $root = \dirname(__DIR__, 3);
        $policy = (string) file_get_contents($root . '/docs/compatibility.md');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/examples/MnMultiDeliveryExample/src', \FilesystemIterator::SKIP_DOTS));

        $classes = [];
        $tags = [];
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            preg_match_all('/^use\s+(Mn\\\\MultiDelivery\\\\[^;]+);/m', $code, $uses);
            foreach ($uses[1] as $use) {
                $classes = [...$classes, ...self::importedClasses($use)];
            }
            $rest = (string) preg_replace('/^use\s+Mn\\\\MultiDelivery\\\\[^;]+;/m', '', $code);
            static::assertDoesNotMatchRegularExpression('/Mn\\\\+MultiDelivery\\\\+/', $rest, $file->getPathname() . ' refers to this plugin outside an import; import the class so this test can check it.');
            preg_match_all('/->tag\(\'(mn\.multi_delivery\.[a-z_]+)\'/', $code, $tagged);
            $tags = [...$tags, ...$tagged[1]];
        }

        static::assertNotEmpty($classes, 'The example imports no class of this plugin; the pattern is broken.');
        static::assertNotEmpty($tags, 'The example uses no service tag of this plugin; the pattern is broken.');
        foreach (array_unique($classes) as $class) {
            if (!class_exists($class) && !interface_exists($class)) {
                static::fail($class . ' is used by the example but does not exist.');
            }
            $doc = (string) (new \ReflectionClass($class))->getDocComment();
            static::assertStringContainsString('Public API: stable within a major version', $doc, $class . ' is used by the example but not marked public.');
            $listed = substr($class, \strlen('Mn\\MultiDelivery\\'));
            static::assertStringContainsString('`' . $listed . '`', $policy, $class . ' is used by the example but not listed in docs/compatibility.md as `' . $listed . '`.');
        }
        foreach (array_unique($tags) as $tag) {
            static::assertStringContainsString('`' . $tag . '`', $policy, 'Tag ' . $tag . ' is used by the example but not listed in docs/compatibility.md.');
        }
    }

    /**
     * @return list<string> fully qualified class names of one use statement (without "use" and ";")
     */
    private static function importedClasses(string $use): array
    {
        $use = trim((string) preg_replace('/\s+/', ' ', $use));
        $open = strpos($use, '{');
        if ($open === false) {
            return [trim((string) preg_replace('/ as \w+$/i', '', $use))];
        }
        $prefix = rtrim(substr($use, 0, $open));
        $classes = [];
        foreach (explode(',', trim(substr($use, $open + 1), " }")) as $member) {
            $member = trim((string) preg_replace('/ as \w+$/i', '', trim($member)));
            if ($member !== '') {
                $classes[] = $prefix . $member;
            }
        }

        return $classes;
    }
}
