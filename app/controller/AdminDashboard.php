<?php

namespace app\controller;

use app\service\CloudInventory;
use think\facade\Db;
use think\facade\View;

class AdminDashboard extends AdminBase
{
    public function index()
    {
        $now = time();
        $today = strtotime('today', $now);
        $logins = $this->weeklyLogins($today, $now);
        $users = Db::table('user')
            ->fieldRaw("COUNT(*) AS total, COUNT(CASE WHEN created_at >= {$today} THEN 1 END) AS registered")
            ->select()[0];
        $tasks = Db::table('task')->where('created_at', '>=', $today)
            ->fieldRaw("COUNT(*) AS total, COUNT(CASE WHEN status = 'completed' THEN 1 END) AS completed")
            ->select()[0];

        $disk = disk_free_space('.');
        View::assign([
            'users' => $users,
            'clouds' => CloudInventory::siteTotals(),
            'tasks' => $tasks,
            'logins' => $logins,
            'today' => end($logins),
            'peak' => max(1, max(array_column($logins, 'total'))),
            'system' => [
                '操作系统' => PHP_OS,
                '服务器地址' => $_SERVER['SERVER_ADDR'] ?? gethostbyname(gethostname() ?: 'localhost'),
                '可用磁盘' => $disk === false ? '未知' : round($disk / 1e9, 2) . ' GB',
                'PHP 版本' => PHP_VERSION,
                '内存限制' => ini_get('memory_limit'),
                '运行模式' => PHP_SAPI,
                'ThinkPHP 版本' => app()->version(),
                'MySQL 版本' => Db::query('SELECT VERSION() AS db_version')[0]['db_version'],
                '系统时区' => date_default_timezone_get(),
            ],
        ]);
        return View::fetch('../app/view/admin/index.html');
    }

    private function weeklyLogins(int $today, int $now): array
    {
        // Use the application's midnight so DB server timezone settings do not shift the dates.
        $start = $today - 6 * 86400;
        $days = [];
        for ($i = 0; $i < 7; ++$i) {
            $days[$i] = [
                'date' => date('m/d', $start + $i * 86400),
                'total' => 0, 'success' => 0, 'failed' => 0,
            ];
        }
        $logs = Db::table('login_log')
            ->whereBetween('created_at', [$start, $now])
            ->fieldRaw("FLOOR((created_at - {$start}.0000) / 86400) AS day_index,
                COUNT(*) AS total, COUNT(CASE WHEN status = 1 THEN 1 END) AS success")
            ->group('day_index')->select();
        foreach ($logs as $log) {
            $day = (int) $log['day_index'];
            $days[$day]['total'] = (int) $log['total'];
            $days[$day]['success'] = (int) $log['success'];
            $days[$day]['failed'] = (int) $log['total'] - (int) $log['success'];
        }
        return $days;
    }
}
