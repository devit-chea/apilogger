<?php
/**
 * Data-exchange metadata (X-Road / CamDX headers, correlation ids) and outbound call logging (Laravel HTTP client).
 */
$overrides = [
    'apilogger.driver'                       => 'db',
    'apilogger.payload_rules'                => [],
    'apilogger.response_rules'               => [],
    'apilogger.payload_keys'                 => [],
    'apilogger.response_keys'                => [],
    'apilogger.rules.database'               => false,
    'apilogger.hidden_fields'                => ['password'],
    'apilogger.exchange.enabled'             => true,
    'apilogger.exchange.response_header'     => 'X-Correlation-Id',
    'apilogger.outbound.enabled'             => true,
    'apilogger.outbound.forward_correlation' => true,
    'apilogger.outbound.exclude_hosts'       => ['ignored.test'],
];
require __DIR__ . '/../bootstrap.php';

use GDI\ApiLogger\Models\ApiLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

migrate_package();

// The package's own DB driver: a host logger (core-api-v3's GatewayDatabaseLogger) needs host-only columns.
app()->instance(\GDI\ApiLogger\Contracts\ApiLoggerInterface::class, new \GDI\ApiLogger\Drivers\DatabaseLogger());

$xroadUrl = 'http://ss.test/r1/CAMBODIA/GOV/CAMDX-000003/TRANSACTION-PORTAL/statistics/v1?from=2026-01-01';
Http::fake([
    'ss.test/*'      => Http::response(['ok' => true, 'password' => 'x'], 200, ['X-Road-Id' => 'xrd-out-42', 'X-Road-Request-Hash' => 'hash-abc']),
    'ignored.test/*' => Http::response('fine', 200),
    'down.test/*'    => fn () => throw new \GuzzleHttp\Exception\ConnectException('Connection refused', new \GuzzleHttp\Psr7\Request('GET', 'http://down.test/x')),
]);

// A provider endpoint behind the apilogger middleware that calls another member's service through X-Road.
app('router')->middleware('apilogger')->post('/xr-check/{code}', function () {
    Http::withHeaders(['X-Road-Client' => 'CAMBODIA/GOV/CAMDX-000007/MOI-BILLING'])
        ->post('http://ss.test/r1/CAMBODIA/GOV/CAMDX-000003/TRANSACTION-PORTAL/statistics/v1?from=2026-01-01', ['password' => 'secret', 'n' => 1]);
    Http::get('http://ignored.test/ping');
    try {
        Http::get('http://down.test/x');
    } catch (\Throwable) {
    }

    return response()->json(['response' => true, 'message' => 'done']);
})->name('xr.check');
app('router')->getRoutes()->refreshNameLookups();

function call(string $uri, array $headers, array $data = []): \Symfony\Component\HttpFoundation\Response
{
    global $kernel;
    $server = [];
    foreach ($headers as $name => $value) {
        $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
    }
    $request  = Request::create($uri, 'POST', [], [], [], $server + ['CONTENT_TYPE' => 'application/json'], json_encode($data));
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return $response;
}

$response = call('/xr-check/A1', [
    'X-Road-Client'            => 'CAMBODIA/COM/CAMDX-000123/BANK-APP',
    'X-Road-Service'           => 'CAMBODIA/GOV/CAMDX-000001/GDI-GATEWAY/getData/v1',
    'X-Road-Id'                => 'xrd-in-1',
    'X-Road-UserId'            => 'KH-officer-7',
    'X-Road-Represented-Party' => 'COM/CAMDX-000999',
], ['password' => 'p', 'citizen_id' => '0123']);

check('inbound call answered', $response->getStatusCode() === 200, (string) $response->getStatusCode());
check('correlation id returned (X-Road-Id is used when no X-Correlation-Id)', $response->headers->get('X-Correlation-Id') === 'xrd-in-1', (string) $response->headers->get('X-Correlation-Id'));

$in = ApiLogger::where('direction', 'inbound')->latest('id')->first();
check('inbound entry saved', $in !== null);
check('inbound: client', $in?->client === 'CAMBODIA/COM/CAMDX-000123/BANK-APP', (string) $in?->client);
check('inbound: service', $in?->service === 'CAMBODIA/GOV/CAMDX-000001/GDI-GATEWAY/getData/v1', (string) $in?->service);
check('inbound: message id, user, represented party',
    $in?->message_id === 'xrd-in-1' && $in?->exchange_user === 'KH-officer-7' && $in?->represented_party === 'COM/CAMDX-000999');
check('inbound: correlation id', $in?->correlation_id === 'xrd-in-1');
check('inbound: no hashes while audit is off', $in?->request_hash === null && $in?->entry_hash === null);

$out = ApiLogger::where('direction', 'outbound')->with('response')->orderBy('id')->get();
check('outbound: excluded host not logged', $out->where('url', 'like', '%ignored.test%')->isEmpty() && !$out->contains(fn ($l) => str_contains($l->url, 'ignored.test')), $out->pluck('url')->implode(', '));
$x = $out->first(fn ($l) => str_contains($l->url, 'ss.test'));
check('outbound X-Road call logged', $x !== null, $out->pluck('url')->implode(', '));
check('outbound: linked to the inbound request', $x?->parent_log_id === $in?->log_id && $x?->correlation_id === 'xrd-in-1', "{$x?->parent_log_id} / {$x?->correlation_id}");
check('outbound: service from the /r1/ URL', $x?->service === 'CAMBODIA/GOV/CAMDX-000003/TRANSACTION-PORTAL/statistics', (string) $x?->service);
check('outbound: client from its X-Road-Client header', $x?->client === 'CAMBODIA/GOV/CAMDX-000007/MOI-BILLING', (string) $x?->client);
check('outbound: message id and request hash from the response', $x?->message_id === 'xrd-out-42' && $x?->xroad_request_hash === 'hash-abc');
check('outbound: method, status, duration', $x?->method === 'POST' && (int) $x?->status_code === 200 && $x?->duration !== null, "{$x?->method} {$x?->status_code} {$x?->duration}");
check('outbound: payload masked like inbound', str_contains((string) $x?->response?->payload, '"password":"***"'), (string) $x?->response?->payload);
check('outbound: response body stored', str_contains((string) $x?->response?->response, '"ok":true'), (string) $x?->response?->response);

$down = $out->first(fn ($l) => str_contains($l->url, 'down.test'));
check('outbound: failed connection logged without a status', $down !== null && $down->status_code === null && str_contains((string) $down->response?->response, 'Connection refused'),
    $down ? "{$down->status_code} " . $down->response?->response : 'missing');

Http::assertSent(fn ($request) => str_contains($request->url(), 'ss.test') && $request->header('X-Correlation-Id') === ['xrd-in-1']);
check('forward_correlation: header sent upstream', true);

// Correlation from a W3C traceparent, and a new id when there is none
$r = call('/xr-check/B2', ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01']);
check('traceparent: trace id becomes the correlation id', $r->headers->get('X-Correlation-Id') === '4bf92f3577b34da6a3ce929d0e0e4736', (string) $r->headers->get('X-Correlation-Id'));
$r = call('/xr-check/C3', []);
check('no correlation header: a new UUID', (bool) preg_match('/^[0-9a-f-]{36}$/', (string) $r->headers->get('X-Correlation-Id')), (string) $r->headers->get('X-Correlation-Id'));
$r = call('/xr-check/D4', ['X-Correlation-Id' => 'abc-123']);
check('X-Correlation-Id from the caller is kept', $r->headers->get('X-Correlation-Id') === 'abc-123');

// Outside a logged request (queue job, command): its own correlation id, no parent
Http::post('http://ss.test/r1/CAMBODIA/GOV/CAMDX-000003/TRANSACTION-PORTAL/statistics/v1');
$lone = ApiLogger::where('direction', 'outbound')->latest('id')->first();
check('outbound outside a request: no parent, own correlation id', $lone?->parent_log_id === null && $lone?->correlation_id !== null && $lone?->correlation_id !== 'abc-123');

// Queued writes (apilogger.queue.enabled, sync queue in checks): WriteApiLog resolves the logger
config(['apilogger.queue.enabled' => true]);
$before = ApiLogger::count();
call('/xr-check/Q1', ['X-Correlation-Id' => 'queued-1']);
config(['apilogger.queue.enabled' => false]);
check('queued write path saves the request and its calls', ApiLogger::where('correlation_id', 'queued-1')->count() >= 2, (string) (ApiLogger::count() - $before));

// Dashboard
$list = (string) send('GET', '/apilogger?q=xrd-in-1')->getContent();
check('list: q finds the request and its calls by correlation id', str_contains($list, 'xr-check/A1') && str_contains($list, 'ss.test') && !str_contains($list, 'xr-check/B2'));
$list = (string) send('GET', '/apilogger?direction=outbound&service=TRANSACTION-PORTAL')->getContent();
check('list: direction + service filter', str_contains($list, 'ss.test') && !str_contains($list, 'xr-check'));
$list = (string) send('GET', '/apilogger?client=CAMBODIA/COM/CAMDX-000123')->getContent();
check('list: consumer prefix filter', str_contains($list, 'xr-check/A1') && !str_contains($list, 'xr-check/B2'));
$show = (string) send('GET', '/apilogger/' . $in?->log_id)->getContent();
check('detail: exchange section and parts', str_contains($show, 'Data Exchange') && str_contains($show, 'CAMDX-000123') && str_contains($show, 'KH-officer-7'));
check('detail: same-transaction calls listed', str_contains($show, 'Same Transaction') && str_contains($show, 'called by this request'));
$showOut = (string) send('GET', '/apilogger/' . $x?->log_id)->getContent();
check('detail of the outbound call links back to its request', str_contains($showOut, 'made this call') && str_contains($showOut, 'Outbound'));

config(['apilogger.ui' => 'backpack']);
if (function_exists('backpack_view')) {
    $stubDir = '/tmp/apilogger-test/stub-views';
    @mkdir($stubDir . '/inc', 0777, true);
    file_put_contents($stubDir . '/inc/menu_items.blade.php', '');
    app('view')->getFinder()->prependNamespace('backpack.ui', $stubDir);
    $userClass = config('backpack.base.user_model_fqn', config('auth.providers.users.model'));
    $user = (new $userClass())->forceFill(['id' => 1, 'name' => 'Checker', 'email' => 'c@example.test']);
    // A host top bar may show the user's roles (core-api-v3: Spatie getRoleNames()); no roles table here.
    if (method_exists($user, 'roles')) {
        $user->setRelation('roles', collect());
    }
    auth(backpack_guard_name())->setUser($user);

    $r = send('GET', '/apilogger/' . $in?->log_id);
    check('backpack detail: exchange + same transaction', $r->getStatusCode() === 200 && str_contains((string) $r->getContent(), 'Same transaction'), (string) $r->getStatusCode());
    $r = send('GET', '/apilogger?direction=inbound');
    check('backpack list with exchange columns', $r->getStatusCode() === 200 && str_contains((string) $r->getContent(), 'CAMDX-000123/BANK-APP'), (string) $r->getStatusCode());
}

finish();
