<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;

/** Local account counts. Loading a dashboard must never trigger a cloud API call. */
final class CloudInventory
{
    private const TABLES = [
        'digitalocean' => 'digital_ocean_account',
        'linode' => 'linode',
        'azure' => 'azure',
        'aws' => 'aws',
        'gcp' => 'gcp_account',
        'alibaba' => 'alibaba_account',
    ];

    public static function forUser(int $userId): array
    {
        return array_map(static fn(string $table) =>
            Db::table($table)->where('user_id', $userId)->count(), self::TABLES);
    }

    public static function siteTotals(): array
    {
        return array_map(static fn(string $table) =>
            Db::table($table)->alias('a')->join('user u', 'u.id = a.user_id')->count(), self::TABLES);
    }
}
