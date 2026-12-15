<?php
namespace app\controller;

use app\controller\AzureList;
use app\controller\Notify;
use app\controller\Tools;
use app\model\Azure;
use app\model\AzureServer;
use app\model\Config;
use app\model\User;
use think\facade\Db;
use think\facade\Request;
use think\facade\View;
use think\helper\Str;

class AdminUser extends AdminBase
{
    public function index()
    {
        $users = User::paginate(10);

        View::assign('users', $users);
        View::assign('page', $users->render());
        return View::fetch('../app/view/admin/user/index.html');
    }

    public function create()
    {
        return View::fetch('../app/view/admin/user/create.html');
    }

    public function update($id)
    {
        $user = User::find($id);
        if (!$user) {
            return json(Tools::msg('0', '操作失败', '用户不存在'), 404);
        }
        if ((int) $id === (int) session('user_id')
            && ((int) input('status/d') !== 1 || (int) input('admin/d') !== 1)) {
            return json(Tools::msg('0', '修改失败', '不能停用自己或移除自己的管理员权限'));
        }
        $user->remark = input('remark/s') === '' ? null : input('remark/s');
        $user->email = input('email');
        $user->is_admin = input('admin');
        $user->status = input('status');
        $user->updated_at = time();

        if (input('passwd/s') !== '') {
            $user->passwd = Tools::encryption(input('passwd/s'));
        }

        $user->save();
        return json(Tools::msg('1', '修改结果', '修改成功'));
    }

    public function edit($id)
    {
        $user = User::find($id);
        if (!$user) {
            return response('用户不存在', 404);
        }

        View::assign('user', $user);
        return View::fetch('../app/view/admin/user/edit.html');
    }

    public function save()
    {
        $exist = User::where('email', input('email'))->find();
        if ($exist !== null) {
            return json(Tools::msg('0', '添加失败', '此邮箱已注册'));
        }

        $user = new User();
        $user->email = input('email');
        $user->is_admin = input('admin');
        $user->status = 1;
        $user->created_at = time();
        $user->updated_at = time();

        $passwd = input('passwd/s') === '' ? Str::random($length = 16) : input('passwd/s');
        $remark = input('remark/s') === '' ? null : input('remark/s');

        $user->passwd = Tools::encryption($passwd);
        $user->personalise = AzureList::defaultPersonalise();
        $user->remark = $remark;

        if (Config::obtain('email_notify')) {
            $text = '欢迎使用 Azure Panel'
            . '<br/>登录账户：' . input('email')
            . '<br/>登录密码：' . $passwd
            . '<br/>登录地址：' . Request::domain();
            Notify::email(input('email'), '登录信息', $text);
        }

        $user->save();
        return json(Tools::msg('1', '添加结果', '添加成功'));
    }

    public function remark($id)
    {
        $remark = input('remark/s');
        if ($remark === '') {
            return json(Tools::msg('0', '修改结果', '备注不能为空'));
        }

        $user = User::find($id);
        if (!$user) {
            return json(Tools::msg('0', '操作失败', '用户不存在'), 404);
        }
        $user->remark = $remark;
        $user->updated_at = time();
        $user->save();

        return json(Tools::msg('1', '修改结果', '修改成功'));
    }

    public function delete($id)
    {
        $id = (int) $id;
        if ($id === (int) session('user_id')) {
            return json(Tools::msg('0', '删除失败', '不能删除当前登录账户'));
        }

        try {
            $removed = Db::transaction(static function () use ($id) {
                $user = User::where('id', $id)->lock(true)->find();
                if (!$user) {
                    return false;
                }

                $aws = Db::table('aws')->where('user_id', $id)->column('id');
                if ($aws) {
                    Db::table('aws_server')->whereIn('account_id', $aws)->delete();
                }
                $vmIds = array_filter(Db::table('azure_server')->where('user_id', $id)->column('vm_id'));
                if ($vmIds) {
                    // Traffic is keyed by VM UUID. A second local user may still own the same VM.
                    $shared = Db::table('azure_server')->where('user_id', '<>', $id)
                        ->whereIn('vm_id', $vmIds)->column('vm_id');
                    $orphaned = array_values(array_diff($vmIds, $shared));
                    if ($orphaned) {
                        Db::table('azure_server_traffic')->whereIn('uuid', $orphaned)->delete();
                    }
                }
                foreach (['share', 'auto_refresh', 'traffic_control_task', 'traffic_control_log',
                    'traffic_control_rule', 'azure_server_resize', 'azure_server', 'azure_recycle',
                    'azure', 'aws', 'linode', 'digital_ocean_account', 'gcp_account', 'alibaba_account',
                    'user_proxy', 'ssh_key', 'task'] as $table) {
                    Db::table($table)->where('user_id', $id)->delete();
                }
                Db::table('verify')->where('email', $user->email)->delete();
                Db::table('login_log')->where('email', $user->email)->delete();
                if (Db::table('user')->where('id', $id)->delete() !== 1) {
                    throw new \RuntimeException('用户状态已改变');
                }
                return true;
            });
        } catch (\Throwable $error) {
            return json(Tools::msg('0', '删除失败', '本地数据清理未完成，已回滚。请检查数据库迁移和权限'));
        }

        return $removed
            ? json(Tools::msg('1', '删除成功', '本地用户和关联数据已删除，云端资源及计费仍保留'))
            : json(Tools::msg('0', '删除失败', '用户不存在'), 404);
    }

    public function userAssets($id)
    {
        $accounts = Azure::where('user_id', $id)->select();
        $servers = AzureServer::where('user_id', $id)->select();

        View::assign('server_count', 0);
        View::assign('account_count', 0);
        View::assign('servers', $servers);
        View::assign('accounts', $accounts);
        return View::fetch('../app/view/admin/user/assets.html');
    }

    public function userReport()
    {
        $valid_user_number = Db::table('azure_server')
            ->value('COUNT(DISTINCT user_id)');

        $azureEnabledQuery = Azure::where('az_sub_status', 'Enabled')->select();

        $valid_account_number = $azureEnabledQuery->count();
        $valid_payasyougo_account_number = $azureEnabledQuery->where('az_sub_type', 'PayAsYouGo')->count();
        $valid_students_account_number = $azureEnabledQuery->where('az_sub_type', 'Students')->count();
        $valid_freetrial_account_number = $azureEnabledQuery->where('az_sub_type', 'FreeTrial')->count();

        $data = [
            'user_number' => User::count(),
            'valid_user_number' => $valid_user_number,
            'account_number' => Azure::count(),
            'valid_account_number' => $valid_account_number,
            'valid_payasyougo_account_number' => $valid_payasyougo_account_number,
            'valid_students_account_number' => $valid_students_account_number,
            'valid_freetrial_account_number' => $valid_freetrial_account_number,
            'server_number' => AzureServer::count(),
            'valid_server_number' => AzureServer::where('status', 'PowerState/running')
                ->where('skip', '<>', 1)
                ->count(),
        ];

        View::assign('data', $data);
        return View::fetch('../app/view/admin/user/report.html');
    }
}
