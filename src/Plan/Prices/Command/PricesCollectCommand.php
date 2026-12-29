<?php

namespace App\Plan\Prices\Command;

use App\Plan\Prices\Enum\SnapshotStatus;
use App\Plan\Prices\Repository\PriceSourceRepository;
use App\Plan\Prices\Service\KovalskaCrawler;
use App\Plan\Prices\Service\PriceCollector;
use App\Plan\Prices\Service\PricesCollectException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Зібрати публічні ціни конкурента з його сайту в новий знімок (крон — щопонеділка).
 * Ukfreewell тут немає: сайт закритий від автоматичного читання, їхній прайс — лише файлом.
 *
 *     php bin/console plan:prices:collect --dry-run --category=jumpers-bar
 *     php bin/console plan:prices:collect
 */
#[AsCommand(name: 'plan:prices:collect', description: 'Зібрати ціни конкурента з його сайту (зараз — Ковальська)')]
final class PricesCollectCommand extends Command
{
    public function __construct(
        private readonly PriceSourceRepository $sources,
        private readonly PriceCollector $collector,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Код джерела', 'kovalska')
            ->addOption('category', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Лише ці категорії: ' . implode(', ', array_keys(KovalskaCrawler::CATEGORIES)))
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Зібрати й показати, нічого не записувати');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $source = $this->sources->byCode((string) $input->getOption('source'));

        if ($source === null || ! $this->collector->supports($source)) {
            $io->error('Це джерело не збирається з сайту.');

            return Command::INVALID;
        }

        /** @var list<string> $categories */
        $categories = $input->getOption('category');
        $categories = $categories === [] ? null : $categories;

        if ($input->getOption('dry-run')) {
            try {
                $result = $this->collector->preview($source, $categories);
            } catch (PricesCollectException $e) {
                $io->error($e->getMessage());

                return Command::FAILURE;
            }

            $io->table(['Категорія', 'Назва', 'Ціна', 'Од.'], array_map(
                static fn ($o) => [$o->category, $o->name, number_format($o->price, 2, '.', ' '), $o->unit],
                array_slice($result['offers'], 0, 30),
            ));
            array_map($io->warning(...), $result['warnings']);
            $io->success(sprintf('[dry-run] %s: %d позицій, нічого не записано.', $source->getTitle(), count($result['offers'])));

            return Command::SUCCESS;
        }

        $snapshot = $this->collector->collect($source, $categories);

        if ($snapshot->getNote() !== null) {
            $io->warning($snapshot->getNote());
        }

        $io->writeln(sprintf('%s %s: знімок #%d, %s, %d позицій.', date('Y-m-d H:i'), $source->getTitle(), (int) $snapshot->getId(), $snapshot->getStatus()->label(), $snapshot->getItemsCount()));

        return $snapshot->getStatus() === SnapshotStatus::Ok ? Command::SUCCESS : Command::FAILURE;
    }
}
