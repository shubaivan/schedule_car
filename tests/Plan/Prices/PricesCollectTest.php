<?php

namespace App\Tests\Plan\Prices;

use App\Entity\TelegramUser;
use App\Enum\AccessStatus;
use App\Plan\Prices\Enum\SnapshotStatus;
use App\Plan\Prices\Repository\PriceSnapshotRepository;
use App\Plan\Prices\Repository\PriceSourceRepository;
use App\Plan\Prices\Service\KovalskaCrawler;
use App\Plan\Prices\Service\PriceCollector;
use App\Plan\Prices\Service\SnapshotWriter;
use App\Tasks\Enum\WorkRole;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Збір з сайту пише знімок; збій — знімок «помилка», попередні ціни лишаються. Доступ людині — консоллю. */
class PricesCollectTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->rollback();
        parent::tearDown();
    }

    public function testCollectStoresSnapshotOrFailure(): void
    {
        $html = (string) file_get_contents(__DIR__ . '/fixtures/kovalska-jumpers-bar.html');
        $source = self::getContainer()->get(PriceSourceRepository::class)->byCode('kovalska');
        self::assertNotNull($source);

        $ok = $this->collector([new MockResponse("User-agent: *\nDisallow: /api/\n"), new MockResponse($html), new MockResponse($html)])->collect($source, ['jumpers-bar']);
        self::assertSame(SnapshotStatus::Ok, $ok->getStatus());
        self::assertSame(4, $ok->getItemsCount(), 'дві сторінки по дві позиції');

        $failed = $this->collector([new MockResponse('', ['http_code' => 503])])->collect($source, ['jumpers-bar']);
        self::assertSame(SnapshotStatus::Failed, $failed->getStatus());
        self::assertStringContainsString('robots.txt', (string) $failed->getNote());

        self::assertSame($ok, self::getContainer()->get(PriceSnapshotRepository::class)->latestOk($source));
    }

    public function testAccessCommandGrantsOnePerson(): void
    {
        $user = new TelegramUser()->setTelegramId('pa-' . uniqid('', true))->setFirstName('Економіст')->setWorkRole(WorkRole::Accountant);
        $user->decideAccess(AccessStatus::Approved, null);
        $this->em->persist($user);
        $this->em->flush();

        $tester = new CommandTester(new Application(self::$kernel)->find('plan:prices:access'));

        $tester->execute(['who' => (string) $user->getId(), '--grant' => true, '--dry-run' => true]);
        self::assertFalse($user->hasPlanPricesAccess());

        $tester->execute(['who' => (string) $user->getId(), '--grant' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertTrue($user->hasPlanPricesAccess());

        $tester->execute(['--list' => true]);
        self::assertStringContainsString('особисто', $tester->getDisplay());

        self::assertSame(2, $tester->execute(['who' => (string) $user->getId()]), 'без --grant / --revoke');
    }

    /** @param list<MockResponse> $responses */
    private function collector(array $responses): PriceCollector
    {
        $crawler = new KovalskaCrawler(new MockHttpClient($responses), new NullLogger(), 0.0, static function (float $s): void {
        });

        return new PriceCollector($crawler, self::getContainer()->get(SnapshotWriter::class));
    }
}
