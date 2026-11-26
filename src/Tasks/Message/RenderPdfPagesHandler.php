<?php

namespace App\Tasks\Message;

use App\Tasks\Entity\TaskAttachment;
use App\Tasks\Service\PreviewGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RenderPdfPagesHandler
{
    public function __construct(private EntityManagerInterface $em, private PreviewGenerator $previews)
    {
    }

    public function __invoke(RenderPdfPages $message): void
    {
        $attachment = $this->em->find(TaskAttachment::class, $message->attachmentId);

        if ($attachment === null || ! $attachment->isPaged()) {
            return;
        }

        $message->hdPage !== null
            ? $this->previews->renderHdInBackground($attachment, $message->hdPage)
            : $this->previews->renderPagesInBackground($attachment, $message->fromPage);
    }
}
