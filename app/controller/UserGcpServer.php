<?php

namespace app\controller;

use app\model\Gcp;
use app\model\User;
use app\service\GcpInstanceConfig;
use think\facade\View;

class UserGcpServer extends UserGcpBase
{
    public function index()
    {
        return $this->page('index');
    }

    public function create()
    {
        View::assign('images', GcpInstanceConfig::images());
        return $this->page('create');
    }

    private function page(string $page)
    {
        View::assign([
            'accounts' => Gcp::where('user_id', session('user_id'))->withoutField('credentials')->order('id', 'desc')->select(),
            'selected_id' => input('id/d', 0),
            'quick_preset' => GcpInstanceConfig::quickPreset(),
            'quick_image' => GcpInstanceConfig::images()[GcpInstanceConfig::quickPreset()['image']]['label'],
        ]);
        return View::fetch('../app/view/user/gcp/server/' . $page . '.html');
    }

    public function read($id)
    {
        return $this->result(fn () => $this->api($this->account((int) $id))->instances());
    }

    public function options()
    {
        return $this->result(function () {
            $api = $this->api($this->account(input('account_id/d', 0)));
            $zone = input('zone/s', '');
            return $zone === '' ? ['zones' => $api->zones()] : $api->zoneOptions($zone);
        });
    }

    public function save()
    {
        return $this->mutate('POST', function () {
            $api = $this->api($this->account(input('account_id/d', 0)));
            $input = [];
            foreach (['zone', 'name', 'machine_type', 'subnetwork', 'image', 'disk_size', 'disk_type', 'username', 'ssh_key', 'description', 'startup_script', 'tags', 'public_ipv4'] as $key) {
                $input[$key] = input($key . '/s', '');
            }
            return $this->submitted($api->createInstance($input), $input['zone']);
        });
    }

    public function update($id)
    {
        return $this->mutate('PUT', function () use ($id) {
            $api = $this->api($this->account((int) $id));
            $zone = input('zone/s', '');
            $action = input('action/s', '');
            if (!in_array($action, ['start', 'stop', 'reset'], true)) {
                throw new \InvalidArgumentException('不支持的实例操作');
            }
            return $this->submitted($api->action($zone, input('name/s', ''), $action), $zone);
        });
    }

    public function quickCreate()
    {
        return $this->mutate('POST', function () {
            $account = $this->account(input('account_id/d', 0));
            $user = User::find((int) session('user_id'));
            $personalise = $user === null ? [] : json_decode((string) $user->personalise, true);
            // Read the current owner's VM password on the server; ignore browser-supplied defaults/passwords.
            $data = $this->api($account)->createQuickInstance(is_array($personalise) ? $personalise : []);
            return $this->submitted($data['operation'], $data['instance']['zone']) + ['instance' => $data['instance']];
        });
    }

    public function delete($id)
    {
        return $this->mutate('DELETE', function () use ($id) {
            $api = $this->api($this->account((int) $id));
            $zone = input('zone/s', '');
            return $this->submitted($api->action($zone, input('name/s', ''), 'delete'), $zone);
        });
    }

    public function operation()
    {
        return $this->result(fn () => $this->api($this->account(input('account_id/d', 0)))->operation(input('zone/s', ''), input('operation/s', '')));
    }

    public function changeIp()
    {
        return $this->ipAction(true);
    }

    public function addIpv4()
    {
        return $this->ipAction(false);
    }

    private function ipAction(bool $change)
    {
        return $this->mutate('POST', function () use ($change) {
            $api = $this->api($this->account(input('account_id/d', 0)));
            $zone = input('zone/s', '');
            $method = $change ? 'changeIpv4' : 'addIpv4';
            return $this->submitted($api->$method($zone, input('name/s', ''), input('nic/s', 'nic0')), $zone);
        });
    }
}
