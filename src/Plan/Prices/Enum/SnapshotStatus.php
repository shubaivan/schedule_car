<?php

namespace App\Plan\Prices\Enum;

enum SnapshotStatus: string
{
    case Running = 'running';
    case Ok = 'ok';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Running => 'збирається',
            self::Ok => 'готово',
            self::Failed => 'помилка',
        };
    }
}
