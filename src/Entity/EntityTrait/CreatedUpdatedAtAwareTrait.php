<?php

namespace App\Entity\EntityTrait;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/*
 * Add #[ORM\HasLifecycleCallbacks()] and use prePersist and preUpdate methods
 */
trait CreatedUpdatedAtAwareTrait
{
    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE, nullable: false)]
    private DateTimeImmutable $created_at;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private DateTimeImmutable $updated_at;

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->created_at;
    }

    public function setCreatedAt(DateTimeImmutable $created_at): self
    {
        $this->created_at = $created_at;

        return $this;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updated_at;
    }

    public function setUpdatedAt(DateTimeImmutable $updated_at): self
    {
        $this->updated_at = $updated_at;

        return $this;
    }

    #[ORM\PrePersist]
    public function prePersist(): void
    {
        $this->created_at = new DateTimeImmutable()->setTimezone(new DateTimeZone('Europe/Kyiv'));
        $this->updated_at = new DateTimeImmutable()->setTimezone(new DateTimeZone('Europe/Kyiv'));
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updated_at = new DateTimeImmutable()->setTimezone(new DateTimeZone('Europe/Kyiv'));
    }
}
