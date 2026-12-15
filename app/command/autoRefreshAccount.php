<?php
declare(strict_types=1);

namespace app\command;

use app\controller\Notify;
use app\controller\UserAzure;
use app\model\AutoRefresh;
use app\model\Azure;
use app\model\AzureServer;
use app\model\Config;
use app\model\User;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Log;

class autoRefreshAccount extends Command
{
    protected function configure()
    {
        // 指令配置
        $this->setName('autoRefreshAccount')
            ->setDescription('Automatically refresh account subscription status');
    }

    protected function execute(Input $input, Output $output)
    {
        $hour = date('H'); // 00-23
        $telegram_notify = Config::obtain('telegram_notify');

        $all_tasks = AutoRefresh::where('function_swicth', '1')->select();

        foreach ($all_tasks as $task) {
            if ($hour % $task->rate === 0) {
                $count = 0;
                $text = '以下账户订阅状态发生了变动：';

                $accounts = Azure::where('user_id', $task->user_id)
                    ->where('az_sub_status', '<>', 'Disabled')
                    ->where('az_sub_status', '<>', 'Warned')
                    ->where('az_sub_status', '<>', 'Invalid')
                    ->select();

                foreach ($accounts as $account) {
                    try {
                        UserAzure::refreshSubscription($account);
                        if ($account->az_sub_status !== 'Enabled') {
                            $count += 1;
                            $text .= PHP_EOL . $account->az_email . ' (' . $account->az_sub_type . ') ' . ' [' . $account->az_sub_status . ']';
                            $text .= PHP_EOL . '└';

                            $servers = AzureServer::where('account_id', $account->id)->select();
                            foreach ($servers as $server) {
                                $text .= $server->name . ',';
                            }

                            // $text .= '合计' . $servers->count() . '台虚拟机';

                            UserAzure::refreshTheResourceStatusUnderTheAccount($account);
                        }
                    } catch (\Exception $e) {
                        Log::write('Azure 账户 ' . $account->id . ' 刷新失败，请核对授权和网络', 'refresh_error');
                    }
                }

                if ($telegram_notify === true && $count !== 0 && $task->push_swicth === 1) {
                    $user = User::where('id', $task->user_id)->find();
                    if (isset($user->notify_tgid)) {
                        try {
                            Notify::telegram($user->notify_tgid, $text);
                        } catch (\Exception $e) {
                            Log::write('推送失败，请检查通知配置', 'push_error');
                        }
                    }
                }
            }
        }

        $output->writeln("<info>All tasks completed.</info>");
    }
}
