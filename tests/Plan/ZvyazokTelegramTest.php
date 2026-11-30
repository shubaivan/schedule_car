<?php

namespace App\Tests\Plan;

use App\Entity\TelegramUser;
use App\Enum\AccessStatus;
use App\Plan\Notification\NotificationPreferences;
use App\Plan\Notification\TelegramGate;
use App\Plan\Zvyazok\Notify\ZvyazokNotify;
use App\Plan\Zvyazok\Notify\ZvyazokTelegram;
use App\Plan\Zvyazok\ZvyazokAccess;
use App\Plan\Zvyazok\ZvyazokService;
use App\Repository\TelegramUserRepository;
use App\Tasks\Enum\WorkRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * «Звʼязок» → Telegram (Олександр 30.11): непрочитане — учасникам, крім автора; серія —
 * одним сповіщенням; повторно в той самий чат — не частіше, ніж раз на 10 хв, крім згадки;
 * хто читає «Звʼязок» зараз або вимкнув сповіщення — без Telegram.
 */
class ZvyazokTelegramTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $db;
    private FakeNutgram $bot;
    private ZvyazokTelegram $telegram;
    private ZvyazokService $zv;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();
        $this->zv = self::getContainer()->get(ZvyazokService::class);
        $this->fresh();
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        parent::tearDown();
    }

    public function testPostQueuesDelayedNotification(): void
    {
        $ann = $this->user('Анна');
        $bob = $this->user('Борис');
        $chat = $this->zv->direct($ann, (int) $bob->getId());
        /** @var InMemoryTransport $async */
        $async = self::getContainer()->get('messenger.transport.async');
        $async->reset();

        $msg = $this->zv->post($ann, $chat, 'Привіт', null, []);

        $queued = array_values(array_filter($async->getSent(), static fn ($e) => $e->getMessage() instanceof ZvyazokNotify));
        self::assertCount(1, $queued);
        self::assertSame($msg['id'], $queued[0]->getMessage()->messageId);
        self::assertSame(ZvyazokTelegram::DELAY_MS, $queued[0]->last(DelayStamp::class)?->getDelay());
    }

    public function testUnreadMembersGetOneMessagePerBurstAuthorAndReadersDoNot(): void
    {
        $ann = $this->user('Анна');
        $bob = $this->user('Борис');
        $cid = $this->user('Кирило');
        $chat = $this->zv->group($ann, 'Цех <2>', [(int) $bob->getId(), (int) $cid->getId()]);

        $first = $this->zv->post($ann, $chat, 'Машина о 9', null, []);
        $second = $this->zv->post($ann, $chat, 'Ні, о 10', null, []);
        // Кирило вже прочитав усе.
        $this->zv->read($cid, $chat, $second['id']);

        self::assertSame(0, $this->telegram->notify($first['id']), 'серію покриває останнє');
        self::assertSame(1, $this->telegram->notify($second['id']));
        $sent = $this->sent();
        self::assertArrayHasKey($bob->getTelegramId(), $sent);
        self::assertArrayNotHasKey($ann->getTelegramId(), $sent, 'автору — ні');
        self::assertArrayNotHasKey($cid->getTelegramId(), $sent, 'прочитав — ні');
        self::assertStringContainsString('Звʼязок · «Цех &lt;2&gt;»', $sent[$bob->getTelegramId()]);
        self::assertStringContainsString('Ні, о 10', $sent[$bob->getTelegramId()]);
        self::assertStringContainsString('Непрочитаних у чаті: 2', $sent[$bob->getTelegramId()]);

        // Те саме завдання вдруге (повтор черги) — не дублює.
        $this->fresh();
        self::assertSame(0, $this->telegram->notify($second['id']));

        // Нове за 10 хв: Борис ще не читав — не смикаємо (Кирило прочитав попереднє — йому так); згадка — так.
        $third = $this->zv->post($ann, $chat, 'Ще одне', null, []);
        self::assertSame(1, $this->telegram->notify($third['id']));
        self::assertSame([$cid->getTelegramId()], array_map(strval(...), array_keys($this->sent())));
        $this->fresh();
        $fourth = $this->zv->post($ann, $chat, '@' . $bob->shortName() . ' глянь', null, [(int) $bob->getId()]);
        self::assertSame(1, $this->telegram->notify($fourth['id']), 'Кирило вже отримав і не читав — лише згаданий Борис');
        self::assertStringContainsString('Вас згадали в цьому чаті', $this->sent()[$bob->getTelegramId()]);

        // Прочитав — наступне знову приходить.
        $this->zv->read($bob, $chat, $fourth['id']);
        $fifth = $this->zv->post($ann, $chat, 'Дякую', null, []);
        $this->fresh();
        self::assertSame(1, $this->telegram->notify($fifth['id']));
    }

    public function testPresentDeletedAndSwitchedOffAreSkipped(): void
    {
        $ann = $this->user('Анна');
        $bob = $this->user('Борис');
        $chat = $this->zv->direct($ann, (int) $bob->getId());

        $deleted = $this->zv->post($ann, $chat, 'помилково', null, []);
        $this->zv->delete($ann, $deleted['id']);
        self::assertSame(0, $this->telegram->notify($deleted['id']));

        // Борис зараз у «Звʼязку».
        $this->db->executeStatement("INSERT INTO plan_presence (user_id, section, last_seen_at) VALUES (?, 'zvyazok', now())", [$bob->getId()]);
        $msg = $this->zv->post($ann, $chat, 'Ти тут?', null, []);
        self::assertSame(0, $this->telegram->notify($msg['id']));
        $this->db->executeStatement('DELETE FROM plan_presence WHERE user_id = ?', [$bob->getId()]);
        // Особисте: заголовок — імʼя автора.
        self::assertSame(1, $this->telegram->notify($msg['id']));
        self::assertStringContainsString('Звʼязок · Анна', $this->sent()[$bob->getTelegramId()]);

        // Вимкнув «Звʼязок» у Telegram.
        $this->zv->read($bob, $chat, $msg['id']);
        self::getContainer()->get(NotificationPreferences::class)->save($bob, ['groups' => ['zvyazok' => ['telegram' => false]]], false);
        $this->fresh();
        $next = $this->zv->post($ann, $chat, 'Ще', null, []);
        self::assertSame(0, $this->telegram->notify($next['id']));

        // Увімкнув знову, але повідомлення застаріло (воркер наздоганяє чергу) — не пишемо.
        self::getContainer()->get(NotificationPreferences::class)->save($bob, ['groups' => ['zvyazok' => ['telegram' => true]]], false);
        $old = $this->zv->post($ann, $chat, 'Давнє', null, []);
        $this->db->executeStatement("UPDATE plan_chat_message SET created_at = LOCALTIMESTAMP - interval '1 hour' WHERE id = ?", [$old['id']]);
        self::assertSame(0, $this->telegram->notify($old['id']));
    }

    public function testFailedSendReleasesTheClaimAndArchivedMemberGetsNothing(): void
    {
        $ann = $this->user('Анна');
        $bob = $this->user('Борис');
        $gone = $this->user('Звільнений');
        $chat = $this->zv->group($ann, 'Склад', [(int) $bob->getId(), (int) $gone->getId()]);
        $gone->archive();
        $this->em->flush();
        $msg = $this->zv->post($ann, $chat, 'Привіт', null, []);

        // Telegram відповів помилкою — позначки «вже написали» не лишається, повтор черги спробує ще.
        $this->bot->willReceive(['description' => 'Bad Request: chat not found'], false);
        self::assertSame(0, $this->telegram->notify($msg['id']));
        self::assertNull($this->db->fetchOne('SELECT tg_notified_id FROM plan_chat_member WHERE chat_id = ? AND user_id = ?', [$chat, $bob->getId()]));

        $this->fresh();
        self::assertSame(1, $this->telegram->notify($msg['id']));
        self::assertArrayNotHasKey($gone->getTelegramId(), $this->sent());
    }

    private function fresh(): void
    {
        $this->bot = Nutgram::fake();
        $c = self::getContainer();
        $this->telegram = new ZvyazokTelegram(
            $this->db,
            $this->bot,
            $c->get(TelegramUserRepository::class),
            $c->get(ZvyazokAccess::class),
            $c->get(UrlGeneratorInterface::class),
            new NullLogger(),
            'test-token',
            $c->get(TelegramGate::class),
        );
    }

    /** @return array<string, string> chat_id → текст */
    private function sent(): array
    {
        $result = [];

        foreach ($this->bot->getRequestHistory() as $reqRes) {
            [$request] = array_values($reqRes);
            $data = FakeNutgram::getActualData($request);
            $result[(string) ($data['chat_id'] ?? '')] = (string) ($data['text'] ?? '');
        }

        return $result;
    }

    private function user(string $name): TelegramUser
    {
        $user = new TelegramUser()
            ->setTelegramId((string) random_int(100000000, 999999999))
            ->setFirstName($name)
            ->setLastName('Тест')
            ->setWorkRole(WorkRole::Manager)
            ->setPlanFullAccess(true);
        $user->decideAccess(AccessStatus::Approved, null);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
