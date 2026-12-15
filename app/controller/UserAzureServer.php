<?php

namespace app\controller;

use app\controller\Ali;
use app\controller\AzureApi;
use app\controller\AzureList;
use app\controller\Tools;
use app\model\Azure;
use app\service\AzureVmOptions;
use app\model\AzureServer;
use app\model\AzureServerResize;
use app\model\Config;
use app\model\ControlRule;
use app\model\SshKey;
use app\model\Traffic;
use app\model\User;
use app\model\UserProxy;
use Carbon\Carbon;
use think\facade\View;
use think\helper\Str;

class UserAzureServer extends VmBase
{
    public function index()
    {
        $user = session('user_id');
        $rows = AzureServer::where('user_id', $user)->order('id', 'desc')
            ->field('id,account_id,account_email,name,user_remark,status,location,vm_size,vm_id,resource_group,ip_address,ipv6_address,os_offer,os_sku,disk_size,updated_at,network_details')
            ->select()->toArray();
        foreach ($rows as &$row) {
            $addresses = [];
            $network = json_decode((string) $row['network_details'], true);
            foreach ($network['properties']['ipConfigurations'] ?? [] as $config) {
                $address = $config['properties']['publicIPAddress']['properties']['ipAddress'] ?? null;
                if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $addresses[] = $address;
                } elseif (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                    $row['ipv6_address'] = $address;
                }
            }
            $row['addresses'] = array_values(array_unique(array_filter(array_merge([$row['ip_address']], $addresses))));
            unset($row['network_details']);
        }
        unset($row);
        return $this->workspace('azure', [
            'accounts' => Azure::where('user_id', $user)->field('id,az_email as email')->order('id', 'desc')->select()->toArray(),
            'servers' => $rows,
            'can_sync' => Config::obtain('resolv_sync') && (int) $user === (int) Config::obtain('ali_whitelist'),
            'proxies' => UserProxy::where('user_id', $user)->where('enabled', 1)->field('id,name')->select()->toArray(),
        ]);
    }

    public function create()
    {
        $accounts = Azure::where('user_id', session('user_id'))
            ->where('az_sub_status', 'Enabled')
            ->order('id', 'desc')
            ->select();

        $traffic_rules = ControlRule::where('user_id', session('user_id'))
            ->select();

        $ssh_key = SshKey::where('user_id', session('user_id'))->find();

        $designated_id = (int) input('id');
        if ($designated_id !== 0) {
            $designated_account = Azure::where('user_id', session('user_id'))->where('az_sub_status', 'Enabled')->find($designated_id);
            if ($designated_account === null) {
                return View::fetch('../app/view/user/reject.html');
            }
            View::assign('designated_account', $designated_account);
        }

        $user = User::find(session('user_id'));
        $personalise = json_decode($user->personalise, true);
        if (!is_array($personalise)) {
            $personalise = json_decode(AzureList::defaultPersonalise(), true);
        }
        unset($personalise['vm_default_credentials']);
        if (($personalise['vm_size'] ?? '') === '' || ($personalise['vm_size'] ?? '') === 'Standard_B2s') {
            $personalise['vm_size'] = 'Standard_D2s_v3';
        }

        View::assign([
            'ssh_key' => $ssh_key,
            'accounts' => $accounts,
            'personalise' => $personalise,
            'traffic_rules' => $traffic_rules,
            'images' => AzureList::images(),
            'disk_sizes' => AzureList::diskSizes(),
            'locations' => AzureList::locations(),
            'proxies' => $this->getProxies(),
        ]);
        return View::fetch('../app/view/user/azure/server/create.html');
    }

    public function update($uuid)
    {
        $server = AzureServer::where('user_id', session('user_id'))
            ->where('vm_id', $uuid)
            ->find();

        if (!$server) {
            return json(Tools::msg('0', '保存失败', '服务器未找到'));
        }
        $rule = input('traffic_rule/d', 0);
        if ($rule && !ControlRule::where('user_id', session('user_id'))->find($rule)) {
            return json(Tools::msg('0', '保存失败', '流量规则不可用'));
        }
        $server->rule = $rule;
        $server->save();
        return json(Tools::msg('1', '保存结果', '保存成功'));
    }

    /**
     * 把 nyanpass 被控端的非交互安装命令拼进开机脚本（cloud-init customData）。
     * 三个交互项用 printf 预填：节点名取主机名、环境优化 y、工具安装 y。
     */
    private static function buildNyanpassScript(string $user_script, string $token, string $url): string
    {
        // 去掉用户脚本可能自带的 shebang，避免与下方重复
        $user_body = preg_replace('/^#!.*\R/', '', $user_script);

        $script = "#!/bin/bash\n"
            . "# === nyanpass 被控端自动安装 (azpanel) ===\n"
            . "curl -fLSs https://dl.nyafw.com/download/nyanpass-install.sh -o /tmp/nyanpass-install.sh\n"
            . "printf '%s\\ny\\ny\\n' \"\$(hostname)\" | bash /tmp/nyanpass-install.sh rel_nodeclient \"-t " . $token . " -u " . $url . "\"\n";

        if (trim((string) $user_body) !== '') {
            $script .= "# === 用户自定义脚本 ===\n" . $user_body . "\n";
        }

        return $script;
    }

    public function save()
    {
        $csrf = session('cloud_csrf');
        if (!$this->request->isPost() || !$csrf || !hash_equals($csrf, (string) $this->request->header('X-Cloud-Csrf', ''))) {
            return json(Tools::msg('0', '创建失败', '页面已过期，请刷新重试'), 403);
        }
        $vm_name = input('vm_name/s');
        $vm_remark = input('vm_remark/s');
        $vm_user = input('vm_user/s');
        $vm_passwd = input('vm_passwd/s');
        $vm_script = input('vm_script/s');
        $vm_location = input('vm_location/s');
        $vm_size = input('vm_size/s');
        $vm_image = input('vm_image/s');
        $task_uuid = input('task_uuid/s');
        $vm_account = (int) input('vm_account/s');
        $vm_disk_size = (int) input('vm_disk_size/s');
        $vm_ssh_key = (int) input('vm_ssh_key/s');
        $vm_traffic_rule = (int) input('vm_traffic_rule/s');
        $create_check = (int) input('create_check/s');
        $create_ipv6 = (bool) input('create_ipv6/s');
        $nyanpass_enable = (bool) input('nyanpass_enable/s');
        $nyanpass_token = trim((string) input('nyanpass_token/s'));
        $nyanpass_url = trim((string) input('nyanpass_url/s'));

        // 创建账户检查
        if ($vm_account <= 0) {
            return json(Tools::msg('0', '创建失败', '你还没有添加账户'));
        }

        $account = Azure::where('user_id', session('user_id'))->where('az_sub_status', 'Enabled')->find($vm_account);
        if (!$account) {
            return json(Tools::msg('0', '创建失败', '账户不可用，请同步订阅后再试'));
        }
        if (!isset(AzureList::locations()[$vm_location]) || !preg_match('/^Standard_[a-z0-9_-]+$/iD', $vm_size)
            || !in_array((string) $vm_disk_size, AzureList::diskSizes(), true)) {
            return json(Tools::msg('0', '创建失败', '请选择有效的地区、规格和系统盘容量'));
        }
        $windows = str_starts_with($vm_image, 'Win');
        try {
            $options = new AzureVmOptions($this->request->post(), $windows);
        } catch (\InvalidArgumentException $e) {
            return json(Tools::msg('0', '创建失败', $e->getMessage()));
        }
        $publicKey = null;
        if ($vm_ssh_key !== 0) {
            $key = SshKey::where('user_id', session('user_id'))->find($vm_ssh_key);
            if (!$key || !$key->public_key || $windows) {
                return json(Tools::msg('0', '创建失败', '请为 Linux 选择当前账户的 SSH 公钥，Windows 请使用密码'));
            }
            $publicKey = $key->public_key;
        } elseif (input('vm_use_default/s') === '1') {
            $settings = json_decode(User::where('id', session('user_id'))->value('personalise'), true);
            $vm_passwd = $settings['vm_default_credentials'] ?? '';
        }
        if ($vm_traffic_rule && !ControlRule::where('user_id', session('user_id'))->find($vm_traffic_rule)) {
            return json(Tools::msg('0', '创建失败', '流控规则不可用，请重新选择'));
        }
        if ($windows && ($nyanpass_enable || trim((string) $vm_script) !== '')) {
            return json(Tools::msg('0', '创建失败', 'Windows 暂不支持 Linux 初始化脚本'));
        }

        // 虚拟机用户名与密码检查
        $prohibit_user = ['root', 'Admin', 'admin', 'centos', 'debian', 'ubuntu', 'administrator', 'test'];
        if (!preg_match('/^[a-zA-Z0-9]+$/', $vm_user) || in_array($vm_user, $prohibit_user)) {
            return json(Tools::msg('0', '创建失败', '用户名只允许使用大小写字母与数字的组合，且不能使用常见用户名'));
        }

        $vm_passwd = (string) $vm_passwd;
        $uppercase = preg_match('@[A-Z]@', $vm_passwd);
        $lowercase = preg_match('@[a-z]@', $vm_passwd);
        $number = preg_match('@[0-9]@', $vm_passwd);

        if (!$vm_ssh_key && (!$uppercase || !$lowercase || !$number || strlen($vm_passwd) < 12 || strlen($vm_passwd) > 72)) {
            return json(Tools::msg('0', '创建失败', '密码需 12–72 位，包含大小写字母和数字'));
        }

        if ($vm_remark === '') {
            $vm_remark = $vm_name;
        }

        // 虚拟机名称与备注检查
        $names = array_map('trim', explode(',', $vm_name));
        $remarks = array_map('trim', explode(',', $vm_remark));

        $vm_number = count($names);
        if (count(array_unique(array_map('strtolower', $names))) !== $vm_number || count($remarks) !== $vm_number) {
            return json(Tools::msg('0', '创建失败', '名称不可重复，备注数量须与名称一致'));
        }

        // 虚拟机名称检查
        foreach ($names as $name) {
            if ($name === '') {
                return json(Tools::msg('0', '创建失败', '虚拟机名称不能为空'));
            }

            if (!preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,62}[a-zA-Z0-9])?$/D', $name)) {
                return json(Tools::msg('0', '创建失败', '名称最多 64 位，首尾为字母或数字，中间可含连字符'));
            }
            if ($windows && (strlen($name) > 15 || ctype_digit($name))) {
                return json(Tools::msg('0', '创建失败', 'Windows 名称最多 15 位，且不能为纯数字'));
            }
        }

        foreach ($remarks as $remark) {
            if ($remark === '') {
                return json(Tools::msg('0', '创建失败', '虚拟机备注不能为空'));
            }
        }

        // 可选：开机自动安装 nyanpass 被控端，拼进自定义脚本
        if ($nyanpass_enable) {
            if (!preg_match('/^[0-9a-fA-F-]{8,64}$/', $nyanpass_token)) {
                return json(Tools::msg('0', '创建失败', 'nyanpass 通信密钥(token)格式不正确'));
            }
            if (!preg_match('#^https?://[A-Za-z0-9.\-_/:]+$#', $nyanpass_url)) {
                return json(Tools::msg('0', '创建失败', 'nyanpass 面板地址(url)格式不正确'));
            }
            $vm_script = self::buildNyanpassScript((string) $vm_script, $nyanpass_token, $nyanpass_url);
        }

        // 其他项目检查
        if (strlen((string) $vm_script) > 65535) {
            return json(Tools::msg('0', '创建失败', '自定义脚本超过 65535 字节'));
        }
        $vm_script = empty($vm_script) ? null : base64_encode($vm_script);
        $images = AzureList::images();
        if ($vm_image === '' || !isset($images[$vm_image])) {
            return json(Tools::msg('0', '创建失败', '请选择有效的系统镜像'));
        }

        $image_info = $images[$vm_image];
        if (Str::contains($vm_image, 'Win') && !Str::contains($image_info['sku'], 'smalldisk') && $vm_disk_size < '127') {
            return json(Tools::msg('0', '创建失败', '此 Windows 系统镜像要求硬盘大小不低于 127 GB'));
        }

        // 记录创建参数
        $params = [
            'account' => [
                'id' => $account->id,
                'status' => $account->az_sub_status,
                'type' => $account->az_sub_type,
                'email' => $account->az_email,
                'check' => $create_check === 1 ? true : false,
            ],
            'server' => [
                'name' => $vm_name,
                'mark' => $vm_remark,
                'count' => $vm_number,
                'disk_size' => $vm_disk_size,
                'user' => $vm_user,
                'image' => $vm_image,
                'location' => $vm_location,
                'size' => $vm_size,
                'has_script' => $vm_script !== null,
                'ipv6' => $create_ipv6,
            ],
        ];

        // 创建http会话：默认(account/未传)跟随账号绑定代理，页面显式选择其他来源时以选择为准
        try {
            $proxy_mode = trim((string) input('proxy_mode/s', ''));
            if ($proxy_mode === 'manual' && !trim((string) input('socks5_address/s'))) {
                throw new \InvalidArgumentException('请填写手动代理地址');
            }
            if ($proxy_mode === '' || $proxy_mode === 'account') {
                $proxy_url = ProxyController::getProxyUrlForAccount($account);
                $proxy_label = ProxyController::getProxyLabelForAccount($account);
            } else {
                $proxy_url = ProxyController::getProxyUrlFromInputOrDefault();
                $proxy_label = ProxyController::getProxyLabelFromInput();
            }
            $client = ProxyController::createGuzzleClient($proxy_url, [], false);
        } catch (\Exception $e) {
            return json(Tools::msg('0', '创建失败', self::exceptionMessage($e)));
        }

        $params['proxy'] = [
            'source' => $proxy_label,
            'enabled' => $proxy_url !== null,
        ];

        $task_id = UserTask::create(session('user_id'), '创建虚拟机', $params, $task_uuid);
        UserTask::update($task_id, 0, '请求代理：' . $proxy_label);

        // Never put credentials, scripts or user-provided tags in task history.
        $vm_config = [
            'vm_size' => $vm_size,
            'vm_disk_size' => $vm_disk_size,
            'vm_user' => $vm_user,
            'vm_passwd' => $vm_passwd,
            'vm_script' => $vm_script,
            'vm_ssh_key' => $vm_ssh_key,
            'vm_public_key' => $publicKey,
            'options' => $options,
        ];
        $submitted = [];
        try {
            return $this->provision($task_id, $account, $client, $vm_config, $names, $remarks,
                $vm_location, $vm_image, $vm_traffic_rule, $create_ipv6, $create_check, $submitted);
        } catch (\Throwable $e) {
            $message = self::exceptionMessage($e) . ' 请先核对资源组，未完成部署的磁盘和公网 IP 可能继续计费。';
            if ($submitted) {
                $message = '已提交 ' . implode('、', array_keys($submitted)) . '。请同步并核对云端状态，避免重复创建。' . $message;
            }
            UserTask::end($task_id, true, ['msg' => $message]);
            return json(Tools::msg('0', '创建失败', $message));
        }
    }

    private function provision($task_id, $account, $client, array $vm_config, array $names, array $remarks,
        string $vm_location, string $vm_image, int $vm_traffic_rule, bool $create_ipv6, int $create_check, array &$submitted)
    {
        $options = $vm_config['options'];
        $vm_size = $vm_config['vm_size'];
        $vm_number = count($names);
        $progress = 0;
        $steps = $vm_number * ($create_ipv6 ? 8 : 7) + 6;
        if ($account->reg_capacity === 0) {
            ++$steps;
            UserTask::update($task_id, (++$progress / $steps), '正在注册 Microsoft.Capacity');
            AzureApi::registerMainAzureProviders($client, $account, 'Microsoft.Capacity');
        }

        if ($account->providers_register === 0) {
            ++$steps;
            UserTask::update($task_id, (++$progress / $steps), '正在注册 Microsoft.Compute 与 Microsoft.Network');
            AzureApi::registerMainAzureProviders($client, $account, 'Microsoft.Compute');
            AzureApi::registerMainAzureProviders($client, $account, 'Microsoft.Network');

            $account->providers_register = 1;
            $account->save();
        }

        UserTask::update($task_id, (++$progress / $steps), '正在检查订阅状态');
        try {
            $sub_info = AzureApi::getAzureSubscription($account->id, $client); // array
        } catch (\Exception $e) {
            UserTask::end($task_id, true, ['msg' => self::exceptionMessage($e)]);
            return json(Tools::msg('0', '创建失败', self::exceptionMessage($e)));
        }
        $subscription = UserAzure::findAzureSubscription($sub_info, $account->az_sub_id);
        if (($subscription['state'] ?? null) !== 'Enabled') {
            UserTask::end($task_id, true, json_encode(
                ['msg' => 'This subscription is disabled and therefore marked as read only.']
            ), true);
            return json(Tools::msg('0', '创建失败', '订阅状态被设置为 Disabled 或 Warned'));
        }

        UserTask::update($task_id, (++$progress / $steps), '正在检查订阅可用资源列表');
        $limits = AzureApi::getResourceSkusList($client, $account, $vm_location);
        $size_family = null;
        $single_size_core = (int) (AzureList::sizes()[$vm_size]['cpu'] ?? 1);
        $matched = false;
        foreach ($limits['value'] as $limit) {
            if ($limit['name'] === $vm_size && $limit['resourceType'] === 'virtualMachines') {
                $matched = true;
                $options->checkSku($limit);
                if (self::hasSkuRestrictionForLocation($limit, $vm_location)) {
                    $message = $vm_size . ' 当前在 ' . $vm_location . ' 不可用，请换一个规格或地区。Azure 原因：' . self::skuRestrictionMessage($limit);
                    UserTask::end($task_id, true, json_encode(['msg' => $message]), true);
                    return json(Tools::msg('0', '创建失败', $message));
                }
                foreach ($limit['capabilities'] ?? [] as $capability) {
                    if (($capability['name'] ?? '') === 'vCPUs') {
                        $single_size_core = (int) $capability['value'];
                    }
                }
                $generation = self::imageGeneration($vm_image);
                if (!self::supportsHyperVGeneration($limit, $generation)) {
                    throw new \InvalidArgumentException('此规格与镜像代系不兼容，请重新加载规格');
                }
                $size_family = $limit['family'] ?? null;
            }
        }

        if (!$matched) {
            throw new \InvalidArgumentException('没有找到所选规格，请重新加载地区可用列表');
        }

        // Existing resource groups can be reused, but VM and dedicated network resources cannot.
        UserTask::update($task_id, (++$progress / $steps), '正在检查同名虚拟机');
        $virtual_machines = AzureApi::readAzureVirtualMachinesList($account->id, $account->az_sub_id, $client);
        foreach ($virtual_machines as $virtual_machine) {
            foreach ($names as $name) {
                $resource_group_name = Str::lower($name . '_group');
                $params = explode('/', $virtual_machine['id']);
                $vm_resource_group = Str::lower($params['4'] ?? '');
                if (Str::lower($virtual_machine['name']) === Str::lower($name) && $vm_resource_group === $resource_group_name) {
                    $message = 'Azure 中已存在同名虚拟机，请修改虚拟机名称 ' . $name;
                    UserTask::end($task_id, true, json_encode(['msg' => $message]), true);
                    return json(Tools::msg('0', '创建失败', $message));
                }
            }
        }

        // 核心数检查
        UserTask::update($task_id, (++$progress / $steps), '正在检查配额');
        if ($create_check === 1) {
            try {
                $sizes = AzureList::sizes();
                $quotas = AzureApi::getQuota($account, $vm_location, $client);
                $cores_total = (int) ($sizes[$vm_size]['cpu'] ?? $single_size_core) * $vm_number;

                foreach ($quotas['value'] as $quota) {
                    if ($quota['properties']['name']['value'] === 'cores') {
                        $quota_usage = $quota['properties']['currentValue'];
                        $quota_limit = $quota['properties']['limit'];
                        $account->reg_capacity = 1;
                        $account->save();
                    }
                    if ($size_family !== null && $quota['properties']['name']['value'] === $size_family) {
                        $size_quota_usage = $quota['properties']['currentValue'];
                        $size_quota_limit = $quota['properties']['limit'];
                    }
                }

                if (isset($quota_usage) && $cores_total + $quota_usage > $quota_limit) {
                    UserTask::update($task_id, ($progress / $steps), '预检查提示订阅核心配额可能不足，继续以 Azure 实际创建结果为准');
                }
                if (isset($size_quota_usage) && $cores_total + $size_quota_usage > $size_quota_limit) {
                    UserTask::update($task_id, ($progress / $steps), '预检查提示规格族配额可能不足，继续以 Azure 实际创建结果为准');
                }
            } catch (\Exception $e) {
                // Azure quota pre-check can lag behind Portal availability. Continue and let ARM create return the final result.
            }
        }

        foreach ($names as $vm_name) {
            // default value
            $ipv6 = false;
            $security_group_id = '';
            // name settings
            $vm_ipv4_name = $vm_name . '_ipv4';
            $vm_ipv6_name = $vm_name . '_ipv6';
            $security_group_name = $vm_name . '_security';
            $vm_resource_group_name = $vm_name . '_group';
            $vm_virtual_network_name = $vm_name . '_vnet';

            // 创建资源组
            sleep(1);
            UserTask::update($task_id, (++$progress / $steps), '创建或复用资源组 ' . $vm_resource_group_name);
            AzureApi::createAzureResourceGroup(
                $client,
                $account,
                $vm_resource_group_name,
                $vm_location
            );

            // 创建网络安全组
            UserTask::update($task_id, (++$progress / $steps), '在资源组 ' . $vm_resource_group_name . ' 中创建或复用网络安全组');
            sleep(2);
            $security_group_id = AzureApi::createNetworkSecurityGroups(
                $client,
                $account,
                $vm_resource_group_name,
                $vm_location,
                $security_group_name,
                $options
            );

            // 创建虚拟网络
            UserTask::update($task_id, (++$progress / $steps), '在资源组 ' . $vm_resource_group_name . ' 中创建或复用虚拟网络');
            AzureApi::createAzureVirtualNetwork(
                $client,
                $account,
                $vm_virtual_network_name,
                $vm_resource_group_name,
                $vm_location,
                $create_ipv6
            );

            // 创建子网
            sleep(3);
            UserTask::update($task_id, (++$progress / $steps), '在虚拟网络 ' . $vm_virtual_network_name . ' 中创建或复用子网');
            $subnets = AzureApi::createAzureVirtualNetworkSubnets(
                $client,
                $account,
                $vm_virtual_network_name,
                $vm_resource_group_name,
                $vm_location,
                $create_ipv6
            );

            // Existing resources must never be marked for automatic deletion with a new VM.
            AzureApi::checkVmNetworkNames($client, $account, $vm_name, $create_ipv6);
            // 创建公网ipv4地址
            sleep(2);
            UserTask::update($task_id, (++$progress / $steps), '在资源组 ' . $vm_resource_group_name . ' 中创建专用 IPv4 地址');
            $ipv4 = AzureApi::createAzurePublicNetworkIpv4(
                $client,
                $account,
                $vm_ipv4_name,
                $vm_resource_group_name,
                $vm_location,
                true
            );

            if ($create_ipv6) {
                // 创建公网ipv6地址
                UserTask::update($task_id, (++$progress / $steps), '在资源组 ' . $vm_resource_group_name . ' 中创建专用 IPv6 地址');
                sleep(2);
                $ipv6 = AzureApi::createAzurePublicNetworkIpv6(
                    $client,
                    $account,
                    $vm_ipv6_name,
                    $vm_resource_group_name,
                    $vm_location
                );
            }

            // 创建网络接口
            sleep(6);
            UserTask::update($task_id, (++$progress / $steps), '在资源组 ' . $vm_resource_group_name . ' 中创建专用网络接口');
            $interfaces = AzureApi::createAzureVirtualNetworkInterfaces(
                $client,
                $account,
                $vm_name,
                $ipv4,
                $ipv6,
                $subnets,
                $vm_location,
                $vm_size,
                $create_ipv6,
                $security_group_id
            );

            // 创建虚拟机
            sleep(2);
            UserTask::update($task_id, (++$progress / $steps), '在资源组 ' . $vm_resource_group_name . ' 中创建虚拟机');
            $vm_url = AzureApi::createAzureVm(
                $client,
                $account,
                $vm_name,
                $vm_config,
                $vm_image,
                $interfaces,
                $vm_location
            );
            $submitted[$vm_name] = $vm_url;
        }

        UserTask::update($task_id, (++$progress / $steps), '等待所有虚拟机启动');
        $pending = $submitted;
        $deadline = time() + 240;
        while ($pending && time() < $deadline) {
            sleep(3);
            foreach ($pending as $name => $url) {
                $status = AzureApi::getAzureVirtualMachineStatus($account->id, $url, $client);
                if (self::provisioningFailed($status)) {
                    throw new \RuntimeException($name . ' 部署失败，请检查 Azure 活动日志');
                }
                if (AzureApi::powerState($status) === 'PowerState/running') {
                    unset($pending[$name]);
                }
            }
        }
        AzureApi::getAzureVirtualMachines($account->id, $client);
        if ($pending) {
            throw new \RuntimeException('尚未确认启动的实例：' . implode('、', array_keys($pending)));
        }

        $syncDns = (int) session('user_id') === (int) Config::obtain('ali_whitelist')
            && Config::obtain('sync_immediately_after_creation');
        foreach ($names as $index => $name) {
            $server = AzureServer::where('user_id', session('user_id'))
                ->where('account_id', $account->id)
                ->where('resource_group', $name . '_group')
                ->where('name', $name)
                ->order('id', 'desc')
                ->find();
            if (!$server) {
                throw new \RuntimeException($name . ' 尚未同步到本地列表');
            }
            $server->user_remark = $remarks[$index];
            $server->rule = $vm_traffic_rule;
            $server->save();
            if ($syncDns) {
                try {
                    Ali::createOrUpdate($server->name, $server->ip_address);
                } catch (\Exception $e) {
                    UserTask::update($task_id, $progress / $steps, $name . ' DNS 同步失败');
                }
            }
        }

        UserTask::end($task_id, false);
        return json(Tools::msg('1', '创建结果', '创建成功'));
    }

    private static function provisioningFailed(array $view): bool
    {
        foreach ($view['statuses'] ?? [] as $status) {
            if (preg_match('~^ProvisioningState/(?:failed|cancelled|canceled)(?:/|$)~iD', $status['code'] ?? '')) {
                return true;
            }
        }
        return false;
    }

    public function read($id)
    {
        $server = AzureServer::where('user_id', session('user_id'))->find($id);
        if ($server === null) {
            return View::fetch('../app/view/user/reject.html');
        }

        $vm_sizes = AzureList::sizes();
        $disk_sizes = AzureList::diskSizes();
        $disk_tiers = AzureList::diskTiers();
        $traffic_rules = ControlRule::where('user_id', session('user_id'))->select();

        if ($server->disk_details === null) {
            try {
                $disk_response = AzureApi::getDisks($server, ProxyController::createGuzzleClient(self::proxyUrlForServer($server), [], false));
                $server->disk_details = json_encode($disk_response);
                $server->save();
            } catch (\Exception $e) {
                $server->disk_details = null;
            }
        }

        $vm_details = json_decode($server->vm_details, true);
        $disk_details = $server->disk_details === null ? null : json_decode($server->disk_details, true);
        $network_details = json_decode($server->network_details, true);
        $instance_details = json_decode($server->instance_details, true);
        $vm_disk_created = strtotime($instance_details['disks']['0']['statuses']['0']['time'] ?? 'now');
        $vm_disk_tier = is_array($disk_details) ? ($disk_details['properties']['tier'] ?? 'P4') : 'P4';

        $vm_dialog = json_encode($vm_details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $disk_dialog = json_encode($disk_details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $network_dialog = json_encode($network_details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $instance_dialog = json_encode($instance_details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        View::assign('server', $server);
        View::assign('vm_sizes', $vm_sizes);
        View::assign('disk_sizes', $disk_sizes);
        View::assign('disk_tiers', $disk_tiers);
        View::assign('vm_dialog', $vm_dialog);
        View::assign('vm_details', $vm_details);
        View::assign('disk_dialog', $disk_dialog);
        View::assign('vm_disk_tier', $vm_disk_tier);
        View::assign('disk_details', $disk_details);
        View::assign('traffic_rules', $traffic_rules);
        View::assign('network_dialog', $network_dialog);
        View::assign('vm_disk_created', $vm_disk_created);
        View::assign('network_details', $network_details);
        View::assign('instance_dialog', $instance_dialog);
        View::assign('instance_details', $instance_details);

        // 提取所有公网 IPv4 配置
        $network_ipv4_configs = [];
        $network_ipv6_config = null;
        if (isset($network_details['properties']['ipConfigurations'])) {
            foreach ($network_details['properties']['ipConfigurations'] as $config) {
                $is_v6 = isset($config['properties']['publicIPAddress']['properties']['publicIPAddressVersion'])
                    && $config['properties']['publicIPAddress']['properties']['publicIPAddressVersion'] === 'IPv6';
                if ($is_v6) {
                    $network_ipv6_config = $config;
                } elseif (isset($config['properties']['publicIPAddress']['properties']['ipAddress'])) {
                    $network_ipv4_configs[] = $config;
                }
            }
        }
        View::assign('network_ipv4_configs', $network_ipv4_configs);
        View::assign('network_ipv6_config', $network_ipv6_config);
        View::assign('proxies', $this->getProxies());
        return View::fetch('../app/view/user/azure/server/read.html');
    }

    private static function ownedVm($uuid)
    {
        return AzureServer::where('user_id', session('user_id'))->where('vm_id', $uuid)->find();
    }

    public function delete($uuid)
    {
        $server = self::ownedVm($uuid);
        if (!$server) {
            return json(Tools::msg('0', '移出失败', '服务器未找到'));
        }
        $server->delete();
        return json(Tools::msg('1', '移出结果', '已移出本地列表，云端实例仍然保留'));
    }

    public function destroy($uuid)
    {
        $server = self::ownedVm($uuid);
        if (!$server || !$server->name || $server->name !== input('confirm/s', '')) {
            return json(Tools::msg('0', '删除失败', '请核对账户和虚拟机名称'));
        }
        try {
            $client = ProxyController::createGuzzleClient(self::proxyUrlForServer($server), [], false);
            AzureApi::deleteVirtualMachine($server, $client);
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '删除失败', '请检查云端资源状态、代理及删除权限'));
        }
        $server->status = 'PowerState/deleting';
        $server->save();
        return json(Tools::msg('1', '删除请求已提交', '请刷新状态确认云端删除结果，保留的关联资源可能继续计费'));
    }

    public function remark($uuid)
    {
        $server = self::ownedVm($uuid);
        $remark = trim(input('remark/s', ''));
        if (!$server || mb_strlen($remark) > 1000) {
            return json(Tools::msg('0', '修改失败', '服务器不存在或备注超过 1000 字'));
        }
        $server->user_remark = $remark;
        $server->save();
        return json(Tools::msg('1', '修改结果', '备注已保存'));
    }

    private static function proxyUrlForServer($server): ?string
    {
        $account = Azure::where('user_id', session('user_id'))->find($server->account_id);
        if (!$account) {
            throw new \InvalidArgumentException('关联账户不可用');
        }
        $mode = input('proxy_mode/s', 'account');
        if (!request()->isGet() && preg_match('/^(none|default|pool:[1-9]\d*)$/D', $mode)) {
            return ProxyController::getProxyUrlFromInputOrDefault();
        }
        return ProxyController::getProxyUrlForAccount($account);
    }

    private static function recordSizeChange(AzureServer $server, string $before, string $after): void
    {
        $log = new AzureServerResize();
        $log->user_id = session('user_id');
        $log->vm_id = $server->vm_id;
        $log->before_size = $before;
        $log->after_size = $after;
        $log->created_at = time();
        $log->save();
    }

    public function resize($uuid)
    {
        $size = input('new_size/s', '');
        $server = self::ownedVm($uuid);
        if (!$server || !isset(AzureList::sizes()[$size]) || $size === $server->vm_size) {
            return json(Tools::msg('0', '变配失败', '请核对服务器并选择其他支持的规格'));
        }
        try {
            $client = ProxyController::createGuzzleClient(self::proxyUrlForServer($server), [], false);
            $vm = AzureApi::virtualMachinesResize($size, $server, $client);
            $before = $server->vm_size;
            $server->vm_size = $size;
            $server->vm_details = json_encode($vm);
            $server->save();
            self::recordSizeChange($server, $before, $size);
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '变配未确认', '请在 Azure 核对任务、实例规格及费用，再同步实例。请勿重复提交。'));
        }
        return json(Tools::msg('1', '变配结果', '变配成功'));
    }

    private function awaitPowerState(AzureServer $server, $client, string $expected): void
    {
        for ($attempt = 0; $attempt < 60; ++$attempt) {
            sleep(2);
            $view = AzureApi::getAzureVirtualMachineStatus($server->account_id, $server->request_url, $client);
            if (self::provisioningFailed($view)) {
                throw new \RuntimeException('虚拟机状态变更失败');
            }
            if (AzureApi::powerState($view) === $expected) {
                $server->status = $expected;
                $server->save();
                return;
            }
        }
        throw new \RuntimeException('等待虚拟机状态超时，请检查云端状态后再继续');
    }

    public function redisk($uuid)
    {
        $size = input('new_disk/s', '');
        $taskUuid = input('task_uuid/s', '');
        $server = self::ownedVm($uuid);
        if (!$server || !in_array($size, AzureList::diskSizes(), true) || (int) $size <= (int) $server->disk_size) {
            return json(Tools::msg('0', '扩容失败', '请核对服务器并选择大于当前系统盘的容量'));
        }
        try {
            $client = ProxyController::createGuzzleClient(self::proxyUrlForServer($server), [], false);
            [$diskPath, $original] = AzureApi::expandableDisk((int) $size, $server, $client);
            $view = AzureApi::getAzureVirtualMachineStatus($server->account_id, $server->request_url, $client);
            $power = AzureApi::powerState($view);
            if (self::provisioningFailed($view) || !in_array($power, ['PowerState/running', 'PowerState/stopped', 'PowerState/deallocated'], true)) {
                throw new \RuntimeException('当前状态不允许调整系统盘');
            }
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '扩容失败', '未执行停机或扩容。请核对实例状态、托管系统盘及其实际大小。'));
        }

        $taskId = UserTask::create(session('user_id'), '扩容系统盘', [
            'vm_name' => $server->name, 'original_size' => $original, 'upgrade_size' => $size,
        ], $taskUuid);
        try {
            if ($power !== 'PowerState/deallocated') {
                UserTask::update($taskId, 0.25, '正在解除分配');
                AzureApi::virtualMachinesDeallocate($server->account_id, $server->request_url, $client);
                $this->awaitPowerState($server, $client, 'PowerState/deallocated');
            }
            UserTask::update($taskId, 0.5, '正在扩容并核对系统盘');
            $disk = AzureApi::virtualMachinesRedisk((int) $size, $server, $client, $diskPath);
            $server->disk_size = $size;
            $server->disk_details = json_encode($disk);
            $server->save();
            self::recordSizeChange($server, (string) $original, $size);

            if ($power === 'PowerState/running') {
                UserTask::update($taskId, 0.75, '正在恢复运行');
                AzureApi::manageVirtualMachine('start', $server->account_id, $server->request_url, $client);
                $this->awaitPowerState($server, $client, 'PowerState/running');
                $network = AzureApi::getAzureNetworkInterfacesDetails($server->account_id, $server->network_interfaces, $server->resource_group, $server->at_subscription_id, $client);
                $server->network_details = json_encode($network);
                $server->ip_address = $network['properties']['ipConfigurations'][0]['properties']['publicIPAddress']['properties']['ipAddress'] ?? 'null';
                $server->save();
            }
        } catch (\Throwable $e) {
            $message = '实例可能已停机或完成扩容。请先在 Azure 核对系统盘大小、费用、电源状态和公网地址，勿重复提交。';
            UserTask::end($taskId, true, ['msg' => $message]);
            return json(Tools::msg('0', '扩容流程未完成', $message));
        }
        UserTask::end($taskId, false);
        return json(Tools::msg('1', '扩容结果', '系统盘已扩容，请核对系统内的分区和文件系统容量。'));
    }

    public function status($action, $uuid)
    {
        $server = AzureServer::where('user_id', session('user_id'))
            ->where('vm_id', $uuid)
            ->find();
        if ($server === null) {
            return json(Tools::msg('0', '操作失败', '服务器未找到'));
        }

        try {
            $proxy_url = self::proxyUrlForServer($server);
            $client = ProxyController::createGuzzleClient($proxy_url, [], false);
            AzureApi::manageVirtualMachine($action, $server->account_id, $server->request_url, $client);
        } catch (\Exception $e) {
            return json(Tools::msg('0', '操作失败', '请核对账户权限、实例状态与网络连接'));
        }

        return json(Tools::msg('1', '执行结果', '操作已提交，请稍后刷新云端状态'));
    }

    public static function refresh($uuid)
    {
        $server = self::ownedVm($uuid);
        if (!$server) {
            return json(Tools::msg('0', '刷新失败', '服务器未找到'));
        }
        try {
            $client = ProxyController::createGuzzleClient(self::proxyUrlForServer($server), [], false);
            $view = AzureApi::getAzureVirtualMachineStatus($server->account_id, $server->request_url, $client);
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            if ($e->getCode() === 404 && $server->status === 'PowerState/deleting') {
                $server->delete();
                return json(['status' => 1, 'removed' => true, 'content' => '云端已删除该实例']);
            }
            return json(Tools::msg('0', '刷新失败', '请检查云端实例、账户及查询权限'));
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '刷新失败', '无法连接云账户，请检查代理和授权'));
        }
        foreach ($view['statuses'] ?? [] as $item) {
            if (str_starts_with($item['code'] ?? '', 'PowerState/')) {
                $server->status = $item['code'];
                $server->updated_at = time();
                $server->save();
                return json(['status' => 1, 'power' => $server->status, 'content' => '状态已刷新']);
            }
        }
        return json(Tools::msg('0', '刷新失败', '云端尚未返回电源状态，请稍后重试'));
    }

    public function change($uuid)
    {
        $count = 0;
        $steps = 7;
        $task_uuid = input('task_uuid/s');
        $server = self::ownedVm($uuid);
        if (!$server) {
            return json(Tools::msg('0', '更换失败', '服务器未找到'));
        }
        $params = [
            'vm_name' => $server->name,
            'original_ip' => $server->ip_address,
        ];
        $task_id = UserTask::create(session('user_id'), '更换公网地址', $params, $task_uuid);

        try {
            $proxy_url = self::proxyUrlForServer($server);
            $client = ProxyController::createGuzzleClient($proxy_url, [], false);

            UserTask::update($task_id, (++$count / $steps), "正在检查 {$server->name} 归属订阅状态");
            $sub_info = AzureApi::getAzureSubscription($server->account_id, $client);
            if ((UserAzure::findAzureSubscription($sub_info, $server->at_subscription_id)['state'] ?? null) !== 'Enabled') {
                UserTask::end($task_id, true, json_encode(
                    ['msg' => 'This subscription is disabled and therefore marked as read only.']
                ), true);
                return json(Tools::msg('0', '更换失败', '订阅状态被设置为 Disabled 或 Warned'));
            }

            $account = Azure::where('user_id', session('user_id'))->find($server->account_id);
            if (!$account) {
                throw new \RuntimeException('关联账户不可用');
            }
            $resource_group = $server->resource_group;

            UserTask::update($task_id, (++$count / $steps), '正在检查网络接口');
            $network_details = AzureApi::getAzureNetworkInterfacesDetails(
                $server->account_id,
                $server->network_interfaces,
                $resource_group,
                $server->at_subscription_id,
                $client
            );

            // The NIC update preserves the current security group, including a deliberate absence.
            ++$count;
            UserTask::update($task_id, (++$count / $steps), '正在创建新的 IPv4 地址');
            $new_ip_id = AzureApi::createAzurePublicNetworkIpv4(
                $client,
                $account,
                Str::substr($server->name, 0, 54) . '_ip4c_' . date('ymdHis'),
                $resource_group,
                $server->location,
                true
            );

            UserTask::update($task_id, (++$count / $steps), '正在替换主 IPv4 地址');
            sleep(5);
            $old_ip_id = AzureApi::replacePrimaryNetworkInterfaceIpv4(
                $client,
                $account,
                $resource_group,
                $server->network_interfaces,
                $new_ip_id,
                $server->location
            );

            UserTask::update($task_id, (++$count / $steps), '正在删除旧 IPv4 地址');
            sleep(3);
            AzureApi::deleteAzureResourceById($client, $account, $old_ip_id);

            UserTask::update($task_id, (++$count / $steps), '正在获取更新后的网络信息');
            $network_details = AzureApi::getAzureNetworkInterfacesDetails(
                $server->account_id,
                $server->network_interfaces,
                $resource_group,
                $server->at_subscription_id,
                $client
            );
            $server->network_details = json_encode($network_details);
            $server->ip_address = $network_details['properties']['ipConfigurations']['0']['properties']['publicIPAddress']['properties']['ipAddress'] ?? 'null';
            $server->save();

            if ((int) session('user_id') === (int) Config::obtain('ali_whitelist')) {
                if (Config::obtain('sync_immediately_after_creation')) {
                    try {
                        Ali::createOrUpdate($server->name, $server->ip_address);
                    } catch (\Exception $e) {
                        // DNS sync failure should not roll back the IP change.
                    }
                }
            }

            UserTask::end($task_id, false);
            return json(Tools::msg('1', '更换结果', '更换成功'));
        } catch (\Exception $e) {
            UserTask::end($task_id, true, ['msg' => self::exceptionMessage($e)]);
            return json(Tools::msg('0', '更换失败', '请先在 Azure 核对网卡、原地址和新地址，未绑定的公网 IP 也可能继续计费。'));
        }

        // 同步解析
        if ((int) session('user_id') === (int) Config::obtain('ali_whitelist')) {
            if (Config::obtain('sync_immediately_after_creation')) {
                try {
                    Ali::createOrUpdate($server->name, $server->ip_address);
                } catch (\Exception $e) {
                    // ...
                }
            }
        }

        UserTask::end($task_id, false);
        return json(Tools::msg('1', '更换结果', '更换成功'));
    }

    public function addIpv4($uuid)
    {
        $count = 0;
        $steps = 8;
        $task_uuid = input('task_uuid/s');
        $server = AzureServer::where('user_id', session('user_id'))
            ->where('vm_id', $uuid)
            ->find();
        if ($server === null) {
            return json(Tools::msg('0', '增加失败', '服务器未找到'));
        }

        $params = [
            'vm_name' => $server->name,
        ];
        $task_id = UserTask::create(session('user_id'), '增加公网 IPv4 地址', $params, $task_uuid);

        try {
            $proxy_url = self::proxyUrlForServer($server);
            $client = ProxyController::createGuzzleClient($proxy_url, [], false);

            UserTask::update($task_id, (++$count / $steps), '正在检查订阅状态');
            $sub_info = AzureApi::getAzureSubscription($server->account_id, $client);
            if ((UserAzure::findAzureSubscription($sub_info, $server->at_subscription_id)['state'] ?? null) !== 'Enabled') {
                throw new \Exception('订阅状态被设置为 Disabled 或 Warned');
            }

            $account = Azure::where('user_id', session('user_id'))->find($server->account_id);
            if (!$account) {
                throw new \RuntimeException('关联账户不可用');
            }
            $resource_group = $server->resource_group;
            $new_ip_name = Str::substr($server->name, 0, 54) . '_ip4a_' . date('ymdHis');

            // Adding a public IP must not create an extra inbound rule.
            ++$count;
            UserTask::update($task_id, (++$count / $steps), '正在创建新的 IPv4 地址');
            $new_ip_id = AzureApi::createAzurePublicNetworkIpv4(
                $client,
                $account,
                $new_ip_name,
                $resource_group,
                $server->location,
                true
            );

            UserTask::update($task_id, (++$count / $steps), '正在等待 IPv4 地址就绪');
            sleep(5);

            UserTask::update($task_id, (++$count / $steps), '正在将新 IPv4 地址绑定到网络接口');
            $nic_name = $server->network_interfaces;
            $ip_config_name = 'ipconfiguraion_v4_add_' . date('ymdHis');
            AzureApi::addNetworkInterfaceIpConfiguration(
                $client,
                $account,
                $resource_group,
                $nic_name,
                $new_ip_id,
                $ip_config_name,
                $server->location
            );

            UserTask::update($task_id, (++$count / $steps), '正在获取更新后的网络信息');
            $network_details = AzureApi::getAzureNetworkInterfacesDetails(
                $server->account_id,
                $server->network_interfaces,
                $resource_group,
                $server->at_subscription_id,
                $client
            );
            $server->network_details = json_encode($network_details);
            $server->ip_address = $network_details['properties']['ipConfigurations']['0']['properties']['publicIPAddress']['properties']['ipAddress'] ?? $server->ip_address;
            $server->save();

            UserTask::update($task_id, (++$count / $steps), '正在重启虚拟机');
            AzureApi::manageVirtualMachine('restart', $server->account_id, $server->request_url, $client);

            UserTask::update($task_id, (++$count / $steps), '等待虚拟机恢复运行');
            $wait_count = 0;
            do {
                sleep(3);
                $vm_status = AzureApi::getAzureVirtualMachineStatus($server->account_id, $server->request_url, $client);
                $status = AzureApi::powerState($vm_status);
                $wait_count++;
            } while ($status !== 'PowerState/running' && $wait_count < 40);
            if ($status !== 'PowerState/running') {
                throw new \RuntimeException('未确认虚拟机恢复运行');
            }
        } catch (\Exception $e) {
            UserTask::end($task_id, true, ['msg' => self::exceptionMessage($e)]);
            return json(Tools::msg('0', '增加失败', '请先在 Azure 核对网卡和新地址，未绑定的公网 IP 也可能继续计费。'));
        }

        UserTask::end($task_id, false);
        return json(Tools::msg('1', '增加结果', '增加成功'));
    }

    private static function ownsPublicIpv4(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        \app\service\PublicEndpoint::resolve($ip);
        $servers = AzureServer::where('user_id', session('user_id'))->field('ip_address,network_details')->select();
        foreach ($servers as $server) {
            if ($server->ip_address === $ip) {
                return true;
            }
            $network = json_decode((string) $server->network_details, true);
            foreach ($network['properties']['ipConfigurations'] ?? [] as $config) {
                if (($config['properties']['publicIPAddress']['properties']['ipAddress'] ?? null) === $ip) {
                    return true;
                }
            }
        }
        return false;
    }

    public function check($ipv4)
    {
        try {
            if (!is_string($ipv4) || !self::ownsPublicIpv4($ipv4)) {
                return json(Tools::msg('0', '检查失败', '只能检查当前用户 Azure 实例的公网 IPv4'));
            }
            $client = ProxyController::createGuzzleClient();
            $response = $client->post('https://www.vps234.com/ipcheck/getdata/', [
                'form_params' => [
                    'idName' => 'itemblockid' . Tools::getUnixTimestamp(),
                    'ip' => $ipv4,
                ],
                'verify' => true, 'allow_redirects' => false, 'timeout' => 12,
            ]);
            $result = json_decode((string) $response->getBody(), true);
            $r = $result['data']['data'] ?? [];
            foreach (['innerICMP', 'innerTCP', 'outICMP', 'outTCP'] as $key) {
                if ($response->getStatusCode() !== 200 || !in_array($r[$key] ?? null, [true, false, 0, 1, '0', '1'], true)) {
                    throw new \RuntimeException('地址检查结果无效');
                }
            }
            $text = vsprintf(
                '<p>国内ICMP <span style="float: right; color: %s">%s</span></p>
                <p>国内TCP <span style="float: right; color: %s">%s</span></p>
                <div class="mdui-typo"><hr /></div>
                <p>国外ICMP <span style="float: right; color: %s">%s</span></p>
                <p>国外TCP <span style="float: right; color: %s">%s</span></p>',
                [
                    $r['innerICMP'] ? 'green' : 'red',
                    $r['innerICMP'] ? '正常' : '异常',
                    $r['innerTCP'] ? 'green' : 'red',
                    $r['innerTCP'] ? '正常' : '异常',
                    $r['outICMP'] ? 'green' : 'red',
                    $r['outICMP'] ? '正常' : '异常',
                    $r['outTCP'] ? 'green' : 'red',
                    $r['outTCP'] ? '正常' : '异常',
                ]
            );
            return json(Tools::msg('1', '检查结果', $text));
        } catch (\Exception $e) {
            return json(Tools::msg('0', '检查失败', '请核对实例公网 IPv4 和检测服务状态'));
        }
    }

    public function sync($uuid)
    {
        if ((int) session('user_id') !== (int) Config::obtain('ali_whitelist')) {
            return json(Tools::msg('0', '同步失败', '你不在权限白名单中'));
        }
        $server = self::ownedVm($uuid);
        if (!$server) {
            return json(Tools::msg('0', '同步失败', '服务器未找到'));
        }
        try {
            Ali::createOrUpdate($server->name, $server->ip_address);
        } catch (\Exception $e) {
            return json(Tools::msg('0', '同步失败', '请核对账户权限、实例状态与网络连接'));
        }

        return json(Tools::msg('1', '同步结果', '同步成功'));
    }

    public static function networkUsage(AzureServer $server, string $start, string $end): array
    {
        $data = AzureApi::getVirtualMachineStatistics($server, $start, $end, null, 'traffic');
        $totals = [];
        foreach ($data['value'] as $metric) {
            $name = $metric['name']['value'] ?? '';
            $values = array_filter(array_column($metric['timeseries'][0]['data'] ?? [], 'total'), 'is_numeric');
            if ($values) {
                $totals[$name] = round(array_sum($values) / 1e9, 2);
            }
        }
        if (!isset($totals['Network In Total'], $totals['Network Out Total'])) {
            throw new \RuntimeException('未取得进出流量，已跳过本次统计和控制');
        }
        return [$totals['Network In Total'], $totals['Network Out Total']];
    }

    public static function processGeneralData($array, $convert = false)
    {
        $text = '';

        if ($convert) {
            foreach ($array as $data) {
                $date = date('d日H时', strtotime($data['timeStamp']));
                $text .= '["' . $date . '", ' . round(round($data['average'] ?? '0', 2) / 1048576) . '],';
            }
        } else {
            foreach ($array as $data) {
                $date = date('d日H时', strtotime($data['timeStamp']));
                $text .= '["' . $date . '", ' . round($data['average'] ?? '0', 2) . '],';
            }
        }

        return $text;
    }

    public static function processNetworkData($array, $total = false)
    {
        $text = '';
        $usage = 0;

        foreach ($array as $data) {
            $date = date('d日H时', strtotime($data['timeStamp']));
            $bytes = round(($data['total'] ?? '0') / 1000000000, 2);
            $text .= '["' . $date . '", ' . $bytes . '],';
            $usage += $data['total'] ?? 0;
        }

        return $total === false ? $text : round($usage / 1e9, 2);
    }

    public function chart($id)
    {
        $gap = max(0, (int) input('gap', 0));
        $server = AzureServer::where('user_id', session('user_id'))->find($id);
        if (!$server) {
            return View::fetch('../app/view/user/reject.html');
        }
        $start = $stop = $chart_day = null;
        if ($gap > 0) {
            $midnight = Carbon::today()->subDays($gap - 1);
            $chart_day = $midnight->toDateString();
            $start = gmdate('Y-m-d\TH:i:s\Z', $midnight->timestamp);
            $stop = gmdate('Y-m-d\TH:i:s\Z', min(time(), $midnight->addDay()->timestamp));
        }
        $metrics = [];
        try {
            $client = ProxyController::createGuzzleClient(self::proxyUrlForServer($server), [], false);
            $statistics = AzureApi::getVirtualMachineStatistics($server, $start, $stop, $client);
            foreach ($statistics['value'] ?? [] as $metric) {
                $metrics[$metric['name']['value']] = $metric['timeseries'][0]['data'] ?? [];
            }
        } catch (\Throwable $e) {
            // Local traffic history is available even if the identity cannot read Monitor metrics.
        }
        $network_in_total = $metrics['Network In Total'] ?? [];
        $network_out_total = $metrics['Network Out Total'] ?? [];
        $percentage_cpu = $metrics['Percentage CPU'] ?? [];
        $cpu_credits = $metrics['CPU Credits Remaining'] ?? [];
        $available_memory = $metrics['Available Memory Bytes'] ?? [];
        View::assign('show_credits', AzureApi::hasCpuCredits($server) && !empty($cpu_credits));
        View::assign('no_metrics', !array_filter($metrics));

        $traffic_usage = Traffic::where('uuid', $server->vm_id)->order('id', 'desc')->select();

        $total_in_traffic_usage = 0;
        $total_out_traffic_usage = 0;
        foreach ($traffic_usage as $usage) {
            $total_in_traffic_usage += $usage->u;
            $total_out_traffic_usage += $usage->d;
        }

        View::assign([
            'server' => $server,
            'chart_day' => $chart_day,
            'count' => $traffic_usage->count(),
            'traffic_usage' => $traffic_usage,
            'total_in_traffic_usage' => $total_in_traffic_usage,
            'total_out_traffic_usage' => $total_out_traffic_usage,
            'cpu_credits_text' => self::processGeneralData($cpu_credits),
            'percentage_cpu_text' => self::processGeneralData($percentage_cpu),
            'network_in_total_text' => self::processNetworkData($network_in_total),
            'network_out_total_text' => self::processNetworkData($network_out_total),
            'network_in_traffic' => self::processNetworkData($network_in_total, true),
            'network_out_traffic' => self::processNetworkData($network_out_total, true),
            'available_memory_text' => self::processGeneralData($available_memory, true),
        ]);
        return View::fetch('../app/view/user/azure/server/chart.html');
    }

    public function search()
    {
        $user_id = session('user_id');
        $s_name = input('s_name/s');
        $s_mark = input('s_mark/s');
        $s_size = input('s_size/s');
        $s_public = input('s_public/s');
        $s_status = input('s_status/s');
        $s_location = input('s_location/s');

        $where = [];
        $where[] = ['user_id', '=', $user_id];
        ($s_name !== '') && $where[] = ['name', 'like', '%' . $s_name . '%'];
        ($s_mark !== '') && $where[] = ['user_remark', 'like', '%' . $s_mark . '%'];
        ($s_public !== '') && $where[] = ['ip_address', 'like', '%' . $s_public . '%'];
        ($s_size !== 'all') && $where[] = ['vm_size', '=', $s_size];
        ($s_status !== 'all') && $where[] = ['status', '=', $s_status];
        ($s_location !== 'all') && $where[] = ['location', '=', $s_location];

        $data = AzureServer::where($where)
            ->field('vm_id')
            ->select();

        // $sql = Db::getLastSql();

        return json(['result' => $data]);
    }

    private static function imageGeneration(string $image): string
    {
        return str_ends_with($image, '_gen1') || str_starts_with($image, 'WinData_') ? 'V1' : 'V2';
    }

    public function available()
    {
        $location = input('location/s');
        $vm_account = input('vm_account/s');

        $set = [];
        $generation = self::imageGeneration(input('vm_image/s', 'Debian_13'));
        $all = input('vm_scope/s', 'common') === 'all';
        $account = Azure::where('user_id', session('user_id'))->find($vm_account);
        if ($account === null) {
            return json(Tools::msg('0', '加载失败', 'Azure 账户不存在或不属于当前用户'));
        }

        try {
            $proxy_url = input('proxy_mode/s', 'account') === 'account'
                ? ProxyController::getProxyUrlForAccount($account) : ProxyController::getProxyUrlFromInputOrDefault();
            $client = ProxyController::createGuzzleClient($proxy_url, [], false);
            $limits = AzureApi::getResourceSkusList($client, $account, $location);
        } catch (\Exception $e) {
            return json(Tools::msg('0', '加载失败', self::exceptionMessage($e)));
        }

        foreach ($limits['value'] as $limit) {
            if ($limit['resourceType'] === 'virtualMachines') {
                $sku_name = $limit['name'] ?? '';
                $architecture = self::getSkuCapability($limit, 'CpuArchitectureType');
                if ($sku_name !== ''
                    && str_starts_with($sku_name, 'Standard_')
                    && ($architecture ? strcasecmp($architecture, 'x64') === 0 : !Str::contains($sku_name, 'p'))
                    && !self::hasSkuRestrictionForLocation($limit, $location)
                    && self::supportsHyperVGeneration($limit, $generation)
                    && ($all || self::isCommonAzureSize($limit))
                ) {
                    $cpu = self::getSkuCapability($limit, 'vCPUs', $limit['capabilities']['2']['value'] ?? '?');
                    $memory = self::getSkuCapability($limit, 'MemoryGB', $limit['capabilities']['5']['value'] ?? '?');
                    $zones = self::restrictedZones($limit, $location);
                    $size = [
                        'name' => $sku_name,
                        'size_name' => $sku_name . ' · ' . $cpu . ' 核 / ' . $memory . ' GB'
                            . ($zones ? ' · 受限可用区 ' . implode('/', $zones) : ''),
                        'premium' => strcasecmp(self::getSkuCapability($limit, 'PremiumIO', ''), 'true') === 0,
                        'order' => $sku_name === 'Standard_D2s_v3' ? -1 : self::commonSizeOrder((float) $cpu, (float) $memory),
                    ];
                    array_push($set, $size);
                }
            }
        }

        usort($set, function ($left, $right) {
            if ($left['order'] === $right['order']) {
                return strcmp($left['name'], $right['name']);
            }

            return $left['order'] <=> $right['order'];
        });

        foreach ($set as &$size) {
            unset($size['order']);
        }
        unset($size);

        return json($set);
    }

    public function price()
    {
        $vm_size = input('vm_size/s');
        $location = input('location/s');
        if (!isset(AzureList::locations()[$location]) || !preg_match('/^Standard_[a-z0-9_-]+$/iD', $vm_size)) {
            return json(Tools::msg('0', '查询失败', '请选择地区和规格'));
        }
        try {
            $client = ProxyController::createGuzzleClient(ProxyController::getProxyUrlFromInputOrDefault(), [], false);
            $query = "armRegionName eq '{$location}' and armSkuName eq '{$vm_size}' and priceType eq 'Consumption' and serviceName eq 'Virtual Machines'";
            $response = $client->get('https://prices.azure.com/api/retail/prices', [
                'query' => ['$filter' => $query, 'api-version' => '2023-01-01-preview', 'meterRegion' => "'primary'"],
                'allow_redirects' => false,
            ]);
            $data = json_decode((string) $response->getBody(), true);
            // An incomplete page cannot be used to choose the current retail meter.
            if (!is_array($data['Items'] ?? null) || !empty($data['NextPageLink'])) {
                throw new \RuntimeException('价格数据不完整');
            }
            $rates = self::retailRates($data['Items'], $location, $vm_size);
            return json(['prices' => array_values($rates), 'rates' => $rates]);
        } catch (\Exception $e) {
            return json(Tools::msg('0', '查询失败', '价格服务暂时不可用，请稍后重试'));
        }
    }

    private static function retailRates(array $items, string $location, string $vmSize): array
    {
        $meters = [];
        foreach ($items as $item) {
            $product = $item['productName'] ?? '';
            $label = implode(' ', [$item['skuName'] ?? '', $item['meterName'] ?? '', $product]);
            $effective = strtotime($item['effectiveStartDate'] ?? '');
            $unit = $item['retailPrice'] ?? null;
            if (($item['armSkuName'] ?? '') !== $vmSize || ($item['armRegionName'] ?? '') !== $location
                || ($item['serviceName'] ?? '') !== 'Virtual Machines' || ($item['type'] ?? '') !== 'Consumption'
                || ($item['unitOfMeasure'] ?? '') !== '1 Hour' || ($item['currencyCode'] ?? '') !== 'USD'
                || ($item['isPrimaryMeterRegion'] ?? false) !== true || !is_numeric($item['tierMinimumUnits'] ?? null)
                || (float) $item['tierMinimumUnits'] !== 0.0 || !is_numeric($unit) || (float) $unit <= 0
                || !$effective || $effective > time() || !str_starts_with($product, 'Virtual Machines ')
                || !empty($item['reservationTerm']) || !empty($item['effectiveEndDate']) && strtotime($item['effectiveEndDate']) <= time()
                || preg_match('/spot|low[ _-]*priority|promo|dedicated|licen[cs]e|SQL|Ubuntu|SUSE|Red Hat|RHEL|BizTalk|DevTest|AHB/i', $label)) {
                continue;
            }
            $os = stripos($product, 'windows') !== false ? 'windows' : 'linux';
            $meters[$os][$effective][] = (float) $unit;
        }
        $rates = [];
        foreach ($meters as $os => $byDate) {
            $latest = array_unique($byDate[max(array_keys($byDate))]);
            if (count($latest) === 1) {
                $rates[$os] = reset($latest);
            }
        }
        return $rates;
    }

    private function getProxies()
    {
        $proxies = UserProxy::where('user_id', session('user_id'))
            ->where('enabled', 1)
            ->order('is_default', 'desc')
            ->order('id', 'desc')
            ->select();

        return ProxyController::normalizeProxyRecords($proxies);
    }

    private static function getSkuCapability(array $sku, string $name, $default = null)
    {
        foreach ($sku['capabilities'] ?? [] as $capability) {
            if (($capability['name'] ?? '') === $name) {
                return $capability['value'] ?? $default;
            }
        }

        return $default;
    }

    private static function supportsHyperVGeneration(array $sku, string $generation): bool
    {
        $generations = (string) self::getSkuCapability($sku, 'HyperVGenerations', '');
        if ($generations === '') {
            return false;
        }

        $set = array_map('trim', explode(',', strtoupper($generations)));
        return in_array(strtoupper($generation), $set, true);
    }

    private static function isCommonAzureSize(array $sku): bool
    {
        $name = $sku['name'] ?? '';
        if ($name === 'Standard_D2s_v3') {
            return true;
        }

        if (!preg_match('/^Standard_B/i', $name)) {
            return false;
        }

        $cpu = (float) self::getSkuCapability($sku, 'vCPUs', 0);
        $memory = (float) self::getSkuCapability($sku, 'MemoryGB', 0);

        return self::commonSizeOrder($cpu, $memory) < 999;
    }

    private static function commonSizeOrder(float $cpu, float $memory): int
    {
        foreach (AzureList::commonSizeProfiles() as $index => $profile) {
            if (abs($cpu - $profile['cpu']) < 0.01 && abs($memory - $profile['memory']) < 0.01) {
                return $index;
            }
        }

        return 999;
    }

    private static function restrictionApplies(array $restriction, string $location): bool
    {
        $locations = $restriction['restrictionInfo']['locations'] ?? $restriction['values'] ?? [];
        if (!$locations) {
            return true;
        }
        return in_array(strtolower($location), array_map('strtolower', $locations), true);
    }

    private static function restrictedZones(array $sku, string $location): array
    {
        $blocked = [];
        foreach ($sku['restrictions'] ?? [] as $rule) {
            if (($rule['type'] ?? '') === 'Zone' && self::restrictionApplies($rule, $location)) {
                $blocked = array_merge($blocked, $rule['restrictionInfo']['zones'] ?? []);
            }
        }
        return array_unique($blocked);
    }

    public static function hasSkuRestrictionForLocation(array $sku, string $location): bool
    {
        if (!empty($sku['locations']) && !in_array(strtolower($location), array_map('strtolower', $sku['locations']), true)) {
            return true;
        }
        foreach ($sku['restrictions'] ?? [] as $restriction) {
            if (($restriction['type'] ?? '') !== 'Zone' && self::restrictionApplies($restriction, $location)) {
                return true;
            }
        }
        // A regional VM does not target a single zone. Hide the SKU conservatively
        // when the subscription blocks every advertised zone for this location.
        $blocked = self::restrictedZones($sku, $location);
        $supported = [];
        foreach ($sku['locationInfo'] ?? [] as $info) {
            if (strcasecmp($info['location'] ?? '', $location) === 0) {
                $supported = array_merge($supported, $info['zones'] ?? []);
            }
        }
        return $supported && !array_diff($supported, $blocked);
    }

    private static function skuRestrictionMessage(array $sku): string
    {
        $messages = [];
        foreach ($sku['restrictions'] ?? [] as $restriction) {
            $reason = $restriction['reasonCode'] ?? 'Restriction';
            $type = $restriction['type'] ?? 'Unknown';
            $messages[] = $reason . ' / ' . $type;
        }

        return empty($messages) ? 'SkuNotAvailable' : implode('; ', $messages);
    }

    private static function exceptionMessage(\Throwable $e): string
    {
        if ($e instanceof \GuzzleHttp\Exception\RequestException && $e->getResponse()) {
            $body = json_decode((string) $e->getResponse()->getBody(), true);
            $code = $body['error']['code'] ?? '';
            if (is_string($code) && preg_match('/^[a-z][a-z0-9_.-]{0,63}$/iD', $code)) {
                return 'Azure 请求失败（' . $code . '），请查看活动日志';
            }
        }
        if (in_array(get_class($e), [\InvalidArgumentException::class, \RuntimeException::class], true)
            && preg_match('/^[\p{Han}a-z0-9 ._、，。()（）-]{1,180}$/iuD', $e->getMessage())) {
            return $e->getMessage();
        }
        return 'Azure 操作失败，请核对账户授权、网络连接与 Azure 活动日志';
    }
}
