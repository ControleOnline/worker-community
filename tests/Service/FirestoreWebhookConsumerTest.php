<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\FirestoreWebhookConsumer;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\WebhookWorker\BatchProcessor;
use ControleOnline\Service\WebhookWorker\ConsolidationStore;
use ControleOnline\Service\WebhookWorker\TenantRowExecutor;
use ControleOnline\Service\WebhookWorker\WebhookIntegrationScope;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class FirestoreWebhookConsumerTest extends TestCase
{
    private const ENV = [
        'FIRESTORE_PROJECT' => 'test-project',
        'FIRESTORE_PROJECT_IFOOD' => 'test-ifood',
        'WEBHOOK_REPLAY_TARGET' => 'https://api.example.test',
    ];

    protected function setUp(): void
    {
        foreach (self::ENV as $name => $value) {
            $_ENV[$name] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::ENV) as $name) {
            unset($_ENV[$name]);
        }
    }

    public function testOnlyProcessedEventsAreDeletedAndTheirRowsExecuted(): void
    {
        $calls = new \ArrayObject();
        $executed = new \ArrayObject();
        $consumer = $this->consumer($calls, $executed, ['ok1' => 200, 'bad1' => 401]);

        $summary = $consumer->drain('', 30);

        self::assertSame(1, $summary['deleted']);
        self::assertSame(1, $summary['retry']);
        self::assertSame(1, $summary['executed']);
        self::assertSame([7], $executed->getArrayCopy());
        $log = implode("\n", $calls->getArrayCopy());
        self::assertSame(1, substr_count($log, 'DELETE '));
        self::assertMatchesRegularExpression('#DELETE \S+/github/events/ok1#', $log);
        self::assertMatchesRegularExpression('#PATCH \S+/github/events/bad1#', $log);
    }

    public function testUnavailableHandlerKeepsTheEvents(): void
    {
        $calls = new \ArrayObject();
        $executed = new \ArrayObject();

        $summary = $this->consumer($calls, $executed, ['ok1' => 503, 'bad1' => 503])->drain('', 30);

        self::assertSame(0, $summary['deleted']);
        self::assertSame(2, $summary['kept']);
        self::assertSame([], preg_grep('/^(DELETE|PATCH) /', $calls->getArrayCopy()));
        self::assertSame([], $executed->getArrayCopy());
    }

    public function testEachIntegrationIsItsOwnQueue(): void
    {
        $calls = new \ArrayObject();
        $consumer = $this->consumer($calls, new \ArrayObject(), []);

        self::assertSame(['', 'ifood'], $consumer->queues());
        $consumer->count('ifood');

        self::assertStringContainsString('/projects/test-ifood/', implode("\n", $calls->getArrayCopy()));
    }

    /** @param array<string, int> $answers HTTP status of the handler per event */
    private function consumer(\ArrayObject $calls, \ArrayObject $executed, array $answers): FirestoreWebhookConsumer
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturnCallback(static function (Request $request) use ($answers): Response {
            $status = $answers[$request->headers->get('X-Webhook-Inbox-Replay')];
            if ($status === 200) {
                WebhookIntegrationScope::record(7);
            }

            return new Response('', $status);
        });

        $integrations = $this->createStub(IntegrationService::class);
        $integrations->method('executeWebhookRow')->willReturnCallback(static function (int $row) use ($executed): string {
            $executed[] = $row;

            return IntegrationService::EXECUTION_DONE;
        });
        $switch = $this->createStub(DatabaseSwitchService::class);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $domains = $this->createStub(DomainService::class);
        $domains->method('getDomain')->willReturn('api.example.test');
        $executor = new TenantRowExecutor(
            $integrations,
            $switch,
            $domains,
            new RequestStack(),
            $this->createStub(TokenStorageInterface::class),
            new LockFactory(new InMemoryStore()),
            $entityManager,
        );

        $http = static function (string $method, string $url) use ($calls): array {
            $calls[] = $method . ' ' . $url;
            if (str_contains($url, 'metadata.google.internal')) {
                return [200, '{"access_token":"t","expires_in":3600}'];
            }
            if (str_ends_with($url, ':runQuery')) {
                return [200, json_encode(array_map(static fn (string $id): array => ['document' => [
                    'name' => 'projects/test-project/databases/(default)/documents/webhooks/github/events/' . $id,
                    'fields' => [
                        'method' => ['stringValue' => 'POST'],
                        'path' => ['stringValue' => '/webhook/github'],
                        'body' => ['stringValue' => '{}'],
                        'receivedAt' => ['timestampValue' => '2026-12-31T00:00:00Z'],
                    ],
                ]], ['ok1', 'bad1']))];
            }

            return [200, '{}'];
        };

        return new class(
            new BatchProcessor($this->createStub(ConsolidationStore::class)),
            $kernel,
            $entityManager,
            $switch,
            $executor,
            dirname(__DIR__, 2),
            $http,
        ) extends FirestoreWebhookConsumer {
            public function __construct($processor, $kernel, $em, $switch, $executor, $dir, private readonly \Closure $fake)
            {
                parent::__construct($processor, $kernel, $em, $switch, $executor, $dir);
            }

            protected function transport(): \Closure
            {
                return $this->fake;
            }
        };
    }
}
