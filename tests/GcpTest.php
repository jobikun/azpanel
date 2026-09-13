<?php
declare(strict_types=1);

// Offline tests: php tests/GcpTest.php (requires composer install and ext-openssl).
require getenv('AZPANEL_TEST_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/service/GcpCredentials.php';
require_once __DIR__ . '/../app/service/GcpInstanceConfig.php';
require_once __DIR__ . '/../app/service/GcpApi.php';

use app\service\GcpApi;
use app\service\GcpCredentials;
use app\service\GcpInstanceConfig;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

$passed = 0;
$failed = 0;
function check(bool $condition, string $message = 'Assertion failed'): void
{
    if (!$condition) throw new RuntimeException($message);
}
function fails(callable $work, string $contains = ''): void
{
    try { $work(); } catch (Throwable $error) {
        check($contains === '' || str_contains($error->getMessage(), $contains), 'Unexpected error: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected an error');
}
function test(string $name, callable $work): void
{
    global $passed, $failed;
    try { $work(); $passed++; echo "PASS {$name}\n"; }
    catch (Throwable $error) { $failed++; echo "FAIL {$name}: {$error->getMessage()}\n"; }
}
function response(array $body, int $status = 200): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
}
function mockApi(array $responses, array &$history, array $credentials, ?object $cache = null): GcpApi
{
    $history = [];
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    return new GcpApi($credentials, null, new Client(['handler' => $stack]), $cache);
}
function token(): Response { return response(['access_token' => 'synthetic-token', 'expires_in' => 3600]); }

$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
if ($key === false || !openssl_pkey_export($key, $private)) throw new RuntimeException('Cannot generate a synthetic test key; check OpenSSL configuration');
$credentials = ['type' => 'service_account', 'project_id' => 'test-project', 'client_email' => 'panel@test-project.iam.gserviceaccount.com', 'private_key_id' => 'synthetic-key', 'private_key' => $private];
$ssh = 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . str_repeat('x', 32));
$input = ['name' => 'test-vps', 'zone' => 'asia-east1-b', 'machine_type' => 'e2-micro', 'subnetwork' => 'default', 'image' => 'debian-12', 'disk_size' => '20', 'disk_type' => 'pd-balanced', 'username' => 'vps', 'ssh_key' => $ssh, 'public_ipv4' => '1'];
$instance = ['id' => '18446744073709551615', 'name' => 'test-vps', 'zone' => 'projects/test-project/zones/asia-east1-b', 'machineType' => 'zones/asia-east1-b/machineTypes/e2-micro', 'status' => 'RUNNING', 'metadata' => ['items' => [['key' => 'startup-script', 'value' => 'private-script']]], 'networkInterfaces' => [['name' => 'nic0', 'networkIP' => '10.0.0.2', 'accessConfigs' => [['name' => 'Custom NAT', 'natIP' => '192.0.2.10', 'networkTier' => 'STANDARD']]]]];
$withoutIp = $instance;
$withoutIp['networkInterfaces'][0]['accessConfigs'] = [];
$op = ['name' => 'operation-' . str_repeat('a', 70), 'status' => 'DONE'];

test('Credentials: retain only required fields and ignore uploaded endpoints', function () use ($credentials) {
    $parsed = GcpCredentials::parse(json_encode($credentials + ['token_uri' => 'http://127.0.0.1/token', 'universe_domain' => 'attacker.invalid']));
    check($parsed === $credentials);
});
foreach (['bad JSON' => '{', 'user OAuth credential' => '{"type":"authorized_user"}', 'missing private key' => json_encode(array_diff_key($credentials, ['private_key' => true])), 'wrong key' => json_encode(array_replace($credentials, ['private_key' => 'invalid'])), 'path in project' => json_encode(array_replace($credentials, ['project_id' => '../other-project'])), 'non-service email' => json_encode(array_replace($credentials, ['client_email' => 'example@example.com']))] as $name => $json) {
    test('Credentials reject ' . $name, fn () => fails(fn () => GcpCredentials::parse($json)));
}
test('JWT: Google audience, one-hour scope and verifiable RS256 signature', function () use ($credentials, $key) {
    $jwt = GcpCredentials::assertion($credentials, 1800000000);
    [$header, $claims, $signature] = explode('.', $jwt);
    $data = json_decode(base64_decode(strtr($claims, '-_', '+/')), true);
    check($data['aud'] === GcpCredentials::TOKEN_URL && $data['exp'] - $data['iat'] === 3600);
    check($data['scope'] === 'https://www.googleapis.com/auth/compute');
    check(openssl_verify($header . '.' . $claims, base64_decode(strtr($signature, '-_', '+/')), openssl_pkey_get_details($key)['key'], OPENSSL_ALGO_SHA256) === 1);
});
test('Create payload: zone-local resources, key metadata and no VM service account', function () use ($input, $ssh) {
    $body = GcpInstanceConfig::build('test-project', $input + ['startup_script' => "#!/bin/bash\necho ready", 'tags' => 'http-server,http-server']);
    check($body['networkInterfaces'][0]['subnetwork'] === 'projects/test-project/regions/asia-east1/subnetworks/default');
    check($body['disks'][0]['autoDelete'] && $body['disks'][0]['initializeParams']['diskSizeGb'] === '20');
    check($body['metadata']['items'][0]['value'] === 'vps:' . $ssh);
    check($body['serviceAccounts'] === [] && $body['tags']['items'] === ['http-server']);
    check($body['metadata']['items'][3]['value'] === "#!/bin/bash\necho ready");
});
test('Private instance has no external access config', function () use ($input) {
    $body = GcpInstanceConfig::build('test-project', array_replace($input, ['public_ipv4' => 'false']));
    check(!isset($body['networkInterfaces'][0]['accessConfigs']));
});
foreach (['zone' => '../zones', 'name' => 'Invalid name', 'machine_type' => '../other', 'subnetwork' => 'https://evil.invalid/', 'disk_size' => '10.5', 'disk_type' => 'local-ssd', 'image' => 'unknown', 'username' => 'root', 'ssh_key' => "ssh-rsa AAAA\nssh-rsa AAAA", 'tags' => 'valid,Invalid'] as $field => $value) {
    test('Create rejects invalid ' . $field, fn () => fails(fn () => GcpInstanceConfig::build('test-project', array_replace($input, [$field => $value]))));
}
test('Instances: pagination, partial warnings, IPv4 and private metadata exclusion', function () use ($credentials, $instance) {
    $history = [];
    $api = mockApi([token(), response(['items' => ['zones/asia-east1-b' => ['instances' => [$instance]]], 'nextPageToken' => 'next']), response(['items' => ['zones/us-west1-b' => ['warning' => ['code' => 'NO_RESULTS_ON_PAGE']], 'zones/us-east1-b' => ['warning' => ['code' => 'UNREACHABLE', 'message' => 'try later']]], 'unreachables' => ['us-east1']])], $history, $credentials);
    $data = $api->instances();
    check(count($data['instances']) === 1 && count($data['warnings']) === 2);
    check($data['instances'][0]['id'] === '18446744073709551615');
    check(!isset($data['instances'][0]['metadata']));
    check(str_contains($history[2]['request']->getUri()->getQuery(), 'pageToken=next'));
    check((string) $history[0]['request']->getUri() === GcpCredentials::TOKEN_URL);
    check($history[0]['options']['allow_redirects'] === false);
});
test('Pagination rejects looping page tokens', function () use ($credentials) {
    $history = [];
    $api = mockApi([token(), response(['nextPageToken' => 'same']), response(['nextPageToken' => 'same'])], $history, $credentials);
    fails(fn () => $api->instances(), '分页标记重复');
});
test('401 refreshes token once; cache expires before token', function () use ($credentials) {
    $cache = new class {
        public array $values = [];
        public int $ttl = 0;
        public int $deleted = 0;
        public function get($key) { return $this->values[$key] ?? null; }
        public function set($key, $value, $ttl) { $this->values[$key] = $value; $this->ttl = $ttl; }
        public function delete($key) { unset($this->values[$key]); $this->deleted++; }
    };
    $history = [];
    $api = mockApi([token(), response(['error' => ['message' => 'expired']], 401), token(), response(['name' => 'test-project'])], $history, $credentials, $cache);
    check($api->project()['name'] === 'test-project');
    check($cache->ttl === 3540 && $cache->deleted === 1 && count($history) === 4);
});
test('OAuth failures do not expose Google response or assertion', function () use ($credentials) {
    $history = [];
    $api = mockApi([response(['error_description' => 'synthetic-sensitive-response'], 400)], $history, $credentials);
    try { $api->project(); throw new LogicException('Expected error'); }
    catch (RuntimeException $error) { check(!str_contains($error->getMessage(), 'synthetic-sensitive-response')); }
});
test('Create uses request ID; server errors do not retry a mutation', function () use ($credentials, $input) {
    $history = [];
    $api = mockApi([token(), response(['error' => ['message' => 'quota exhausted']], 503)], $history, $credentials);
    fails(fn () => $api->createInstance($input), 'quota exhausted');
    check(count($history) === 2 && str_contains($history[1]['request']->getUri()->getQuery(), 'requestId='));
});
test('Actions: lifecycle maps to correct HTTP methods and endpoints', function () use ($credentials, $op) {
    foreach (['start', 'stop', 'reset', 'delete'] as $action) {
        $history = [];
        $api = mockApi([token(), response($op)], $history, $credentials);
        $api->action('asia-east1-b', 'test-vps', $action);
        check($history[1]['request']->getMethod() === ($action === 'delete' ? 'DELETE' : 'POST'));
        check(str_ends_with($history[1]['request']->getUri()->getPath(), '/test-vps' . ($action === 'delete' ? '' : '/' . $action)));
    }
});
test('Actions reject arbitrary API method and path traversal', function () use ($credentials) {
    $history = [];
    $api = mockApi([], $history, $credentials);
    fails(fn () => $api->action('asia-east1-b', 'test-vps', 'setIamPolicy'));
    fails(fn () => $api->action('asia-east1-b', '../other', 'delete'));
    check(count($history) === 0);
});
test('Long operation names are supported and terminal operation errors surface', function () use ($credentials, $op) {
    $history = [];
    $api = mockApi([token(), response($op), response($op + ['error' => ['errors' => [['code' => 'QUOTA_EXCEEDED', 'message' => 'no cpu']]]])], $history, $credentials);
    check($api->operation('asia-east1-b', $op['name'])['status'] === 'DONE');
    fails(fn () => $api->operation('asia-east1-b', $op['name']), 'QUOTA_EXCEEDED');
    fails(fn () => $api->operation('asia-east1-b', '../elsewhere'));
});
test('Change IPv4 waits for detach then adds, preserving tier and actual config name', function () use ($credentials, $instance, $withoutIp, $op) {
    $history = [];
    $api = mockApi([token(), response($instance), response(array_replace($op, ['status' => 'PENDING'])), response($op), response($withoutIp), response($op)], $history, $credentials);
    $api->changeIpv4('asia-east1-b', 'test-vps', 'nic0');
    check(str_contains($history[2]['request']->getUri()->getQuery(), 'accessConfig=Custom%20NAT'));
    check(str_contains($history[3]['request']->getUri()->getPath(), '/operations/'));
    check(str_ends_with($history[5]['request']->getUri()->getPath(), '/addAccessConfig'));
    check(json_decode((string) $history[5]['request']->getBody(), true)['networkTier'] === 'STANDARD');
});
test('Failed detach never adds another address and offers recovery', function () use ($credentials, $instance, $op) {
    $history = [];
    $api = mockApi([token(), response($instance), response($op + ['error' => ['errors' => [['code' => 'FAIL', 'message' => 'denied']]]])], $history, $credentials);
    fails(fn () => $api->changeIpv4('asia-east1-b', 'test-vps', 'nic0'), '分配 IPv4');
    check(count($history) === 3);
});
test('Add IPv4 rejects existing config or nonexistent NIC', function () use ($credentials, $instance) {
    $history = [];
    $api = mockApi([token(), response($instance), response($instance)], $history, $credentials);
    fails(fn () => $api->addIpv4('asia-east1-b', 'test-vps', 'nic0'), '已有公网');
    fails(fn () => $api->addIpv4('asia-east1-b', 'test-vps', 'nic1'), '网卡不存在');
    check(count($history) === 3);
});

test('Quick create uses fixed preset, unique names and only a salted password hash', function () {
    $password = 'FixtureAa12!\'"`$(echo not-a-command):\\';
    $body = GcpInstanceConfig::buildQuick('test-project', ['vm_default_credentials' => $password, 'vm_image' => 'ignored', 'vm_size' => 'ignored', 'vm_default_script' => 'DO_NOT_RUN']);
    $again = GcpInstanceConfig::buildQuick('test-project', ['vm_default_credentials' => $password]);
    check($body['name'] !== $again['name']);
    check($body['machineType'] === 'zones/asia-east1-b/machineTypes/e2-micro');
    check($body['disks'][0]['initializeParams']['sourceImage'] === 'projects/debian-cloud/global/images/family/debian-12');
    check($body['disks'][0]['initializeParams']['diskSizeGb'] === '20');
    check(isset($body['networkInterfaces'][0]['accessConfigs']));
    $metadata = array_column($body['metadata']['items'], 'value', 'key');
    check(!isset($metadata['ssh-keys']) && $metadata['enable-oslogin'] === 'FALSE');
    $script = $metadata['startup-script'];
    check(!str_contains(json_encode($body), $password) && !str_contains($script, 'DO_NOT_RUN'));
    check(preg_match('/root:(\$6\$rounds=100000\$[a-f0-9]+\$[.\/A-Za-z0-9]+)/', $script, $match) === 1);
    check(hash_equals($match[1], crypt($password, $match[1])), 'Password hash does not match the exact profile password');
    check(strpos($script, 'if [ -f /var/lib/azpanel/password-initialized ]') < strpos($script, 'chpasswd -e'), 'Reboot guard must precede password reset');
    check(str_contains($script, '/usr/sbin/sshd -t') && str_contains($script, 'systemctl restart ssh.service'));
    if (getenv('AZPANEL_TEST_SCRIPT_PATH')) file_put_contents(getenv('AZPANEL_TEST_SCRIPT_PATH'), $script);
});
foreach (['', 'short', 'lowercase12345', "FixtureAa123\nAnotherLine", null, ['invalid']] as $index => $password) {
    test('Quick create rejects missing/invalid profile password #' . $index, fn () => fails(fn () => GcpInstanceConfig::buildQuick('test-project', ['vm_default_credentials' => $password]), '个人资料'));
}
test('Quick API sends a normal insert with no plaintext password in metadata or result', function () use ($credentials, $op) {
    $history = [];
    $api = mockApi([token(), response($op)], $history, $credentials);
    $password = 'FixtureOnlyAa123!';
    $result = $api->createQuickInstance(['vm_default_credentials' => $password]);
    check($result['instance']['username'] === 'root' && $result['instance']['zone'] === 'asia-east1-b');
    check(str_ends_with($history[1]['request']->getUri()->getPath(), '/zones/asia-east1-b/instances'));
    check(!str_contains((string) $history[1]['request']->getBody(), $password));
    check(!str_contains(json_encode($result), $password) && !str_contains(json_encode($result), '$6$'));
});
test('Quick API validates password before any cloud request', function () use ($credentials) {
    $history = [];
    $api = mockApi([], $history, $credentials);
    fails(fn () => $api->createQuickInstance([]), '个人资料');
    check(count($history) === 0);
});

echo "{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
