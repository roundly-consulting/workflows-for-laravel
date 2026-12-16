<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use RoundlyConsulting\Workflows\Contracts\BusinessCalendar;
use RoundlyConsulting\Workflows\Enums\InstanceStatus;
use RoundlyConsulting\Workflows\Facades\Workflows;
use RoundlyConsulting\Workflows\Models\StepRun;

// Owner Q21 (2026-12-16): a `{relative}` business duration without its own `calendar` counts on
// the graph's `settings.calendar`, as the Rust twin does, not always on `weekdays`.

/** Open every day, all day: one business day after a Friday is the Saturday. */
final class RelativeCalendarAllWeek implements BusinessCalendar
{
    public function __construct(private readonly string $timezone) {}

    public function timezone(): DateTimeZone
    {
        return new DateTimeZone($this->timezone);
    }

    public function isBusinessDay(CarbonImmutable $date): bool
    {
        return true;
    }

    public function isOpenAt(CarbonImmutable $instant): bool
    {
        return true;
    }

    public function nextOpen(CarbonImmutable $instant): CarbonImmutable
    {
        return $instant;
    }

    public function nextClose(CarbonImmutable $instant): ?CarbonImmutable
    {
        return null;
    }
}

/**
 * @param  array<string, mixed>  $trigger
 * @return array<string, mixed>
 */
function relativeCalendarGraph(array $trigger = []): array
{
    return graph([
        node('start', 'trigger', ['trigger' => 'manual', ...$trigger]),
        node('task', 'acme.spy', ['due' => ['relative' => ['amount' => 1, 'unit' => 'business_days']]]),
        node('done', 'end'),
    ], [['start', 'task'], ['task', 'done']], ['calendar' => 'all_week']);
}

beforeEach(function (): void {
    Workflows::calendars()->register('all_week', static fn (mixed $owner, string $timezone): BusinessCalendar => new RelativeCalendarAllWeek($timezone));
    Carbon::setTestNow('2026-11-06 10:00:00');
    CarbonImmutable::setTestNow('2026-11-06 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('resolves a relative business duration on the graph calendar at run time', function (): void {
    published('flow', relativeCalendarGraph(), null, null);

    $instance = Workflows::start('flow')->dispatch()->instance ?? throw new LogicException;
    $run = StepRun::query()->where('instance_id', $instance->id)->where('node_id', 'task')->firstOrFail();

    expect($instance->status)->toBe(InstanceStatus::Completed)
        ->and(CarbonImmutable::parse((string) $run->input['due'])->format('D H:i'))->toBe('Sat 10:00');
});

it('resolves a relative business duration on the graph calendar in a dry run', function (): void {
    published('flow', relativeCalendarGraph(), null, null);

    $result = Workflows::definition('flow')->dryRun()->run();
    $task = collect($result->path)->firstWhere('node', 'task');

    expect(CarbonImmutable::parse((string) ($task?->input['due'] ?? ''))->format('D H:i'))->toBe('Sat 10:00');
});

it('evaluates a start condition against the graph calendar', function (): void {
    // One business day on the graph calendar is Saturday 10:00; on weekdays, Monday 10:00.
    published('flow', relativeCalendarGraph([
        'inputs' => [['name' => 'when', 'type' => 'datetime', 'required' => true]],
        'condition' => ['field' => 'input.when', 'op' => 'before', 'value' => ['relative' => ['amount' => 1, 'unit' => 'business_days']]],
    ]), null, null);

    $started = Workflows::start('flow')->input(['when' => '2026-11-07T12:00:00+00:00'])->dispatch()->instance;

    expect($started)->toBeNull();
});

it('filters a per-subject schedule against the graph calendar', function (): void {
    Carbon::setTestNow('2026-11-06 08:00:00');
    CarbonImmutable::setTestNow('2026-11-06 08:00:00');
    // Due on Sunday: before Monday 09:00 (weekdays), not before Saturday 09:00 (the graph's).
    document(null, ['due_on' => '2026-11-08']);
    published('chase', graph([
        node('start', 'trigger', ['trigger' => 'schedule', 'cron' => '0 9 * * *', 'timezone' => 'UTC', 'for_each' => ['where' => ['field' => 'subject.due_on', 'op' => 'before', 'value' => ['relative' => ['amount' => 1, 'unit' => 'business_days']]]]]),
        node('done', 'end'),
    ], [['start', 'done']], ['calendar' => 'all_week']));

    Carbon::setTestNow('2026-11-06 09:00:00');
    CarbonImmutable::setTestNow('2026-11-06 09:00:00');

    expect(Workflows::wake()->schedules)->toBe(0);
});
