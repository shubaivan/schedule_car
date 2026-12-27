<?php

namespace App\Tasks\Controller;

use App\Tasks\Entity\TaskAttachment;
use App\Tasks\Service\AttachmentStorage;
use App\Tasks\Service\PreviewGenerator;
use App\Tasks\Service\TaskPolicy;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Віддача файлів і превʼю. Файли поза public/, тож кожен запит проходить
 * перевірку: людина бачить задачу — бачить і її файли.
 */
#[Route('/api/tasks/files/{id}', requirements: ['id' => '\d+'])]
class TaskFileController extends TasksController
{
    /** Типи, які безпечно показати в браузері «як є». HTML/SVG — лише скачуванням. */
    private const array INLINE_SAFE = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'text/plain'];

    public function __construct(
        private AttachmentStorage $storage,
        private PreviewGenerator $previews,
        private TaskPolicy $policy,
    ) {
    }

    #[Route('/thumb', name: 'api_tasks_file_thumb', methods: ['GET'])]
    public function thumb(TaskAttachment $attachment): Response
    {
        return $this->image($this->allowed($attachment), $this->storage->thumb($attachment));
    }

    #[Route('/view', name: 'api_tasks_file_view', methods: ['GET'])]
    public function view(TaskAttachment $attachment): Response
    {
        return $this->image($this->allowed($attachment), $this->storage->view($attachment));
    }

    #[Route('/page/{page}', name: 'api_tasks_file_page', methods: ['GET'], requirements: ['page' => '\d+'])]
    // Та сама сторінка з версією превʼю в адресі (офісні файли, див. TaskPresenter::attachment).
    #[Route('/r{rev}/page/{page}', name: 'api_tasks_file_page_rev', methods: ['GET'], requirements: ['rev' => '[0-9a-f]{8}', 'page' => '\d+'])]
    public function page(TaskAttachment $attachment, int $page, Request $request): Response
    {
        $hd = $request->query->getBoolean('hd');
        $path = $this->previews->page($this->allowed($attachment), $page, $hd);

        if ($path === null) {
            throw $this->createNotFoundException();
        }

        // Ще малюється у фоні — не тримаємо процес сайту: переглядач спробує за кілька секунд.
        if ($path === false) {
            $response = new Response('', Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '3', 'X-Plan-Rendering' => '1']);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }

        $response = $this->image($attachment, $path);

        // Просили велику, а віддаємо звичайну (велика ще готується) — не кешувати під адресою великої.
        if ($hd && $path !== $this->storage->page($attachment, $page, true)) {
            $response->headers->set('Cache-Control', 'no-store');
            $response->headers->set('X-Plan-Rendering', '1');
            $response->setEtag(null);
        }

        return $response;
    }

    /** PDF для друку: сам PDF або офісний документ, уже перетворений на PDF для превʼю. */
    #[Route('/print', name: 'api_tasks_file_print', methods: ['GET'])]
    public function print(TaskAttachment $attachment): Response
    {
        $this->allowed($attachment);
        $path = $attachment->isPaged() ? $this->storage->pdf($attachment) : '';

        if ($path === '' || ! is_file($path)) {
            throw $this->createNotFoundException();
        }

        $response = new BinaryFileResponse($path, 200, ['Content-Type' => 'application/pdf']);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $name = pathinfo($attachment->getOriginalName(), PATHINFO_FILENAME) . '.pdf';
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $name, 'file-' . $attachment->getId() . '.pdf');
        $response->setPrivate();

        return $response;
    }

    #[Route('/inline', name: 'api_tasks_file_inline', methods: ['GET'])]
    public function inline(TaskAttachment $attachment): Response
    {
        $this->allowed($attachment);
        $safe = in_array($attachment->getMime(), self::INLINE_SAFE, true);

        return $this->send($attachment, $safe ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT);
    }

    #[Route('/download', name: 'api_tasks_file_download', methods: ['GET'])]
    public function download(TaskAttachment $attachment): Response
    {
        return $this->send($this->allowed($attachment), ResponseHeaderBag::DISPOSITION_ATTACHMENT);
    }

    private function allowed(TaskAttachment $attachment): TaskAttachment
    {
        $me = $this->me();

        if ($attachment->getMessage()->getDeletedAt() !== null || ! $this->policy->canView($me, $attachment->getTask())) {
            throw $this->createNotFoundException();
        }

        return $attachment;
    }

    private function image(TaskAttachment $attachment, string $path): Response
    {
        if (! is_file($path)) {
            throw $this->createNotFoundException();
        }

        $response = new BinaryFileResponse($path, 200, ['Content-Type' => 'image/jpeg']);
        // Превʼю не змінюються — браузер тримає їх у кеші, чат не блимає.
        $response->setPrivate();
        $response->setMaxAge(86400 * 30);
        $response->setEtag($attachment->getSha256() . '-' . basename($path));

        return $response;
    }

    private function send(TaskAttachment $attachment, string $disposition): Response
    {
        $path = $this->storage->original($attachment);

        if (! is_file($path)) {
            throw $this->createNotFoundException();
        }

        $response = new BinaryFileResponse($path, 200, ['Content-Type' => $attachment->getMime()]);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setContentDisposition($disposition, $attachment->getOriginalName(), 'file-' . $attachment->getId() . '.' . (AttachmentStorage::extension($attachment->getOriginalName()) ?: 'bin'));
        $response->setPrivate();

        return $response;
    }
}
