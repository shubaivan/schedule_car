<?php

namespace App\Plan\News;

use App\Entity\TelegramUser;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Connection;

/**
 * «Що нового»: суперадміни пишуть оголошення (чернетка → «Опублікувати»), кожна людина
 * бачить найсвіжіше непрочитане один раз; «Зрозуміло» позначає його й усі старіші
 * прочитаними. Старше SHOW_DAYS днів уже не спливає (новенькі не отримують архів).
 * Текст — простий (абзаци й рядки «• …»), без HTML.
 */
final readonly class NewsService
{
    public const int MAX_TITLE = 120;
    public const int MAX_BODY = 4000;
    public const int SHOW_DAYS = 30;

    public function __construct(private Connection $db)
    {
    }

    /** @return array<string, mixed>|null найсвіжіше опубліковане, якого людина ще не закрила */
    public function current(TelegramUser $me): ?array
    {
        $row = $this->db->fetchAssociative(
            sprintf(
                "SELECT a.id, a.title, a.body, a.published_at FROM plan_announcement a
                  WHERE a.published_at IS NOT NULL AND a.published_at > LOCALTIMESTAMP - interval '%d days'
                    AND NOT EXISTS (SELECT 1 FROM plan_announcement_seen s WHERE s.announcement_id = a.id AND s.user_id = ?)
                  ORDER BY a.published_at DESC, a.id DESC LIMIT 1",
                self::SHOW_DAYS,
            ),
            [$me->getId()],
        );

        return $row === false ? null : self::present($row);
    }

    /** Закрив — це й усе старіше опубліковане вважаємо побаченим. */
    public function seen(TelegramUser $me, int $id): void
    {
        $at = $this->db->fetchOne('SELECT published_at FROM plan_announcement WHERE id = ? AND published_at IS NOT NULL', [$id]);

        if ($at === false) {
            throw new NewsException('Оголошення не знайдено.', 404);
        }

        $this->db->executeStatement(
            'INSERT INTO plan_announcement_seen (announcement_id, user_id, seen_at)
             SELECT a.id, ?, LOCALTIMESTAMP(0) FROM plan_announcement a WHERE a.published_at IS NOT NULL AND a.published_at <= ?
             ON CONFLICT DO NOTHING',
            [$me->getId(), $at],
        );
    }

    /** @return list<array<string, mixed>> усі оголошення для суперадміна, нові згори */
    public function all(): array
    {
        $people = (int) $this->db->fetchOne('SELECT count(*) FROM telegram_user WHERE archived_at IS NULL AND access_status = ?', ['approved']);

        return array_map(
            static fn (array $r) => [...self::present($r), 'draft' => $r['published_at'] === null, 'seen' => (int) $r['seen'], 'people' => $people],
            $this->db->fetchAllAssociative(
                'SELECT a.id, a.title, a.body, a.published_at, a.created_at,
                        (SELECT count(*) FROM plan_announcement_seen s WHERE s.announcement_id = a.id) AS seen
                   FROM plan_announcement a ORDER BY a.published_at DESC NULLS FIRST, a.id DESC LIMIT 100',
            ),
        );
    }

    public function create(TelegramUser $me, string $title, string $body): int
    {
        [$title, $body] = self::clean($title, $body);

        return (int) $this->db->fetchOne(
            "INSERT INTO plan_announcement (id, title, body, created_by_id, created_at) VALUES (nextval('plan_announcement_id_seq'), ?, ?, ?, LOCALTIMESTAMP(0)) RETURNING id",
            [$title, $body, $me->getId()],
        );
    }

    /** Правка — і чернетки, і опублікованого (хто вже закрив, удруге не побачить). */
    public function update(int $id, string $title, string $body): void
    {
        [$title, $body] = self::clean($title, $body);

        if ($this->db->executeStatement('UPDATE plan_announcement SET title = ?, body = ?, updated_at = LOCALTIMESTAMP(0) WHERE id = ?', [$title, $body, $id]) === 0) {
            throw new NewsException('Оголошення не знайдено.', 404);
        }
    }

    public function publish(int $id): void
    {
        if ($this->db->executeStatement('UPDATE plan_announcement SET published_at = LOCALTIMESTAMP(0) WHERE id = ? AND published_at IS NULL', [$id]) === 0) {
            throw new NewsException('Чернетку не знайдено (можливо, вже опубліковано).', 404);
        }
    }

    /** Видалити можна лише чернетку: опубліковане люди вже бачили. */
    public function delete(int $id): void
    {
        if ($this->db->executeStatement('DELETE FROM plan_announcement WHERE id = ? AND published_at IS NULL', [$id]) === 0) {
            throw new NewsException('Видалити можна лише чернетку.', 422);
        }
    }

    /** @return array{0: string, 1: string} */
    private static function clean(string $title, string $body): array
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
        $body = trim(str_replace("\r\n", "\n", $body));

        if ($title === '' || $body === '') {
            throw new NewsException('Потрібні заголовок і текст.', 422);
        }

        if (mb_strlen($title) > self::MAX_TITLE || mb_strlen($body) > self::MAX_BODY) {
            throw new NewsException(sprintf('Заголовок — до %d символів, текст — до %d.', self::MAX_TITLE, self::MAX_BODY), 422);
        }

        return [$title, $body];
    }

    /**
     * @param array<string, mixed> $r
     *
     * @return array<string, mixed>
     */
    private static function present(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'title' => (string) $r['title'],
            'body' => (string) $r['body'],
            'publishedAt' => $r['published_at'] !== null ? new DateTimeImmutable((string) $r['published_at'])->format(DateTimeInterface::ATOM) : null,
        ];
    }
}
