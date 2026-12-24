<?php declare(strict_types=1);

namespace TackQuote\TackQuote;

use Shopware\Core\Framework\Adapter\Cache\Event\HttpCacheCookieEvent;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\DeactivateContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\XmlFileLoader;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use TackQuote\TackQuote\Framework\Adapter\Cache\QuoteOnlyCacheCookieSubscriber;
use TackQuote\TackQuote\Service\TackQuoteApiClient;

/**
 * TackQuote Shopware 6 companion plugin.
 *
 * Primary catalog / order sync for Shopware still runs from TackQuote against
 * the Shopware Admin API (client-credentials OAuth) — see
 * apps/api/src/modules/integrations/shopware/shopware.service.ts and
 * Settings → Integrations → Shopware 6 in the seller portal. This plugin adds
 * the store-side half: a config screen for the TackQuote tenant/API details,
 * and a storefront "Request a Quote" button that submits into TackQuote's
 * public widget quote-request endpoint.
 *
 * Not published on the Shopware Store — install via a Composer path
 * repository or by copying this directory into `custom/plugins/`.
 */
class TackQuote extends Plugin
{
    public function build(ContainerBuilder $container): void
    {
        $loader = new XmlFileLoader($container, new FileLocator(__DIR__ . '/Resources/config'));
        $loader->load('services.xml');

        // HttpCacheCookieEvent is the extension point that lets a plugin add its own
        // dimension to the reverse-proxy cache key. It does not exist on every Shopware
        // version this plugin declares support for in composer.json, and a subscriber whose
        // getSubscribedEvents() names a missing class is a fatal error at container compile
        // time — i.e. the whole shop would fail to boot rather than lose one cache
        // dimension. So the subscriber is dropped when the class is absent; the quote-only
        // guard itself does not depend on it.
        //
        // UNVERIFIED: which Shopware minor first shipped HttpCacheCookieEvent. It is present
        // in 6.6.10.22 (the version verified against on disk); the guard here exists precisely
        // because that could not be confirmed for 6.5.x from the sources available.
        if (!class_exists(HttpCacheCookieEvent::class)
            && $container->hasDefinition(QuoteOnlyCacheCookieSubscriber::class)) {
            $container->removeDefinition(QuoteOnlyCacheCookieSubscriber::class);
        }

        parent::build($container);
    }

    /**
     * Uninstall without "keep data" removes the saved TackQuote General forms list
     * (`TackQuote.config.generalForms`) for every sales channel. Shopware removes the
     * settings declared in config.xml itself; this key is not declared there.
     */
    public function uninstall(UninstallContext $uninstallContext): void
    {
        // Lane n10 G2: before the saved API key goes away with the plugin's settings.
        $this->sendLifecycle('uninstalled');
        parent::uninstall($uninstallContext);
        if ($uninstallContext->keepUserData()) {
            return;
        }
        $connection = $this->container?->get(Connection::class);
        if ($connection instanceof Connection) {
            $connection->executeStatement(
                'DELETE FROM system_config WHERE configuration_key = :key',
                ['key' => 'TackQuote.config.generalForms']
            );
        }
    }

    /**
     * Lane n10 G2. Shopware calls activate() and deactivate() BEFORE the state changes
     * (developer.shopware.com, "Plugin lifecycle"), so TackQuote hears about it either way.
     */
    public function activate(ActivateContext $activateContext): void
    {
        $this->sendLifecycle('activated');
        parent::activate($activateContext);
    }

    public function deactivate(DeactivateContext $deactivateContext): void
    {
        $this->sendLifecycle('deactivated');
        parent::deactivate($deactivateContext);
    }

    /**
     * Built from core services, not from this plugin's own: while the plugin is inactive
     * its services.xml is not in the container. Never throws; skipped when either service
     * is missing.
     */
    private function sendLifecycle(string $event): void
    {
        $container = $this->container;
        if ($container === null || !$container->has(HttpClientInterface::class) || !$container->has(SystemConfigService::class)) {
            return;
        }
        try {
            $http = $container->get(HttpClientInterface::class);
            $config = $container->get(SystemConfigService::class);
            if ($http instanceof HttpClientInterface && $config instanceof SystemConfigService) {
                (new TackQuoteApiClient($http, $config))->notifyLifecycle($event, self::pluginVersion());
            }
        } catch (\Throwable) {
            // A lifecycle notice must never stop the merchant changing the plugin.
        }
    }

    /** This plugin's version from its own composer.json, or null. */
    private static function pluginVersion(): ?string
    {
        $raw = @file_get_contents(\dirname(__DIR__) . '/composer.json');
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) && isset($data['version']) && is_string($data['version']) ? $data['version'] : null;
    }
}
