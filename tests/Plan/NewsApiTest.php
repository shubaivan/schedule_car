<?php

namespace App\Tests\Plan;

use App\Entity\TelegramUser;
use App\Enum\AccessStatus;
use App\Tasks\Enum\WorkRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** «Що нового»: суперадмін пише й публікує, кожен бачить найсвіжіше один раз. */
class NewsApiTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $db;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();
        $this->db->executeStatement('DELETE FROM plan_announcement');
    }

    protected function tearDown(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $this->db->rollBack();
        parent::tearDown();
    }

    public function testDraftPublishSeenOnceAndOnlySuperadminManages(): void
    {
        $admin = $this->user('Адмін', true);
        $worker = $this->user('Робітник', false);

        $this->client->loginUser($worker);
        $this->call('POST', '/api/plan/news', ['title' => 'x', 'body' => 'y']);
        self::assertResponseStatusCodeSame(403);
        $this->call('GET', '/api/plan/news');
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($admin);
        $this->call('POST', '/api/plan/news', ['title' => '', 'body' => 'y']);
        self::assertResponseStatusCodeSame(422);
        $old = $this->call('POST', '/api/plan/news', ['title' => 'Старе', 'body' => 'Було раніше'])['id'];
        $this->call('POST', '/api/plan/news/' . $old . '/publish');
        $id = $this->call('POST', '/api/plan/news', ['title' => 'Правка повідомлень', 'body' => "Тепер можна:\n\n• змінити текст\n• замінити файл"])['id'];
        self::assertResponseStatusCodeSame(201);

        // Чернетку не бачить ніхто; опубліковане раніше — так.
        $this->client->loginUser($worker);
        self::assertSame('Старе', $this->call('GET', '/api/plan/news/current')['item']['title']);

        $this->client->loginUser($admin);
        $this->call('POST', '/api/plan/news/' . $id . '/publish');
        self::assertResponseIsSuccessful();
        $this->call('POST', '/api/plan/news/' . $id . '/publish');
        self::assertResponseStatusCodeSame(404, 'двічі не публікується');
        $this->call('DELETE', '/api/plan/news/' . $id);
        self::assertResponseStatusCodeSame(422, 'опубліковане не видаляється');

        // Найсвіжіше; закрив — і старіше теж закрите.
        $this->client->loginUser($worker);
        $current = $this->call('GET', '/api/plan/news/current')['item'];
        self::assertSame($id, $current['id']);
        $this->call('POST', '/api/plan/news/' . $id . '/seen');
        self::assertResponseIsSuccessful();
        self::assertNull($this->call('GET', '/api/plan/news/current')['item']);

        // Запис без JSON / з чужого сайту — ні.
        $this->client->request('POST', '/api/plan/news/' . $id . '/seen', server: ['HTTP_SEC_FETCH_SITE' => 'cross-site', 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(415);

        $this->client->loginUser($admin);
        $list = $this->call('GET', '/api/plan/news')['items'];
        self::assertSame([$id, $old], array_column($list, 'id'));
        self::assertSame(1, $list[0]['seen']);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $url, array $body = []): array
    {
        $this->client->request($method, $url, server: ['CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body, JSON_THROW_ON_ERROR));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function user(string $name, bool $super): TelegramUser
    {
        $user = new TelegramUser()
            ->setTelegramId('news-' . uniqid('', true))
            ->setFirstName($name)
            ->setLastName('Тест')
            ->setWorkRole(WorkRole::Manager)
            ->setPlanFullAccess(true);
        $user->decideAccess(AccessStatus::Approved, null);
        if ($super) {
            $user->setSuperadmin(true);
        }
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
