<?php declare(strict_types=1);

/*
 * This file is part of Packagist.
 *
 * (c) Jordi Boggiano <j.boggiano@seld.be>
 *     Nils Adermann <naderman@naderman.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Command;

use App\Entity\User;
use App\Service\Scheduler;
use App\Util\DoctrineTrait;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'packagist:migrate-github-hooks', description: 'Schedules a hook update for every user with a GitHub token, so existing hooks subscribe to the current set of events')]
class MigrateGitHubHooksCommand extends Command
{
    use DoctrineTrait;

    public function __construct(
        private ManagerRegistry $doctrine,
        private Scheduler $scheduler,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('interval', null, InputOption::VALUE_REQUIRED, 'Seconds between two users\' jobs, to spread the load on the workers', '1');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $interval = max(0, (int) $input->getOption('interval'));

        /** @var list<int> $userIds */
        $userIds = $this->getEM()->createQuery(
            'SELECT DISTINCT u.id FROM '.User::class.' u JOIN u.packages p WHERE u.githubToken IS NOT NULL AND p.repository LIKE :github ORDER BY u.id'
        )
            ->setParameter('github', 'https://github.com/%')
            ->getSingleColumnResult();

        $start = new \DateTimeImmutable();
        foreach ($userIds as $index => $userId) {
            $this->scheduler->scheduleGitHubHookMigration((int) $userId, $index > 0 && $interval > 0 ? $start->modify('+'.($index * $interval).' seconds') : null);
            $this->getEM()->clear();
        }

        $output->writeln('Scheduled hook updates for '.\count($userIds).' users');

        return Command::SUCCESS;
    }
}
