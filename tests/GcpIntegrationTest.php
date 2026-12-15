<?php
declare(strict_types=1);

// Isolated ThinkPHP + SQLite tests. No project .env, live database or cloud credentials are used.
// Run: php tests/GcpIntegrationTest.php (ext-pdo_sqlite and ext-openssl required).
$loader = require getenv('AZPANEL_TEST_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';
$root = dirname(__DIR__);
$loader->addPsr4('app\\', $root . '/app');
$temp = sys_get_temp_dir() . '/azpanel-gcp-integration-' . bin2hex(random_bytes(6));
mkdir($temp, 0700, true);
$app = new think\App($temp);
$app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $temp . '/cache/']]], 'cache');
$app->config->set(['default' => 'test', 'auto_timestamp' => true, 'connections' => ['test' => ['type' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'fields_strict' => true]]], 'database');
$app->config->set(['type' => 'file', 'path' => $temp . '/sessions/'], 'session');
$app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $temp . '/logs/']]], 'log');
$app->config->set(['type' => 'Think', 'cache_path' => $temp . '/templates/', 'tpl_cache' => false], 'view');
$app->initialize();
set_exception_handler(function (Throwable $error) { fwrite(STDERR, 'Test setup failed: ' . $error->getMessage() . "\n"); exit(1); });
require_once $root . '/database/migrations/20260913000000_gcp_account_table.php';
$app->db->query('SELECT 1');
$adapter = new Phinx\Db\Adapter\SQLiteAdapter(['connection' => $app->db->connect()->getPdo()]);
$migration = new GcpAccountTable('test', 20260913000000);
$migration->setAdapter($adapter);
$migration->change();
$app->db->execute('CREATE TABLE config (id INTEGER PRIMARY KEY, item TEXT, value TEXT, type TEXT)');
foreach (['version' => 'test', 'custom_text' => '', 'custom_script' => ''] as $item => $value) {
    $app->db->table('config')->insert(['item' => $item, 'value' => $value, 'type' => 'string']);
}
$app->db->execute('CREATE TABLE user_proxy (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, enabled INTEGER)');
$app->db->execute('CREATE TABLE user (id INTEGER PRIMARY KEY, personalise TEXT, passwd TEXT, status INTEGER DEFAULT 1, is_admin INTEGER DEFAULT 0, email TEXT)');
$app->db->execute('INSERT INTO user(id) VALUES(1),(2)');
chdir($root . '/public');
$passed = 0;
$failed = 0;
function verify(bool $condition, string $message = 'Assertion failed'): void { if (!$condition) throw new RuntimeException($message); }
function integration(string $name, callable $work): void
{
    global $passed, $failed;
    try { $work(); $passed++; echo "PASS {$name}\n"; }
    catch (Throwable $e) { $failed++; echo "FAIL {$name}: {$e->getMessage()}\n"; }
}
function controller(string $class, string $method = 'GET', array $params = [], bool $csrf = true)
{
    global $app;
    $request = (new think\Request())->setMethod($method)->withServer(['REQUEST_METHOD' => $method, 'HTTP_HOST' => 'localhost'])
        ->withHeader(['content-type' => 'application/x-www-form-urlencoded', 'x-gcp-csrf' => $csrf ? (string) session('gcp_csrf') : 'invalid']);
    if ($method === 'GET') $request->withGet($params);
    else $request->withInput(http_build_query($params));
    $app->instance('request', $request);
    $app->instance(think\Request::class, $request);
    return new $class($app);
}
function payload($response): array { return json_decode($response->getContent(), true); }

integration('Migration creates GCP account table and unique index', function () use ($app) {
    $columns = $app->db->query('PRAGMA table_info(gcp_account)');
    verify(in_array('credentials', array_column($columns, 'name'), true));
    $indexes = $app->db->query('PRAGMA index_list(gcp_account)');
    verify(in_array('uniq_user_gcp_project_service', array_column($indexes, 'name'), true));
});
integration('Unauthenticated access aborts before controller action', function () {
    session('is_login', 0);
    try { controller(app\controller\UserGcpServer::class); }
    catch (think\exception\HttpResponseException $e) { verify($e->getResponse()->getCode() === 302); return; }
    throw new RuntimeException('Expected login redirect');
});
session('is_login', 1); session('user_id', 1);
controller(app\controller\UserGcp::class);
integration('Missing CSRF token is rejected', function () {
    try { controller(app\controller\UserGcp::class, 'POST', [], false); }
    catch (think\exception\HttpResponseException $e) { verify($e->getResponse()->getCode() === 403); return; }
    throw new RuntimeException('Expected CSRF rejection');
});
integration('Conventional GET controller URLs cannot mutate resources', function () {
    foreach ([app\controller\UserGcp::class => ['save', 'update', 'delete'], app\controller\UserGcpServer::class => ['save', 'update', 'delete', 'changeIp', 'addIpv4', 'quickCreate']] as $class => $actions) {
        foreach ($actions as $action) {
            $response = controller($class)->$action(1);
            verify($response->getCode() === 405, $class . '/' . $action . ' accepted GET');
        }
    }
});
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($key, $private);
$credentials = json_encode(['type' => 'service_account', 'project_id' => 'test-project', 'client_email' => 'panel@test-project.iam.gserviceaccount.com', 'private_key_id' => 'synthetic-key', 'private_key' => $private]);
integration('Account save works without calling cloud APIs', function () use ($credentials) {
    $response = controller(app\controller\UserGcp::class, 'POST', ['name' => '<script>test</script>', 'credentials' => $credentials, 'mark' => 'fixture'])->save();
    verify(payload($response)['status'] === '1', 'Account save failed: ' . payload($response)['content']);
    verify(app\model\Gcp::count() === 1);
});
integration('Credentials are hidden from serialized model', function () {
    $account = app\model\Gcp::find(1);
    verify(!isset($account->toArray()['credentials']));
    verify(str_contains($account->credentials, 'PRIVATE KEY'));
});
integration('Blank edit preserves key and updates remark', function () {
    $before = app\model\Gcp::find(1)->credentials;
    $response = controller(app\controller\UserGcp::class, 'PUT', ['name' => 'Updated', 'credentials' => '', 'mark' => 'new mark'])->update(1);
    verify(payload($response)['status'] === '1', payload($response)['content']);
    $account = app\model\Gcp::find(1);
    verify($account->credentials === $before && $account->mark === 'new mark');
});
integration('Duplicate account rejected for same owner', function () use ($credentials) {
    $response = controller(app\controller\UserGcp::class, 'POST', ['name' => 'Duplicate', 'credentials' => $credentials])->save();
    verify(payload($response)['status'] === '0' && app\model\Gcp::count() === 1);
});
integration('Editing cannot silently switch project', function () use ($credentials) {
    $other = json_decode($credentials, true); $other['project_id'] = 'other-project';
    $response = controller(app\controller\UserGcp::class, 'PUT', ['name' => 'Other', 'credentials' => json_encode($other)])->update(1);
    verify(payload($response)['status'] === '0' && app\model\Gcp::find(1)->project_id === 'test-project');
});
integration('Every GCP resource endpoint enforces account ownership', function () {
    session('user_id', 2);
    $cases = [
        [app\controller\UserGcp::class, 'read', 'GET'], [app\controller\UserGcp::class, 'update', 'PUT'], [app\controller\UserGcp::class, 'delete', 'DELETE'],
        [app\controller\UserGcpServer::class, 'read', 'GET'], [app\controller\UserGcpServer::class, 'options', 'GET'], [app\controller\UserGcpServer::class, 'operation', 'GET'],
        [app\controller\UserGcpServer::class, 'save', 'POST'], [app\controller\UserGcpServer::class, 'update', 'PUT'], [app\controller\UserGcpServer::class, 'delete', 'DELETE'],
        [app\controller\UserGcpServer::class, 'changeIp', 'POST'], [app\controller\UserGcpServer::class, 'addIpv4', 'POST'],
        [app\controller\UserGcpServer::class, 'quickCreate', 'POST'],
    ];
    try {
        foreach ($cases as [$class, $action, $method]) {
            $data = payload(controller($class, $method, ['account_id' => 1])->$action(1));
            verify($data['status'] === '0' && str_contains($data['content'], '无权访问'), $class . '/' . $action . ' did not reject non-owner');
        }
    } finally { session('user_id', 1); }
});
integration('All GCP templates compile and render, escaping labels and hiding key', function () use ($temp) {
    app\model\Gcp::update(['name' => '<script>fixture</script>'], ['id' => 1]);
    $views = [
        'accounts' => [app\controller\UserGcp::class, 'index'],
        'add-account' => [app\controller\UserGcp::class, 'create'],
        'edit-account' => [app\controller\UserGcp::class, 'edit'],
        'instances' => [app\controller\UserGcpServer::class, 'index'],
        'create-instance' => [app\controller\UserGcpServer::class, 'create'],
    ];
    foreach ($views as $name => [$class, $action]) {
        $html = controller($class)->$action(1);
        verify(str_contains($html, 'data-gcp-page=') && str_contains($html, '/user/server/gcp'), 'Missing template content');
        verify(!str_contains($html, 'PRIVATE KEY') && !str_contains($html, '<script>fixture</script>'), 'Credential or unescaped label in view');
        file_put_contents($temp . '/' . $name . '.html', $html);
    }
});
class QuickCreateTestController extends app\controller\UserGcpServer
{
    protected function api(app\model\Gcp $account): app\service\GcpApi
    {
        global $quickHistory;
        $quickHistory = [];
        $stack = GuzzleHttp\HandlerStack::create(new GuzzleHttp\Handler\MockHandler([
            new GuzzleHttp\Psr7\Response(200, [], '{"access_token":"synthetic","expires_in":3600}'),
            new GuzzleHttp\Psr7\Response(200, [], '{"name":"operation-quick-test","status":"PENDING"}'),
        ]));
        $stack->push(GuzzleHttp\Middleware::history($quickHistory));
        return new app\service\GcpApi(app\service\GcpCredentials::parse($account->credentials), null, new GuzzleHttp\Client(['handler' => $stack]));
    }
}
integration('Quick endpoint uses current owner profile and ignores submitted password/config', function () use ($app) {
    global $quickHistory;
    $password = 'OwnerProfileAa123!';
    $app->db->table('user')->where('id', 1)->update(['personalise' => json_encode(['vm_default_credentials' => $password]), 'passwd' => 'PANEL_LOGIN_HASH']);
    $data = payload(controller(QuickCreateTestController::class, 'POST', ['account_id' => 1, 'user_id' => 2, 'password' => 'BrowserPasswordAa123!', 'zone' => 'us-west1-b', 'machine_type' => 'n2-standard-96'])->quickCreate());
    verify($data['status'] === '1', $data['content']);
    $body = json_decode((string) $quickHistory[1]['request']->getBody(), true);
    verify($body['machineType'] === 'zones/asia-east1-b/machineTypes/e2-micro');
    $metadata = array_column($body['metadata']['items'], 'value', 'key');
    verify(preg_match('/root:(\$6\$rounds=100000\$[a-f0-9]+\$[.\/A-Za-z0-9]+)/', $metadata['startup-script'], $matches) === 1);
    verify(hash_equals($matches[1], crypt($password, $matches[1])));
    verify(!str_contains(json_encode($data), $password) && !str_contains(json_encode($data), '$6$'));
    verify($data['data']['instance']['username'] === 'root');
});
integration('Quick endpoint fails without profile password and never uses panel login password', function () use ($app) {
    global $quickHistory;
    $app->db->table('user')->where('id', 1)->update(['personalise' => '{}']);
    $data = payload(controller(QuickCreateTestController::class, 'POST', ['account_id' => 1, 'vm_default_credentials' => 'BrowserPasswordAa123!'])->quickCreate());
    verify($data['status'] === '0' && str_contains($data['content'], '个人资料'));
    verify(count($quickHistory) === 0);
});
integration('Quick endpoints retain CSRF validation', function () {
    try { controller(QuickCreateTestController::class, 'POST', ['account_id' => 1], false); }
    catch (think\exception\HttpResponseException $e) { verify($e->getResponse()->getCode() === 403); return; }
    throw new RuntimeException('Expected CSRF rejection');
});

integration('Removing account leaves other owners intact', function () use ($app, $credentials) {
    $app->db->table('gcp_account')->insert(['user_id' => 2, 'name' => 'Other owner', 'project_id' => 'test-project', 'client_email' => 'panel@test-project.iam.gserviceaccount.com', 'credentials' => $credentials]);
    $response = controller(app\controller\UserGcp::class, 'DELETE')->delete(1);
    verify(payload($response)['status'] === '1');
    verify(app\model\Gcp::where('user_id', 2)->count() === 1);
});
integration('Empty account / instance creation views render', function () {
    foreach ([[app\controller\UserGcp::class, 'index'], [app\controller\UserGcpServer::class, 'index'], [app\controller\UserGcpServer::class, 'create']] as [$class, $action]) {
        verify(str_contains(controller($class)->$action(), 'data-gcp-page='));
    }
});
echo "{$passed} passed, {$failed} failed\nRendered views: {$temp}\n";
exit($failed > 0 ? 1 : 0);
