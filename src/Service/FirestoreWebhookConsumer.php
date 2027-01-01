<?php

declare(strict_types=1);

namespace App\Service;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\WebhookWorker\BatchProcessor;
use ControleOnline\Service\WebhookWorker\GuardedDispatcher;
use ControleOnline\Service\WebhookWorker\KernelWebhookDispatcher;
use ControleOnline\Service\WebhookWorker\TenantRowExecutor;
use ControleOnline\Service\WebhookWorker\WorkerEnv;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * Runs api-platform-integration/webhook-worker inside the application: the same queues (one Firebase project
 * per integration) and the same Worker (paging, batches, delete/retry/keep, execution of the stored rows), but
 * its two calls to the API, /webhook/internal/v1/batch and /execute, go straight to BatchProcessor and
 * TenantRowExecutor. An event only leaves Firestore after the batch answered "delete".
 */
class FirestoreWebhookConsumer
{
    /** Never leaves the process: the Worker requires a URL and a token to build its API calls. */
    private const IN_PROCESS_URL = 'in-process:';

    public function __construct(
        private readonly BatchProcessor $processor,
        private readonly HttpKernelInterface $httpKernel,
        private readonly EntityManagerInterface $entityManager,
        private readonly DatabaseSwitchService $databaseSwitchService,
        private readonly TenantRowExecutor $rowExecutor,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly ?WorkerMetrics $metrics = null,
    ) {
    }

    /** @return list<string> */
    public static function providers(): array
    {
        return array_values(array_unique(GuardedDispatcher::ROUTES));
    }

    /**
     * Queues to sweep: '' is the project of the providers without one of their own.
     *
     * @return list<string>
     */
    public function queues(): array
    {
        $own = array_values(array_filter(
            self::providers(),
            static fn (string $provider): bool => WorkerEnv::get('FIRESTORE_PROJECT_' . strtoupper($provider)) !== '',
        ));

        return WorkerEnv::get('FIRESTORE_PROJECT') === '' ? $own : ['', ...$own];
    }

    /** @return array<string, int> */
    public function drain(string $provider, int $seconds): array
    {
        return $this->worker()->drain($provider, $seconds);
    }

    /** @return array<string, int> */
    public function one(string $provider, string $id): array
    {
        return $this->worker()->one($provider, $id);
    }

    public function count(string $provider): int
    {
        return $this->worker()->count($provider);
    }

    private function worker(): \WebhookWorker\Worker
    {
        // Plain PHP shipped inside the integration package, outside its Composer autoload.
        require_once $this->projectDir . '/vendor/controleonline/integration/webhook-worker/src/bootstrap.php';

        $env = static fn (string $name): string => match ($name) {
            'WEBHOOK_API_URL' => self::IN_PROCESS_URL,
            'WEBHOOK_WORKER_TOKEN' => 'in-process',
            // Only meaningful for a remote API: it would ask Google for an identity token.
            'WEBHOOK_API_AUDIENCE' => '',
            default => WorkerEnv::get($name),
        };
        $remote = $this->transport();
        $http = function (string $method, string $url, string $body, array $headers, int $timeout) use ($remote): array {
            $started = microtime(true);
            if (!str_starts_with($url, self::IN_PROCESS_URL)) {
                $response = $remote($method, $url, $body, $headers, $timeout);
                $this->measure(self::target($url), $body, $response, $started);

                return $response;
            }
            $payload = (array) json_decode($body, true);
            $execute = str_ends_with($url, '/execute');
            $answer = $execute
                ? $this->executeRows((string) $payload['domain'], (array) $payload['rows'])
                : $this->process((array) $payload['events']);
            $response = [200, (string) json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE)];
            // In-process "API" calls: time spent on the main and tenant databases by the handlers.
            $this->measure($execute ? 'api-execute' : 'api-batch', $body, $response, $started);

            return $response;
        };

        return \WebhookWorker\build($env, $http);
    }

    private function measure(string $target, string $body, mixed $response, float $started): void
    {
        $received = is_array($response) && is_string($response[1] ?? null) ? strlen($response[1]) : 0;
        $this->metrics?->http($target, strlen($body), $received, microtime(true) - $started);
    }

    /** Metric name of a remote call: Firestore, Google tokens or the host. */
    private static function target(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return match (true) {
            str_contains($host, 'firestore') => 'firestore',
            str_contains($host, 'oauth2') || str_contains($url, '/token') => 'google-auth',
            default => $host !== '' ? $host : 'other',
        };
    }

    /** Network used for Firestore and Google tokens. */
    protected function transport(): \Closure
    {
        return \WebhookWorker\http();
    }

    /**
     * Same steps as ControleOnline\Controller\Webhook\WorkerBatchController::batch, including the lock
     * names, so this command and the API endpoint never run the same event in parallel on one host.
     */
    private function process(array $events): array
    {
        $factory = new LockFactory(new FlockStore());
        $locks = [];
        $free = [];
        $busy = [];
        foreach ($events as $event) {
            $slice = substr((string) ($event['id'] ?? ''), 0, 2);
            $locks[$slice] ??= $factory->createLock('webhooks-event-' . $slice, 600);
            if ($locks[$slice]->isAcquired() || $locks[$slice]->acquire()) {
                $free[] = $event;
            } else {
                $busy[] = ['provider' => (string) ($event['provider'] ?? ''), 'id' => (string) ($event['id'] ?? ''), 'action' => 'keep'];
            }
        }
        try {
            $answer = $this->processor->process(
                $free,
                new KernelWebhookDispatcher($this->httpKernel, WorkerEnv::get('WEBHOOK_REPLAY_TARGET'), $this->rowExecutor->domainOf(...)),
                $this->restore(...),
                $this->batchSeconds(),
            );
            $answer['results'] = array_merge($answer['results'], $busy);

            return $answer;
        } finally {
            foreach ($locks as $lock) {
                if ($lock->isAcquired()) {
                    $lock->release();
                }
            }
        }
    }

    /** Same steps as WorkerBatchController::execute. */
    private function executeRows(string $domain, array $rows): array
    {
        try {
            return ['rows' => (object) $this->rowExecutor->execute(
                $domain,
                array_slice($rows, 0, 100),
                microtime(true) + $this->batchSeconds(),
            )];
        } catch (\Throwable $exception) {
            // The event is already stored and deleted: the Messenger messages sent with the row run it later.
            error_log('[webhook-worker] execution failed: ' . $exception->getMessage());

            return ['rows' => new \stdClass()];
        } finally {
            $this->restore();
        }
    }

    private function restore(): void
    {
        $this->databaseSwitchService->switchBackToOriginalDatabase();
        $this->entityManager->clear();
    }

    private function batchSeconds(): int
    {
        return (int) (WorkerEnv::get('WEBHOOK_BATCH_SECONDS') ?: 25);
    }
}
