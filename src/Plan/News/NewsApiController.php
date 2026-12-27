<?php

namespace App\Plan\News;

use App\Entity\TelegramUser;
use JsonException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * «Що нового».
 *
 *     GET    /api/plan/news/current          — що показати мені (item або null)
 *     POST   /api/plan/news/{id}/seen        — закрив
 *     GET    /api/plan/news                  — усі (суперадмін)
 *     POST   /api/plan/news                  — нова чернетка {title, body} (суперадмін)
 *     PATCH  /api/plan/news/{id}             — правка (суперадмін)
 *     POST   /api/plan/news/{id}/publish     — опублікувати (суперадмін)
 *     DELETE /api/plan/news/{id}             — видалити чернетку (суперадмін)
 *
 * Записи — лише JSON-запитом із самого Плану (як у решти API «Плану»).
 */
#[Route('/api/plan/news')]
final class NewsApiController extends AbstractController
{
    public function __construct(private readonly NewsService $news)
    {
    }

    #[Route('/current', name: 'api_plan_news_current', methods: ['GET'])]
    public function current(): JsonResponse
    {
        return $this->run(null, fn (TelegramUser $me) => ['item' => $this->news->current($me)]);
    }

    #[Route('/{id}/seen', name: 'api_plan_news_seen', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function seen(Request $request, int $id): JsonResponse
    {
        return $this->run($request, function (TelegramUser $me) use ($id): array {
            $this->news->seen($me, $id);

            return ['seen' => true];
        });
    }

    #[Route('', name: 'api_plan_news_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return $this->run(null, fn () => ['items' => $this->news->all()], admin: true);
    }

    #[Route('', name: 'api_plan_news_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        return $this->run($request, fn (TelegramUser $me, array $d) => ['id' => $this->news->create($me, (string) ($d['title'] ?? ''), (string) ($d['body'] ?? ''))], admin: true, created: true);
    }

    #[Route('/{id}', name: 'api_plan_news_update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function update(Request $request, int $id): JsonResponse
    {
        return $this->run($request, function (TelegramUser $me, array $d) use ($id): array {
            $this->news->update($id, (string) ($d['title'] ?? ''), (string) ($d['body'] ?? ''));

            return ['id' => $id];
        }, admin: true);
    }

    #[Route('/{id}/publish', name: 'api_plan_news_publish', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function publish(Request $request, int $id): JsonResponse
    {
        return $this->run($request, function () use ($id): array {
            $this->news->publish($id);

            return ['id' => $id];
        }, admin: true);
    }

    #[Route('/{id}', name: 'api_plan_news_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(Request $request, int $id): JsonResponse
    {
        return $this->run($request, function () use ($id): array {
            $this->news->delete($id);

            return ['deleted' => true];
        }, admin: true);
    }

    /** @param callable(TelegramUser, array<string, mixed>): array<string, mixed> $work */
    private function run(?Request $write, callable $work, bool $admin = false, bool $created = false): JsonResponse
    {
        $me = $this->getUser();

        if (! $me instanceof TelegramUser || $me->isArchived() || ! $me->isApproved()) {
            return new JsonResponse(['error' => 'Потрібна авторизація.'], Response::HTTP_UNAUTHORIZED);
        }

        if ($admin && ! $me->isSuperadmin()) {
            return new JsonResponse(['error' => 'Лише для суперадміна.'], Response::HTTP_FORBIDDEN);
        }

        $data = [];

        if ($write !== null) {
            if ($write->getContentTypeFormat() !== 'json' || $write->headers->get('Sec-Fetch-Site', 'same-origin') !== 'same-origin') {
                return new JsonResponse(['error' => 'Очікується JSON-запит із самого Плану.'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
            }

            try {
                $decoded = json_decode($write->getContent() ?: '{}', true, 8, JSON_THROW_ON_ERROR);
                $data = is_array($decoded) ? $decoded : [];
            } catch (JsonException) {
                return new JsonResponse(['error' => 'Некоректний JSON.'], Response::HTTP_BAD_REQUEST);
            }
        }

        try {
            return new JsonResponse($work($me, $data), $created ? Response::HTTP_CREATED : Response::HTTP_OK);
        } catch (NewsException $e) {
            return new JsonResponse(['error' => $e->getMessage()], $e->status());
        }
    }
}
