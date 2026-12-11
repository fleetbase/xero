<?php

/*
 * What the tests share. Pest loads this file before any test (it is one of the files it looks
 * for in the test directory).
 */

use Fleetbase\Ledger\Accounting\MappingKind;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingCredential;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingMapping;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\InvoiceItem;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Xero\Client\XeroClient;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;

const XERO_TEST_TENANT = '11111111-2222-3333-4444-555555555555';

/**
 * A plain record standing in for a Fleet-Ops contact or vendor.
 */
class XeroTestCustomer extends Model
{
    protected $guarded = [];

    protected $primaryKey = 'uuid';

    public $incrementing = false;

    protected $keyType = 'string';
}

/**
 * An empty sqlite database with Ledger's accounting sync tables, made by Ledger's own
 * migrations so the tests follow whatever Ledger's schema is, and core's settings table.
 */
function xeroDatabase(): Capsule
{
    $container  = Container::getInstance();
    $capsule    = new Capsule($container);
    $dispatcher = new Dispatcher($container);

    $capsule->setEventDispatcher($dispatcher);
    Model::setEventDispatcher($dispatcher);
    Model::clearBootedModels();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'testing');
    // Core's own models (settings) name the `mysql` connection: here it is the same database.
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'mysql');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $capsule->getDatabaseManager()->setDefaultConnection('testing');
    $capsule->getConnection('mysql')->setPdo($capsule->getConnection('testing')->getPdo());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->bind('db.schema', fn () => $capsule->getConnection('testing')->getSchemaBuilder());
    Facade::clearResolvedInstance('db');
    Facade::clearResolvedInstance('db.schema');

    // Core's settings table, which Ledger reads for the public address of the API.
    $capsule->getConnection('testing')->getSchemaBuilder()->create('settings', function ($table) {
        $table->increments('id');
        $table->string('key')->unique();
        $table->text('value')->nullable();
    });

    $migrations = dirname((new ReflectionClass(AccountingConnection::class))->getFileName(), 3) . '/migrations';
    foreach (glob($migrations . '/*_create_ledger_accounting_*_table.php') as $migration) {
        (require $migration)->up();
    }

    return $capsule;
}

/**
 * A connection to a Xero organisation, with a token, that is not saved anywhere.
 *
 * @param array<string, mixed> $attributes
 * @param string|null          $accessToken null for a connection without a credential
 */
function xeroConnection(array $attributes = [], ?string $accessToken = 'access-token'): AccountingConnection
{
    $connection = new AccountingConnection();
    $connection->forceFill(array_merge([
        'uuid'         => (string) Str::uuid(),
        'company_uuid' => 'company-1',
        'provider'     => 'xero',
        'status'       => AccountingConnection::STATUS_CONNECTED,
        'external_id'  => XERO_TEST_TENANT,
        'currency'     => 'USD',
    ], $attributes));

    $credential = null;
    if ($accessToken !== null) {
        $credential = new AccountingCredential();
        $credential->forceFill(['uuid' => (string) Str::uuid(), 'kind' => AccountingCredential::KIND_TOKEN, 'access_token' => $accessToken, 'refresh_token' => 'refresh-token']);
    }
    $connection->setRelation('credential', $credential);

    return $connection;
}

/**
 * A connection saved in the test database, so mappings can be attached to it.
 *
 * @param array<string, mixed> $attributes
 */
function xeroSavedConnection(array $attributes = [], ?string $accessToken = 'access-token'): AccountingConnection
{
    $connection = xeroConnection($attributes, $accessToken);
    $credential = $connection->getRelation('credential');
    $connection->unsetRelation('credential');
    $connection->public_id ??= 'accounting_' . Str::random(8);
    $connection->save();
    $connection->setRelation('credential', $credential);

    return $connection;
}

/**
 * Choose what a connection maps to in Xero.
 */
function xeroMap(AccountingConnection $connection, string $kind, string $localKey, ?string $externalId, ?string $externalCode = null): AccountingMapping
{
    return AccountingMapping::create([
        'company_uuid'    => $connection->company_uuid,
        'connection_uuid' => $connection->uuid,
        'kind'            => $kind,
        'local_key'       => $localKey,
        'external_id'     => $externalId,
        'external_code'   => $externalCode,
    ]);
}

/**
 * The mappings nearly every push needs: a sales account, a bank account and two tax rates.
 */
function xeroDefaultMappings(AccountingConnection $connection): void
{
    xeroMap($connection, MappingKind::SALES_ACCOUNT, '', 'acc-sales', '200');
    xeroMap($connection, MappingKind::PAYMENT_ACCOUNT, '', 'acc-bank', '090');
    xeroMap($connection, MappingKind::TAX_RATE, '0', 'NONE', 'NONE');
    xeroMap($connection, MappingKind::TAX_RATE, '10', 'OUTPUT', 'OUTPUT');
}

/**
 * Have Ledger answer "nothing mapped" with null instead of an error, as it does for a provider
 * that says a connection needs no mapping of some kind. Xero never says that; this is how the
 * tests reach the code that copes with Ledger returning nothing. Returns a callback that
 * puts things back.
 */
function xeroWithoutMappingNeeds(): Closure
{
    $provider = new class extends Fleetbase\Ledger\Accounting\AbstractAccountingProvider implements Fleetbase\Ledger\Accounting\Contracts\DescribesMappingNeeds {
        public function key(): string
        {
            return 'xero';
        }

        public function label(): string
        {
            return 'Xero';
        }

        public function authorizeUrl(string $state, string $redirectUri): string
        {
            return '';
        }

        public function handleCallback(array $query, string $redirectUri): Fleetbase\Ledger\Accounting\DTO\AuthorizationResult
        {
            throw new LogicException('Not used.');
        }

        public function refresh(AccountingCredential $credential): Fleetbase\Ledger\Accounting\DTO\TokenSet
        {
            throw new LogicException('Not used.');
        }

        public function mappingNeeds(AccountingConnection $connection): array
        {
            return ['sales_account' => false, 'payment_accounts' => false, 'tax_rates' => false];
        }
    };

    $container = Container::getInstance();
    $registry  = new Fleetbase\Ledger\Accounting\AccountingProviderRegistry($container);
    $registry->register('xero', $provider);
    $container->instance(Fleetbase\Ledger\Accounting\AccountingProviderRegistry::class, $registry);

    return fn () => $container->forgetInstance(Fleetbase\Ledger\Accounting\AccountingProviderRegistry::class);
}

/**
 * An HTTP client that fails the test if a call is made that the test did not expect.
 *
 * @param array<string, mixed>|callable $responses what `Http::fake()` takes
 */
function xeroHttp(array|callable $responses = []): HttpFactory
{
    $http = new HttpFactory();
    $http->preventStrayRequests();
    $http->fake($responses);

    return $http;
}

function xeroClient(HttpFactory $http, ?CacheRepository $cache = null): XeroClient
{
    return new XeroClient($http, $cache ?? new CacheRepository(new ArrayStore()));
}

/**
 * A fake Xero Accounting API. Each key is a call as "METHOD path?query" (with `*` as a wildcard),
 * each value what Xero answers: a body for a 200, a ready response, or a callback taking the
 * request. A call the test did not list fails the test.
 *
 * @param array<string, mixed> $routes
 */
function xeroApi(array $routes): HttpFactory
{
    $http = new HttpFactory();
    $http->fake(function (Illuminate\Http\Client\Request $request) use ($routes) {
        $call = xeroCall($request);

        foreach ($routes as $pattern => $answer) {
            if (Str::is($pattern, $call)) {
                $answer = $answer instanceof Closure ? $answer($request) : $answer;

                return is_array($answer) ? HttpFactory::response($answer) : $answer;
            }
        }

        throw new LogicException("The test did not expect the Xero call [{$call}].");
    });

    return $http;
}

/**
 * A request as "METHOD path?query", relative to Xero's API.
 */
function xeroCall(Illuminate\Http\Client\Request $request): string
{
    return $request->method() . ' ' . urldecode(str_replace('https://api.xero.com/api.xro/2.0/', '', $request->url()));
}

/**
 * The calls a fake HTTP client saw, in order.
 *
 * @return string[]
 */
function xeroCalls(HttpFactory $http): array
{
    return $http->recorded()->map(fn (array $pair) => xeroCall($pair[0]))->all();
}

/**
 * The JSON body of the nth call a fake HTTP client saw.
 *
 * @return array<string, mixed>
 */
function xeroSent(HttpFactory $http, int $index): array
{
    return $http->recorded()->values()[$index][0]->data();
}

/**
 * A customer as an invoice has it.
 *
 * @param array<string, mixed> $attributes
 */
function xeroCustomer(array $attributes = []): XeroTestCustomer
{
    $customer = new XeroTestCustomer();
    $customer->forceFill(array_merge([
        'uuid'      => 'customer-1',
        'public_id' => 'contact_abc123',
        'name'      => 'Acme Freight Ltd',
        'email'     => 'accounts@acme.test',
        'phone'     => '+1 555 0100',
    ], $attributes));

    return $customer;
}

/**
 * An invoice with its lines, not saved anywhere.
 *
 * @param array<string, mixed>             $attributes
 * @param array<int, array<string, mixed>> $items      each a line's attributes; one 100.00 line taxed at 10% by default
 */
function xeroInvoice(array $attributes = [], ?array $items = null): Invoice
{
    $items ??= [['uuid' => 'item-1', 'description' => 'Delivery', 'quantity' => 2, 'unit_price' => 5000, 'amount' => 10000, 'tax_rate' => 10, 'tax_amount' => 1000]];

    $invoice = new Invoice();
    $invoice->forceFill(array_merge([
        'uuid'         => 'invoice-1',
        'public_id'    => 'invoice_abc123',
        'company_uuid' => 'company-1',
        'number'       => 'INV-0001',
        'date'         => '2026-12-01',
        'due_date'     => '2026-12-31',
        'currency'     => 'USD',
        'subtotal'     => 10000,
        'tax'          => 1000,
        'total_amount' => 11000,
        'status'       => 'sent',
    ], $attributes));

    $invoice->setRelation('items', collect($items)->map(function (array $item) {
        $line = new InvoiceItem();
        $line->forceFill($item);

        return $line;
    }));
    $invoice->setRelation('customer', xeroCustomer());
    $invoice->setRelation('order', null);

    return $invoice;
}

/**
 * A payment taken in Ledger, not saved anywhere.
 *
 * @param array<string, mixed> $attributes
 */
function xeroPayment(array $attributes = []): Transaction
{
    $payment = new Transaction();
    $payment->forceFill(array_merge([
        'uuid'           => 'transaction-1',
        'public_id'      => 'transaction_abc123',
        'amount'         => 11000,
        'currency'       => 'USD',
        'payment_method' => 'bank_transfer',
        'settled_at'     => '2026-12-05 10:00:00',
    ], $attributes));

    return $payment;
}

/**
 * A record's link to its Xero record, not saved anywhere.
 *
 * @param array<string, mixed> $attributes
 */
function xeroLink(array $attributes = []): AccountingLink
{
    $link = new AccountingLink();
    $link->forceFill(array_merge([
        'local_type'  => AccountingLink::TYPE_INVOICE,
        'local_uuid'  => 'invoice-1',
        'external_id' => 'xero-invoice-1',
        'state'       => AccountingLink::STATE_SYNCED,
    ], $attributes));

    return $link;
}

/**
 * A token shaped like the ones Xero issues: three base64url parts, the middle one the claims.
 *
 * @param array<string, mixed> $claims
 */
function xeroJwt(array $claims): string
{
    $encode = fn (array $part) => rtrim(strtr(base64_encode((string) json_encode($part)), '+/', '-_'), '=');

    return $encode(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . $encode($claims) . '.signature';
}

/**
 * Xero's body for a record it refused.
 */
function xeroValidationError(string ...$messages): array
{
    return [
        'ErrorNumber' => 10,
        'Type'        => 'ValidationException',
        'Message'     => 'A validation exception occurred',
        'Elements'    => [['ValidationErrors' => array_map(fn (string $message) => ['Message' => $message], $messages)]],
    ];
}
