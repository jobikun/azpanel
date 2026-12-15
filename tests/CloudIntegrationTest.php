<?php
declare(strict_types=1);

// php tests/CloudIntegrationTest.php — isolated SQLite + temporary encryption key + mock cloud APIs.
use app\controller\UserCloud;
use app\controller\UserDigitalOcean;
use app\controller\UserLinode;
use app\model\DigitalOcean;
use app\model\Linode;
use app\service\CloudHttp;
use app\service\CloudProvider;
use app\service\CloudToken;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use think\exception\HttpResponseException;

$loader = require getenv('AZPANEL_TEST_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';
$root = dirname(__DIR__);
$loader->addPsr4('app\\', $root . '/app');
$temp = sys_get_temp_dir() . '/azpanel-cloud-' . bin2hex(random_bytes(8));
mkdir($temp . '/storage', 0700, true);
$app = new think\App($temp);
$app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $temp . '/cache/']]], 'cache');
$app->config->set(['default' => 'test', 'connections' => ['test' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'fields_strict' => true,
]]], 'database');
$app->config->set(['type' => 'file', 'path' => $temp . '/sessions/'], 'session');
$app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $temp . '/logs/']]], 'log');
$app->config->set(['type' => 'Think', 'cache_path' => $temp . '/templates/', 'tpl_cache' => false], 'view');
$app->initialize();
set_exception_handler(function (Throwable $error) {
    fwrite(STDERR, "Setup failed: {$error->getMessage()}\n");
    exit(1);
});

if (root_path() !== $temp . '/') {
    throw new RuntimeException('Refusing to use a non-test encryption key');
}

require_once $root . '/database/migrations/20260522190100_linode_account_table.php';
require_once $root . '/database/migrations/20260704090100_linode_account_proxy.php';
require_once $root . '/database/migrations/20261215000000_digital_ocean_account_table.php';
$db = $app->db;
$db->query('SELECT 1');
$adapter = new Phinx\Db\Adapter\SQLiteAdapter(['connection' => $db->connect()->getPdo()]);
foreach ([new LinodeAccountTable('test', 20260522190100), new LinodeAccountProxy('test', 20260704090100),
          new DigitalOceanAccountTable('test', 20261215000000)] as $migration) {
    $migration->setAdapter($adapter);
    $migration->change();
}
$db->execute('CREATE TABLE config (id INTEGER PRIMARY KEY, item TEXT, value TEXT, type TEXT)');
foreach (['version' => 'test', 'custom_text' => '', 'custom_script' => ''] as $item => $value) {
    $db->table('config')->insert(['item' => $item, 'value' => $value, 'type' => 'string']);
}
$db->execute('CREATE TABLE user_proxy (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, enabled INTEGER,
    is_default INTEGER, protocol TEXT, address TEXT, port INTEGER, username TEXT, password TEXT)');
foreach ([[1, 1, 'my-proxy', 1], [2, 2, 'other-proxy', 1], [3, 1, 'off-proxy', 0]] as [$id, $user, $name, $enabled]) {
    $db->table('user_proxy')->insert(['id' => $id, 'user_id' => $user, 'name' => $name, 'enabled' => $enabled,
        'is_default' => 1, 'protocol' => 'http', 'address' => '8.8.8.8', 'port' => 8080,
        'username' => 'example', 'password' => 'proxy-secret']);
}
$db->execute('CREATE TABLE user (id INTEGER PRIMARY KEY, personalise TEXT, email TEXT,
    status INTEGER DEFAULT 1, is_admin INTEGER DEFAULT 0)');
$db->table('user')->insert(['id' => 1, 'personalise' => '{"vm_default_credentials":"owner-example-password"}', 'email' => 'test@example.com']);
$db->table('user')->insert(['id' => 2, 'email' => 'other@example.com']);
chdir($root . '/public');

final class FakeCloudProvider implements CloudProvider
{
    public static string $username = 'example-team';
    public static array $calls = [];

    public function __construct(CloudHttp $http) {}

    public function profile(): array
    {
        self::$calls[] = ['profile'];
        return ['username' => self::$username, 'email' => 'team@example.com'];
    }

    public function query(string $resource, array $params = []): array
    {
        self::$calls[] = [$resource, $params];
        return [['name' => 'test-instance']];
    }

    public function mutate(string $action, array $params): array
    {
        self::$calls[] = [$action, $params];
        return ['id' => 21];
    }
}
final class TestLinode extends UserLinode { protected const API = FakeCloudProvider::class; }
final class TestDigitalOcean extends UserDigitalOcean { protected const API = FakeCloudProvider::class; }

$passed = $failed = 0;
function check(bool $ok, string $message = 'Assertion failed'): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function scenario(string $name, callable $work): void
{
    global $passed, $failed;
    FakeCloudProvider::$calls = [];
    try {
        $work();
        $passed++;
        echo "PASS {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL {$name} (line {$e->getLine()}): {$e->getMessage()}\n";
    }
}

function controller(string $class, string $method = 'GET', array $params = [], bool $csrf = true, array $query = []): UserCloud
{
    global $app;
    $request = (new think\Request())->setMethod($method)
        ->withServer(['REQUEST_METHOD' => $method, 'HTTP_HOST' => 'localhost'])
        ->withHeader(['content-type' => 'application/json', 'x-cloud-csrf' => $csrf ? (string) session('cloud_csrf') : 'invalid']);
    if ($method === 'GET') {
        $request->withGet($params);
    } else {
        $request->withGet($query)->withInput(json_encode($params, JSON_THROW_ON_ERROR));
    }
    $app->instance('request', $request);
    $app->instance(think\Request::class, $request);
    return new $class($app);
}

function result(think\Response $response, int $status = 1): array
{
    $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    check((int) $body['status'] === $status, $body['content'] ?? 'Unexpected status');
    return $body['data'] ?? [];
}

scenario('Authenticated encryption binds each token to a user and provider', function () use ($temp) {
    $value = CloudToken::seal('test-token', 'linode:1');
    check($value !== CloudToken::seal('test-token', 'linode:1'));
    check(CloudToken::open($value, 'linode:1') === 'test-token');
    check((fileperms($temp . '/storage/cloud-token.key') & 0777) === 0600);
    check(CloudToken::open('old-token', 'linode:1') === 'old-token');
    foreach ([[$value, 'linode:2'], [$value, 'digitalocean:1'], [substr($value, 0, -5), 'linode:1']] as [$cipher, $owner]) {
        try {
            CloudToken::open($cipher, $owner);
        } catch (RuntimeException $e) {
            continue;
        }
        throw new RuntimeException('Decrypted altered token or incorrect context');
    }
});

foreach ([
    ['linode', TestLinode::class, Linode::class, 'https://api.linode.com/v4/'],
    ['digitalocean', TestDigitalOcean::class, DigitalOcean::class, 'https://api.digitalocean.com/v2/'],
] as [$provider, $class, $model, $base]) {
    scenario("$provider transport controls destination, proxy, redirects and error redaction", function () use ($provider, $base) {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"data":[1]}'), new Response(204),
            new Response(422, [], '{"message":"Bad secret-key and sample-script or root-secret"}'),
            new Response(400, [], '{"errors":[{"field":"interfaces[0].firewall_id","reason":"Invalid secret-key or root-secret"}]}'),
            new Response(302, ['Location' => 'https://redirect.invalid/']), new Response(200, [], 'invalid JSON'),
        ]));
        $stack->push(Middleware::history($history));
        $http = new CloudHttp($provider, 'secret-key', 'http://proxy.invalid:8080', new Client(['handler' => $stack]));
        check($http->request('GET', 'account', [], ['page' => 2]) === ['data' => [1]]);
        check((string) $history[0]['request']->getUri() === $base . 'account?page=2');
        check($history[0]['request']->getHeaderLine('Authorization') === 'Bearer secret-key');
        check($history[0]['options']['proxy'] === 'http://proxy.invalid:8080');
        check($http->request('DELETE', 'example/1') === []);
        foreach (['example', 'firewall', 'redirect', 'malformed'] as $path) {
            try {
                $http->request('POST', $path, ['user_data' => 'sample-script', 'root_pass' => 'root-secret']);
            } catch (RuntimeException $e) {
                check(!preg_match('/secret|sample-script|redirect.invalid/', $e->getMessage()));
                if ($path === 'firewall') {
                    check(str_contains($e->getMessage(), 'interfaces[0].firewall_id · Invalid'));
                }
                continue;
            }
            throw new RuntimeException("Accepted invalid response for {$path}");
        }
        check(count($history) === 6);
    });

    scenario("$provider requires login", function () use ($class) {
        session('is_login', 0);
        try {
            controller($class);
        } catch (HttpResponseException $e) {
            check($e->getResponse()->getCode() === 302);
            return;
        }
        throw new RuntimeException('Expected login redirect');
    });
    session('is_login', 1);
    session('user_id', 1);
    controller($class);

    $operations = [
        ['POST', 'save', []], ['PUT', 'update', [1]], ['DELETE', 'delete', [1]],
        ['POST', 'action', [1, 'reboot']], ['GET', 'resources', [1, 'instances']],
    ];
    scenario("$provider validates HTTP methods and CSRF on every write", function () use ($class, $operations) {
        foreach ($operations as [$method, $action, $args]) {
            if ($method !== 'GET') {
                check(controller($class)->$action(...$args)->getCode() === 405);
                try {
                    controller($class, $method, [], false)->$action(...$args);
                    throw new RuntimeException('Missing CSRF rejection');
                } catch (HttpResponseException $blocked) {
                    check($blocked->getResponse()->getCode() === 403);
                }
            }
        }
        check(FakeCloudProvider::$calls === []);
    });

    scenario("$provider verifies and stores an encrypted token scoped to the session owner", function () use ($class, $model, $provider) {
        result(controller($class, 'POST', ['action' => 'refresh', 'token' => 'missing-label'])->save(), 0);
        result(controller($class, 'POST', ['label' => 'empty-token'])->save(), 0);
        check(FakeCloudProvider::$calls === []);
        $response = controller($class, 'POST', [
            'label' => '</script><script>fixture</script>', 'user_id' => 2, 'token' => 'account-token', 'proxy_id' => 1,
        ])->save();
        check((int) result($response)['id'] === 1);
        check(FakeCloudProvider::$calls === [['profile']]);
        $account = $model::find(1);
        check((int) $account->user_id === 1 && (int) $account->proxy_id === 1);
        check(!isset($account->toArray()['token']) && !str_contains($response->getContent(), 'account-token'));
        check($account->token !== 'account-token' && CloudToken::open($account->token, "$provider:1") === 'account-token');
    });

    scenario("$provider HTML excludes credentials and escapes provider metadata", function () use ($class) {
        $html = controller($class)->index();
        check(str_contains($html, 'my-proxy') && str_contains($html, session('cloud_csrf')));
        foreach (['account-token', 'enc:v1:', '<script>fixture</script>', 'proxy-secret', 'other-proxy', 'off-proxy'] as $private) {
            check(!str_contains($html, $private), 'Unsafe view data');
        }
    });

    scenario("$provider rejects foreign accounts on reads, edits, deletion and actions", function () use ($class, $operations, $model) {
        session('user_id', 2);
        try {
            foreach (array_slice($operations, 1) as [$method, $action, $args]) {
                result(controller($class, $method, ['user_id' => 1])->$action(...$args), 0);
            }
            check(FakeCloudProvider::$calls === [] && $model::count() === 1);
        } finally {
            session('user_id', 1);
        }
    });

    scenario("$provider respects proxy ownership, disabled proxies and blank token edits", function () use ($model, $class) {
        $before = $model::find(1)->token;
        foreach ([2, 3, -2, '', false, true, null, [], 1.5, '+1', '1.5', '01', '1abc', 'unknown', '9223372036854775808'] as $proxy) {
            result(controller($class, 'PUT', ['proxy_id' => $proxy])->update(1), 0);
            check((int) $model::find(1)->proxy_id === 1);
        }
        result(controller($class, 'PUT', ['mark' => 'changed', 'token' => '', 'proxy_id' => '-1'])->update(1));
        $account = $model::find(1);
        check($account->token === $before && $account->mark === 'changed' && (int) $account->proxy_id === -1);
        check(FakeCloudProvider::$calls === []);
    });

    scenario("$provider accepts only request-body fields for account edits", function () use ($model, $class) {
        $before = $model::find(1);
        $query = ['token' => 'other', 'mark' => 'unexpected', 'proxy_id' => 0, 'label' => 'replace'];
        result(controller($class, 'POST', ['label' => 'new'], true, $query)->save(), 0);
        result(controller($class, 'PUT', ['mark' => 'local'], true, $query)->update(1));
        result(controller($class, 'PUT', ['token' => ['array']])->update(1), 0);
        result(controller($class, 'PUT', ['mark' => 'edited'], true, ['action' => 'refresh'])->update(1));
        $after = $model::find(1);
        check($after->mark === 'edited' && $before->label === $after->label && $before->token === $after->token);
        check((int) $after->proxy_id === -1 && FakeCloudProvider::$calls === []);
    });

    scenario("$provider requires verification of the original token before replacing an unknown identity", function () use ($model, $class, $provider) {
        $model::where('id', 1)->update(['username' => '']);
        result(controller($class, 'PUT', ['token' => 'new-token'])->update(1), 0);
        check(FakeCloudProvider::$calls === []);
        result(controller($class, 'PUT', ['action' => 'refresh', 'token' => 'ignored'])->update(1));
        $account = $model::find(1);
        check($account->username === 'example-team' && CloudToken::open($account->token, "$provider:1") === 'account-token');
        result(controller($class, 'PUT', ['token' => 'new-token'])->update(1));
        check(CloudToken::open($model::find(1)->token, "$provider:1") === 'new-token');
        FakeCloudProvider::$username = ' ';
        try {
            result(controller($class, 'POST', ['label' => 'unverified', 'token' => 'test'])->save(), 0);
        } finally {
            FakeCloudProvider::$username = 'example-team';
        }
    });

    scenario("$provider rejects a replacement token for another identity", function () use ($model, $class) {
        $before = $model::find(1)->token;
        FakeCloudProvider::$username = 'different-team';
        try {
            result(controller($class, 'PUT', ['token' => 'different-token'])->update(1), 0);
            check($model::find(1)->token === $before);
        } finally {
            FakeCloudProvider::$username = 'example-team';
        }
    });

    scenario("$provider blocks disabled accounts and encrypts existing tokens on recheck", function () use ($model, $class, $provider) {
        $model::where('id', 1)->update(['disable' => 1, 'token' => 'legacy-token']);
        result(controller($class)->resources(1), 0);
        result(controller($class, 'POST')->action(1, 'reboot'), 0);
        check(FakeCloudProvider::$calls === []);
        result(controller($class, 'PUT', ['action' => 'refresh', 'token' => 'ignore-this-token'])->update(1));
        $account = $model::find(1);
        check(!$account->disable && $account->token !== 'legacy-token');
        check(CloudToken::open($account->token, "$provider:1") === 'legacy-token');
    });

    scenario("$provider forwards typed cloud inputs to the selected provider", function () use ($class, $provider) {
        $params = ['id' => 21, 'tags' => ['example'], 'default_password' => true];
        result(controller($class, 'GET', ['id' => 21])->resources(1, 'instance'));
        $response = controller($class, 'POST', $params)->action(1, 'create');
        check(result($response)['id'] === 21);
        check(!str_contains($response->getContent(), 'owner-example-password'));
        if ($provider === 'linode') {
            $params['root_pass'] = 'owner-example-password';
        }
        check(FakeCloudProvider::$calls === [['instance', ['id' => 21]], ['create', $params]]);
    });

    scenario("$provider disconnect removes only the local account", function () use ($class, $model) {
        result(controller($class, 'DELETE')->delete(1));
        check($model::count() === 0 && FakeCloudProvider::$calls === []);
    });
}

echo "{$passed} passed, {$failed} failed\n";
exit($failed ? 1 : 0);
