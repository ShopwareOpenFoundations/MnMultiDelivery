<?php declare(strict_types=1);

namespace Mn\MultiDelivery\Service;

use Mn\MultiDelivery\Cart\DeliveryGroupInfo;
use Mn\MultiDelivery\Cart\DeliveryPlan;
use Mn\MultiDelivery\Policy\DeliverySeparationInterface;
use Mn\MultiDelivery\Strategy\Allocation;
use Mn\MultiDelivery\Strategy\DeliveryGroup;
use Mn\MultiDelivery\Strategy\RootItem;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Every registered separation policy (tag "mn.multi_delivery.separation")
 * together: the combined key per top-level cart item, the division of an
 * allocation into one group per key, and the checks of the planner.
 *
 * Combined key: with one policy, its key. With several, the keys in policy
 * order joined by "|", an empty entry for a policy that left the item out,
 * trailing empty entries dropped; so two items share a key only if every
 * policy gives them the same key (a missing key counts as its own value).
 * Items no policy keys are unconstrained.
 *
 * @internal use DeliverySeparationInterface; this class may change
 */
class DeliverySeparation
{
    private const KEY_PATTERN = '/^[A-Za-z0-9-]{1,64}$/';

    /** Derived group ids: the source id cut to this length, a dash and 8 hex characters. */
    private const SOURCE_LENGTH = 55;

    /** Upper bound for re-dividing groups that a merge mixed again; exceeding it throws. */
    private const MAX_PASSES = 10;

    /**
     * @param iterable<DeliverySeparationInterface> $policies
     */
    public function __construct(private readonly iterable $policies = [])
    {
    }

    /**
     * Combined separation keys of the cart's top-level items that have
     * delivery positions (items without one never ship).
     *
     * @return array<string, string> top-level line item id => combined key, in cart order
     */
    public function keys(Cart $cart, SalesChannelContext $context): array
    {
        /** @var list<array<string, string>> $perPolicy */
        $perPolicy = [];
        foreach ($this->policies as $policy) {
            $keys = [];
            foreach ($policy->separationKeys($cart, $context) as $lineItemId => $key) {
                if (!\is_string($key) || !preg_match(self::KEY_PATTERN, $key)) {
                    throw new \InvalidArgumentException(\sprintf(
                        'Invalid separation key "%s" for item "%s" from %s: use 1-64 letters, digits or dashes.',
                        \is_scalar($key) ? (string) $key : get_debug_type($key),
                        $lineItemId,
                        $policy::class,
                    ));
                }
                $keys[(string) $lineItemId] = $key;
            }
            $perPolicy[] = $keys;
        }
        if ($perPolicy === [] || array_merge(...$perPolicy) === []) {
            return [];
        }

        $shipped = $this->shippedIds($cart);
        $combined = [];
        foreach ($cart->getLineItems() as $lineItem) {
            $id = $lineItem->getId();
            if (!$this->ships($lineItem, $shipped)) {
                continue;
            }
            $parts = array_map(static fn (array $keys): string => $keys[$id] ?? '', $perPolicy);
            while ($parts !== [] && end($parts) === '') {
                array_pop($parts);
            }
            if ($parts !== []) {
                $combined[$id] = implode('|', $parts);
            }
        }

        return $combined;
    }

    /**
     * Whether the keyed items carry at least two different keys.
     *
     * @param array<string, string> $keys from keys()
     */
    public function isRequired(array $keys): bool
    {
        return \count(array_unique($keys)) > 1;
    }

    /**
     * Divides every group holding items of two or more keys into one group per
     * key. The group of the key of the group's first keyed item (in cart order)
     * keeps the group's id, with the unkeyed items; the others get
     * derivedId(). A group that is itself the derived group of one of its keys
     * (derivedId(id, key) === id, as for long ids cut to 55 characters) keeps
     * its id for that key instead. Derived groups follow their source group
     * and copy its label and flags. A derived id that already exists receives
     * the items (they belong there); groups mixed by that are divided again.
     *
     * @param array<string, RootItem> $roots in cart order
     * @param array<string, string>   $keys  from keys()
     *
     * @throws \LogicException when a group stays mixed (a division changes nothing, or too many passes)
     */
    public function separate(Allocation $allocation, array $roots, array $keys): Allocation
    {
        if ($keys === []) {
            return $allocation;
        }
        for ($pass = 0; $pass < self::MAX_PASSES; ++$pass) {
            $divided = $this->dividePass($allocation, $roots, $keys);
            if ($divided === null) {
                return $allocation;
            }
            if ($divided->quantities == $allocation->quantities && array_keys($divided->groups) === array_keys($allocation->groups)) {
                throw new \LogicException('Delivery separation made no progress: a delivery group still holds items of several separation keys.');
            }
            $allocation = $divided;
        }
        if ($this->dividePass($allocation, $roots, $keys) !== null) {
            throw new \LogicException(\sprintf('Delivery separation did not finish after %d passes: a delivery group still holds items of several separation keys.', self::MAX_PASSES));
        }

        return $allocation;
    }

    /**
     * The targets each item may be moved to: a target holding items of
     * another key is left out. $firstDelivery (the manual rule's "main")
     * always accepts, since the separation then puts the item into the
     * delivery of its key; it is left out only for an item that sits
     * entirely in "main" or groups divided off it while "main" holds another
     * key (the move would change nothing). Unkeyed items may go anywhere.
     *
     * @param array<string, string> $keys    from keys()
     * @param list<string>          $itemIds top-level line item ids
     * @param list<string>          $targets
     *
     * @return array<string, list<string>> line item id => allowed targets, in the order of $targets
     */
    public function allowedTargetsByItem(Cart $cart, array $keys, array $itemIds, array $targets, ?string $firstDelivery = null): array
    {
        $result = [];
        if ($keys === []) {
            foreach ($itemIds as $itemId) {
                $result[$itemId] = $targets;
            }

            return $result;
        }

        [$keysByGroup, $groupsByItem] = $this->deliveryContents($cart, $keys);
        foreach ($itemIds as $itemId) {
            $key = $keys[$itemId] ?? null;
            if ($key === null) {
                $result[$itemId] = $targets;
                continue;
            }
            $acceptsOnlyKey = static fn (string $groupId): bool => array_diff($keysByGroup[$groupId] ?? [], [$key]) === [];
            $firstAccepts = $firstDelivery !== null;
            if ($firstDelivery !== null && !$acceptsOnlyKey($firstDelivery)) {
                $inFirst = array_filter($groupsByItem[$itemId] ?? [], static fn (string $groupId): bool => self::sourceGroup($groupId, [$firstDelivery]) === $firstDelivery);
                $firstAccepts = ($groupsByItem[$itemId] ?? []) === [] || \count($inFirst) < \count($groupsByItem[$itemId]);
            }
            $result[$itemId] = array_values(array_filter($targets, static fn (string $target): bool => $target === $firstDelivery ? $firstAccepts : $acceptsOnlyKey($target)));
        }

        return $result;
    }

    /**
     * The group among $candidates that $groupId is, or was derived from
     * (possibly over several divisions); null for any other id.
     *
     * @param list<string> $candidates
     */
    public static function sourceGroup(string $groupId, array $candidates): ?string
    {
        while (true) {
            if (\in_array($groupId, $candidates, true)) {
                return $groupId;
            }
            if (!preg_match('/^(.{1,' . self::SOURCE_LENGTH . '})-[0-9a-f]{8}$/', $groupId, $match)) {
                return null;
            }
            $prefix = $match[1];
            $found = null;
            foreach ($candidates as $candidate) {
                if (substr($candidate, 0, self::SOURCE_LENGTH) === $prefix) {
                    $found = $candidate;
                    break;
                }
            }
            if ($found !== null) {
                return $found;
            }
            $groupId = $prefix;
        }
    }

    /**
     * Id of the group for the items of $key divided off group $groupId:
     * "<group id cut to 55 characters>-<first 8 hex characters of sha256(key)>".
     */
    public static function derivedId(string $groupId, string $key): string
    {
        return substr($groupId, 0, self::SOURCE_LENGTH) . '-' . substr(hash('sha256', $key), 0, 8);
    }

    /**
     * One division of every mixed group; null when no group is mixed.
     *
     * @param array<string, RootItem> $roots
     * @param array<string, string>   $keys
     */
    private function dividePass(Allocation $allocation, array $roots, array $keys): ?Allocation
    {
        // group id => key => true, and the key of the group's first keyed item in cart order
        $groupKeys = [];
        $firstKey = [];
        foreach (array_keys($roots) as $rootId) {
            $key = $keys[$rootId] ?? null;
            if ($key === null) {
                continue;
            }
            foreach ($allocation->quantities[$rootId] ?? [] as $groupId => $quantity) {
                if ($quantity > 0) {
                    $groupKeys[$groupId][$key] = true;
                    $firstKey[$groupId] ??= $key;
                }
            }
        }
        $mixed = array_filter($groupKeys, static fn (array $groupKeysOf): bool => \count($groupKeysOf) > 1);
        if ($mixed === []) {
            return null;
        }
        foreach ($mixed as $groupId => $groupKeysOf) {
            // A group derived for one of its keys keeps its id for that key: its derived id for that key is itself.
            foreach (array_keys($groupKeysOf) as $key) {
                if (self::derivedId((string) $groupId, (string) $key) === (string) $groupId) {
                    $firstKey[$groupId] = (string) $key;
                    break;
                }
            }
        }

        $groups = [];
        foreach ($allocation->groups as $groupId => $group) {
            $groups[$groupId] = $group;
            foreach (array_keys($mixed[$groupId] ?? []) as $key) {
                if ($key === $firstKey[$groupId]) {
                    continue;
                }
                $derived = self::derivedId((string) $groupId, (string) $key);
                // A derived id that already exists keeps its place and receives the items.
                if (!isset($allocation->groups[$derived]) && !isset($groups[$derived])) {
                    $groups[$derived] = new DeliveryGroup($derived, $group->label, $group->locked, $group->inStockDates, $group->warehouseId, $group->warehouseName);
                }
            }
        }
        $quantities = [];
        foreach ($allocation->quantities as $rootId => $perGroup) {
            $rootId = (string) $rootId;
            $key = $keys[$rootId] ?? null;
            foreach ($perGroup as $groupId => $quantity) {
                $groupId = (string) $groupId;
                $target = $key !== null && $quantity > 0 && isset($mixed[$groupId][$key]) && $key !== $firstKey[$groupId]
                    ? self::derivedId($groupId, $key)
                    : $groupId;
                $quantities[$rootId][$target] = ($quantities[$rootId][$target] ?? 0) + $quantity;
            }
        }

        return new Allocation($groups, $quantities);
    }

    /**
     * Keys of the items in each delivery of the cart, and the deliveries each item is in.
     *
     * @param array<string, string> $keys
     *
     * @return array{array<string, list<string>>, array<string, list<string>>} [group id => keys, line item id => group ids]
     */
    private function deliveryContents(Cart $cart, array $keys): array
    {
        $rootOf = [];
        foreach ($cart->getLineItems() as $lineItem) {
            foreach ($this->flatIds($lineItem) as $id) {
                $rootOf[$id] ??= $lineItem->getId();
            }
        }

        $keysByGroup = [];
        $groupsByItem = [];
        foreach ($cart->getDeliveries() as $delivery) {
            $info = $delivery->getExtension(DeliveryGroupInfo::EXTENSION);
            $groupId = $info instanceof DeliveryGroupInfo ? $info->getGroupId() : DeliveryPlan::MAIN_GROUP;
            foreach ($delivery->getPositions() as $position) {
                $rootId = $rootOf[$position->getIdentifier()] ?? null;
                if ($rootId === null || $position->getQuantity() <= 0) {
                    continue;
                }
                $groupsByItem[$rootId][] = $groupId;
                $key = $keys[$rootId] ?? null;
                if ($key !== null) {
                    $keysByGroup[$groupId][] = $key;
                }
            }
        }

        return [
            array_map(static fn (array $groupKeys): array => array_values(array_unique($groupKeys)), $keysByGroup),
            array_map(static fn (array $groups): array => array_values(array_unique($groups)), $groupsByItem),
        ];
    }

    /**
     * @return array<string, true> identifiers of every delivery position of the cart
     */
    private function shippedIds(Cart $cart): array
    {
        $ids = [];
        foreach ($cart->getDeliveries() as $delivery) {
            foreach ($delivery->getPositions() as $position) {
                $ids[$position->getIdentifier()] = true;
            }
        }

        return $ids;
    }

    /**
     * @param array<string, true> $shipped
     */
    private function ships(LineItem $lineItem, array $shipped): bool
    {
        foreach ($this->flatIds($lineItem) as $id) {
            if (isset($shipped[$id])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function flatIds(LineItem $lineItem): array
    {
        $ids = [$lineItem->getId()];
        foreach ($lineItem->getChildren() as $child) {
            $ids = [...$ids, ...$this->flatIds($child)];
        }

        return $ids;
    }
}
