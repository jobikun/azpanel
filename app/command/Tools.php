<?php
declare(strict_types=1);

namespace app\command;

use app\controller\UserAzureServer;
use app\model\AzureServer;
use app\model\Config;
use app\model\Traffic;
use Carbon\Carbon;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;
use think\facade\Log;

class Tools extends Command
{
    public static function statisticsTraffic()
    {
        $servers = AzureServer::where('status', '<>', 'PowerState/deallocated')
            ->where('skip', 0)
            ->select();

        $day = Carbon::today()->subDay();
        $start_time = gmdate('Y-m-d\TH:i:s\Z', $day->timestamp);
        $stop_time = gmdate('Y-m-d\TH:i:s\Z', Carbon::today()->timestamp);

        foreach ($servers as $server) {
            try {
                [$in_total, $out_total] = UserAzureServer::networkUsage($server, $start_time, $stop_time);
                $statistic = new Traffic();
                $statistic->u = $in_total;
                $statistic->d = $out_total;
                $statistic->date = $day->toDateString();
                $statistic->uuid = $server->vm_id;
                $statistic->created_at = time();
                $statistic->save();
            } catch (\Exception $e) {
                // A temporary metrics error must not permanently disable this VM's traffic checks.
                Log::write('流量统计失败，请核对监控权限和网络。实例记录 ' . $server->id, 'error');
            }
        }
    }

    protected function configure()
    {
        $this->setName('tools')
            ->addOption('action', null, Option::VALUE_REQUIRED, 'action')
            ->addOption('newVersion', null, Argument::OPTIONAL, 'new version')
            ->setDescription('Website Toolbox');
    }

    protected function execute(Input $input, Output $output)
    {
        if ($input->hasOption('action')) {
            if ($input->getOption('action') === 'statisticsTraffic') {
                self::statisticsTraffic();
                $output->writeln("<info>All azure virtual machine traffic statistics are completed.</info>");
            } elseif ($input->getOption('action') === 'setVersion') {
                $version = trim($input->getOption('newVersion'));
                // 更新版本号
                $current = Config::where('item', 'version')->find();
                $current->value = $version;
                $current->save();
                // 输出提示语
                $output->writeln("<info>The version number has been updated to {$version}.</info>");
            } else {
                $output->writeln("<error>Unsupported command.</error>");
            }
        } else {
            $output->writeln('php think tools --action <action>');
            $output->writeln('statisticsTraffic - 统计流量');
            $output->writeln('setVersion <version> - 设置版本号');
        }
    }
}
