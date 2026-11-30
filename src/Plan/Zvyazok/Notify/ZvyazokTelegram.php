<?php

namespace App\Plan\Zvyazok\Notify;

use App\Entity\TelegramUser;
use App\Plan\Notification\EventGroup;
use App\Plan\Notification\TelegramGate;
use App\Plan\People\PhoneFormat;
use App\Plan\Telegram\PlanBotMode;
use App\Plan\Zvyazok\ZvyazokAccess;
use App\Repository\TelegramUserRepository;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Throwable;

/**
 * Сповіщення «Звʼязку» в Telegram-бот Плану (Олександр 30.11).
 *
 * Кому: учасникам чату, крім автора, у кого це повідомлення ще непрочитане.
 * Не пишемо, якщо людина:
 * - прочитала за час затримки (DELAY_MS) або зараз у розділі «Звʼязок» (присутність);
 * - уже отримала від цього чату сповіщення за останні THROTTLE_MINUTES і ще не читала —
 *   окрім згадки (@), вона приходить завжди;
 * - вимкнула «Звʼязок» у налаштуваннях сповіщень (тихі години — без звуку).
 * Серія повідомлень підряд: пише лише завдання останнього з них, з лічильником непрочитаних.
 *
 * Помилка доставки не кидається далі — повтор черги не надішле те саме двічі.
 */
final class ZvyazokTelegram
{
    public const int DELAY_MS = 30_000;
    public const int THROTTLE_MINUTES = 10;
    /** Скільки секунд після heartbeat людина вважається «зараз у Звʼязку». */
    public const int PRESENT_SECONDS = 90;
    /** Старіше — не пишемо (воркер лежав, черга наздоганяє): застарілі «нові» сповіщення лише заважають. */
    public const int MAX_AGE_MINUTES = 20;

    public function __construct(
        private readonly Connection $db,
        private readonly Nutgram $bot,
        private readonly TelegramUserRepository $users,
        private readonly ZvyazokAccess $access,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(string:TELEGRAM_TOKEN)%')]
        private readonly ?string $token = null,
        private readonly ?TelegramGate $gate = null,
    ) {
    }

    /** @return int скільки людям надіслано */
    public function notify(int $messageId): int
    {
        if ($this->token === null || $this->token === '') {
            return 0;
        }

        $message = $this->db->fetchAssociative(
            sprintf(
                "SELECT m.id, m.chat_id, m.author_id, m.body, m.deleted_at, c.kind, c.title,
                        (m.created_at < LOCALTIMESTAMP - interval '%d minutes') AS stale,
                        (SELECT count(*) FROM plan_chat_attachment a WHERE a.message_id = m.id) AS files
                   FROM plan_chat_message m JOIN plan_chat c ON c.id = m.chat_id WHERE m.id = ?",
                self::MAX_AGE_MINUTES,
            ),
            [$messageId],
        );

        if ($message === false || $message['deleted_at'] !== null || (bool) $message['stale']) {
            return 0;
        }

        $chatId = (int) $message['chat_id'];

        // Серія: є новіше повідомлення в чаті — його завдання напише за всіх.
        if ($this->db->fetchOne('SELECT 1 FROM plan_chat_message WHERE chat_id = ? AND id > ? AND deleted_at IS NULL LIMIT 1', [$chatId, $messageId]) !== false) {
            return 0;
        }

        $author = $this->users->find((int) $message['author_id']);
        $members = $this->db->fetchAllAssociative(
            sprintf(
                "SELECT cm.user_id, cm.last_read_id, cm.tg_notified_id,
                        (cm.tg_notified_at > LOCALTIMESTAMP - interval '%d minutes') AS recently,
                        EXISTS (SELECT 1 FROM plan_presence p WHERE p.user_id = cm.user_id AND p.section = 'zvyazok'
                                AND p.last_seen_at > now() - interval '%d seconds') AS present
                   FROM plan_chat_member cm
                  WHERE cm.chat_id = ? AND cm.left_at IS NULL AND cm.user_id <> ?",
                self::THROTTLE_MINUTES,
                self::PRESENT_SECONDS,
            ),
            [$chatId, (int) $message['author_id']],
        );
        $sent = 0;

        foreach ($members as $member) {
            $userId = (int) $member['user_id'];
            $lastRead = (int) $member['last_read_id'];

            if ($lastRead >= $messageId || (bool) $member['present']) {
                continue;
            }

            $unread = $this->db->fetchAssociative(
                'SELECT count(*) AS total,
                        count(*) FILTER (WHERE id > :notified) AS fresh,
                        bool_or(id > :notified AND mentions @> CAST(:me AS jsonb)) AS mention
                   FROM plan_chat_message
                  WHERE chat_id = :chat AND id > :read AND id <= :upto AND author_id <> :user AND deleted_at IS NULL',
                ['notified' => (int) ($member['tg_notified_id'] ?? 0), 'me' => json_encode([$userId]), 'chat' => $chatId, 'read' => $lastRead, 'upto' => $messageId, 'user' => $userId],
            );
            $fresh = (int) ($unread['fresh'] ?? 0);
            $mention = (bool) ($unread['mention'] ?? false);

            // Нічого нового після останнього сповіщення; або щойно писали, а людина ще не читала.
            if ($fresh === 0 || (! $mention && (bool) $member['recently'] && $lastRead < (int) ($member['tg_notified_id'] ?? 0))) {
                continue;
            }

            $user = $this->users->find($userId);

            if ($user === null || ! $this->access->can($user) || ! self::reachable($user)) {
                continue;
            }

            // Спершу «займаємо» (інший запуск того самого завдання вже не напише), потім шлемо;
            // не вийшло надіслати — повертаємо як було.
            $before = $this->db->fetchAssociative(
                'UPDATE plan_chat_member m SET tg_notified_id = :id, tg_notified_at = LOCALTIMESTAMP(0)
                   FROM (SELECT tg_notified_id, tg_notified_at FROM plan_chat_member WHERE chat_id = :chat AND user_id = :user FOR UPDATE) old
                  WHERE m.chat_id = :chat AND m.user_id = :user AND COALESCE(m.tg_notified_id, 0) < :id
              RETURNING old.tg_notified_id, old.tg_notified_at',
                ['id' => $messageId, 'chat' => $chatId, 'user' => $userId],
            );

            if ($before === false) {
                continue;
            }

            if ($this->send($user, $message, $author, (int) ($unread['total'] ?? 1), $mention)) {
                ++$sent;
            } else {
                $this->db->executeStatement(
                    'UPDATE plan_chat_member SET tg_notified_id = ?, tg_notified_at = ? WHERE chat_id = ? AND user_id = ? AND tg_notified_id = ?',
                    [$before['tg_notified_id'], $before['tg_notified_at'], $chatId, $userId, $messageId],
                );
            }
        }

        return $sent;
    }

    /** @param array<string, mixed> $message */
    private function send(TelegramUser $user, array $message, ?TelegramUser $author, int $unread, bool $mention): bool
    {
        $silent = $this->gate !== null ? $this->gate->decide($user, EventGroup::Zvyazok) : false;

        if ($silent === null) {
            return false;
        }

        $who = $author !== null ? PhoneFormat::named($author->shortName(), $author->getPhoneNumber()) : '—';
        $group = $message['kind'] === 'group';
        $where = $group ? '«' . (string) $message['title'] . '»' : $who;
        $head = '💬 <b>Звʼязок · ' . $this->e($where) . '</b>' . ($mention ? "\n🔔 Вас згадали в цьому чаті" : '');
        $body = $this->e(mb_strimwidth((string) $message['body'], 0, 600, '…'));
        $files = (int) $message['files'];

        if ($files > 0) {
            $body .= ($body !== '' ? "\n" : '') . '📎 ' . $files . ' ' . self::filesWord($files);
        }

        $text = $head . "\n" . ($group ? '<b>' . $this->e($who) . ':</b> ' : '') . $body;

        if ($unread > 1) {
            $text .= "\n\nНепрочитаних у чаті: " . $unread;
        }

        $url = $this->urls->generate('crm_index', ['path' => 'zvyazok/' . $message['chat_id']], UrlGeneratorInterface::ABSOLUTE_URL);

        try {
            $this->bot->sendMessage(
                text: $text,
                chat_id: $user->getChatId() ?: $user->getTelegramId(),
                parse_mode: ParseMode::HTML,
                disable_notification: $silent ?: null,
                reply_markup: PlanBotMode::openButton($url),
            );

            return true;
        } catch (Throwable $e) {
            $this->logger->warning('zvyazok: не вдалось надіслати сповіщення', ['user' => $user->getId(), 'chat' => $message['chat_id'], 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** Чи можна писати людині в бот: справжній Telegram id — число (не «staff-…», «demo-…»). Як у TaskNotifier. */
    private static function reachable(TelegramUser $user): bool
    {
        return ! $user->isArchived() &&
            (ctype_digit((string) $user->getChatId()) || ctype_digit(ltrim((string) $user->getTelegramId(), '-')));
    }

    private static function filesWord(int $n): string
    {
        return match (true) {
            $n % 10 === 1 && $n % 100 !== 11 => 'файл',
            $n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14) => 'файли',
            default => 'файлів',
        };
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5);
    }
}
