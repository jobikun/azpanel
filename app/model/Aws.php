<?php
declare(strict_types=1);

namespace app\model;

use app\controller\AwsList;
use think\Model;

class Aws extends Model
{
    public function regionQuotas(): array
    {
        $value = $this->quota;
        // Old imports may have encoded the JSON column twice.
        for ($i = 0; is_string($value) && $i < 2; $i++) {
            $value = json_decode($value, true);
        }
        return is_array($value) ? array_intersect_key($value, AwsList::instanceRegion()) : [];
    }

    public static function quotaAvailable(array $quota): bool
    {
        return (bool) array_filter($quota, 'is_numeric');
    }

    public function judgmentState(): string
    {
        return (int) $this->disable === 1 ? 'Disabled' : 'Enabled';
    }

    public function getQuotaText(): string
    {
        $regions = AwsList::instanceRegion();
        $text = [];
        foreach ($this->regionQuotas() as $key => $value) {
            $text[] = $regions[$key] . (is_numeric($value) ? " {$value} vCPU" : ' 未获取');
        }
        return $text ? implode(' · ', $text) : '暂无配额数据';
    }
}
