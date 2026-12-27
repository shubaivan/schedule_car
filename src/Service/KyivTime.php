<?php

namespace App\Service;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Час заводу. Уся система рахує дні й години в київському поясі — сервер може
 * стояти в UTC, але «завтра о 8:00» для людини одне.
 */
final class KyivTime
{
    public const string ZONE = 'Europe/Kyiv';

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(self::ZONE));
    }

    public static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone(self::ZONE));
    }

    public static function zone(): DateTimeZone
    {
        return new DateTimeZone(self::ZONE);
    }
}
