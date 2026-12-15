<?php
declare(strict_types=1);

namespace app\service;

/** Only panel-authored validation and recovery messages may be shown in the UI. */
final class AwsPanelException extends \InvalidArgumentException
{
    public static function message(\Throwable $error, string $fallback): string
    {
        return $error instanceof self && $error->getMessage() !== '' ? $error->getMessage() : $fallback;
    }
}
