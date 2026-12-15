<?php
declare(strict_types=1);

// Exercise the project's actual route table, controller initializers and SQLite storage.
// No HTTP server, provider clients or real DNS lookups are needed.
use app\controller\ProxyController;
use app\service\PublicEndpoint;
use think\exception\HttpResponseException;
use think\exception\RouteNotFoundException;

$loader = require getenv('AZPANEL_TEST_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';
$root = dirname(__DIR__);
$loader->addPsr4('app\\', $root . '/app');
$temp = sys_get_temp_dir() . '/panel-access-' . bin2hex(random_bytes(8));
mkdir($temp . '/storage', 0700, true);
$app = new think\App($temp);
$app->config->set(require $root . '/config/route.php', 'route');
$app->config->set(['default' => 'test', 'connections' => ['test' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
]]], 'database');
$app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $temp . '/cache/']]], 'cache');
$app->config->set(['type' => 'file', 'path' => $temp . '/sessions/'], 'session');
$app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $temp . '/logs/']]], 'log');
$app->initialize();
set_exception_handler(static function (Throwable $e) {
    fwrite(STDERR, $e . PHP_EOL);
    exit(1);
});
if (root_path() !== $temp . '/') {
    throw new RuntimeException('Unexpected test directory');
}
require $root . '/route/app.php';
$_SERVER['HTTP_HOST'] = 'untrusted.example.test';
$app->env->set('app.share_origin', '');
$app->env->set('app.trusted_share_origins', '');
$checks = 0;
function checkAccess(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
}
function deniedEndpoint(callable $work): void
{
    try {
        $work();
    } catch (InvalidArgumentException $e) {
        checkAccess(true, 'blocked');
        return;
    }
    throw new RuntimeException('Unexpected public endpoint acceptance');
}
function panel(string $method, string $path, array $input = [], string $csrf = ''): think\Response
{
    global $app;
    $request = (new think\Request())->setMethod($method)->setPathinfo(ltrim($path, '/'))->setUrl($path)
        ->withServer(['REQUEST_METHOD' => $method, 'HTTP_HOST' => $_SERVER['HTTP_HOST']])
        ->withHeader(['x-cloud-csrf' => $csrf, 'content-type' => 'application/json', 'accept' => '*/*']);
    if ($method === 'GET') {
        $request->withGet($input);
    } else {
        $request->withInput(json_encode($input, JSON_THROW_ON_ERROR));
    }
    $app->instance('request', $request);
    $app->instance(think\Request::class, $request);
    try {
        return $app->route->dispatch($request);
    } catch (RouteNotFoundException $e) {
        return json([], 404);
    } catch (HttpResponseException $e) {
        return $e->getResponse();
    }
}

foreach (['127.0.0.1', '10.10.1.1', '100.64.5.6', '169.254.169.254', '168.63.129.16',
    '192.168.2.2', '224.0.0.1', '0.0.0.0', '::1', '::ffff:127.0.0.1', 'fc00::1', '[fe80::2]',
    '64:ff9b::a00:1', '2002:7f00:1::1', 'localhost', '127.1', '2130706433', 'a@proxy.test'] as $host) {
    deniedEndpoint(fn() => PublicEndpoint::resolve($host, fn() => [['ip' => '8.8.8.8']]));
}
deniedEndpoint(fn() => PublicEndpoint::resolve('proxy.test', fn() => [['ip' => '8.8.8.8'], ['ipv6' => '::1']]));
deniedEndpoint(fn() => PublicEndpoint::resolve('proxy.test', fn() => []));
checkAccess(PublicEndpoint::resolve('proxy.test', fn() => [['ip' => '8.8.8.8']]) === '8.8.8.8', 'pinned address');
checkAccess(ProxyController::createProxyUrl('http', '8.8.8.8', 80, 'name', 'p@ss') === 'http://name:p%40ss@8.8.8.8:80', 'proxy encoding');
checkAccess(ProxyController::createProxyUrl('socks5', '[2606:4700:4700::1111]', 80) === 'socks5h://[2606:4700:4700::1111]:80', 'IPv6');
$sample = '/share?token=' . str_repeat('a', 24);
foreach (['http://panel.test' . $sample, 'https://name@panel.test' . $sample, 'https://panel.test:2222' . $sample,
    'https://panel.test/other', 'https://panel.test' . $sample . '&other=1', 'https://panel.test' . $sample . '#fragment'] as $url) {
    deniedEndpoint(fn() => PublicEndpoint::validateUrl($url, 'share'));
}
deniedEndpoint(fn() => PublicEndpoint::validateUrl('https://page.test/api/v2/proxy/list/', 'webshare'));
checkAccess(PublicEndpoint::validateUrl('https://panel.test' . $sample, 'share')['host'] === 'panel.test', 'legacy share');
checkAccess(PublicEndpoint::validateUrl(ProxyController::WEBSHARE_LIST_URL, 'webshare')['host'] === 'proxy.webshare.io', 'Webshare');

foreach (['/notify/telegram', '/notify/email', '/user/profile/sshkey', '/tools/msg'] as $path) {
    checkAccess(panel('GET', $path)->getCode() === 404, 'Unregistered GET ' . $path);
}
$uuid = '12345678-1234-4567-8123-123456789abc';
checkAccess(panel('GET', '/user/progress/' . $uuid)->getCode() === 302, 'progress requires login');
foreach (['rg.qa(1)', 'rg.qa%281%29/items', rawurlencode('项目.一(2).html') . '/items'] as $path) {
    checkAccess(panel('GET', '/user/azure/resources/1/' . $path)->getCode() === 302, 'group route ' . $path);
}
$app->db->execute('CREATE TABLE user (id INTEGER PRIMARY KEY, email TEXT, status INTEGER DEFAULT 1, is_admin INTEGER DEFAULT 0)');
$app->db->execute('INSERT INTO user(id) VALUES (1),(2)');
session('is_login', 1);
session('user_id', 1);
session('cloud_csrf', 'session-csrf');
$mutations = [
    'POST' => ['/user/share/1/renew', '/user/share/1/copy', '/user/aws', '/user/aws/1/region', '/user/azure', '/user/azure/share', '/user/azure/quota/1',
        '/user/azure/cost/1', '/user/azure/refresh', '/user/azure/refresh/1', '/user/azure/update/1',
        '/user/azure/malaysiawest/1', '/user/profile/sshkey', '/user/proxy', '/user/proxy/api/test',
        '/proxy/test', '/user/server/aws', '/user/server/azure'],
    'PUT' => ['/user/azure/share', '/user/aws/1', '/user/azure/1', '/user/profile/personalise', '/user/proxy/1'],
    'DELETE' => ['/user/aws/1', '/user/azure/1', '/user/azure/disabled', '/user/azure/resources', '/user/proxy/1'],
];
foreach ($mutations as $method => $paths) {
    foreach ($paths as $path) {
        foreach (['', 'invalid'] as $bad) {
            checkAccess(panel($method, $path, [], $bad)->getCode() === 403, "CSRF $method $path");
        }
    }
}

$db = $app->db;
$db->execute('CREATE TABLE task (id INTEGER PRIMARY KEY, user_id INTEGER, task_uuid TEXT, status TEXT, schedule INT, current TEXT)');
$db->table('task')->insert(['user_id' => 1, 'task_uuid' => $uuid, 'status' => 'running', 'schedule' => 35]);
checkAccess(panel('GET', '/user/progress/' . $uuid)->getData()['schedule'] === 35, 'poll with browser Accept */*');
session('user_id', 2);
checkAccess(panel('GET', '/user/progress/' . $uuid)->getData()['schedule'] === 0, 'progress isolated by user');
session('user_id', 1);
$db->execute('CREATE TABLE azure (id INTEGER PRIMARY KEY, user_id INTEGER, az_email TEXT, az_passwd TEXT, az_sub_id TEXT, az_api TEXT)');
$db->execute('CREATE TABLE azure_server (id INTEGER PRIMARY KEY, user_id INTEGER, account_id INTEGER, vm_id TEXT)');
$db->execute('CREATE TABLE share (id INTEGER PRIMARY KEY, user_id INTEGER, token TEXT, created_at INTEGER, content TEXT, count INTEGER, is_use INTEGER DEFAULT 0)');
foreach ([1, 2] as $user) {
    $db->table('azure')->insert(['id' => $user, 'user_id' => $user, 'az_email' => "user$user@example.test", 'az_sub_id' => $uuid,
        'az_api' => json_encode(['appId' => $uuid, 'tenant' => $uuid, 'password' => 'private-test-entry'])]);
    $db->table('azure_server')->insert(['user_id' => $user, 'account_id' => $user]);
}
foreach (['a%2Fb', '%2e%2e', 'bad.', 'a%252Fb', str_repeat('a', 91)] as $name) {
    checkAccess(panel('GET', '/user/azure/resources/1/' . $name . '/items')->getCode() === 422, 'reject invalid group ' . $name);
}
$denied = panel('POST', '/user/azure/share', ['share_link' => 'https://127.0.0.1' . $sample], 'session-csrf');
checkAccess($denied->getData()['status'] === '0' && str_contains($denied->getData()['content'], '公网'), 'local share rejected before fetch');
$bad = panel('PUT', '/user/azure/share', ['account_set' => [1, 2]], 'session-csrf');
checkAccess($bad->getData()['status'] === '0' && $db->table('azure')->count() === 2 && $db->table('azure_server')->count() === 2, 'foreign ID prevents all changes');
$good = panel('PUT', '/user/azure/share', ['account_set' => [1]], 'session-csrf');
checkAccess($good->getData()['status'] === 1 && $db->table('azure')->count() === 1 && $db->table('azure_server')->count() === 1, 'share own account');
$share = $db->table('share')->find(1);
checkAccess(panel('POST', '/user/share/1/copy', [], 'session-csrf')->getData()['path'] === '/share?token=' . $share['token'], 'explicit copy');
session('user_id', 2);
checkAccess(panel('POST', '/user/share/1/copy', [], 'session-csrf')->getCode() === 404, 'share ownership');
session('user_id', 1);
checkAccess(str_starts_with($share['content'], 'enc:v1:') && !str_contains($share['content'], 'private-test-entry'), 'encrypted share storage');
checkAccess(panel('GET', '/share', ['token' => ''])->getCode() === 404, 'empty token');
checkAccess(panel('GET', '/share', ['token' => $share['token']])->getData()['content'][0]['password'] === 'private-test-entry', 'read encrypted share');
checkAccess(panel('GET', '/share', ['token' => $share['token']])->getCode() === 404, 'reject replay');
checkAccess($db->table('share')->where('id', 1)->value('content') === '', 'erase redeemed secret');
checkAccess(panel('POST', '/user/share/1/copy', [], 'session-csrf')->getCode() === 404, 'used link unavailable');
checkAccess(panel('POST', '/user/share/1/renew', [], 'session-csrf')->getCode() === 404, 'used link cannot be renewed');
checkAccess($good->getData()['share_link'] === '/share?token=' . $share['token'], 'ignore incoming Host');
$app->env->set('app.share_origin', 'https://my.example.test:8443');
$app->env->set('app.trusted_share_origins', 'https://partner.example.test:9443');
checkAccess(PublicEndpoint::shareLink(str_repeat('a', 24)) === 'https://my.example.test:8443' . $sample, 'configured non-standard origin');
checkAccess(PublicEndpoint::validateUrl('https://partner.example.test:9443' . $sample, 'share')['port'] === 9443, 'allow trusted partner');
deniedEndpoint(fn() => PublicEndpoint::validateUrl('https://other.example.test:9443' . $sample, 'share'));
deniedEndpoint(fn() => PublicEndpoint::validateUrl('https://partner.example.test:9443' . $sample, 'proxy'));
$legacy = ['user_id' => 1, 'created_at' => time(), 'content' => '[{"tenant":"example"}]'];
$db->table('share')->insert(['token' => str_repeat('b', 24)] + $legacy);
checkAccess(panel('GET', '/share', ['token' => str_repeat('b', 24)])->getData()['content'][0]['tenant'] === 'example', 'legacy share read');

$expired = str_repeat('c', 24);
$db->table('share')->insert(['token' => $expired, 'created_at' => time() - 86400] + $legacy);
checkAccess(panel('GET', '/share', ['token' => $expired])->getCode() === 404, 'expire at exactly 24 hours');
checkAccess(panel('POST', '/user/share/3/copy', [], 'session-csrf')->getCode() === 404, 'do not copy expired link');
session('user_id', 2);
checkAccess(panel('POST', '/user/share/3/renew', [], 'session-csrf')->getCode() === 404, 'renewal restricted to owner');
session('user_id', 1);
checkAccess(panel('POST', '/user/share/3/renew', [], 'session-csrf')->getData()['status'] === '1', 'renew unused expired share');
checkAccess(panel('POST', '/user/share/3/renew', [], 'session-csrf')->getCode() === 404, 'cannot reissue active share');
$renewed = $db->table('share')->where('id', 3)->value('token');
checkAccess($renewed !== $expired && panel('GET', '/share', ['token' => $expired])->getCode() === 404, 'expired token remains invalid');
$db->table('user')->where('id',1)->update(['status'=>0]);
checkAccess(panel('GET', '/share', ['token' => $renewed])->getCode() === 404, 'disabled user shares inaccessible');
checkAccess(panel('GET', '/user/progress/' . $uuid)->getCode() === 302 && !session('user_id'), 'revoke disabled session');
$db->table('user')->where('id',1)->update(['status'=>1]);
checkAccess(panel('GET', '/share', ['token' => $renewed])->getData()['content'][0]['tenant'] === 'example', 'renewed secret decrypts');
checkAccess(panel('GET', '/share', ['token' => $renewed])->getCode() === 404, 'renewed secret single-use');

session('is_login', 1);
session('user_id', 1);
session('is_admin', 1);
session('cloud_csrf', 'session-csrf');
checkAccess(panel('GET', '/admin/user/99/edit')->getCode() === 302 && !session('is_admin'), 'revoked administrator');
$db->table('user')->where('id', 1)->update(['is_admin' => 1, 'email' => 'admin@example.test']);
$db->table('user')->where('id', 2)->update(['email' => 'removed@example.test']);
foreach (['GET' => '/admin/user/99/edit', 'PATCH' => '/admin/user/remark/99', 'PUT' => '/admin/user/99',
    'DELETE' => '/admin/user/99'] as $method => $path) {
    checkAccess(panel($method, $path, ['remark' => 'example'], 'session-csrf')->getCode() === 404, 'missing user ' . $method);
}
checkAccess(panel('DELETE', '/admin/user/1', [], 'session-csrf')->getData()['status'] === '0', 'prevent self-deletion');
checkAccess(panel('PUT', '/admin/user/1', ['status' => 0, 'admin' => 1], 'session-csrf')->getData()['status'] === '0', 'prevent self-disable');

$db->table('azure_server')->where('user_id', 2)->update(['vm_id' => 'shared']);
$db->execute("INSERT INTO azure_server(user_id,vm_id) VALUES(1,'shared'),(2,'owned')");
$db->execute('CREATE TABLE azure_server_traffic (uuid TEXT)');
$db->execute("INSERT INTO azure_server_traffic VALUES('shared'),('owned')");
$db->execute('CREATE TABLE aws_server (account_id INTEGER)');
$db->execute('INSERT INTO aws_server VALUES(1),(2)');
$tables = ['auto_refresh', 'traffic_control_task', 'traffic_control_log', 'traffic_control_rule', 'azure_server_resize',
    'azure_recycle', 'aws', 'linode', 'digital_ocean_account', 'gcp_account', 'alibaba_account', 'user_proxy', 'ssh_key'];
foreach ($tables as $table) {
    $db->execute("CREATE TABLE $table (id INTEGER PRIMARY KEY, user_id INTEGER)");
    $db->execute("INSERT INTO $table VALUES(1,1),(2,2)");
}
$db->table('share')->insert(['user_id' => 2]);
$db->table('task')->insert(['user_id' => 2]);
checkAccess(panel('DELETE', '/admin/user/2', [], 'session-csrf')->getData()['status'] === '0'
    && $db->table('aws_server')->count() === 2 && $db->table('azure')->count() === 1, 'rollback if tables missing');
foreach (['login_log', 'verify'] as $table) {
    $db->execute("CREATE TABLE $table (email TEXT)");
    $db->execute("INSERT INTO $table VALUES('removed@example.test'),('admin@example.test')");
}
checkAccess(panel('DELETE', '/admin/user/2', [], 'session-csrf')->getData()['status'] === '1', 'delete user and local data');
foreach (array_merge($tables, ['share', 'task', 'azure_server']) as $table) {
    checkAccess($db->table($table)->where('user_id', 2)->count() === 0
        && $db->table($table)->where('user_id', 1)->count() > 0, 'only remove owned ' . $table);
}
checkAccess($db->table('azure')->count() === 0 && $db->table('user')->column('id') == [1]
    && $db->table('aws_server')->column('account_id') == [1], 'owned accounts and AWS instances');
checkAccess($db->table('azure_server_traffic')->column('uuid') === ['shared'], 'keep shared VM traffic');
checkAccess($db->table('login_log')->column('email') === ['admin@example.test']
    && $db->table('verify')->column('email') === ['admin@example.test'], 'email history isolated');
session('user_id', 2);
checkAccess(panel('GET', '/user/gcp')->getCode() === 302 && !session('user_id'), 'revoke deleted session on GCP');

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
    $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
}
rmdir($temp);
echo "Panel access: $checks checks passed\n";
