<?php
declare(strict_types=1);

// CLI only. Render the actual templates with a temporary ThinkPHP root and an in-memory database.
use app\controller\AdminSetting;
use app\controller\UserDashboard;
use app\model\Config;
use think\exception\HttpResponseException;
use think\Request;
use think\Response;

$root = dirname(__DIR__);
$loader = require getenv('AZPANEL_TEST_AUTOLOAD') ?: $root . '/vendor/autoload.php';
$loader->addPsr4('app\\', $root . '/app');
$tmp = sys_get_temp_dir() . '/azpanel-settings-' . bin2hex(random_bytes(10));
if (!mkdir($tmp, 0700)) {
    throw new RuntimeException('Cannot create isolated test directory');
}
register_shutdown_function(static function () use ($tmp): void {
    $files = new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir() && !$file->isLink()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($tmp);
});
$app = new think\App($tmp);
$app->config->set(['default' => 'test', 'connections' => ['test' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'fields_strict' => true,
]]], 'database');
$app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $tmp . '/cache/']]], 'cache');
$app->config->set(['type' => 'file', 'path' => $tmp . '/sessions/'], 'session');
$app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $tmp . '/logs/']]], 'log');
$app->config->set(['type' => 'Think', 'cache_path' => $tmp . '/templates/', 'tpl_cache' => false], 'view');
$app->initialize();
set_exception_handler(static function (Throwable $error) {
    fwrite(STDERR, $error . PHP_EOL);
    exit(1);
});

if (root_path() !== $tmp . '/' || $app->config->get('database.default') !== 'test'
    || $app->config->get('database.connections.test.database') !== ':memory:') {
    throw new RuntimeException('Refusing to use non-test settings');
}
chdir($root . '/public');
$db = $app->db;
$db->execute('CREATE TABLE config (id INTEGER PRIMARY KEY, item TEXT UNIQUE, value TEXT, class TEXT, type TEXT)');
$db->execute('CREATE TABLE user (id INTEGER PRIMARY KEY, email TEXT, passwd TEXT, personalise TEXT, notify_email TEXT, is_admin INTEGER DEFAULT 0, status INTEGER DEFAULT 1)');
$db->execute('CREATE TABLE auto_refresh (id INTEGER PRIMARY KEY, user_id INTEGER, rate INTEGER, push_swicth INTEGER, function_swicth INTEGER, created_at INTEGER, updated_at INTEGER)');
$db->execute('CREATE TABLE ssh_key (id INTEGER PRIMARY KEY, user_id INTEGER, public_key TEXT)');

const MARKER = 'SettingsSecret9';
$preferences = [
    'vm_default_identity' => 'vmowner', 'vm_default_credentials' => MARKER . 'Vm"<&\'>&amp;',
    'vm_default_script' => '', 'vm_size' => 'Standard_D2s_v3', 'vm_image' => 'Debian_13',
    'vm_location' => 'eastasia', 'vm_disk_size' => '32',
];
foreach ([1, 2] as $id) {
    $db->table('user')->insert([
        'id' => $id, 'email' => "user$id@example.test", 'passwd' => MARKER . 'Login' . $id,
        'notify_email' => "notify$id@example.test", 'personalise' => json_encode($preferences + ['extra' => $id]),
    ]);
}
$smtp = [
    'smtp_host' => 'mail.example.test', 'smtp_port' => '587', 'smtp_username' => 'sender@example.test',
    'smtp_password' => MARKER . 'Smtp', 'smtp_name' => 'Sender', 'smtp_sender' => 'from@example.test',
];
$telegram = ['telegram_account' => 'example_bot', 'telegram_token' => MARKER . 'Bot'];
$captcha = ['hcaptcha_site_key' => 'public-site-key', 'hcaptcha_secret' => MARKER . 'Captcha'];
$resolver = [
    'ali_whitelist' => '1', 'resolv_sync' => '0', 'sync_immediately_after_creation' => '0',
    'ali_domain' => 'example.test', 'ali_ttl' => '600', 'ali_ak' => MARKER . 'Ak', 'ali_sk' => MARKER . 'Sk',
];
foreach ([
    'custom' => ['version' => 'test', 'custom_script' => '', 'custom_text' => ''],
    'smtp' => $smtp, 'telegram' => $telegram, 'resolv' => $resolver,
    'register' => ['allow_public_reg' => '1', 'reg_email_veriy' => '0'],
    'switch' => ['email_notify' => '0', 'telegram_notify' => '1'],
    'verification_code' => $captcha + [
        'captcha_provider' => 'hcaptcha', 'registration_verification_code' => '0', 'login_verification_code' => '1',
        'reset_password_verification_code' => '0', 'create_virtual_machine_verification_code' => '0',
    ],
] as $class => $items) {
    foreach ($items as $item => $value) {
        $db->table('config')->insert(compact('class', 'item', 'value') + ['type' => $item === 'smtp_port' ? 'int' : 'string']);
    }
}

$count = 0;
function verifySetting(bool $ok, string $description): void
{
    global $count;
    if (!$ok) {
        throw new RuntimeException($description);
    }
    ++$count;
}

function settingsRequest(string $action, ?array $body = null, ?string $csrf = 'test-csrf'): Response|string
{
    global $app;
    $controller = in_array($action, ['profile', 'savePersonalise'], true) ? UserDashboard::class : AdminSetting::class;
    $method = $body === null ? 'GET' : 'PUT';
    $headers = ['content-type' => 'application/x-www-form-urlencoded'];
    if ($csrf !== null && $method !== 'GET') {
        $headers['x-cloud-csrf'] = $csrf;
    }
    $request = (new Request())->setMethod($method)
        ->withServer(['REQUEST_METHOD' => $method, 'HTTP_HOST' => 'localhost'])
        ->withHeader($headers)->withInput(http_build_query($body ?? []));
    $request->setAction($action);
    $app->instance('request', $request);
    $app->instance(Request::class, $request);
    try {
        $result = (new $controller($app))->$action();
    } catch (HttpResponseException $error) {
        $result = $error->getResponse();
    }
    $content = $result instanceof Response ? $result->getContent() : $result;
    $visiblePassword = '';
    if ($action === 'profile' && (is_string($result) || $result->getCode() === 200)) {
        verifySetting($result instanceof Response && $result->getHeader('Cache-Control') === 'no-store', 'Profile must not be cached');
        $visiblePassword = savedProfile((int) session('user_id'))['vm_default_credentials'] ?? '';
        verifySetting(preg_match('/<input\b[^>]*\bid="vm_default_credentials"[^>]*>/i', $content, $input) === 1
            && str_contains($input[0], 'type="text"')
            && str_contains($input[0], 'value="' . htmlspecialchars($visiblePassword, ENT_QUOTES, 'UTF-8') . '"'),
            'Profile must show the current user’s escaped VM password in plain text');
        verifySetting(!str_contains($content, 'data-reveal="vm_default_credentials"')
            && !str_contains($input[0], 'placeholder='), 'VM password has no visibility toggle or overlapping hint');
    }
    verifySetting(substr_count($content, MARKER) === substr_count($visiblePassword, MARKER),
        "$action exposed an unexpected stored or submitted secret");
    return $result;
}

function settingsPage(string $action, string $publicValue, array $secretFields): void
{
    $result = settingsRequest($action);
    $html = $result instanceof Response ? $result->getContent() : $result;
    verifySetting(is_string($html) && str_contains($html, $publicValue), "$action should render non-sensitive settings");
    verifySetting(str_contains($html, 'name="cloud-csrf" content="test-csrf"'), "$action should supply a CSRF token");
    foreach ($secretFields as $id) {
        verifySetting(preg_match('/<input\b[^>]*\bid="' . $id . '"[^>]*>/i', $html, $matches) === 1
            && str_contains($matches[0], 'type="password"')
            && !preg_match('/\bvalue="[^"]+"/i', $matches[0]), "$action should have an empty password control for $id");
    }
}

function saveSetting(string $action, array $body, bool $expected = true): void
{
    $response = settingsRequest($action, $body);
    verifySetting($response instanceof Response && $response->getCode() === 200
        && (int) $response->getData()['status'] === (int) $expected, "$action returned unexpected save status");
}

function settingsBlocked(string $action, ?array $body, ?string $csrf, int $code, ?string $target = null): void
{
    $response = settingsRequest($action, $body, $csrf);
    verifySetting($response instanceof Response && $response->getCode() === $code
        && ($target === null || $response->getHeader('Location') === $target), "$action should be blocked with HTTP $code");
}

function savedProfile(int $id = 1): array
{
    global $db;
    return json_decode($db->table('user')->where('id', $id)->value('personalise'), true, 512, JSON_THROW_ON_ERROR);
}

session('is_login', 0);
session('is_admin', 0);
session('cloud_csrf', 'test-csrf');
settingsBlocked('profile', null, null, 302, '/login');
settingsBlocked('emailIndex', null, null, 302, '/login');
session('user_id', 1);
session('is_login', 1);
settingsBlocked('telegramIndex', null, null, 302, '/user');
settingsBlocked('emailSave', ['smtp_password' => MARKER . 'Denied'] + $smtp, 'test-csrf', 302, '/user');
verifySetting(Config::group('smtp') === $smtp, 'Non-admin writes must not persist');
$panelPasswordFields = ['now_passwd', 'new_passwd', 'again_passwd'];
settingsPage('profile', 'notify1@example.test', $panelPasswordFields);
verifySetting(!isset($app->view->personalise['vm_default_credentials']) && !isset($app->view->telegram['telegram_token'])
    && !isset($app->view->profile['passwd']) && !isset($app->view->profile['personalise']), 'Shared view data must omit credentials');

$newProfile = ['vm_default_identity' => 'vmguest', 'vm_default_credentials' => MARKER . 'NewVm', 'user_id' => 2] + $preferences;
foreach ([null, 'invalid'] as $token) {
    settingsBlocked('savePersonalise', $newProfile, $token, 403);
}
verifySetting(savedProfile() === $preferences + ['extra' => 1], 'CSRF rejection left profile unchanged');
saveSetting('savePersonalise', ['vm_default_credentials' => ''] + $newProfile);
verifySetting(savedProfile()['vm_default_credentials'] === $preferences['vm_default_credentials']
    && savedProfile()['vm_default_identity'] === 'vmguest' && savedProfile()['extra'] === 1, 'Blank password keeps secret and unrelated settings');
saveSetting('savePersonalise', ['vm_default_credentials' => 'weak'] + $newProfile, false);
verifySetting(savedProfile()['vm_default_credentials'] === $preferences['vm_default_credentials'], 'Weak replacement denied');
saveSetting('savePersonalise', $newProfile);
verifySetting(savedProfile()['vm_default_credentials'] === $newProfile['vm_default_credentials']
    && savedProfile(2) === $preferences + ['extra' => 2], 'Password replaced only for current user');
settingsPage('profile', 'vmguest', $panelPasswordFields);
session('user_id', 2);
settingsPage('profile', 'notify2@example.test', $panelPasswordFields);
session('user_id', 1);

$db->table('user')->where('id', 1)->update(['is_admin' => 1]);
session('is_admin', 1);
foreach (['baseSave' => ['class'=>'hcaptcha'] + $captcha, 'telegramSave' => $telegram, 'resolvSave' => $resolver, 'emailSave' => $smtp] as $action => $body) {
    foreach ([null, 'invalid'] as $token) {
        settingsBlocked($action, $body, $token, 403);
    }
}
foreach ([
    ['emailIndex', $smtp['smtp_host'], ['smtp_password'], 'smtp'],
    ['telegramIndex', $telegram['telegram_account'], ['telegram_token'], 'telegram'],
    ['baseIndex', $captcha['hcaptcha_site_key'], ['hcaptcha_secret'], 'verify'],
    ['resolvIndex', $resolver['ali_domain'], ['ali_ak', 'ali_sk'], 'config'],
] as [$action, $label, $fields, $group]) {
    settingsPage($action, $label, $fields);
    verifySetting(!array_intersect($fields, array_keys($app->view->$group)), "$group view model must exclude all credentials");
}

$blankMail = ['smtp_password' => '', 'smtp_name' => 'Updated'] + $smtp;
foreach (['smtp_host' => 'other.example.test', 'smtp_port' => '465', 'smtp_username' => 'other@example.test'] as $field => $value) {
    saveSetting('emailSave', [$field => $value] + $blankMail, false);
    verifySetting(Config::group('smtp') === $smtp, "Changing $field without a new password must not persist any changes");
}
saveSetting('emailSave', $blankMail);
verifySetting(Config::group('smtp') === array_replace($smtp, ['smtp_name'=>'Updated']), 'Unchanged SMTP target can keep the saved password');
$newMail = ['smtp_host' => 'new.example.test', 'smtp_port' => '465', 'smtp_username' => 'new@example.test', 'smtp_password' => MARKER . 'NewMail'] + $blankMail;
saveSetting('emailSave', $newMail);
verifySetting(Config::group('smtp') === array_replace($smtp, $newMail), 'SMTP credentials and target updated together');
settingsPage('emailIndex', $newMail['smtp_host'], ['smtp_password']);

saveSetting('telegramSave', ['telegram_account'=>'new_bot','telegram_token'=>'']);
verifySetting(Config::obtain('telegram_token') === $telegram['telegram_token'] && Config::obtain('telegram_account') === 'new_bot', 'Bot token retained');
saveSetting('telegramSave', ['telegram_token'=>MARKER . 'NewBot'] + $telegram);
verifySetting(Config::obtain('telegram_token') === MARKER . 'NewBot', 'Bot token replaced');
saveSetting('baseSave', ['class'=>'hcaptcha', 'hcaptcha_secret'=>'', 'hcaptcha_site_key'=>'other-site']);
verifySetting(Config::obtain('hcaptcha_secret') === $captcha['hcaptcha_secret'] && Config::obtain('hcaptcha_site_key') === 'other-site', 'Captcha secret retained');
saveSetting('baseSave', ['class'=>'hcaptcha', 'hcaptcha_secret'=>MARKER . 'NewCaptcha'] + $captcha);
verifySetting(Config::obtain('hcaptcha_secret') === MARKER . 'NewCaptcha', 'Captcha secret replaced');
saveSetting('baseSave', ['class'=>'unknown'], false);
$blankPair = ['ali_ak'=>'','ali_sk'=>'','ali_ttl'=>'300'] + $resolver;
foreach (['ali_ak','ali_sk'] as $key) {
    saveSetting('resolvSave', [$key => MARKER . 'Half'] + $blankPair, false);
    verifySetting(Config::group('resolv') === $resolver, 'Partial AccessKey replacement rejected without changing TTL');
}
saveSetting('resolvSave', $blankPair);
verifySetting(Config::group('resolv') === array_replace($resolver, ['ali_ttl'=>'300']), 'AccessKey pair retained');
$newPair = ['ali_ak'=>MARKER . 'NewAk','ali_sk'=>MARKER . 'NewSk'] + $resolver;
saveSetting('resolvSave', $newPair);
verifySetting(Config::group('resolv') === array_replace($resolver, $newPair), 'AccessKey pair replaced');

$db->table('config')->whereIn('item', ['telegram_token', 'smtp_password'])->update(['value'=>null]);
saveSetting('telegramSave', ['telegram_token'=>''] + $telegram, false);
saveSetting('emailSave', ['smtp_password'=>''] + $newMail, false);
verifySetting(Config::obtain('telegram_token') === '' && Config::obtain('smtp_password') === '', 'Required credentials cannot start empty');

// Exercise the actual view engine. Raw expressions and null-coalescing template
// expressions do not necessarily have the same escaping rules as ordinary fields.
$probe = 'test<em>fixture</em>"';
$group = '项目.qa(1).html';
$resourcePage = \think\facade\View::fetch('../app/view/user/azure/resources.html', [
    'count' => 0, 'account_id' => 17, 'bound_proxy_id' => 0, 'proxies' => [], 'error' => $probe,
    'resources' => ['value' => [['id' => '/groups/' . $probe, 'name' => $group, 'location' => $probe,
        'properties' => ['provisioningState' => 'Succeeded']]]],
    'virtual_machines' => [['name' => $probe, 'location' => 'eastasia', 'panel_server_id' => 0,
        'panel_ip_address' => '—', 'panel_group' => $probe, 'properties' => [
            'hardwareProfile' => ['vmSize' => 'Standard_D2s_v3'],
            'storageProfile' => ['imageReference' => ['sku' => $probe]],
        ]]],
]);
verifySetting(str_contains($resourcePage, '/user/azure/resources/17/' . rawurlencode($group) . '/items'), 'encoded group URL');
verifySetting(!str_contains($resourcePage, '<em>fixture') && substr_count($resourcePage, '&lt;em&gt;fixture') >= 6, 'escaped VM fields');
$groupPage = \think\facade\View::fetch('../app/view/user/azure/groups.html', [
    'groups' => ['value' => [['name' => $probe, 'sku' => ['name' => $probe]]]],
]);
verifySetting(!str_contains($groupPage, '<em>fixture') && substr_count($groupPage, '&lt;em&gt;fixture') >= 2, 'escaped resource fields');

echo "Settings privacy: $count checks passed\n";
