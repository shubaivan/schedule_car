<?php

namespace App\Plan\Prices\Service;

use App\Entity\TelegramUser;
use App\Plan\Prices\Entity\PriceMatchDecision;
use App\Plan\Prices\Entity\PriceSource;
use Doctrine\ORM\EntityManagerInterface;

/** Економіст підтверджує неточний збіг, відхиляє його («не порівнювати») або скасовує рішення. */
final readonly class MatchDecisions
{
    public const string CONFIRM = 'confirm';
    public const string REJECT = 'reject';
    public const string RESET = 'reset';

    public function __construct(
        private EntityManagerInterface $em,
        private OurPriceList $ours,
    ) {
    }

    public function decide(PriceSource $source, string $ourKey, string $verdict, ?string $competitorName, TelegramUser $by): void
    {
        if (! in_array($ourKey, array_map(static fn (OurPrice $o) => $o->key(), $this->ours->all()), true)) {
            throw new PriceImportException('Такої позиції в нашому прайсі вже немає — оновіть сторінку.');
        }

        $repository = $this->em->getRepository(PriceMatchDecision::class);
        $decision = $repository->findOneBy(['source' => $source, 'ourKey' => $ourKey]);

        if ($verdict === self::RESET) {
            if ($decision !== null) {
                $this->em->remove($decision);
                $this->em->flush();
            }

            return;
        }

        $name = $verdict === self::CONFIRM ? trim((string) $competitorName) : null;

        if ($verdict === self::CONFIRM && $name === '') {
            throw new PriceImportException('Не вказано, яку позицію конкурента підтверджено.');
        }

        if ($decision === null) {
            $this->em->persist(new PriceMatchDecision($source, $ourKey, $name, $by));
        } else {
            $decision->change($name, $by);
        }

        $this->em->flush();
    }
}
