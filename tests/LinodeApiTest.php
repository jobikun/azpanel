<?php
declare(strict_types=1);

// Offline contract tests. No credentials, Composer autoloader or network required.
require_once __DIR__ . '/../app/service/CloudProvider.php';
require_once __DIR__ . '/../app/service/CloudHttp.php';
require_once __DIR__ . '/../app/service/LinodeApi.php';

use app\service\CloudHttp;
use app\service\LinodeApi;

final class LinodeTestHttp extends CloudHttp
{
    public array $calls = [];
    public array $responses = [];

    public function __construct()
    {
    }

    public function request(string $method, string $path, array $body = [], array $query = [], array $headers = []): array
    {
        $this->calls[] = compact('method', 'path', 'body', 'query', 'headers');
        $next = array_shift($this->responses);
        if ($next instanceof Throwable) {
            throw $next;
        }
        return $next ?? [];
    }

    public function last(): array
    {
        return end($this->calls);
    }
}

$checks = 0;
function verify(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$checks;
}

function expectError(callable $callback, string $type, string $message): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        verify($e instanceof $type, "$message - unexpected " . get_class($e));
        return;
    }
    throw new RuntimeException("$message - expected an exception");
}

$http = new LinodeTestHttp();
$api = new LinodeApi($http);
$identity = ['username' => 'test', 'email' => 'test@example.invalid'];
$http->responses = [$identity + ['phone' => 'hidden'], ['username' => 'test'], [
    'balance' => 1.2, 'balance_uninvoiced' => 5.4, 'credit_card' => ['last_four' => '1234'], 'tax_id' => 'hidden',
]];
verify($api->profile() === $identity && $http->last()['path'] === 'profile', 'Profile identification');
expectError(fn () => $api->profile(), RuntimeException::class, 'Reject incomplete profiles');
verify($api->query('account') === ['balance' => 1.2, 'balance_uninvoiced' => 5.4], 'No card or tax details');

$private = [
    'username' => 'secret', 'password' => 'secret', 'connection' => ['uri' => 'secret'], 'hosts' => ['primary' => 'secret'],
    'kubeconfig' => 'secret', 'keys' => ['secret'], 'hostname' => 'secret', 'allow_list' => ['secret'],
    'endpoints' => ['secret'], 'port' => 1234, 'ipv4' => 'secret', 'unknown_future_field' => 'secret',
];
$base = ['id' => 11, 'region' => 'us-east', 'status' => 'active', 'created' => '2026-06-09T09:12:00'];
foreach ([
    'databases' => ['databases/instances', ['engine' => 'mysql', 'version' => '8.0.26', 'type' => 'g6-dedicated-2', 'cluster_size' => 3]],
    'clusters' => ['lke/clusters', ['k8s_version' => '1.35', 'tier' => 'standard']],
    'balancers' => ['nodebalancers', ['type' => 'common', 'backend_connectivity' => 'vpc', 'client_conn_throttle' => 0]],
] as $resource => [$endpoint, $fields]) {
    $row = $base + $fields + $private + ['label' => 'production', 'control_plane' => ['high_availability' => false] + $private];
    $unexpected = array_fill_keys(array_keys($row), $private);
    $http->responses = [
        ['page' => 1, 'pages' => 2, 'data' => [$row]],
        ['page' => 2, 'pages' => 2, 'data' => [['id' => 12, 'control_plane' => ['high_availability' => $private]] + $unexpected]],
    ];
    $result = $api->query($resource, ['path' => 'credentials', 'fields' => '*']);
    $expected = $base + $fields + ['name' => 'production'];
    if ($resource === 'clusters') {
        $expected['high_availability'] = false;
    }
    verify(count($result) === 2 && $result[0] == $expected && $result[1]['id'] === 12, "$resource display fields and pagination");
    verify(!str_contains(json_encode($result, JSON_THROW_ON_ERROR), 'secret'), "$resource rejects nested secrets and unknown fields");
    verify($http->last()['path'] === $endpoint && $http->last()['method'] === 'GET', "$resource read-only endpoint");
    expectError(fn () => $api->mutate($resource, []), InvalidArgumentException::class, "$resource has no write operation");
}
$http->responses = [['data' => [['id' => $private]]]];
expectError(fn () => $api->query('databases'), RuntimeException::class, 'Reject malformed inventory IDs');

$parameter = ['id' => '42', 'domain_id' => 123];
$path = 'linode/instances/42';
foreach ([
    'instances' => 'linode/instances', 'regions' => 'regions', 'availability' => 'regions/availability',
    'plans' => 'linode/types', 'images' => 'images', 'keys' => 'profile/sshkeys', 'billing' => 'account/invoices',
    'invoice_items' => 'account/invoices/42/items', 'volumes' => 'volumes', 'vpcs' => 'vpcs',
    'domains' => 'domains', 'ips' => 'networking/ips', 'subnets' => 'vpcs/42/subnets',
    'firewalls' => 'networking/firewalls', 'firewall_devices' => 'networking/firewalls/42/devices',
    'records' => 'domains/123/records', 'configs' => "$path/configs", 'disks' => "$path/disks",
] as $resource => $endpoint) {
    $http->responses = [
        ['page' => 1, 'pages' => 2, 'data' => [['id' => 1]]],
        ['page' => 2, 'pages' => 2, 'data' => [['id' => 2]]],
    ];
    verify($api->query($resource, $parameter) === [['id' => 1], ['id' => 2]], "$resource pagination");
    $last = $http->last();
    verify($last['path'] === $endpoint && $last['method'] === 'GET' && $last['query']['page'] === 2, "$resource endpoint");
}
foreach ([
    'instance' => $path, 'metrics' => "$path/stats", 'backups' => "$path/backups", 'instance_ips' => "$path/ips",
    'instance_transfer' => "$path/transfer", 'firewall_rules' => 'networking/firewalls/42/rules', 'transfer' => 'account/transfer',
] as $resource => $endpoint) {
    $http->responses = [['title' => 'data']];
    verify($api->query($resource, $parameter) === ['title' => 'data'] && $http->last()['path'] === $endpoint, "$resource endpoint");
}
$http->responses = [
    ['interfaces' => [['id' => 9]]],
    ['data' => [['is_public' => true], ['is_public' => false]]],
    ['pages' => 20, 'data' => [['action' => 'linode_boot']]],
];
verify($api->query('interfaces', $parameter) === [['id' => 9]], 'Interface envelope');
verify($api->query('snapshots') === [['is_public' => false]], 'Private images only');
verify($api->query('events') === [['action' => 'linode_boot']] && $http->last()['query']['page_size'] === 100, 'Latest events only');
$http->responses = [['data' => [['id' => 3, 'label' => 'debian', 'comments' => 'private', 'interfaces' => [['purpose' => 'public']]]]]];
$interfaces = $api->query('interfaces', $parameter + ['interface_generation' => 'legacy_config']);
verify($http->last()['path'] === "$path/configs", 'Legacy Linodes use configuration profiles');
verify($interfaces === [['id' => 3, 'label' => 'debian', 'interfaces' => [['purpose' => 'public']]]], 'Group legacy interfaces by profile only');
foreach ([
    [[], []], [['pages' => 2, 'page' => 1, 'data' => []], ['page' => 1, 'data' => []]],
    [['data' => ['invalid']]], [['results' => 15, 'data' => []]],
] as $responses) {
    $http->responses = $responses;
    expectError(fn () => $api->query('instances'), RuntimeException::class, 'Reject incomplete inventories');
}

$http->responses = [
    ['page' => 1, 'pages' => 2, 'results' => 2, 'data' => [['id' => 1]]],
    ['page' => 2, 'pages' => 2, 'results' => 3, 'data' => [['id' => 2]]],
];
verify(array_column($api->query('instances'), 'id') === [1, 2], 'Live total can grow after page one');
$http->responses = [
    ['page' => 1, 'pages' => 2, 'results' => 3, 'data' => [['id' => 1], ['id' => 2]]],
    ['page' => 2, 'pages' => 2, 'results' => 4, 'data' => [['id' => 2, 'label' => 'latest'], ['id' => 3]]],
];
verify($api->query('instances') === [['id' => 1], ['id' => 2, 'label' => 'latest'], ['id' => 3]], 'Merge page overlap by ID');
$http->responses = [
    ['page' => 1, 'pages' => 2, 'results' => 3, 'data' => [['id' => 1]]],
    ['page' => 2, 'pages' => 2, 'results' => 3, 'data' => [['id' => 2]]],
];
expectError(fn () => $api->query('instances'), RuntimeException::class, 'Unchanged incomplete inventory still fails');

$key = 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . str_repeat('x', 32));
$password = ' Example.12$ ';
$plan = ['label' => 'test-01', 'region' => 'us-east', 'type' => 'g6-standard-1'];
$deploy = ['image' => 'linode/debian12', 'authorized_keys' => [$key]];
$create = $plan + $deploy;
$http->responses = [['id' => 90]];
$result = $api->mutate('create', $create + [
    'tags' => ['web', 'web', 'dev'], 'private_ip' => 'true', 'backups_enabled' => '1', 'booted' => 'false',
    'user_data' => "#cloud-config\n", 'root_pass' => $password, 'token' => 'ignored', 'stackscript_id' => 3,
]);
$call = $http->last();
verify($result === ['id' => 90] && $call['method'] === 'POST' && $call['path'] === 'linode/instances', 'Create endpoint');
verify($call['body'] == $create + [
    'tags' => ['web', 'dev'], 'private_ip' => true, 'interface_generation' => 'legacy_config', 'backups_enabled' => true, 'booted' => false,
    'metadata' => ['user_data' => base64_encode("#cloud-config\n")], 'root_pass' => $password,
], 'Create allowlist, booleans, credentials and cloud-init');
$api->mutate('create', $create + ['firewall_id' => '5', 'subnet_id' => 27]);
$body = $http->last()['body'];
verify(!isset($body['root_pass'], $body['private_ip']) && $body['interface_generation'] === 'linode' &&
    json_encode($body['interfaces']) === '[{"public":{},"firewall_id":5},{"vpc":{"subnet_id":27}}]', 'Public and VPC interfaces');
$api->mutate('create', $create + ['firewall_id' => '5', 'interface_generation' => 'legacy_config']);
verify($http->last()['body']['firewall_id'] === 5 && !isset($http->last()['body']['interfaces']), 'Legacy firewall');
foreach ([
    'legacy_config_only' => ['legacy_config', true, false],
    'legacy_config_default_but_linode_allowed' => ['legacy_config', true, true],
    'linode_only' => ['linode', false, true],
    'linode_default_but_legacy_config_allowed' => ['linode', true, true],
] as $policy => [$mode, $legacy, $modern]) {
    $settings = ['interfaces_for_new_linodes' => $policy, 'other_setting' => 'private'];
    $http->responses = [$settings, $settings, ['id' => 92]];
    verify($api->query('interface_settings') === ['default' => $mode, 'legacy_config' => $legacy, 'linode' => $modern],
        "$policy exposes only interface policy");
    $before = count($http->calls);
    $api->mutate('create', $create + ['firewall_id' => '5']);
    $body = $http->last()['body'];
    verify(array_column(array_slice($http->calls, $before), 'path') === ['account/settings', 'linode/instances']
        && $http->calls[$before]['method'] === 'GET' && $body['interface_generation'] === $mode, "$policy single create");
    if ($mode === 'legacy_config') {
        verify($body['firewall_id'] === 5 && !isset($body['interfaces']), "$policy top-level firewall");
    } else {
        verify(!isset($body['firewall_id']) && json_encode($body['interfaces']) === '[{"public":{},"firewall_id":5}]',
            "$policy public interface firewall without VPC");
    }
}
foreach ([[], ['interfaces_for_new_linodes' => 'future'], new RuntimeException('HTTP 403')] as $badSettings) {
    $http->responses = [$badSettings];
    $before = count($http->calls);
    expectError(fn () => $api->mutate('create', $create + ['firewall_id' => '5']), RuntimeException::class, 'Unknown account policy');
    verify(count($http->calls) === $before + 1 && $http->last()['method'] === 'GET', 'Do not retry or create unprotected');
}
$api->mutate('create', $create + ['firewall_id' => '5', 'interface_generation' => 'linode']);
verify($http->last()['body']['interfaces'][0]['firewall_id'] === 5, 'Explicit choice without account read scope');
$api->mutate('create', $create + ['private_ip' => false]);
verify(array_intersect_key($http->last()['body'], array_flip(['interface_generation','private_ip','interfaces'])) === [],
    'Default networking must work with either account generation');
$rules = [
    'inbound_policy' => 'DROP', 'outbound_policy' => 'ACCEPT',
    'inbound' => [['action' => 'ACCEPT', 'protocol' => 'TCP', 'ports' => '22, 80-81', 'addresses' => ['ipv4' => ['192.0.2.2/32']]]],
    'outbound' => [],
];
$record = ['name' => 'app', 'type' => 'A', 'target' => '192.0.2.1', 'ttl_sec' => 300];
$volume = ['label' => 'data-01', 'size' => 30, 'region' => 'us-east'];
$domain = ['domain' => 'example.com', 'soa_email' => 'test@example.com'];
$subnet = ['label' => 'app', 'ipv4' => '10.2.0.0/16'];
$fw = ['label' => 'app-fw', 'rules' => $rules];
$maxRules = ['inbound' => array_fill(0, 24, $rules['inbound'][0]), 'outbound' => $rules['inbound']] + $rules;
$ssh = ['label' => 'test', 'ssh_key' => $key];
foreach ([
    ['boot', 'POST', "$path/boot"], ['shutdown', 'POST', "$path/shutdown"], ['reboot', 'POST', "$path/reboot"],
    ['delete', 'DELETE', $path], ['enable_backups', 'POST', "$path/backups/enable"],
    ['disable_backups', 'POST', "$path/backups/cancel"], ['snapshot', 'POST', "$path/backups", ['label' => 'today']],
    ['change_backup_policy', 'PUT', $path, ['day' => 'Tuesday', 'hour' => 22], ['backups' => ['schedule' => ['day' => 'Tuesday', 'window' => 'W22']]]],
    ['restore', 'POST', "$path/backups/6/restore", ['backup_id' => 6, 'overwrite' => true, 'linode_id' => 99], ['linode_id' => 42, 'overwrite' => true]],
    ['rename', 'PUT', $path, ['label' => 'new-name']], ['update_tags', 'PUT', $path, ['tags' => []]],
    ['resize', 'POST', "$path/resize", ['type' => 'g6-standard-2', 'allow_auto_disk_resize' => false]],
    ['clone', 'POST', "$path/clone", $plan], ['rebuild', 'POST', "$path/rebuild", $deploy, $deploy + ['booted' => true]],
    ['reset_password', 'POST', "$path/password", ['root_pass' => $password]],
    ['reset_password', 'POST', "$path/disks/2/password", ['root_pass' => $password, 'disk_id' => 2], ['password' => $password]],
    ['reset_password', 'POST', "$path/disks/12/password", ['root_pass' => $password, 'disk_id' => '12'], ['password' => $password]],
    ['allocate_ip', 'POST', "$path/ips", ['public' => false], ['public' => false, 'type' => 'ipv4']],
    ['update_rdns', 'PUT', 'networking/ips/192.0.2.1', ['id' => '192.0.2.1', 'rdns' => 'app.example.com'], ['rdns' => 'app.example.com']],
    ['create_image', 'POST', 'images', ['disk_id' => 9, 'label' => 'debian']],
    ['delete_image', 'DELETE', 'images/private/42', ['id' => 'private/42'], []],
    ['create_volume', 'POST', 'volumes', $volume],
    ['attach_volume', 'POST', 'volumes/42/attach', ['instance_id' => 1], ['linode_id' => 1]],
    ['detach_volume', 'POST', 'volumes/42/detach'], ['resize_volume', 'POST', 'volumes/42/resize', ['size' => 50]],
    ['clone_volume', 'POST', 'volumes/42/clone', ['label' => 'vol-2']], ['delete_volume', 'DELETE', 'volumes/42'],
    ['create_key', 'POST', 'profile/sshkeys', $ssh], ['delete_key', 'DELETE', 'profile/sshkeys/42'],
    ['create_domain', 'POST', 'domains', $domain, $domain + ['type' => 'master']], ['delete_domain', 'DELETE', 'domains/42'],
    ['create_record', 'POST', 'domains/123/records', $record],
    ['create_record', 'POST', 'domains/123/records', ['ttl_sec' => ''] + $record, $record],
    ['create_record', 'POST', 'domains/123/records', ['ttl_sec' => 0] + $record],
    ['update_record', 'PUT', 'domains/123/records/42', $record, array_diff_key($record, ['type' => 1])],
    ['update_record', 'PUT', 'domains/123/records/42', ['ttl_sec' => ''] + $record, array_diff_key($record, ['type' => 1, 'ttl_sec' => 1])],
    ['delete_record', 'DELETE', 'domains/123/records/42'],
    ['create_vpc', 'POST', 'vpcs', ['label' => 'private', 'region' => 'us-east', 'description' => 'My VPC']],
    ['delete_vpc', 'DELETE', 'vpcs/42'], ['create_subnet', 'POST', 'vpcs/42/subnets', $subnet],
    ['delete_subnet', 'DELETE', 'vpcs/42/subnets/19', ['subnet_id' => 19], []],
    ['create_firewall', 'POST', 'networking/firewalls', $fw + ['instance_id' => 11], $fw + ['devices' => ['linodes' => [11]]]],
    ['create_firewall', 'POST', 'networking/firewalls', ['label' => '3-web', 'rules' => $maxRules]],
    ['update_firewall_rules', 'PUT', 'networking/firewalls/42/rules', ['rules' => $rules + ['version' => 1]], $rules],
    ['enable_firewall', 'PUT', 'networking/firewalls/42', [], ['status' => 'enabled']],
    ['disable_firewall', 'PUT', 'networking/firewalls/42', [], ['status' => 'disabled']],
    ['delete_firewall', 'DELETE', 'networking/firewalls/42'],
    ['attach_firewall', 'POST', 'networking/firewalls/42/devices', ['interface_id' => 9], ['type' => 'linode_interface', 'id' => 9]],
    ['attach_firewall', 'POST', 'networking/firewalls/42/devices', ['instance_id' => 33], ['type' => 'linode', 'id' => 33]],
    ['detach_firewall', 'DELETE', 'networking/firewalls/42/devices/5', ['device_id' => 5], []],
] as $case) {
    [$action, $method, $endpoint] = $case;
    $input = $case[3] ?? [];
    $api->mutate($action, $input + $parameter + ['token' => 'ignored', 'path' => 'ignored']);
    $last = $http->last();
    verify($last['method'] === $method && $last['path'] === $endpoint, "$action endpoint");
    verify($last['body'] == ($case[4] ?? $input), "$action payload");
}

$before = count($http->calls);
expectError(fn () => $api->query('disks'), InvalidArgumentException::class, 'Disk list requires the selected instance ID');
expectError(fn () => $api->mutate('reset_password', ['root_pass' => $password, 'disk_id' => '12']),
    InvalidArgumentException::class, 'Password reset requires the selected instance ID');
foreach (['delete', 'boot', 'account/cancel', '../instances'] as $resource) {
    expectError(fn () => $api->query($resource, $parameter), InvalidArgumentException::class, 'No writes in query');
}
foreach ([
    ['cancel_account', []], ['../users', []], ['boot', ['id' => '../7']], ['delete', ['id' => 0]],
    ['delete_volume', ['id' => true]], ['delete_record', ['domain_id' => '42/records/7']],
    ['delete_image', ['id' => 'linode/debian12']], ['delete_image', ['id' => 'private/42/../7']],
    ['create', $plan + ['image' => 'linode/debian12']], ['create', ['image' => '../../etc'] + $create],
    ['create', ['booted' => 'maybe'] + $create], ['create', ['authorized_keys' => ["$key\n$key"]] + $create],
    ['create', ['user_data' => str_repeat('x', 65536)] + $create], ['create', ['label' => 'x--y'] + $create],
    ['create', ['private_ip' => true, 'subnet_id' => 9] + $create], ['reset_password', ['root_pass' => 'short']],
    ['create', ['private_ip' => true, 'interface_generation' => 'linode'] + $create],
    ['create', ['interface_generation' => 'legacy_config', 'subnet_id' => 9] + $create],
    ['create', ['firewall_id' => '0'] + $create],
    ['attach_firewall', ['instance_id' => 1, 'interface_id' => 2]],
    ['restore', ['backup_id' => 7]], ['restore', ['backup_id' => 7, 'overwrite' => false]],
    ['change_backup_policy', ['day' => 'Monday', 'hour' => 21]],
    ['rebuild', ['image' => 'linode/debian12']], ['create_key', ['label' => 'bad', 'ssh_key' => 'invalid']],
    ['create_volume', ['size' => 2] + $volume], ['create_domain', ['soa_email' => 'invalid'] + $domain],
    ['create_record', ['type' => 'AAAA'] + $record], ['update_record', ['target' => 'invalid'] + $record],
    ['create_subnet', ['ipv4' => '10.0.0.1/24'] + $subnet], ['create_subnet', ['ipv4' => '192.168.128.0/20'] + $subnet],
    ['create_subnet', ['ipv4' => '8.0.0.0/8'] + $subnet], ['update_rdns', ['id' => '../other']],
    ['create_subnet', ['ipv4' => '10.2/16'] + $subnet], ['create_subnet', ['ipv4' => '10.2.0.0/+16'] + $subnet],
    ['create_subnet', ['ipv4' => '10.02.0.0/16'] + $subnet], ['create_subnet', ['ipv4' => '10.0.0.256/16'] + $subnet],
    ['update_firewall_rules', ['rules' => ['outbound' => array_fill(0, 2, $rules['inbound'][0])] + $maxRules]],
    ['update_firewall_rules', ['rules' => ['inbound' => [['addresses' => ['ipv4' => array_fill(0, 255, '0.0.0.0/0'),
        'ipv6' => ['::/0']]] + $rules['inbound'][0]]] + $rules]],
    ['create_firewall', ['label' => 'fw1', 'rules' => ['inbound' => [['label' => 'a'] + $rules['inbound'][0]]] + $rules]],
    ['update_firewall_rules', ['rules' => array_diff_key($rules, ['outbound' => 1])]],
    ['update_firewall_rules', ['rules' => ['inbound' => [['ports' => '65536'] + $rules['inbound'][0]]] + $rules]],
    ['update_firewall_rules', ['rules' => ['inbound' => [['addresses' => ['ipv4' => ['192.0.2.2/33']]] + $rules['inbound'][0]]] + $rules]],
] as [$action, $bad]) {
    expectError(fn () => $api->mutate($action, $bad + $parameter), InvalidArgumentException::class, "Reject invalid $action");
}
verify(count($http->calls) === $before, 'Validation rejects bad input before any cloud call');
$http->responses = [new RuntimeException('simulated timeout')];
expectError(fn () => $api->mutate('create', $create), RuntimeException::class, 'Propagate errors');
verify(count($http->calls) === $before + 1, 'No automatic retries for mutations');
echo "Linode API: $checks checks passed\n";
