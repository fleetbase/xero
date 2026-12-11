<?php

namespace Fleetbase\Xero\Providers;

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Providers\CoreServiceProvider;
use Fleetbase\Xero\XeroProvider;

// @codeCoverageIgnoreStart
if (!class_exists(CoreServiceProvider::class)) {
    throw new \Exception('Xero cannot be loaded without `fleetbase/core-api` installed!');
}
// @codeCoverageIgnoreEnd

/**
 * Xero extension service provider.
 *
 * Adds Xero to Ledger's accounting sync, so a company connects its Xero organisation from
 * Ledger's "Accounting sync" page, and loads the extension's configuration and its two
 * routes for the instance administrator's setup screen.
 */
class XeroServiceProvider extends CoreServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->register(CoreServiceProvider::class);
        $this->mergeConfigFrom(__DIR__ . '/../../config/xero.php', 'xero');

        // A Ledger from before accounting sync has no registry: Xero then has nowhere to
        // go, and installing it must not break the instance.
        if (!static::ledgerHasAccountingSync()) {
            return;
        }

        $this->app->afterResolving(AccountingProviderRegistry::class, function (AccountingProviderRegistry $registry): void {
            static::registerAccountingProvider($registry);
        });

        // Ledger may have built its registry before this provider was registered.
        if ($this->app->resolved(AccountingProviderRegistry::class)) {
            static::registerAccountingProvider($this->app->make(AccountingProviderRegistry::class));
        }
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        $this->loadRoutesFrom(__DIR__ . '/../routes.php');
    }

    /**
     * Whether the installed Ledger has accounting sync for Xero to plug into.
     */
    protected static function ledgerHasAccountingSync(): bool
    {
        return class_exists(AccountingProviderRegistry::class);
    }

    /**
     * Add Xero to an accounting provider registry, unless it is already there.
     */
    public static function registerAccountingProvider(AccountingProviderRegistry $registry): void
    {
        if (!$registry->has(XeroProvider::KEY)) {
            $registry->register(XeroProvider::KEY, XeroProvider::class);
        }
    }
}
