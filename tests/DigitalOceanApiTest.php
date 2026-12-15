<?php
declare(strict_types=1);

// Offline contract checks. No Composer dependencies, access token, or network.
require_once __DIR__ . '/../app/service/CloudHttp.php';
require_once __DIR__ . '/../app/service/CloudProvider.php';
require_once __DIR__ . '/../app/service/DigitalOceanApi.php';

use app\service\CloudHttp;
use app\service\DigitalOceanApi;

final class FakeDigitalOceanHttp extends CloudHttp
{
    public array $calls = [];
    public array $queue = [];

    public function __construct()
    {
    }

    public function request(string $method, string $path, array $body = [], array $query = [], array $headers = []): array
    {
        $this->calls[] = [$method, $path, $body, $query];
        if (!$this->queue) {
            throw new LogicException("Unexpected {$method} {$path}");
        }
        $next = array_shift($this->queue);
        if ($next instanceof Throwable) {
            throw $next;
        }
        return $next;
    }
}

$http = new FakeDigitalOceanHttp();
$api = new DigitalOceanApi($http);
$checks = 0;
function check(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) {
        throw new LogicException($message);
    }
    $checks++;
}
function rejects(callable $fn, string $reason, string $class = InvalidArgumentException::class): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        check($e instanceof $class, $reason . ': ' . $e->getMessage());
        return;
    }
    throw new LogicException("Expected rejection: {$reason}");
}

$http->queue = [['account' => [
    'name' => 'Guest', 'email' => 'guest@example.org', 'uuid' => 'account-id',
    'team' => ['uuid' => 'team-id', 'name' => 'Lab'], 'status' => 'active',
]]];
check($api->profile() === ['email' => 'guest@example.org', 'username' => 'team-id', 'status' => 'active'], 'Verify team identity');
$http->queue = [['account' => []]];
rejects(fn () => $api->profile(), 'Missing identity', RuntimeException::class);
$http->queue = [
    ['account' => ['email' => 'owner@example.org']],
    ['account' => ['email' => 'owner@example.org', 'uuid' => 'owner-id', 'team' => ['uuid' => '']]],
    ['account' => ['email' => 'owner@example.org', 'uuid' => 'owner-id']],
];
rejects(fn () => $api->profile(), 'Email alone is not a team identity', RuntimeException::class);
rejects(fn () => $api->profile(), 'Do not silently bind a team to the owner', RuntimeException::class);
check($api->profile()['username'] === 'owner-id', 'Legacy account without a team');

$http->calls = [];
$http->queue = [
    ['droplets' => [['id' => 1]], 'links' => ['pages' => ['next' => 'https://other.invalid/v2/droplets']]],
    ['droplets' => [['id' => 2]], 'meta' => ['total' => 2]],
];
check(array_column($api->query('instances'), 'id') === [1, 2], 'All pages');
check($http->calls[1] === ['GET', 'droplets', [], ['page' => 2, 'per_page' => 200]], 'Never follow external links');
$http->queue = [
    ['droplets' => [['id' => 3]], 'meta' => ['total' => 2]],
    ['droplets' => [['id' => 4]], 'meta' => ['total' => 2]],
];
check(array_column($api->query('instances', ['type' => 'gpus']), 'id') === [3, 4], 'All GPU pages');
check($http->calls[2][3]['type'] === 'gpus'
    && $http->calls[3] === ['GET', 'droplets', [], ['type' => 'gpus','page' => 2, 'per_page' => 200]], 'GPU filter retained for every page');
$http->queue = [
    ['droplets' => [['id' => 5]], 'meta' => ['total' => 2]],
    ['droplets' => [['id' => 6]], 'meta' => ['total' => 3]],
];
check(array_column($api->query('instances'), 'id') === [5, 6], 'Do not request a phantom page when the live count grows');
$http->queue = [
    ['droplets' => [['id' => 5]], 'meta' => ['total' => 2]],
    ['droplets' => [['id' => 6]], 'meta' => ['total' => 3], 'links' => ['pages' => ['next' => '/3']]],
    ['droplets' => [['id' => 7]], 'meta' => ['total' => 3]],
];
check(array_column($api->query('instances'), 'id') === [5, 6, 7], 'Honor an explicit next page even when the count grows');
$http->queue = [
    ['droplets' => [['id' => 1], ['id' => 2]], 'meta' => ['total' => 3]],
    ['droplets' => [['id' => 2, 'name' => 'latest'], ['id' => 3]], 'meta' => ['total' => 4]],
];
check($api->query('instances') === [['id' => 1], ['id' => 2, 'name' => 'latest'], ['id' => 3]], 'Merge page overlap by ID');
$http->queue = [['sizes' => [], 'meta' => ['total' => 8]]];
rejects(fn () => $api->query('plans'), 'Incomplete inventory', RuntimeException::class);
$http->queue = [['unexpected' => []]];
rejects(fn () => $api->query('regions'), 'Invalid envelope', RuntimeException::class);
foreach (['instances' => 'droplets', 'databases' => 'databases', 'clusters' => 'kubernetes_clusters',
          'balancers' => 'load_balancers', 'events' => 'actions'] as $resource => $field) {
    $http->queue = [[$field => null], [$field => null, 'meta' => ['total' => 0]]];
    check($api->query($resource) === [], "$resource supports explicit null collections");
    check($api->query($resource) === [], "$resource supports empty collections with metadata");
}
foreach ([
    ['databases' => null, 'meta' => ['total' => 2]],
    ['databases' => null, 'links' => ['pages' => ['next' => '/next']]],
    ['databases' => false], ['databases' => [null]], ['databases' => ['id' => []]], [],
] as $invalid) {
    $http->queue = [$invalid];
    rejects(fn () => $api->query('databases'), 'Fail on inconsistent or malformed collection', RuntimeException::class);
}
$http->queue = [['databases' => [['name' => 'one']], 'meta' => ['total' => 2]], ['databases' => null]];
rejects(fn () => $api->query('databases'), 'Do not return a partial collection', RuntimeException::class);
$http->queue = [['droplet' => null], ['action' => null]];
rejects(fn () => $api->query('instance', ['id' => 7]), 'Reject null details', RuntimeException::class);
rejects(fn () => $api->mutate('reboot', ['id' => 7]), 'Reject null mutation result', RuntimeException::class);

$uuid = '252ba847-4226-11ee-9185-001122334455';
$common = ['id' => $uuid, 'name' => 'production', 'region' => 'sgp1', 'status' => 'running', 'created_at' => '2026-01-02T12:13:14Z'];
$sensitive = [
    'connection' => ['password' => 'secret'], 'private_connection' => ['uri' => 'secret'],
    'users' => [['username' => 'secret', 'password' => 'secret']], 'kubeconfig' => 'secret',
    'keys' => ['secret'], 'token' => 'secret', 'certificate' => 'secret', 'labels' => ['password' => 'secret'],
    'unknown_new_field' => 'secret',
];
$db = ['engine' => 'pg', 'version' => '16', 'size' => 'db-s-2vcpu-4gb', 'num_nodes' => 3];
foreach ([
    ['databases', 'databases', 'databases', $db, $db],
    ['clusters', 'kubernetes/clusters', 'kubernetes_clusters',
        ['version' => '1.33.1', 'status' => ['state' => 'running', 'message' => 'secret'],
            'node_pools' => [['count' => 2, 'nodes' => ['secret']], ['count' => 3]]],
        ['version' => '1.33.1', 'num_nodes' => 5, 'num_pools' => 2]],
    ['balancers', 'load_balancers', 'load_balancers',
        ['ip' => '192.0.2.3', 'type' => 'REGIONAL', 'region' => ['slug' => 'sgp1', 'extra' => 'secret'],
            'size_unit' => 2, 'droplet_ids' => [1, 2, 3]],
        ['ip' => '192.0.2.3', 'type' => 'REGIONAL', 'size' => '', 'size_unit' => 2, 'num_droplets' => 3]],
] as [$resource, $path, $key, $raw, $display]) {
    $http->queue = [[$key => [$raw + $common + $sensitive]]];
    check($api->query($resource) === [$common + $display], "$resource returns only safe display fields");
    check(array_pop($http->calls) === ['GET', $path, [], ['page' => 1, 'per_page' => 200]], "$resource paginated path");
    rejects(fn () => $api->mutate($resource, []), "$resource read-only");
}
$http->queue = [
    ['databases' => [['name' => ['password' => 'secret'], 'engine' => ['uri' => 'secret']]]],
    ['load_balancers' => [['type' => 'GLOBAL']]],
    ['kubernetes_clusters' => [['node_pools' => [['count' => 1], []]]]],
];
check(!str_contains(json_encode($api->query('databases')), 'secret'), 'Reject nested objects in scalar fields');
check($api->query('balancers')[0]['region'] === 'global', 'Global load balancers have no region');
check($api->query('clusters')[0]['num_nodes'] === null, 'Do not show an incomplete count');
$http->calls = [];
foreach ([
    ['account', [], 'account', 'account'],
    ['billing_history', [], 'customers/my/billing_history', 'billing_history'],
    ['instance', ['id' => 7], 'droplets/7', 'droplet'],
    ['regions', [], 'regions', 'regions'],
    ['plans', [], 'sizes', 'sizes'],
    ['images', [], 'images', 'images'],
    ['keys', [], 'account/keys', 'ssh_keys'],
    ['events', [], 'actions', 'actions'],
    ['events', ['id' => 7], 'droplets/7/actions', 'actions'],
    ['event', ['id' => 8], 'actions/8', 'action'],
    ['backup_policy', ['id' => 7], 'droplets/7/backups/policy', 'policy'],
    ['backups', ['id' => 7], 'droplets/7/backups', 'backups'],
    ['snapshots', [], 'snapshots', 'snapshots'],
    ['snapshots', ['id' => 7], 'droplets/7/snapshots', 'snapshots'],
    ['volumes', [], 'volumes', 'volumes'],
    ['volume_snapshots', ['id' => $uuid], "volumes/{$uuid}/snapshots", 'snapshots'],
    ['vpcs', [], 'vpcs', 'vpcs'],
    ['vpc_members', ['id' => $uuid], "vpcs/{$uuid}/members", 'members'],
    ['firewalls', [], 'firewalls', 'firewalls'],
    ['firewall', ['id' => $uuid], "firewalls/{$uuid}", 'firewall'],
    ['firewalls', ['id' => 7], 'droplets/7/firewalls', 'firewalls'],
    ['domains', [], 'domains', 'domains'],
    ['records', ['domain_id' => 'Example.ORG'], 'domains/example.org/records', 'domain_records'],
    ['ips', [], 'reserved_ips', 'reserved_ips'],
    ['projects', [], 'projects', 'projects'],
    ['project_resources', ['id' => $uuid], "projects/{$uuid}/resources", 'resources'],
    ['tags', [], 'tags', 'tags'],
] as [$resource, $params, $path, $key]) {
    $http->queue = [[$key => [['test' => true]]]];
    check($api->query($resource, $params) === [['test' => true]], $resource);
    [$method, $url, $body] = array_pop($http->calls);
    check($method === 'GET' && $url === $path && $body === [], 'GET ' . $path);
}

$http->queue = [['account_balance' => '42.00'], ['images' => []], ['data' => ['result' => []]]];
check($api->query('billing')['account_balance'] === '42.00' && $http->calls[0][1] === 'customers/my/balance', 'Balance');
$api->query('images', ['type' => 'private']);
check($http->calls[1][3]['private'] === 'true' && !isset($http->calls[1][3]['type']), 'Private images');
$api->query('metrics', ['id' => '9', 'metric' => 'bandwidth', 'hours' => 4, 'direction' => 'outbound']);
[, $url, , $query] = $http->calls[2];
check($url === 'monitoring/metrics/droplet/bandwidth' && $query['host_id'] === 9 && $query['direction'] === 'outbound'
    && $query['interface'] === 'public' && $query['end'] - $query['start'] === 14400, 'Bandwidth query');

$http->calls = [];
$base = ['region' => 'nyc3', 'size' => 's-1vcpu-1gb', 'image' => 'ubuntu-24-04-x64'];
$create = $base + [
    'name' => 'panel.example.org', 'ssh_keys' => ['12'], 'tags' => ['Env:Test'], 'ipv6' => 'false',
    'monitoring' => '1', 'backups' => true, 'backup_policy' => ['plan' => 'weekly', 'weekday' => 'SUN', 'hour' => 0],
    'vpc_uuid' => $uuid, 'volumes' => [$uuid], 'user_data' => "#cloud-config\n# comment\n",
];
$http->queue = [['droplet' => ['id' => 9]], ['droplets' => [['id' => 1], ['id' => 2]]]];
check($api->mutate('create', $create + ['extra' => 'ignored', 'root_pass' => 'ignored']) === ['id' => 9], 'Single droplet');
[$method, $path, $body] = $http->calls[0];
check($method === 'POST' && $path === 'droplets' && !isset($body['root_pass']) && !isset($body['extra'])
    && $body['ssh_keys'] === [12] && $body['ipv6'] === false && $body['monitoring'] === true
    && $body['vpc_uuid'] === $uuid && $body['volumes'] === [$uuid] && $body['user_data'] === $create['user_data']
    && $body['backup_policy']['hour'] === 0 && $body['backup_policy']['weekday'] === 'SUN', 'Whitelisted create payload');
check(count($api->mutate('create', ['names' => ['node-1', 'node-2'], 'image' => '123'] + $base)) === 2
    && $http->calls[1][2]['image'] === 123, 'Batch request with numeric image');

foreach ([
    'boot' => ['type' => 'power_on'], 'shutdown' => [], 'reboot' => [], 'power_cycle' => [], 'power_off' => [],
    'password_reset' => [], 'enable_ipv6' => [], 'enable_backups' => [], 'disable_backups' => [],
    'change_backup_policy' => ['backup_policy' => ['plan' => 'daily', 'hour' => 12]],
    'rename' => ['name' => 'node-2'], 'resize' => ['size' => 's-2vcpu-4gb', 'disk' => false],
    'snapshot' => ['name' => 'backup'], 'restore' => ['image' => 48], 'rebuild' => ['image' => 'debian-12-x64'],
] as $op => $body) {
    $http->queue = [['action' => ['id' => 8]]];
    $params = $body;
    unset($params['type']);
    check($api->mutate($op, ['id' => 7, 'type' => 'ignored'] + $params)['id'] === 8, 'Queued ' . $op);
    [$method, $url, $payload] = array_pop($http->calls);
    check($method === 'POST' && $url === 'droplets/7/actions' && $payload === ['type' => $body['type'] ?? $op] + $body, $op);
}

$key = 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . str_repeat('k', 32));
$dns = ['type' => 'A', 'name' => '@', 'data' => '192.0.2.2', 'ttl' => 300];
$volume = ['name' => 'data-1', 'region' => 'nyc3', 'size_gigabytes' => 100, 'filesystem_type' => 'ext4'];
$vpc = ['name' => 'private', 'region' => 'nyc3', 'ip_range' => '10.10.0.0/20'];
$project = ['name' => 'lab', 'purpose' => 'Service or API', 'environment' => 'Development'];
$firewall = [
    'name' => 'web', 'droplet_ids' => [7], 'tags' => [],
    'inbound_rules' => [['protocol' => 'tcp', 'ports' => '443', 'sources' => ['addresses' => ['192.0.2.0/24', '2001:db8::/32']]]],
    'outbound_rules' => [['protocol' => 'icmp', 'ports' => '0', 'destinations' => ['tags' => ['internal']]]],
];
$tagged = ['resources' => [['resource_id' => '7', 'resource_type' => 'droplet']]];
$maxFirewall = ['name' => 'fw', 'droplet_ids' => range(1, 10), 'tags' => ['a', 'b', 'c', 'd', 'e'],
    'inbound_rules' => array_fill(0, 49, $firewall['inbound_rules'][0])] + $firewall;
$attach = ['id' => $uuid, 'instance_id' => 7];
foreach ([
    ['delete', ['id' => 7], 'DELETE', 'droplets/7', [], null],
    ['delete_snapshot', ['id' => 3], 'DELETE', 'snapshots/3', [], null],
    ['delete_snapshot', ['id' => $uuid], 'DELETE', "snapshots/{$uuid}", [], null],
    ['create_volume', $volume, 'POST', 'volumes', $volume, 'volume'],
    ['attach_volume', $attach, 'POST', "volumes/{$uuid}/actions", ['type' => 'attach', 'droplet_id' => 7], 'action'],
    ['detach_volume', $attach, 'POST', "volumes/{$uuid}/actions", ['type' => 'detach', 'droplet_id' => 7], 'action'],
    ['resize_volume', $attach + $volume, 'POST', "volumes/{$uuid}/actions", ['type' => 'resize', 'size_gigabytes' => 100, 'region' => 'nyc3'], 'action'],
    ['snapshot_volume', ['id' => $uuid, 'name' => 'snap'], 'POST', "volumes/{$uuid}/snapshots", ['name' => 'snap'], 'snapshot'],
    ['delete_volume', ['id' => $uuid], 'DELETE', "volumes/{$uuid}", [], null],
    ['create_key', ['name' => 'test', 'public_key' => $key], 'POST', 'account/keys', ['name' => 'test', 'public_key' => $key], 'ssh_key'],
    ['delete_key', ['id' => 8], 'DELETE', 'account/keys/8', [], null],
    ['create_vpc', $vpc, 'POST', 'vpcs', $vpc, 'vpc'],
    ['delete_vpc', $attach, 'DELETE', "vpcs/{$uuid}", [], null],
    ['create_ip', ['region' => 'nyc3'], 'POST', 'reserved_ips', ['region' => 'nyc3'], 'reserved_ip'],
    ['create_ip', ['instance_id' => 7], 'POST', 'reserved_ips', ['droplet_id' => 7], 'reserved_ip'],
    ['assign_ip', ['id' => '192.0.2.1', 'instance_id' => 7], 'POST', 'reserved_ips/192.0.2.1/actions', ['type' => 'assign', 'droplet_id' => 7], 'action'],
    ['unassign_ip', ['id' => '192.0.2.1'], 'POST', 'reserved_ips/192.0.2.1/actions', ['type' => 'unassign'], 'action'],
    ['delete_ip', ['id' => '192.0.2.1'], 'DELETE', 'reserved_ips/192.0.2.1', [], null],
    ['create_domain', ['name' => 'example.org'], 'POST', 'domains', ['name' => 'example.org'], 'domain'],
    ['delete_domain', ['id' => 'example.org'], 'DELETE', 'domains/example.org', [], null],
    ['create_record', ['domain_id' => 'example.org'] + $dns, 'POST', 'domains/example.org/records', $dns, 'domain_record'],
    ['create_record', ['domain_id' => 'example.org', 'ttl' => '30'] + $dns, 'POST', 'domains/example.org/records', array_replace($dns, ['ttl' => 30]), 'domain_record'],
    ['update_record', ['domain_id' => 'example.org', 'id' => 34] + $dns, 'PUT', 'domains/example.org/records/34', $dns, 'domain_record'],
    ['delete_record', ['domain_id' => 'example.org', 'id' => 34], 'DELETE', 'domains/example.org/records/34', [], null],
    ['create_firewall', $firewall, 'POST', 'firewalls', $firewall, 'firewall'],
    ['create_firewall', $maxFirewall, 'POST', 'firewalls', $maxFirewall, 'firewall'],
    ['update_firewall', $attach + $firewall, 'PUT', "firewalls/{$uuid}", $firewall, 'firewall'],
    ['attach_firewall', $attach, 'POST', "firewalls/{$uuid}/droplets", ['droplet_ids' => [7]], null],
    ['detach_firewall', $attach, 'DELETE', "firewalls/{$uuid}/droplets", ['droplet_ids' => [7]], null],
    ['delete_firewall', $attach, 'DELETE', "firewalls/{$uuid}", [], null],
    ['create_project', $project, 'POST', 'projects', $project, 'project'],
    ['assign_project', $attach, 'POST', "projects/{$uuid}/resources", ['resources' => ['do:droplet:7']], 'resources'],
    ['delete_project', $attach, 'DELETE', "projects/{$uuid}", [], null],
    ['create_tag', ['name' => 'Env:Test'], 'POST', 'tags', ['name' => 'Env:Test'], 'tag'],
    ['attach_tag', ['name' => 'Env:Test', 'instance_id' => 7], 'POST', 'tags/Env%3ATest/resources', $tagged, null],
    ['detach_tag', ['name' => 'Env:Test', 'instance_id' => 7], 'DELETE', 'tags/Env%3ATest/resources', $tagged, null],
    ['delete_tag', ['id' => 'Env:Test'], 'DELETE', 'tags/Env%3ATest', [], null],
] as [$action, $params, $method, $path, $body, $object]) {
    $http->queue = [$object === null ? [] : [$object => ['ok' => true]]];
    $api->mutate($action, $params + ['extra' => 'ignored']);
    check(array_pop($http->calls) === [$method, $path, $body, []], $action);
}

$http->calls = [];
foreach ([
    ['delete', ['id' => 2]], ['instances', ['type' => 'all']], ['records', ['domain_id' => 'a.org/../droplets']],
    ['metrics', ['id' => 4, 'hours' => 169]], ['metrics', ['id' => 4, 'metric' => '../cpu']],
    ['metrics', ['id' => 4, 'metric' => 'bandwidth', 'direction' => 'invalid']],
] as [$resource, $params]) {
    rejects(fn () => $api->query($resource, $params), $resource);
}
foreach ([
    ['instances', []], ['power_on', ['id' => 1]], ['delete', ['id' => 0]], ['delete', ['id' => '../droplets']],
    ['delete', ['id' => str_repeat('9', 40)]], ['delete', ['id' => true]], ['delete', ['id' => '12?tag_name=t']],
    ['delete_domain', ['id' => '../a.org']], ['delete_tag', ['id' => 'a/resources']], ['delete_volume', ['id' => 'bad-id']],
    ['restore', ['id' => 4, 'image' => 'ubuntu']], ['create', ['names' => array_fill(0, 11, 'test')] + $base],
    ['create', ['user_data' => str_repeat('a', 65537)] + $create], ['create', ['vpc_uuid' => '/path'] + $create],
    ['create', ['ssh_keys' => ['abc']] + $create], ['create', ['region' => []] + $create],
    ['create', ['ipv6' => true, 'public_networking' => false] + $create], ['create', ['monitoring' => 'yes'] + $create],
    ['create', ['backup_policy' => ['plan' => 'daily', 'hour' => 3]] + $create], ['create', ['tags' => ['with spaces']] + $create],
    ['create_record', ['domain_id' => 'example.org', 'data' => '::1'] + $dns],
    ['create_key', ['name' => 'key', 'public_key' => '-----BEGIN PRIVATE KEY-----']],
    ['create_volume', ['size_gigabytes' => '5.5'] + $volume], ['create_vpc', ['ip_range' => '192.0.2.0/24'] + $vpc],
    ['create_vpc', ['ip_range' => '10.0.0.2/20'] + $vpc], ['assign_ip', ['id' => '192.0.2.1/actions', 'instance_id' => 12]],
    ['update_firewall', ['id' => $uuid, 'name' => 'web', 'inbound_rules' => $firewall['inbound_rules']]],
    ['create_record', ['domain_id' => 'example.org', 'ttl' => 29] + $dns],
    ['update_record', ['domain_id' => 'example.org', 'id' => 34, 'ttl' => '1'] + $dns],
    ['create_firewall', ['name' => 'x'] + $firewall],
    ['create_firewall', ['droplet_ids' => range(1, 11)] + $firewall],
    ['create_firewall', ['tags' => ['a', 'b', 'c', 'd', 'e', 'f']] + $firewall],
    ['create_firewall', ['outbound_rules' => array_fill(0, 2, $firewall['outbound_rules'][0])] + $maxFirewall],
    ['create_firewall', ['inbound_rules' => [['protocol' => 'tcp', 'ports' => '65536', 'sources' => ['tags' => ['test']]]]] + $firewall],
    ['create_firewall', ['inbound_rules' => [['protocol' => 'tcp', 'ports' => '22', 'sources' => ['addresses' => ['192.0.2.3/40']]]]] + $firewall],
] as [$action, $params]) {
    rejects(fn () => $api->mutate($action, $params), $action);
}
check(!$http->calls, 'Invalid input reached API');
$http->queue = [new RuntimeException('simulated timeout')];
rejects(fn () => $api->mutate('create', $create), 'No retry', RuntimeException::class);
check(count($http->calls) === 1, 'Never retry creation');
echo "DigitalOcean: {$checks} offline checks passed\n";
