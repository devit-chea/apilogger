<?php
/**
 * Dashboard in Backpack mode (apilogger.ui = backpack): every page renders inside the host's Backpack layout,
 * and 'standalone' keeps the self-contained pages. Skipped when the host has no Backpack.
 */
$overrides = [
    'apilogger.driver'         => 'db',
    'apilogger.ui'             => 'backpack',
    'apilogger.rules.database' => true,
    'apilogger.payload_rules'  => [],
    'apilogger.response_rules' => [],
];
require __DIR__ . '/../bootstrap.php';

if (!function_exists('backpack_view')) {
    echo "SKIP host has no Laravel Backpack\n";
    finish();
}

migrate_package();

// The host's sidebar (core-api-v3: @can checks on Spatie permission tables) isn't part of the package:
// render an empty menu instead, so only the package pages and Backpack's own layout are tested.
$stubDir = '/tmp/apilogger-test/stub-views';
@mkdir($stubDir . '/inc', 0777, true);
file_put_contents($stubDir . '/inc/menu_items.blade.php', '');
app('view')->getFinder()->prependNamespace('backpack.ui', $stubDir);

// Backpack's top bar shows the signed-in user; sign in an unsaved user on Backpack's guard.
$userClass = config('backpack.base.user_model_fqn', config('auth.providers.users.model'));
$user = new $userClass();
$user->forceFill(['id' => 1, 'name' => 'Checker', 'email' => 'checker@example.test']);
// A host top bar may show the user's roles (core-api-v3: Spatie getRoleNames()); no roles table here.
if (method_exists($user, 'roles')) {
    $user->setRelation('roles', collect());
}
auth(backpack_guard_name())->setUser($user);
auth()->setUser($user);

// One log entry and one rule to show.
// The package's own DB driver: a host logger (core-api-v3's GatewayDatabaseLogger) needs host-only columns.
$logger = new \GDI\ApiLogger\Drivers\DatabaseLogger();
app()->instance(\GDI\ApiLogger\Contracts\ApiLoggerInterface::class, $logger);
$logger->save([
    'id' => 'log_backpackcheck', 'method' => 'POST', 'url' => 'http://localhost/api/v3/x', 'status_code' => 201,
    'duration' => 12.5, 'ip' => '127.0.0.1', 'user_id' => 1, 'controller' => 'XController', 'action' => 'store',
    'models' => 'User,Site', 'payload' => '{"a":1}', 'response' => '{"response":true,"message":"ok"}',
    'logged_at' => now()->toDateTimeString(),
]);
$rule = \GDI\ApiLogger\Models\ApiLoggerRule::create([
    'type' => 'response', 'pattern' => 'api/v3/x', 'action' => 'keep', 'keys' => ['response'], 'priority' => 10, 'enabled' => true,
]);

$isBackpack = fn (string $html) => str_contains($html, 'bp-section="page-heading"') && !str_contains($html, '--accent: #6c63ff');

$pages = [
    'logs list'    => ['/apilogger', 'log_backpackcheck'],
    'log detail'   => ['/apilogger/log_backpackcheck', 'apilogger-payload'],
    'response'     => ['/apilogger/log_backpackcheck/response', '&quot;message&quot;: &quot;ok&quot;'],
    'statistics'   => ['/apilogger/stats?group=service', 'Top services'],
    'rules list'   => ['/apilogger/rules', 'api/v3/x'],
    'rule create'  => ['/apilogger/rules/create', 'name="keys_text"'],
    'rule edit'    => ["/apilogger/rules/{$rule->id}/edit", 'Save changes'],
];
foreach ($pages as $label => [$uri, $expect]) {
    $response = send('GET', $uri);
    $html = (string) $response->getContent();
    $ok = $response->getStatusCode() === 200 && $isBackpack($html) && str_contains($html, $expect);
    $error = $response->exception ?? null;
    $why = $response->getStatusCode() . ($error ? ' ' . get_class($error) . ': ' . $error->getMessage() : '');
    check("backpack: {$label} renders in the Backpack layout", $ok, $why);
}

$html = (string) send('GET', '/apilogger')->getContent();
// Breadcrumbs are up to the host's layout (core-api-v3's own layout shows the last one as the top-bar title instead).
check('backpack: breadcrumbs (or their title) and nav tabs',
    (str_contains($html, 'breadcrumb') || str_contains($html, 'API logs')) && str_contains($html, 'Statistics') && str_contains($html, 'Storage rules'));

$response = send('GET', '/apilogger/rules/create?type=payload');
check('backpack: create form preselects ?type', str_contains((string) $response->getContent(), 'value="payload"  selected'));

$response = send('POST', '/apilogger/rules', [
    'type' => 'payload', 'pattern' => 'api/v3/y', 'action' => 'keep', 'keys_text' => '', 'priority' => 5, 'enabled' => 1,
]);
check('backpack: validation still redirects back', $response->getStatusCode() === 302);

config(['apilogger.ui' => 'standalone']);
$html = (string) send('GET', '/apilogger')->getContent();
check("standalone: 'standalone' keeps the self-contained page", str_contains($html, '--accent: #6c63ff') && !str_contains($html, 'bp-section="page-heading"'));

finish();
