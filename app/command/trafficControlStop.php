<?php
declare(strict_types=1);

namespace app\command;

use app\controller\AzureApi;
use app\controller\Notify;
use app\controller\UserAzureServer;
use app\model\AzureServer;
use app\model\ControlLog;
use app\model\ControlRule;
use app\model\ControlTask;
use app\model\User;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Log;

class trafficControlStop extends Command
{
    protected function configure()
    {
        // 指令配置
        $this->setName('trafficControlStop')
            ->setDescription('Detect server metrics and enforce preset rules');
    }

    protected function execute(Input $input, Output $output)
    {
        $servers = AzureServer::where('rule', '<>', '0')
            ->where('status', 'PowerState/running')
            ->where('skip', '<>', 1)
            ->select();

        foreach ($servers as $server) {
            $rule = ControlRule::where('user_id', $server->user_id)->find($server->rule);
            if ($rule && (int) $rule->switch === 1) {
                $now = time();
                $start_time = gmdate('Y-m-d\TH:i:s\Z', $now - $rule->interval * 3600);
                $stop_time = gmdate('Y-m-d\TH:i:s\Z', $now);
                try {
                    [$in_indicator_usage, $out_indicator_usage] = UserAzureServer::networkUsage($server, $start_time, $stop_time);

                    $poweroff = false;
                    if ($rule->index === 'traffic_in') {
                        if ($in_indicator_usage > $rule->limit) {
                            $poweroff = true;
                        }
                    }
                    if ($rule->index === 'traffic_out') {
                        if ($out_indicator_usage > $rule->limit) {
                            $poweroff = true;
                        }
                    }
                    if ($rule->index === 'traffic_in_or_out') {
                        if ($in_indicator_usage > $rule->limit || $out_indicator_usage > $rule->limit) {
                            $poweroff = true;
                        }
                    }
                    if ($rule->index === 'traffic_in_and_out') {
                        if ($in_indicator_usage + $out_indicator_usage > $rule->limit) {
                            $poweroff = true;
                        }
                    }

                    if ($poweroff) {
                        AzureApi::manageVirtualMachine('stop', $server->account_id, $server->request_url);
                        // set vm status
                        $server->status = 'PowerState/stopped';
                        $server->save();

                        if ($rule->execute_push === 1) {
                            $user = User::where('id', $rule->user_id)->find();
                            if (isset($user->notify_tgid)) {
                                try {
                                    $text = "虚拟机 {$server->name} 触发流量控制规则 {$rule->name} ，计划 {$rule->time} 小时后重新启动";
                                    Notify::telegram($user->notify_tgid, $text);
                                } catch (\Exception $e) {
                                    Log::write('推送失败，请检查通知配置', 'push_error');
                                }
                            }
                        }

                        $log = new ControlLog();
                        $log->user_id = $server->user_id;
                        $log->rule_id = $server->rule;
                        $log->rule_name = $rule->name;
                        $log->vm_id = $server->vm_id;
                        $log->vm_name = $server->name;
                        $log->action = 'stop';
                        $log->created_at = time();
                        $log->save();

                        $task = new ControlTask();
                        $task->user_id = $server->user_id;
                        $task->rule_id = $server->rule;
                        $task->vm_id = $server->vm_id;
                        $task->status = 'wait';
                        $task->recover_push = $rule->recover_push;
                        $task->created_at = time();
                        $task->execute_at = time() + ($rule->time * 3600);
                        $task->save();
                    }
                } catch (\Exception $e) {
                    Log::write('流量控制执行失败，实例记录 ' . $server->id, 'traffic_control_stop_error');
                }
            }
        }

        $output->writeln("<info>All tasks have been completed.");
    }
}
