<?php
declare(strict_types=1);

namespace app\controller;

use app\model\User;
use app\model\UserProxy;
use app\service\CloudHttp;
use app\service\CloudProvider;
use app\service\CloudToken;
use InvalidArgumentException;
use RuntimeException;
use think\facade\View;
use think\Model;

abstract class UserCloud extends UserBase
{
    private function ownedAccounts()
    {
        return (static::MODEL)::where('user_id', (int) session('user_id'));
    }

    private function account(int $id): Model
    {
        $account = $id > 0 ? $this->ownedAccounts()->find($id) : null;
        if (!$account) {
            throw new InvalidArgumentException('账户不存在或无权访问');
        }
        return $account;
    }

    private function keyContext(): string
    {
        return static::PROVIDER . ':' . session('user_id');
    }

    private function provider(Model $account, ?string $token = null): CloudProvider
    {
        $token ??= CloudToken::open($account->token, $this->keyContext());
        $api = static::API;
        return new $api(new CloudHttp(static::PROVIDER, $token, ProxyController::getProxyUrlForAccount($account)));
    }

    private function respond(string $method, callable $operation)
    {
        if ($this->request->method() !== $method) {
            return json(['status' => 0, 'content' => '请求方法不支持'], 405);
        }
        if ($method !== 'GET' && !$this->validCloudToken()) {
            return json(['status' => 0, 'content' => '页面已过期，请刷新后重试'], 403);
        }
        try {
            $result = ['status' => 1, 'data' => $operation()];
        } catch (\Throwable $error) {
            // Never expose ORM, proxy transport or SQL exceptions to the client.
            $safe = in_array(get_class($error), [RuntimeException::class, InvalidArgumentException::class], true);
            $result = ['status' => 0, 'content' => $safe ? $error->getMessage() : '请求失败，请检查数据库迁移、代理或服务配置'];
        }
        return json($result)->header(['Cache-Control' => 'no-store']);
    }

    public function index()
    {
        $accounts = $this->ownedAccounts()->withoutField('token')->order('id', 'desc')->select();
        $proxies = UserProxy::where('user_id', session('user_id'))->where('enabled', 1)
            ->field('id,name')->order('id', 'desc')->select()->toArray();
        $options = [
            'provider' => static::PROVIDER,
            'csrf' => session('cloud_csrf'),
            'accounts' => $accounts->toArray(),
            'proxies' => $proxies,
        ];
        View::assign('cloud_options', json_encode($options, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS | JSON_THROW_ON_ERROR));
        return View::fetch('../app/view/user/cloud/index.html');
    }

    public function save()
    {
        $model = static::MODEL;
        return $this->respond('POST', fn() => $this->persist(new $model()));
    }

    public function update($id)
    {
        return $this->respond('PUT', fn() => $this->persist($this->account((int) $id)));
    }

    private function persist(Model $account): array
    {
        $account->user_id = (int) session('user_id');
        // Read only the request body. A query string must not supply a token or change a proxy.
        $data = $this->request->isPost() ? $this->request->post(false) : $this->request->put(false);
        foreach (['action', 'label', 'mark', 'token'] as $field) {
            if (array_key_exists($field, $data) && !is_string($data[$field])) {
                throw new InvalidArgumentException('账户参数格式错误');
            }
        }
        $action = $data['action'] ?? '';
        if (!in_array($action, ['', 'refresh'], true)) {
            throw new InvalidArgumentException('无效的账户操作');
        }
        if ($action === 'refresh' && !$account->id) {
            throw new InvalidArgumentException('请先添加账户');
        }
        if ($action !== 'refresh') {
            $proxy = array_key_exists('proxy_id', $data) ? $data['proxy_id'] : ($account->proxy_id ?? 0);
            if ((!is_int($proxy) && !is_string($proxy)) || (string) (int) $proxy !== (string) $proxy || (int) $proxy < -1) {
                throw new InvalidArgumentException('代理编号无效，请重新选择');
            }
            $proxy = (int) $proxy;
            if ($proxy !== ProxyController::normalizeBoundProxyId($proxy)) {
                throw new InvalidArgumentException('指定代理不可用，请重新选择');
            }
            $account->proxy_id = $proxy;
            $account->label = trim($data['label'] ?? $account->label ?? '');
            $account->mark = trim($data['mark'] ?? $account->mark ?? '');
            if ($account->label === '' || mb_strlen($account->label) > 128 || mb_strlen($account->mark) > 1000) {
                throw new InvalidArgumentException('请填写 1 至 128 字的账户名称，备注最多 1000 字');
            }
        }
        $token = $action === 'refresh' ? '' : trim($data['token'] ?? '');
        if (!$account->id && $token === '') {
            throw new InvalidArgumentException('请填写访问令牌');
        }
        if ($account->id && $token !== '' && trim((string) $account->username) === '') {
            throw new InvalidArgumentException('原账户缺少身份信息，请先使用原令牌重新验证，或单独添加账户');
        }
        if ($token !== '' || $action === 'refresh') {
            $token = $token !== '' ? $token : CloudToken::open($account->token, $this->keyContext());
            $profile = $this->provider($account, $token)->profile();
            $identity = $profile['username'] ?? null;
            if (!is_string($identity) || trim($identity) === '') {
                throw new RuntimeException('未能验证账户身份，请检查账户读取权限');
            }
            if ($account->id && $identity !== $account->username && $action !== 'refresh') {
                throw new InvalidArgumentException('新令牌属于不同账户，请单独添加');
            }
            $account->username = $identity;
            $account->email = $profile['email'] ?? '';
            $account->disable = 0;
            $account->token = CloudToken::seal($token, $this->keyContext());
        }
        if (!$account->id) {
            $account->created_at = time();
        }
        $account->updated_at = time();
        $account->save();
        return ['id' => $account->id];
    }

    public function delete($id)
    {
        return $this->respond('DELETE', function () use ($id) {
            $this->account((int) $id)->delete();
            return [];
        });
    }

    public function resources($id, $resource = 'instances')
    {
        return $this->respond('GET', function () use ($id, $resource) {
            $account = $this->account((int) $id);
            if ($account->disable) {
                throw new InvalidArgumentException('请先重新验证此账户');
            }
            return $this->provider($account)->query($resource, $this->request->get());
        });
    }

    private function dispatch(int $id, string $action, array $params): array
    {
        $account = $this->account($id);
        if ($account->disable) {
            throw new InvalidArgumentException('请先重新验证此账户');
        }
        if (static::PROVIDER === 'linode' && in_array($action, ['create', 'rebuild'], true)
            && ($params['default_password'] ?? false) === true) {
            $settings = json_decode((string) User::where('id', session('user_id'))->value('personalise'), true);
            $params['root_pass'] = $settings['vm_default_credentials'] ?? '';
            if ($params['root_pass'] === '') {
                throw new InvalidArgumentException('请先在个人资料中设置默认密码');
            }
        }
        return $this->provider($account)->mutate($action, $params);
    }

    public function action($id, $operation)
    {
        return $this->respond('POST', fn() => $this->dispatch((int) $id, $operation, $this->request->post()));
    }
}
