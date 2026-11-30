<?php declare(strict_types=1);

namespace Mn\MultiDelivery\SeparateOrder;

use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * The customer's context with another shipping address: same customer,
 * billing address, payment method, language and currency, so Shopware
 * calculates taxes, prices and shipping rules for that address's country.
 *
 * It starts from the stored context of the current token, so data other
 * extensions keep there (for example Commercial B2B's employee) carries over.
 * It gets a token of its own; the plugin never stores it.
 *
 * Shopware does, though: after every placed order its CartOrderEventSubscriber
 * saves the order's context through the context switch route. Shopware keeps
 * one stored context per customer and sales channel, so saving a separate
 * order's context moves the customer's stored context to the separate order's
 * token, and the customer's own token no longer resolves to the customer
 * (logged out). A main order placed afterwards with the customer's token moves
 * it back. Without one (everything went abroad, or placing failed),
 * stored() and restore() put it back under the customer's token.
 *
 * @internal
 */
class SeparateOrderContextFactory
{
    public function __construct(
        private readonly AbstractSalesChannelContextFactory $factory,
        private readonly SalesChannelContextPersister $persister,
    ) {
    }

    public function create(SalesChannelContext $context, SeparateOrderPart $part): SalesChannelContext
    {
        $customer = $context->getCustomer();
        $options = $this->persister->load($context->getToken(), $context->getSalesChannelId(), $customer?->getId());
        unset(
            $options['expired'],
            $options['token'],
            // SalesChannelContextService::SHIPPING_ADDRESS, a constant only since Shopware 6.7.16
            $options['sw-shipping-address'],
            $options[SalesChannelContextService::RULE_IDS],
            $options[SalesChannelContextService::AREA_RULE_IDS],
        );

        $options = [
            ...$options,
            SalesChannelContextService::CUSTOMER_ID => $customer?->getId(),
            SalesChannelContextService::BILLING_ADDRESS_ID => $customer?->getActiveBillingAddress()?->getId(),
            SalesChannelContextService::SHIPPING_ADDRESS_ID => $part->address->getId(),
            SalesChannelContextService::COUNTRY_ID => $part->address->getCountryId(),
            SalesChannelContextService::COUNTRY_STATE_ID => $part->address->getCountryStateId(),
            SalesChannelContextService::PAYMENT_METHOD_ID => $context->getPaymentMethod()->getId(),
            SalesChannelContextService::SHIPPING_METHOD_ID => $part->shippingMethodId ?? $context->getShippingMethod()->getId(),
            SalesChannelContextService::LANGUAGE_ID => $context->getLanguageId(),
            SalesChannelContextService::CURRENCY_ID => $context->getCurrencyId(),
            SalesChannelContextService::DOMAIN_ID => $context->getDomainId(),
        ];

        return $this->factory->create(Uuid::randomHex(), $context->getSalesChannelId(), array_filter($options, static fn ($value) => $value !== null));
    }

    /**
     * The customer's stored context before anything is placed, for restore().
     * Empty for guests without a customer, for contexts with permissions
     * (Shopware stores those without the customer) and when nothing is stored.
     *
     * @return array<string, mixed>
     */
    public function stored(SalesChannelContext $context): array
    {
        $customerId = $this->storedCustomerId($context);
        if ($customerId === null) {
            return [];
        }

        return $this->persister->load($context->getToken(), $context->getSalesChannelId(), $customerId);
    }

    /**
     * Puts the customer's stored context back under the customer's token,
     * wherever saving a separate order's context moved it (Shopware's
     * persister finds it by the customer and moves it to the saved token).
     * $ordered: the checkout placed orders, so the context is kept as it is
     * now (including what listeners changed while placing) with the chosen
     * addresses reset, as Shopware does after its own order. Otherwise it is
     * restored exactly as stored() read it. Nothing happens when nothing was
     * stored before.
     *
     * @param array<string, mixed> $stored from stored()
     */
    public function restore(SalesChannelContext $context, array $stored, bool $ordered): void
    {
        $customerId = $this->storedCustomerId($context);
        if ($customerId === null || $stored === []) {
            return;
        }

        if ($ordered) {
            $parameters = [
                SalesChannelContextService::SHIPPING_ADDRESS_ID => null,
                SalesChannelContextService::BILLING_ADDRESS_ID => null,
            ];
        } else {
            $parameters = $stored;
            unset($parameters['token'], $parameters['expired']);
        }
        $this->persister->save($context->getToken(), $parameters, $context->getSalesChannelId(), $customerId);
    }

    /**
     * The customer the context switch route stores a context under (ContextSwitchRoute: only without permissions).
     */
    private function storedCustomerId(SalesChannelContext $context): ?string
    {
        return $context->getPermissions() === [] ? $context->getCustomer()?->getId() : null;
    }
}
