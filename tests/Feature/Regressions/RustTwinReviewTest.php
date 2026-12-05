<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use RoundlyConsulting\Workflows\Enums\InstanceStatus;
use RoundlyConsulting\Workflows\Enums\StepRunStatus;
use RoundlyConsulting\Workflows\Events\InstanceStarted;
use RoundlyConsulting\Workflows\Exceptions\WorkflowsException;
use RoundlyConsulting\Workflows\Facades\Workflows;
use RoundlyConsulting\Workflows\Models\StepRun;
use RoundlyConsulting\Workflows\Models\WorkflowDefinition;
use RoundlyConsulting\Workflows\Models\WorkflowInstance;
use RoundlyConsulting\Workflows\Models\WorkflowVersion;
use RoundlyConsulting\Workflows\Models\WorkflowWait;
use RoundlyConsulting\Workflows\Steps\Outcome;
use RoundlyConsulting\Workflows\Steps\StepContext;
use RoundlyConsulting\Workflows\Steps\StepResult;
use RoundlyConsulting\Workflows\Steps\StepType;
use RoundlyConsulting\Workflows\Steps\WaitSpec;

// Rust twin dual review (wave 6c): engine findings that hold in PHP too.

function twinReviewAt(string $at): void
{
    Carbon::setTestNow($at);
    CarbonImmutable::setTestNow($at);
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function twinReviewWaitOn(string $event, array $extra = []): array
{
    $edges = [['start', 'wait'], ['wait', 'done', 'received']];

    if (isset($extra['timeout'])) {
        $edges[] = ['wait', 'done', 'timed_out'];
    }

    return graph([
        node('start', 'trigger', ['trigger' => 'manual']),
        node('wait', 'wait', ['event' => $event, ...$extra]),
        node('done', 'end'),
    ], $edges);
}

function twinReviewRun(WorkflowInstance $instance, string $node): StepRun
{
    return StepRun::query()->where('instance_id', $instance->id)->where('node_id', $node)->orderByDesc('attempt')->firstOrFail();
}

final class TwinReviewFailingCleanup extends StepType
{
    public function key(): string
    {
        return 'twin.failing_cleanup';
    }

    public function label(): string
    {
        return 'Failing clean-up';
    }

    public function hasSideEffects(): bool
    {
        return false;
    }

    public function configSchema(): array
    {
        return ['type' => 'object'];
    }

    public function outcomes(array $config): array
    {
        return [Outcome::of('next')];
    }

    public function handle(StepContext $context): StepResult
    {
        return StepResult::wait(WaitSpec::event('never', ['subject' => false]));
    }

    public function cancel(StepContext $context): void
    {
        DB::statement('select missing from no_such_table');
    }
}

beforeEach(function (): void {
    twinReviewAt('2026-11-04 10:00:00');
});

// A11: a signal about an owned subject reaches its instance, as emit does.
it('signals an owned subject\'s instance', function (): void {
    published('flow', twinReviewWaitOn('doc.signed'));
    $doc = document(company('Acme'));
    $instance = Workflows::start('flow', $doc)->dispatch()->instance ?? throw new LogicException;

    expect($instance->owner_id)->not->toBeNull()
        ->and(Workflows::signal('doc.signed', $doc))->toBe(1)
        ->and($instance->refresh()->status)->toBe(InstanceStatus::Completed);
});

// B31: the engine's own `@` keys skip the owner and subject checks, so a caller's never reach them.
it('never delivers an internal key through signal', function (): void {
    published('child', twinReviewWaitOn('never'), null, null);
    published('parent', graph([
        node('start', 'trigger', ['trigger' => 'manual']),
        node('sw', 'start_workflow', ['definition' => 'child', 'wait' => true]),
        node('done', 'end'),
    ], [['start', 'sw'], ['sw', 'done', 'completed'], ['sw', 'done', 'failed'], ['sw', 'done', 'cancelled']]), null, null);
    $parent = Workflows::start('parent')->dispatch()->instance ?? throw new LogicException;
    $child = WorkflowInstance::query()->where('parent_instance_id', $parent->id)->sole();

    expect(Workflows::signal('@instance.'.strtolower($child->ulid).'.ended'))->toBe(0)
        ->and(WorkflowWait::query()->where('instance_id', $parent->id)->where('status', 'pending')->count())->toBe(1);
});

// A13: a clean-up whose SQL fails runs in a savepoint, so the cancel still commits (PostgreSQL
// aborts the whole transaction on a failed statement).
it('cancels although the step\'s clean-up fails a statement', function (): void {
    Workflows::catalogue()->register(TwinReviewFailingCleanup::class);
    published('flow', graph([
        node('start', 'trigger', ['trigger' => 'manual']),
        node('hold', 'twin.failing_cleanup'),
        node('done', 'end'),
    ], [['start', 'hold'], ['hold', 'done', 'next']]), null, null);
    $instance = Workflows::start('flow')->dispatch()->instance ?? throw new LogicException;

    Workflows::instances()->cancel($instance);

    expect($instance->refresh()->status)->toBe(InstanceStatus::Cancelled);
});

// A14: an event that claimed its wait before the deadline wins over the timeout.
it('lets an event claimed before the deadline beat the timeout', function (): void {
    config()->set('workflows.wake.claim_ttl', 'P1D');
    published('flow', twinReviewWaitOn('doc.signed', ['timeout' => 'PT1H']));
    $doc = document();
    $instance = Workflows::start('flow', $doc)->dispatch()->instance ?? throw new LogicException;
    $run = twinReviewRun($instance, 'wait');

    // The event claims its wait while an attempt holds the step, so its resume waits.
    $run->update(['status' => StepRunStatus::Running->value]);
    expect(Workflows::signal('doc.signed', $doc))->toBe(1);
    $run->update(['status' => StepRunStatus::Waiting->value]);

    twinReviewAt('2026-11-04 12:00:00');
    Workflows::wake();

    expect($instance->refresh()->status)->toBe(InstanceStatus::Completed)
        ->and(twinReviewRun($instance, 'wait')->outcome)->toBe('received');
});

// A15: a backoff beyond 30 days is refused at publish.
it('refuses a backoff beyond thirty days', function (): void {
    $graph = graph([
        node('start', 'trigger', ['trigger' => 'manual']),
        node('spy', 'acme.spy', [], ['retry' => ['max_attempts' => 2, 'backoff' => [2_592_001]]]),
        node('done', 'end'),
    ], [['start', 'spy'], ['spy', 'done']]);

    expect(fn () => published('flow', $graph, null, null))->toThrow(WorkflowsException::class);
});

// B18: a failing host listener of InstanceStarted never fails the committed start.
it('starts and runs although an InstanceStarted listener fails', function (): void {
    Exceptions::fake();
    Event::listen(InstanceStarted::class, static fn () => throw new RuntimeException('listener failed'));
    published('flow', graph([node('start', 'trigger', ['trigger' => 'manual']), node('done', 'end')], [['start', 'done']]), null, null);

    $instance = Workflows::start('flow')->dispatch()->instance;

    expect($instance?->refresh()->status)->toBe(InstanceStatus::Completed);
    Exceptions::assertReported(RuntimeException::class);
});

// B28: a template import that fails filling its draft leaves no definition behind.
it('leaves no definition when a template import fails', function (): void {
    published('source', graph([node('start', 'trigger', ['trigger' => 'manual']), node('done', 'end')], [['start', 'done']]), null, null);
    $template = Workflows::definition('source')->export()->toArray();
    WorkflowVersion::updating(static fn () => throw new RuntimeException('fill failed'));

    expect(fn () => Workflows::versions()->import($template, null, 'imported'))->toThrow(RuntimeException::class)
        ->and(WorkflowDefinition::query()->where('key', 'imported')->exists())->toBeFalse();
});

// B32: an event claimed while an attempt ran is handed to the retry, not lost.
it('hands a claimed event to the retry of a failed attempt', function (): void {
    published('flow', twinReviewWaitOn('doc.signed'));
    $doc = document();
    $instance = Workflows::start('flow', $doc)->dispatch()->instance ?? throw new LogicException;

    // An attempt holds the step (a probe, say) and its worker dies: the lease lapses.
    twinReviewRun($instance, 'wait')->update(['status' => StepRunStatus::Running->value, 'lease_until' => '2026-11-04 09:59:00']);
    expect(Workflows::signal('doc.signed', $doc))->toBe(1);

    foreach (['10:15', '10:30', '10:45', '11:00'] as $at) {
        twinReviewAt('2026-11-04 '.$at.':00');
        Workflows::wake();
    }

    expect($instance->refresh()->status)->toBe(InstanceStatus::Completed);
});
