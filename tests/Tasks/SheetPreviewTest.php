<?php

namespace App\Tests\Tasks;

use App\Entity\TelegramUser;
use App\Enum\AccessStatus;
use App\Tasks\Entity\TaskAttachment;
use App\Tasks\Enum\WorkRole;
use App\Tasks\Service\AttachmentStorage;
use App\Tasks\Service\PreviewGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use ZipArchive;

/**
 * Широка Excel-таблиця в перегляді — одна сторінка «по ширині», без білого поля навколо
 * (Олександр 26.11: «Агростройсервіс … прорахунок.xlsx» різався на 5 сторінок). Потрібен LibreOffice.
 */
class SheetPreviewTest extends WebTestCase
{
    private const string PREFIX = 'sheetpv-test-';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        if (! PreviewGenerator::available()['libreoffice'] || ! PreviewGenerator::available()['pdftoppm']) {
            self::markTestSkipped('LibreOffice/pdftoppm немає');
        }
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        if (! isset($this->em)) {
            parent::tearDown();

            return;
        }
        $conn = $this->em->getConnection();
        $ids = $conn->fetchFirstColumn('SELECT id FROM telegram_user WHERE telegram_id LIKE ?', [self::PREFIX . '%']);

        if ($ids !== []) {
            $list = implode(',', array_map('intval', $ids));
            $conn->executeStatement("DELETE FROM task WHERE creator_id IN ($list)");
            $conn->executeStatement("DELETE FROM telegram_user WHERE id IN ($list)");
        }

        parent::tearDown();
    }

    public function testWideSpreadsheetIsOnePageWithoutBlankMargins(): void
    {
        $file = $this->upload(self::xlsx(30, 6), 'Прорахунок.xlsx');

        self::assertSame('ready', $file['preview']);
        self::assertSame(1, $file['pages']);
        // Мініатюра обрізана по таблиці: широка смуга, а не аркуш A4.
        self::assertGreaterThan(2.5, $file['width'] / $file['height']);
        self::assertMatchesRegularExpression('#^/api/tasks/files/\d+/r[0-9a-f]{8}/page/$#', $file['urls']['page']);

        $this->client->request('GET', $file['urls']['page'] . '1');
        self::assertResponseIsSuccessful();
        $page = getimagesizefromstring((string) $this->client->getInternalResponse()->getContent()) ?: self::fail('not an image');
        self::assertGreaterThan(2.5, $page[0] / $page[1]);

        // Перегенерація старого файла: кеш сторінок прибрано, результат той самий.
        $attachment = $this->em->find(TaskAttachment::class, $file['id']) ?? self::fail('attachment');
        $storage = self::getContainer()->get(AttachmentStorage::class);
        self::assertFileExists($storage->page($attachment, 1));
        self::assertTrue(self::getContainer()->get(PreviewGenerator::class)->refitSheet($attachment));
        self::assertFileDoesNotExist($storage->page($attachment, 1));
        self::assertSame(1, $attachment->getPages());
    }

    /** @return array<string, mixed> */
    private function upload(string $path, string $name): array
    {
        $user = new TelegramUser()->setPlanFullAccess(true)
            ->setTelegramId(self::PREFIX . uniqid())
            ->setFirstName('Sheet')
            ->setLastName('Тестовий')
            ->setWorkRole(WorkRole::Manager)
            ->setEmail(self::PREFIX . uniqid() . '@example.test');
        $user->decideAccess(AccessStatus::Approved, null);
        $this->em->persist($user);
        $this->em->flush();
        $this->client->loginUser($user);

        $this->client->request('POST', '/api/tasks', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['title' => 'Таблиця']));
        $task = (array) json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->client->request('POST', '/api/tasks/' . $task['id'] . '/messages', ['text' => 'Прорахунок'], [
            'files' => [new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true)],
        ]);
        self::assertResponseStatusCodeSame(201);
        $id = (int) ((array) json_decode((string) $this->client->getResponse()->getContent(), true))['attachments'][0]['id'];

        // Офісне превʼю робиться після відповіді (kernel.terminate) — беремо свіжий стан файла.
        return $this->get('/api/plan/files/task/' . $id);
    }

    /** @return array<string, mixed> */
    private function get(string $url): array
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $data = (array) json_decode((string) $this->client->getResponse()->getContent(), true);

        return isset($data['file']) && is_array($data['file']) ? $data['file'] : $data;
    }

    /** Найпростіша книга xlsx: $cols стовпців × $rows рядків чисел, без налаштувань друку. */
    private static function xlsx(int $cols, int $rows): string
    {
        $col = static function (int $n): string {
            $s = '';
            for (++$n; $n > 0; $n = intdiv($n - 1, 26)) {
                $s = chr(65 + ($n - 1) % 26) . $s;
            }

            return $s;
        };
        $data = '';
        for ($r = 1; $r <= $rows; ++$r) {
            $data .= '<row r="' . $r . '">';
            for ($c = 0; $c < $cols; ++$c) {
                $data .= '<c r="' . $col($c) . $r . '"><v>' . ($r * 1000 + $c) . '</v></c>';
            }
            $data .= '</row>';
        }
        $path = tempnam(sys_get_temp_dir(), 'xlsx') . '.xlsx';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Аркуш1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><dimension ref="A1:' . $col($cols - 1) . $rows . '"/><sheetData>' . $data . '</sheetData><pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/></worksheet>');
        $zip->close();

        return $path;
    }
}
