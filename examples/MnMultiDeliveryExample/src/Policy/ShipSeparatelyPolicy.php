<?php declare(strict_types=1);

namespace Mn\MultiDeliveryExample\Policy;

use Mn\MultiDelivery\Policy\DeliverySeparationInterface;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Event\CartBeforeSerializationEvent;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Dangerous goods ship separately: products with the custom field
 * "example_ship_separately" never share a delivery with other products.
 * Inert unless a product in the cart has the field set.
 *
 * Shopware drops product custom fields from stored carts unless they are
 * allowed (CartBeforeSerializationEvent, or the custom field's "available in
 * the shopping cart" option); without that, the key would be lost when the
 * cart is loaded again.
 */
class ShipSeparatelyPolicy implements DeliverySeparationInterface, EventSubscriberInterface
{
    public const CUSTOM_FIELD = 'example_ship_separately';

    public const KEY_SEPARATE = 'separate';

    public const KEY_REGULAR = 'regular';

    public function separationKeys(Cart $cart, SalesChannelContext $context): array
    {
        $products = $cart->getLineItems()->filterType(LineItem::PRODUCT_LINE_ITEM_TYPE);
        $separate = $products->filter(static fn (LineItem $lineItem): bool => ($lineItem->getPayload()['customFields'][self::CUSTOM_FIELD] ?? false) === true);
        if ($separate->count() === 0) {
            return [];
        }

        $keys = [];
        foreach ($products as $lineItem) {
            $keys[$lineItem->getId()] = $separate->has($lineItem->getId()) ? self::KEY_SEPARATE : self::KEY_REGULAR;
        }

        return $keys;
    }

    public static function getSubscribedEvents(): array
    {
        return [CartBeforeSerializationEvent::class => 'keepCustomFieldInStoredCarts'];
    }

    public function keepCustomFieldInStoredCarts(CartBeforeSerializationEvent $event): void
    {
        $event->addCustomFieldToAllowList(self::CUSTOM_FIELD);
    }
}
