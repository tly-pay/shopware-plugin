<?php declare(strict_types=1);

namespace TlyPay;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\DeactivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Shopware\Core\Framework\Plugin\Util\PluginIdProvider;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use TlyPay\Payment\TlyPaymentHandler;

class TlyPay extends Plugin
{
    public const PAYMENT_TECHNICAL_NAME = 'payment_tlypay_crypto';

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        // Public release constants come only from the file written at packaging time.
        foreach (ReleaseConfig::parameters() as $name => $value) {
            $container->setParameter($name, $value);
        }
    }

    /**
     * Registers the "Crypto payment" method, inactive until the plugin is activated. It allows
     * after-order payment so a customer can return to the same Payment from the account order page.
     * Checkout lists it only while the Sales Channel connection is ready.
     */
    public function install(InstallContext $installContext): void
    {
        parent::install($installContext);
        $this->upsertPaymentMethod($installContext->getContext(), false);
    }

    public function update(UpdateContext $updateContext): void
    {
        parent::update($updateContext);
        $this->upsertPaymentMethod($updateContext->getContext(), null);
    }

    public function activate(ActivateContext $activateContext): void
    {
        $this->upsertPaymentMethod($activateContext->getContext(), true);
        parent::activate($activateContext);
    }

    public function deactivate(DeactivateContext $deactivateContext): void
    {
        $this->upsertPaymentMethod($deactivateContext->getContext(), false);
        parent::deactivate($deactivateContext);
    }

    /**
     * The payment method stays (inactive) because orders reference it. Removing user data drops the
     * Payment association and Event tables and deletes every `TlyPay.` setting, which holds the
     * encrypted Sales Channel connections, pending authorizations, checkout modes and the installation
     * `client_ref`. Shopware removed this plugin's migration records first, so a reinstall recreates
     * the tables. Orders and their transactions are Shopware data and stay.
     */
    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);
        if ($this->container?->has('payment_method.repository')) {
            $this->upsertPaymentMethod($uninstallContext->getContext(), false);
        }
        if ($uninstallContext->keepUserData()) {
            return;
        }
        $db = $this->container?->get(Connection::class);
        if (!$db instanceof Connection) {
            throw new \RuntimeException('Shopware database connection is unavailable');
        }
        $db->executeStatement('DROP TABLE IF EXISTS `tly_pay_event`');
        $db->executeStatement('DROP TABLE IF EXISTS `tly_pay_payment`');
        $db->executeStatement("DELETE FROM `system_config` WHERE `configuration_key` LIKE 'TlyPay.%'");
    }

    /** @param ?bool $active Null keeps the current state. */
    private function upsertPaymentMethod(Context $context, ?bool $active): void
    {
        $repository = $this->container?->get('payment_method.repository');
        $plugins = $this->container?->get(PluginIdProvider::class);
        if (!$repository instanceof EntityRepository || !$plugins instanceof PluginIdProvider) {
            throw new \RuntimeException('Shopware payment method services are unavailable');
        }
        $criteria = (new Criteria())->addFilter(new EqualsFilter('handlerIdentifier', TlyPaymentHandler::class));
        $id = $repository->searchIds($criteria, $context)->firstId();
        $method = [
            'id' => $id ?? Uuid::randomHex(),
            'handlerIdentifier' => TlyPaymentHandler::class,
            'technicalName' => self::PAYMENT_TECHNICAL_NAME,
            'pluginId' => $plugins->getPluginIdByBaseClass(static::class, $context),
            'afterOrderEnabled' => true,
        ];
        if ($id === null) {
            // The name is the checkout title and stays the merchant's to edit and translate. No
            // description is set: the text under the title is the optional coin names sentence.
            $method += ['name' => 'Crypto payment'];
        }
        if ($active !== null) {
            $method['active'] = $active;
        } elseif ($id === null) {
            $method['active'] = false;
        }
        $repository->upsert([$method], $context);
    }
}
