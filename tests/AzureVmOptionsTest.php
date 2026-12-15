<?php
declare(strict_types=1);

namespace app\model {
    // The real AzureApi obtains the cached access token from this account.
    class Azure
    {
        public static function find($id)
        {
            return (object) ['id' => $id, 'az_token' => 'local-token', 'az_token_updated_at' => time()];
        }
    }
}

namespace {
    use app\controller\AzureApi;
    use app\controller\UserAzureServer;
    use app\service\AzureVmOptions;
    use GuzzleHttp\Client;
    use GuzzleHttp\Handler\MockHandler;
    use GuzzleHttp\HandlerStack;
    use GuzzleHttp\Middleware;
    use GuzzleHttp\Psr7\Response;

    require dirname(__DIR__) . '/vendor/autoload.php';

    $count = 0;
    function check(bool $result, string $name): void
    {
        global $count;
        if (!$result) {
            throw new RuntimeException('Failed: ' . $name);
        }
        ++$count;
    }

    $defaults = new AzureVmOptions(['vm_source'=>'192.0.2.123'], false);
    check(count($defaults->rules()) === 1, 'no all-ports rule');
    check($defaults->rules()[0]['properties']['destinationPortRange'] === '22', 'SSH default');
    check((new AzureVmOptions(['vm_source'=>'192.0.2.123'], true))->rules()[0]['properties']['destinationPortRange'] === '3389', 'RDP');
    check((new AzureVmOptions(['vm_inbound' => 'closed'], true))->rules() === [], 'closed');
    check(count((new AzureVmOptions(['vm_inbound' => 'web', 'vm_source' => '192.0.2.123'], false))->rules()) === 3, 'web');
    check(count((new AzureVmOptions(['vm_inbound' => 'https', 'vm_source' => '*'], false))->rules()) === 2, 'HTTPS');
    check($defaults->rules()[0]['properties']['sourceAddressPrefix'] === '192.0.2.123/32', 'single IP source');
    check((new AzureVmOptions(['vm_source'=>'*'], false))->rules()[0]['properties']['sourceAddressPrefix'] === '*', 'explicit public access');
    $config = [
        'vm_disk_type' => 'Premium_LRS', 'vm_cache' => 'ReadWrite', 'vm_diagnostics' => '1',
        'vm_inbound' => 'custom', 'vm_source' => '192.0.2.0/24', 'vm_ports' => '80,443,8080',
        'vm_tags' => "env=production\n描述=示例=tag",
    ];
    $options = new AzureVmOptions($config, false);
    $options->checkSku(['capabilities' => [['name' => 'PremiumIO', 'value' => 'True']]]);
    $rules = $options->rules();
    check(count($rules) === 4, 'custom ports');
    check($rules[0]['properties']['sourceAddressPrefix'] === '192.0.2.0/24', 'restricted source');
    check($rules[3]['properties']['destinationPortRange'] === '8080', 'third custom TCP port');
    check($options->matchesSecurityGroup(['properties' => ['securityRules' => array_reverse($rules)]]), 'compatible NSG');
    $rules[0]['properties']['sourceAddressPrefix'] = '*';
    check(!$options->matchesSecurityGroup(['properties' => ['securityRules' => $rules]]), 'reject less restrictive NSG');
    check(!$options->matchesSecurityGroup([]), 'unreadable NSG');
    foreach ([
        ['vm_ports'=>'*'], ['vm_ports'=>'80,80'], ['vm_ports'=>'22'], ['vm_ports'=>'0'],
        ['vm_ports'=>'65536'], ['vm_ports'=>'80-90'], ['vm_ports'=>['80']], ['vm_ports'=>implode(',',range(1,21))],
        ['vm_source'=>'0.0.0.0/0'], ['vm_source'=>''], ['vm_source'=>'bad'], ['vm_source'=>'192.0.2.1/24'], ['vm_source'=>'192.0.2.1/33'],
        ['vm_source'=>[]], ['vm_inbound'=>'open'], ['vm_disk_type'=>'UltraSSD_LRS'], ['vm_cache'=>'unsafe'],
        ['vm_diagnostics'=>true], ['vm_tags'=>"Name=a\nname=b"], ['vm_tags'=>str_repeat('x',513).'=t'],
        ['vm_tags'=>'name='.str_repeat('y',257)], ['vm_tags'=>'<bad>=abc'], ['vm_tags'=>'bad\\name=value'],
        ['vm_tags'=>'no separator'], ['vm_tags'=>array_fill(0,2,1)],
        ['vm_tags'=>implode("\n",array_map(fn($i)=>"a$i=b",range(1,51)))],
    ] as $invalid) {
        try {
            new AzureVmOptions($invalid + $config, false);
            check(false, 'reject ' . json_encode($invalid));
        } catch (InvalidArgumentException $e) {
            check(true, 'invalid field');
        }
    }
    foreach (['PremiumIO' => 'False', 'CpuArchitectureType' => 'Arm64'] as $name => $value) {
        try {
            $options->checkSku(['capabilities' => [compact('name','value')]]);
            check(false, 'invalid SKU ' . $name);
        } catch (InvalidArgumentException $e) {
            check(true, 'unsupported SKU');
        }
    }
    check(!UserAzureServer::hasSkuRestrictionForLocation(['restrictions' => [['type' => 'Zone', 'values' => ['eastasia']]]], 'eastasia'), 'zone-only restriction');
    check(UserAzureServer::hasSkuRestrictionForLocation(['restrictions' => [['type' => 'Location', 'values' => ['eastasia']]]], 'eastasia'), 'blocked location');

    $account = (object)['id' => 123, 'az_sub_id' => 'sub'];
    $link = 'https://management.azure.com/subscriptions/sub/providers/Microsoft.Compute/skus?skip=1';
    $mock = new MockHandler([
        new Response(200, [], json_encode(['value'=>[['name'=>'one']], 'nextLink'=>$link])),
        new Response(200, [], '{"value":[{"name":"two"}]}'),
        new Response(404), new Response(201, [], '{"id":"nsg"}'),
        new Response(201, [], '{"id":"vm"}'),
        new Response(200, [], '{"value":[],"nextLink":"https://example.org/skus"}'),
    ]);
    $history = [];
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $client = new Client(['handler'=>$stack]);
    $list = AzureApi::getResourceSkusList($client,$account,'eastasia');
    check(array_column($list['value'], 'name') === ['one','two'], 'all SKU pages');
    check(str_contains((string) $history[0]['request']->getUri(),'api-version=2021-07-01'), 'SKU version');
    check(AzureApi::createNetworkSecurityGroups($client,$account,'web_group','eastasia','web_security',$options) === 'nsg', 'NSG created');
    $nsg = json_decode((string) $history[3]['request']->getBody(), true);
    check($nsg['properties']['securityRules'] === $options->rules(), 'actual NSG payload');
    $params = ['vm_size'=>'Standard_D2s_v3','vm_disk_size'=>128,'vm_user'=>'demo','vm_script'=>null,
        'vm_ssh_key'=>1,'vm_public_key'=>'ssh-rsa example','options'=>$options];
    check(AzureApi::createAzureVm($client,$account,'web',$params,'Ubuntu_24_04','nic','eastasia') === 'vm', 'VM created');
    $vm = json_decode((string) $history[4]['request']->getBody(), true);
    $disk = $vm['properties']['storageProfile']['osDisk'];
    check($disk['caching'] === 'ReadWrite', 'disk caching');
    check($disk['deleteOption'] === 'Delete' && $disk['createOption'] === 'FromImage', 'new OS disk deletion');
    check($vm['properties']['networkProfile']['networkInterfaces'][0]['properties'] === ['primary'=>true,'deleteOption'=>'Delete'], 'owned NIC deletion');
    check($history[4]['request']->getHeaderLine('If-None-Match') === '*', 'cannot overwrite an existing VM');
    check($disk['managedDisk']['storageAccountType'] === 'Premium_LRS', 'premium disk');
    check($vm['tags']['描述'] === '示例=tag', 'unicode tag');
    check($vm['properties']['diagnosticsProfile']['bootDiagnostics']['enabled'] === true, 'boot diagnostics');
    check($vm['properties']['osProfile']['linuxConfiguration']['disablePasswordAuthentication'] === true, 'SSH only');
    check(!isset($vm['properties']['osProfile']['adminPassword']), 'no password included with SSH');
    try {
        AzureApi::getResourceSkusList($client,$account,'eastasia');
        check(false,'pagination outside ARM');
    } catch (RuntimeException $e) {
        check(count($history) === 6,'foreign pagination blocked');
    }
    $base = '/subscriptions/sub/resourceGroups/web_group/providers/Microsoft.Network/';
    $v4 = $base . 'publicIPAddresses/web_ipv4';
    $v6 = $base . 'publicIPAddresses/web_ipv6';
    $nic = $base . 'networkInterfaces/web_vif';
    $newResource = static function (string $id) use ($mock) {
        $mock->append(new Response(404), new Response(201, [], json_encode(['id' => $id])));
    };
    $newResource($v4);
    $newResource($v6);
    $newResource($nic);
    check(AzureApi::createAzurePublicNetworkIpv4($client, $account, 'web_ipv4', 'web_group', 'eastasia') === $v4, 'new public IPv4');
    check(AzureApi::createAzurePublicNetworkIpv6($client, $account, 'web_ipv6', 'web_group', 'eastasia') === $v6, 'new public IPv6');
    $createNic = static fn() => AzureApi::createAzureVirtualNetworkInterfaces(
        $client, $account, 'web', $v4, $v6, 'subnet', 'eastasia', 'Standard_D2s_v3', true, 'nsg'
    );
    check($createNic() === $nic, 'dedicated dual-stack NIC');
    $created = array_slice($history, -6);
    foreach ([$v4, $v6, $nic] as $index => $expectedId) {
        $read = $created[$index * 2]['request'];
        $write = $created[$index * 2 + 1]['request'];
        check($read->getMethod() === 'GET' && $read->getUri()->getPath() === $expectedId, 'check collision for new resource');
        check($write->getMethod() === 'PUT' && $write->getUri()->getPath() === $expectedId
            && $write->getHeaderLine('If-None-Match') === '*', 'target only a new resource');
    }
    $body = json_decode((string) end($created)['request']->getBody(), true)['properties'];
    foreach ([$v4, $v6] as $index => $expectedId) {
        $ip = $body['ipConfigurations'][$index]['properties']['publicIPAddress'];
        check($ip['id'] === $expectedId && $ip['properties']['deleteOption'] === 'Delete', 'public IP follows NIC');
    }
    check($body['networkSecurityGroup'] === ['id'=>'nsg'] && $body['ipConfigurations'][0]['properties']['subnet'] === ['id'=>'subnet'], 'shared resources have no deletion instruction');

    $reject = static function (callable $call, string $label): void {
        try {
            $call();
        } catch (RuntimeException $error) {
            check(true, $label);
            return;
        }
        throw new RuntimeException('Unexpected acceptance: ' . $label);
    };
    $before = count($history);
    foreach ([200, 403, 302] as $code) {
        $mock->append(new Response($code, [], json_encode(['id' => $nic])));
        $reject($createNic, 'do not adopt an existing or unverifiable NIC');
    }
    $mock->append(new Response(200, [], json_encode(['id' => $v4])));
    $reject(fn() => AzureApi::createAzurePublicNetworkIpv4($client, $account, 'web_ipv4', 'web_group', 'eastasia'), 'do not adopt an old IPv4');
    $mock->append(new Response(404), new Response(200, [], json_encode(['id' => $v6])));
    $reject(fn() => AzureApi::checkVmNetworkNames($client, $account, 'web', true), 'detect an old IPv6 before allocating IPv4');
    check(array_unique(array_map(fn($entry) => $entry['request']->getMethod(), array_slice($history, $before))) === ['GET'], 'no writes on name conflict');
    $mock->append(new Response(404), new Response(200, [], json_encode(['id' => $nic])));
    $reject($createNic, 'updated resource does not qualify as a newly created resource');
    $newResource($base . 'networkInterfaces/other');
    $reject($createNic, 'wrong resource ID rejected');

    $existing = ['properties' => ['ipConfigurations' => [
        ['name' => 'extra', 'properties' => ['subnet' => ['id'=>'subnet'], 'publicIPAddress'=>['id'=>'existing', 'properties'=>['deleteOption'=>'Detach']]]],
        ['name' => 'main', 'properties' => ['subnet' => ['id'=>'subnet'], 'primary'=>true, 'publicIPAddress'=>['id'=>$v4, 'properties'=>['deleteOption'=>'Delete']]]],
        ['name' => 'v6', 'properties' => ['subnet' => ['id'=>'subnet'], 'privateIPAddressVersion'=>'IPv6', 'publicIPAddress'=>['id'=>$v6]]],
    ]]];
    $mock->append(new Response(200, [], json_encode($existing)), new Response(200));
    AzureApi::addNetworkInterfaceIpConfiguration($client, $account, 'web_group', 'web_vif', 'new-ip', 'extra2', 'eastasia');
    $config = json_decode((string) end($history)['request']->getBody(), true)['properties']['ipConfigurations'];
    check($config[0]['properties']['publicIPAddress']['properties']['deleteOption'] === 'Detach', 'existing Detach preserved');
    check($config[1]['properties']['publicIPAddress']['properties']['deleteOption'] === 'Delete', 'existing Delete preserved');
    check($config[2]['properties']['publicIPAddress'] === ['id'=>$v6], 'no implicit change to existing IPv6 policy');
    check($config[3]['properties']['publicIPAddress']['properties']['deleteOption'] === 'Delete', 'new extra IP follows NIC');
    $mock->append(new Response(200, [], json_encode($existing)), new Response(200));
    $old = AzureApi::replacePrimaryNetworkInterfaceIpv4($client, $account, 'web_group', 'web_vif', 'replacement-ip', 'eastasia');
    $config = json_decode((string) end($history)['request']->getBody(), true)['properties']['ipConfigurations'];
    check($old === $v4 && $config[0]['properties']['publicIPAddress']['id'] === 'existing', 'only replace primary IPv4 when it is not first');
    check($config[1]['properties']['publicIPAddress'] === ['id'=>'replacement-ip','properties'=>['deleteOption'=>'Delete']], 'replacement IP follows NIC');
    check(count($mock) === 0, 'no unconsumed requests');
    echo "Azure VM: $count checks passed\n";
}
