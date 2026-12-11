<?php

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Providers\CoreServiceProvider;
use Fleetbase\TestSupport\RouteRegistrar;
use Fleetbase\TestSupport\TestContainer;
use Fleetbase\Xero\Providers\XeroServiceProvider;
use Fleetbase\Xero\XeroProvider;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Facade;

/** A fresh application, so one test's registry is not another's. */
function xeroApplication(): TestContainer
{
    $app = new TestContainer();
    $app->instance(Illuminate\Contracts\Container\Container::class, $app);
    // A Laravel application has a cache store bound; the provider's client keeps rate-limit pauses in it.
    $app->instance(Illuminate\Contracts\Cache\Repository::class, new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));
    $app->instance('config', new ConfigRepository(['xero' => ['client_id' => 'from-the-instance']]));
    $app->instance('router', new RouteRegistrar());

    return $app;
}

/** The provider on an instance whose Ledger is older than accounting sync. */
class XeroServiceProviderOnOldLedger extends XeroServiceProvider
{
    protected static function ledgerHasAccountingSync(): bool
    {
        return false;
    }
}

afterEach(function () {
    // Routes are declared through the Route facade, which follows the application in use.
    Facade::setFacadeApplication(Illuminate\Container\Container::getInstance());
    Facade::clearResolvedInstances();
});

test('registering adds Xero to every accounting provider registry Ledger builds', function () {
    $app = xeroApplication();

    (new XeroServiceProvider($app))->register();

    $registry = $app->make(AccountingProviderRegistry::class);

    expect($app->registeredProviders)->toBe([CoreServiceProvider::class])
        ->and($registry->has('xero'))->toBeTrue()
        ->and($registry->get('xero'))->toBeInstanceOf(XeroProvider::class)
        // The package's defaults sit under what the instance configured.
        ->and($app['config']->get('xero.client_id'))->toBe('from-the-instance')
        ->and($app['config']->get('xero.token_url'))->toBe('https://identity.xero.com/connect/token')
        ->and($app['config']->get('xero.scopes'))->toContain('offline_access', 'accounting.invoices');
});

test('a registry Ledger built before Xero was registered gets Xero too', function () {
    $app = xeroApplication();
    $app->singleton(AccountingProviderRegistry::class);
    $registry = $app->make(AccountingProviderRegistry::class);

    expect($registry->has('xero'))->toBeFalse();

    (new XeroServiceProvider($app))->register();

    expect($registry->has('xero'))->toBeTrue();
});

test('on a Ledger without accounting sync the extension loads and registers nothing', function () {
    $app = xeroApplication();

    (new XeroServiceProviderOnOldLedger($app))->register();

    expect($app->make(AccountingProviderRegistry::class)->has('xero'))->toBeFalse()
        ->and($app['config']->get('xero.token_url'))->toBe('https://identity.xero.com/connect/token');
});

test('Xero is registered once however often it is asked', function () {
    $registry = new AccountingProviderRegistry(xeroApplication());

    XeroServiceProvider::registerAccountingProvider($registry);
    XeroServiceProvider::registerAccountingProvider($registry);

    expect($registry->keys())->toBe(['xero']);
});

test('booting loads the routes for the administrator\'s setup screen, for administrators only', function () {
    $app = xeroApplication();
    Facade::setFacadeApplication($app);
    Facade::clearResolvedInstances();
    RouteRegistrar::reset();

    (new XeroServiceProvider($app))->boot();

    expect(RouteRegistrar::$routes)->toBe([
        ['method' => 'GET', 'uri' => 'xero/int/v1/app', 'action' => 'XeroAppController@show', 'middleware' => ['fleetbase.protected', Fleetbase\Http\Middleware\AdminGuard::class]],
        ['method' => 'POST', 'uri' => 'xero/int/v1/app/test', 'action' => 'XeroAppController@test', 'middleware' => ['fleetbase.protected', Fleetbase\Http\Middleware\AdminGuard::class]],
    ]);
});

test('the route prefixes can be changed in config and fall back when they are not text', function () {
    $app = xeroApplication();
    $app['config']->set('xero.api.routing', ['prefix' => 'accounting-xero', 'internal_prefix' => ['not', 'text']]);
    Facade::setFacadeApplication($app);
    Facade::clearResolvedInstances();
    RouteRegistrar::reset();

    require dirname(__DIR__, 3) . '/src/routes.php';

    $app['config']->set('xero.api.routing', ['prefix' => null, 'internal_prefix' => 'internal']);
    require dirname(__DIR__, 3) . '/src/routes.php';

    expect(array_column(RouteRegistrar::$routes, 'uri'))->toBe(['accounting-xero/int/v1/app', 'accounting-xero/int/v1/app/test', 'xero/internal/v1/app', 'xero/internal/v1/app/test']);
});
