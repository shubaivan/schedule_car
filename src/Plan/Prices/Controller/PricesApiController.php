<?php

namespace App\Plan\Prices\Controller;

use App\Entity\TelegramUser;
use App\Plan\Prices\Entity\PriceSnapshot;
use App\Plan\Prices\Enum\SourceKind;
use App\Plan\Prices\Repository\PriceSnapshotRepository;
use App\Plan\Prices\Repository\PriceSourceRepository;
use App\Plan\Prices\Service\MatchDecisions;
use App\Plan\Prices\Service\PriceComparison;
use App\Plan\Prices\Service\PriceImportException;
use App\Plan\Prices\Service\PriceListImporter;
use App\Plan\Prices\Service\PricesCsv;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Ціни конкурентів» (/api/plan/prices): директор, економіст і суперадмін (PLAN_PRICES_VIEW —
 * право ролі на «Ролі й доступ», особистий прапорець `plan:prices:access` або суперадмін).
 * Записи без X-Requested-With не приймаються (як склад і контрагенти — замість CSRF).
 */
#[Route('/api/plan/prices')]
#[IsGranted('PLAN_PRICES_VIEW')]
final class PricesApiController extends AbstractController
{
    private const int MAX_UPLOAD_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly PriceComparison $comparison,
        private readonly PriceSourceRepository $sources,
    ) {
    }

    #[Route('', name: 'api_plan_prices', methods: ['GET'])]
    public function table(): JsonResponse
    {
        return $this->json($this->comparison->build());
    }

    #[Route('/snapshots', name: 'api_plan_prices_snapshots', methods: ['GET'])]
    public function snapshots(PriceSnapshotRepository $snapshots): JsonResponse
    {
        return $this->json(['items' => array_map(static fn (PriceSnapshot $s) => [
            'id' => $s->getId(),
            'source' => $s->getSource()->getTitle(),
            'at' => $s->getStartedAt()->format(DATE_ATOM),
            'status' => $s->getStatus()->value,
            'statusLabel' => $s->getStatus()->label(),
            'items' => $s->getItemsCount(),
            'fileName' => $s->getFileName(),
            'note' => $s->getNote(),
            'by' => $s->getCreatedBy()?->displayName(),
        ], $snapshots->recent())]);
    }

    #[Route('/import', name: 'api_plan_prices_import', methods: ['POST'])]
    public function import(Request $request, PriceListImporter $importer): JsonResponse
    {
        $this->assertPlanRequest($request);
        $source = $this->sources->byCode((string) $request->request->get('source'));
        $file = $request->files->get('file');

        if ($source === null || $source->getKind() !== SourceKind::Import) {
            return $this->json(['error' => 'Файлом завантажується лише прайс джерела, яке не збирається з сайту.'], Response::HTTP_BAD_REQUEST);
        }

        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            return $this->json(['error' => 'Файл не дійшов — спробуйте ще раз.'], Response::HTTP_BAD_REQUEST);
        }

        if ((int) $file->getSize() > self::MAX_UPLOAD_BYTES) {
            return $this->json(['error' => 'Файл більший за 10 МБ.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $snapshot = $importer->import($source, $file->getPathname(), $file->getClientOriginalName(), $this->me());
        } catch (PriceImportException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['snapshot' => $snapshot->getId(), 'items' => $snapshot->getItemsCount()], Response::HTTP_CREATED);
    }

    #[Route('/decisions', name: 'api_plan_prices_decide', methods: ['POST'])]
    public function decide(Request $request, MatchDecisions $decisions): JsonResponse
    {
        $this->assertPlanRequest($request);
        $body = $request->getPayload();
        $source = $this->sources->byCode($body->getString('source'));
        $verdict = $body->getString('verdict');

        if ($source === null || ! in_array($verdict, [MatchDecisions::CONFIRM, MatchDecisions::REJECT, MatchDecisions::RESET], true)) {
            return $this->json(['error' => 'Невідоме джерело або рішення.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $decisions->decide($source, $body->getString('key'), $verdict, $body->getString('name'), $this->me());
        } catch (PriceImportException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['ok' => true]);
    }

    /** ?view=compare|missing і ті самі фільтри, що на сторінці (group, category, source). */
    #[Route('/export', name: 'api_plan_prices_export', methods: ['GET'])]
    public function export(Request $request, PricesCsv $csv): Response
    {
        $data = $this->comparison->build();
        $group = $request->query->getString('group');
        $category = $request->query->getString('category');
        $sourceCode = $request->query->getString('source');
        $missing = $request->query->getString('view') === 'missing';

        if ($missing) {
            $content = $csv->missing(array_values(array_filter($data['missing'], static fn (array $m) => ($category === '' || $m['category'] === $category) && ($sourceCode === '' || $m['source'] === $sourceCode))));
        } else {
            $content = $csv->comparison(array_values(array_filter($data['rows'], static fn (array $r) => $group === '' || $r['group'] === $group)), $data['sources']);
        }

        $name = sprintf('%s-%s.csv', $missing ? 'nemaie-v-nas' : 'tsiny-konkurentiv', date('Y-m-d'));
        $response = new Response($content, Response::HTTP_OK, ['Content-Type' => 'text/csv; charset=UTF-8']);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $name));

        return $response;
    }

    private function assertPlanRequest(Request $request): void
    {
        if ($request->headers->get('X-Requested-With') !== 'XMLHttpRequest') {
            throw new AccessDeniedHttpException('Запит не з «Плану».');
        }
    }

    private function me(): TelegramUser
    {
        $user = $this->getUser();

        if (! $user instanceof TelegramUser) {
            throw new AccessDeniedHttpException();
        }

        return $user;
    }
}
