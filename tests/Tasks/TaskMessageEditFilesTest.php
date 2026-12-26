<?php

namespace App\Tests\Tasks;

use App\Entity\TelegramUser;
use App\Enum\AccessStatus;
use App\Tasks\Enum\WorkRole;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Олександр 30.11: автор правит своє повідомлення в задачі разом із файлами — прибрати,
 * замінити, додати. Прибраний файл лишається у сховищі й у plan_removed_file (аудит).
 */
class TaskMessageEditFilesTest extends WebTestCase
{
    private const string PREFIX = 'editfiles-test-';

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
            $conn->executeStatement("DELETE FROM plan_removed_file WHERE removed_by_id IN ($list)");
            $conn->executeStatement("DELETE FROM task WHERE creator_id IN ($list)");
            $conn->executeStatement("DELETE FROM telegram_user WHERE id IN ($list)");
        }

        parent::tearDown();
    }

    public function testAuthorReplacesAndRemovesFilesOthersCannot(): void
    {
        $author = $this->user(WorkRole::Manager, 'author');
        $colleague = $this->user(WorkRole::Production, 'colleague');
        $dir = self::getContainer()->getParameter('kernel.project_dir') . '/demo/tasks/';

        $this->client->loginUser($author);
        $this->client->request('POST', '/api/tasks', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['title' => 'Креслення', 'memberIds' => [$colleague->getId()]]));
        $task = $this->json();
        $this->client->request('POST', '/api/tasks/' . $task['id'] . '/messages', ['text' => 'Старе креслення'], ['files' => [
            $this->upload($dir . 'Рахунок_на_оплату_118.pdf', 'application/pdf'),
            $this->upload($dir . 'Плити_склад.jpg', 'image/jpeg'),
        ]]);
        self::assertResponseStatusCodeSame(201);
        $message = $this->json();
        [$pdf, $photo] = $message['attachments'];
        $edit = '/api/tasks/' . $task['id'] . '/messages/' . $message['id'] . '/edit';
        $storedPdf = (string) $this->em->getConnection()->fetchOne('SELECT path FROM task_attachment WHERE id = ?', [$pdf['id']]);

        // Колега не може правити чуже.
        $this->client->loginUser($colleague);
        $this->client->request('POST', $edit, ['text' => 'x', 'remove' => [$pdf['id']]]);
        self::assertResponseStatusCodeSame(422);

        // Автор: замінив PDF на новий файл і поправив текст.
        $this->client->loginUser($author);
        $this->client->request('POST', $edit, ['text' => 'Нове креслення', 'remove' => [$pdf['id']]], ['files' => [
            $this->upload($dir . 'Рахунок_на_оплату_118.pdf', 'application/pdf'),
        ]]);
        self::assertResponseIsSuccessful();
        $edited = $this->json();
        self::assertSame('Нове креслення', $edited['text']);
        self::assertNotNull($edited['editedAt']);
        self::assertTrue(array_is_list($edited['attachments']), 'Файли — JSON-масив, не обʼєкт з ключами');
        $ids = array_column($edited['attachments'], 'id');
        self::assertCount(2, $ids);
        self::assertNotContains($pdf['id'], $ids);
        self::assertContains($photo['id'], $ids);

        $conn = $this->em->getConnection();
        self::assertFalse($conn->fetchOne('SELECT 1 FROM task_attachment WHERE id = ?', [$pdf['id']]));
        $removed = $conn->fetchAssociative("SELECT * FROM plan_removed_file WHERE source = 'task' AND file_id = ?", [$pdf['id']]);
        self::assertIsArray($removed);
        self::assertSame($storedPdf, $removed['path']);
        self::assertSame((int) $author->getId(), (int) $removed['removed_by_id']);
        self::assertFileExists(self::getContainer()->getParameter('kernel.project_dir') . '/var/storage/tasks/test/' . $storedPdf, 'Оригінал лишається у сховищі');
        $history = $conn->fetchAssociative('SELECT old_text, files_note FROM task_message_edit WHERE message_id = ?', [$message['id']]);
        self::assertSame('Старе креслення', $history['old_text']);
        self::assertStringContainsString('Прибрано: Рахунок_на_оплату_118.pdf', (string) $history['files_note']);
        self::assertStringContainsString('Додано: Рахунок_на_оплату_118.pdf', (string) $history['files_note']);
        self::assertSame(['file_removed', 'file_added'], array_values(array_filter(
            $conn->fetchFirstColumn("SELECT type FROM plan_event WHERE subject_type = 'task' AND subject_id = ? ORDER BY id", [$task['id']]),
            static fn (string $t) => str_starts_with($t, 'file_'),
        )));

        self::assertSame(0, (int) $conn->fetchOne(
            "SELECT count(*) FROM notification n JOIN plan_event e ON e.id = n.event_id WHERE n.user_id = ? AND e.type IN ('file_removed', 'file_added')",
            [$colleague->getId()],
        ), 'Правка своїх файлів — тиха: без дзвіночка колегам');

        // Чужий/вже прибраний файл — помилка; порожнє повідомлення не лишається.
        $this->client->request('POST', $edit, ['text' => 'Нове креслення', 'remove' => [$pdf['id']]]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', $edit, ['text' => '', 'remove' => $ids]);
        self::assertResponseStatusCodeSame(422);

        // Лише файли, текст той самий — теж «змінено».
        $this->client->request('POST', $edit, ['text' => 'Нове креслення', 'remove' => [$photo['id']]]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->json()['attachments']);

        // Колега бачить правку в стрічці.
        $this->client->loginUser($colleague);
        $this->client->request('GET', '/api/tasks/' . $task['id']);
        $seen = array_first(array_filter($this->json()['messages'], static fn (array $m) => $m['id'] === $message['id']));
        self::assertSame('Нове креслення', $seen['text']);
        self::assertCount(1, $seen['attachments']);
    }

    private function user(WorkRole $role, string $name): TelegramUser
    {
        $user = new TelegramUser()->setPlanFullAccess(true)
            ->setTelegramId(self::PREFIX . $name . '-' . uniqid())
            ->setFirstName(ucfirst($name))
            ->setLastName('Правка')
            ->setWorkRole($role)
            ->setEmail(self::PREFIX . $name . uniqid() . '@example.test');
        $user->decideAccess(AccessStatus::Approved, null);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function upload(string $path, string $mime): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'up');
        copy($path, $copy);

        return new UploadedFile($copy, basename($path), $mime, null, true);
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
