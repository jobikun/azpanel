<?php

namespace app\controller;

use app\controller\Notify;
use app\controller\Tools;
use app\model\Config;
use think\facade\View;
use think\facade\Db;

class AdminSetting extends AdminBase
{
    private const SECRETS = ['hcaptcha_secret', 'smtp_password', 'telegram_token', 'ali_ak', 'ali_sk'];

    private static function publicSettings(string $name): array
    {
        return array_diff_key(Config::group($name), array_flip(self::SECRETS));
    }

    private function saveSettings(array $items, bool $required = false)
    {
        $values = [];
        foreach ($items as $item) {
            $value = input($item . '/s', '');
            if (in_array($item, self::SECRETS, true) && $value === '') {
                if ($required && (string) Config::obtain($item) === '') {
                    return json(Tools::msg('0', '保存失败', '请先填写必要的凭据'));
                }
                continue;
            }
            if ($required && trim($value) === '') {
                return json(Tools::msg('0', '保存失败', '请填写所有必要项目'));
            }
            $values[$item] = $value;
        }
        if (in_array('smtp_host', $items, true) && !isset($values['smtp_password'])
            && ($values['smtp_host'] !== Config::obtain('smtp_host')
                || $values['smtp_username'] !== Config::obtain('smtp_username')
                || $values['smtp_port'] !== (string) Config::obtain('smtp_port'))) {
            return json(Tools::msg('0', '保存失败', '更换发信服务器、端口或账户时请重新填写密码'));
        }
        if (isset($values['ali_ak']) !== isset($values['ali_sk'])) {
            return json(Tools::msg('0', '保存失败', '请同时填写 AccessKey ID 和 Secret，或均留空'));
        }
        Db::transaction(static function () use ($values) {
            foreach ($values as $item => $value) {
                Config::where('item', $item)->update(['value' => $value]);
            }
        });
        return json(Tools::msg('1', '保存结果', '保存成功'));
    }

    public function baseIndex()
    {
        View::assign('switch', Config::group('switch'));
        View::assign('register', Config::group('register'));
        View::assign('verify', self::publicSettings('verification_code'));
        return View::fetch('../app/view/admin/setting/index.html');
    }

    public function baseSave()
    {
        $class = input('class/s');

        if ($class === 'notify') {
            $list = ['email_notify', 'telegram_notify'];
        } elseif ($class === 'register') {
            $list = ['allow_public_reg', 'reg_email_veriy'];
        } elseif ($class === 'verify') {
            $list = ['captcha_provider', 'registration_verification_code', 'login_verification_code', 'reset_password_verification_code', 'create_virtual_machine_verification_code'];
        } elseif ($class === 'hcaptcha') {
            $list = ['hcaptcha_secret', 'hcaptcha_site_key'];
        }

        if (!isset($list)) {
            return json(Tools::msg('0', '保存失败', '设置分组无效'));
        }
        return $this->saveSettings($list);
    }

    public function emailIndex()
    {
        View::assign('smtp', self::publicSettings('smtp'));
        return View::fetch('../app/view/admin/setting/email.html');
    }

    public function emailSave()
    {
        $list = ['smtp_host', 'smtp_username', 'smtp_password', 'smtp_port', 'smtp_name', 'smtp_sender'];

        return $this->saveSettings($list, true);
    }

    public function emailPushTest()
    {
        $recipient = input('recipient/s');

        if ($recipient === '') {
            return json(Tools::msg('0', '发送失败', '请填写收件人'));
        }

        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return json(Tools::msg('0', '发送失败', '邮箱格式不规范'));
        }

        try {
            Notify::email($recipient, '测试邮件', '这是一封测试邮件。如果你能收到，则可确认邮件推送功能工作正常');
        } catch (\Exception $e) {
            return json(Tools::msg('0', '发送失败', '请核对通知配置和网络连接'));
        }

        return json(Tools::msg('1', '发送结果', '发送成功'));
    }

    public function telegramPushTest()
    {
        $recipient = input('recipient/s');

        if ($recipient === '') {
            return json(Tools::msg('0', '发送失败', '请填写收信用户 uid'));
        }

        try {
            Notify::telegram($recipient, '这是一条测试消息。如果你能收到，则可确认 Telegram 推送功能工作正常');
        } catch (\Exception $e) {
            return json(Tools::msg('0', '发送失败', '请核对通知配置和网络连接'));
        }

        return json(Tools::msg('1', '发送结果', '发送成功'));
    }

    public function telegramIndex()
    {
        View::assign('telegram', self::publicSettings('telegram'));
        return View::fetch('../app/view/admin/setting/telegram.html');
    }

    public function telegramSave()
    {
        $list = ['telegram_account', 'telegram_token'];

        return $this->saveSettings($list, true);
    }

    public function customIndex()
    {
        View::assign('custom', Config::group('custom'));
        return View::fetch('../app/view/admin/setting/custom.html');
    }

    public function customSave()
    {
        $list = ['custom_text', 'custom_script'];

        return $this->saveSettings($list);
    }

    public function resolvIndex()
    {
        View::assign('config', self::publicSettings('resolv'));
        return View::fetch('../app/view/admin/setting/resolv.html');
    }

    public function resolvSave()
    {
        $list = ['ali_whitelist', 'resolv_sync', 'sync_immediately_after_creation', 'ali_domain', 'ali_ak', 'ali_sk', 'ali_ttl'];

        return $this->saveSettings($list);
    }
}
