<?php

namespace App\Tests\Plan\Prices;

use App\Entity\TelegramUser;
use App\Enum\AccessStatus;
use App\Plan\Prices\Repository\PriceSourceRepository;
use App\Plan\Prices\Service\Offer;
use App\Plan\Prices\Service\SnapshotWriter;
use App\Supply\Enum\SupplyRole;
use App\Tasks\Enum\WorkRole;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * «Ціни конкурентів»: хто бачить (директор, економіст, суперадмін), таблиця з останнього знімка, рішення економіста,
 * завантаження прайсу файлом і CSV. Наш прайс — tests/Plan/Prices/fixtures (PLAN_OUR_PRICES_DIR).
 */
class PricesApiTest extends WebTestCase
{
    private const string API = '/api/plan/prices';

    private KernelBrowser $browser;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->browser->setServerParameter('HTTP_X_REQUESTED_WITH', 'XMLHttpRequest');
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $this->em->rollback();
        parent::tearDown();
    }

    /** @return iterable<string, array{WorkRole, bool, bool, 3?: bool}> */
    public static function people(): iterable
    {
        yield 'директор' => [WorkRole::Director, false, true];
        yield 'економіст з особистим доступом' => [WorkRole::Accountant, true, true];
        yield 'бухгалтер без доступу' => [WorkRole::Accountant, false, false];
        yield 'менеджер з продажу' => [WorkRole::Manager, false, false];
        yield 'адміністратор' => [WorkRole::Admin, false, false];
        yield 'виробництво' => [WorkRole::Production, false, false];
        yield 'суперадмін' => [WorkRole::Production, false, true, true];
    }

    #[DataProvider('people')]
    public function testOnlyDirectorEconomistAndSuperadminSeePrices(WorkRole $role, bool $flag, bool $sees, bool $superadmin = false): void
    {
        $this->browser->loginUser($this->person($role, $flag, $superadmin));

        foreach ([self::API, self::API . '/snapshots', self::API . '/export'] as $url) {
            $this->browser->request('GET', $url);
            self::assertSame($sees ? 200 : 403, $this->browser->getResponse()->getStatusCode(), $url);
        }

        $this->browser->request('GET', '/api/me');
        self::assertSame($sees, $this->json()['capabilities']['prices.view'] ?? null);
    }

    public function testClosedWithoutLogin(): void
    {
        $this->browser->request('GET', self::API);

        self::assertContains($this->browser->getResponse()->getStatusCode(), [302, 401]);
    }

    public function testTableFromLatestSnapshotAndEconomistDecisions(): void
    {
        $this->snapshot('kovalska', [
            new Offer('ПК 90-15-8', 30285.0, 'multi-hollow-serial', 'шт', 'https://shop.kovalska.com/multi-hollow-serial/pk-90-15-8/'),
            new Offer('3 ПБ 34-4-п', 1100.0, 'jumpers-bar', 'шт', 'https://shop.kovalska.com/jumpers-bar/3-pb-34-4-p/'),
            new Offer('ПБ 60.12-8', 15000.0, 'deckless-molding-plates', 'шт', 'https://shop.kovalska.com/deckless-molding-plates/pb-60-12-8/'),
        ]);
        $this->browser->loginUser($this->person(WorkRole::Director));

        $data = $this->get(self::API);
        self::assertTrue($data['configured']);
        self::assertSame(['zbv' => '23.12.2026', 'beton' => '01.11.2026'], $data['ourDates']);
        self::assertContains('Бетон (зима)', $data['groups']);

        $slab = $this->row($data, 'ПК 90-15-8АТVт');
        self::assertSame(['name' => 'ПК 90-15-8', 'price' => 30285, 'diff' => 0.4, 'level' => 'base', 'levelLabel' => 'за маркою', 'variants' => 0], array_intersect_key($slab['cells']['kovalska'], array_flip(['name', 'price', 'diff', 'level', 'levelLabel', 'variants'])));
        self::assertTrue($slab['cells']['kovalska']['review'], 'хвіст АТVт — на перевірку економісту');
        $lintel = $this->row($data, '3 ПБ 34-4п');
        self::assertSame(-8.3, $lintel['cells']['kovalska']['diff']);
        self::assertFalse($lintel['cells']['kovalska']['review']);
        self::assertSame(['ПБ 60.12-8'], array_column($data['missing'], 'name'));
        self::assertSame('Плити безопалубного формування ПБ', $data['missing'][0]['category']);
        self::assertSame(1, $data['stats']['kovalska']['review']);
        self::assertSame(1, $data['stats']['kovalska']['cheaper']);

        $this->post(self::API . '/decisions', ['source' => 'kovalska', 'key' => $slab['key'], 'verdict' => 'confirm', 'name' => 'ПК 90-15-8']);
        self::assertResponseIsSuccessful();
        $cell = $this->row($this->get(self::API), 'ПК 90-15-8АТVт')['cells']['kovalska'];
        self::assertTrue($cell['confirmed']);
        self::assertFalse($cell['review']);

        $this->post(self::API . '/decisions', ['source' => 'kovalska', 'key' => $lintel['key'], 'verdict' => 'reject']);
        $data = $this->get(self::API);
        self::assertTrue($this->row($data, '3 ПБ 34-4п')['cells']['kovalska']['rejected']);
        self::assertNull($this->row($data, '3 ПБ 34-4п')['cells']['kovalska']['diff']);
        self::assertContains('3 ПБ 34-4-п', array_column($data['missing'], 'name'), 'відхилена пара — їхня позиція «немає в нас»');

        $this->post(self::API . '/decisions', ['source' => 'kovalska', 'key' => $lintel['key'], 'verdict' => 'reset']);
        self::assertFalse($this->row($this->get(self::API), '3 ПБ 34-4п')['cells']['kovalska']['rejected']);

        $this->post(self::API . '/decisions', ['source' => 'kovalska', 'key' => 'zbv||Нема такого', 'verdict' => 'reject']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testFailedCollectKeepsPreviousPrices(): void
    {
        $this->snapshot('kovalska', [new Offer('3 ПБ 34-4-п', 1100.0, 'jumpers-bar')]);
        $source = self::getContainer()->get(PriceSourceRepository::class)->byCode('kovalska');
        self::assertNotNull($source);
        self::getContainer()->get(SnapshotWriter::class)->failed($source, '/jumpers-bar/ відповів 503');
        $this->browser->loginUser($this->person(WorkRole::Director));

        $data = $this->get(self::API);
        $kovalska = $data['sources'][0];
        self::assertSame(1, $kovalska['snapshot']['items']);
        self::assertSame('/jumpers-bar/ відповів 503', $kovalska['lastError']['note']);
        self::assertSame(1100, $this->row($data, '3 ПБ 34-4п')['cells']['kovalska']['price']);
    }

    public function testImportCompetitorPriceListFile(): void
    {
        $this->browser->loginUser($this->person(WorkRole::Accountant, true));
        $path = (string) tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, "Назва;Ціна з ПДВ, грн\nПК 90-15-8 плита перекриття;27 328,80\nФБС 24.4.6-Т УВБ;4 650\n");

        $this->browser->request('POST', self::API . '/import', ['source' => 'ukfreewell'], ['file' => new UploadedFile($path, 'ukfreewell.csv', 'text/csv', null, true)]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, $this->json()['items']);

        $data = $this->get(self::API);
        $cell = $this->row($data, 'ФБС 24.4.6-т')['cells']['ukfreewell'];
        self::assertEquals(-7.0, $cell['diff']);
        self::assertSame('base', $cell['level']);
        self::assertSame('ukfreewell.csv', $data['sources'][1]['snapshot']['fileName']);

        $this->browser->request('POST', self::API . '/import', ['source' => 'kovalska'], ['file' => new UploadedFile($path, 'k.csv', 'text/csv', null, true)]);
        self::assertResponseStatusCodeSame(400, 'Ковальська збирається з сайту, не файлом');

        file_put_contents($path, "щось;інше\n1;2\n");
        $this->browser->request('POST', self::API . '/import', ['source' => 'ukfreewell'], ['file' => new UploadedFile($path, 'bad.csv', 'text/csv', null, true)]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Назва', $this->json()['error']);

        $this->browser->setServerParameter('HTTP_X_REQUESTED_WITH', '');
        $this->browser->request('POST', self::API . '/import', ['source' => 'ukfreewell'], ['file' => new UploadedFile($path, 'x.csv', 'text/csv', null, true)]);
        self::assertResponseStatusCodeSame(403);
        @unlink($path);
    }

    public function testCsvExportForExcel(): void
    {
        $this->snapshot('kovalska', [
            new Offer('3 ПБ 34-4-п', 1100.0, 'jumpers-bar'),
            new Offer('=HYPERLINK("x")', 10.0, 'jumpers-bar'),
        ]);
        $this->browser->loginUser($this->person(WorkRole::Director));

        $this->browser->request('GET', self::API . '/export?group=' . rawurlencode('Перетинки брускові'));
        $csv = (string) $this->browser->getResponse()->getContent();
        self::assertStringStartsWith("\xEF\xBB\xBFГрупа;Назва;\"Наша ціна\";", $csv);
        self::assertStringContainsString('"Перетинки брускові";"3 ПБ 34-4п";1200;"3 ПБ 34-4-п";1100;-8,3;точний', $csv);
        self::assertStringNotContainsString('Плити перекриття', $csv, 'фільтр групи');
        self::assertStringContainsString('attachment; filename=tsiny-konkurentiv-', (string) $this->browser->getResponse()->headers->get('Content-Disposition'));

        $this->browser->request('GET', self::API . '/export?view=missing');
        self::assertStringContainsString("'=HYPERLINK", (string) $this->browser->getResponse()->getContent(), 'формула з чужого сайту — як текст');
    }

    private function person(WorkRole $role, bool $pricesFlag = false, bool $superadmin = false): TelegramUser
    {
        $user = new TelegramUser()
            ->setTelegramId('pr-' . uniqid('', true))
            ->setFirstName('Тест-Ціни')
            ->setWorkRole($role)
            ->setSupplyRole(SupplyRole::Worker)
            ->setPlanPricesAccess($pricesFlag)
            ->setSuperadmin($superadmin);
        $user->decideAccess(AccessStatus::Approved, null);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /** @param list<Offer> $offers */
    private function snapshot(string $code, array $offers): void
    {
        $source = self::getContainer()->get(PriceSourceRepository::class)->byCode($code);
        self::assertNotNull($source);
        self::getContainer()->get(SnapshotWriter::class)->store($source, $offers);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function row(array $data, string $name): array
    {
        foreach ($data['rows'] as $row) {
            if ($row['name'] === $name && $row['kind'] === 'zbv') {
                return $row;
            }
        }

        self::fail('Немає рядка ' . $name);
    }

    /** @return array<string, mixed> */
    private function get(string $url): array
    {
        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /** @param array<string, mixed> $body */
    private function post(string $url, array $body): void
    {
        $this->browser->request('POST', $url, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($body));
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return (array) json_decode((string) $this->browser->getResponse()->getContent(), true);
    }
}
