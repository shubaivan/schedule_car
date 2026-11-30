<?php

namespace App\Plan\News\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Людина закрила оголошення «Що нового» — більше не показуємо. */
#[ORM\Entity]
#[ORM\Table(name: 'plan_announcement_seen')]
class AnnouncementSeen
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Announcement::class)]
    #[ORM\JoinColumn(name: 'announcement_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Announcement $announcement;

    #[ORM\Id]
    #[ORM\Column(name: 'user_id', type: Types::INTEGER)]
    private int $userId;

    #[ORM\Column(name: 'seen_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $seenAt;

    public function __construct(Announcement $announcement, int $userId)
    {
        $this->announcement = $announcement;
        $this->userId = $userId;
        $this->seenAt = new DateTimeImmutable();
    }
}
