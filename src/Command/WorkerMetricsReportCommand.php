<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\WorkerMetricsReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'worker:metrics:report',
    description: 'Markdown consumption report (CPU, memory, time, executions, events, traffic) from WORKER_METRICS_LOG.',
)]
final class WorkerMetricsReportCommand extends Command
{
    public function __construct(
        private readonly WorkerMetricsReport $report,
        #[Autowire('%env(default::WORKER_METRICS_LOG)%')]
        private readonly ?string $logPath = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('log', null, InputOption::VALUE_REQUIRED, 'Metrics file (default: WORKER_METRICS_LOG)')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Only executions after this date (e.g. "-7 days")');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = (string) ($input->getOption('log') ?: $this->logPath);
        if ($path === '' || !is_readable($path)) {
            $output->writeln('<error>metrics file not found: set WORKER_METRICS_LOG or --log</error>');

            return Command::FAILURE;
        }
        $since = null;
        if ($input->getOption('since')) {
            try {
                $since = new \DateTimeImmutable((string) $input->getOption('since'));
            } catch (\Exception) {
                $output->writeln('<error>invalid --since</error>');

                return Command::INVALID;
            }
        }
        $output->write($this->report->render(new \SplFileObject($path), $since), false, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
