<?php

namespace App\Plan\Files\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Файл, який автор прибрав зі свого повідомлення під час правки (задача чи «Звʼязок»).
 * Рядок вкладення зникає, а сам файл лишається у сховищі за path, і тут — хто, коли
 * й що саме прибрав. Людям у стрічці не показується: лише для аудиту й відновлення.
 */
#[ORM\Entity]
#[ORM\Table(name: 'plan_removed_file')]
#[ORM\Index(name: 'idx_plan_removed_file_message', columns: ['source', 'message_id'])]
class RemovedFile
{
    public const string SOURCE_TASK = 'task';
    public const string SOURCE_ZVYAZOK = 'zvyazok';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'removed_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $removedAt;

    public function __construct(
        #[ORM\Column(name: 'source', type: Types::STRING, length: 16)]
        private string $source,
        #[ORM\Column(name: 'file_id', type: Types::INTEGER)]
        private int $fileId,
        #[ORM\Column(name: 'message_id', type: Types::INTEGER)]
        private int $messageId,
        /** Задача або чат, де було повідомлення. */
        #[ORM\Column(name: 'subject_id', type: Types::INTEGER)]
        private int $subjectId,
        #[ORM\Column(name: 'original_name', type: Types::STRING, length: 255)]
        private string $originalName,
        #[ORM\Column(name: 'mime', type: Types::STRING, length: 127)]
        private string $mime,
        #[ORM\Column(name: 'size', type: Types::INTEGER)]
        private int $size,
        #[ORM\Column(name: 'sha256', type: Types::STRING, length: 64)]
        private string $sha256,
        /** Шлях у сховищі свого розділу (файл не видаляється). */
        #[ORM\Column(name: 'path', type: Types::STRING, length: 255)]
        private string $path,
        #[ORM\Column(name: 'uploaded_at', type: Types::DATETIME_IMMUTABLE)]
        private DateTimeImmutable $uploadedAt,
        #[ORM\Column(name: 'removed_by_id', type: Types::INTEGER, nullable: true)]
        private ?int $removedById = null,
    ) {
        $this->removedAt = new DateTimeImmutable();
    }

    /**
     * Для історії правок: «Прибрано: a.pdf. Додано: b.xlsx» (null — файли не мінялись).
     *
     * @param list<string> $removed
     * @param list<string> $added
     */
    public static function note(array $removed, array $added): ?string
    {
        $parts = [];

        if ($removed !== []) {
            $parts[] = 'Прибрано: ' . implode(', ', $removed);
        }

        if ($added !== []) {
            $parts[] = 'Додано: ' . implode(', ', $added);
        }

        return $parts === [] ? null : mb_substr(implode('. ', $parts), 0, 2000);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getFileId(): int
    {
        return $this->fileId;
    }

    public function getMessageId(): int
    {
        return $this->messageId;
    }

    public function getSubjectId(): int
    {
        return $this->subjectId;
    }

    public function getOriginalName(): string
    {
        return $this->originalName;
    }

    public function getMime(): string
    {
        return $this->mime;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getUploadedAt(): DateTimeImmutable
    {
        return $this->uploadedAt;
    }

    public function getRemovedById(): ?int
    {
        return $this->removedById;
    }

    public function getRemovedAt(): DateTimeImmutable
    {
        return $this->removedAt;
    }
}
