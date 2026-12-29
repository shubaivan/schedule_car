<?php

namespace App\Plan\Prices\Entity;

use App\Entity\TelegramUser;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Рішення економіста щодо неточного збігу: «так, це той самий виріб» (confirmed) або
 * «не порівнювати» (competitor_name = null). Підтвердження діє, поки автоматика пропонує
 * ту саму позицію конкурента; зміниться пропозиція — збіг знову чекає перевірки.
 */
#[ORM\Entity]
#[ORM\Table(name: 'price_match_decision')]
#[ORM\UniqueConstraint(name: 'uniq_price_match_decision', columns: ['source_id', 'our_key'])]
class PriceMatchDecision
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'decided_at', type: 'datetime_immutable')]
    private DateTimeImmutable $decidedAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: PriceSource::class)]
        #[ORM\JoinColumn(name: 'source_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        private PriceSource $source,
        #[ORM\Column(name: 'our_key', type: 'string', length: 255)]
        private string $ourKey,
        #[ORM\Column(name: 'competitor_name', type: 'string', length: 255, nullable: true)]
        private ?string $competitorName,
        #[ORM\ManyToOne(targetEntity: TelegramUser::class)]
        #[ORM\JoinColumn(name: 'decided_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
        private ?TelegramUser $decidedBy,
    ) {
        $this->decidedAt = new DateTimeImmutable();
    }

    public function getSource(): PriceSource
    {
        return $this->source;
    }

    public function getOurKey(): string
    {
        return $this->ourKey;
    }

    public function getCompetitorName(): ?string
    {
        return $this->competitorName;
    }

    public function rejected(): bool
    {
        return $this->competitorName === null;
    }

    public function getDecidedBy(): ?TelegramUser
    {
        return $this->decidedBy;
    }

    public function getDecidedAt(): DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function change(?string $competitorName, ?TelegramUser $by): void
    {
        $this->competitorName = $competitorName;
        $this->decidedBy = $by;
        $this->decidedAt = new DateTimeImmutable();
    }
}
