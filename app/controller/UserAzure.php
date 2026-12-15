<?php

namespace app\controller;

use app\controller\AzureApi;
use app\controller\Tools;
use app\controller\UserAzureServer;
use app\controller\UserTask;
use app\model\Azure;
use app\model\AzureRecycle;
use app\model\AzureServer;
use app\model\Share;
use app\service\CloudToken;
use app\service\PublicEndpoint;
use app\model\UserProxy;
use GuzzleHttp\Client;
use think\facade\Db;
use think\facade\View;
use think\helper\Str;

class UserAzure extends UserBase
{
    public function index()
    {
        $accounts = Azure::where('user_id', session('user_id'))
            ->order('id', 'desc')
            ->select();

        View::assign('count', $accounts->count());
        View::assign('accounts', $accounts);
        return View::fetch('../app/view/user/azure/index.html');
    }

    public function searchAccount()
    {
        $user_id = session('user_id');
        $s_name = input('s_name/s');
        $s_mark = input('s_mark/s');
        $s_type = input('s_type/s');
        $s_status = input('s_status/s');

        $condition = [];
        $condition[] = ['user_id', '=', $user_id];
        ($s_name !== '') && $condition[] = ['az_email', 'like', '%' . $s_name . '%'];
        ($s_mark !== '') && $condition[] = ['user_mark', 'like', '%' . $s_mark . '%'];
        ($s_type !== 'all') && $condition[] = ['az_sub_type', '=', $s_type];
        ($s_status !== 'all') && $condition[] = ['az_sub_status', '=', $s_status];

        $data = Azure::where($condition)
            ->field('id')
            ->select();

        // $sql = Db::getLastSql();

        return json(['result' => $data]);
    }

    public function shareAccount()
    {
        try {
            $ids = $this->request->put('account_set/a', []);
            if (!$ids || count($ids) > 100) {
                throw new \InvalidArgumentException('每次请选择 1 至 100 个账户');
            }
            foreach ($ids as $id) {
                if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id < 1) {
                    throw new \InvalidArgumentException('账户编号无效');
                }
            }
            $owner = (int) session('user_id');
            $token = bin2hex(random_bytes(32));
            $share_link = PublicEndpoint::shareLink($token);
            Db::transaction(static function () use ($owner, $ids, $token) {
                $accounts = Azure::where('user_id', $owner)->whereIn('id', $ids)->lock(true)->select();
                if (count($accounts) !== count($ids)) {
                    throw new \InvalidArgumentException('账户无效或不属于当前用户');
                }
                $set = [];
                foreach ($accounts as $details) {
                    $api = json_decode($details->az_api, true, 16, JSON_THROW_ON_ERROR);
                    $set[] = [
                        'login_user' => $details->az_email, 'login_passwd' => $details->az_passwd,
                        'subscription_id' => $details->az_sub_id, 'appId' => $api['appId'],
                        'password' => $api['password'], 'tenant' => $api['tenant'],
                    ];
                }
                self::validateShareAccounts($set);
                $task = new Share();
                $task->user_id = $owner;
                $task->content = CloudToken::seal(json_encode($set, JSON_THROW_ON_ERROR), 'share:' . $token);
                if (strlen($task->content) > 65535) {
                    throw new \InvalidArgumentException('分享内容过大，请分批分享');
                }
                $task->created_at = time();
                $task->count = count($set);
                $task->token = $token;
                if (!$task->save()) {
                    throw new \RuntimeException('无法保存分享');
                }
                AzureServer::where('user_id', $owner)->whereIn('account_id', $ids)->delete();
                if (Azure::where('user_id', $owner)->whereIn('id', $ids)->delete() !== count($set)) {
                    throw new \RuntimeException('账户状态已变化');
                }
            });
            return json([
                'status' => 1,
                'title' => '分享成功',
                'content' => '链接仅可领取一次，24 小时内有效。请直接导入，不要在浏览器中预览。',
                'share_link' => $share_link,
            ])->header(['Cache-Control' => 'no-store']);
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '分享失败', $e instanceof \InvalidArgumentException
                ? $e->getMessage() : '请检查账户数据、数据库和加密密钥配置'));
        }
    }

    private static function validateShareAccounts(array $accounts): void
    {
        $guid = '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD';
        if (!$accounts || count($accounts) > 100) {
            throw new \InvalidArgumentException('分享内容数量异常');
        }
        foreach ($accounts as $account) {
            if (!is_array($account) || !is_string($account['login_user'] ?? null)
                || !filter_var($account['login_user'], FILTER_VALIDATE_EMAIL)
                || !is_string($account['login_passwd'] ?? '')
                || !is_string($account['password'] ?? null) || $account['password'] === ''
                || !is_string($account['appId'] ?? null) || !preg_match($guid, $account['appId'])
                || !is_string($account['tenant'] ?? null) || !preg_match($guid, $account['tenant'])
                || (!empty($account['subscription_id']) && (!is_string($account['subscription_id'])
                    || !preg_match($guid, $account['subscription_id'])))) {
                throw new \InvalidArgumentException('分享内容中存在无效的 Azure 账户或订阅标识');
            }
        }
    }

    public function processShare()
    {
        $added = 0;
        try {
            // Fetch the share directly. A user-supplied proxy could resolve the host a second time.
            $url = trim(input('post.share_link/s', ''));
            $content = json_decode(PublicEndpoint::get($url, 'share'), true, 16, JSON_THROW_ON_ERROR);
            if (($content['msg'] ?? '') !== 'ok' || !is_array($content['content'] ?? null)) {
                throw new \InvalidArgumentException('无效的分享链接');
            }
            self::validateShareAccounts($content['content']);
            $user_mark = input('user_mark/s', '');
            $remark_filling = input('remark_filling/s', '');
            $proxy_url = ProxyController::getProxyUrlFromInputOrDefault();
            $client = ProxyController::createGuzzleClient($proxy_url, [], false);
            foreach ($content['content'] as $api) {
                $az_api = [
                    'appId' => $api['appId'],
                    'password' => $api['password'],
                    'tenant' => $api['tenant'],
                ];

                $account = new Azure();
                $account->user_id = session('user_id');
                $account->az_email = $api['login_user'];
                $account->az_passwd = $api['login_passwd'] ?? '';
                $account->user_mark = $remark_filling === 'input' ? $user_mark : $remark_filling;
                $account->az_api = json_encode($az_api);
                $account->proxy_id = self::resolveBoundProxyId();
                $account->created_at = time();
                $account->updated_at = time();
                if (Azure::where('user_id', $account->user_id)->where('az_email', $account->az_email)->find()) {
                    throw new \InvalidArgumentException('当前用户已添加该账户');
                }
                $account->save();
                try {
                    $sub_info = AzureApi::getAzureSubscription($account->id, $client);
                    $requested = $api['subscription_id'] ?? null;
                    $sub = self::findAzureSubscription($sub_info, $requested);
                    if (empty($sub['subscriptionId']) || ($requested && $requested !== $sub['subscriptionId'])) {
                        throw new \InvalidArgumentException('指定的订阅不可用');
                    }
                    $account->az_sub = json_encode($sub_info, JSON_THROW_ON_ERROR);
                    $account->az_sub_id = $sub['subscriptionId'];
                    $account->az_sub_status = $sub['state'];
                    $account->az_sub_type = self::discern($sub['subscriptionPolicies']['quotaId'] ?? '');
                    $account->az_sub_updated_at = time();
                    $account->save();
                    ++$added;
                } catch (\Throwable $error) {
                    $account->delete();
                    throw $error;
                }

                $count = AzureApi::getAzureVirtualMachines($account->id, $client);
                if ($count !== 0) {
                    $account->providers_register = 1;
                    $account->save();
                } else {
                    AzureApi::registerMainAzureProviders($client, $account, 'Microsoft.Compute');
                    AzureApi::registerMainAzureProviders($client, $account, 'Microsoft.Network');
                }

                if ($sub['state'] === 'Enabled') {
                    AzureApi::registerMainAzureProviders($client, $account, 'Microsoft.Capacity');
                }
            }
        } catch (\Throwable $e) {
            $reason = $e instanceof \InvalidArgumentException ? self::escapeHtml($e->getMessage())
                : '请检查 HTTPS 分享地址、账户授权和网络';
            return json(Tools::msg('0', '添加未完成', "已添加 {$added} 个账户，请先刷新核对。{$reason}"));
        }

        return json(Tools::msg('1', '添加结果', "通过此链接添加了 {$added} 个账户"));
    }

    public function create()
    {
        $notes = Db::table('azure')
            ->where('user_id', session('user_id'))
            ->where('user_mark', '<>', '')
            ->distinct(true)
            ->field('user_mark')
            ->select();

        View::assign('notes', $notes);
        View::assign('proxies', $this->getProxies());
        return View::fetch('../app/view/user/azure/create.html');
    }

    public function read($id)
    {
        $account = Azure::where('user_id', session('user_id'))->find($id);
        if ($account === null) {
            return View::fetch('../app/view/user/reject.html');
        }

        $az_sub = json_decode((string) $account->az_sub, true);
        View::assign('az_sub', $az_sub);
        View::assign('account', $account);
        View::assign('locations', AzureList::locations());
        return View::fetch('../app/view/user/azure/read.html');
    }

    public function copyCredentials($id)
    {
        if (!$this->request->isPost() || !$this->validCloudToken()) {
            return json(Tools::msg('0', '复制失败', '请刷新后再试'), 403);
        }
        $account = Azure::where('user_id', session('user_id'))->find((int) $id);
        $api = json_decode((string) ($account->az_api ?? ''), true);
        if (!$account || empty($api['appId']) || empty($api['tenant']) || empty($api['password'])) {
            return json(Tools::msg('0', '复制失败', '账户不存在或 API 信息不完整'));
        }
        return json(['status' => 1, 'data' => [
            'login_user' => $account->az_email, 'login_passwd' => $account->az_passwd,
            'subscription_id' => $account->az_sub_id, 'appId' => $api['appId'],
            'password' => $api['password'], 'tenant' => $api['tenant'],
        ]])->header(['Cache-Control' => 'no-store']);
    }

    public function edit($id)
    {
        $account = Azure::where('user_id', session('user_id'))->find($id);
        if (!$account) {
            return View::fetch('../app/view/user/reject.html');
        }
        $api = json_decode((string) $account->az_api, true);
        View::assign('az_api', ['appId' => $api['appId'] ?? '', 'tenant' => $api['tenant'] ?? '']);
        View::assign('account', $account->hidden(['az_passwd', 'az_token', 'az_api'])->toArray());
        View::assign('proxies', $this->getProxies());
        return View::fetch('../app/view/user/azure/edit.html');
    }

    public static function discern($quotaId)
    {
        if (strpos($quotaId, 'Students') !== false) {
            return 'Students';
        }
        if (strpos($quotaId, 'PayAsYouGo') !== false) {
            return 'PayAsYouGo';
        }
        if (strpos($quotaId, 'FreeTrial') !== false) {
            return 'FreeTrial';
        }
        if (strpos($quotaId, 'Sponsorship') !== false) {
            return 'Azure 3500';
        }
        if (strpos($quotaId, 'BizSpark') !== false) {
            return 'VS Enterprise: BizSpark';
        }
        if (strpos($quotaId, 'MSDN') !== false) {
            return 'MSDN Platforms Subscription';
        }

        return 'Unknown';
    }

    public function save()
    {
        $user_mark = input('user_mark/s');
        $az_email = input('az_email/s');
        $az_passwd = input('az_passwd/s');
        $az_app_id = input('az_app_id/s');
        $az_secret = input('az_secret/s');
        $az_tenant_id = input('az_tenant_id/s');
        $az_configs = input('az_configs/s');
        $ignore_status = input('ignore_status/s');
        $remark_filling = input('remark_filling/s');
        $configs = [];

        // 如果没填 api 信息
        if ($az_app_id === '' && $az_secret === '' && $az_tenant_id === '' && $az_configs === '') {
            return json(Tools::msg('0', '添加失败', '请根据页面提示填写所需参数'));
        }

        // 如果 json 信息不规范
        if ($az_configs !== '') {
            $parsed_configs = self::parseAzureAutoConfig($az_configs);
            if ($parsed_configs['email'] !== '') {
                $az_email = $parsed_configs['email'];
            }
            if ($parsed_configs['login_passwd'] !== '') {
                $az_passwd = $parsed_configs['login_passwd'];
            }
            $configs = $parsed_configs['configs'];
            if (empty($configs)) {
                return json(Tools::msg('0', '添加失败', '此 json 内容格式不规范'));
            }
        }

        $az_api_app_id = $configs['appId'] ?? $az_app_id ?? null;
        $az_api_secret = $configs['password'] ?? $az_secret ?? null;
        $az_api_tenant_id = $configs['tenant'] ?? $az_tenant_id ?? null;

        if (isset($configs['login_user'])) {
            $az_email = $configs['login_user'];
        }
        if (isset($configs['login_passwd'])) {
            $az_passwd = $configs['login_passwd'];
        }

        // 如果邮箱不规范
        if (!filter_var($az_email, FILTER_VALIDATE_EMAIL)) {
            return json(Tools::msg('0', '添加失败', '此邮箱格式不规范'));
        }

        // 如果账户已经添加
        $exist = Azure::where('az_email', $az_email)->find();
        if ($exist !== null) {
            return json(Tools::msg('0', '添加失败', '此账户已添加'));
        }

        // 如果长度不符
        if (strlen($az_api_app_id) !== 36) {
            return json(Tools::msg('0', '添加失败', 'app_id 长度应为36位'));
        }
        if (strlen($az_api_tenant_id) !== 36) {
            return json(Tools::msg('0', '添加失败', 'tenant_id 长度应为36位'));
        }

        $az_api = [
            'appId' => $az_api_app_id,
            'password' => $az_api_secret,
            'tenant' => $az_api_tenant_id,
        ];

        $account = new Azure();
        $account->user_id = session('user_id');
        $account->az_email = $az_email;
        $account->az_passwd = $az_passwd;
        $account->user_mark = $remark_filling === 'input' ? $user_mark : $remark_filling;
        $account->az_api = json_encode($az_api);
        $account->proxy_id = self::resolveBoundProxyId();
        $account->created_at = time();
        $account->updated_at = time();
        $account->save();

        try {
            $proxy_url = ProxyController::getProxyUrlForAccount($account);
            $client = ProxyController::createGuzzleClient($proxy_url, [], false);
            $sub_info = AzureApi::getAzureSubscription($account->id, $client); // array
            if ((int) $sub_info['count']['value'] === 0) {
                throw new \Exception('此账户无有效订阅。若有，建议使用以下命令获取 Api 参数 <div class="mdui-typo"><code>az ad sp create-for-rbac --role contributor --scopes /subscriptions/$(az account list --query [].id -o tsv)</code></div>');
            }
            if ($sub_info['value']['0']['state'] !== 'Enabled') {
                if ($ignore_status === 'false') {
                    throw new \Exception('此账户订阅状态异常，若有需要，请勾选忽略订阅状态');
                }
            }
        } catch (\Exception $e) {
            Azure::destroy($account->id);
            return json(Tools::msg('0', '添加失败', Tools::exceptionMessage($e)));
        }

        $account->az_sub = json_encode($sub_info);
        $account->az_sub_id = $sub_info['value']['0']['subscriptionId'];
        $account->az_sub_status = $sub_info['value']['0']['state'];
        $account->az_sub_type = self::discern($sub_info['value']['0']['subscriptionPolicies']['quotaId']);
        $account->az_sub_updated_at = time();
        $account->save();

        $count = AzureApi::getAzureVirtualMachines($account->id, $client);
        $content = $count !== 0 ? '加载了 ' . $count . ' 个资源' : '添加成功';

        if ($count !== 0) {
            $account->providers_register = 1;
            $account->save();
        } else {
            AzureApi::registerMainAzureProviders($client, $account, 'Microsoft.Compute');
            AzureApi::registerMainAzureProviders($client, $account, 'Microsoft.Network');
        }

        if ($sub_info['value']['0']['state'] === 'Enabled') {
            AzureApi::registerMainAzureProviders($client, $account, 'Microsoft.Capacity');
        }

        return json(Tools::msg('1', '添加结果', $content));
    }

    private static function parseAzureAutoConfig(string $text): array
    {
        $text = trim($text);
        $result = [
            'email' => self::extractAzureEmail($text),
            'login_passwd' => '',
            'configs' => [],
        ];

        $json_start = strpos($text, '{');
        $before_json = $json_start === false ? $text : substr($text, 0, $json_start);
        $segments = preg_split('/\s*---\s*/', trim($before_json));
        if (is_array($segments) && count($segments) >= 2) {
            $segment_email = trim($segments[0], " \t\n\r\0\x0B\"'");
            if (filter_var($segment_email, FILTER_VALIDATE_EMAIL)) {
                $result['email'] = $segment_email;
            }
            $result['login_passwd'] = trim($segments[1], " \t\n\r\0\x0B\"'");
        }

        $json_text = self::extractAzureJsonText($text);
        $configs = self::decodeAzureConfigJson($json_text !== '' ? $json_text : $text);
        if (isset($configs['login_user']) && $configs['login_user'] !== '') {
            $result['email'] = $configs['login_user'];
        }
        if (isset($configs['login_passwd']) && $configs['login_passwd'] !== '') {
            $result['login_passwd'] = $configs['login_passwd'];
        }
        $result['configs'] = $configs;

        return $result;
    }

    private static function extractAzureEmail(string $text): string
    {
        if (preg_match('/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/', $text, $matches)) {
            return $matches[0];
        }

        return '';
    }

    private static function extractAzureJsonText(string $text): string
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end < $start) {
            return '';
        }

        return substr($text, $start, $end - $start + 1);
    }

    private static function decodeAzureConfigJson(string $json_text): array
    {
        $json_text = trim($json_text);
        if ($json_text === '') {
            return [];
        }

        $candidates = [$json_text];
        if ($json_text[0] === '"' && substr($json_text, -1) === '"') {
            $unquoted = substr($json_text, 1, -1);
            $candidates[] = stripcslashes($unquoted);
            $candidates[] = str_replace('""', '"', $unquoted);
        }
        $candidates[] = str_replace('""', '"', $json_text);
        $candidates[] = html_entity_decode($json_text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        foreach (array_unique($candidates) as $candidate) {
            $configs = json_decode($candidate, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($configs)) {
                return $configs;
            }
        }

        return [];
    }

    public function update($id)
    {
        $user_mark = input('user_mark/s');
        $az_email = input('az_email/s');
        $az_passwd = input('az_passwd/s');

        // 如果邮箱不规范
        if (!filter_var($az_email, FILTER_VALIDATE_EMAIL)) {
            return json(Tools::msg('0', '添加失败', '此邮箱格式不规范'));
        }

        $account = Azure::where('user_id', session('user_id'))->find($id);
        if (!$account || !$this->validCloudToken()) {
            return json(Tools::msg('0', '修改失败', '账户不存在或页面已过期，请刷新后再试'));
        }
        $account->az_email = $az_email;
        if (input('clear_password/d', 0) === 1 || $az_passwd !== '') {
            $account->az_passwd = input('clear_password/d', 0) === 1 ? '' : $az_passwd;
        }
        $account->user_mark = $user_mark;
        $account->proxy_id = self::resolveBoundProxyId();
        $account->save();

        return json(Tools::msg('1', '修改成功', '将返回账户列表'));
    }

    public function delete($id)
    {
        $account = Azure::where('user_id', session('user_id'))->find($id);
        if (!$account) {
            return json(Tools::msg('0', '删除失败', '账户不存在或不可用'), 404);
        }
        $servers = AzureServer::where('user_id', session('user_id'))
            ->where('account_id', $id)
            ->select();

        if ($servers->count() > 0) {
            try {
                $cycle = new AzureRecycle();
                $cycle->user_id = session('user_id');
                $cycle->az_email = $account->az_email;
                $cycle->az_sub_type = $account->az_sub_type;
                $cycle->user_mark = $account->user_mark;
                $cycle->bill_charges = self::accountCost($account)['total'];
                $cycle->life_cycle = self::getEarliestTime($account);
                $cycle->created_at = time();
                $cycle->save();
            } catch (\Exception $e) {
                // to do
            }
        }

        $account->delete();
        $servers->delete();
        return json(Tools::msg('1', '删除成功', '将返回账户列表'));
    }

    private static function getEarliestTime(Azure $account)
    {
        $time_set = [];
        $client = self::clientForAccount($account);
        $servers = AzureServer::where('user_id', $account->user_id)->where('account_id', $account->id)->select();

        foreach ($servers as $server) {
            if (!isset($server->disk_details)) {
                try {
                    $server->disk_details = json_encode(AzureApi::getDisks($server, $client));
                    $server->save();
                } catch (\Exception $e) {
                    continue;
                }
            }
            $disk_details = json_decode($server->disk_details, true);
            $created = strtotime($disk_details['properties']['timeCreated'] ?? '');
            if ($created !== false) {
                $time_set[] = $created;
            }
        }

        if (empty($time_set)) {
            return 0;
        }
        $min_value = $account->updated_at > min($time_set) ? min($time_set) : $account->updated_at;
        return round((time() - $min_value) / 86400, 2);
    }

    public function estimatedCost($id)
    {
        $account = Azure::where('user_id', session('user_id'))->find($id);
        if (!$account) {
            return json(Tools::msg('0', '统计失败', '账户不存在或不可用'), 404);
        }

        try {
            $cost = self::accountCost($account);
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '统计失败', '无法读取费用数据，请检查订阅、代理及权限'));
        }

        if (!$cost['count']) {
            return json(Tools::msg('1', '统计结果', '当前账户暂无已同步的虚拟机，无法估算费用。'));
        }
        $text = '总虚拟机数：' . $cost['count'] . '<br/>'
            . '累计出向流量：' . $cost['traffic'] . ' GB<br/>'
            . '累计系统盘存续时间：' . $cost['days'] . ' 天<br/>'
            . '预估虚拟机费用：' . $cost['compute'] . ' USD<br/>'
            . '预估流量费用：' . $cost['bandwidth'] . ' USD<br/>'
            . '估算小计：' . $cost['total'] . ' USD<br/>'
            . '按已知规格和系统盘存续时间估算，未扣除停机时长，未含磁盘和公网 IP 等费用。请以 Azure 账单为准。';
        if ($cost['partial']) {
            $text .= '<br/>部分规格、系统盘或流量数据缺失，以上小计仅包含可用数据。';
        }
        return json(Tools::msg('1', '统计结果', $text));
    }

    // The caller has already checked ownership. No request parameter switches this into an internal mode.
    private static function accountCost(Azure $account): array
    {
        $servers = AzureServer::where('user_id', $account->user_id)->where('account_id', $account->id)->select();
        $compute = $days = $traffic = 0;
        $partial = false;
        $sizes = AzureList::sizes();
        $client = $servers->count() ? self::clientForAccount($account) : null;
        $now = time();
        foreach ($servers as $server) {
            try {
                $disk = json_decode((string) $server->disk_details, true);
                if (empty($disk['properties']['timeCreated'])) {
                    $disk = AzureApi::getDisks($server, $client);
                    $server->disk_details = json_encode($disk);
                    $server->save();
                }
                $created = strtotime($disk['properties']['timeCreated'] ?? '');
                if ($created === false || $created > $now) {
                    $partial = true;
                    continue;
                }
                $age = ($now - $created) / 86400;
                $days += $age;
                if (isset($sizes[$server->vm_size]['cost'])) {
                    $compute += $sizes[$server->vm_size]['cost'] * $age / 30;
                } else {
                    $partial = true;
                }
                $statistics = AzureApi::getVirtualMachineStatistics(
                    $server, gmdate('Y-m-d\TH:i:s\Z', $created), gmdate('Y-m-d\TH:i:s\Z', $now), $client, 'outbound'
                );
                $out = [];
                foreach ($statistics['value'] ?? [] as $metric) {
                    if (($metric['name']['value'] ?? '') === 'Network Out Total') {
                        $out = array_column($metric['timeseries'][0]['data'] ?? [], 'total');
                        break;
                    }
                }
                if (!$out) {
                    $partial = true;
                }
                $traffic += array_sum($out) / 1e9;
            } catch (\Exception $e) {
                $partial = true;
            }
        }
        $bandwidth = $traffic * 0.08;
        return [
            'count' => $servers->count(), 'partial' => $partial, 'days' => round($days, 2),
            'traffic' => round($traffic, 2), 'bandwidth' => round($bandwidth, 2),
            'compute' => round($compute, 2), 'total' => round($compute + $bandwidth, 2),
        ];
    }

    public static function refreshTheResourceStatusUnderTheAccount($account, ?\GuzzleHttp\Client $client = null)
    {
        $client = $client ?? self::clientForAccount($account);
        $servers = AzureServer::where('user_id', $account->user_id)->where('account_id', $account->id)->select();
        foreach ($servers as $server) {
            $vm_status = AzureApi::getAzureVirtualMachineStatus($server->account_id, $server->request_url, $client);
            $server->status = AzureApi::powerState($vm_status);
            $server->save();
        }
    }

    public static function refreshSubscription(Azure $account, ?Client $client = null): void
    {
        $data = AzureApi::getAzureSubscription($account->id, $client);
        $subscription = self::findAzureSubscription($data, $account->az_sub_id);
        if (empty($subscription['state']) || empty($subscription['subscriptionId'])) {
            throw new \RuntimeException('未读取到绑定订阅，保留原状态');
        }
        $account->az_sub = json_encode($data, JSON_THROW_ON_ERROR);
        $account->az_sub_id = $subscription['subscriptionId'];
        $account->az_sub_status = $subscription['state'];
        $account->az_sub_type = self::discern($subscription['subscriptionPolicies']['quotaId'] ?? '');
        $account->az_sub_updated_at = time();
        $account->updated_at = time();
        $account->save();
    }

    public function refreshAzureSubscriptionStatus($id)
    {
        $account = Azure::where('user_id', session('user_id'))->find($id);
        if (!$account) {
            return json(Tools::msg('0', '刷新失败', '账户不存在或不可用'), 404);
        }

        try {
            $client = self::clientForAccount($account);
            self::refreshSubscription($account, $client);
            if ($account->az_sub_status !== 'Enabled') {
                self::refreshTheResourceStatusUnderTheAccount($account, $client);
            }
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '刷新失败', '请检查绑定订阅、应用授权、代理和网络。认证失败不会改变订阅状态。'));
        }
        return json(Tools::msg('1', '刷新结果', '刷新成功'));
    }

    public function refreshAllAzureSubscriptionStatus()
    {
        $count = 0;
        $user_id = session('user_id');
        $task_uuid = input('task_uuid/s');
        $refresh_action = input('action/a', []);
        $refresh_account_type = input('type/a', []);

        $query_set = [];
        $type_set = ['PayAsYouGo', 'FreeTrial', 'Students', 'Unknown'];
        foreach ($type_set as $type_name) {
            if (in_array($type_name, $refresh_account_type)) {
                $query_set[] = $type_name;
            }
        }

        if (in_array('Unknown', $query_set)) {
            array_push($query_set, 'MSDN Platforms Subscription', 'VS Enterprise: BizSpark', 'Azure 3500', 'Unknown');
        }

        $accounts = Azure::where('user_id', $user_id)
            ->where('az_sub_status', '<>', 'Disabled')
            ->where('az_sub_status', '<>', 'Invalid')
            ->whereIn('az_sub_type', $query_set)
            ->select();

        $params = [
            'refresh_action' => $refresh_action,
            'refresh_account_type' => $refresh_account_type,
        ];

        $task_id = UserTask::create(session('user_id'), '刷新账户订阅状态', $params, $task_uuid);
        $steps = $accounts->count() + 1;
        $failed = 0;

        foreach ($accounts as $account) {
            try {
                UserTask::update($task_id, ++$count / $steps, '正在刷新 ' . $account->az_email);
                $client = self::clientForAccount($account);
                self::refreshSubscription($account, $client);
                if (in_array('resources', $refresh_action, true)) {
                    AzureApi::getAzureVirtualMachines($account->id, $client);
                }
                if ($account->az_sub_status !== 'Enabled') {
                    self::refreshTheResourceStatusUnderTheAccount($account, $client);
                }
            } catch (\Throwable $e) {
                ++$failed;
            }
        }
        if ($failed) {
            $message = "{$count} 个账户中有 {$failed} 个未完成刷新，请逐个核对授权、订阅和资源同步结果。";
            UserTask::end($task_id, true, ['msg' => $message]);
            return json(Tools::msg('0', '刷新未完成', $message));
        }

        UserTask::end($task_id, false);
        return json(Tools::msg('1', '刷新结果', '刷新成功'));
    }

    public function updateAzureSubscriptionResources($id)
    {
        $account = Azure::where('user_id', session('user_id'))->find($id);

        if (!$account) {
            return json(Tools::msg('0', '更新失败', '账户不存在'));
        }
        try {
            $count = AzureApi::getAzureVirtualMachines($account->id, self::clientForAccount($account));
        } catch (\Exception $e) {
            return json(Tools::msg('0', '更新失败', '请核对订阅、应用授权及代理配置'));
        }

        $content = $count !== 0 ? '加载了 ' . $count . ' 个新资源' : '没有新的资源需要加载';

        return json(Tools::msg('1', '更新结果', $content));
    }

    public function checkMalaysiaWest($id)
    {
        $account = Azure::where('user_id', session('user_id'))->find($id);
        if ($account === null) {
            return json(Tools::msg('0', 'Malaysia West 检查失败', 'Azure 账户不存在或不属于当前用户'));
        }

        $location = 'malaysiawest';

        try {
            $proxy_url = ProxyController::getProxyUrlForAccount($account);
            $proxy_label = ProxyController::getProxyLabelForAccount($account);
            $client = ProxyController::createGuzzleClient($proxy_url, [], false);
        } catch (\Exception $e) {
            return json(Tools::msg('0', 'Malaysia West 检查失败', '请核对授权和代理配置'));
        }

        $providers = ['Microsoft.Compute', 'Microsoft.Network', 'Microsoft.Capacity'];
        $provider_lines = [];
        $provider_status = [];

        foreach ($providers as $provider) {
            $registered = false;
            $state = 'Registering';
            try {
                AzureApi::registerMainAzureProviders($client, $account, $provider);
                $registered = true;
            } catch (\Exception $e) {
                $state = '注册失败，请核对授权和代理配置';
            }

            try {
                $provider_data = AzureApi::getAzureProvider($client, $account, $provider);
                $state = $provider_data['registrationState'] ?? $state;
                $registered = $registered || in_array($state, ['Registered', 'Registering'], true);
            } catch (\Exception $e) {
                if ($registered) {
                    $state = 'Registering';
                } else {
                    $state = '读取失败，请核对授权和代理配置';
                }
            }

            $provider_status[$provider] = $registered;
            $provider_lines[] = $provider . ': ' . $state;
        }

        if (!empty($provider_status['Microsoft.Compute']) && !empty($provider_status['Microsoft.Network'])) {
            $account->providers_register = 1;
        }
        if (!empty($provider_status['Microsoft.Capacity'])) {
            $account->reg_capacity = 1;
        }

        $subscription_state = 'Unknown';
        $subscription_name = '';
        try {
            $sub_info = AzureApi::getAzureSubscription($account->id, $client);
            $subscription = self::findAzureSubscription($sub_info, $account->az_sub_id);
            if (!empty($subscription)) {
                $subscription_state = $subscription['state'] ?? 'Unknown';
                $subscription_name = $subscription['displayName'] ?? '';
                $account->az_sub = json_encode($sub_info);
                $account->az_sub_status = $subscription_state;
                if (isset($subscription['subscriptionPolicies']['quotaId'])) {
                    $account->az_sub_type = self::discern($subscription['subscriptionPolicies']['quotaId']);
                }
                $account->az_sub_updated_at = time();
            }
        } catch (\Exception $e) {
            $subscription_state = '读取失败，请核对授权和代理配置';
        }

        $account->updated_at = time();
        $account->save();

        $location_status = 'Unknown';
        try {
            $locations = AzureApi::getAzureSubscriptionLocations($account, $client);
            $location_status = 'Not listed';
            foreach ($locations['value'] ?? [] as $item) {
                if (strtolower($item['name'] ?? '') === $location) {
                    $location_status = 'Listed: ' . ($item['displayName'] ?? 'Malaysia West');
                    break;
                }
            }
        } catch (\Exception $e) {
            $location_status = '读取失败，请核对授权和代理配置';
        }

        $sku_total = 0;
        $available_skus = [];
        $sku_status = '';
        try {
            $skus = AzureApi::getResourceSkusList($client, $account, $location);
            foreach ($skus['value'] ?? [] as $sku) {
                if (($sku['resourceType'] ?? '') !== 'virtualMachines') {
                    continue;
                }
                ++$sku_total;
                $sku_name = $sku['name'] ?? '';
                if ($sku_name !== '' && !Str::contains($sku_name, 'p') && !UserAzureServer::hasSkuRestrictionForLocation($sku, $location)) {
                    $available_skus[] = $sku_name;
                }
            }
            sort($available_skus);
            $sku_status = count($available_skus) . ' available / ' . $sku_total . ' total';
        } catch (\Exception $e) {
            $sku_status = '读取失败，请核对授权和代理配置';
        }

        $core_quota = 'Unknown';
        $family_quotas = [];
        try {
            $quotas = AzureApi::getQuota($account, $location, $client);
            foreach ($quotas['value'] ?? [] as $quota) {
                $properties = $quota['properties'] ?? [];
                $name = $properties['name']['value'] ?? '';
                $note = $properties['name']['localizedValue'] ?? $name;
                $usage = $properties['currentValue'] ?? 0;
                $limit = $properties['limit'] ?? 0;
                if ($name === 'cores') {
                    $core_quota = $usage . ' / ' . $limit;
                }
                if ((int) $limit > 0 && $name !== 'cores') {
                    $family_quotas[] = $note . ': ' . $usage . ' / ' . $limit;
                }
            }
        } catch (\Exception $e) {
            $core_quota = '读取失败，请核对授权和代理配置';
        }

        $preview_skus = array_slice($available_skus, 0, 20);
        $lines = [
            '代理　' . $proxy_label,
            '订阅　' . trim($subscription_name . ' ' . $subscription_state),
            ...$provider_lines,
            '地区　' . $location_status,
            '规格　' . $sku_status,
            '核心配额　' . $core_quota,
        ];
        if ($preview_skus) {
            $lines[] = '可用规格示例　' . implode(', ', $preview_skus);
        }
        if ($family_quotas) {
            $lines[] = '系列配额';
            array_push($lines, ...array_slice($family_quotas, 0, 12));
        }
        $lines[] = '注册中时请等待 1 至 5 分钟后重新检查。可用容量以 Azure 实际部署结果为准。';
        $text = implode("\n", $lines);
        // The account list uses an HTML dialog. The create screen uses a text node.
        return json(Tools::msg('1', 'Malaysia West 检查结果', nl2br(self::escapeHtml($text))) + ['text' => $text]);
    }

    public static function findAzureSubscription(array $sub_info, ?string $subscription_id): array
    {
        foreach ($sub_info['value'] ?? [] as $subscription) {
            if ($subscription_id && strcasecmp($subscription['subscriptionId'] ?? '', $subscription_id) === 0) {
                return $subscription;
            }
        }

        return $subscription_id ? [] : ($sub_info['value']['0'] ?? []);
    }

    private static function escapeHtml($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    public function deleteAzureDisabledSubscription()
    {
        $accounts = Azure::where('user_id', session('user_id'))
            ->where('az_sub_status', '<>', 'Enabled')
            ->select();

        $count = $accounts->count();
        $content = $count !== 0 ? '删除了 ' . $count . ' 个账户' : '没有需要删除的账户';

        if ($count === 0) {
            return json(Tools::msg('0', '删除结果', $content));
        }

        foreach ($accounts as $account) {
            $servers = AzureServer::where('user_id', $account->user_id)->where('account_id', $account->id)->select();
            if ($servers->count() > 0) {
                try {
                    $cycle = new AzureRecycle();
                    $cycle->user_id = session('user_id');
                    $cycle->az_email = $account->az_email;
                    $cycle->az_sub_type = $account->az_sub_type;
                    $cycle->user_mark = $account->user_mark;
                    $cycle->bill_charges = self::accountCost($account)['total'];
                    $cycle->life_cycle = self::getEarliestTime($account);
                    $cycle->created_at = time();
                    $cycle->save();
                } catch (\Exception $e) {
                    // to do
                }
            }

            $servers->delete();
            Azure::destroy($account->id);
        }

        return json(Tools::msg('1', '删除结果', $content));
    }

    private static function validGroupName(string $name): bool
    {
        return preg_match('/^[\p{L}\p{Nd}._()-]{1,90}$/uD', $name) === 1 && !str_ends_with($name, '.');
    }

    private static function validAzureUuid(string $value): bool
    {
        return preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $value) === 1;
    }

    public function deleteResourceGroup()
    {
        if (!$this->request->isDelete() || !$this->validCloudToken()) {
            return json(Tools::msg('0', '删除失败', '请刷新页面后再操作'), 403);
        }
        $path = input('url/s', '');
        if (!preg_match('~^/subscriptions/([a-f0-9-]+)/resourcegroups/([^/]+)$~iD', $path, $parts)
            || !self::validAzureUuid($parts[1]) || !self::validGroupName($parts[2])
            || $parts[2] !== input('confirm/s', '')) {
            return json(Tools::msg('0', '删除失败', '请核对资源组名称'));
        }
        $account = Azure::where('user_id', session('user_id'))->where('az_sub_id', $parts[1])->find(input('account_id/d', 0));
        if (!$account) {
            return json(Tools::msg('0', '删除失败', '未找到关联账户'));
        }
        try {
            AzureApi::deleteAzureResourcesGroup($account->id, $account->az_sub_id, $parts[2], self::clientForAccount($account));
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '删除失败', '请检查订阅、资源锁和操作权限'));
        }
        AzureServer::where('user_id', session('user_id'))->where('account_id', $account->id)
            ->where('resource_group', $parts[2])->update(['status' => 'PowerState/deleting']);
        return json(Tools::msg('1', '已提交资源组删除请求', '请稍后重新同步云端资源以核对删除结果'));
    }

    public function readResourceGroupsList($id)
    {
        $account = Azure::where('user_id', session('user_id'))->find($id);
        if ($account === null) {
            return View::fetch('../app/view/user/reject.html');
        }

        $count = 0;
        $ip_set = [];
        $server_id_set = [];
        $error = '';
        $resources = ['value' => []];
        $virtual_machines = [];

        if (!self::validAzureUuid((string) $account->az_sub_id)) {
            $error = '请先到账户列表刷新订阅状态，确认订阅 ID 有效后再查看资源组。';
        } else {
            try {
                $client = self::clientForAccount($account);
                $resources = AzureApi::getAzureResourceGroupsList($id, $account->az_sub_id, $client);
                $virtual_machines = AzureApi::readAzureVirtualMachinesList($id, $account->az_sub_id, $client);
            } catch (\Throwable $e) {
                $error = '无法加载资源组，请检查订阅、网络和访问权限。';
                $resources = ['value' => []];
                $virtual_machines = [];
            }
        }

        $server_ip_set = [];
        $servers = AzureServer::where('user_id', session('user_id'))
            ->where('account_id', $id)
            ->select();
        foreach ($servers as $server) {
            $server_id_set[$server->vm_id] = $server->id;
            $server_ip_set[$server->vm_id] = $server->ip_address ?? 'null';
        }

        View::assign('count', $count);
        View::assign('resources', $resources);

        foreach ($virtual_machines as $index => $vm) {
            $vm_id = (string) ($vm['properties']['vmId'] ?? '');
            if (!self::validAzureUuid($vm_id)) {
                unset($virtual_machines[$index]);
                continue;
            }
            $virtual_machines[$index]['panel_group'] = explode('/', (string) ($vm['id'] ?? ''))[4] ?? '—';
            if (!isset($server_id_set[$vm_id])) {
                try {
                    $details = explode('/', $vm['properties']['networkProfile']['networkInterfaces']['0']['id']);
                    $network = AzureApi::getAzureNetworkInterfacesDetails($id, $details['8'], $details['4'], $details['2'], $client ?? null);
                    $ip_set[$vm_id] = $network['properties']['ipConfigurations']['0']['properties']['publicIPAddress']['properties']['ipAddress'] ?? 'null';
                } catch (\Throwable $e) {
                    $ip_set[$vm_id] = 'null';
                }
                $virtual_machines[$index]['panel_server_id'] = 0;
            } else {
                $ip_set[$vm_id] = $server_ip_set[$vm_id] ?? 'null';
                $virtual_machines[$index]['panel_server_id'] = $server_id_set[$vm_id];
            }
            $virtual_machines[$index]['panel_ip_address'] = $ip_set[$vm_id];
        }

        View::assign('virtual_machines', $virtual_machines);
        View::assign('ip_set', $ip_set);
        View::assign('server_id_set', $server_id_set);
        View::assign('error', $error);
        View::assign('account_id', (int) $account->id);
        View::assign('bound_proxy_id', (int) ($account->proxy_id ?? 0));
        View::assign('proxies', $this->getProxies());
        return View::fetch('../app/view/user/azure/resources.html');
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

    /**
     * 按账号绑定的代理构造 Guzzle 客户端，供 AzureApi 各方法复用。
     */
    private static function clientForAccount($account)
    {
        return ProxyController::createGuzzleClient(ProxyController::getProxyUrlForAccount($account), [], false);
    }

    /**
     * 把表单的 proxy_mode(none/default/pool:ID) + proxy_id 映射为账号绑定 proxy_id。
     * 约定：0=不使用代理，-1=跟随默认代理，正数=具体 user_proxy.id
     */
    private static function resolveBoundProxyId(): int
    {
        $proxy_mode = trim((string) input('proxy_mode/s', ''));
        $proxy_id = (int) input('proxy_id/d', 0);
        $user_id = (int) session('user_id');

        if ($proxy_mode === 'default') {
            return -1;
        }
        if ($proxy_mode === 'none' || $proxy_mode === '') {
            return 0;
        }
        if ($proxy_id <= 0 && str_starts_with($proxy_mode, 'pool:')) {
            $proxy_id = (int) substr($proxy_mode, 5);
        }

        return ProxyController::normalizeBoundProxyId($proxy_id, $user_id);
    }

    public function readResourceGroup($id, $name)
    {
        $account = Azure::where('user_id', session('user_id'))->find($id);
        if ($account === null) {
            return View::fetch('../app/view/user/reject.html');
        }

        $name = rawurldecode($name);
        if (!self::validGroupName($name) || !self::validAzureUuid((string) $account->az_sub_id)) {
            return response('资源组名称或订阅 ID 无效', 422);
        }
        try {
            $groups = AzureApi::getAzureResourceGroup($account, $name, self::clientForAccount($account));
            if (!is_array($groups['value'] ?? null)) {
                throw new \UnexpectedValueException();
            }
        } catch (\Throwable $e) {
            return response('无法读取资源组，请核对资源组名称、订阅和权限', 502);
        }

        View::assign('groups', $groups);
        return View::fetch('../app/view/user/azure/groups.html');
    }

    public function queryAccountQuota($id)
    {
        $account = Azure::where('user_id', session('user_id'))->find($id);
        if (!$account) {
            return json(Tools::msg('0', '查询失败', '账户不存在或不可用'), 404);
        }
        $location = input('post.location');
        if (!AzureApi::validQuotaTarget($account, $location)) {
            return json(Tools::msg('0', '查询失败', '请选择有效地区并确认订阅 ID 已同步'), 422);
        }

        try {
            $client = self::clientForAccount($account);
            if ((int) $account->reg_capacity === 0) {
                AzureApi::registerMainAzureProviders($client, $account, 'Microsoft.Capacity');
                $account->reg_capacity = 1;
                $account->save();
            }
            $result = AzureApi::getQuota($account, $location, $client);
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '查询失败', '无法读取配额，请检查订阅和权限，首次注册可能需要等待几分钟'), 502);
        }

        $data = [];
        foreach ($result['value'] as $item) {
            $quota = $item['properties'] ?? [];
            $data[] = [
                'note' => $quota['name']['localizedValue'] ?? '',
                'name' => $quota['name']['value'] ?? '',
                'usage' => $quota['currentValue'] ?? '—',
                'limit' => $quota['limit'] ?? '—',
            ];
        }
        array_multisort(array_column($data, 'limit'), SORT_DESC, $data);
        return json(['result' => $data]);
    }
}
