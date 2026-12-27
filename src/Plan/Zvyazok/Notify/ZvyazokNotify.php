<?php

namespace App\Plan\Zvyazok\Notify;

/**
 * Нове повідомлення «Звʼязку» — перевірити, кому написати в Telegram. Іде у воркер
 * із затримкою (ZvyazokTelegram::DELAY_MS): хто за цей час прочитав — того не турбуємо,
 * а серію повідомлень підряд покриває останнє з них.
 */
final readonly class ZvyazokNotify
{
    public function __construct(public int $messageId)
    {
    }
}
