<?php

namespace App\Tasks\Message;

/**
 * Домалювати сторінки PDF у фоні (воркер `messenger:consume … async`), а не в запиті php-fpm:
 * великий альбом на 90 сторінок більше не займає всі процеси сайту (26.11.2026).
 * $hdPage — одна велика сторінка для збільшення; null — звичайні сторінки файлу, починаючи з $fromPage.
 */
final readonly class RenderPdfPages
{
    public function __construct(public int $attachmentId, public ?int $hdPage = null, public int $fromPage = 1)
    {
    }
}
