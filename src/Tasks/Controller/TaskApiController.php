<?php

namespace App\Tasks\Controller;

use App\Entity\TelegramUser;
use App\Plan\Chronicle\PlanChronicle;
use App\Plan\Overview\DirectorOverview;
use App\Plan\Overview\PlanOverview;
use App\Repository\TelegramUserRepository;
use App\Supply\Repository\DepartmentRepository;
use App\Tasks\Entity\Task;
use App\Tasks\Entity\TaskAttachment;
use App\Tasks\Entity\TaskMessage;
use App\Tasks\Enum\TaskStatus;
use App\Tasks\Enum\WorkRole;
use App\Tasks\Exception\TaskException;
use App\Tasks\Repository\TaskAttachmentRepository;
use App\Tasks\Repository\TaskFeedRepository;
use App\Tasks\Repository\TaskLabelRepository;
use App\Tasks\Repository\TaskMessageRepository;
use App\Tasks\Repository\TaskRepository;
use App\Tasks\Service\TaskPolicy;
use App\Tasks\Service\TaskPresenter;
use App\Tasks\Service\TaskService;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** API задач: огляд, дошка, картка, чат. Логіка — у TaskService і TaskPolicy. */
#[Route('/api/tasks')]
class TaskApiController extends TasksController
{
    private const int LIST_LIMIT = 200;

    /** Колонки дошки => скільки задач у першій сторінці. */
    private const array BOARD_COLUMNS = ['chronicle' => 30, 'messages' => 30, 'new' => 60, 'work' => 60, 'done' => 30];

    /** Догортання колонки — по стільки задач. */
    private const int BOARD_PAGE = 50;

    /** Стеля однієї колонки: далі — фільтр або «Пошук» (Олександр 23.11: «весь список»). */
    private const int BOARD_MAX = 500;

    /** «Мої повідомлення»: скільки останніх задач зі своїми коментарями/відмітками розглядати. */
    private const int MESSAGES_IDS = 2000;

    public function __construct(
        private TaskRepository $tasks,
        private TaskMessageRepository $messages,
        private TaskPresenter $presenter,
        private TaskPolicy $policy,
        private TaskService $service,
        private TaskAttachmentRepository $attachments,
        private TaskFeedRepository $feed,
    ) {
    }

    /** Довідники для форм: статуси, мітки, люди, відділи, ролі. */
    #[Route('/meta', name: 'api_tasks_meta', methods: ['GET'])]
    public function meta(TaskLabelRepository $labels, TelegramUserRepository $users, DepartmentRepository $departments): JsonResponse
    {
        $me = $this->me();
        $people = array_values(array_filter(
            $users->findBy([], ['first_name' => 'ASC']),
            static fn (TelegramUser $u) => ! $u->isArchived() && $u->isApproved(),
        ));

        return $this->json([
            'me' => [
                ...$this->presenter->person($me),
                'can' => [
                    'staff' => $me->managesStaff(),
                    'seeAll' => $me->seesAllTasks(),
                    'decide' => $me->getWorkRole()->decides(),
                    'deleteTasks' => $me->deletesTasks(),
                ],
                // «План»: пароль людина ставить сама за посиланням із бота (PasswordSetup) —
                // поля пароля в картці співробітника немає (StaffDirectory теж не прийме).
                'passwordLogin' => false,
            ],
            'statuses' => array_map($this->presenter->status(...), TaskStatus::cases()),
            'labels' => array_map($this->presenter->label(...), $labels->ordered()),
            'people' => array_map($this->presenter->person(...), $people),
            'departments' => array_map(static fn ($d) => [
                'id' => $d->getId(),
                'name' => $d->getName(),
                'people' => array_values(array_map(
                    static fn (TelegramUser $u) => $u->getId(),
                    array_filter($people, static fn (TelegramUser $u) => $u->getDepartment()?->getId() === $d->getId()),
                )),
            ], $departments->findActive()),
            'roles' => array_map(static fn (WorkRole $r) => ['value' => $r->value, 'label' => $r->label()], WorkRole::cases()),
        ]);
    }

    /** «Мій день»: мої відкриті, прострочені, мого відділу, остання активність. */
    #[Route('/dashboard', name: 'api_tasks_dashboard', methods: ['GET'])]
    public function dashboard(PlanOverview $overview, PlanChronicle $chronicle): JsonResponse
    {
        $me = $this->me();

        // Кожна задача — в одному блоці, у порядку важливості: прострочені →
        // мої → відділ → остання активність (раніше одна задача стояла в 3–4 блоках).
        $seen = [];
        $take = static function (array $tasks, int $limit) use (&$seen): array {
            $out = [];

            foreach ($tasks as $task) {
                $id = (int) $task->getId();

                if (isset($seen[$id]) || count($out) >= $limit) {
                    continue;
                }

                $seen[$id] = true;
                $out[] = $task;
            }

            return $out;
        };

        $overdue = $take($this->tasks->search($me, ['overdue' => true], 20, 'due'), 8);
        $mine = $take($this->tasks->search($me, ['member' => $me, 'open' => true], 20, 'due'), 8);
        $department = $me->getDepartment() !== null
            ? $take($this->tasks->search($me, ['department' => $me->getDepartment()->getId(), 'open' => true], 20), 6)
            : [];
        $recent = $take($this->tasks->search($me, [], 16), 6);

        $all = array_merge($overdue, $mine, $department, $recent);
        $ids = array_map(static fn (Task $t) => (int) $t->getId(), $all);
        $unread = $this->tasks->unreadCounts($me, $ids);
        $last = $this->messages->lastComments($ids);
        $files = $this->attachments->statsByTask($ids);
        $item = fn (Task $t) => $this->presenter->listItem($t, $unread, $last, $files);

        // Лічильники — одним агрегатним запитом; «з новим» — те саме число, що біля «Хроніки».
        $stats = $this->tasks->dashboardStats($me);
        $news = $chronicle->counts($me);

        return self::compact($this->json([
            'stats' => [
                'mine' => $stats['mine'],
                'overdue' => $stats['overdue'],
                'open' => $stats['open'],
                'unread' => $news['tasks'],
                'unreadEvents' => $news['events'],
                'byStatus' => $stats['byStatus'],
            ],
            'mine' => array_map($item, $mine),
            'overdue' => array_map($item, $overdue),
            'department' => array_map($item, $department),
            'departmentName' => $me->getDepartment()?->getName(),
            'recent' => array_map($item, $recent),
            'supply' => $overview->supply($me),
            'warehouse' => $overview->warehouse($me),
        ]));
    }

    /**
     * Дошка: Хроніка · Мої повідомлення · Нова заявка · В роботі · Виконана
     * (колонки — за відповіддю клієнта 13.11.2026).
     *
     * Колонка показує перші N задач, решту дошка догортає (column()); totals — скільки
     * всього в кожній колонці. ?n[done]=130 — скільки вже завантажено (автооновлення
     * дошки не скидає догорнуте назад до перших 30), не більше BOARD_MAX.
     */
    #[Route('/board', name: 'api_tasks_board', methods: ['GET'])]
    public function board(Request $request): JsonResponse
    {
        $me = $this->me();
        $filters = self::boardFilters($request);
        $loaded = $request->query->all('n');

        $columns = [];
        $totals = [];

        foreach (self::BOARD_COLUMNS as $col => $default) {
            $limit = min(self::BOARD_MAX, max($default, (int) ($loaded[$col] ?? 0)));
            [$tasks, $totals[$col]] = $this->boardColumn($me, $col, $filters, 0, $limit);
            $columns[$col] = $tasks;
        }

        return self::compact($this->json([...$this->boardItems($me, $columns), 'totals' => $totals]));
    }

    /** Догорнути колонку дошки: ?col=done&offset=30&limit=50 (+ ті самі q і label). */
    #[Route('/board/column', name: 'api_tasks_board_column', methods: ['GET'])]
    public function boardColumnPage(Request $request): JsonResponse
    {
        $me = $this->me();
        $col = (string) $request->query->get('col', '');

        if (! isset(self::BOARD_COLUMNS[$col])) {
            return $this->json(['error' => 'Невідома колонка'], Response::HTTP_BAD_REQUEST);
        }

        $offset = max(0, min(self::BOARD_MAX, $request->query->getInt('offset')));
        // Не далі стелі: за нею дошка просить уточнити фільтр.
        $limit = min(self::BOARD_PAGE, max(1, $request->query->getInt('limit', self::BOARD_PAGE)), self::BOARD_MAX - $offset);
        [$tasks, $total] = $this->boardColumn($me, $col, self::boardFilters($request), $offset, max(1, $limit));

        if ($limit < 1) {
            $tasks = [];
        }

        return self::compact($this->json(['items' => $this->boardItems($me, [$col => $tasks])[$col], 'total' => $total, 'max' => self::BOARD_MAX]));
    }

    /** @return array{q: ?string, label: ?int} */
    private static function boardFilters(Request $request): array
    {
        return [
            'q' => $request->query->get('q') ?: null,
            'label' => $request->query->getInt('label') ?: null,
        ];
    }

    /**
     * Сторінка однієї колонки і скільки в ній усього.
     *
     * @param array{q: ?string, label: ?int} $filters
     *
     * @return array{0: Task[], 1: int}
     */
    private function boardColumn(TelegramUser $me, string $col, array $filters, int $offset, int $limit): array
    {
        [$filters, $order] = match ($col) {
            // «Хроніка» — усі задачі, де я присутній (автор, учасник, через відділ); директор і адмін — усі.
            'chronicle' => [$filters, 'activity'],
            'messages' => [[...$filters, 'ids' => $this->tasks->myMessages($me, self::MESSAGES_IDS)], 'activity'],
            'new' => [[...$filters, 'status' => [TaskStatus::New]], 'activity'],
            'work' => [[...$filters, 'status' => [TaskStatus::InWork, TaskStatus::Approval, TaskStatus::Approved, TaskStatus::Waiting]], 'due'],
            default => [[...$filters, 'status' => [TaskStatus::Done, TaskStatus::Rejected]], 'activity'],
        };

        $tasks = $this->tasks->search($me, $filters, $limit, $order, $offset);
        // Неповна перша сторінка — це і є все; інакше рахуємо окремим COUNT.
        $total = $offset === 0 && count($tasks) < $limit ? count($tasks) : $this->tasks->countMatching($me, $filters);

        return [$tasks, $total];
    }

    /**
     * Картки для колонок: непрочитане, останній коментар, файли — одним заходом на всі.
     *
     * @param array<string, Task[]> $columns
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function boardItems(TelegramUser $me, array $columns): array
    {
        $ids = [];

        foreach ($columns as $tasks) {
            foreach ($tasks as $task) {
                $ids[] = (int) $task->getId();
            }
        }

        $ids = array_values(array_unique($ids));
        $unread = $this->tasks->unreadCounts($me, $ids);
        $last = $this->messages->lastComments($ids);
        $files = $this->attachments->statsByTask($ids);

        // Та сама задача в кількох колонках — одна презентація; кирилиця без \uXXXX
        // (DB-perf #4: відповідь дошки була 0.5–0.6 МБ, удвічі більша через екранування).
        $memo = [];
        $item = function (Task $t) use (&$memo, $unread, $last, $files): array {
            return $memo[(int) $t->getId()] ??= $this->presenter->listItem($t, $unread, $last, $files);
        };

        return array_map(static fn (array $tasks) => array_values(array_map($item, $tasks)), $columns);
    }

    /**
     * Список задач під фільтром — куди ведуть числа «Огляду»: ?f=open|overdue|stale|mine
     * і ?dep=<id відділу>|none. Ті самі правила, що й у лічильниках (TaskRepository),
     * у межах видимості людини.
     */
    #[Route('/list', name: 'api_tasks_list', methods: ['GET'])]
    public function list(Request $request, DepartmentRepository $departments): JsonResponse
    {
        $me = $this->me();
        $f = (string) $request->query->get('f', 'open');
        $filters = match ($f) {
            'overdue' => ['overdue' => true],
            'stale' => ['stale' => DirectorOverview::STALE_DAYS],
            'mine' => ['member' => $me, 'open' => true],
            default => ['open' => true],
        };
        $f = in_array($f, ['overdue', 'stale', 'mine'], true) ? $f : 'open';

        $dep = (string) $request->query->get('dep', '');
        $department = null;

        if ($dep === 'none') {
            $filters['taggedDepartment'] = TaskRepository::DEPARTMENT_NONE;
        } elseif (ctype_digit($dep) && (int) $dep > 0) {
            $department = $departments->find((int) $dep);

            if ($department === null) {
                return $this->error('Такого відділу немає.', Response::HTTP_NOT_FOUND);
            }

            $filters['taggedDepartment'] = (int) $department->getId();
        } else {
            $dep = '';
        }

        $tasks = $this->tasks->search($me, $filters, self::LIST_LIMIT, $f === 'stale' ? 'stale' : 'due');
        $ids = array_map(static fn (Task $t) => (int) $t->getId(), $tasks);
        $unread = $this->tasks->unreadCounts($me, $ids);
        $last = $this->messages->lastComments($ids);
        $files = $this->attachments->statsByTask($ids);

        return self::compact($this->json([
            'items' => array_map(fn (Task $t) => $this->presenter->listItem($t, $unread, $last, $files), $tasks),
            'total' => count($tasks) < self::LIST_LIMIT ? count($tasks) : $this->tasks->countMatching($me, $filters),
            'limit' => self::LIST_LIMIT,
            'filter' => [
                'f' => $f,
                'dep' => $dep,
                'departmentName' => $dep === 'none' ? 'Без відділу' : $department?->getName(),
                'staleDays' => DirectorOverview::STALE_DAYS,
                'all' => $me->seesAllTasks(),
            ],
        ]));
    }

    /** JSON без екранування кирилиці — у 2–3 рази менше байтів для українського тексту. */
    private static function compact(JsonResponse $response): JsonResponse
    {
        return $response->setEncodingOptions($response->getEncodingOptions() | JSON_UNESCAPED_UNICODE);
    }

    #[Route('', name: 'api_tasks_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $me = $this->me();

        try {
            $task = $this->service->create($me, $this->payload($request));
        } catch (TaskException $e) {
            return $this->error($e);
        }

        return $this->json($this->detail($task, $me), Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'api_tasks_view', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function view(Task $task, Request $request): JsonResponse
    {
        $me = $this->guard($task);
        // seen=0 — екран відкритий, але людини за ним немає (автооновлення, фонове опитування):
        // нічого не позначаємо прочитаним, лише кажемо, докуди прочитано. Без параметра — як раніше.
        $readUpTo = self::seen($request) ? $this->service->markRead($task, $me) : $this->service->readMark($task, $me);

        return $this->json($this->presenter->detail($task, $me, $this->messages->forTask($task), $readUpTo));
    }

    #[Route('/{id}', name: 'api_tasks_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(Task $task, Request $request): JsonResponse
    {
        $me = $this->guard($task);

        try {
            $this->service->update($task, $me, $this->payload($request));
        } catch (TaskException $e) {
            return $this->error($e);
        }

        return $this->json($this->detail($task, $me));
    }

    #[Route('/{id}/status', name: 'api_tasks_status', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function status(Task $task, Request $request): JsonResponse
    {
        $me = $this->guard($task);
        $payload = $this->payload($request);
        $to = TaskStatus::tryFrom((string) ($payload['to'] ?? ''));

        if ($to === null) {
            return $this->error('Невідомий статус.');
        }

        try {
            $this->service->changeStatus($task, $me, $to, isset($payload['comment']) ? (string) $payload['comment'] : null);
        } catch (TaskException $e) {
            return $this->error($e);
        }

        return $this->json($this->detail($task, $me));
    }

    /** У кошик (право tasks.delete, лише видима задача). 30 днів — відновлення. */
    #[Route('/{id}', name: 'api_tasks_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(Task $task): JsonResponse
    {
        $me = $this->me();

        if (! $task->isDeleted() && ! $this->policy->canView($me, $task)) {
            throw $this->createAccessDeniedException('Ви не учасник цієї задачі.');
        }

        try {
            $this->service->delete($task, $me);
        } catch (TaskException $e) {
            return $this->error($e);
        }

        return self::compact($this->json($this->presenter->trashItem($task)));
    }

    #[Route('/{id}/restore', name: 'api_tasks_restore', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function restore(Task $task): JsonResponse
    {
        $me = $this->me();

        try {
            $this->service->restore($task, $me);
        } catch (TaskException $e) {
            return $this->error($e);
        }

        return $this->json($this->detail($task, $me));
    }

    /** Кошик задач: видалені за останні 30 днів, які людина бачила б; лише з правом tasks.delete. */
    #[Route('/trash', name: 'api_tasks_trash', methods: ['GET'])]
    public function trash(): JsonResponse
    {
        $me = $this->me();

        if (! $me->deletesTasks()) {
            throw $this->createAccessDeniedException('Кошик задач — для тих, хто може видаляти задачі.');
        }

        return self::compact($this->json([
            'items' => array_map($this->presenter->trashItem(...), $this->tasks->trash($me)),
            'days' => Task::TRASH_DAYS,
        ]));
    }

    /** Людина справді біля екрана (фронт шле seen=0, коли ні). Без параметра — так, як для старих клієнтів. */
    private static function seen(Request $request): bool
    {
        return $request->query->get('seen') !== '0';
    }

    /** Нові повідомлення після after — чат опитує раз на кілька секунд. */
    #[Route('/{id}/messages', name: 'api_tasks_messages', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function messages(Task $task, Request $request): JsonResponse
    {
        $me = $this->guard($task);
        // «now» — ДО вибірок і з запасом у секунду (стовпці TIMESTAMP(0)): зміна,
        // що встигла між запитами, прийде наступного разу, а не загубиться.
        $now = Task::now()->modify('-1 second');
        $after = max(0, $request->query->getInt('after'));
        $messages = $this->messages->forTask($task, $after);

        // Вкладення, чиє превʼю ще готується, — щоб чат замінив заглушку на мініатюру.
        $pending = array_filter(array_map('intval', (array) $request->query->all('pending')));
        $updated = [];

        foreach ($pending as $id) {
            $attachment = $this->em->find(TaskAttachment::class, $id);

            if ($attachment !== null && $attachment->getTask()->getId() === $task->getId()) {
                $updated[] = $this->presenter->attachment($attachment);
            }
        }

        if ($messages !== [] && self::seen($request)) {
            // Прочитане — лише те, що віддаємо, а не те, що могло зʼявитись після вибірки.
            $this->service->markRead($task, $me, max(array_map(static fn (TaskMessage $m) => (int) $m->getId(), $messages)));
        }

        // Правки, видалення й закріплення вже показаних повідомлень — з моменту
        // попереднього опитування (сервер віддає свій «now», клієнт повертає його).
        $changed = [];
        $since = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, (string) $request->query->get('changedSince'));

        if ($since !== false && $after > 0) {
            $changed = $this->messages->changedSince($task, $since->setTimezone(new DateTimeZone('Europe/Kyiv')), $after);
        }

        $all = [...$messages, ...$changed];
        $starred = $this->feed->starredOf($me, array_map(static fn (TaskMessage $m) => (int) $m->getId(), $all));

        return $this->json([
            'messages' => array_map(fn (TaskMessage $m) => $this->presenter->message($m, $me, $starred), $messages),
            'changed' => array_map(fn (TaskMessage $m) => $this->presenter->message($m, $me, $starred), $changed),
            'attachments' => $updated,
            'status' => $task->getStatus()->value,
            'reads' => $this->feed->reads($task),
            'now' => $now->format(DateTimeInterface::ATOM),
        ]);
    }

    #[Route('/{id}/messages', name: 'api_tasks_post', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function post(Task $task, Request $request): JsonResponse
    {
        $me = $this->guard($task);

        /** @var UploadedFile[] $files */
        $files = array_values(array_filter(
            (array) ($request->files->all()['files'] ?? []),
            static fn ($f) => $f instanceof UploadedFile,
        ));

        $payload = $this->payload($request);

        try {
            $message = $this->service->post(
                $task,
                $me,
                (string) ($payload['text'] ?? ''),
                $files,
                array_map('intval', (array) ($payload['mentions'] ?? [])),
                isset($payload['replyTo']) ? (int) $payload['replyTo'] : null,
            );
        } catch (TaskException $e) {
            return $this->error($e);
        }

        return $this->json($this->presenter->message($message, $me), Response::HTTP_CREATED);
    }

    #[Route('/{id}/messages/{messageId}', name: 'api_tasks_message_delete', methods: ['DELETE'], requirements: ['id' => '\d+', 'messageId' => '\d+'])]
    public function deleteMessage(Task $task, int $messageId): JsonResponse
    {
        $me = $this->guard($task);
        $message = $this->messages->find($messageId);

        if ($message === null || $message->getTask()->getId() !== $task->getId()) {
            return $this->error('Повідомлення не знайдено.', Response::HTTP_NOT_FOUND);
        }

        try {
            $this->service->deleteMessage($message, $me);
        } catch (TaskException $e) {
            return $this->error($e);
        }

        return $this->json($this->presenter->message($message, $me));
    }

    private function guard(Task $task): TelegramUser
    {
        $me = $this->me();

        if (! $this->policy->canView($me, $task)) {
            throw $this->createAccessDeniedException('Ви не учасник цієї задачі.');
        }

        return $me;
    }

    /** @return array<string, mixed> */
    private function detail(Task $task, TelegramUser $me): array
    {
        return $this->presenter->detail($task, $me, $this->messages->forTask($task));
    }
}
