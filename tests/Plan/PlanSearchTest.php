<?php

namespace App\Tests\Plan;

use App\Plan\Search\PlanSearch;
use App\Plan\Search\SearchProjector;
use App\Supply\Enum\SupplyRole;
use App\Tasks\Enum\WorkRole;
use App\Warehouse\Entity\WhActivity;
use App\Warehouse\Entity\WhCategory;
use App\Warehouse\Entity\WhItem;
use App\Warehouse\Enum\ActivityAction;
use App\Warehouse\Enum\CategoryScope;
use App\Warehouse\Enum\Tracking;
use App\Warehouse\Service\ActivityLog;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Розумний пошук «Плану» (S4): один індекс search_document на задачі, коментарі,
 * файли, заявки, склад і людей; видимість за ролями; фасети, що рахуються без
 * власного фільтра; «усі прецеденти людини» без слова; індекс живе за подіями
 * й перебудовується ідемпотентно.
 */
class PlanSearchTest extends WebTestCase
{
    use S4Fixtures;

    private const string PREFIX = 's4-search-';

    public function testExecutorSeesOnlyOwnTasksAndTheirCommentsAndFiles(): void
    {
        $manager = $this->user(WorkRole::Manager, 'mgr');
        $worker = $this->user(WorkRole::Production, 'wrk');
        $outsider = $this->user(WorkRole::Production, 'out');
        $director = $this->user(WorkRole::Director, 'dir');
        $token = 'ькп' . substr(md5(uniqid()), 0, 6);

        $this->login($manager);
        $task = $this->send('POST', '/api/tasks', ['title' => 'Укриття ' . $token, 'client' => 'ТОВ Будінвест', 'memberIds' => [$worker->getId()]]);
        $this->send('POST', '/api/tasks/' . $task['id'] . '/messages', ['text' => 'Прорахунок ' . $token . ' готовий']);
        $this->upload($task['id'], 'Креслення-' . $token . '.txt');

        // Частина слова, інший регістр — задача, коментар і файл.
        $this->login($worker);
        $found = $this->search(['q' => mb_strtoupper(mb_substr($token, 0, 6))]);
        self::assertSame(3, $found['total']);
        self::assertEquals(['task' => 1, 'comment' => 1, 'file' => 1], self::facet($found, 'type'));
        self::assertSame('task', $found['hits'][0]['docType'], 'Сама задача — вище за її коментар');
        self::assertContains(true, array_column($found['hits'][0]['title'], 'm'), 'Збіг підсвічено');

        // Чужий не бачить ні задачі, ні коментаря, ні файлу — і в лічильниках теж.
        $this->login($outsider);
        $none = $this->search(['q' => $token]);
        self::assertSame(0, $none['total']);
        self::assertSame([], $none['hits']);
        self::assertSame([], self::facet($none, 'type'));
        self::assertSame(0, $this->search(['author' => $manager->getId()])['total'], 'Порожній запит + фільтр теж не видає чужого');

        // Директор бачить усе.
        $this->login($director);
        self::assertSame(3, $this->search(['q' => $token])['total']);

        // Учасника прибрали — разом із задачею зникли її коментарі й файли.
        $this->login($manager);
        $this->send('PATCH', '/api/tasks/' . $task['id'], ['memberIds' => []]);
        $this->login($worker);
        self::assertSame(0, $this->search(['q' => $token])['total']);
    }

    /** «План» (Олександр, 16.11): чужа заявка, її коментар — не в пошуку того, хто в ній не присутній. */
    public function testOutsiderDoesNotFindForeignSupplyRequest(): void
    {
        $token = 'щбн' . substr(md5(uniqid()), 0, 6);
        $author = $this->user(WorkRole::Production, 'sup-author');
        $sales = $this->user(WorkRole::Manager, 'sup-sales');
        $director = $this->user(WorkRole::Director, 'sup-dir');
        $supplyManager = $this->user(WorkRole::Production, 'sup-sm', SupplyRole::Manager);

        $this->login($author);
        $request = $this->supply('Щебінь ' . $token, 'Цех 7');
        $this->login($supplyManager);
        $this->send('POST', '/api/supply/requests/' . $request['id'] . '/comments', ['text' => 'Щебінь ' . $token . ' замовлено']);

        $this->login($sales);
        self::assertSame(0, $this->search(['q' => $token])['total'], 'Продажі не присутні в заявці — не бачать ні заявки, ні коментаря');

        $this->login($author);
        self::assertSame(2, $this->search(['q' => $token])['total']);
        $this->login($director);
        self::assertSame(2, $this->search(['q' => $token])['total']);
        $this->login($supplyManager);
        self::assertSame(2, $this->search(['q' => $token])['total']);
    }

    public function testFacetsCountWithoutOwnFilterAndPrecedentsOfAPersonWithoutQuery(): void
    {
        $token = 'цмн' . substr(md5(uniqid()), 0, 6);
        $mgrX = $this->user(WorkRole::Manager, 'x');
        $mgrY = $this->user(WorkRole::Manager, 'y');
        $supplyManager = $this->user(WorkRole::Manager, 'sm', SupplyRole::Manager);

        $this->login($mgrX);
        $a = $this->supply('Цемент ' . $token . ' ПЦ-500', 'Цех 1');
        $b = $this->supply('Цемент ' . $token . ' ПЦ-400', 'Цех 2');
        $this->send('POST', '/api/tasks', ['title' => 'Розрахунок цементу ' . $token]);

        $this->login($mgrY);
        $this->supply('Пісок ' . $token, 'Цех 1');
        $this->send('POST', '/api/tasks', ['title' => 'Цемент ' . $token . ' для плитки']);

        // Менеджер постачання взяв заявку в роботу й відписався — він «виконавець/менеджер» заявки.
        $this->login($supplyManager);
        $this->send('POST', '/api/supply/requests/' . $a['id'] . '/status', ['to' => 'in_progress']);
        $this->send('POST', '/api/supply/requests/' . $a['id'] . '/comments', ['text' => 'Ціну на цемент ' . $token . ' уточню']);

        $this->login($mgrX);
        // «цемент» + тип=заявка + автор=X: дві заявки X.
        $r = $this->search(['q' => 'цемент ' . $token, 'type' => 'supply', 'author' => $mgrX->getId()]);
        self::assertSame(2, $r['total']);
        self::assertEqualsCanonicalizing([$a['id'], $b['id']], array_column(array_column($r['hits'], 'subject'), 'id'));
        // Фасет «тип» рахується без фільтра типу (але з автором): заявки X (2) і задача X (1).
        self::assertEquals(['task' => 1, 'supply' => 2], self::facet($r, 'type'));
        // Фасет «автор» — без фільтра автора (але з типом): лише X («Пісок» Y не містить «цемент»).
        self::assertEquals([(string) $mgrX->getId() => 2], self::facet($r, 'author', 'id'));
        self::assertEquals(['supply:new' => 1, 'supply:in_progress' => 1], self::facet($r, 'status'));
        self::assertSame(1, $this->search(['q' => $token, 'type' => 'supply', 'status' => 'supply:in_progress'])['total']);
        self::assertSame(1, $this->search(['q' => $token, 'type' => 'supply', 'client' => 'цех 2'])['total'], 'Контрагент/об\'єкт — за частиною');

        // «Усі прецеденти менеджера постачання» без слова: заявка, яку він веде, і його коментар.
        $all = $this->search(['person' => $supplyManager->getId(), 'q' => '']);
        $mine = array_values(array_filter($all['hits'], static fn ($h) => str_contains(implode('', array_column($h['title'], 't')), $token)));
        self::assertEqualsCanonicalizing(['supply', 'supply_comment'], array_column($mine, 'docType'));
        self::assertSame(1, $this->search(['manager' => $supplyManager->getId(), 'type' => 'supply', 'q' => $token])['total'], 'Менеджер заявки — хто її веде');
        self::assertSame(1, $this->search(['executor' => $supplyManager->getId(), 'type' => 'supply', 'q' => $token])['total']);

        // Кілька слів — кожне має знайтись; невідомий тип — нічого, а не «усе».
        self::assertSame(0, $this->search(['q' => 'бетон ' . $token])['total']);
        self::assertSame(0, $this->search(['q' => $token, 'type' => 'nonsense'])['total']);

        // Сторінки.
        $page1 = $this->search(['q' => $token, 'limit' => 2]);
        self::assertTrue($page1['more']);
        $page2 = $this->search(['q' => $token, 'limit' => 2, 'offset' => 2]);
        self::assertEmpty(array_intersect(array_column($page1['hits'], 'id'), array_column($page2['hits'], 'id')));
    }

    public function testFacetCapKeepsTheNewestDocuments(): void
    {
        $token = 'кап' . substr(md5(uniqid()), 0, 6);
        $conn = $this->em->getConnection();
        $base = 900_000_000;
        $sql = "INSERT INTO search_document (id, doc_type, subject_type, subject_id, ref_id, title, client, search_text, visible_all, created_at, updated_at)
                SELECT :base + g, 'task', 'task', :base + g, :base + 500000000 + g, :title, :client, :text, true, :at, :at FROM generate_series(1, :n) g";
        $conn->executeStatement($sql, ['base' => $base, 'title' => $token, 'client' => 'old-' . $token, 'text' => $token, 'at' => '2020-01-01 00:00:00', 'n' => PlanSearch::FACET_CAP + 4]);
        $conn->executeStatement($sql, ['base' => $base + 10_000, 'title' => $token, 'client' => 'new-' . $token, 'text' => $token, 'at' => '2026-01-01 00:00:00', 'n' => 1]);

        try {
            $this->login($this->user(WorkRole::Manager, 'cap'));
            $r = $this->search(['q' => $token]);

            self::assertTrue($r['approximate']);
            self::assertArrayHasKey('new-' . $token, self::facet($r, 'client', 'name'));
        } finally {
            $conn->executeStatement('DELETE FROM search_document WHERE id > ? AND id <= ?', [$base, $base + 10_001]);
        }
    }

    public function testWarehouseIsVisibleOnlyWithWarehouseAccess(): void
    {
        $token = 'скл' . substr(md5(uniqid()), 0, 6);
        $worker = $this->user(WorkRole::Production, 'wh-wrk');
        $keeper = $this->user(WorkRole::Manager, 'wh-mgr', SupplyRole::Manager);

        $category = $this->em->getRepository(WhCategory::class)->findOneBy(['scope' => CategoryScope::Item]) ?? new WhCategory()->setScope(CategoryScope::Item)->setName('Тест ' . $token)->setPrefix('ТТ');
        $this->em->persist($category);
        $item = new WhItem()->setInventoryNumber('S4-' . $token)->setName('Перфоратор ' . $token)->setCategory($category)->setTracking(Tracking::Unit)->setUnit('шт');
        $this->em->persist($item);
        $this->em->flush();
        // Так само, як картка зі складу: запис у журнал → подія → індекс.
        self::getContainer()->get(ActivityLog::class)->record(ActivityAction::Create, $item, $keeper, WhActivity::CHANNEL_ADMIN);

        try {
            $this->login($keeper);
            $found = $this->search(['q' => $token]);
            self::assertSame(1, $found['total']);
            self::assertSame('wh_item', $found['hits'][0]['docType']);
            self::assertEquals(['warehouse' => 1], self::facet($found, 'type'));

            $this->login($worker);
            self::assertSame(0, $this->search(['q' => $token])['total']);
            self::assertNotContains('warehouse', array_column($this->get('/api/plan/search/meta')['types'], 'key'));
        } finally {
            $conn = $this->em->getConnection();
            $conn->executeStatement("DELETE FROM search_document WHERE subject_type = 'wh_item' AND subject_id = ?", [$item->getId()]);
            $conn->executeStatement("DELETE FROM plan_subject_activity WHERE subject_type = 'wh_item' AND subject_id = ?", [$item->getId()]);
            $conn->executeStatement('DELETE FROM wh_activity WHERE subject_id = ? AND subject_type = ?', [$item->getId(), 'item']);
            $conn->executeStatement('DELETE FROM wh_item WHERE id = ?', [$item->getId()]);
        }
    }

    public function testIndexFollowsCommentEditDeleteStatusAndFiles(): void
    {
        $manager = $this->user(WorkRole::Manager, 'ev-mgr');
        $token = 'пдя' . substr(md5(uniqid()), 0, 6);

        $this->login($manager);
        $task = $this->send('POST', '/api/tasks', ['title' => 'Балки ' . $token]);
        $msg = $this->send('POST', '/api/tasks/' . $task['id'] . '/messages', ['text' => 'Перше ' . $token . ' слово']);
        self::assertSame(1, $this->search(['q' => 'перше ' . $token])['total']);

        $this->send('PATCH', '/api/tasks/' . $task['id'] . '/messages/' . $msg['id'], ['text' => 'Виправлене ' . $token]);
        self::assertSame(0, $this->search(['q' => 'перше ' . $token])['total'], 'Стара редакція не шукається');
        self::assertSame(1, $this->search(['q' => 'виправлене ' . $token])['total']);

        $this->client->request('DELETE', '/api/tasks/' . $task['id'] . '/messages/' . $msg['id']);
        self::assertSame(0, $this->search(['q' => 'виправлене ' . $token])['total'], 'Видалений коментар зник з індексу');

        $this->send('POST', '/api/tasks/' . $task['id'] . '/status', ['to' => 'in_work']);
        $r = $this->search(['q' => $token, 'status' => 'task:in_work']);
        self::assertSame(1, $r['total'], 'Статус задачі оновився в індексі');
        self::assertSame('В роботі', $r['hits'][0]['statusLabel']);

        $withFile = $this->upload($task['id'], 'Кошторис-' . $token . '.txt');
        $files = $this->search(['q' => 'кошторис-' . $token, 'type' => 'file']);
        self::assertSame(1, $files['total']);
        self::assertStringContainsString('?f=', $files['hits'][0]['url']);

        // Видалили повідомлення з файлом — файл теж зникає з пошуку (інакше видача веде на 404).
        $this->client->request('DELETE', '/api/tasks/' . $task['id'] . '/messages/' . $withFile['id']);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->search(['q' => 'кошторис-' . $token, 'type' => 'file'])['total'], 'Файл видаленого повідомлення зник з індексу');

        // Заявка: коментар і зміна статусу — теж у індексі.
        $request = $this->supply('Фанера ' . $token, 'Цех 3');
        $this->send('POST', '/api/supply/requests/' . $request['id'] . '/comments', ['text' => 'Коментар ' . $token . ' до фанери']);
        self::assertSame(1, $this->search(['q' => 'коментар ' . $token, 'type' => 'comment'])['total']);
    }

    public function testReindexIsIdempotentAndRepairsTheIndex(): void
    {
        $manager = $this->user(WorkRole::Manager, 'ri-mgr');
        $token = 'рнд' . substr(md5(uniqid()), 0, 6);
        $this->login($manager);
        $task = $this->send('POST', '/api/tasks', ['title' => 'Ригелі ' . $token]);
        $this->send('POST', '/api/tasks/' . $task['id'] . '/messages', ['text' => 'Коментар ' . $token]);

        /** @var SearchProjector $projector */
        $projector = self::getContainer()->get(SearchProjector::class);
        $projector->reindex();
        $second = $projector->reindex();

        foreach ($second as $type => $r) {
            self::assertSame(['upserted' => 0, 'deleted' => 0], $r, 'Повтор нічого не змінює: ' . $type);
        }

        // Розійшлося з джерелом (зіпсували рядок, видалили рядок, лишився сирота) — reindex вирівнює.
        $conn = $this->em->getConnection();
        $conn->executeStatement("UPDATE search_document SET title = 'зіпсовано', search_text = 'зіпсовано' WHERE doc_type = 'task' AND ref_id = ?", [$task['id']]);
        $conn->executeStatement("DELETE FROM search_document WHERE doc_type = 'comment' AND subject_id = ?", [$task['id']]);
        $conn->executeStatement("INSERT INTO search_document (id, doc_type, subject_type, subject_id, ref_id, created_at, updated_at, visible_all) VALUES (nextval('search_document_id_seq'), 'comment', 'task', ?, 2000000, LOCALTIMESTAMP(0), LOCALTIMESTAMP(0), true)", [$task['id']]);

        $fixed = $projector->reindex(['task', 'comment']);
        self::assertSame(1, $fixed['task']['upserted']);
        self::assertSame(1, $fixed['comment']['upserted']);
        self::assertSame(1, $fixed['comment']['deleted']);
        self::assertSame(2, $this->search(['q' => $token])['total']);

        // Синтетика бенчмарка не видаляється бекфілом і не видна в пошуку.
        $conn->executeStatement("INSERT INTO search_document (id, doc_type, subject_type, subject_id, ref_id, title, search_text, created_at, updated_at, visible_all) VALUES (nextval('search_document_id_seq'), 'task', 'task', 1, ?, ?, ?, LOCALTIMESTAMP(0), LOCALTIMESTAMP(0), true)", [SearchProjector::BENCH_REF_BASE + 7, $token, $token]);

        try {
            self::assertSame(0, $projector->reindex(['task'])['task']['deleted']);
            self::assertSame(2, $this->search(['q' => $token])['total']);
        } finally {
            $conn->executeStatement('DELETE FROM search_document WHERE ref_id = ?', [SearchProjector::BENCH_REF_BASE + 7]);
        }

        // Команда: пробний запуск нічого не міняє, звичайний — успішний.
        $this->client->getKernel()->boot();
        $app = new Application($this->client->getKernel());
        $tester = new CommandTester($app->find('plan:search:reindex'));
        self::assertSame(0, $tester->execute(['--dry-run' => true, '--type' => ['task']]));
        self::assertStringContainsString('Пробний запуск', $tester->getDisplay());
        self::assertSame(2, $tester->execute(['--type' => ['nope']]));
    }

    public function testNumbersFindTasksAndSupplyRequests(): void
    {
        $manager = $this->user(WorkRole::Manager, 'num-mgr');
        $this->login($manager);
        $task = $this->send('POST', '/api/tasks', ['title' => 'Номерна задача ' . uniqid()]);
        $request = $this->supply('Номерна заявка', 'Цех 9');
        $number = (string) $request['number'];

        foreach (['№ ' . $task['id'], '№' . $task['id'], '#' . str_pad((string) $task['id'], 4, '0', STR_PAD_LEFT), (string) $task['id']] as $q) {
            self::assertContains($task['id'], array_column(array_column($this->search(['q' => $q, 'type' => 'task', 'limit' => 50])['hits'], 'subject'), 'id'), 'Номер задачі: ' . $q);
        }

        foreach (['№ ' . $number, str_replace('/', '-', $number)] as $q) {
            self::assertContains($request['id'], array_column(array_column($this->search(['q' => $q, 'type' => 'supply'])['hits'], 'subject'), 'id'), 'Номер заявки: ' . $q);
        }

        self::assertSame($this->search(['q' => ''])['total'], $this->search(['q' => '№'])['total'], 'Сам знак номера — не запит');
    }

    /**
     * «оп 1» (Олександр 24.11): слова поруч і в тому ж порядку — першими за будь-якого
     * сортування; задачі, де «оп» і «1» є, але окремо, лишаються в результатах нижче,
     * «топ 1» фразою не вважається. Одне слово сортується як раніше.
     */
    public function testAdjacentWordsComeFirst(): void
    {
        $manager = $this->user(WorkRole::Manager, 'phrase-mgr');
        $this->login($manager);
        $u = uniqid();
        $phrase = $this->send('POST', '/api/tasks', ['title' => 'Сходові марші ' . $u, 'description' => "1СМ30 = 7 120 грн\nОП 1 = 1 050 (640x360x380)"]);
        $apart = $this->send('POST', '/api/tasks', ['title' => 'Опорні подушки ' . $u, 'description' => 'Ціна: ОП-6.4.4. - 1470 грн з ПДВ']);
        $top = $this->send('POST', '/api/tasks', ['title' => 'Топ 1 позицій ' . $u, 'description' => 'оп — окремо']);

        foreach (['recent', 'relevance'] as $sort) {
            $ids = array_column(array_column($this->search(['q' => 'оп 1', 'type' => 'task', 'sort' => $sort, 'limit' => 100])['hits'], 'subject'), 'id');
            self::assertContains($phrase['id'], $ids, $sort);
            self::assertContains($apart['id'], $ids, $sort . ': обидва слова окремо — теж знаходимо');
            self::assertContains($top['id'], $ids, $sort);
            self::assertSame($phrase['id'], $ids[0], $sort . ': фраза першою, хоч задача й старша');
        }

        // «Новіші» без фрази: «топ 1» не фраза, тож старша «оп 1» не обганяє її за датою лише як фраза.
        $recent = array_column(array_column($this->search(['q' => 'оп 1', 'type' => 'task', 'sort' => 'recent', 'limit' => 100])['hits'], 'subject'), 'id');
        self::assertLessThan(array_search($apart['id'], $recent, true), array_search($top['id'], $recent, true), 'без фрази — за датою');

        // Одне слово — як і було: новіші першими.
        $single = array_column(array_column($this->search(['q' => $u, 'type' => 'task', 'sort' => 'recent'])['hits'], 'subject'), 'id');
        self::assertSame([$top['id'], $apart['id'], $phrase['id']], $single);
    }

    public function testSavedSearchesBelongToTheirOwner(): void
    {
        $me = $this->user(WorkRole::Manager, 'sv-me');
        $other = $this->user(WorkRole::Manager, 'sv-other');

        $this->login($me);
        $saved = $this->send('POST', '/api/plan/search/saved', ['name' => 'Цемент X', 'query' => '?q=цемент&type=supply&author=5&evil=1']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('q=%D1%86%D0%B5%D0%BC%D0%B5%D0%BD%D1%82&type=supply&author=5', $saved['query'], 'Лише параметри пошуку');
        self::assertSame(['Цемент X'], array_column($this->get('/api/plan/search/saved'), 'name'));

        $this->send('POST', '/api/plan/search/saved', ['name' => 'Порожній', 'query' => 'evil=1']);
        self::assertResponseStatusCodeSame(422);

        $this->login($other);
        self::assertSame([], $this->get('/api/plan/search/saved'));
        $this->client->request('DELETE', '/api/plan/search/saved/' . $saved['id']);
        self::assertResponseStatusCodeSame(404);

        $this->login($me);
        $this->client->request('DELETE', '/api/plan/search/saved/' . $saved['id']);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json());
    }

    public function testPeopleAreSearchableAndFollowArchive(): void
    {
        $token = 'Людм' . substr(md5(uniqid()), 0, 5);
        $person = $this->user(WorkRole::Accountant, mb_strtolower($token));
        $viewer = $this->user(WorkRole::Production, 'ppl-viewer');
        $person->setPosition('Головний ' . $token);
        $this->em->flush();

        $this->login($viewer);
        $found = $this->search(['q' => $token, 'type' => 'person']);
        self::assertSame(1, $found['total']);
        self::assertSame($person->getId(), $found['hits'][0]['subject']['id']);

        $person->archive();
        $this->em->flush();
        self::assertSame(0, $this->search(['q' => $token, 'type' => 'person'])['total'], 'Архівний — не в пошуку');
    }

    /** @return array<string, mixed> створене повідомлення */
    private function upload(int $taskId, string $name): array
    {
        $file = tempnam(sys_get_temp_dir(), 's4');
        file_put_contents($file, 'вміст');
        $this->client->request('POST', '/api/tasks/' . $taskId . '/messages', ['text' => ''], ['files' => [new UploadedFile($file, $name, 'text/plain', null, true)]]);
        self::assertResponseStatusCodeSame(201);

        return $this->json();
    }

    /** @return array<string, mixed> */
    private function supply(string $item, string $site): array
    {
        $created = $this->send('POST', '/api/supply/requests', ['item' => $item, 'quantity' => '5', 'unit' => 'ton', 'site' => $site]);
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());

        return $created;
    }
}
