<?php

namespace App\Service;

use Closure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Робота після відповіді (kernel.terminate): людина не чекає на Telegram чи пошук.
 * Замість слухачів, що додаються під час запиту (Symfony 8.2 це забороняє).
 */
final class AfterResponse implements ResetInterface
{
    /** @var list<Closure(): void> */
    private array $queue = [];

    /** @param Closure(): void $job */
    public function defer(Closure $job): void
    {
        $this->queue[] = $job;
    }

    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function onTerminate(TerminateEvent $event): void
    {
        $queue = $this->queue;
        $this->queue = [];

        foreach ($queue as $job) {
            $job();
        }
    }

    public function reset(): void
    {
        $this->queue = [];
    }
}
