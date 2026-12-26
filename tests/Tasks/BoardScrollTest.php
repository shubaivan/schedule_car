<?php

namespace App\Tests\Tasks;

use App\Entity\TelegramUser;
use App\Enum\AccessStatus;
use App\Tasks\Enum\WorkRole;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Дошка показує всю колонку (Олександр 23.11: «бачимо тільки перших 30 задач»):
 * totals по колонках, догортання /api/tasks/board/column, ?n[col] тримає догорнуте
 * при автооновленні, видимість і фільтр — ті самі, що й у першої сторінки.
 */
class BoardScrollTest extends WebTestCase
{
    private const string PREFIX = 'board-scroll-test-';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $conn = $this->em->getConnection();
        $ids = $conn->fetchFirstColumn('SELECT id FROM telegram_user WHERE telegram_id LIKE ?', [self::PREFIX . '%']);

        if ($ids !== []) {
            $list = implode(',', array_map('intval', $ids));
            $conn->executeStatement("DELETE FROM task WHERE creator_id IN ($list)");
            $conn->executeStatement("DELETE FROM plan_event WHERE actor_id IN ($list)");
            $conn->executeStatement("DELETE FROM telegram_user WHERE id IN ($list)");
        }

        parent::tearDown();
    }

    public function testDoneColumnScrollsToTheEnd(): void
    {
        $worker = $this->user('worker');
        $ids = $this->tasks($worker, 72, 'Кільце КС');
        $this->em->getConnection()->executeStatement("UPDATE task SET status = 'done' WHERE id IN (" . implode(',', $ids) . ')');

        $this->client->loginUser($worker);
        $board = $this->get('/api/tasks/board');
        self::assertCount(30, $board['done']);
        self::assertSame(72, $board['totals']['done']);
        self::assertSame(0, $board['totals']['new']);
        self::assertSame(72, $board['totals']['chronicle']);

        $page = $this->get('/api/tasks/board/column?col=done&offset=30&limit=50');
        self::assertSame(72, $page['total']);
        self::assertCount(42, $page['items']);
        $all = [...array_column($board['done'], 'id'), ...array_column($page['items'], 'id')];
        self::assertCount(72, array_unique($all), 'сторінки не перетинаються');
        self::assertEqualsCanonicalizing($ids, $all);

        // Автооновлення з ?n[done]=72 — уся догорнута колонка, не перші 30.
        self::assertCount(72, $this->get('/api/tasks/board?n[done]=72')['done']);
        // Менше за першу сторінку не буває.
        self::assertCount(30, $this->get('/api/tasks/board?n[done]=5')['done']);

        // Фільтр діє і на догортання, і на totals.
        $this->tasks($worker, 2, 'Плита ПК');
        $filtered = $this->get('/api/tasks/board?q=' . rawurlencode('Плита'));
        self::assertSame(2, $filtered['totals']['new']);
        self::assertSame(0, $filtered['totals']['done']);
        self::assertSame(0, $this->get('/api/tasks/board/column?col=done&offset=0&q=' . rawurlencode('Плита'))['total']);
    }

    public function testCapAndBadColumn(): void
    {
        $worker = $this->user('cap');
        $this->tasks($worker, 3, 'Блок ФБС');
        $this->client->loginUser($worker);

        // За стелею (500) — порожньо, але total чесний.
        $page = $this->get('/api/tasks/board/column?col=new&offset=500');
        self::assertSame([], $page['items']);
        self::assertSame(3, $page['total']);
        self::assertSame(500, $page['max']);

        // limit більший за крок — не більше 50.
        self::assertCount(3, $this->get('/api/tasks/board/column?col=new&offset=0&limit=9999')['items']);

        $this->client->request('GET', '/api/tasks/board/column?col=nope');
        self::assertResponseStatusCodeSame(400);
    }

    public function testAnonymousGets401(): void
    {
        $this->client->request('GET', '/api/tasks/board/column?col=done&offset=30');
        self::assertResponseStatusCodeSame(401);
    }

    public function testOthersTasksStayHidden(): void
    {
        $author = $this->user('author');
        $this->tasks($author, 5, 'Чужа задача');
        $stranger = $this->user('stranger');

        $this->client->loginUser($stranger);
        $board = $this->get('/api/tasks/board');
        self::assertSame(0, $board['totals']['new']);
        self::assertSame(0, $board['totals']['chronicle']);
        $page = $this->get('/api/tasks/board/column?col=new&offset=0');
        self::assertSame([], $page['items']);
        self::assertSame(0, $page['total']);
    }

    public function testMessagesColumnTotal(): void
    {
        $worker = $this->user('msg');
        $this->tasks($worker, 33, 'Своя задача');
        $this->client->loginUser($worker);

        $board = $this->get('/api/tasks/board');
        self::assertCount(30, $board['messages']);
        self::assertSame(33, $board['totals']['messages']);
        self::assertCount(3, $this->get('/api/tasks/board/column?col=messages&offset=30')['items']);
    }

    /** @return list<int> */
    private function tasks(TelegramUser $creator, int $count, string $title): array
    {
        $this->client->loginUser($creator);
        $ids = [];

        for ($i = 1; $i <= $count; ++$i) {
            $this->client->request('POST', '/api/tasks', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['title' => $title . ' ' . $i]));
            self::assertResponseIsSuccessful();
            $ids[] = (int) $this->json()['id'];
        }

        return $ids;
    }

    private function user(string $name): TelegramUser
    {
        $user = new TelegramUser()
            ->setTelegramId(self::PREFIX . $name . '-' . uniqid())
            ->setFirstName(ucfirst($name))
            ->setLastName('Тестовий')
            ->setWorkRole(WorkRole::Production);
        $user->decideAccess(AccessStatus::Approved, null);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /** @return array<string, mixed> */
    private function get(string $url): array
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
