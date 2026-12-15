<?php

namespace app\controller;

use app\controller\AwsApi;
use app\controller\AwsList;
use app\controller\Tools;
use app\controller\UserTask;
use app\service\AwsPanelException;
use app\service\Ec2Ipv6;
use app\service\Ec2LaunchNetwork;
use app\service\Ec2Address;
use app\service\Ec2Management;
use app\model\Aws;
use app\model\AwsServer;
use app\model\User;
use app\model\UserProxy;
use app\service\AwsLaunchOptions;
use Aws\Ec2\Ec2Client;
use think\facade\View;

class UserAwsServer extends VmBase
{
    public function index()
    {
        return $this->workspace('aws', [
            'accounts' => Aws::where('user_id', session('user_id'))->where('disable', 0)
                ->field('id,email')->order('id', 'desc')->select()->toArray(),
            'regions' => AwsList::instanceRegion(),
            'sizes' => array_keys(AwsList::instanceSizes()),
            'arm_sizes' => array_values(array_filter(array_keys(AwsList::instanceSizes()), [AwsList::class, 'isArmInstanceType'])),
        ]);
    }

    public function cached()
    {
        $emails = Aws::where('user_id', session('user_id'))->where('disable', 0)->column('email', 'id');
        $account_ids = array_keys($emails);

        $servers = [];
        if (!empty($account_ids)) {
            try {
                $rows = AwsServer::whereIn('account_id', $account_ids)
                    ->order('last_seen_at', 'desc')
                    ->select();
                foreach ($rows as $row) {
                    $servers[] = [
                        'name' => (string) ($row->name ?? $row->instance_id ?? ''),
                        'account_email' => (string) ($emails[(int) $row->account_id] ?? $row->account_id),
                        'account_id' => (int) $row->account_id,
                        'region' => (string) ($row->region ?? ''),
                        'instance_id' => (string) ($row->instance_id ?? ''),
                        'ip_version' => (string) ($row->ip_version ?? 'ipv4'),
                        'current_ip' => (string) ($row->current_ip ?? ''),
                        'status' => (string) ($row->status ?? ''),
                        'instance_type' => (string) ($row->instance_type ?? ''),
                        'remark' => (string) ($row->remark ?? ''),
                        'resource_key' => (string) ($row->resource_key ?? ''),
                        'last_seen_at' => $row->last_seen_at ? date('Y-m-d H:i:s', (int) $row->last_seen_at) : '-',
                    ];
                }
            } catch (\Throwable $e) {
                $servers = [];
            }
        }

        View::assign('servers', $servers);
        return View::fetch('../app/view/user/aws/server/cached.html');
    }

    public function create()
    {
        $designated = (int) input('id', 0);
        $query = Aws::where('user_id', session('user_id'))->where('disable', 0);
        if ($designated > 0) {
            $query->where('id', $designated);
        }
        $accounts = $query->field('id,email,proxy_id')->order('id', 'desc')->select()->toArray();
        if ($designated > 0 && !$accounts) {
            return View::fetch('../app/view/user/reject.html');
        }
        $proxies = UserProxy::where('user_id', session('user_id'))->where('enabled', 1)
            ->field('id,name,protocol,is_default')->order('is_default', 'desc')->order('id', 'desc')->select();
        View::assign([
            'accounts' => $accounts, 'designated' => $designated > 0,
            'proxies' => $proxies, 'csrf' => session('cloud_csrf'),
            'sizes' => AwsList::instanceSizes(), 'images' => AwsList::instanceImage(),
            'locations' => AwsList::instanceRegion(),
        ]);
        return View::fetch('../app/view/user/aws/server/create.html');
    }

    private static function getAWSClient(string $region, string $access_key, string $secret_key, ?string $proxy_url = null): object
    {
        $params = [
            'region' => $region,
            'version' => 'latest',
            'credentials' => [
                'key' => $access_key,
                'secret' => $secret_key,
            ],
        ];

        if ($proxy_url !== null) {
            $params['http'] = ProxyController::createAwsHttpOptions($proxy_url);
        }

        return new Ec2Client($params);
    }

    private static function getStoredRegionQuota(Aws $account, string $region)
    {
        $quota = $account->regionQuotas();
        $value = $quota[$region] ?? 'null';

        return is_numeric($value) ? (int) $value : $value;
    }

    public function save()
    {
        if (!$this->request->isPost() || !session('cloud_csrf')
            || !$this->validCloudToken()) {
            return json(Tools::msg('0', '创建失败', '页面已过期，请刷新后重新提交'), 403);
        }
        $input = $this->request->post();
        $id = filter_var($input['vm_account'] ?? null, FILTER_VALIDATE_INT);
        $account = $id > 0 ? Aws::where('user_id', session('user_id'))->where('disable', 0)->find($id) : null;
        if (!$account) {
            return json(Tools::msg('0', '创建失败', '请先选择可用的 AWS 账户'));
        }
        try {
            $password = '';
            if (($input['auth_mode'] ?? '') === 'profile') {
                $prefs = User::where('id', session('user_id'))->value('personalise');
                $password = json_decode((string) $prefs, true)['vm_default_credentials'] ?? '';
            }
            $plan = AwsLaunchOptions::build($input, $password);
            $uuid = $input['task_uuid'] ?? '';
            if (!is_string($uuid) || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $uuid)) {
                throw new AwsPanelException('任务编号无效，请刷新页面');
            }
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '创建失败', AwsPanelException::message($e, '请检查实例配置和登录方式')));
        }
        try {
            $mode = $input['proxy_mode'] ?? 'account';
            if ($mode === 'account') {
                $proxy = ProxyController::getProxyUrlForAccount($account);
                $label = ProxyController::getProxyLabelForAccount($account);
            } else {
                $proxy = ProxyController::getProxyUrlFromInputOrDefault();
                $label = ProxyController::getProxyLabelFromInput();
                if ($mode !== 'none' && !$proxy) {
                    throw new AwsPanelException();
                }
            }
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '创建失败', '所选代理不可用，请检查代理设置'));
        }

        $region = $plan['region'];
        $count = count($plan['instances']);
        $task = UserTask::create(session('user_id'), '创建 AWS 虚拟机', [
            'account' => ['id' => $account->id, 'email' => $account->email,
                'quota' => self::getStoredRegionQuota($account, $region)],
            'server' => [
                'name' => implode(',', array_column($plan['instances'], 'name')),
                'mark' => implode(',', array_column($plan['instances'], 'remark')),
                'size' => $plan['size'], 'count' => $count, 'image' => $plan['image'],
                'location' => $region, 'disk_size' => $plan['ebs']['VolumeSize'],
            ],
            'proxy' => ['source' => $label, 'enabled' => $proxy !== null],
        ], $uuid);
        $created = [];
        try {
            UserTask::update($task, 0, '正在检查镜像和密钥对');
            $client = AwsApi::createAWSClient($region, $account->ak, $account->sk, $proxy !== null, 'ec2', $proxy);
            $plan += AwsApi::prepareLaunch($client, $plan);
            $network = $plan['ipv6'] ? new Ec2LaunchNetwork($client) : null;
            foreach ($plan['instances'] as $i => $instance) {
                UserTask::update($task, $i / $count, '正在创建 ' . $instance['name']);
                $result = AwsApi::launch($client, $plan, $instance, $network);
                $created[] = $result['instance_id'];
                if (in_array($result['status'], ['terminated', 'shutting-down'], true)) {
                    throw new AwsPanelException('AWS 已在启动期间终止实例，请检查实例状态原因');
                }
                InternalCloudflareDns::cacheCreatedAwsInstance((int) $id, $region, $result + [
                    'name' => $instance['name'], 'remark' => $instance['remark'], 'instance_type' => $plan['size'],
                ]);
            }
        } catch (\Throwable $e) {
            // Raw SDK exceptions may include signed request metadata and encoded user data.
            $message = AwsPanelException::message($e, 'AWS 请求失败，请检查账户授权、区域和配额');
            if ($created) {
                $message .= '。已提交 ' . implode('、', $created);
            }
            $message .= '。重试前请核对 EC2、VPC 和安全组，避免重复创建。';
            UserTask::end($task, true, ['msg' => $message]);
            return json(Tools::msg('0', '创建已暂停', $message));
        }
        UserTask::end($task, false);
        return json(Tools::msg('1', '创建请求已提交', implode('、', $created) . '。请在实例列表核对启动结果。'));
    }

    private function ec2($id, string $location): object
    {
        if ((int) $id <= 0 || !isset(AwsList::instanceRegion()[$location])) {
            throw new AwsPanelException('账户不可用或区域不正确');
        }
        $account = Aws::where('user_id', session('user_id'))->where('disable', 0)->find((int) $id);
        if (!$account) {
            throw new AwsPanelException('账户不可用或区域不正确');
        }
        return self::getAWSClient($location, $account->ak, $account->sk, ProxyController::getProxyUrlForAccount($account));
    }

    private static function ec2Failure(\Throwable $error)
    {
        $message = AwsPanelException::message($error, 'EC2 请求失败，请核对权限、区域及代理，并刷新实例确认结果');
        return json(['ret' => 0, 'msg' => $message, 'status' => 0, 'content' => $message]);
    }

    public function read($id)
    {
        try {
            $location = input('location/s', '');
            $result = Ec2Management::inventory($this->ec2($id, $location));
            try {
                InternalCloudflareDns::cacheAwsInstances((int) $id, $location, $result);
            } catch (\Throwable $e) {
                $result['cache_warning'] = '实例已加载，本地缓存未更新';
            }
            return json($result)->header(['Cache-Control' => 'no-store']);
        } catch (\Throwable $e) {
            return self::ec2Failure($e);
        }
    }

    public function edit()
    {
        return false;
    }

    public function update($id)
    {
        try {
            $client = $this->ec2($id, input('location/s', ''));
            return json(Ec2Management::power($client, input('action/s', ''), input('instances/a', []), input('confirm/s', '')));
        } catch (\Throwable $e) {
            return self::ec2Failure($e);
        }
    }

    public function configure($id)
    {
        try {
            $client = $this->ec2($id, input('location/s', ''));
            Ec2Management::configure($client, $this->request->post());
            return json(Tools::msg('1', '设置结果', 'EC2 设置已提交'));
        } catch (\Throwable $e) {
            return self::ec2Failure($e);
        }
    }

    public function delete()
    {
        return false;
    }

    public function remark()
    {
        $resource_key = trim((string) input('resource_key/s', ''));
        $remark = trim((string) input('remark/s', ''));
        if ($resource_key === '') {
            return json(Tools::msg('0', '修改失败', '缓存记录不存在'));
        }
        if ($remark === '') {
            return json(Tools::msg('0', '修改失败', '备注不能为空'));
        }

        $account_ids = array_map(
            'intval',
            Aws::where('user_id', session('user_id'))->where('disable', 0)->column('id')
        );
        $server = $account_ids ? AwsServer::whereIn('account_id', $account_ids)->where('resource_key', $resource_key)->find() : null;
        if ($server === null || !in_array((int) $server->account_id, $account_ids, true)) {
            return json(Tools::msg('0', '修改失败', '缓存记录不存在或无权修改'));
        }

        AwsServer::where('account_id', (int) $server->account_id)
            ->where('region', (string) $server->region)
            ->where('instance_id', (string) $server->instance_id)
            ->update([
                'remark' => $remark,
                'updated_at' => time(),
            ]);

        return json(Tools::msg('1', '修改成功', '备注已更新'));
    }

    public function changeIp()
    {
        try {
            $account = input('account_id/d', 0);
            if ($account <= 0) {
                throw new AwsPanelException('请选择 AWS 账户');
            }
            $region = input('location/s', '');
            $client = $this->ec2($account, $region);
            $result = Ec2Address::assign($client, input('instance_id/s', ''), false);
            $cached = InternalCloudflareDns::cacheChangedAwsIpv4((int) session('user_id'), $account, $region, $result['instance'], $result['new_ip']);
            $message = $result['message'] . ($cached ? '' : ' 本地缓存未更新，请刷新实时实例列表。');
            return json(Tools::msg('1', 'IPv4 更换结果', $message));
        } catch (\Throwable $error) {
            return self::ec2Failure($error);
        }
    }

    /**
     * 一键释放当前区域下所有未使用（未绑定实例）的弹性 IP，腾出配额
     */
    public function releaseUnusedIps()
    {
        $account_id = input('account_id/d', 0);
        $location = input('location/s', '');
        if ($account_id <= 0 || !$location || input('confirm/s', '') !== $location) {
            return json(Tools::msg('0', '操作取消', '请输入目标区域代码以确认释放'));
        }

        $account = Aws::where('user_id', session('user_id'))->where('disable', 0)->find($account_id);
        if ($account === null || !isset(AwsList::instanceRegion()[$location])) {
            return json(Tools::msg('0', '释放失败', '账户未找到'));
        }

        try {
            $client = $this->getAWSClient($location, $account->ak, $account->sk, ProxyController::getProxyUrlForAccount($account));

            [$released, $failed] = Ec2Address::releaseUnusedInRegion($client);

            if ($released === [] && $failed === []) {
                return json(Tools::msg('1', '释放完成', '当前区域没有未使用的弹性 IP'));
            }

            $content = '已释放 ' . count($released) . ' 个闲置弹性 IP';
            if ($released !== []) {
                $content .= '：<br>' . implode('<br>', $released);
            }
            if ($failed !== []) {
                $content .= '<br>未确认闲置或释放失败 ' . count($failed) . ' 个：<br>' . implode('<br>', $failed);
            }

            return json(Tools::msg($failed ? '0' : '1', $failed ? '释放未全部完成' : '释放完成', $content));
        } catch (\Exception $e) {
            return self::ec2Failure($e);
        }
    }

    public function addIpv4()
    {
        try {
            $account = input('account_id/d', 0);
            if ($account <= 0) {
                throw new AwsPanelException('请选择 AWS 账户');
            }
            $client = $this->ec2($account, input('location/s', ''));
            $result = Ec2Address::change($client, input('instance_id/s', ''), true);
            return json(Tools::msg('1', 'IPv4 增加结果', $result));
        } catch (\Throwable $error) {
            return self::ec2Failure($error);
        }
    }

    public function addIpv6()
    {
        return $this->ipv6(false);
    }

    public function changeIpv6()
    {
        return $this->ipv6(true);
    }

    private function ipv6(bool $replace)
    {
        $account = input('account_id/d', 0);
        $region = input('location/s', '');
        try {
            $client = $this->ec2($account, $region);
            $result = Ec2Ipv6::change($client, input('instance_id/s', ''), $replace, input('expected_ipv6/s', ''));
            $cached = InternalCloudflareDns::cacheVerifiedAwsIpv6((int) session('user_id'), $account, $region, $result['instance']);
            $message = ($result['old_ip'] === $result['new_ip'] ? '已有 IPv6 ' : '新 IPv6 ') . $result['new_ip'];
            if (!$cached) {
                $message .= '。本地缓存未更新，请刷新实时实例列表，勿重复分配。';
            }
            return json(Tools::msg('1', 'IPv6 更新结果', $message));
        } catch (\Throwable $error) {
            return self::ec2Failure($error);
        }
    }
}
