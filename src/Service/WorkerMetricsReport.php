<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Consumption report of the worker (api-community#1086) built from the WORKER_METRICS_LOG lines: one row per
 * routine (command + positional arguments) with executions per day and peak per hour, average/p95/max time,
 * CPU, memory, failures and the Cloud Run classification; then events and traffic per destination.
 */
final class WorkerMetricsReport
{
    /**
     * Classification asked on the issue (Luiz 29/12 00:38): (1) a Firebase event wakes the worker; (2) scheduled
     * by date/time, a scheduler calls the same endpoint; (3) stays on the VPS. Prefix match; the rest is named
     * "a classificar" so nobody decides for it silently.
     */
    private const CLASSIFICATION = [
        'webhooks:firestore:consume' => '1 · evento Firebase acorda o worker',
        'webhooks:replay-dead' => 'manual',
        'app:cron:run' => '2 · agendador chama o endpoint',
        'app:maintenance:run' => '2 · agendada (1x/dia de madrugada)',
        'healthcheck:metrics' => '3 · métrica do próprio servidor',
        'tenant:messenger:consume' => '3 · consumidor longo (instância sempre ligada)',
    ];

    /** @param iterable<string> $lines */
    public function render(iterable $lines, ?\DateTimeImmutable $since = null): string
    {
        $entries = $this->parse($lines, $since);
        if ($entries === []) {
            return "Sem execuções medidas no período.\n";
        }
        $first = min(array_column($entries, 'time'));
        $last = max(array_column($entries, 'time'));
        // A span under one hour would inflate "per day"; one hour is the smallest base.
        $days = max($last - $first, 3600) / 86400;

        $out = [sprintf(
            "## Consumo do worker\n\nPeríodo: %s → %s (%s execuções)\n",
            date('Y-m-d H:i', $first),
            date('Y-m-d H:i', $last),
            count($entries),
        )];
        $out[] = '| Rotina | Execuções | Por dia | Pico/hora | Tempo médio | p95 | Máx | CPU média | Memória máx | Falhas | Classificação |';
        $out[] = '|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---|';
        $events = [];
        $http = [];
        foreach ($this->group($entries) as $routine => $group) {
            $walls = array_column($group, 'wall_ms');
            sort($walls);
            $hours = array_count_values(array_map(static fn (array $entry): string => date('Y-m-d H', $entry['time']), $group));
            $cpu = array_map(static fn (array $entry): float => $entry['cpu_user_ms'] + $entry['cpu_sys_ms'], $group);
            $out[] = sprintf(
                '| `%s` | %d | %s | %d | %s | %s | %s | %s | %s MB | %d | %s |',
                $routine,
                count($group),
                self::number(count($group) / $days),
                max($hours),
                self::ms(array_sum($walls) / count($walls)),
                self::ms(self::percentile($walls, 95)),
                self::ms(end($walls)),
                self::ms(array_sum($cpu) / count($cpu)),
                self::number(max(array_column($group, 'mem_peak_mb'))),
                count(array_filter($group, static fn (array $entry): bool => $entry['exit'] !== 0)),
                self::classify($routine),
            );
            foreach ($group as $entry) {
                foreach ($entry['counters'] as $name => $value) {
                    $events[$name] = ($events[$name] ?? 0) + $value;
                }
                foreach ($entry['http'] as $target => $values) {
                    foreach (['requests', 'sent_bytes', 'received_bytes', 'ms'] as $key) {
                        $http[$target][$key] = ($http[$target][$key] ?? 0) + (float) ($values[$key] ?? 0);
                    }
                }
            }
        }

        if ($events !== []) {
            ksort($events);
            $out[] = "\n### Eventos\n\n| Contador | Total | Por dia |\n|---|---:|---:|";
            foreach ($events as $name => $value) {
                $out[] = sprintf('| `%s` | %s | %s |', $name, self::number($value), self::number($value / $days));
            }
        }
        if ($http !== []) {
            ksort($http);
            $out[] = "\n### Tráfego por destino\n\n`api-batch`/`api-execute` são as chamadas internas à regra da API: o tempo inclui a base principal e as bases dos tenants.\n";
            $out[] = '| Destino | Requisições | Enviado | Recebido | Tempo médio | Enviado+recebido por dia |';
            $out[] = '|---|---:|---:|---:|---:|---:|';
            foreach ($http as $target => $values) {
                $requests = max(1, $values['requests']);
                $out[] = sprintf(
                    '| %s | %d | %s | %s | %s | %s |',
                    $target,
                    $values['requests'],
                    self::bytes($values['sent_bytes']),
                    self::bytes($values['received_bytes']),
                    self::ms($values['ms'] / $requests),
                    self::bytes(($values['sent_bytes'] + $values['received_bytes']) / $days),
                );
            }
        }

        return implode("\n", $out) . "\n";
    }

    /**
     * @param iterable<string> $lines
     *
     * @return list<array{time: int, routine: string, exit: int, wall_ms: float, cpu_user_ms: float, cpu_sys_ms: float, mem_peak_mb: float, counters: array<string, int|float>, http: array<string, array<string, int|float>>}>
     */
    private function parse(iterable $lines, ?\DateTimeImmutable $since): array
    {
        $entries = [];
        foreach ($lines as $line) {
            $row = json_decode(trim($line), true);
            $time = is_array($row) ? strtotime((string) ($row['ts'] ?? '')) : false;
            if ($time === false || !is_string($row['command'] ?? null) || $row['command'] === '') {
                continue; // a line cut by a killed process, or not ours
            }
            if ($since !== null && $time < $since->getTimestamp()) {
                continue;
            }
            $entries[] = [
                'time' => $time,
                'routine' => trim($row['command'] . ' ' . implode(' ', array_map('strval', (array) ($row['args'] ?? [])))),
                'exit' => (int) ($row['exit'] ?? 0),
                'wall_ms' => (float) ($row['wall_ms'] ?? 0),
                'cpu_user_ms' => (float) ($row['cpu_user_ms'] ?? 0),
                'cpu_sys_ms' => (float) ($row['cpu_sys_ms'] ?? 0),
                'mem_peak_mb' => (float) ($row['mem_peak_mb'] ?? 0),
                'counters' => array_filter((array) ($row['counters'] ?? []), 'is_numeric'),
                'http' => array_filter((array) ($row['http'] ?? []), 'is_array'),
            ];
        }

        return $entries;
    }

    /** @return array<string, list<array<string, mixed>>> routines, most executed first */
    private function group(array $entries): array
    {
        $groups = [];
        foreach ($entries as $entry) {
            $groups[$entry['routine']][] = $entry;
        }
        uksort($groups, static fn (string $a, string $b): int => [count($groups[$b]), $a] <=> [count($groups[$a]), $b]);

        return $groups;
    }

    private static function classify(string $routine): string
    {
        foreach (self::CLASSIFICATION as $prefix => $class) {
            if ($routine === $prefix || str_starts_with($routine, $prefix . ' ')) {
                return $class;
            }
        }

        return 'a classificar';
    }

    /** @param list<float> $sorted */
    private static function percentile(array $sorted, int $percent): float
    {
        return $sorted[max(0, (int) ceil(count($sorted) * $percent / 100) - 1)];
    }

    private static function ms(float $ms): string
    {
        return $ms >= 1000 ? self::number($ms / 1000) . ' s' : self::number($ms) . ' ms';
    }

    private static function bytes(float $bytes): string
    {
        return match (true) {
            $bytes >= 1048576 => self::number($bytes / 1048576) . ' MB',
            $bytes >= 1024 => self::number($bytes / 1024) . ' KB',
            default => self::number($bytes) . ' B',
        };
    }

    private static function number(float|int $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 1, ',', '.'), '0'), ',');
    }
}
