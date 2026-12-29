<?php

namespace App\Plan\Prices\Service;

/** Позиція нашого прайсу (ЗБВ, бетон чи розчин; бетон і розчин — окремо літо й зима). */
final readonly class OurPrice
{
    public const string ZBV = 'zbv';
    public const string CONCRETE = 'beton';
    public const string MORTAR = 'mortar';

    public function __construct(
        public string $group,
        public string $name,
        public float $price,
        public string $kind,
        public ?string $season = null,
    ) {
    }

    /** Стабільний ключ позиції — за ним зберігаються рішення економіста. */
    public function key(): string
    {
        return $this->kind . '|' . ($this->season ?? '') . '|' . $this->name;
    }

    public function winter(): bool
    {
        return $this->season === 'зима';
    }
}
