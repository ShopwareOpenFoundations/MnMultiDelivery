<?php declare(strict_types=1);

namespace Mn\MultiDelivery\Policy;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Names top-level cart items that must never share a delivery. Tag
 * implementations with "mn.multi_delivery.separation".
 *
 * While a cart may be split (SplitGuard::isActive() and no blockReason())
 * and the customer's plan is on, items with different separation keys never
 * end up in one delivery, whatever the splitting rule, the customer's moves
 * or DeliveryAllocationEvent listeners do; with two or more keys in the cart
 * the customer can't switch the plan off. Nothing else changes: settings are
 * read as before, the plan is never switched on, and no cart error is added.
 * Whether a cart that can't be separated (plan off, splitting blocked) may be
 * ordered is the implementing plugin's decision.
 *
 * Called on every cart calculation and planner request: keep it fast.
 *
 * Public API: stable within a major version.
 */
interface DeliverySeparationInterface
{
    /**
     * Items that must never share a delivery.
     *
     * Items that no registered policy keys are unconstrained. With several
     * policies, two items may share a delivery only if every policy gives them
     * the same key; an item one policy leaves out is kept apart from the items
     * that policy keys (a missing key counts as its own value).
     *
     * @return array<string, string> top-level line item id => separation key (1–64 letters, digits or dashes).
     *                               Like an invalid delivery group id, an invalid key makes the calculation
     *                               throw \InvalidArgumentException.
     */
    public function separationKeys(Cart $cart, SalesChannelContext $context): array;
}
