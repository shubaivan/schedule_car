<?php

namespace App\Plan\Zvyazok\Notify;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ZvyazokNotifyHandler
{
    public function __construct(private ZvyazokTelegram $telegram)
    {
    }

    public function __invoke(ZvyazokNotify $message): void
    {
        $this->telegram->notify($message->messageId);
    }
}
