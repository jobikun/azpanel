<?php

namespace app\controller;

use app\BaseController;
use app\model\User;
use think\facade\Session;
use think\exception\HttpResponseException;

class UserBase extends BaseController
{
    final protected function requireActiveUser(): void
    {
        if ((int) session('is_login') !== 1 || (int) session('user_id') <= 0) {
            throw new HttpResponseException(redirect('/login'));
        }
        // A session is not proof that the account or its administrative role still exists.
        $user = User::where('id', (int) session('user_id'))->field('id,email,status,is_admin')->find();
        if (!$user || (int) $user->status !== 1) {
            Session::destroy();
            throw new HttpResponseException(redirect('/login'));
        }
        session('is_admin', (int) $user->is_admin === 1 ? 1 : 0);
        session('user_email', (string) $user->email);
    }

    public function initialize()
    {
        $this->requireActiveUser();
        if (!session('cloud_csrf')) {
            session('cloud_csrf', bin2hex(random_bytes(32)));
        }
        // Protect session-backed actions before controller dispatch, including
        // legacy batch actions and POSTs using ThinkPHP's method override.
        if (!in_array($this->request->method(), ['GET', 'HEAD'], true) && !$this->validCloudToken()) {
            throw new HttpResponseException(json(Tools::msg('0', '验证失败', '页面已过期，请刷新后重试'), 403));
        }
    }

    protected function validCloudToken(): bool
    {
        return hash_equals(session('cloud_csrf'), (string) $this->request->header('X-Cloud-Csrf', ''));
    }
}
