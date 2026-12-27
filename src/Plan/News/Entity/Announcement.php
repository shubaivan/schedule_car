<?php

namespace App\Plan\News\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * «Що нового» (Олександр 26.11): оголошення про нові можливості й виправлення.
 * Чернетка (published_at = NULL) видна лише суперадмінам; опубліковане кожен
 * побачить один раз — спливаючим вікном при наступному відкритті «Плану».
 */
#[ORM\Entity]
#[ORM\Table(name: 'plan_announcement')]
class Announcement
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'title', type: Types::STRING, length: 120)]
    private string $title = '';

    #[ORM\Column(name: 'body', type: Types::TEXT)]
    private string $body = '';

    #[ORM\Column(name: 'created_by_id', type: Types::INTEGER, nullable: true)]
    private ?int $createdById = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $updatedAt = null;

    #[ORM\Column(name: 'published_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $publishedAt = null;

    public function __construct()
    {
        $this->createdAt = new DateTimeImmutable();
    }
}
