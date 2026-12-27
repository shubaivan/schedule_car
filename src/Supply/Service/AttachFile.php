<?php

namespace App\Supply\Service;

use App\Entity\TelegramUser;
use App\Plan\Event\FileAdded;
use App\Plan\Event\FileRemoved;
use App\Plan\EventStore\PlanEventRecorder;
use App\Plan\Subject\SubjectRef;
use App\Supply\Entity\SupplyAttachment;
use App\Supply\Entity\SupplyRequest;
use App\Supply\Enum\AttachmentType;
use App\Supply\Exception\SupplyException;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Throwable;

/**
 * Прийом файлу до заявки: перевірка, збереження у сховище, запис у базу.
 *
 * Файл лягає поза public/ під згенерованим ім'ям — оригінальне в шлях не
 * пускаємо (там буває і «../», і кирилиця, і однакові назви від різних людей).
 * Копію в Google Drive робить окремий крок: проблеми з Google не мають
 * ламати завантаження в CRM.
 */
class AttachFile
{
    /** 20 МБ — стеля Telegram на завантаження файлу ботом; тримаємо єдину для всіх каналів. */
    public const MAX_SIZE = 20 * 1024 * 1024;

    public const ALLOWED_MIME = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/heic',
        'image/webp',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        #[Target('supply.storage')]
        private FilesystemOperator $supplyStorage,
        private PlanEventRecorder $events,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(
        SupplyRequest $request,
        TelegramUser $by,
        string $contents,
        string $originalName,
        string $mime,
        AttachmentType $type = AttachmentType::Other,
        bool $notify = true,
    ): SupplyAttachment {
        if (! $by->getSupplyRole()->canManage() && $request->getAuthor()->getId() !== $by->getId()) {
            throw new SupplyException('Прикріпити файл можуть автор заявки й менеджер із постачання.');
        }

        $size = strlen($contents);

        if ($size === 0) {
            throw new SupplyException('Файл порожній.');
        }

        if ($size > self::MAX_SIZE) {
            throw new SupplyException(sprintf('Файл завеликий: максимум %d МБ.', self::MAX_SIZE / 1024 / 1024));
        }

        $mime = strtolower(trim($mime));

        if (! in_array($mime, self::ALLOWED_MIME, true)) {
            throw new SupplyException('Приймаємо PDF, фото та документи Word/Excel.');
        }

        $originalName = $this->safeName($originalName);
        $path = $this->path($request, $originalName);

        $this->supplyStorage->write($path, $contents);

        $attachment = new SupplyAttachment()
            ->setType($type)
            ->setOriginalName($originalName)
            ->setStoragePath($path)
            ->setMime($mime)
            ->setSize($size)
            ->setSha256(hash('sha256', $contents))
            ->setUploadedBy($by);

        $request->addAttachment($attachment);

        $this->em->persist($attachment);

        // notify=false — файл прийшов разом з іншою дією, повідомлення про яку вже покриє і його.
        $this->events->transactional(function () use ($request, $attachment, $by, $originalName, $notify): void {
            $this->em->flush();
            $this->events->record(new FileAdded(
                SubjectRef::supply((int) $request->getId()),
                $by->getId(),
                fileIds: [(int) $attachment->getId()],
                names: [$originalName],
                notify: $notify,
            ));
        });

        $this->logger->info('supply: прикріплено файл', [
            'number' => $request->getNumber(),
            'name' => $originalName,
            'size' => $size,
            'by' => $by->displayName(),
        ]);

        return $attachment;
    }

    public function remove(SupplyAttachment $attachment, TelegramUser $by): void
    {
        if (! $by->getSupplyRole()->canManage()) {
            throw new SupplyException('Видаляти файли може лише менеджер із постачання.');
        }

        $request = $attachment->getRequest();
        $name = $attachment->getOriginalName();
        $fileId = (int) $attachment->getId();

        try {
            $this->supplyStorage->delete($attachment->getStoragePath());
        } catch (Throwable $e) {
            // Файла могло вже не бути — запис у базі все одно прибираємо.
            $this->logger->warning('supply: не вдалось видалити файл зі сховища', [
                'path' => $attachment->getStoragePath(),
                'error' => $e->getMessage(),
            ]);
        }

        $request->removeAttachment($attachment);
        $this->em->remove($attachment);

        // Копію в Google Drive навмисно не чіпаємо: там архів, з якого нічого
        // не зникає само по собі.
        $this->events->transactional(function () use ($request, $by, $name, $fileId): void {
            $this->em->flush();
            $this->events->record(new FileRemoved(
                SubjectRef::supply((int) $request->getId()),
                $by->getId(),
                names: [$name],
                fileIds: [$fileId],
            ));
        });
    }

    public function read(SupplyAttachment $attachment): string
    {
        return $this->supplyStorage->read($attachment->getStoragePath());
    }

    /** @return resource потік для віддачі без читання всього файлу в пам'ять */
    public function readStream(SupplyAttachment $attachment)
    {
        return $this->supplyStorage->readStream($attachment->getStoragePath());
    }

    /** 2026/042-2026/20260812-171233-a1b2c3d4e5f6a7b8.pdf */
    private function path(SupplyRequest $request, string $originalName): string
    {
        $extension = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));

        return sprintf(
            '%s/%s/%s-%s%s',
            $request->getCreatedAt()->format('Y'),
            str_replace('/', '-', $request->getNumber()),
            new DateTimeImmutable('now', new DateTimeZone('Europe/Kyiv'))->format('Ymd-His'),
            bin2hex(random_bytes(8)),
            $extension !== '' ? '.' . $extension : '',
        );
    }

    /** Лишаємо людині зрозумілу назву, але без шляхів і керуючих символів. */
    private function safeName(string $name): string
    {
        $name = trim(str_replace(['/', '\\', "\0", "\n", "\r"], ' ', $name));
        $name = (string) preg_replace('/\s+/u', ' ', $name);

        return mb_substr($name === '' ? 'файл' : $name, 0, 255);
    }
}
