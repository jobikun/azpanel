<?php

namespace app\controller;

use app\model\Gcp;
use app\service\GcpCredentials;
use think\facade\View;

class UserGcp extends UserGcpBase
{
    public function index()
    {
        View::assign('accounts', Gcp::where('user_id', session('user_id'))->withoutField('credentials')->order('id', 'desc')->select());
        return View::fetch('../app/view/user/gcp/index.html');
    }

    public function create()
    {
        return $this->form(['id' => 0, 'name' => '', 'mark' => '', 'proxy_id' => 0, 'project_id' => '', 'client_email' => '']);
    }

    public function edit($id)
    {
        try {
            return $this->form($this->account((int) $id)->toArray());
        } catch (\InvalidArgumentException $e) {
            return View::fetch('../app/view/user/reject.html');
        }
    }

    private function form(array $account)
    {
        unset($account['credentials']);
        View::assign(['account' => $account, 'proxies' => ProxyController::getProxyOptionsForUser()]);
        return View::fetch('../app/view/user/gcp/form.html');
    }

    public function save()
    {
        return $this->mutate('POST', fn () => $this->persist(new Gcp()));
    }

    public function update($id)
    {
        return $this->mutate('PUT', fn () => $this->persist($this->account((int) $id)));
    }

    private function persist(Gcp $account): array
    {
        $name = trim(input('name/s', ''));
        $mark = trim(input('mark/s', ''));
        if ($name === '' || mb_strlen($name) > 128 || mb_strlen($mark) > 255) {
            throw new \InvalidArgumentException('账户名称不能为空且不超过 128 个字符，备注不超过 255 个字符');
        }
        $json = trim(input('credentials/s', ''));
        $credentials = GcpCredentials::parse($json !== '' ? $json : (string) $account->credentials);
        // Replacing a key must not silently retarget all instance actions to a different project.
        if ($account->id && $account->project_id !== $credentials['project_id']) {
            throw new \InvalidArgumentException('替换密钥必须属于同一项目；其他项目请添加新账户');
        }
        $duplicate = Gcp::where('user_id', session('user_id'))
            ->where('project_id', $credentials['project_id'])->where('client_email', $credentials['client_email'])
            ->where('id', '<>', (int) $account->id)->find();
        if ($duplicate !== null) {
            throw new \InvalidArgumentException('该项目的服务账号已添加');
        }
        $account->user_id = (int) session('user_id');
        $account->name = $name;
        $account->mark = $mark;
        $account->project_id = $credentials['project_id'];
        $account->client_email = $credentials['client_email'];
        $account->credentials = json_encode($credentials, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $account->proxy_id = ProxyController::normalizeBoundProxyId(input('proxy_id/d', 0), (int) $account->user_id);
        // Save locally after format validation; a temporary API/network failure must not prevent proxy/key repair.
        if (!$account->id) {
            $account->created_at = time();
        }
        $account->updated_at = time();
        $account->save();
        return ['id' => (int) $account->id];
    }

    public function read($id)
    {
        return $this->result(function () use ($id) {
            $api = $this->api($this->account((int) $id));
            $zone = input('zone/s', '');
            return $zone === '' ? $api->project() : $api->regionQuota($zone);
        });
    }

    public function delete($id)
    {
        return $this->mutate('DELETE', function () use ($id) {
            $this->account((int) $id)->delete();
            return ['message' => '已移除本地账户，云端实例与计费不受影响'];
        });
    }
}
