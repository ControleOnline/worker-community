<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Consumption of one worker execution (api-community#1086): wall time, CPU user/sys, peak memory, counters and
 * network per destination. One JSON line per console command is appended to WORKER_METRICS_LOG; without that
 * variable nothing is written. Cron jobs run as child `bin/console` processes, so every routine gets its line.
 * `worker:metrics:report` turns the file into the consumption report posted on the issue.
 */
class WorkerMetrics
{
    /** @var array{wall: float, user: float, sys: float}|null */
    private ?array $start = null;

    /** @var array<string, int|float> */
    private array $counters = [];

    /** @var array<string, array{requests: int, sent_bytes: int, received_bytes: int, ms: float}> */
    private array $http = [];

    public function __construct(
        #[Autowire('%env(default::WORKER_METRICS_LOG)%')]
        private readonly ?string $logPath = null,
    ) {
    }

    public function start(): void
    {
        $this->start = self::snapshot();
        $this->counters = [];
        $this->http = [];
    }

    public function add(string $name, int|float $value = 1): void
    {
        $this->counters[$name] = ($this->counters[$name] ?? 0) + $value;
    }

    /** @param array<string, int|float> $summary e.g. the summary of a Firestore drain (deleted, retry...) */
    public function addAll(string $prefix, array $summary): void
    {
        foreach ($summary as $name => $value) {
            if (is_int($value) || is_float($value)) {
                $this->add($prefix . '.' . $name, $value);
            }
        }
    }

    public function http(string $target, int $sentBytes, int $receivedBytes, float $seconds): void
    {
        $this->http[$target] ??= ['requests' => 0, 'sent_bytes' => 0, 'received_bytes' => 0, 'ms' => 0.0];
        $this->http[$target]['requests']++;
        $this->http[$target]['sent_bytes'] += $sentBytes;
        $this->http[$target]['received_bytes'] += $receivedBytes;
        $this->http[$target]['ms'] += $seconds * 1000;
    }

    /**
     * Closes the execution started by start() and appends it to the log.
     *
     * @param list<string> $args positional arguments only (provider, job key); options may carry secrets
     *
     * @return array<string, mixed>|null the line written, null when start() was never called
     */
    public function record(string $command, int $exitCode, array $args = []): ?array
    {
        if ($this->start === null) {
            return null;
        }
        $end = self::snapshot();
        $entry = [
            'ts' => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'command' => $command,
            'args' => array_values(array_map(static fn (string $arg): string => substr($arg, 0, 64), $args)),
            'exit' => $exitCode,
            'wall_ms' => round(($end['wall'] - $this->start['wall']) * 1000, 1),
            'cpu_user_ms' => round(($end['user'] - $this->start['user']) * 1000, 1),
            'cpu_sys_ms' => round(($end['sys'] - $this->start['sys']) * 1000, 1),
            'mem_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            'counters' => (object) $this->counters,
            'http' => (object) array_map(
                static fn (array $target): array => ['ms' => round($target['ms'], 1)] + $target,
                $this->http,
            ),
        ];
        $this->start = null;
        $this->write($entry);

        return $entry;
    }

    /** @param array<string, mixed> $entry */
    private function write(array $entry): void
    {
        $path = trim((string) $this->logPath);
        if ($path === '') {
            return;
        }
        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        // Measuring must never break the routine it measures.
        if (@file_put_contents($path, $line, FILE_APPEND | LOCK_EX) === false) {
            error_log('[worker-metrics] cannot write ' . $path);
        }
    }

    /** @return array{wall: float, user: float, sys: float} */
    private static function snapshot(): array
    {
        $usage = getrusage() ?: [];

        return [
            'wall' => microtime(true),
            'user' => ($usage['ru_utime.tv_sec'] ?? 0) + ($usage['ru_utime.tv_usec'] ?? 0) / 1e6,
            'sys' => ($usage['ru_stime.tv_sec'] ?? 0) + ($usage['ru_stime.tv_usec'] ?? 0) / 1e6,
        ];
    }
}
