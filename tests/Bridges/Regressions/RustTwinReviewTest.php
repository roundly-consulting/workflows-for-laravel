<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Lifecycle\Enums\TransitionKind;
use RoundlyConsulting\Lifecycle\Events\LifecycleTransitioned;
use RoundlyConsulting\Workflows\Bridges\Lifecycle\EmitLifecycleTransition;
use RoundlyConsulting\Workflows\DataTransferObjects\PartyReference;
use RoundlyConsulting\Workflows\Facades\Workflows;
use RoundlyConsulting\Workflows\Support\Engine\Runtime;
use RoundlyConsulting\Workflows\Support\PartyResolver;

// Rust twin dual review (wave 6c), bridge findings that hold in PHP too.

function twinReviewWaiting(): array
{
    return graph([
        node('start', 'trigger', ['trigger' => 'manual']),
        node('wait', 'wait', ['event' => 'go.on']),
        node('done', 'end'),
    ], [['start', 'wait'], ['wait', 'done', 'received']]);
}

// B9 / owner Q22: a trashed team has no members, so party lookups fail closed.
it('resolves no members once the owning team is trashed', function (): void {
    $ann = user('Ann');
    $acme = team('Acme', ['legal' => $ann]);
    published('flow', twinReviewWaiting(), $acme, 'purchase_request');
    $instance = Workflows::start('flow', purchase($acme), $acme)->dispatch()->instance ?? throw new LogicException;
    $version = $instance->version ?? throw new LogicException;
    $resolve = static fn (): array => app(PartyResolver::class)->resolve(
        [new PartyReference('user', $ann->getKey())],
        Runtime::scope($instance->refresh(), $version, null, Runtime::owner($instance)),
    );

    expect($resolve())->toHaveCount(1);

    $acme->delete();

    expect($acme->trashed())->toBeTrue()
        ->and($resolve())->toBe([]);
});

// A9: the transition has committed, so a failing emit is reported, never thrown at the host.
it('reports a failing lifecycle emit instead of failing the committed transition', function (): void {
    config()->set('workflows.bridges.lifecycle.emit_transitions', 'on');
    Exceptions::fake();
    $request = purchase(team());
    Schema::rename('workflow_definitions', 'workflow_definitions_gone');

    try {
        app(EmitLifecycleTransition::class)->handle(new LifecycleTransitioned(
            $request, 'purchase_request', $request->getKey(), 'status', TransitionKind::Transition, 'approve', 'draft', 'approved', null, true, 1, 1,
        ));
    } finally {
        Schema::rename('workflow_definitions_gone', 'workflow_definitions');
    }

    Exceptions::assertReported(QueryException::class);
});
