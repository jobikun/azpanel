<?php
declare(strict_types=1);

namespace app\model;

use think\Model;

/**
 * @mixin \think\Model
 */
class Share extends Model
{
    public const TTL = 86400;

    public static function validToken(string $token): bool
    {
        return (bool) preg_match('/^(?:[a-f0-9]{24}|[a-f0-9]{64})$/D', $token);
    }

    public function available(int $now): bool
    {
        return (string) $this->is_use === '0' && (int) $this->created_at <= $now
            && (int) $this->created_at > $now - self::TTL;
    }

    protected $pk = 'id';
    protected $table = 'share';
}
