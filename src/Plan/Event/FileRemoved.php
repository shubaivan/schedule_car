<?php

namespace App\Plan\Event;

use App\Plan\Subject\SubjectRef;
use DateTimeImmutable;

/** Файл(и) прибрано. Назви — бо рядка файлу вже немає. notify=false — тиха правка свого повідомлення (без дзвіночка й push). */
final class FileRemoved extends PlanEvent
{
    public const string TYPE = 'file_removed';

    public function __construct(
        SubjectRef $subject,
        ?int $actorId,
        /** @var list<string> */
        public readonly array $names = [],
        /** @var list<int> */
        public readonly array $fileIds = [],
        public readonly bool $notify = true,
        ?DateTimeImmutable $at = null,
    ) {
        parent::__construct($subject, $actorId, $at);
    }
}
