<?php

namespace App\Plan\Prices\Service;

/** Позиція конкурента з одного знімка (сайт чи завантажений прайс). */
final readonly class Offer
{
    public function __construct(
        public string $name,
        public float $price,
        public string $category = '',
        public string $unit = '',
        public ?string $url = null,
    ) {
    }

    public function id(): string
    {
        return ($this->url ?? '') . "\n" . $this->name;
    }
}
