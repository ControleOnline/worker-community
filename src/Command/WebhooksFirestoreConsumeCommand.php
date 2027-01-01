<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\FirestoreWebhookConsumer;
use App\Service\WorkerMetrics;
use ControleOnline\Service\WebhookWorker\WorkerEnv;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

#[AsCommand(
    name: 'webhooks:firestore:consume',
    description: 'Processes the webhook events queued in Firestore and deletes only the processed ones.',
)]
final class WebhooksFirestoreConsumeCommand extends Command
{
    /** sysexits EX_TEMPFAIL: the event asked with --id is still in Firestore, the caller must try again. */
    public const TRY_AGAIN = 75;

    public function __construct(
        private readonly FirestoreWebhookConsumer $consumer,
        private readonly ?WorkerMetrics $metrics = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('provider', InputArgument::OPTIONAL, 'Only the queue of this provider (ifood, food99, asaas...)')
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'Only this event of the provider (for a Firestore listener)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count the queued events (up to 500 per queue)')
            ->addOption('seconds', null, InputOption::VALUE_REQUIRED, 'Time budget of a sweep', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $provider = (string) $input->getArgument('provider');
        $id = (string) $input->getOption('id');
        if ($provider !== '' && !in_array($provider, FirestoreWebhookConsumer::providers(), true)) {
            $output->writeln('<error>unknown provider</error>');

            return Command::INVALID;
        }
        if ($id !== '' && $provider === '') {
            $output->writeln('<error>--id needs the provider</error>');

            return Command::INVALID;
        }
        $queues = $provider !== '' ? [$provider] : $this->consumer->queues();
        if ($queues === []) {
            $output->writeln('<error>no queue: set FIRESTORE_PROJECT or FIRESTORE_PROJECT_<PROVIDER></error>');

            return Command::FAILURE;
        }
        if ($input->getOption('dry-run')) {
            foreach ($queues as $queue) {
                $output->writeln(sprintf('%s queued=%d', $queue ?: 'default', $this->consumer->count($queue)));
            }

            return Command::SUCCESS;
        }
        // Same switches as the batch endpoint of the API: nothing runs until the host opts in.
        if (!WorkerEnv::enabled('WEBHOOKS_CONSUME_ENABLED')) {
            $output->writeln('disabled (WEBHOOKS_CONSUME_ENABLED != 1)');

            return $id === '' ? Command::SUCCESS : self::TRY_AGAIN;
        }
        if (WorkerEnv::get('WEBHOOK_REPLAY_TARGET') === '') {
            $output->writeln('<error>WEBHOOK_REPLAY_TARGET is required (public URL of the API, tenants are resolved from it)</error>');

            return Command::FAILURE;
        }

        if ($id !== '') {
            $summary = $this->consumer->one($provider, $id);
            $this->metrics?->addAll('events', $summary);
            $output->writeln(http_build_query($summary, '', ' '));

            return $summary['kept'] + $summary['retry'] + $summary['waiting'] > 0 ? self::TRY_AGAIN : Command::SUCCESS;
        }

        $deadline = microtime(true) + max(1, (int) $input->getOption('seconds'));
        $factory = new LockFactory(new FlockStore());
        $status = Command::SUCCESS;
        foreach ($queues as $queue) {
            $name = $queue ?: 'default';
            $lock = $factory->createLock('webhooks-firestore-consume-' . $name);
            if (!$lock->acquire()) {
                $output->writeln($name . ' another run is in progress');
                continue;
            }
            // One integration that stops (quota, credential) never holds the others.
            try {
                $summary = $this->consumer->drain($queue, (int) max(1, $deadline - microtime(true)));
                $this->metrics?->addAll('events', $summary);
                $output->writeln($name . ' ' . http_build_query($summary, '', ' '));
            } catch (\RuntimeException $exception) {
                $output->writeln(sprintf('<error>%s failed: %s</error>', $name, $exception->getMessage()));
                $status = Command::FAILURE;
            } finally {
                $lock->release();
            }
        }

        return $status;
    }
}
