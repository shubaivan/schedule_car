<?php

namespace App\Plan\Prices\Command;

use App\Entity\TelegramUser;
use App\Plan\Access\PlanAccess;
use App\Plan\Access\PlanCapability;
use App\Repository\TelegramUserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * «Ціни конкурентів» особисто людині (економіст), не всій її ролі. Директорові — роллю
 * («Ролі й доступ», клітинку змінює лише суперадмін).
 *
 *     php bin/console plan:prices:access --list
 *     php bin/console plan:prices:access 144 --grant [--dry-run]     # id картки
 *     php bin/console plan:prices:access 0671112233 --revoke         # або телефон
 */
#[AsCommand(name: 'plan:prices:access', description: 'Видати або зняти людині доступ до «Цін конкурентів»')]
final class PricesAccessCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TelegramUserRepository $users,
        private readonly PlanAccess $access,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('who', InputArgument::OPTIONAL, 'id картки або телефон')
            ->addOption('grant', null, InputOption::VALUE_NONE, 'Видати доступ')
            ->addOption('revoke', null, InputOption::VALUE_NONE, 'Зняти особистий доступ')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Хто бачить «Ціни конкурентів» зараз')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Показати, що змінилось би, і нічого не записати');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('list')) {
            $rows = [];

            foreach ($this->users->findBy([], ['id' => 'ASC']) as $u) {
                if ($this->access->can($u, PlanCapability::PricesView)) {
                    $rows[] = [(string) $u->getId(), $u->displayName(), (string) $u->getPhoneNumber(), match (true) {
                        $u->isSuperadmin() => 'суперадмін',
                        $u->hasPlanPricesAccess() => 'особисто',
                        default => 'роль: ' . $u->getWorkRole()->label(),
                    }];
                }
            }

            $rows === [] ? $io->note('Ні в кого.') : $io->table(['id', 'Імʼя', 'Телефон', 'Чому'], $rows);

            return Command::SUCCESS;
        }

        $grant = (bool) $input->getOption('grant');

        if ($grant === (bool) $input->getOption('revoke')) {
            $io->error('Вкажіть рівно одне: --grant або --revoke (або --list).');

            return Command::INVALID;
        }

        $user = $this->find(trim((string) $input->getArgument('who')));

        if ($user === null) {
            $io->error('Людину не знайдено: вкажіть id картки або телефон (≥ 9 цифр, має впізнати рівно одну живу картку).');

            return Command::FAILURE;
        }

        $who = sprintf('%s (id %d, %s)', $user->displayName(), (int) $user->getId(), (string) ($user->getPhoneNumber() ?? '—'));

        if ($grant && ($user->isArchived() || ! $user->isApproved())) {
            $io->error($who . ' — у кошику або без підтвердженого доступу.');

            return Command::FAILURE;
        }

        if ($user->hasPlanPricesAccess() === $grant) {
            $io->note($who . ': уже ' . ($grant ? 'має' : 'не має') . ' особистого доступу — нічого не змінено.');

            return Command::SUCCESS;
        }

        if ($input->getOption('dry-run')) {
            $io->success(sprintf('[dry-run] %s: доступ було б %s.', $who, $grant ? 'видано' : 'знято'));

            return Command::SUCCESS;
        }

        $user->setPlanPricesAccess($grant);
        $this->em->flush();

        $io->success(sprintf('%s: доступ до «Цін конкурентів» %s.', $who, $grant ? 'видано' : 'знято'));

        if (! $grant && $this->access->can($user, PlanCapability::PricesView)) {
            $io->note($user->isSuperadmin() ? 'Людина й далі бачить розділ — вона суперадмін.' : 'Людина й далі бачить розділ — через свою роль («Ролі й доступ»).');
        }

        return Command::SUCCESS;
    }

    private function find(string $who): ?TelegramUser
    {
        if (ctype_digit($who) && strlen($who) < 9) {
            return $this->users->find((int) $who);
        }

        $digits = preg_replace('/\D+/', '', $who) ?? '';

        return strlen($digits) < 9 ? null : $this->users->findSingleLiveByPhoneTail(substr($digits, -9));
    }
}
