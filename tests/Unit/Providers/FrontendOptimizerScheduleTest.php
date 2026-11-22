<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/**
 * @return list<array{command: string, frequency: string}>
 */
function frontendOptimizerManifestSchedules(): array
{
    /** @var array{contributes: list<array<string, string>>} $manifest */
    $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../../capell.json'), true, flags: JSON_THROW_ON_ERROR);
    $schedules = [];

    foreach ($manifest['contributes'] as $contribution) {
        if (($contribution['type'] ?? null) === 'scheduled-job') {
            $schedules[] = ['command' => $contribution['command'], 'frequency' => $contribution['frequency']];
        }
    }

    return $schedules;
}

it('schedules every job its manifest declares, at the declared frequency', function (): void {
    app()->forgetInstance(Schedule::class);
    /** @var list<Event> $events */
    $events = resolve(Schedule::class)->events();

    $declared = frontendOptimizerManifestSchedules();
    expect($declared)->not->toBeEmpty();

    foreach ($declared as $job) {
        $event = collect($events)->first(static fn (Event $event): bool => str_contains((string) $event->command, $job['command']));

        expect($event)->toBeInstanceOf(Event::class, $job['command'] . ' is declared in the manifest but never scheduled');
        assert($event instanceof Event);

        expect($event->withoutOverlapping)->toBeTrue()
            ->and($event->onOneServer)->toBeTrue()
            ->and($event->expression)->toBe(match ($job['frequency']) {
                'daily' => '0 0 * * *',
                'everyThirtyMinutes' => '*/30 * * * *',
                default => throw new RuntimeException('Unmapped frequency ' . $job['frequency']),
            });
    }
});

it('runs the critical CSS repair only in production, so local and staging stacks do not repair every few minutes', function (): void {
    app()->forgetInstance(Schedule::class);
    /** @var list<Event> $events */
    $events = resolve(Schedule::class)->events();

    $repair = collect($events)->first(static fn (Event $event): bool => str_contains((string) $event->command, 'capell:frontend-optimizer:status --repair --probe-storage'));
    assert($repair instanceof Event);

    expect($repair->environments)->toBe(['production'])
        ->and($repair->expression)->toBe('*/30 * * * *')
        ->and($repair->expiresAt)->toBe(25);
});
