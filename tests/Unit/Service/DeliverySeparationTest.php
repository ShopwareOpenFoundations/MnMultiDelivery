<?php declare(strict_types=1);

namespace Mn\MultiDelivery\Tests\Unit\Service;

use Mn\MultiDelivery\Policy\DeliverySeparationInterface;
use Mn\MultiDelivery\Service\DeliverySeparation;
use Mn\MultiDelivery\Strategy\Allocation;
use Mn\MultiDelivery\Strategy\DeliveryGroup;
use Mn\MultiDelivery\Tests\Fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;

#[CoversClass(DeliverySeparation::class)]
class DeliverySeparationTest extends TestCase
{
    public function testAGroupWithThreeKeysBecomesThreeGroups(): void
    {
        $roots = $this->roots(['a' => 1, 'b' => 2, 'c' => 1, 'd' => 3]);
        $keys = ['a' => 'k1', 'b' => 'k2', 'c' => 'k3', 'd' => 'k1'];
        $allocation = new Allocation([new DeliveryGroup('main', '1', false)], array_map(static fn ($root) => ['main' => $root->getQuantity()], $roots));

        $separated = (new DeliverySeparation())->separate($allocation, $roots, $keys);

        $k2 = 'main-' . substr(hash('sha256', 'k2'), 0, 8);
        $k3 = 'main-' . substr(hash('sha256', 'k3'), 0, 8);
        static::assertSame(['main', $k2, $k3], array_keys($separated->groups), 'the first item\'s key keeps the id; the others follow it');
        static::assertSame(['a' => ['main' => 1], 'b' => [$k2 => 2], 'c' => [$k3 => 1], 'd' => ['main' => 3]], $separated->quantities);
        static::assertSame('1', $separated->groups[$k2]->label, 'derived groups copy the label');
        static::assertFalse($separated->groups[$k2]->locked);

        $again = (new DeliverySeparation())->separate($allocation, $roots, $keys);
        static::assertSame(array_keys($separated->groups), array_keys($again->groups), 'stable across calculations');
        static::assertEquals($separated, (new DeliverySeparation())->separate($separated, $roots, $keys), 'nothing left to divide');
    }

    public function testDerivedIdsOfLongGroupIdsFitTheGroupIdRule(): void
    {
        $long = str_repeat('g', 64);
        $roots = $this->roots(['a' => 1, 'b' => 1]);
        $allocation = new Allocation([new DeliveryGroup($long)], ['a' => [$long => 1], 'b' => [$long => 1]]);

        $separated = (new DeliverySeparation())->separate($allocation, $roots, ['a' => 'k1', 'b' => 'k2']);

        $derived = (string) array_key_last($separated->groups);
        static::assertSame(str_repeat('g', 55) . '-' . substr(hash('sha256', 'k2'), 0, 8), $derived);
        static::assertSame(64, \strlen($derived));
        static::assertSame($long, DeliverySeparation::sourceGroup($derived, [$long, 'main']));
    }

    public function testUnkeyedItemsStayWithTheGroupThatKeepsTheId(): void
    {
        // The first item in cart order has no key: the first keyed item decides which key keeps the id.
        $roots = $this->roots(['free' => 1, 'b' => 1, 'a' => 1]);
        $allocation = new Allocation([new DeliveryGroup('now')], ['free' => ['now' => 1], 'b' => ['now' => 1], 'a' => ['now' => 1]]);

        $separated = (new DeliverySeparation())->separate($allocation, $roots, ['a' => 'k1', 'b' => 'k2']);

        static::assertSame(['free' => ['now' => 1], 'b' => ['now' => 1], 'a' => ['now-' . substr(hash('sha256', 'k1'), 0, 8) => 1]], $separated->quantities);
    }

    public function testItemsShareADeliveryOnlyIfEveryPolicyAgrees(): void
    {
        $cart = $this->cart(['x' => 1, 'y' => 1, 'z' => 1, 'w' => 1, 'free' => 1]);
        $separation = new DeliverySeparation([
            $this->policy(['x' => 'a', 'y' => 'a', 'z' => 'a']),
            $this->policy(['x' => 'b', 'z' => 'b', 'w' => 'b']),
        ]);

        $keys = $separation->keys($cart, Generator::generateSalesChannelContext());

        static::assertSame($keys['x'], $keys['z'], 'same key from every policy');
        static::assertNotSame($keys['x'], $keys['y'], 'a key missing from one policy counts as its own value');
        static::assertNotSame($keys['x'], $keys['w']);
        static::assertArrayNotHasKey('free', $keys, 'unkeyed by every policy: unconstrained');
        static::assertSame('a', $keys['y'], 'trailing missing keys are left out, so one policy\'s key stays as it is');
        static::assertTrue($separation->isRequired($keys));
        static::assertFalse($separation->isRequired(['x' => 'a', 'z' => 'a']));
    }

    public function testWithoutPoliciesNothingChanges(): void
    {
        $separation = new DeliverySeparation([$this->policy([])]);
        $allocation = new Allocation([new DeliveryGroup('main')], ['a' => ['main' => 1]]);

        static::assertSame([], $separation->keys($this->cart(['a' => 1]), Generator::generateSalesChannelContext()));
        static::assertSame($allocation, $separation->separate($allocation, $this->roots(['a' => 1]), []));
    }

    public function testAnInvalidKeyThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new DeliverySeparation([$this->policy(['a' => 'not valid'])]))->keys($this->cart(['a' => 1]), Generator::generateSalesChannelContext());
    }

    /**
     * @param array<string, int> $quantities
     *
     * @return array<string, \Mn\MultiDelivery\Strategy\RootItem>
     */
    private function roots(array $quantities): array
    {
        $roots = [];
        foreach ($quantities as $id => $quantity) {
            $roots[$id] = Fixtures::root($id, $quantity);
        }

        return $roots;
    }

    /**
     * @param array<string, int> $quantities
     */
    private function cart(array $quantities): Cart
    {
        $cart = new Cart('token');
        foreach ($quantities as $id => $quantity) {
            $cart->add(new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE, $id, $quantity));
        }
        $cart->setDeliveries(new DeliveryCollection([Fixtures::delivery('main', $quantities)]));

        return $cart;
    }

    /**
     * @param array<string, string> $keys
     */
    private function policy(array $keys): DeliverySeparationInterface
    {
        return new class($keys) implements DeliverySeparationInterface {
            /**
             * @param array<string, string> $keys
             */
            public function __construct(private readonly array $keys)
            {
            }

            public function separationKeys(Cart $cart, SalesChannelContext $context): array
            {
                return $this->keys;
            }
        };
    }
}
