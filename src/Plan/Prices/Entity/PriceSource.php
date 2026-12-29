<?php

namespace App\Plan\Prices\Entity;

use App\Plan\Prices\Enum\SourceKind;
use App\Plan\Prices\Repository\PriceSourceRepository;
use Doctrine\ORM\Mapping as ORM;

/** Конкурент: Ковальська (сайт, щотижня) або Ukfreewell (лише файл прайсу). Записи — з міграції. */
#[ORM\Entity(repositoryClass: PriceSourceRepository::class)]
#[ORM\Table(name: 'price_source')]
#[ORM\UniqueConstraint(name: 'uniq_price_source_code', columns: ['code'])]
class PriceSource
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(type: 'string', length: 40)]
        private string $code,
        #[ORM\Column(type: 'string', length: 120)]
        private string $title,
        #[ORM\Column(type: 'string', length: 16, enumType: SourceKind::class)]
        private SourceKind $kind,
        #[ORM\Column(name: 'base_url', type: 'string', length: 255, nullable: true)]
        private ?string $baseUrl = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getKind(): SourceKind
    {
        return $this->kind;
    }

    public function getBaseUrl(): ?string
    {
        return $this->baseUrl;
    }
}
