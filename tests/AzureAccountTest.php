<?php
declare(strict_types=1);

namespace app\controller {
    // Fail closed. Every request from the real controller/API pair goes through this mock client.
    final class ProxyController
    {
        public static \GuzzleHttp\Client $client;
        public static array $lookups = [];

        public static function normalizeProxyRecords($records): array
        {
            return [];
        }

        public static function getProxyUrlForAccount($account): ?string
        {
            self::$lookups[] = (int) $account->id;
            return null;
        }

        public static function getProxyLabelForAccount($account): string
        {
            return 'direct';
        }

        public static function getProxyUrlFromInputOrDefault(): ?string
        {
            return null;
        }

        public static function createGuzzleClient(...$options): \GuzzleHttp\Client
        {
            return self::$client;
        }
    }
}

namespace {
    use app\controller\AzureApi;
    use app\controller\ProxyController;
    use app\controller\UserAzure;
    use app\controller\UserAzureServer;
    use app\model\AzureServer;
    use GuzzleHttp\Client;
    use GuzzleHttp\Handler\MockHandler;
    use GuzzleHttp\HandlerStack;
    use GuzzleHttp\Middleware;
    use GuzzleHttp\Psr7\Response;

    $loader = require getenv('AZPANEL_TEST_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';
    $loader->addPsr4('app\\', dirname(__DIR__) . '/app');
    $count = 0;
    function checkAccount(bool $ok, string $label): void
    {
        global $count;
        if (!$ok) {
            throw new RuntimeException($label);
        }
        ++$count;
    }

    $tmp = sys_get_temp_dir() . '/azpanel-account-' . bin2hex(random_bytes(8));
    mkdir($tmp, 0700);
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
    $app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $tmp . '/log/']]], 'log');
    $app->config->set(['type' => 'Think', 'cache_path' => $tmp . '/templates/', 'tpl_cache' => false], 'view');
    $app->initialize();
    set_exception_handler(static function (Throwable $e) {
        fwrite(STDERR, $e . PHP_EOL);
        exit(1);
    });
    $db = $app->db;
    $db->execute('CREATE TABLE user (id INTEGER PRIMARY KEY, status INTEGER, is_admin INTEGER, email TEXT)');
    foreach ([1, 2] as $id) {
        $db->table('user')->insert(['id' => $id, 'status' => 1, 'is_admin' => 0, 'email' => "user$id@example.test"]);
    }
    $db->execute('CREATE TABLE azure (id INTEGER PRIMARY KEY, user_id INTEGER, az_token TEXT, az_token_updated_at INTEGER, az_sub_id TEXT, az_sub TEXT, az_sub_type TEXT, az_sub_status TEXT, az_api TEXT, az_sub_updated_at INTEGER, updated_at INTEGER, providers_register INTEGER, reg_capacity INTEGER)');
    $db->execute('CREATE TABLE azure_server (id INTEGER PRIMARY KEY, user_id INTEGER, account_id INTEGER, vm_size TEXT, disk_details TEXT, vm_details TEXT, request_url TEXT, resource_group TEXT, at_subscription_id TEXT, vm_id TEXT, name TEXT, disk_size INTEGER, ip_address TEXT, network_details TEXT, instance_details TEXT, rule INTEGER, status TEXT)');
    $db->execute('CREATE TABLE azure_server_resize (id INTEGER PRIMARY KEY, user_id INTEGER, vm_id TEXT, before_size TEXT, after_size TEXT, created_at INTEGER)');
    $db->execute('CREATE TABLE task (id INTEGER PRIMARY KEY, user_id INTEGER, task_uuid TEXT, name TEXT, params TEXT, schedule TEXT, status TEXT, current TEXT, total TEXT, created_at INTEGER, updated_at INTEGER, total_time INTEGER, error TEXT)');
    $sub = '22222222-3333-4444-5555-666666666666';
    $db->table('azure')->insert(['id' => 10, 'user_id' => 1, 'az_token' => 'offline-token', 'az_token_updated_at' => time(), 'az_sub_id' => $sub, 'reg_capacity' => 0]);
    $db->table('azure')->insert(['id' => 11, 'user_id' => 1, 'az_sub_id' => 'invalid/subscription', 'reg_capacity' => 0]);
    $db->table('azure_server')->insert(['id'=> 90, 'user_id' => 2, 'account_id' => 10]);
    $http = new MockHandler();
    $stack = HandlerStack::create($http);
    $history = [];
    $stack->push(Middleware::history($history));
    ProxyController::$client = new Client(['handler' => $stack]);
    session('is_login', 1);
    session('cloud_csrf', 'offline');
    session('user_id', 2);

    function accountOperation(string $action, int $id = 10, $location = 'eastasia')
    {
        global $app;
        $method = $action === 'delete' ? 'DELETE' : 'POST';
        $request = (new think\Request())->setMethod($method)
            ->withServer(['REQUEST_METHOD' => $method, 'HTTP_HOST' => 'localhost'])
            ->withHeader(['x-cloud-csrf' => 'offline'])
            ->withPost(['location' => $location, 'api' => true]);
        $request->setAction($action);
        $app->instance('request', $request);
        $app->instance(think\Request::class, $request);
        return (new UserAzure($app))->$action($id);
    }

    foreach (['queryAccountQuota', 'estimatedCost', 'refreshAzureSubscriptionStatus', 'delete'] as $action) {
        $denied = accountOperation($action);
        checkAccount($denied->getCode() === 404 && $denied->getData()['status'] === '0', 'Reject foreign account for ' . $action);
        checkAccount(accountOperation($action, 88)->getCode() === 404, 'Reject missing account for ' . $action);
    }
    session('user_id', 1);
    $invalid = ['', 'unknownregion', 'eastasia/', 'eastasia?x', 'eastasia#x', '../eastasia', 'east%2fasia', "eastasia\n", ['eastasia'], null];
    foreach ($invalid as $location) {
        checkAccount(accountOperation('queryAccountQuota', 10, $location)->getCode() === 422, 'Location allowlist before provider registration');
        try {
            AzureApi::getQuota((object) ['id' => 10, 'az_sub_id' => $sub], $location, ProxyController::$client);
            checkAccount(false, 'Invalid location reached quota client');
        } catch (InvalidArgumentException $e) {
            checkAccount(true, 'API also validates the location');
        }
    }
    checkAccount(accountOperation('queryAccountQuota', 11)->getCode() === 422, 'Subscription must also be a single valid UUID');
    checkAccount(ProxyController::$lookups === [] && !$history, 'No proxy selection or cloud request on any rejected target');
    checkAccount(!$db->table('azure')->where('id', 10)->value('reg_capacity'), 'No registration state changed for rejected target');
    $empty = accountOperation('estimatedCost')->getData();
    checkAccount($empty['status'] === '1' && str_contains($empty['content'], '暂无'), 'Empty local inventory ignores other users and never divides by zero');

    $http->append(
        new Response(200, [], '{}'),
        new Response(200, [], '{"value":[{"properties":{"name":{"value":"cores","localizedValue":"CPU"},"limit":8,"currentValue":2}}]}')
    );
    $quota = accountOperation('queryAccountQuota')->getData()['result'];
    checkAccount($quota === [['note' => 'CPU', 'name' => 'cores', 'usage' => 2, 'limit' => 8]], 'Owner receives quota');
    checkAccount($history[0]['request']->getMethod() === 'POST'
        && $history[0]['request']->getUri()->getPath() === "/subscriptions/$sub/providers/Microsoft.Capacity/register", 'Register capacity for correct subscription');
    checkAccount($history[1]['request']->getMethod() === 'GET'
        && $history[1]['request']->getUri()->getPath() === "/subscriptions/$sub/providers/Microsoft.Capacity/resourceProviders/Microsoft.Compute/locations/eastasia/serviceLimits"
        && $history[1]['request']->getHeaderLine('Authorization') === 'Bearer offline-token', 'Owner quota target and token');
    checkAccount((int) $db->table('azure')->where('id', 10)->value('reg_capacity') === 1, 'Successful registration cached');
    $http->append(new Response(200, [], '{"value":[]}'));
    checkAccount(accountOperation('queryAccountQuota')->getData()['result'] === [] && count($history) === 3, 'Empty quota and no double registration');
    $http->append(new Response(403, [], 'sensitive provider error'));
    $failure = accountOperation('queryAccountQuota');
    checkAccount($failure->getCode() === 502 && !str_contains($failure->getData()['content'], 'sensitive'), 'Do not expose raw quota exceptions');

    $server = ['user_id' => 1, 'account_id' => 10, 'vm_size' => 'Standard_D2s_v3', 'resource_group' => 'group',
        'at_subscription_id' => $sub, 'vm_details' => '{"properties":{"storageProfile":{"osDisk":{"name":"demo-os"}}}}',
        'request_url' => "/subscriptions/$sub/resourceGroups/group/providers/Microsoft.Compute/virtualMachines/demo"];
    $db->table('azure_server')->insert($server + ['id' => 91]);
    $db->table('azure_server')->insert(['id' => 92, 'disk_details' => json_encode(['properties' => ['timeCreated' => gmdate('c', time() - 86400)]])] + $server);
    $http->append(
        new Response(200, [], json_encode(['properties' => ['timeCreated' => gmdate('c', time() - 86400)]])),
        new Response(200, [], '{"value":[{"name":{"value":"Network In Total"},"timeseries":[{"data":[{"total":9000000000}]}]},{"name":{"value":"Network Out Total"},"timeseries":[{"data":[{"total":2000000000}]}]}]}'),
        new Response(200, [], '{"value":[]}')
    );
    $result = accountOperation('estimatedCost')->getData();
    checkAccount($result['status'] === '1' && str_contains($result['content'], '总虚拟机数：2'), 'Only owned servers in estimate');
    checkAccount(str_contains($result['content'], '累计出向流量：2 GB') && str_contains($result['content'], '0.16 USD'), 'Estimate uses outbound data and does not reuse previous metric');
    checkAccount(str_contains($result['content'], '数据缺失'), 'Missing metrics marked incomplete');
    checkAccount($history[4]['request']->getUri()->getQuery() === 'api-version=2025-01-02', 'Use disk API for managed disk metadata');
    checkAccount(preg_match('~timespan=\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ/\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ&~', $history[5]['request']->getUri()->getQuery()) === 1, 'UTC metric interval');
    checkAccount(count($http) === 0 && count($history) === 7, 'Only expected requests issued');
    checkAccount(str_ends_with($history[5]['request']->getUri()->getQuery(), 'aggregation=total&metricnames=Network%20Out%20Total'), 'Cost reads only network egress');

    function azureResponse(array $body): Response
    {
        return new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR));
    }

    // Exercise token renewal through the real controller, including a revoked cached grant.
    $account = $db->table('azure')->where('id', 10);
    $account->update(['az_token_updated_at' => time() - 3600, 'az_sub_status' => 'Enabled',
        'az_api' => json_encode(['tenant' => $sub, 'appId' => 'demo', 'password' => 'secret'])]);
    $enabled = ['value' => [['subscriptionId' => 'other', 'state' => 'Disabled'],
        ['subscriptionId' => $sub, 'state' => 'Enabled', 'subscriptionPolicies' => ['quotaId' => 'PayAsYouGo']]]];
    $http->append(azureResponse(['access_token' => 'fresh', 'expires_in' => 3599]), azureResponse($enabled));
    checkAccount(accountOperation('refreshAzureSubscriptionStatus')->getData()['status'] === '1'
        && $history[7]['request']->getUri()->getHost() === 'login.microsoftonline.com'
        && $history[8]['request']->getHeaderLine('Authorization') === 'Bearer fresh', 'Renew at the one-hour boundary');
    checkAccount($account->value('az_sub_id') === $sub && $account->value('az_sub_status') === 'Enabled', 'Select bound subscription by id');
    $http->append(new Response(401), azureResponse(['access_token' => 'renewed', 'expires_in' => 3600]), azureResponse($enabled));
    checkAccount(accountOperation('refreshAzureSubscriptionStatus')->getData()['status'] === '1'
        && $history[11]['request']->getHeaderLine('Authorization') === 'Bearer renewed', 'Revoked grant retries subscription GET once');
    $http->append(new Response(401), azureResponse(['access_token' => 'revoked', 'expires_in' => 3600]), new Response(401));
    checkAccount(accountOperation('refreshAzureSubscriptionStatus')->getData()['status'] === '0'
        && $account->value('az_token') === null && $account->value('az_sub_status') === 'Enabled'
        && count($history) === 15, 'Persistent 401 clears the token without falsely disabling a subscription');
    $http->append(azureResponse(['access_token' => 'short', 'expires_in' => 240]), azureResponse(['value' => [$enabled['value'][0]]]));
    checkAccount(accountOperation('refreshAzureSubscriptionStatus')->getData()['status'] === '0'
        && $account->value('az_token') === null && $account->value('az_sub_id') === $sub, 'Short TTL not cached and missing subscription never switches account');
    $account->update(['az_token' => 'fresh', 'az_token_updated_at' => time()]);
    $history = [];

    $network = ['value' => [
        ['name' => ['value' => 'Network Out Total'], 'timeseries' => [['data' => [['total' => 1230000000]]]]],
        ['name' => ['value' => 'Network In Total'], 'timeseries' => [['data' => [['total' => 0]]]]],
    ]];
    $cpu = ['value' => [['name' => ['value' => 'Percentage CPU']]]];
    $http->append(azureResponse($network), azureResponse($cpu));
    $metrics = AzureApi::getVirtualMachineStatistics((object) $server);
    checkAccount(count($metrics['value']) === 3 && !str_contains($history[1]['request']->getUri()->getQuery(), 'Credits')
        && str_contains($history[1]['request']->getUri()->getQuery(), 'aggregation=average'), 'Non-burstable VM skips credits');
    $http->append(azureResponse($network), new Response(400), azureResponse($cpu));
    $metrics = AzureApi::getVirtualMachineStatistics((object) (['vm_size' => 'Standard_B2as_v2'] + $server));
    checkAccount(count($metrics['value']) === 3 && str_contains($history[3]['request']->getUri()->getQuery(), 'Credits')
        && !str_contains($history[4]['request']->getUri()->getQuery(), 'Credits'), 'Stale B-series metadata falls back without losing traffic metrics');
    $http->append(azureResponse($network), azureResponse(['value' => [$network['value'][0]]]));
    checkAccount(UserAzureServer::networkUsage(AzureServer::find(91), '2026-01-01T00:00:00Z', '2026-01-02T00:00:00Z') === [0.0, 1.23]
        && !str_contains($history[5]['request']->getUri()->getQuery(), 'CPU'), 'Traffic reads only network counters by metric name');
    try {
        UserAzureServer::networkUsage(AzureServer::find(91), '2026-01-01T00:00:00Z', '2026-01-02T00:00:00Z');
        checkAccount(false, 'Missing counter must not trigger a traffic-control action');
    } catch (RuntimeException $e) {
        checkAccount(str_contains($e->getMessage(), '跳过'), 'An incomplete counter is not a zero reading');
    }

    $failed = new ReflectionMethod(UserAzureServer::class, 'provisioningFailed');
    foreach (['ProvisioningState/failed', 'ProvisioningState/failed/OSProvisioningTimedOut', 'ProvisioningState/Canceled/Reason'] as $code) {
        checkAccount($failed->invoke(null, ['statuses' => [['code' => 'PowerState/running'], ['code' => $code]]]), 'Detect ' . $code);
    }
    checkAccount(!$failed->invoke(null, ['statuses' => [['code' => 'ProvisioningState/succeeded']]]), 'Successful deployment');
    $zone = fn($loc, $zones) => ['type' => 'Zone', 'restrictionInfo' => ['locations' => [$loc], 'zones' => $zones]];
    $restricted = fn($rules) => UserAzureServer::hasSkuRestrictionForLocation(
        ['locationInfo' => [['location' => 'eastasia', 'zones' => ['1', '2']]], 'restrictions' => $rules], 'eastasia');
    checkAccount(!$restricted([$zone('eastasia', ['1']), $zone('other', ['2'])]), 'Regional VM permitted if only one zone is blocked');
    checkAccount($restricted([$zone('eastasia', ['1']), $zone('EastAsia', ['2'])]), 'All advertised zones blocked across rules');
    checkAccount($restricted([['type' => 'Location', 'values' => ['EastAsia']]]), 'Location-wide restriction');
    $price = new ReflectionMethod(UserAzureServer::class, 'retailRates');
    $meter = ['serviceName' => 'Virtual Machines', 'type' => 'Consumption', 'productName' => 'Virtual Machines Dsv3 Series',
        'armSkuName' => 'Standard_D2s_v3', 'armRegionName' => 'eastasia', 'isPrimaryMeterRegion' => true, 'currencyCode' => 'USD',
        'unitOfMeasure' => '1 Hour', 'tierMinimumUnits' => 0, 'retailPrice' => 0.11, 'effectiveStartDate' => '2021-01-01T00:00:00Z'];
    $rates = fn($items) => $price->invoke(null, $items, 'eastasia', 'Standard_D2s_v3');
    foreach ([['type' => 'Reservation'], ['skuName' => 'Spot'], ['meterName' => 'D2s Low Priority'], ['currencyCode' => 'CAD'],
        ['tierMinimumUnits' => 1], ['isPrimaryMeterRegion' => false], ['armRegionName' => 'westus'], ['unitOfMeasure' => '1 Month'],
        ['productName' => 'Virtual Machines Linux SQL'], ['effectiveStartDate' => '2099-01-01']] as $change) {
        checkAccount(!$rates([$change + $meter]), 'Exclude invalid retail meter ' . json_encode($change));
    }
    checkAccount($rates([$meter, ['effectiveStartDate' => '2022-01-01', 'retailPrice' => 0.15] + $meter,
        ['productName' => 'Virtual Machines Dsv3 Windows', 'retailPrice' => 0.31] + $meter]) === ['linux' => 0.15, 'windows' => 0.31], 'Current effective meter per OS');
    checkAccount(!$rates([$meter, ['retailPrice' => 0.22] + $meter]), 'No misleading price on conflicting meters');

    function azureVmOperation(string $action, array $post = [], string $target = 'demo-id'): array
    {
        global $app;
        $request = (new think\Request())->setMethod('POST')->withServer(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'localhost'])
            ->withHeader(['x-cloud-csrf' => 'offline'])->withPost($post);
        $request->setAction($action);
        $app->instance('request', $request);
        $app->instance(think\Request::class, $request);
        return (new UserAzureServer($app))->$action($target)->getData();
    }

    $http->append(azureResponse(['Items' => [$meter]]));
    $quote = azureVmOperation('price', ['vm_size' => 'Standard_D2s_v3', 'location' => 'eastasia']);
    $request = end($history)['request'];
    parse_str($request->getUri()->getQuery(), $query);
    checkAccount($quote['rates']['linux'] === 0.11 && $request->getUri()->getHost() === 'prices.azure.com'
        && $query['meterRegion'] === "'primary'" && str_contains($query['$filter'], "priceType eq 'Consumption'"), 'Filter primary PAYG meters at the retail API');
    for ($n = 0; $n < 3; ++$n) {
        $http->append(azureResponse([]), azureResponse(['registrationState' => 'Registered']));
    }
    $enabled['value'][1]['displayName'] = '<demo>';
    $http->append(azureResponse($enabled), azureResponse(['value' => [['name' => 'malaysiawest', 'displayName' => 'Malaysia West']]]),
        azureResponse(['value' => []]), azureResponse(['value' => []]));
    $report = accountOperation('checkMalaysiaWest')->getData();
    checkAccount(str_contains($report['text'], "<demo> Enabled\n") && !str_contains($report['text'], '<br')
        && str_contains($report['content'], '&lt;demo&gt;') && !str_contains($report['content'], '<demo>'), 'Plain multiline Malaysia West report and escaped HTML for legacy dialog');
    $points = array_fill(0, 10, ['total' => 1000000, 'timeStamp' => '2026-01-01T00:00:00Z']);
    checkAccount(UserAzureServer::processNetworkData($points, true) === 0.01, 'Sum before rounding chart traffic');
    $history = [];
    $vmRow = $db->table('azure_server')->where('id', 91);
    $vmRow->update(['vm_id' => 'demo-id', 'name' => 'demo', 'disk_size' => 64, 'ip_address' => '8.8.8.8']);
    $db->table('azure_server')->where('id', 90)->update(['ip_address' => '1.1.1.1']);
    foreach (['127.0.0.1', '8.8.8.8?x', '1.1.1.1', '169.254.169.254', '::1'] as $ip) {
        checkAccount(azureVmOperation('check', [], $ip)['status'] === '0', 'Refuse invalid or unowned IPv4');
    }
    foreach (['32', '64', '100', '512GB'] as $size) {
        checkAccount(azureVmOperation('redisk', ['new_disk' => $size])['status'] === '0', 'Reject disk size before deallocation');
    }
    foreach (['Standard_D2s_v3', 'unknown', 'Standard_B1s/'] as $size) {
        checkAccount(azureVmOperation('resize', ['new_size' => $size])['status'] === '0', 'Reject invalid or unchanged size');
    }
    checkAccount(!$history, 'All invalid operations rejected locally');
    $http->append(azureResponse(['data' => ['data' => ['innerICMP' => true, 'innerTCP' => false, 'outICMP' => 1, 'outTCP' => 0]]]));
    checkAccount(azureVmOperation('check', [], '8.8.8.8')['status'] === '1', 'Allow an owned public address through the mock');
    $history = [];
    $diskId = "/subscriptions/$sub/resourceGroups/other-rg/providers/Microsoft.Compute/disks/os";
    $vm = fn($size) => azureResponse(['properties' => [
        'vmId' => 'demo-id', 'hardwareProfile' => ['vmSize' => $size], 'provisioningState' => 'Succeeded',
        'storageProfile' => ['osDisk' => ['managedDisk' => ['id' => $diskId]]],
    ]]);
    $disk = fn($size) => azureResponse(['managedBy' => $server['request_url'], 'properties' => ['diskSizeGB' => $size, 'provisioningState' => 'Succeeded']]);
    $http->append($vm('Standard_D2s_v3'), new Response(202), azureResponse(['properties' => ['vmId' => 'demo-id', 'provisioningState' => 'Failed']]));
    checkAccount(azureVmOperation('resize', ['new_size' => 'Standard_B1s'])['status'] === '0'
        && $vmRow->value('vm_size') === 'Standard_D2s_v3' && !$db->table('azure_server_resize')->count(), '202 followed by failure leaves local data unchanged');
    $http->append($vm('Standard_D2s_v3'), new Response(202), $vm('Standard_B1s'));
    checkAccount(azureVmOperation('resize', ['new_size' => 'Standard_B1s'])['status'] === '1'
        && $vmRow->value('vm_size') === 'Standard_B1s' && $history[4]['request']->getMethod() === 'PATCH', 'Resize only recorded after live size matches');
    $history = [];
    $http->append($vm('Standard_B1s'), $disk(256));
    checkAccount(azureVmOperation('redisk', ['new_disk' => '128'])['status'] === '0'
        && array_map(fn($item) => $item['request']->getMethod(), $history) === ['GET', 'GET'], 'Stale smaller local size cannot cause an unnecessary stop');
    $history = [];
    $http->append($vm('Standard_B1s'), $disk(64), azureResponse(['statuses' => [['code' => 'PowerState/deallocated']]]),
        $vm('Standard_B1s'), $disk(64), new Response(202), $disk(128));
    checkAccount(azureVmOperation('redisk', ['new_disk' => '128', 'task_uuid' => $sub])['status'] === '1'
        && (int) $vmRow->value('disk_size') === 128 && count($history) === 7, 'Confirmed expansion never starts a previously deallocated VM');
    checkAccount($history[5]['request']->getMethod() === 'PATCH' && $history[5]['request']->getUri()->getPath() === $diskId
        && json_decode((string) $history[5]['request']->getBody(), true) === ['properties' => ['diskSizeGB' => 128]], 'Patch only the intended attached disk without an image');
    checkAccount(count($http) === 0, 'No leftover mock responses');

    // Compile and render the real ThinkPHP templates to cover guards around optional charts.
    chdir(dirname(__DIR__) . '/public');
    $db->execute('CREATE TABLE azure_server_traffic (id INTEGER PRIMARY KEY, uuid TEXT, u REAL, d REAL, date TEXT)');
    $db->execute('CREATE TABLE traffic_control_rule (id INTEGER PRIMARY KEY, user_id INTEGER)');
    $db->execute('CREATE TABLE user_proxy (id INTEGER PRIMARY KEY, user_id INTEGER, enabled INTEGER, is_default INTEGER)');
    $db->execute('CREATE TABLE config (id INTEGER PRIMARY KEY, item TEXT UNIQUE, value TEXT, type TEXT)');
    foreach (['version' => 'test', 'custom_text' => '', 'custom_script' => ''] as $key => $value) {
        $db->table('config')->insert(['item' => $key, 'value' => $value]);
    }
    $db->table('azure_server_traffic')->insert(['uuid' => 'demo-id', 'u' => 1.25, 'd' => 3.75, 'date' => '2026-01-01']);
    $vmRow->update(['network_details' => '{}', 'instance_details' => '{}', 'rule' => 0]);
    $controller = new UserAzureServer($app);
    $read = $controller->read(91);
    checkAccount(str_contains($read, 'value="Standard_B1s" disabled') && str_contains($read, '128 GB'), 'Read page disables current size and displays actual expanded disk');
    $cpu['value'][] = ['name' => ['value' => 'CPU Credits Remaining'], 'timeseries' => [['data' => [
        ['timeStamp' => '2026-01-01T12:00:00Z', 'average' => 12],
    ]]]];
    $http->append(azureResponse(['value' => []]), azureResponse($cpu));
    $chart = $controller->chart(91);
    checkAccount(str_contains($chart, 'id="cpu_credits"') && str_contains($chart, '累计出向流量：<code>3.75</code>'), 'Burstable chart and historical traffic direction');
    $vmRow->update(['vm_size' => 'Standard_D2s_v3']);
    $http->append(new Response(403), new Response(403));
    $chart = $controller->chart(91);
    checkAccount(!str_contains($chart, 'cpu_credits') && str_contains($chart, '暂未获取到云端指标'), 'Non-burstable VM omits credit chart and retains access to local history');
    echo "Azure accounts: $count checks passed\n";
}
