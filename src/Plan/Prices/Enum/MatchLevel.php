<?php

namespace App\Plan\Prices\Enum;

enum MatchLevel: string
{
    /** Та сама марка. */
    case Exact = 'exact';
    /** Марка без літерного хвоста: розмір той самий, армування чи виконання можуть відрізнятися. */
    case Base = 'base';
    /** Бетон з іншими F/W або розчин з іншою рухливістю. */
    case Approx = 'approx';

    public function label(): string
    {
        return match ($this) {
            self::Exact => 'точний',
            self::Base => 'за маркою',
            self::Approx => 'приблизно',
        };
    }

    /** Неточний збіг економіст підтверджує або відхиляє. */
    public function needsReview(): bool
    {
        return $this !== self::Exact;
    }
}
