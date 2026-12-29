<?php

namespace App\Plan\Prices\Entity;

use App\Plan\Prices\Service\Offer;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'price_competitor_item')]
#[ORM\Index(name: 'idx_price_competitor_item_snapshot', columns: ['snapshot_id'])]
class CompetitorPrice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: PriceSnapshot::class, inversedBy: 'items')]
        #[ORM\JoinColumn(name: 'snapshot_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        private PriceSnapshot $snapshot,
        #[ORM\Column(type: 'string', length: 255)]
        private string $name,
        #[ORM\Column(type: 'decimal', precision: 12, scale: 2)]
        private string $price,
        #[ORM\Column(type: 'string', length: 120, options: ['default' => ''])]
        private string $category = '',
        #[ORM\Column(type: 'string', length: 20, options: ['default' => ''])]
        private string $unit = '',
        #[ORM\Column(type: 'string', length: 500, nullable: true)]
        private ?string $url = null,
    ) {
    }

    public static function from(PriceSnapshot $snapshot, Offer $offer): self
    {
        return new self(
            $snapshot,
            mb_substr($offer->name, 0, 255),
            number_format($offer->price, 2, '.', ''),
            mb_substr($offer->category, 0, 120),
            mb_substr($offer->unit, 0, 20),
            $offer->url === null ? null : mb_substr($offer->url, 0, 500),
        );
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSnapshot(): PriceSnapshot
    {
        return $this->snapshot;
    }

    public function toOffer(): Offer
    {
        return new Offer($this->name, (float) $this->price, $this->category, $this->unit, $this->url);
    }
}
