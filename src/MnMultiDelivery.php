<?php declare(strict_types=1);

namespace Mn\MultiDelivery;

use Mn\MultiDelivery\Service\CustomFieldInstaller;
use Mn\MultiDelivery\Service\StoredCartCleaner;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Logger;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;

class MnMultiDelivery extends Plugin
{
    public function install(InstallContext $installContext): void
    {
        parent::install($installContext);
        $this->customFields()?->install($installContext->getContext());
    }

    public function update(UpdateContext $updateContext): void
    {
        parent::update($updateContext);
        $this->customFields()?->install($updateContext->getContext());
    }

    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);

        // With and without keeping user data: the code is usually removed next, and
        // stored carts holding the plugin's objects would break Store API cart responses.
        $this->cleanStoredCarts();

        if (!$uninstallContext->keepUserData()) {
            $this->customFields()?->uninstall($uninstallContext->getContext());
        }
    }

    /**
     * Never fails the uninstall: problems are logged and the uninstall goes on.
     */
    private function cleanStoredCarts(): void
    {
        // Shopware's loggers aren't public services: PHP's error log (the console if error_log isn't set).
        $logger = new Logger('mn_multi_delivery', [new ErrorLogHandler()]);

        if ($this->container === null) {
            $logger->error('Multi Delivery: stored carts not cleaned, the plugin has no container during uninstall.');

            return;
        }
        StoredCartCleaner::fromContainer($this->container, $logger)?->clean();
    }

    private function customFields(): ?CustomFieldInstaller
    {
        $repository = $this->container?->get('custom_field_set.repository');

        return $repository instanceof EntityRepository ? new CustomFieldInstaller($repository) : null;
    }
}
