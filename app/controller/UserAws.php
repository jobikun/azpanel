<?php
namespace app\controller;

use app\controller\AwsApi;
use app\controller\AwsList;
use app\controller\UserTask;
use app\model\Aws;
use app\service\AwsCredentialParser;
use app\service\AwsPanelException;
use think\facade\View;

class UserAws extends UserBase
{
    public function index()
    {
        $accounts = Aws::where('user_id', session('user_id'))
            ->order('id', 'desc')
            ->select();

        View::assign([
            'total' => $accounts->count(),
            'accounts' => $accounts,
        ]);

        return View::fetch('../app/view/user/aws/index.html');
    }

    public function searchAccount()
    {
        $s_name = input('s_name/s', '');
        $s_mark = input('s_mark/s', '');
        $s_status = input('s_status/s', 'all');

        $condition = [];
        $condition[] = ['user_id', '=', session('user_id')];
        ($s_mark !== '') && $condition[] = ['mark', '=', $s_mark];
        ($s_name !== '') && $condition[] = ['email', 'like', '%' . $s_name . '%'];
        ($s_status !== 'all') && $condition[] = ['disable', '=', $s_status];

        $data = Aws::where($condition)
            ->field('id')
            ->select();

        return json(['result' => $data]);
    }

    public function create()
    {
        $notes = Aws::where('user_id', session('user_id'))
            ->field('mark')
            ->select()
            ->toArray();

        View::assign([
            'notes' => $notes,
            'regions' => AwsList::instanceRegion(),
            'proxies' => ProxyController::getProxyOptionsForUser(),
        ]);

        return View::fetch('../app/view/user/aws/create.html');
    }

    public static function awsCertificateVerify(array $params): bool
    {
        $email = trim($params[0] ?? '');
        $aws_ak = trim($params[2] ?? '');
        $aws_sk = trim($params[3] ?? '');

        if ($email === '') {
            throw new AwsPanelException("邮箱不能为空");
        }

        if (!Tools::emailCheck($email)) {
            throw new AwsPanelException('邮箱格式无效');
        }

        if (strlen($aws_ak) !== 20) {
            throw new AwsPanelException("Access Key 长度不符要求");
        }

        if (strlen($aws_sk) !== 40) {
            throw new AwsPanelException("Secret Key 长度不符要求");
        }

        return true;
    }

    private static function normalizeRegions($regions): array
    {
        $available = array_keys(AwsList::instanceRegion());
        $selected = is_array($regions) ? array_intersect($available, array_filter($regions, 'is_string')) : [];
        return array_values($selected ?: ['ap-northeast-1']);
    }

    private static function refreshQuota(Aws $account): void
    {
        $proxy = ProxyController::getProxyUrlForAccount($account);
        $quota = [];
        foreach (self::normalizeRegions(array_keys($account->regionQuotas())) as $region) {
            $quota[$region] = AwsApi::getQuota($region, $account->ak, $account->sk, $proxy);
        }
        $account->quota = json_encode($quota);
        $account->disable = Aws::quotaAvailable($quota) ? 0 : 1;
        $account->save();
    }

    public function save()
    {
        $add_mode = input('add_mode/s', 'single');
        $requested = input('regions/a', []);
        $regions = self::normalizeRegions($requested);
        foreach ($requested as $region) {
            if (!is_string($region) || !isset(AwsList::instanceRegion()[$region])) {
                return json(Tools::msg('0', '保存失败', '请选择有效的 AWS 区域'));
            }
        }

        $email = trim(input('email/s', ''));
        $passwd = trim(input('passwd/s', ''));
        $aws_ak = trim(input('aws_ak/s', ''));
        $aws_sk = trim(input('aws_sk/s', ''));
        $user_mark = trim(input('user_mark/s', ''));
        $batch_addition = trim(input('batch_addition/s', ''));
        $smart_input = trim(input('smart_input/s', ''));
        $remark_filling = trim(input('remark_filling/s', 'input'));

        $user_id = (int) session('user_id');
        try {
            $proxy_id = ProxyController::normalizeBoundProxyId(input('proxy_id'), $user_id);
            // 用绑定的代理来做创建时的配额检测，保证添加阶段就走指定代理
            $proxy_url = ProxyController::getProxyUrlForAccount((object) ['proxy_id' => $proxy_id, 'user_id' => $user_id]);

            $array = [];
            if ($smart_input !== '') {
                $accounts = AwsCredentialParser::parse($smart_input);
            } elseif ($add_mode === 'single') {
                $accounts = [[
                    'email' => $email,
                    'passwd' => $passwd,
                    'ak' => $aws_ak,
                    'sk' => $aws_sk,
                ]];
            } else {
                $accounts = AwsCredentialParser::parse($batch_addition);
            }

            if (empty($accounts)) {
                throw new AwsPanelException("未识别到账户，请至少提供邮箱、Access Key 和 Secret Key");
            }

            foreach ($accounts as $index => $credentials) {
                $email = trim($credentials['email'] ?? '');
                $passwd = trim($credentials['passwd'] ?? '');
                $aws_ak = trim($credentials['ak'] ?? '');
                $aws_sk = trim($credentials['sk'] ?? '');

                try {
                    self::awsCertificateVerify([$email, $passwd, $aws_ak, $aws_sk]);
                } catch (AwsPanelException $e) {
                    throw new AwsPanelException('第 ' . ($index + 1) . ' 个账户识别不完整，' . $e->getMessage());
                }

                $quota = [];

                foreach ($regions as $region) {
                    try {
                        $quota[$region] = AwsApi::getQuota($region, $aws_ak, $aws_sk, $proxy_url);
                    } catch (\Throwable $e) {
                        $quota[$region] = 'null';
                    }
                }

                $array[] = [
                    'email' => $email,
                    'passwd' => $passwd,
                    'ak' => $aws_ak,
                    'sk' => $aws_sk,
                    'mark' => $remark_filling === 'input' ? $user_mark : $remark_filling,
                    'quota' => json_encode($quota, JSON_UNESCAPED_UNICODE),
                    'disable' => Aws::quotaAvailable($quota) ? 0 : 1,
                    'proxy_id' => $proxy_id,
                    'user_id' => session('user_id'),
                    'created_at' => time(),
                ];
            }

            Aws::insertAll($array);

            return json(Tools::msg('1', '保存结果', '保存成功'));
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '保存失败', AwsPanelException::message($e, '请检查账户信息、重复项及代理设置')));
        }
    }

    public function read($id)
    {
        $account = Aws::where('user_id', session('user_id'))->where('disable', 0)->find($id);

        if ($account === null) {
            return View::fetch('../app/view/user/reject.html');
        }

        if (input('action/s') === 'queryQuota') {
            $region = input('region/s', '');
            if (!isset(AwsList::instanceRegion()[$region])) {
                return json('null');
            }
            try {
                return json(AwsApi::getQuota($region, $account->ak, $account->sk, ProxyController::getProxyUrlForAccount($account)));
            } catch (\Throwable $e) {
                return json('null');
            }
        }

        if (input('action/s') === 'regionStatus') {
            $region = input('region/s', '');
            if (!isset(AwsList::instanceRegion()[$region])) {
                return json(Tools::msg('0', '查询失败', '请选择有效的 AWS 区域'));
            }
            try {
                $proxy_url = ProxyController::getProxyUrlForAccount($account);
                $client = AwsApi::createAccountClient($account->ak, $account->sk, $proxy_url);
                $status = AwsApi::getRegionOptStatus($client, $region);

                return json(Tools::msg('1', '区域状态', self::translateRegionOptStatus($status)));
            } catch (\Throwable $e) {
                return json(Tools::msg('0', '查询失败', AwsPanelException::message($e, '请检查区域、账户权限及代理设置')));
            }
        }

        if (input('action/s') === 'enableRegion') {
            if (!session('cloud_csrf') || !$this->request->isPost()
                || !$this->validCloudToken()) {
                return json(Tools::msg('0', '操作失败', '请刷新页面后再操作'), 403);
            }
            try {
                $region = input('region/s', '');

                if (!isset(AwsList::instanceRegion()[$region]) || !in_array($region, AwsList::optInRegions(), true)) {
                    throw new AwsPanelException("该区域无需申请开通");
                }

                $proxy_url = ProxyController::getProxyUrlForAccount($account);
                $client = AwsApi::createAccountClient($account->ak, $account->sk, $proxy_url);
                $status = AwsApi::getRegionOptStatus($client, $region);

                if ($status === 'ENABLED' || $status === 'ENABLED_BY_DEFAULT') {
                    return json(Tools::msg('1', '开通结果', '该区域已开通，无需重复申请'));
                }

                if ($status === 'ENABLING') {
                    return json(Tools::msg('1', '开通结果', '该区域正在开通中，请耐心等待生效'));
                }

                if ($status === 'DISABLING') {
                    return json(Tools::msg('0', '开通失败', '该区域正在停用中，请等待停用完成后再申请'));
                }

                if ($status !== 'DISABLED') {
                    throw new AwsPanelException('区域状态未确认，请稍后再试');
                }
                AwsApi::enableRegion($client, $region);

                return json(Tools::msg('1', '开通结果', '已提交开通申请，通常几分钟内生效，可通过「状态」按钮查询进度'));
            } catch (\Throwable $e) {
                return json(Tools::msg('0', '开通失败', AwsPanelException::message($e, '请检查账户权限并核对区域开通状态')));
            }
        }

        View::assign([
            'count' => 0,
            'account' => $account,
            'locations' => AwsList::instanceRegion(),
            'opt_in_regions' => AwsList::optInRegions(),
        ]);

        return View::fetch('../app/view/user/aws/read.html');
    }

    private static function translateRegionOptStatus(string $status): string
    {
        $map = [
            'ENABLED' => '已开通',
            'ENABLED_BY_DEFAULT' => '默认开通',
            'DISABLED' => '未开通',
            'ENABLING' => '开通中',
            'DISABLING' => '停用中',
        ];

        return $map[$status] ?? '未知状态';
    }

    public function edit($id)
    {
        $account = Aws::where('user_id', session('user_id'))->find($id);

        if ($account === null) {
            return View::fetch('../app/view/user/reject.html');
        }

        View::assign([
            'account' => $account,
            'proxies' => ProxyController::getProxyOptionsForUser(),
        ]);

        return View::fetch('../app/view/user/aws/edit.html');
    }

    public function update($id)
    {
        try {
            if (input('action/s') === 'refreshAll') {
                $count = 0;
                $task_uuid = input('task_uuid/s');
                $accounts = Aws::where('user_id', session('user_id'))->select();
                $task_id = UserTask::create(session('user_id'), '刷新AWS账户订阅状态', [], $task_uuid);

                foreach ($accounts as $account) {
                    try {
                        $count++;
                        UserTask::update($task_id, $count / max($accounts->count(), 1), '正在刷新 ' . $account->email);

                        self::refreshQuota($account);
                    } catch (\Throwable $e) {
                        UserTask::end($task_id, true, ['msg' => '刷新失败，请检查账户权限及代理设置']);
                        return json(Tools::msg('0', '刷新失败', AwsPanelException::message($e, '请检查账户权限及代理设置')));
                    }
                }

                UserTask::end($task_id, false);

                return json(Tools::msg('1', '刷新结果', '刷新成功'));
            }

            $account = Aws::where('user_id', session('user_id'))->find($id);
            if (!$account) {
                throw new AwsPanelException('账户不存在');
            }
            if (input('action/s') === 'refresh') {
                self::refreshQuota($account);
                return json(Tools::msg('1', '刷新结果', '刷新成功'));
            }

            if (!$this->validCloudToken()) {
                return json(Tools::msg('0', '修改失败', '页面已过期，请刷新后再试'));
            }
            $account->email = trim(input('email/s', ''));
            $password = input('passwd/s', '');
            if (input('clear_password/d', 0) === 1 || $password !== '') {
                $account->passwd = input('clear_password/d', 0) === 1 ? '' : $password;
            }
            $account->mark = trim(input('mark/s', ''));
            $ak = trim(input('ak/s', ''));
            $sk = trim(input('sk/s', ''));
            if (($ak === '') !== ($sk === '')) {
                return json(Tools::msg('0', '修改失败', '请同时填写新的 Access Key 和 Secret Key'));
            }
            if ($ak !== '') {
                $account->ak = $ak;
                $account->sk = $sk;
            }
            $account->proxy_id = ProxyController::normalizeBoundProxyId(input('proxy_id', $account->proxy_id), (int) $account->user_id);

            self::awsCertificateVerify([
                $account->email,
                $account->passwd,
                $account->ak,
                $account->sk,
            ]);

            $account->save();

            return json(Tools::msg('1', '修改结果', '修改成功'));
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '修改失败', AwsPanelException::message($e, '请检查账户信息及代理设置')));
        }
    }

    public function delete($id)
    {
        try {
            if ($id === '0') {
                Aws::where('user_id', session('user_id'))
                    ->where('disable', 1)
                    ->delete();
            } else {
                $account = Aws::where('user_id', session('user_id'))->find($id);

                if ($account === null) {
                    throw new AwsPanelException("账户不存在");
                }

                $account->delete();
            }

            return json(Tools::msg('1', '删除结果', '删除成功'));
        } catch (\Throwable $e) {
            return json(Tools::msg('0', '删除失败', AwsPanelException::message($e, '请刷新列表并检查账户状态')));
        }
    }
}
