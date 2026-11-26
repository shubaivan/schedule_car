<?php

namespace App\Tests\Tasks;

use App\Entity\TelegramUser;
use App\Enum\AccessStatus;
use App\Tasks\Entity\TaskAttachment;
use App\Tasks\Enum\WorkRole;
use App\Tasks\Message\RenderPdfPages;
use App\Tasks\Message\RenderPdfPagesHandler;
use App\Tasks\Service\AttachmentStorage;
use App\Tasks\Service\PreviewGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Великий PDF не займає процеси сайту (26.11.2026): сторінки малює фоновий воркер
 * (RenderPdfPages), запит сайту — лише з вільним місцем (2 одночасно), інакше 503 «ще готується».
 */
class PdfPagesTest extends WebTestCase
{
    private const string PREFIX = 'pdfpages-test-';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** @var list<resource> */
    private array $held = [];

    protected function setUp(): void
    {
        if (! PreviewGenerator::available()['pdftoppm']) {
            self::markTestSkipped('pdftoppm немає');
        }
        $this->client = self::createClient();
        // Один контейнер на весь тест: черга in-memory не скидається між запитами.
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        if (! isset($this->em)) {
            parent::tearDown();

            return;
        }
        $this->release();
        $conn = $this->em->getConnection();
        $ids = $conn->fetchFirstColumn('SELECT id FROM telegram_user WHERE telegram_id LIKE ?', [self::PREFIX . '%']);

        if ($ids !== []) {
            $list = implode(',', array_map('intval', $ids));
            $conn->executeStatement("DELETE FROM task WHERE creator_id IN ($list)");
            $conn->executeStatement("DELETE FROM telegram_user WHERE id IN ($list)");
        }

        parent::tearDown();
    }

    public function testPagesRenderInBackgroundAndBusySiteAnswersNotReady(): void
    {
        $id = $this->uploadPdf(3);
        $attachment = $this->em->find(TaskAttachment::class, $id) ?? self::fail('attachment');
        $storage = self::getContainer()->get(AttachmentStorage::class);

        // Завантажили — решта сторінок одразу у фоновій черзі (одне повідомлення на файл).
        $queued = array_values(array_filter($this->queue(), static fn (object $m) => $m instanceof RenderPdfPages && $m->attachmentId === $id));
        self::assertCount(1, $queued);
        self::assertNull($queued[0]->hdPage);
        self::assertFileDoesNotExist($storage->page($attachment, 2));

        // Обидва місця сайту зайняті (малюють інші запити) — не чекаємо: 503, спробувати за мить.
        $this->holdSlots();
        $this->client->request('GET', '/api/tasks/files/' . $id . '/page/2');
        self::assertResponseStatusCodeSame(503);
        self::assertSame('3', $this->client->getResponse()->headers->get('Retry-After'));
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        // Файл уже в черзі (позначка .queued) — повторний запит не ставить його вдруге.
        self::assertFileExists($storage->previewDir($attachment) . '/.queued');
        self::assertCount(0, array_filter($this->queue(), static fn (object $m) => $m instanceof RenderPdfPages && $m->attachmentId === $id && $m->hdPage === null));

        // Воркер малює всі сторінки — сайт віддає з кешу, навіть із зайнятими місцями.
        self::getContainer()->get(RenderPdfPagesHandler::class)(new RenderPdfPages($id));
        foreach ([1, 2, 3] as $n) {
            self::assertFileExists($storage->page($attachment, $n));
        }
        $this->client->request('GET', '/api/tasks/files/' . $id . '/page/2');
        self::assertResponseIsSuccessful();
        self::assertSame('image/jpeg', $this->client->getResponse()->headers->get('Content-Type'));

        // Велика ще не готова й місць немає — звичайна, але без кешу під адресою великої; велика — у фон.
        $this->client->request('GET', '/api/tasks/files/' . $id . '/page/2?hd=1');
        self::assertResponseIsSuccessful();
        self::assertSame((string) file_get_contents($storage->page($attachment, 2)), (string) $this->client->getInternalResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertNotEmpty(array_filter($this->queue(), static fn (object $m) => $m instanceof RenderPdfPages && $m->hdPage === 2));

        // Велику малює лише фон (довга): після нього — справжня велика, з кешем.
        $this->release();
        self::getContainer()->get(RenderPdfPagesHandler::class)(new RenderPdfPages($id, 2));
        $this->client->request('GET', '/api/tasks/files/' . $id . '/page/2?hd=1');
        self::assertResponseIsSuccessful();
        self::assertFileExists($storage->page($attachment, 2, true));
        self::assertStringNotContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        // Сторінки поза файлом — 404, не «готується».
        $this->client->request('GET', '/api/tasks/files/' . $id . '/page/4');
        self::assertResponseStatusCodeSame(404);
    }

    public function testBackgroundWorksInBatchesAndRequeuesTheRest(): void
    {
        $id = $this->uploadPdf(2);
        $attachment = $this->em->find(TaskAttachment::class, $id) ?? self::fail('attachment');
        $storage = self::getContainer()->get(AttachmentStorage::class);
        $handler = self::getContainer()->get(RenderPdfPagesHandler::class);

        $handler(new RenderPdfPages($id, hdPage: 1));
        self::assertFileExists($storage->page($attachment, 1, true));
        self::assertFileDoesNotExist($storage->page($attachment, 1));

        // Продовження з місця, де зупинилась попередня порція: сторінки до неї не чіпає.
        $handler(new RenderPdfPages($id, null, 2));
        self::assertFileExists($storage->page($attachment, 2));
        self::assertFileDoesNotExist($storage->page($attachment, 1));
        self::assertFileDoesNotExist($storage->previewDir($attachment) . '/.queued');

        // PDF зіпсувався — сторінка позначена .failed: фон її більше не пробує (ланцюжок не крутиться),
        // сайт відповідає 404, а не «готується» без кінця.
        file_put_contents($storage->pdf($attachment), '%PDF-1.4 broken');
        $handler(new RenderPdfPages($id));
        self::assertFileExists($storage->page($attachment, 1) . '.failed');
        self::assertSame([], glob($storage->previewDir($attachment) . '/*.tmp-*') ?: []);
        $this->client->request('GET', '/api/tasks/files/' . $id . '/page/1');
        self::assertResponseStatusCodeSame(404);

        // Неіснуюче вкладення — тихо нічого.
        $handler(new RenderPdfPages(2_000_000_000));
        self::addToAssertionCount(1);
    }

    private function uploadPdf(int $pages): int
    {
        $user = new TelegramUser()->setPlanFullAccess(true)
            ->setTelegramId(self::PREFIX . uniqid())
            ->setFirstName('Pdf')
            ->setLastName('Тестовий')
            ->setWorkRole(WorkRole::Manager)
            ->setEmail(self::PREFIX . uniqid() . '@example.test');
        $user->decideAccess(AccessStatus::Approved, null);
        $this->em->persist($user);
        $this->em->flush();
        $this->client->loginUser($user);

        $this->client->request('POST', '/api/tasks', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['title' => 'Альбом']));
        $task = (array) json_decode((string) $this->client->getResponse()->getContent(), true);
        $file = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($file, self::pdf($pages));
        $this->client->request('POST', '/api/tasks/' . $task['id'] . '/messages', ['text' => 'Альбом'], [
            'files' => [new UploadedFile($file, 'album.pdf', 'application/pdf', null, true)],
        ]);
        self::assertResponseStatusCodeSame(201);
        $message = (array) json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame($pages, $message['attachments'][0]['pages']);

        return (int) $message['attachments'][0]['id'];
    }

    /** @return list<object> */
    private function queue(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_map(static fn ($e) => $e->getMessage(), array_values([...$transport->getSent()]));
    }

    private function holdSlots(): void
    {
        $root = self::getContainer()->get(AttachmentStorage::class)->root();

        foreach ([0, 1] as $i) {
            $lock = fopen($root . '/.page-slot-' . $i . '.lock', 'c');
            self::assertNotFalse($lock);
            self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $this->held[] = $lock;
        }
    }

    private function release(): void
    {
        foreach ($this->held as $lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->held = [];
    }

    /** Найпростіший коректний PDF на $pages порожніх сторінок A4 (з таблицею xref). */
    private static function pdf(int $pages): string
    {
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>'];
        $kids = [];
        for ($i = 0; $i < $pages; ++$i) {
            $kids[] = (3 + $i) . ' 0 R';
        }
        $objects[] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $pages . ' >>';
        for ($i = 0; $i < $pages; ++$i) {
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>';
        }
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $n => $body) {
            $offsets[] = strlen($out);
            $out .= ($n + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $out .= sprintf("%010d 00000 n \n", $o);
        }

        return $out . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }
}
