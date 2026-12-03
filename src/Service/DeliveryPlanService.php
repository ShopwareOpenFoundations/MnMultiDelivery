<?php declare(strict_types=1);

namespace Mn\MultiDelivery\Service;

use Mn\MultiDelivery\Cart\DeliveryGroupInfo;
use Mn\MultiDelivery\Cart\DeliveryPlan;
use Mn\MultiDelivery\Cart\SplitDeliveryProcessor;
use Mn\MultiDelivery\Event\DeliveryPlanChangedEvent;
use Mn\MultiDelivery\SeparateOrder\SeparateOrderCalculator;
use Mn\MultiDelivery\SeparateOrder\SeparateOrderSplitter;
use Mn\MultiDelivery\Strategy\StrategyRegistry;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Changes the delivery plan of the current cart and recalculates it. Shared
 * by the storefront routes and the Store API, so both behave the same.
 *
 * Every change dispatches DeliveryPlanChangedEvent, also when the input was
 * refused and the plan stays as it was; while Multi Delivery is switched off
 * for the sales channel, changes return the unchanged cart without the event.
 *
 * Public API: stable within a major version (the public methods, the keys
 * describe() returns, the constants and the service id; the limits may be
 * raised in a minor version). The constructor is internal: get the service
 * from the container; subclassing or decorating it isn't covered.
 */
class DeliveryPlanService
{
    public const MAX_MANUAL_GROUPS = 5;

    /** Deliveries with their own address or shipping method, at most. */
    public const MAX_CONFIGURED_GROUPS = 30;

    public function __construct(
        private readonly CartService $cartService,
        private readonly SplitGuard $guard,
        private readonly StrategyRegistry $strategies,
        private readonly SplitSettings $settings,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly ?SeparateOrderCalculator $separateOrders = null,
        private readonly DeliverySeparation $separation = new DeliverySeparation(),
        private readonly ?SeparateOrderSplitter $splitter = null,
    ) {
    }

    public function getPlan(Cart $cart, SalesChannelContext $context): DeliveryPlan
    {
        $plan = $cart->getExtension(DeliveryPlan::EXTENSION);

        return $plan instanceof DeliveryPlan ? $plan : $this->settings->defaultPlan($context);
    }

    /**
     * Switching the plan off is refused while the cart's items carry two or
     * more separation keys (DeliverySeparationInterface) and the cart may be
     * split; it is never switched on for that.
     */
    public function toggle(SalesChannelContext $context, bool $enabled): Cart
    {
        return $this->change($context, DeliveryPlanChangedEvent::ACTION_TOGGLE, function (DeliveryPlan $plan, Cart $cart) use ($enabled, $context): void {
            if (!$enabled && $this->splitRequired($plan, $cart, $context)) {
                return;
            }
            $plan->setEnabled($enabled);
        });
    }

    public function setStrategy(SalesChannelContext $context, string $name): Cart
    {
        return $this->change($context, DeliveryPlanChangedEvent::ACTION_STRATEGY, function (DeliveryPlan $plan) use ($name, $context): void {
            if (\in_array($name, $this->strategies->availableNames($context), true)) {
                $plan->setStrategy($name);
            }
        });
    }

    /**
     * Address and shipping method of a delivery. Only for deliveries the
     * planner shows (the first one, added ones, those of the current split),
     * so the stored plan can't grow without limit. The address and shipping
     * method are checked when the cart is calculated (SplitDeliveryProcessor).
     */
    public function setGroup(SalesChannelContext $context, string $groupId, ?string $addressId, ?string $shippingMethodId): Cart
    {
        return $this->change($context, DeliveryPlanChangedEvent::ACTION_GROUP, function (DeliveryPlan $plan, Cart $cart) use ($groupId, $addressId, $shippingMethodId): void {
            $known = [DeliveryPlan::MAIN_GROUP, ...$plan->getManualGroups(), ...$this->deliveryGroupIds($cart)];
            $configured = $plan->getConfiguredGroupIds();
            if (!\in_array($groupId, $known, true)) {
                return;
            }
            if (!\in_array($groupId, $configured, true) && \count($configured) >= self::MAX_CONFIGURED_GROUPS) {
                return;
            }
            $plan->setGroupSettings($groupId, self::hexOrNull($addressId), self::hexOrNull($shippingMethodId));
        });
    }

    /**
     * Sends a delivery to another address and keeps its shipping method,
     * for example to an address the customer has just created in the planner.
     * Same limits and checks as setGroup().
     */
    public function setGroupAddress(SalesChannelContext $context, string $groupId, string $addressId): Cart
    {
        $cart = $this->cartService->getCart($context->getToken(), $context);
        $shippingMethodId = $this->getPlan($cart, $context)->getGroupSettings($groupId)['shippingMethodId'] ?? null;

        return $this->setGroup($context, $groupId, $addressId, $shippingMethodId);
    }

    public function addGroup(SalesChannelContext $context): Cart
    {
        return $this->change($context, DeliveryPlanChangedEvent::ACTION_ADD_GROUP, static function (DeliveryPlan $plan): void {
            if (\count($plan->getManualGroups()) < self::MAX_MANUAL_GROUPS) {
                $plan->addManualGroup();
            }
        });
    }

    /**
     * Removes a delivery the customer added. Ids that aren't in the plan's
     * manual groups ("main", deliveries of an automatic rule) change nothing.
     */
    public function removeGroup(SalesChannelContext $context, string $groupId): Cart
    {
        return $this->change($context, DeliveryPlanChangedEvent::ACTION_REMOVE_GROUP, static function (DeliveryPlan $plan) use ($groupId): void {
            if (!\in_array($groupId, $plan->getManualGroups(), true)) {
                return;
            }
            $plan->removeManualGroup($groupId);
        });
    }

    /**
     * Moves a quantity of a top-level cart item from one delivery to another.
     * With the manual strategy this edits the customer's own deliveries; with
     * an automatic strategy it is stored as an adjustment of the split.
     * A target not in the item's moveTargetsByItem (it holds items of another
     * separation key) is refused.
     */
    public function move(SalesChannelContext $context, string $lineItemId, string $fromGroupId, string $toGroupId, int $quantity): Cart
    {
        return $this->change($context, DeliveryPlanChangedEvent::ACTION_MOVE, function (DeliveryPlan $plan, Cart $cart) use ($context, $lineItemId, $fromGroupId, $toGroupId, $quantity): void {
            $strategy = $this->strategies->get($plan->getStrategy(), $context);
            if (!$strategy->allowsManualMoves() && !$strategy->allowsAdjustments()) {
                return;
            }

            $keys = $this->separationKeys($plan, $cart, $context);
            $current = $this->distribution($cart, $lineItemId);
            $available = $current[$fromGroupId] ?? 0;
            $targets = $this->moveTargetsByItem([$lineItemId], $this->moveTargets($plan, $cart, $context), $keys, $plan, $cart, $context)[$lineItemId];
            if ($available === 0 || $fromGroupId === $toGroupId || !\in_array($toGroupId, $targets, true)) {
                return;
            }

            $moved = $quantity > 0 ? min($quantity, $available) : $available;
            $current[$fromGroupId] = $available - $moved;
            $current[$toGroupId] = ($current[$toGroupId] ?? 0) + $moved;

            if ($strategy->allowsManualMoves()) {
                if ($keys !== []) {
                    $current = $this->toSourceGroups($current, [DeliveryPlan::MAIN_GROUP, ...$plan->getManualGroups()]);
                }
                // Whatever is not assigned to a manual delivery stays in the first one.
                unset($current[DeliveryPlan::MAIN_GROUP]);
                $plan->setAssignments($lineItemId, $current);

                return;
            }
            $plan->setAdjustment($strategy->getName(), $lineItemId, $current);
        });
    }

    /** Drops the customer's adjustments of the current automatic split. */
    public function reset(SalesChannelContext $context): Cart
    {
        return $this->change($context, DeliveryPlanChangedEvent::ACTION_RESET, static function (DeliveryPlan $plan): void {
            $plan->resetAdjustments($plan->getStrategy());
        });
    }

    /**
     * Everything a client needs to render the planner.
     *
     * "separateOrders" describes deliveries to other countries (setting
     * countryMode): whether they are possible and, when the cart has some,
     * every order the checkout will place with its calculated cart.
     *
     * "groupNumbers": the display number per group, in the order the checkout
     * places the deliveries (SeparateOrderSplitter::placingOrder(): those that
     * become separate orders first, the main order's last; otherwise cart
     * order), then the manual rule's deliveries without items. With every
     * delivery as its own order, delivery n is "separateOrders.orders[n-1]"
     * and the n-th order placed.
     *
     * "splitRequired": the cart's items carry two or more separation keys
     * (DeliverySeparationInterface), the cart may be split and the plan is on,
     * so it can't be switched off. "moveTargetsByItem": per top-level line
     * item the subset of "moveTargets" it may be moved to (move() refuses the
     * others); separation keys only narrow it while the plan is on and the
     * cart may be split, as for move().
     *
     * @return array{plan: DeliveryPlan, blockReason: ?string, strategies: list<string>, strategy: string, manualMoves: bool, adjustable: bool, adjusted: bool, manualGroups: list<string>, moveTargets: list<string>, moveTargetsByItem: array<string, list<string>>, groupNumbers: array<string, int>, splitRequired: bool, separateOrders: array<string, mixed>, extraShippingCosts: ?float}
     */
    public function describe(Cart $cart, SalesChannelContext $context): array
    {
        $plan = $this->getPlan($cart, $context);
        $strategy = $this->strategies->get($plan->getStrategy(), $context);
        $blockReason = $this->guard->blockReason($cart, $context);
        $moveTargets = $this->moveTargets($plan, $cart, $context);
        $keys = $blockReason === null && $plan->isEnabled() ? $this->separation->keys($cart, $context) : [];
        $lineItemIds = array_map('strval', array_values($cart->getLineItems()->getKeys()));
        $moveTargetsByItem = $this->moveTargetsByItem($lineItemIds, $moveTargets, $keys, $plan, $cart, $context);

        $groupNumbers = [];
        foreach ($this->deliveryGroupIds($cart, $this->splitter?->placingOrder($cart, $context)) as $groupId) {
            $groupNumbers[$groupId] = \count($groupNumbers) + 1;
        }
        if ($strategy->allowsManualMoves()) {
            foreach ([DeliveryPlan::MAIN_GROUP, ...$plan->getManualGroups()] as $groupId) {
                $groupNumbers[$groupId] ??= \count($groupNumbers) + 1;
            }
        }

        return [
            'plan' => $plan,
            'blockReason' => $blockReason,
            'strategies' => $this->strategies->availableNames($context),
            'strategy' => $strategy->getName(),
            'manualMoves' => $strategy->allowsManualMoves(),
            'adjustable' => $strategy->allowsAdjustments(),
            'adjusted' => $strategy->allowsAdjustments() && $plan->getAdjustments($strategy->getName()) !== [],
            'manualGroups' => $plan->getManualGroups(),
            'moveTargets' => $moveTargets,
            'moveTargetsByItem' => $moveTargetsByItem,
            'groupNumbers' => $groupNumbers,
            'splitRequired' => $plan->isEnabled() && $this->separation->isRequired($keys),
            'separateOrders' => $this->describeSeparateOrders($cart, $context),
            'extraShippingCosts' => $this->extraShippingCosts($cart),
        ];
    }

    /**
     * What the split adds to the shipping costs, compared with the single
     * delivery Shopware would have built: what the customer saves by shipping
     * everything together. Null when the cart isn't split.
     */
    private function extraShippingCosts(Cart $cart): ?float
    {
        $single = $cart->getExtension(SplitDeliveryProcessor::SINGLE_DELIVERY_EXTENSION);
        if (!$single instanceof ArrayStruct || $cart->getDeliveries()->count() < 2) {
            return null;
        }

        return max(0.0, round($cart->getDeliveries()->getShippingCosts()->sum()->getTotalPrice() - (float) $single->get('shippingCosts'), 2));
    }

    /**
     * @return array{enabled: bool, mode: string, paymentAllowed: bool, orders: list<array<string, mixed>>, separateGroupIds: list<string>, totalPrice: float}
     */
    private function describeSeparateOrders(Cart $cart, SalesChannelContext $context): array
    {
        $mode = $this->settings->countryMode($context);
        $enabled = $mode !== SplitSettings::COUNTRY_SAME;
        $result = [
            'enabled' => $enabled,
            'mode' => $mode,
            'paymentAllowed' => $enabled && $this->settings->separateOrderPaymentAllowed($context),
            'orders' => [],
            'separateGroupIds' => [],
            'totalPrice' => 0.0,
        ];

        $calculated = $result['paymentAllowed'] ? $this->separateOrders?->calculate($cart, $context) : null;
        if ($calculated === null) {
            return $result;
        }

        $split = $calculated['split'];
        foreach ($split->parts as $part) {
            $result['orders'][] = $this->describeOrder($part->cart, $part->groupId, false, $part->address->getId(), $part->address->getCountry());
            $result['separateGroupIds'][] = $part->groupId;
        }
        if ($split->hasMainOrder()) {
            $result['orders'][] = $this->describeOrder($split->mainCart, null, true, null, $context->getShippingLocation()->getCountry());
        }
        $result['totalPrice'] = round(array_sum(array_map(static fn (array $order) => $order['totalPrice'], $result['orders'])), 2);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function describeOrder(Cart $cart, ?string $groupId, bool $main, ?string $addressId, ?CountryEntity $country): array
    {
        $price = $cart->getPrice();
        $taxes = [];
        foreach ($price->getCalculatedTaxes() as $tax) {
            $taxes[] = ['taxRate' => $tax->getTaxRate(), 'tax' => $tax->getTax()];
        }
        $lineItems = [];
        foreach ($cart->getLineItems() as $lineItem) {
            $lineItems[$lineItem->getId()] = $lineItem->getQuantity();
        }
        $errors = [];
        foreach ($cart->getErrors() as $error) {
            if ($error->blockOrder()) {
                $errors[] = $error->getMessageKey();
            }
        }

        return [
            'main' => $main,
            'groupId' => $groupId,
            'addressId' => $addressId,
            'countryId' => $country?->getId(),
            'country' => $country,
            'lineItems' => $lineItems,
            'positionPrice' => $price->getPositionPrice(),
            'shippingCosts' => $cart->getShippingCosts()->getTotalPrice(),
            'netPrice' => $price->getNetPrice(),
            'totalPrice' => $price->getTotalPrice(),
            'taxStatus' => $price->getTaxStatus(),
            'calculatedTaxes' => $taxes,
            'blockingErrors' => $errors,
            'cart' => $cart,
        ];
    }

    /**
     * @param callable(DeliveryPlan, Cart): void $change
     */
    private function change(SalesChannelContext $context, string $action, callable $change): Cart
    {
        $cart = $this->cartService->getCart($context->getToken(), $context);
        if (!$this->guard->isActive($context)) {
            return $cart;
        }

        $plan = $this->getPlan($cart, $context);
        $cart->addExtension(DeliveryPlan::EXTENSION, $plan);
        $change($plan, $cart);
        $cart = $this->cartService->recalculate($cart, $context);
        $this->dispatcher->dispatch(new DeliveryPlanChangedEvent($action, $plan, $cart, $context));

        return $cart;
    }

    /**
     * The plan is on, the cart may be split and its items carry two or more separation keys.
     */
    private function splitRequired(DeliveryPlan $plan, Cart $cart, SalesChannelContext $context): bool
    {
        return $this->separation->isRequired($this->separationKeys($plan, $cart, $context));
    }

    /**
     * Separation keys of the cart's items; none while the plan is off or the
     * cart can't be split (describe() gates them the same way).
     *
     * @return array<string, string>
     */
    private function separationKeys(DeliveryPlan $plan, Cart $cart, SalesChannelContext $context): array
    {
        return $plan->isEnabled() && $this->guard->blockReason($cart, $context) === null ? $this->separation->keys($cart, $context) : [];
    }

    /**
     * Quantities in deliveries the separation divided off count for the delivery they came from.
     *
     * @param array<string, int> $quantities group id => quantity
     * @param list<string>       $groups
     *
     * @return array<string, int>
     */
    private function toSourceGroups(array $quantities, array $groups): array
    {
        $result = [];
        foreach ($quantities as $groupId => $quantity) {
            $source = DeliverySeparation::sourceGroup((string) $groupId, $groups) ?? (string) $groupId;
            $result[$source] = ($result[$source] ?? 0) + $quantity;
        }

        return $result;
    }

    /**
     * @param list<string>          $lineItemIds
     * @param list<string>          $moveTargets
     * @param array<string, string> $keys
     *
     * @return array<string, list<string>>
     */
    private function moveTargetsByItem(array $lineItemIds, array $moveTargets, array $keys, DeliveryPlan $plan, Cart $cart, SalesChannelContext $context): array
    {
        // With the manual rule the first delivery accepts every key: the separation puts the item into the delivery of its key.
        $first = $keys !== [] && $this->strategies->get($plan->getStrategy(), $context)->allowsManualMoves() ? DeliveryPlan::MAIN_GROUP : null;

        return $this->separation->allowedTargetsByItem($cart, $keys, $lineItemIds, $moveTargets, $first);
    }

    /**
     * @return list<string>
     */
    private function moveTargets(DeliveryPlan $plan, Cart $cart, SalesChannelContext $context): array
    {
        $strategy = $this->strategies->get($plan->getStrategy(), $context);
        if ($strategy->allowsManualMoves()) {
            return [DeliveryPlan::MAIN_GROUP, ...$plan->getManualGroups()];
        }

        return $strategy->allowsAdjustments() ? $this->deliveryGroupIds($cart) : [];
    }

    /**
     * @param list<Delivery>|null $deliveries the cart's deliveries in another order; null: cart order
     *
     * @return list<string>
     */
    private function deliveryGroupIds(Cart $cart, ?array $deliveries = null): array
    {
        $ids = [];
        foreach ($deliveries ?? $cart->getDeliveries() as $delivery) {
            $info = $delivery->getExtension(DeliveryGroupInfo::EXTENSION);
            $ids[] = $info instanceof DeliveryGroupInfo ? $info->getGroupId() : DeliveryPlan::MAIN_GROUP;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Current quantity of a top-level item per delivery group.
     *
     * @return array<string, int>
     */
    private function distribution(Cart $cart, string $lineItemId): array
    {
        $quantities = [];
        foreach ($cart->getDeliveries() as $delivery) {
            $info = $delivery->getExtension(DeliveryGroupInfo::EXTENSION);
            $groupId = $info instanceof DeliveryGroupInfo ? $info->getGroupId() : DeliveryPlan::MAIN_GROUP;
            $position = $delivery->getPositions()->get($lineItemId);
            if ($position !== null) {
                $quantities[$groupId] = ($quantities[$groupId] ?? 0) + $position->getQuantity();
            }
        }

        return $quantities;
    }

    private static function hexOrNull(?string $value): ?string
    {
        return $value !== null && preg_match('/^[0-9a-f]{32}$/', $value) ? $value : null;
    }
}
