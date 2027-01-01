<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\EventListener\WorkerMetricsSubscriber;
use App\Service\WorkerMetrics;
use App\Service\WorkerMetricsReport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;

/** api-community#1086: consumption per execution and the report that decides where the worker runs. */
final class WorkerMetricsTest extends TestCase
{
    private string $log;

    protected function setUp(): void
    {
        $this->log = sys_get_temp_dir() . '/worker-metrics-' . bin2hex(random_bytes(4)) . '.jsonl';
    }

    protected function tearDown(): void
    {
        @unlink($this->log);
    }

    public function testOneLinePerCommandWithCountersTrafficAndNoOptions(): void
    {
        $metrics = new WorkerMetrics($this->log);
        $subscriber = new WorkerMetricsSubscriber($metrics);
        $command = new Command('webhooks:firestore:consume');
        $input = new ArrayInput(
            ['provider' => 'ifood', '--id' => 'secret-looking-id'],
            new InputDefinition([new InputArgument('provider'), new InputOption('id', null, InputOption::VALUE_REQUIRED)]),
        );

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, new NullOutput()));
        $metrics->addAll('events', ['deleted' => 2, 'retry' => 1]);
        $metrics->http('firestore', 100, 2048, 0.05);
        $metrics->http('firestore', 50, 1024, 0.15);
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, new NullOutput(), 0));

        $lines = file($this->log, FILE_IGNORE_NEW_LINES);
        self::assertCount(1, $lines);
        $row = json_decode($lines[0], true);
        self::assertSame('webhooks:firestore:consume', $row['command']);
        self::assertSame(['ifood'], $row['args']);
        self::assertStringNotContainsString('secret-looking-id', $lines[0]);
        self::assertSame(['events.deleted' => 2, 'events.retry' => 1], $row['counters']);
        self::assertSame(2, $row['http']['firestore']['requests']);
        self::assertSame(3072, $row['http']['firestore']['received_bytes']);
        self::assertEqualsWithDelta(200.0, $row['http']['firestore']['ms'], 0.1);
        foreach (['wall_ms', 'cpu_user_ms', 'cpu_sys_ms', 'mem_peak_mb'] as $key) {
            self::assertGreaterThanOrEqual(0, $row[$key]);
        }
    }

    public function testWithoutLogPathNothingIsWrittenAndCountersResetPerExecution(): void
    {
        $metrics = new WorkerMetrics('');
        $metrics->start();
        $metrics->add('events.deleted', 5);
        self::assertSame(['events.deleted' => 5], (array) $metrics->record('a', 0)['counters']);

        $metrics->start();
        self::assertSame([], (array) $metrics->record('a', 0)['counters']);
        self::assertNull($metrics->record('a', 0), 'record without start is ignored');
        self::assertFileDoesNotExist($this->log);
    }

    public function testReportAggregatesRoutinesPeaksFailuresAndTraffic(): void
    {
        $line = static fn (string $ts, string $command, array $args, int $exit, float $wall, array $extra = []): string => (string) json_encode([
            'ts' => $ts, 'command' => $command, 'args' => $args, 'exit' => $exit, 'wall_ms' => $wall,
            'cpu_user_ms' => 10.0, 'cpu_sys_ms' => 5.0, 'mem_peak_mb' => 40.0,
        ] + $extra);
        $lines = [
            $line('2027-01-01T10:00:00+00:00', 'webhooks:firestore:consume', ['ifood'], 0, 100, [
                'counters' => ['events.deleted' => 3],
                'http' => ['firestore' => ['requests' => 2, 'sent_bytes' => 1024, 'received_bytes' => 2048, 'ms' => 80]],
            ]),
            $line('2027-01-01T10:10:00+00:00', 'webhooks:firestore:consume', ['ifood'], 75, 300, ['counters' => ['events.deleted' => 1]]),
            $line('2027-01-01T10:20:00+00:00', 'webhooks:firestore:consume', ['ifood'], 0, 200),
            $line('2027-01-02T10:00:00+00:00', 'app:cron:run-job', ['print-auto'], 0, 1500),
            '{"ts":"2027-01-02T10:00:0', // cut line of a killed process
        ];

        $report = (new WorkerMetricsReport())->render($lines);

        self::assertStringContainsString('(4 execuções)', $report);
        // 3 runs in one day span => 3/day; peak 3 in the same hour; avg 200 ms, p95 and max 300 ms; one failure.
        self::assertStringContainsString('| `webhooks:firestore:consume ifood` | 3 | 3 | 3 | 200 ms | 300 ms | 300 ms | 15 ms | 40 MB | 1 | 1 · evento Firebase acorda o worker |', $report);
        self::assertStringContainsString('| `app:cron:run-job print-auto` | 1 | 1 | 1 | 1,5 s |', $report);
        self::assertStringContainsString('a classificar', $report);
        self::assertStringContainsString('| `events.deleted` | 4 | 4 |', $report);
        self::assertStringContainsString('| firestore | 2 | 1 KB | 2 KB | 40 ms |', $report);

        self::assertSame("Sem execuções medidas no período.\n", (new WorkerMetricsReport())->render($lines, new \DateTimeImmutable('2030-01-01')));
    }
}
