<?php

namespace app\controller;

use app\model\Gcp;
use app\service\GcpApi;
use app\service\GcpCredentials;
use think\exception\HttpResponseException;
use think\facade\Cache;
use think\facade\View;

abstract class UserGcpBase extends UserBase
{
    public function initialize()
    {
        if ((int) session('is_login') !== 1 || (int) session('user_id') <= 0) {
            throw new HttpResponseException(redirect('/login'));
        }
        if (!session('gcp_csrf')) {
            session('gcp_csrf', bin2hex(random_bytes(32)));
        }
        if (!$this->request->isGet() && !$this->request->isHead()
            && !hash_equals(session('gcp_csrf'), (string) $this->request->header('X-Gcp-Csrf', ''))) {
            throw new HttpResponseException(json(Tools::msg('0', '请求失败', '页面验证已过期，请刷新页面后重试'), 403));
        }
        View::assign('gcp_csrf', session('gcp_csrf'));
    }

    protected function account(int $id): Gcp
    {
        $account = Gcp::where('user_id', (int) session('user_id'))->find($id);
        if ($account === null) {
            throw new \InvalidArgumentException('GCP 账户不存在或无权访问');
        }
        return $account;
    }

    protected function api(Gcp $account): GcpApi
    {
        return new GcpApi(
            GcpCredentials::parse($account->credentials),
            ProxyController::getProxyUrlForAccount($account),
            null,
            Cache::store()
        );
    }

    protected function result(callable $work)
    {
        try {
            return json(Tools::msg('1', '操作结果', '请求成功') + ['data' => $work()]);
        } catch (\Throwable $e) {
            // SQL errors can include the service-account JSON being persisted.
            $message = $e instanceof \think\db\exception\DbException || $e instanceof \PDOException
                ? '数据库操作失败，请确认已执行 GCP 数据库迁移，且未重复添加相同服务账号'
                : $e->getMessage();
            return json(Tools::msg('0', '操作失败', $message));
        }
    }

    protected function mutate(string $method, callable $work)
    {
        // ThinkPHP also permits conventional controller URLs; enforce verbs here as well as in routes.
        if ($this->request->method() !== $method) {
            return json(Tools::msg('0', '请求失败', '不支持的请求方法'), 405);
        }
        return $this->result($work);
    }

    protected function submitted(array $operation, string $zone): array
    {
        GcpApi::checkOperation($operation);
        if (empty($operation['name']) || empty($operation['status'])) {
            throw new \RuntimeException('GCP 未返回任务信息，请刷新实例确认结果');
        }
        return ['operation' => ['name' => $operation['name'], 'status' => $operation['status'], 'zone' => $zone]];
    }
}
