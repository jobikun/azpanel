<?php
namespace app\controller;

use app\BaseController;
use app\controller\AzureList;
use app\model\Azure;
use app\model\AzureServer;
use app\service\AzureVmOptions;
use GuzzleHttp\Client;

class AzureApi extends BaseController
{
    // These static SDK helpers may only be called by the application's authorized handlers.
    protected function initialize()
    {
        abort(404);
    }

    private const COMPUTE_API_VERSION = '2025-04-01';
    private const DISK_API_VERSION = '2025-01-02';
    private const NETWORK_API_VERSION = '2025-05-01';
    private const RESOURCES_API_VERSION = '2022-12-01';
    private const SUBSCRIPTIONS_API_VERSION = '2022-12-01';
    private const CAPACITY_API_VERSION = '2020-10-25';

    private static function apiVersion(string $version): string
    {
        return 'api-version=' . $version;
    }

    /**
     * 未显式传入 Client 时，按账号绑定的代理创建 HTTP 客户端
     * （与 AWS/Linode 相同的账号绑定代理逻辑）。$account 可以是 Azure 模型或账号 id。
     */
    private static function createAccountClient($account = null): Client
    {
        if (is_numeric($account)) {
            $account = Azure::find($account);
        }
        if ($account === null) {
            return ProxyController::createGuzzleClient();
        }

        return ProxyController::createGuzzleClient(ProxyController::getProxyUrlForAccount($account), [], false);
    }

    // Refresh before the default one-hour boundary. Short-lived grants are used once.
    private const TOKEN_CACHE_SECONDS = 3000;

    public static function getAzureAccessToken($account_id, ?Client $client = null): string
    {
        $account = Azure::find($account_id);
        if (!$account) {
            throw new \RuntimeException('Azure 账户不可用');
        }
        $issued = time();
        $age = $issued - (int) $account->az_token_updated_at;
        if (!empty($account->az_token) && $age >= 0 && $age < self::TOKEN_CACHE_SECONDS) {
            return $account->az_token;
        }

        $config = json_decode((string) $account->az_api, true);
        $tenant = $config['tenant'] ?? '';
        if (!is_string($tenant) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $tenant)
            || empty($config['appId']) || empty($config['password'])) {
            throw new \RuntimeException('请核对 Azure 账户应用与租户配置');
        }
        $client = $client ?? self::createAccountClient($account);
        try {
            $result = $client->post('https://login.microsoftonline.com/' . $tenant . '/oauth2/v2.0/token', [
                'allow_redirects' => false,
                'form_params' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => $config['appId'],
                    'client_secret' => $config['password'],
                    'scope' => 'https://management.azure.com/.default',
                ],
            ]);
            $grant = json_decode((string) $result->getBody(), true);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Azure 令牌获取失败，请核对授权、应用密钥有效期与代理配置');
        }
        $token = $grant['access_token'] ?? null;
        $ttl = filter_var($grant['expires_in'] ?? 0, FILTER_VALIDATE_INT);
        if ($result->getStatusCode() !== 200 || !is_string($token) || trim($token) === ''
            || preg_match('/[\r\n]/', $token) || $ttl <= time() - $issued) {
            throw new \RuntimeException('Azure 令牌响应无效');
        }
        if ($ttl >= self::TOKEN_CACHE_SECONDS + 60) {
            $account->az_token = $token;
            $account->az_token_updated_at = $issued;
            $account->save();
        }
        return $token;
    }

    public static function getToken($account_id, $more = false, ?Client $client = null)
    {
        $headers = [
            'Authorization' => 'Bearer ' . self::getAzureAccessToken($account_id, $client),
        ];

        if ($more) {
            $headers['Content-Type'] = 'application/json';
            $headers['Accept'] = 'application/json';
        }

        return $headers;
    }

    public static function getAzureSubscription($account_id, ?Client $client = null): array
    {
        $client = $client ?? self::createAccountClient($account_id);
        $url = 'https://management.azure.com/subscriptions?' . self::apiVersion(self::SUBSCRIPTIONS_API_VERSION);
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $token = self::getAzureAccessToken($account_id, $client);
            $result = $client->get($url, [
                'headers' => ['Authorization' => 'Bearer ' . $token],
                'allow_redirects' => false, 'http_errors' => false,
            ]);
            if ($result->getStatusCode() === 401) {
                // Only replay the subscription read. Never erase another worker's renewed token.
                Azure::where('id', $account_id)->where('az_token', $token)->update([
                    'az_token' => null, 'az_token_updated_at' => null,
                ]);
                continue;
            }
            $data = json_decode((string) $result->getBody(), true);
            if ($result->getStatusCode() !== 200 || !is_array($data['value'] ?? null)) {
                throw new \RuntimeException('未能读取 Azure 订阅，请检查权限和网络');
            }
            $data['count'] = ['value' => count($data['value'])];
            return $data;
        }
        throw new \RuntimeException('Azure 授权未通过，请检查应用凭据。订阅状态未更改。');
    }

    public static function registerMainAzureProviders($client, $account, $provider)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/resources/providers/register

        $url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id . '/providers/' . $provider . '/register?' . self::apiVersion(self::RESOURCES_API_VERSION);
        $client->post($url, [
            'headers' => self::getToken($account->id, false, $client),
        ]);
    }

    public static function getAzureProvider($client, $account, string $provider): array
    {
        $url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id . '/providers/' . $provider . '?' . self::apiVersion(self::RESOURCES_API_VERSION);
        $result = $client->get($url, [
            'headers' => self::getToken($account->id, false, $client),
        ]);

        return json_decode($result->getBody(), true);
    }

    public static function getAzureSubscriptionLocations($account, ?Client $client = null): array
    {
        $client = $client ?? self::createAccountClient($account);
        $url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id . '/locations?' . self::apiVersion(self::SUBSCRIPTIONS_API_VERSION);
        $result = $client->get($url, [
            'headers' => self::getToken($account->id, false, $client),
        ]);

        return json_decode($result->getBody(), true);
    }

    public static function getAzureResourceGroupsList($account_id, $az_sub_id, ?Client $client = null)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/resources/resource-groups/list

        $client = $client ?? self::createAccountClient($account_id);
        $url = 'https://management.azure.com/subscriptions/' . $az_sub_id . '/resourcegroups?' . self::apiVersion(self::RESOURCES_API_VERSION);
        $result = $client->get($url, [
            'headers' => self::getToken($account_id, false, $client),
        ]);

        return json_decode($result->getBody(), true);
    }

    public static function getAzureResourceGroup($account, $group_name, ?Client $client = null)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/resources/resources/list-by-resource-group

        $client = $client ?? self::createAccountClient($account);
        $url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id . '/resourcegroups/' . $group_name . '/resources?' . self::apiVersion(self::RESOURCES_API_VERSION);
        $result = $client->get($url, [
            'headers' => self::getToken($account->id, false, $client),
        ]);

        return json_decode($result->getBody(), true);
    }

    public static function getAzureValidResourceGroupsList($account_id, $az_sub_id)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/resources/resource-groups/list

        $resource_groups_list = self::getAzureResourceGroupsList($account_id, $az_sub_id);
        $azure_valid_resource_groups_list = [];

        foreach ($resource_groups_list['value'] as $resource_group) {
            if (! strstr($resource_group['name'], 'NetworkWatcher') &&
                ! strstr($resource_group['name'], 'cloud-shell')) {
                array_push($azure_valid_resource_groups_list, $resource_group['name']);
            }
        }

        return $azure_valid_resource_groups_list;
    }

    public static function getAzureNetworkInterfacesDetails($account_id, $network_interface_name, $resource_group_name, $subscription_id, ?Client $client = null)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/virtualnetwork/network-interfaces/get
        // https://www.jianshu.com/p/0cf79f4973f7

        $client = $client ?? self::createAccountClient($account_id);
        $url = 'https://management.azure.com/subscriptions/' . $subscription_id . '/resourceGroups/' . $resource_group_name . '/providers/Microsoft.Network/networkInterfaces/' . $network_interface_name . '?' . self::apiVersion(self::NETWORK_API_VERSION) . '&%24expand=ipConfigurations%2FpublicIPAddress%2CnetworkSecurityGroup';
        $result = $client->get($url, [
            'headers' => self::getToken($account_id, false, $client),
        ]);

        return json_decode($result->getBody(), true); // array
    }

    public static function powerState(array $view): string
    {
        foreach ($view['statuses'] ?? [] as $status) {
            if (str_starts_with($status['code'] ?? '', 'PowerState/')) {
                return $status['code'];
            }
        }
        return 'PowerState/unknown';
    }

    public static function getAzureVirtualMachineStatus($account_id, $request_url, ?Client $client = null)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/compute/virtual-machines/instance-view

        $client = $client ?? self::createAccountClient($account_id);
        $url = 'https://management.azure.com' . $request_url . '/instanceView?' . self::apiVersion(self::COMPUTE_API_VERSION);
        $result = $client->get($url, [
            'headers' => self::getToken($account_id, false, $client),
        ]);

        return json_decode($result->getBody(), true); // array
    }

    public static function getAzureVirtualMachines($account_id, ?Client $client = null)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/compute/virtual-machines/list-all

        $count = 0;
        $azure_sub = Azure::find($account_id);

        $client = $client ?? self::createAccountClient($azure_sub);
        $virtual_machines = self::readAzureVirtualMachinesList($account_id, $azure_sub->az_sub_id, $client);
        $vmIds = array_column(array_column($virtual_machines, 'properties'), 'vmId');
        if (count($vmIds) !== count($virtual_machines)) {
            throw new \RuntimeException('Azure 返回的虚拟机清单不完整，已跳过本地同步');
        }
        $servers = AzureServer::where('user_id', $azure_sub->user_id)->where('account_id', $account_id)->select();
        foreach ($servers as $server) {
            if (!in_array($server->vm_id, $vmIds, true)) {
                $server->delete();
            }
        }

        foreach ($virtual_machines as $virtual_machine) {
            $vm_id = $virtual_machine['properties']['vmId'];
            $exist = AzureServer::where('user_id', $azure_sub->user_id)->where('account_id', $account_id)->where('vm_id', $vm_id)->find();

            // A long-running resize can finish after the original web request has timed out.
            if ($exist !== null) {
                if (($virtual_machine['properties']['provisioningState'] ?? '') === 'Succeeded') {
                    $exist->vm_size = $virtual_machine['properties']['hardwareProfile']['vmSize'] ?? $exist->vm_size;
                    $disk = $virtual_machine['properties']['storageProfile']['osDisk']['diskSizeGB'] ?? null;
                    if (is_numeric($disk) && (int) $disk !== (int) $exist->disk_size) {
                        $exist->disk_size = $disk;
                        $exist->disk_details = null;
                    }
                    $exist->vm_details = json_encode($virtual_machine);
                    $exist->save();
                }
            } else {
                // 数据处理
                $count += 1;
                $params = explode('/', $virtual_machine['id']);
                $network_interfaces = explode('/', $virtual_machine['properties']['networkProfile']['networkInterfaces']['0']['id']);
                $network_interfaces = end($network_interfaces);
                $instance_details = self::getAzureVirtualMachineStatus($account_id, $virtual_machine['id'], $client);

                // 添加到列表
                $server = new AzureServer();
                $server->account_id = $account_id;
                $server->user_id = $azure_sub->user_id;
                $server->account_email = $azure_sub->az_email;
                $server->name = $virtual_machine['name'];
                $server->resource_group = $params['4'];
                $server->status = self::powerState($instance_details);
                $server->location = $virtual_machine['location'];
                $server->vm_size = $virtual_machine['properties']['hardwareProfile']['vmSize'];
                $server->os_offer = $virtual_machine['properties']['storageProfile']['imageReference']['offer'] ?? $virtual_machine['properties']['storageProfile']['osDisk']['osType'] ?? '';
                $server->os_sku = $virtual_machine['properties']['storageProfile']['imageReference']['sku'] ?? '';
                $server->disk_size = $virtual_machine['properties']['storageProfile']['osDisk']['diskSizeGB'] ?? 'null';
                $server->at_subscription_id = $params['2'];
                $server->vm_id = $virtual_machine['properties']['vmId'];
                $server->network_interfaces = $network_interfaces;

                $network_details = self::getAzureNetworkInterfacesDetails($account_id, $network_interfaces, $params['4'], $params['2'], $client);
                $server->network_details = json_encode($network_details);
                $server->ip_address = $network_details['properties']['ipConfigurations']['0']['properties']['publicIPAddress']['properties']['ipAddress'] ?? 'null';
                foreach ($network_details['properties']['ipConfigurations'] ?? [] as $ip) {
                    $address = $ip['properties']['publicIPAddress']['properties']['ipAddress'] ?? null;
                    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                        $server->ipv6_address = $address;
                        break;
                    }
                }

                $server->vm_details = json_encode($virtual_machine);
                $server->instance_details = json_encode($instance_details);
                $server->request_url = $virtual_machine['id'];
                $server->created_at = time();
                $server->updated_at = time();
                $server->save();
            }
        }

        return $count;
    }

    public static function readAzureVirtualMachinesList($account_id, $az_sub_id, ?Client $client = null)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/compute/virtual-machines/list-all

        $client = $client ?? self::createAccountClient($account_id);
        $url = 'https://management.azure.com/subscriptions/' . $az_sub_id . '/providers/Microsoft.Compute/virtualMachines?' . self::apiVersion(self::COMPUTE_API_VERSION);
        return self::collection($client, $account_id, $url);
    }

    public static function manageVirtualMachine($action, $account_id, $request_url, ?Client $client = null)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/compute/virtual-machines/start
        // https://docs.microsoft.com/zh-cn/rest/api/compute/virtual-machines/power-off
        // https://docs.microsoft.com/zh-cn/rest/api/compute/virtual-machines/restart

        $actions = [
            'start' => 'start',
            'stop' => 'powerOff',
            'powerOff' => 'powerOff',
            'restart' => 'restart',
            'deallocate' => 'deallocate',
        ];
        if (! isset($actions[$action])) {
            throw new \InvalidArgumentException('Unsupported Azure virtual machine action: ' . $action);
        }
        $action = $actions[$action];

        $client = $client ?? self::createAccountClient($account_id);
        $url = 'https://management.azure.com' . $request_url . '/' . $action . '?' . self::apiVersion(self::COMPUTE_API_VERSION);
        $client->post($url, [
            'headers' => self::getToken($account_id, false, $client),
        ]);
    }

    public static function virtualMachinesDeallocate($account_id, $request_url, ?Client $client = null)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/compute/virtual-machines/deallocate

        $client = $client ?? self::createAccountClient($account_id);
        $url = 'https://management.azure.com' . $request_url . '/deallocate?' . self::apiVersion(self::COMPUTE_API_VERSION);
        $client->post($url, [
            'headers' => self::getToken($account_id, false, $client),
        ]);
    }

    private static function verifiedVirtualMachine($server, Client $client): array
    {
        $path = (string) $server->request_url;
        $expected = '/subscriptions/' . $server->at_subscription_id . '/resourceGroups/' . $server->resource_group
            . '/providers/Microsoft.Compute/virtualMachines/' . $server->name;
        if (strcasecmp($path, $expected) !== 0 || in_array($server->resource_group, ['.', '..'], true)
            || in_array($server->name, ['.', '..'], true) || !preg_match('~^/subscriptions/[\da-f-]+/resourceGroups/[\p{L}\p{N}._()-]+/providers/Microsoft\.Compute/virtualMachines/[a-z0-9_.-]+$~iuD', $path)) {
            throw new \InvalidArgumentException('虚拟机资源地址与实例不匹配');
        }
        $options = ['headers' => self::getToken($server->account_id, false, $client), 'allow_redirects' => false];
        $url = 'https://management.azure.com' . $path . '?' . self::apiVersion(self::COMPUTE_API_VERSION);
        // An old local entry may refer to a different VM recreated with the same name.
        $response = $client->get($url, $options);
        $live = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !$server->vm_id || strcasecmp($server->vm_id, $live['properties']['vmId'] ?? '') !== 0) {
            throw new \InvalidArgumentException('实例标识已变更，请重新同步');
        }
        return $live;
    }

    public static function deleteVirtualMachine($server, Client $client): void
    {
        self::verifiedVirtualMachine($server, $client);
        $url = 'https://management.azure.com' . $server->request_url . '?' . self::apiVersion(self::COMPUTE_API_VERSION);
        $options = ['headers' => self::getToken($server->account_id, false, $client), 'allow_redirects' => false];
        if (!in_array($client->delete($url, $options)->getStatusCode(), [200, 202, 204], true)) {
            throw new \RuntimeException('Azure 未接受删除请求');
        }
    }

    public static function deleteAzureResourcesGroup($account_id, $subscription_id, $resource_group_name, ?Client $client = null)
    {
        $client = $client ?? self::createAccountClient($account_id);
        $url = 'https://management.azure.com/subscriptions/' . $subscription_id . '/resourcegroups/' . $resource_group_name . '?' . self::apiVersion(self::RESOURCES_API_VERSION);
        $client->delete($url, [
            'headers' => self::getToken($account_id, false, $client),
        ]);
    }

    public static function createAzureResourceGroup($client, $account, $resource_group_name, $location)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/resources/resource-groups/create-or-update

        $body = [
            'location' => $location,
        ];

        $url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id . '/resourcegroups/' . $resource_group_name . '?' . self::apiVersion(self::RESOURCES_API_VERSION);
        $existing = self::getAzureResourceByUrl($client, $account, $url);
        if ($existing !== null) {
            if (strcasecmp($existing['location'] ?? '', $location) !== 0) {
                throw new \RuntimeException('同名资源组已位于其他地区，请更换虚拟机名称');
            }
            return;
        }
        $client->put($url, [
            'headers' => self::getToken($account->id, true, $client),
            'json' => $body,
        ]);
    }

    public static function createNetworkSecurityGroups(
        $client,
        $account,
        $resource_group_name,
        $location,
        $name,
        AzureVmOptions $options
    ) {
        $rules = $options->rules();
        $body = ['location' => $location, 'properties' => ['securityRules' => $rules]];

        $url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id . '/resourcegroups/' . $resource_group_name . '/providers/Microsoft.Network/networkSecurityGroups/' . $name . '?' . self::apiVersion(self::NETWORK_API_VERSION);
        $existing = self::getAzureResourceByUrl($client, $account, $url);
        if ($existing !== null) {
            if (!$options->matchesSecurityGroup($existing)) {
                throw new \RuntimeException('同名安全组的规则与本次选择不同，请核对 Azure 上的规则或更换虚拟机名称');
            }
            return $existing['id'];
        }

        $result = $client->put($url, [
            'headers' => self::getToken($account->id, true, $client),
            'json' => $body,
        ]);
        $resource_url = json_decode($result->getBody());
        return $resource_url->id;
    }

    public static function createAzurePublicNetworkIpv4(
        $client,
        $account,
        $ip_name,
        $resource_group_name,
        $location,
        $force_standard = true
    ): string {
        return self::createPublicIp($client, $account, $ip_name, $resource_group_name, $location, 'IPv4');
    }

    public static function createAzurePublicNetworkIpv6($client, $account, $ip_name, $resource_group_name, $location): string
    {
        return self::createPublicIp($client, $account, $ip_name, $resource_group_name, $location, 'IPv6');
    }

    private static function createPublicIp($client, $account, $name, $group, $location, string $version): string
    {
        $body = [
            'sku' => ['name' => 'Standard', 'tier' => 'Regional'],
            'location' => $location,
            'properties' => [
                'publicIPAddressVersion' => $version,
                'publicIPAllocationMethod' => 'Static',
                'dnsSettings' => ['domainNameLabel' => 'az' . bin2hex(random_bytes(8))],
            ],
        ];
        return self::createDedicatedNetworkResource($client, $account, $group, 'publicIPAddresses/' . $name, $body);
    }

    private static function networkResourceUrl($account, string $group, string $resource): string
    {
        return 'https://management.azure.com/subscriptions/' . $account->az_sub_id
            . '/resourceGroups/' . $group . '/providers/Microsoft.Network/' . $resource
            . '?' . self::apiVersion(self::NETWORK_API_VERSION);
    }

    /** Catch stale NICs or IPv6 addresses before allocating the first billable IPv4. */
    public static function checkVmNetworkNames($client, $account, string $name, bool $dualStack): void
    {
        $targets = ['networkInterfaces/' . $name . '_vif'];
        if ($dualStack) {
            $targets[] = 'publicIPAddresses/' . $name . '_ipv6';
        }
        foreach ($targets as $target) {
            self::requireAvailableNetworkName($client, $account, self::networkResourceUrl($account, $name . '_group', $target));
        }
    }

    private static function requireAvailableNetworkName($client, $account, string $url): void
    {
        $response = $client->get($url, [
            'headers' => self::getToken($account->id, false, $client),
            'http_errors' => false,
            'allow_redirects' => false,
        ]);
        if ($response->getStatusCode() === 200) {
            throw new \RuntimeException('同名网卡或公网 IP 已存在。请先核对资源组或更换名称，避免误删已有资源。');
        }
        if ($response->getStatusCode() !== 404) {
            throw new \RuntimeException('无法核验网卡或公网 IP 是否已存在，请检查权限和订阅。');
        }
    }

    /** Only brand-new resources can be wired to a parent with deleteOption=Delete. */
    private static function createDedicatedNetworkResource($client, $account, string $group, string $resource, array $body): string
    {
        $url = self::networkResourceUrl($account, $group, $resource);
        self::requireAvailableNetworkName($client, $account, $url);
        $response = $client->put($url, [
            'headers' => self::getToken($account->id, true, $client) + ['If-None-Match' => '*'],
            'allow_redirects' => false,
            'json' => $body,
        ]);
        $id = json_decode((string) $response->getBody(), true)['id'] ?? '';
        if ($response->getStatusCode() !== 201 || !is_string($id)
            || strcasecmp(rawurldecode(parse_url($url, PHP_URL_PATH)), rawurldecode($id)) !== 0) {
            throw new \RuntimeException('未确认 Azure 新建了预期的网卡或公网 IP，请先在资源组核对状态和计费。');
        }
        return $id;
    }

    private static function newPublicIpReference(string $id): array
    {
        // The IP's delete option belongs on the nested reference in the NIC PUT.
        return ['id' => $id, 'properties' => ['deleteOption' => 'Delete']];
    }

    private static function existingPublicIpReference(array $ip): array
    {
        $result = ['id' => $ip['id']];
        $option = $ip['properties']['deleteOption'] ?? null;
        if (in_array($option, ['Delete', 'Detach'], true)) {
            $result['properties'] = ['deleteOption' => $option];
        }
        return $result;
    }

    public static function countAzurePublicNetworkIpv4($client, $account, $location): int
    {
        // https://docs.microsoft.com/zh-cn/rest/api/virtualnetwork/public-ip-addresses/list-all

        $url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id . '/providers/Microsoft.Network/publicIPAddresses?' . self::apiVersion(self::NETWORK_API_VERSION);
        $result = $client->get($url, [
            'headers' => self::getToken($account->id, true, $client),
        ]);

        $count = 0;
        $lists = json_decode($result->getBody(), true);

        foreach ($lists['value'] as $list) {
            if ($list['location'] === $location) {
                $count += 1;
            }
        }

        return $count;
    }

    public static function createAzureVirtualNetwork(
        $client,
        $account,
        $virtual_network_name,
        $resource_group_name,
        $location,
        $create_ipv6
    ) {
        // https://docs.microsoft.com/zh-cn/rest/api/virtualnetwork/virtual-networks/create-or-update

        $body = [
            'location' => $location,
            'properties' => [
                'addressSpace' => [
                    'addressPrefixes' => [
                        '10.0.0.0/16',
                    ],
                ],
            ],
        ];

        if ($create_ipv6) {
            $body['properties']['addressSpace']['addressPrefixes'] = [
                '10.0.0.0/16',
                'ace:ceb:deca::/48',
            ];
        }

        $url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id . '/resourceGroups/' . $resource_group_name . '/providers/Microsoft.Network/virtualNetworks/' . $virtual_network_name . '?' . self::apiVersion(self::NETWORK_API_VERSION);
        $existing = self::getAzureResourceByUrl($client, $account, $url);
        if ($existing !== null) {
            if ($create_ipv6 && !self::resourceHasIpv6Prefix($existing)) {
                throw new \RuntimeException('已有虚拟网络不支持 IPv6，请选择 IPv4 或更换名称');
            }
            return;
        }

        $client->put($url, [
            'headers' => self::getToken($account->id, true, $client),
            'json' => $body,
        ]);
    }

    public static function createAzureVirtualNetworkSubnets(
        $client,
        $account,
        $virtual_network_name,
        $resource_group_name,
        $location,
        $create_ipv6
    ) {
        // https://docs.microsoft.com/zh-cn/rest/api/virtualnetwork/subnets/create-or-update
        // https://luotianyi.vc/5607.html

        $body = [
            'location' => $location,
            'properties' => [
                'addressPrefix' => '10.0.0.0/16',
            ],
        ];

        if ($create_ipv6) {
            unset($body['properties']['addressPrefix']);
            $body['properties']['addressPrefixes'] = [
                '10.0.0.0/16',
                'ace:ceb:deca:deed::/64',
            ];
        }

        $subnet_url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id . '/resourceGroups/' . $resource_group_name . '/providers/Microsoft.Network/virtualNetworks/' . $virtual_network_name . '/subnets/default?' . self::apiVersion(self::NETWORK_API_VERSION);
        $existing = self::getAzureResourceByUrl($client, $account, $subnet_url);
        if ($existing !== null) {
            if ($create_ipv6 && !self::resourceHasIpv6Prefix($existing)) {
                throw new \RuntimeException('已有子网不支持 IPv6，请选择 IPv4 或更换名称');
            }
            return $existing['id'];
        }

        $result = $client->put($subnet_url, [
            'headers' => self::getToken($account->id, true, $client),
            'json' => $body,
        ]);

        $subnet_object = json_decode($result->getBody());

        return $subnet_object->id;
    }

    public static function createAzureVirtualNetworkInterfaces(
        $client,
        $account,
        $vm_name,
        $ipv4_url,
        $ipv6_url,
        $subnets_url,
        $location,
        $vm_size,
        $create_ipv6,
        $security_group_id
    ) {
        // https://docs.microsoft.com/zh-cn/rest/api/virtualnetwork/network-interfaces/create-or-update

        $body = [
            'location' => $location,
            'properties' => [
                'enableAcceleratedNetworking' => false,
                'ipConfigurations' => [
                    [
                        'name' => 'ipconfiguraion_v4',
                        'properties' => [
                            'publicIPAddress' => self::newPublicIpReference($ipv4_url),
                            'primary' => true,
                            'subnet' => [
                                'id' => $subnets_url,
                            ],
                        ],
                    ],
                ],
            ],
        ];

        if ($create_ipv6) {
            $body['properties']['ipConfigurations'][] = [
                'name' => 'ipconfiguraion_v6',
                'properties' => [
                    'privateIPAddressVersion' => 'IPv6',
                    'publicIPAddress' => self::newPublicIpReference($ipv6_url),
                    'subnet' => [
                        'id' => $subnets_url,
                    ],
                ],
            ];
        }

        if ($security_group_id !== '') {
            $body['properties']['networkSecurityGroup'] = [
                'id' => $security_group_id,
            ];
        }

        // With the GA of AN, region limitations have been removed, making the feature widely available around the world. Supported VM series include D/DSv2, D/DSv3, E/ESv3, F/FS, FSv2, and Ms/Mms.

        $sizes_list = AzureList::sizes();
        if (isset($sizes_list[$vm_size]['acc'])) {
            if ($sizes_list[$vm_size]['acc']) {
                $body['properties']['enableAcceleratedNetworking'] = true;
            }
        }

        return self::createDedicatedNetworkResource(
            $client, $account, $vm_name . '_group', 'networkInterfaces/' . $vm_name . '_vif', $body
        );
    }

    public static function addNetworkInterfaceIpConfiguration(
        $client,
        $account,
        $resource_group_name,
        $nic_name,
        $new_public_ip_id,
        $new_ip_config_name,
        $location,
        $security_group_id = ''
    ) {
        $url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id . '/resourceGroups/' . $resource_group_name . '/providers/Microsoft.Network/networkInterfaces/' . $nic_name . '?' . self::apiVersion(self::NETWORK_API_VERSION);

        $result = $client->get($url . '&%24expand=ipConfigurations%2FpublicIPAddress', [
            'headers' => self::getToken($account->id, false, $client),
        ]);
        $nic = json_decode($result->getBody(), true);

        $body = [
            'location' => $location,
            'properties' => [
                'enableAcceleratedNetworking' => $nic['properties']['enableAcceleratedNetworking'] ?? false,
                'ipConfigurations' => [],
            ],
        ];

        foreach ($nic['properties']['ipConfigurations'] as $config) {
            $entry = [
                'name' => $config['name'],
                'properties' => [
                    'subnet' => ['id' => $config['properties']['subnet']['id']],
                ],
            ];
            if (isset($config['properties']['publicIPAddress'])) {
                $entry['properties']['publicIPAddress'] = self::existingPublicIpReference($config['properties']['publicIPAddress']);
            }
            if (!empty($config['properties']['primary'])) {
                $entry['properties']['primary'] = true;
            }
            if (isset($config['properties']['privateIPAddress'])) {
                $entry['properties']['privateIPAddress'] = $config['properties']['privateIPAddress'];
            }
            if (isset($config['properties']['privateIPAllocationMethod'])) {
                $entry['properties']['privateIPAllocationMethod'] = $config['properties']['privateIPAllocationMethod'];
            }
            if (isset($config['properties']['privateIPAddressVersion'])) {
                $entry['properties']['privateIPAddressVersion'] = $config['properties']['privateIPAddressVersion'];
            }
            $body['properties']['ipConfigurations'][] = $entry;
        }

        $body['properties']['ipConfigurations'][] = [
            'name' => $new_ip_config_name,
            'properties' => [
                'publicIPAddress' => self::newPublicIpReference($new_public_ip_id),
                'subnet' => ['id' => $nic['properties']['ipConfigurations'][0]['properties']['subnet']['id']],
            ],
        ];

        if (isset($nic['properties']['networkSecurityGroup'])) {
            $body['properties']['networkSecurityGroup'] = ['id' => $nic['properties']['networkSecurityGroup']['id']];
        } elseif ($security_group_id !== '') {
            $body['properties']['networkSecurityGroup'] = ['id' => $security_group_id];
        }

        $max_retries = 5;
        $retry_delay = 3;
        for ($attempt = 1; $attempt <= $max_retries; $attempt++) {
            try {
                $client->put($url, [
                    'headers' => self::getToken($account->id, true, $client),
                    'json' => $body,
                ]);
                return;
            } catch (\GuzzleHttp\Exception\ClientException $e) {
                $status = $e->getResponse()->getStatusCode();
                $body_content = (string) $e->getResponse()->getBody();
                if ($status === 429 && strpos($body_content, 'ReferencedResourceNotProvisioned') !== false && $attempt < $max_retries) {
                    sleep($retry_delay * $attempt);
                    continue;
                }
                throw $e;
            }
        }
    }

    public static function replacePrimaryNetworkInterfaceIpv4(
        $client,
        $account,
        $resource_group_name,
        $nic_name,
        $new_public_ip_id,
        $location,
        $security_group_id = ''
    ): ?string {
        $url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id . '/resourceGroups/' . $resource_group_name . '/providers/Microsoft.Network/networkInterfaces/' . $nic_name . '?' . self::apiVersion(self::NETWORK_API_VERSION);

        $result = $client->get($url . '&%24expand=ipConfigurations%2FpublicIPAddress', [
            'headers' => self::getToken($account->id, false, $client),
        ]);
        $nic = json_decode($result->getBody(), true);
        $old_public_ip_id = null;
        $replaced = false;

        $body = [
            'location' => $location,
            'properties' => [
                'enableAcceleratedNetworking' => $nic['properties']['enableAcceleratedNetworking'] ?? false,
                'ipConfigurations' => [],
            ],
        ];

        foreach ($nic['properties']['ipConfigurations'] as $config) {
            $properties = $config['properties'];
            $is_ipv6 = isset($properties['privateIPAddressVersion']) && $properties['privateIPAddressVersion'] === 'IPv6';
            $should_replace = !$is_ipv6 && !$replaced && (!empty($properties['primary']) || count($nic['properties']['ipConfigurations']) === 1);

            $entry = [
                'name' => $config['name'],
                'properties' => [
                    'subnet' => ['id' => $properties['subnet']['id']],
                ],
            ];

            if (!empty($properties['primary'])) {
                $entry['properties']['primary'] = true;
            }
            if (isset($properties['privateIPAddress'])) {
                $entry['properties']['privateIPAddress'] = $properties['privateIPAddress'];
            }
            if (isset($properties['privateIPAllocationMethod'])) {
                $entry['properties']['privateIPAllocationMethod'] = $properties['privateIPAllocationMethod'];
            }
            if (isset($properties['privateIPAddressVersion'])) {
                $entry['properties']['privateIPAddressVersion'] = $properties['privateIPAddressVersion'];
            }

            if ($should_replace) {
                $old_public_ip_id = $properties['publicIPAddress']['id'] ?? null;
                $entry['properties']['publicIPAddress'] = self::newPublicIpReference($new_public_ip_id);
                $replaced = true;
            } elseif (isset($properties['publicIPAddress'])) {
                $entry['properties']['publicIPAddress'] = self::existingPublicIpReference($properties['publicIPAddress']);
            }

            $body['properties']['ipConfigurations'][] = $entry;
        }

        if (!$replaced) {
            throw new \RuntimeException('Primary IPv4 configuration was not found on this network interface.');
        }

        if (isset($nic['properties']['networkSecurityGroup'])) {
            $body['properties']['networkSecurityGroup'] = ['id' => $nic['properties']['networkSecurityGroup']['id']];
        } elseif ($security_group_id !== '') {
            $body['properties']['networkSecurityGroup'] = ['id' => $security_group_id];
        }

        $max_retries = 5;
        $retry_delay = 3;
        for ($attempt = 1; $attempt <= $max_retries; $attempt++) {
            try {
                $client->put($url, [
                    'headers' => self::getToken($account->id, true, $client),
                    'json' => $body,
                ]);
                return $old_public_ip_id;
            } catch (\GuzzleHttp\Exception\ClientException $e) {
                $status = $e->getResponse()->getStatusCode();
                $body_content = (string) $e->getResponse()->getBody();
                if (($status === 409 || $status === 429) && strpos($body_content, 'ReferencedResourceNotProvisioned') !== false && $attempt < $max_retries) {
                    sleep($retry_delay * $attempt);
                    continue;
                }
                throw $e;
            }
        }

        return $old_public_ip_id;
    }

    public static function deleteAzureResourceById($client, $account, ?string $resource_id): void
    {
        if ($resource_id === null || $resource_id === '') {
            return;
        }

        $url = 'https://management.azure.com' . $resource_id . '?' . self::apiVersion(self::NETWORK_API_VERSION);
        $max_retries = 5;
        for ($attempt = 1; $attempt <= $max_retries; $attempt++) {
            try {
                $client->delete($url, [
                    'headers' => self::getToken($account->id, false, $client),
                ]);
                return;
            } catch (\GuzzleHttp\Exception\ClientException $e) {
                $status = $e->getResponse()->getStatusCode();
                if ($status === 404) {
                    return;
                }
                if ($status === 409 && $attempt < $max_retries) {
                    sleep(3 * $attempt);
                    continue;
                }
                throw $e;
            }
        }
    }

    private static function getAzureResourceByUrl($client, $account, string $url): ?array
    {
        try {
            $result = $client->get($url, [
                'headers' => self::getToken($account->id, false, $client),
            ]);
            $resource = json_decode($result->getBody(), true);

            if (!is_array($resource) || empty($resource['id'])) {
                throw new \RuntimeException('Azure 资源信息不完整，请核对后重试');
            }

            return $resource;
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            if ($e->getResponse() && $e->getResponse()->getStatusCode() === 404) {
                return null;
            }

            throw $e;
        }
    }

    private static function resourceHasIpv6Prefix(array $resource): bool
    {
        $prefixes = $resource['properties']['addressSpace']['addressPrefixes']
            ?? $resource['properties']['addressPrefixes']
            ?? [];

        if (isset($resource['properties']['addressPrefix'])) {
            $prefixes[] = $resource['properties']['addressPrefix'];
        }

        foreach ($prefixes as $prefix) {
            if (strpos((string) $prefix, ':') !== false) {
                return true;
            }
        }

        return false;
    }

    public static function createAzureVm($client, $account, $vm_name, $vm_config, $vm_image, $interfaces, $location)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/compute/virtual-machines/create-or-update

        $images = AzureList::images();

        $body = [
            'id' => '/subscriptions/' . $account->az_sub_id . '/resourceGroups/' . $vm_name . '_group/providers/Microsoft.Compute/virtualMachines/' . $vm_name,
            'name' => $vm_name,
            'type' => 'Microsoft.Compute/virtualMachines',
            'location' => $location,
            'properties' => [
                'hardwareProfile' => [
                    'vmSize' => $vm_config['vm_size'],
                ],
                'storageProfile' => [
                    'imageReference' => [
                        'sku' => $images[$vm_image]['sku'],
                        'offer' => $images[$vm_image]['offer'],
                        'version' => $images[$vm_image]['version'],
                        'publisher' => $images[$vm_image]['publisher'],
                    ],
                    'osDisk' => [
                        'diskSizeGB' => $vm_config['vm_disk_size'],
                        'createOption' => 'FromImage',
                        'deleteOption' => 'Delete',
                    ],
                    'dataDisks' => [],
                ],
                'osProfile' => [
                    'computerName' => $vm_name,
                    'adminUsername' => $vm_config['vm_user'],
                ],
                'networkProfile' => [
                    'networkInterfaces' => [
                        [
                            'id' => $interfaces,
                            'properties' => ['primary' => true, 'deleteOption' => 'Delete'],
                        ],
                    ],
                ],
            ],
        ];

        if ($vm_config['vm_script'] !== null) {
            $body['properties']['osProfile']['customData'] = $vm_config['vm_script'];
        }

        if ((int) $vm_config['vm_ssh_key'] === 0) {
            $body['properties']['osProfile']['adminPassword'] = $vm_config['vm_passwd'];
        } else {
            if (empty($vm_config['vm_public_key'])) {
                throw new \InvalidArgumentException('SSH 公钥不可用');
            }
            $body['properties']['osProfile']['linuxConfiguration'] = [
                'disablePasswordAuthentication' => true,
                'ssh' => [
                    'publicKeys' => [
                        [
                            'path' => '/home/' . $vm_config['vm_user'] . '/.ssh/authorized_keys',
                            'keyData' => $vm_config['vm_public_key'],
                        ],
                    ],
                ],
            ];
        }

        $body = $vm_config['options']->apply($body);
        $url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id . '/resourceGroups/' . $vm_name . '_group/providers/Microsoft.Compute/virtualMachines/' . $vm_name . '?' . self::apiVersion(self::COMPUTE_API_VERSION);

        $object = $client->put($url, [
            'headers' => self::getToken($account->id, true, $client) + ['If-None-Match' => '*'],
            'allow_redirects' => false,
            'json' => $body,
        ]);

        $result = json_decode($object->getBody());

        if (empty($result->id)) {
            throw new \RuntimeException('Azure 没有返回虚拟机资源 ID，请先同步实例列表');
        }

        return $result->id;
    }

    public static function hasCpuCredits($server): bool
    {
        return preg_match('/^Standard_B\d/i', (string) ($server->vm_size ?? '')) === 1;
    }

    public static function getVirtualMachineStatistics($server, $start_time = null, $end_time = null, ?Client $client = null, string $scope = 'chart'): array
    {
        if ($start_time === null || $end_time === null) {
            $start_time = gmdate('Y-m-d\TH:i:s\Z', time() - 86400);
            $end_time = gmdate('Y-m-d\TH:i:s\Z');
        }

        $client = $client ?? self::createAccountClient($server->account_id);
        $headers = self::getToken($server->account_id, true, $client);
        $url = 'https://management.azure.com' . $server->request_url . '/providers/Microsoft.Insights/metrics'
            . '?api-version=2023-10-01&timespan=' . $start_time . '/' . $end_time . '&interval=PT1H';
        $read = static function (string $aggregation, array $names) use ($url, $headers, $client): array {
            $result = $client->get($url . '&aggregation=' . $aggregation . '&metricnames=' . rawurlencode(implode(',', $names)), [
                'headers' => $headers, 'allow_redirects' => false,
            ]);
            $data = json_decode((string) $result->getBody(), true);
            if ($result->getStatusCode() !== 200 || !is_array($data['value'] ?? null)) {
                throw new \RuntimeException('Azure 监控响应异常');
            }
            return $data['value'];
        };
        $network = $scope === 'outbound' ? ['Network Out Total'] : ['Network In Total', 'Network Out Total'];
        if ($scope !== 'chart') {
            return ['value' => $read('total', $network)];
        }
        $average = ['Percentage CPU', 'Available Memory Bytes'];
        if (self::hasCpuCredits($server)) {
            $average[] = 'CPU Credits Remaining';
        }
        // Availability of one aggregation must not suppress the other on a partial response.
        try {
            $values = $read('total', $network);
        } catch (\Exception $e) {
            $values = [];
        }
        try {
            $values = array_merge($values, $read('average', $average));
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            if ($e->getCode() === 400 && self::hasCpuCredits($server)) {
                // The cached SKU can be stale after an out-of-band resize.
                try {
                    $values = array_merge($values, $read('average', array_slice($average, 0, 2)));
                } catch (\Exception $ignored) {}
            }
        } catch (\Exception $ignored) {}
        return ['value' => $values];
    }

    private static function patchSize($server, Client $client, string $url, array $properties): void
    {
        $result = $client->patch($url, [
            'headers' => self::getToken($server->account_id, true, $client),
            'allow_redirects' => false,
            'json' => ['properties' => $properties],
        ]);
        if (!in_array($result->getStatusCode(), [200, 202], true)) {
            throw new \RuntimeException('Azure 未接受变更请求');
        }
    }

    // A 202 means accepted. Only a subsequent read with the target value confirms the change.
    private static function awaitSize(callable $read, callable $matches): array
    {
        for ($attempt = 0; $attempt < 20; ++$attempt) {
            if ($attempt > 0) {
                sleep(3);
            }
            $resource = $read();
            $state = strtolower($resource['properties']['provisioningState'] ?? '');
            if (in_array($state, ['failed', 'cancelled', 'canceled'], true)) {
                throw new \RuntimeException('Azure 变更失败');
            }
            if ($state === 'succeeded' && $matches($resource['properties'])) {
                return $resource;
            }
        }
        throw new \RuntimeException('等待 Azure 变更超时');
    }

    public static function virtualMachinesResize(string $size, $server, Client $client): array
    {
        $vm = self::verifiedVirtualMachine($server, $client);
        if (!isset(AzureList::sizes()[$size]) || ($vm['properties']['hardwareProfile']['vmSize'] ?? null) !== $server->vm_size
            || $size === $server->vm_size) {
            throw new \InvalidArgumentException('规格无效或已变更');
        }
        $url = 'https://management.azure.com' . $server->request_url . '?' . self::apiVersion(self::COMPUTE_API_VERSION);
        self::patchSize($server, $client, $url, ['hardwareProfile' => ['vmSize' => $size]]);
        return self::awaitSize(
            fn() => self::verifiedVirtualMachine($server, $client),
            fn($properties) => ($properties['hardwareProfile']['vmSize'] ?? '') === $size
        );
    }

    private static function managedDiskUrl(string $path, $server): string
    {
        if (!preg_match('~^/subscriptions/([\da-f-]+)/resourceGroups/([\p{L}\p{N}._()-]+)/providers/Microsoft\.Compute/disks/[a-z0-9_][a-z0-9_.-]{0,79}$~iuD', $path, $match)
            || strcasecmp($match[1], $server->at_subscription_id) !== 0 || in_array($match[2], ['.', '..'], true)) {
            throw new \InvalidArgumentException('无法识别当前托管系统盘');
        }
        return 'https://management.azure.com' . $path . '?' . self::apiVersion(self::DISK_API_VERSION);
    }

    // Verify the attached disk before stopping the VM and again before issuing the PATCH.
    public static function expandableDisk(int $size, $server, Client $client): array
    {
        $vm = self::verifiedVirtualMachine($server, $client);
        $osDisk = $vm['properties']['storageProfile']['osDisk'] ?? [];
        $path = $osDisk['managedDisk']['id'] ?? '';
        $url = self::managedDiskUrl($path, $server);
        $disk = self::readDisk($server, $client, $url);
        $current = (int) ($disk['properties']['diskSizeGB'] ?? 0);
        if (!in_array((string) $size, AzureList::diskSizes(), true) || $current < 1 || $size <= $current
            || ($disk['properties']['provisioningState'] ?? '') !== 'Succeeded'
            || strcasecmp($disk['managedBy'] ?? '', $server->request_url) !== 0) {
            throw new \InvalidArgumentException('请核对当前系统盘、挂载状态与扩容大小');
        }
        return [$path, $current];
    }

    public static function virtualMachinesRedisk(int $size, $server, Client $client, string $originalPath): array
    {
        [$path] = self::expandableDisk($size, $server, $client);
        if (strcasecmp($path, $originalPath) !== 0) {
            throw new \RuntimeException('系统盘已变更');
        }
        $url = self::managedDiskUrl($path, $server);
        self::patchSize($server, $client, $url, ['diskSizeGB' => $size]);
        return self::awaitSize(
            fn() => self::readDisk($server, $client, $url),
            fn($properties) => (int) ($properties['diskSizeGB'] ?? 0) === $size
        );
    }

    public static function validQuotaTarget($account, $location): bool
    {
        return is_string($location) && isset(AzureList::locations()[$location])
            && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', (string) $account->az_sub_id) === 1;
    }

    public static function getQuota($account, $location, ?Client $client = null)
    {
        if (!self::validQuotaTarget($account, $location)) {
            throw new \InvalidArgumentException('配额查询地区或订阅 ID 无效');
        }
        $url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id
            . '/providers/Microsoft.Capacity/resourceProviders/Microsoft.Compute/locations/' . $location
            . '/serviceLimits?' . self::apiVersion(self::CAPACITY_API_VERSION);

        $client = $client ?? self::createAccountClient($account);
        return ['value' => self::collection($client, $account->id, $url)];
    }

    public static function getDisks($server, ?Client $client = null)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/compute/disks/get

        $vm_details = json_decode($server->vm_details, true);
        $client = $client ?? self::createAccountClient($server->account_id);
        $path = $vm_details['properties']['storageProfile']['osDisk']['managedDisk']['id'] ?? '';
        if ($path !== '') {
            return self::readDisk($server, $client, self::managedDiskUrl($path, $server));
        }
        $disk_name = $vm_details['properties']['storageProfile']['osDisk']['name'] ?? '';
        if (!preg_match('/^[a-z0-9_][a-z0-9_.-]{0,79}$/iD', $disk_name)) {
            throw new \InvalidArgumentException('系统盘名称不可用');
        }

        $url = 'https://management.azure.com/subscriptions/' . $server->at_subscription_id . '/resourceGroups/' . $server->resource_group . '/Providers/Microsoft.Compute/disks/' . $disk_name . '?' . self::apiVersion(self::DISK_API_VERSION);

        return self::readDisk($server, $client, $url);
    }

    private static function readDisk($server, Client $client, string $url): array
    {
        $result = $client->get($url, [
            'headers' => self::getToken($server->account_id, true, $client),
            'allow_redirects' => false,
        ]);
        $disk = json_decode((string) $result->getBody(), true);
        if ($result->getStatusCode() !== 200 || !is_array($disk['properties'] ?? null)) {
            throw new \RuntimeException('无法读取托管系统盘');
        }
        return $disk;
    }

    public static function getResourceSkusList($client, $account, $location)
    {
        // https://docs.microsoft.com/zh-cn/rest/api/compute/resource-skus/list

        if (!preg_match('/^[a-z0-9]+$/iD', $location)) {
            throw new \InvalidArgumentException('Azure 地区无效');
        }
        $url = 'https://management.azure.com/subscriptions/' . $account->az_sub_id
            . '/providers/Microsoft.Compute/skus?api-version=2021-07-01&$filter='
            . rawurlencode("location eq '$location'");

        return ['value' => self::collection($client, $account->id, $url)];
    }

    /** Follow ARM pagination before checking name collisions or reconciling the local cache. */
    private static function collection($client, $accountId, string $url): array
    {
        $rows = [];
        $headers = self::getToken($accountId, true, $client);
        $base = explode('?', $url, 2)[0];
        for ($page = 0; $page < 100; ++$page) {
            $result = $client->get($url, ['headers' => $headers, 'allow_redirects' => false]);
            $data = json_decode((string) $result->getBody(), true);
            if (!is_array($data['value'] ?? null)) {
                throw new \RuntimeException('Azure 列表响应格式异常，请刷新重试');
            }
            foreach ($data['value'] as $row) {
                $rows[] = $row;
            }
            if (empty($data['nextLink'])) {
                return $rows;
            }
            $url = $data['nextLink'];
            if (!is_string($url) || strcasecmp(rtrim(explode('?', $url, 2)[0], '/'), $base) !== 0) {
                throw new \RuntimeException('Azure 分页地址异常，请刷新重试');
            }
        }
        throw new \RuntimeException('Azure 列表超过 100 页，请缩小查询范围');
    }
}
