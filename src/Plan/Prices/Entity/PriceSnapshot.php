<?php

namespace App\Plan\Prices\Entity;

use App\Entity\TelegramUser;
use App\Plan\Prices\Enum\SnapshotStatus;
use App\Plan\Prices\Repository\PriceSnapshotRepository;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/** Один збір цін джерела: прохід сайтом або завантажений файл. Історія знімків — динаміка цін. */
#[ORM\Entity(repositoryClass: PriceSnapshotRepository::class)]
#[ORM\Table(name: 'price_snapshot')]
#[ORM\Index(name: 'idx_price_snapshot_source', columns: ['source_id', 'started_at'])]
class PriceSnapshot
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: PriceSource::class)]
    #[ORM\JoinColumn(name: 'source_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private PriceSource $source;

    #[ORM\Column(name: 'started_at', type: 'datetime_immutable')]
    private DateTimeImmutable $startedAt;

    #[ORM\Column(name: 'finished_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $finishedAt = null;

    #[ORM\Column(type: 'string', length: 16, enumType: SnapshotStatus::class)]
    private SnapshotStatus $status = SnapshotStatus::Running;

    #[ORM\Column(name: 'items_count', type: 'integer', options: ['default' => 0])]
    private int $itemsCount = 0;

    /** Помилка або попередження (категорія зникла, сторінка не відповіла). */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $note = null;

    /** Назва завантаженого файла; для збору з сайту — null. */
    #[ORM\Column(name: 'file_name', type: 'string', length: 255, nullable: true)]
    private ?string $fileName = null;

    #[ORM\ManyToOne(targetEntity: TelegramUser::class)]
    #[ORM\JoinColumn(name: 'created_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?TelegramUser $createdBy = null;

    /** @var Collection<int, CompetitorPrice> */
    #[ORM\OneToMany(targetEntity: CompetitorPrice::class, mappedBy: 'snapshot', cascade: ['persist'])]
    private Collection $items;

    public function __construct(PriceSource $source, ?string $fileName = null, ?TelegramUser $createdBy = null)
    {
        $this->source = $source;
        $this->fileName = $fileName;
        $this->createdBy = $createdBy;
        $this->startedAt = new DateTimeImmutable();
        $this->items = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSource(): PriceSource
    {
        return $this->source;
    }

    public function getStartedAt(): DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function getStatus(): SnapshotStatus
    {
        return $this->status;
    }

    public function getItemsCount(): int
    {
        return $this->itemsCount;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getFileName(): ?string
    {
        return $this->fileName;
    }

    public function getCreatedBy(): ?TelegramUser
    {
        return $this->createdBy;
    }

    public function add(CompetitorPrice $item): void
    {
        $this->items->add($item);
        $this->itemsCount = $this->items->count();
    }

    public function finish(SnapshotStatus $status, ?string $note = null): void
    {
        $this->status = $status;
        $this->note = $note;
        $this->finishedAt = new DateTimeImmutable();
    }
}
