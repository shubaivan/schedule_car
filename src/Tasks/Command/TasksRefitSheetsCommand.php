<?php

namespace App\Tasks\Command;

use App\Tasks\Entity\TaskAttachment;
use App\Tasks\Service\PreviewGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Разово після деплою 26.11: превʼю старих Excel-таблиць — заново «по ширині на сторінку»
 * (SheetFit), щоб широкі таблиці не різались на кілька сторінок. По одному файлу, від deploy:
 *
 *     php8.5 bin/console tasks:previews:refit-sheets --dry-run
 *     nohup nice php8.5 bin/console tasks:previews:refit-sheets >> /var/log/plan-cron.log 2>&1 &
 *
 * --from-id — продовжити з місця, де зупинились.
 */
#[AsCommand(name: 'tasks:previews:refit-sheets', description: 'Перегенерувати превʼю Excel-таблиць «по ширині на сторінку»')]
class TasksRefitSheetsCommand extends Command
{
    public function __construct(private EntityManagerInterface $em, private PreviewGenerator $generator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Лише показати, скільки файлів');
        $this->addOption('from-id', null, InputOption::VALUE_REQUIRED, 'Почати з цього id вкладення', '0');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Скільки файлів за запуск (0 — усі)', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ids = array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            "SELECT id FROM task_attachment
              WHERE kind = :office AND preview_state IN ('ready', 'failed') AND id >= :from
                AND (original_name ILIKE '%.xlsx' OR original_name ILIKE '%.xls' OR original_name ILIKE '%.ods')
              ORDER BY id",
            ['office' => TaskAttachment::KIND_OFFICE, 'from' => (int) $input->getOption('from-id')],
        ));
        $limit = (int) $input->getOption('limit');

        if ($limit > 0) {
            $ids = array_slice($ids, 0, $limit);
        }

        $output->writeln(sprintf('Таблиць: %d', count($ids)));

        if ($input->getOption('dry-run')) {
            return Command::SUCCESS;
        }

        $done = 0;

        foreach ($ids as $id) {
            $attachment = $this->em->find(TaskAttachment::class, $id);

            if ($attachment === null) {
                continue;
            }

            $before = $attachment->getPages();

            // Конвертер зайнятий (крон або нове завантаження) — чекаємо до 4 хв.
            for ($try = 0; ! $this->generator->refitSheet($attachment); ++$try) {
                if ($try >= 120) {
                    $output->writeln(sprintf('#%d зайнято, зупинка — продовжити: --from-id=%d', $id, $id));

                    return Command::FAILURE;
                }
                sleep(2);
            }

            $this->em->flush();
            $this->em->clear();
            ++$done;
            $output->writeln(sprintf('#%d %s → %s сторінок (було %s)', $id, $attachment->getPreviewState(), $attachment->getPages() ?? '—', $before ?? '—'));
        }

        $output->writeln(sprintf('Готово: %d', $done));

        return Command::SUCCESS;
    }
}
