<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\WorkerMetrics;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/** Measures every console command of the worker (api-community#1086); see WorkerMetrics. */
final class WorkerMetricsSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly WorkerMetrics $metrics)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // Start as early and stop as late as possible, so the numbers cover the whole command.
        return [
            ConsoleEvents::COMMAND => ['onCommand', 1024],
            ConsoleEvents::TERMINATE => ['onTerminate', -1024],
        ];
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        $this->metrics->start();
    }

    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        $name = (string) $event->getCommand()?->getName();
        if ($name === 'worker:metrics:report') {
            return; // reading the report is not worker consumption
        }
        $args = [];
        foreach ($event->getInput()->getArguments() as $argument => $value) {
            if ($argument === 'command' || $value === null || $value === [] || $value === '') {
                continue;
            }
            $args[] = is_array($value) ? implode(' ', array_map('strval', $value)) : (string) $value;
        }
        $this->metrics->record($name, $event->getExitCode(), $args);
    }
}
