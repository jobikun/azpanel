<?php
declare(strict_types=1);

namespace app\controller;

use think\exception\HttpResponseException;
use think\facade\View;

abstract class VmBase extends UserBase
{
    public function initialize()
    {
        parent::initialize();
        $action = strtolower($this->request->action());
        // Creation is validated by its own handler. Price/SKU/search are read-only queries.
        if (!in_array($action, ['index', 'create', 'cached', 'read', 'chart', 'edit', 'search', 'available', 'price', 'save'], true)
            && ($this->request->isGet() || !$this->validCloudToken())) {
            throw new HttpResponseException(json(['status' => 0, 'content' => '页面已过期，请刷新后重试'], 403));
        }
    }

    protected function workspace(string $provider, array $options)
    {
        $settings = ['provider' => $provider, 'csrf' => session('cloud_csrf')] + $options;
        View::assign('vm_options', json_encode($settings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT
            | JSON_HEX_APOS | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        return View::fetch('../app/view/user/' . $provider . '/server/index.html');
    }
}
