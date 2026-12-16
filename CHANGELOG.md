# Changelog

All notable changes to `workflows-for-laravel` are documented in this file. The format
follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 1.5.0 - 2026-12-16

### Changed

- **Behaviour change:** a `{"relative": …}` value whose business units (`business_days`, `business_hours`, `business_minutes`) name no `calendar` of their own now counts on the graph's default calendar (`settings.calendar`), as delays and escalations already do — before, it always counted on `weekdays`. This applies to step inputs, trigger conditions, wait conditions, `for_each` schedule filters and dry runs, and matches the Rust twin. A graph without `settings.calendar` is unaffected; a graph with one resolves such values on that calendar from this release on. Wait `where` filters over a signal's payload still use `weekdays` (they read no graph).
- Maintenance: two type fixes for Larastan 3.16 / PHPStan 2.4 (no behaviour change).

### Fixed

- `Workflows::signal($key, $subject)` resolves the subject's owner as `emit` does, so it reaches owned instances. Internal `@` keys now reach nothing through it.
- An event that claimed its wait before a timeout or timer fired wins, even when its resume job runs later. An event claimed while an attempt ran is handed to that attempt's retry instead of being lost.
- A step's `cancel()` clean-up runs in a savepoint, so a failing statement no longer aborts the cancel on PostgreSQL.
- A failing host listener of an after-commit event (`InstanceStarted`, `StepCompleted`, …) is reported and no longer fails a start or a step record that already committed. The same goes for a failing lifecycle emit after a committed transition.
- Graph `retry.backoff` values above 30 days (2 592 000 s) are refused at publish.
- Party lookups fail closed when an instance's owner is gone (a deleted or trashed team): no members, no role holders.
- A template import runs in one transaction: a failing fill leaves no definition behind.
- `set_field` on a `date` field stores the calendar day in the version timezone; it no longer converts to UTC first, which moved the day back east of UTC.

## 1.4.0 - 2026-11-16

### Added

- Failure details. A failing step can attach a JSON object to its failure, such as an agent run's id and stop reason. This replaces encoding them into the code string. `StepResult::fail(string $code, string $message, ?array $details = null)`, `StepFailedException::because(...)->withDetails(array $details)` and `RetryableStepException::because(...)->withDetails(array $details)` (with `details(): ?array` to read them back).
  - Stored on the attempt (`workflow_step_runs.error_details`, `StepRun::errorDetails()`) and, when the failure fails the instance, on the instance (`workflow_instances.failure_details`, `WorkflowInstance::failureDetails()`). A manual retry clears the instance's details.
  - Exposed as `InstanceResource` `failure.details` and `StepRunResource` `error.details`, and on the events as `StepFailed::$details` and `InstanceFailed::$details`.
  - Optional and backward compatible: a failure without details, every earlier failure and every package failure code read `details: null`.
  - Normalised once, where the details are given. Values that are not plain JSON (objects, models, closures, `INF`/`NAN`, more than 32 levels of nesting, a list at the top) are refused with the new `InvalidFailureDetailsException` (`invalid_failure_details`, 500). Inside a handler that fails the step permanently with code `invalid_failure_details`. Values under secret-looking keys are redacted to `"[redacted]"` at any depth (`password`, `secret`, `credentials`, `cookie`, `authorization`, `*_token`, `api_key`/`private_key`/…, `*_auth`, `session_id`; `input_tokens` and `token_count` are kept). Details larger than the new `workflows.failure_details.max_bytes` (default 4096) become `{"truncated": true, "bytes": n}` and never throw. Invalid UTF-8 is repaired.
  - The owner export leaves failure details out, like failure messages.
  - `toHaveFailedWith($code, ?array $details = null)` also compares the details.
  - `workflows:doctor` warns (`schema`) while the new columns are missing.
- Host JSON-schema extension prefixes. `workflows.schema.extension_prefixes` (for example `['x-acme-']`) lets step config schemas carry your own annotations beside `x-workflows-*`. Each prefix is `x-…-`; any other is refused as an `InvalidWorkflowsConfigurationException`.
- Translations (en, sk) for `invalid_failure_details` and `invalid_failure_details_list`.

### Changed

- `InstanceResource` `failure` and `StepRunResource` `error` always carry a `details` key (`null` when there are none).

### Upgrade

- Publish and run the additive migration `0009_add_failure_details_to_workflow_tables`, which adds two nullable `json` columns: `php artisan vendor:publish --tag=workflows-migrations`, then `php artisan migrate`. Until it runs, failures without details still record as before. A step that gives details needs the columns, and `workflows:doctor` warns while they are missing.

## 1.3.0 - 2026-11-15

### Added

- Per-owner subject fields. `SubjectTypeBuilder::dynamicFields(Closure(?Model $owner): iterable<FieldDefinition>)` adds fields per owner (a company's custom fields) beside the registered ones. Publish validation, run scopes, condition and `for_each` evaluation and the field picker (`Workflows::subjects()->export($key, $owner)`, new optional `$owner`) use the owner's fields, so one company's field validates for that company and is `unknown_field` for another or app-wide. A model reads its own dynamic fields through the new `Contracts\ResolvesWorkflowFields::resolveWorkflowField(FieldDefinition)`, else by path. Dynamic fields are read-only (`field_not_writable` for `set_field`), never shadow a registered field, and a resolver returning anything but valid fields throws `InvalidWorkflowsConfigurationException`. New: `SubjectTypeDefinition::forOwner()`, `hasDynamicFields()`, `FieldDefinition::$dynamic`.
- Approval exclusions. The `approval` step takes `exclude`, a party list (`triggered_by`, a `party` field such as the subject's creator, users, roles) of actors who may never decide. They go to approvals' `excluding()` (refused as deciders and delegates) and are dropped from every approver list, reassignments included; a list left empty fails `no_approvers`. Publish validates the list and refuses an approver list whose every party is excluded (`approvers_excluded`). Works with flat, staged and preset rounds. The graph builder writes it: `->approval(..., exclude: [Party::triggeredBy()])`.
- Notification contexts. `notify` steps and `notify` escalations pass the instance owner as the notifications-for-laravel context, so inbox items of a multi-tenant app are filed under the owner. `workflows.bridges.notifications.context` (`WORKFLOWS_NOTIFICATIONS_CONTEXT`): `owner` (default), `off`, or a class-string of the new `Contracts\ResolvesNotificationContext`. An owner whose key the notifications context columns can't hold is sent without a context.
- Paused owners. `workflows.owners.state` names a `Contracts\OwnerState` (`isPaused(Model $owner): bool`). While an owner is paused, `workflows:wake` leaves its due timers, retries, timeouts, condition polls and escalations pending (each fires once after the pause ends), its schedule slots are skipped and never replayed, and every start path (manual, emit, webhook, schedule, child) and a manual retry throw the new `OwnerPausedException` (`owner_paused`, HTTP 423). A `start_workflow` step that runs while its owner is paused is retried (new failure code `owner_paused`). `Workflows::owners()->isPaused($owner)`.
- Owner export. `Workflows::owners()->export($owner)` (`Actions\Owners\ExportOwnerAction`) returns an `OwnerExport` (`roundly.workflows.owner-export/v1`): every definition of the owner, deleted ones included, with every version as a template payload (`templates()` imports back with `versions()->import()`), and a `RunSummary` of every instance it owns — status, trigger, timestamps, subject and starter references, parent, failure code and each step's outcome. No inputs, outputs, payloads, failure messages or class names. New DTOs `OwnerExport`, `ExportedDefinition`, `ExportedVersion`, `RunSummary`; new accessor `Handles\OwnersAccessor` (`Workflows::owners()`).
- Translations (en, sk) for `approvers_excluded`, `owner_paused` (exception and failure).

### Changed

- With notifications-for-laravel installed, `notify` steps and escalations now file inbox items under the instance owner by default (before: no context). Set `WORKFLOWS_NOTIFICATIONS_CONTEXT=off` to keep the 1.2 behaviour.
- approvals-for-laravel is now required at `>=2.2` when installed (`conflict <2.2`, for `excluding()`). Its additive `0008_add_decision_guards_to_approvals_tables` migration must run before you publish an approval step with `exclude`; rounds without it never write those columns.

## 1.2.1 - 2026-11-11

### Changed

- Maintenance: the PostgreSQL and MySQL CI legs now run the suite under every `primary_key_type` (`bigint`, `uuid`, `ulid`), and the migrations are applied on both engines under each.

### Fixed

- A fresh `php artisan migrate` with `workflows.primary_key_type` set to `uuid` or `ulid` on PostgreSQL no longer fails in `create_workflow_instances_table` with `SQLSTATE[42830]: there is no unique constraint matching given keys for referenced table "workflow_instances"`. The migration now creates the primary key before the `parent_instance_id` foreign key that points back at the table. `bigint` ids and MySQL were not affected.
  **Already published the migrations?** Your copy in `database/migrations` is the broken one. Copy the fixed file over it and keep your file's name: `cp vendor/roundly-consulting/workflows-for-laravel/database/migrations/0003_create_workflow_instances_table.php database/migrations/<timestamp>_create_workflow_instances_table.php`. Then run `php artisan migrate`. Don't fix it with `vendor:publish --tag=workflows-migrations`: your copy no longer matches the package file, so it would publish a second copy with a new timestamp. If you already moved the self-reference into its own `Schema::table()` call, keep it; the schema is the same. Details are in the upgrade notes of the [documentation](https://roundly-consulting.com/open-source/docs/workflows-for-laravel).

## 1.2.0 - 2026-11-08

### Added

- A webhooks-for-laravel bridge, loaded when that package is installed:
  - **Inbound.** A webhook trigger can name an inbound endpoint (`{trigger: "webhook", endpoint: <endpoint id>}`). Point that endpoint at the `workflows` handler (`Webhooks::for($team)->inbound()->create(handler: 'workflows')`) and every verified delivery starts the workflow, with the delivery id as its idempotency key — a sender retry or a webhooks replay returns the first instance and never runs the workflow again. The endpoint's owner must be the workflow's owner (both app-level counts too), else the delivery is refused as `owner_mismatch`. The trigger needs no `idempotency` setting, its `subject` lookup works as before, and one active workflow per owner may name an endpoint (`webhook_endpoint_taken`).
  - The handler alias is registered at boot. Rename it, or switch it off with null, false or `off`, in the new `workflows.bridges.webhooks.handler` key (`WORKFLOWS_WEBHOOKS_HANDLER`). A host's own `webhooks.handlers.workflows` mapping wins.
  - **Outbound.** The `webhook` step now delivers through webhooks-for-laravel when no `DeliversWebhooks` adapter is bound. It finds the endpoint in the workflow owner's scope (an app-level workflow finds owner-less endpoints only) and queues one delivery per visit, idempotent on the step key, so a retry never queues a second one. The step completes `queued` with the delivery's `msg_` id as output `delivery`. Publish checks the event against the webhooks event type rule (`^[a-z0-9_]+(\.[a-z0-9_]+)*$`, at most 100 characters, no trailing newline), else `invalid_config` at `/event`, and against its `outbound.event_types` allow-list when one is set, else `unknown_webhook_event`.
  - Failure codes `endpoint_not_found` (missing, malformed or another owner's endpoint), `endpoint_not_accepting:disabled|not_subscribed`, `invalid_event_type` and `payload_too_large`, none retried automatically. An operator can retry `endpoint_not_accepting` after re-enabling the endpoint.
  - The graph builder writes both: `Trigger::webhook(endpoint: $id)` and `->webhook($id, $endpoint, $event, $payload)`.
  - `Workflows::triggers()->delivery(WebhookDelivery)` is the start call the handler makes. The fake records it, with `assertWebhookDeliveryReceived()` / `assertWebhookDeliveryNotReceived()`.
  - `workflows:doctor` fails an endpoint trigger once webhooks-for-laravel is gone, and warns when the handler alias is off.

## 1.1.0 - 2026-11-08

### Changed

- A manual retry (`Workflows::instances()->retry()`, `workflows:retry`) of a step whose `resume()` failed now resumes it again with the signal it received and the state it waited with, like the automatic retry already did — the event that already arrived is not waited for again. A step whose `handle()` failed still runs `handle()` again.

### Fixed

- `Workflows::emit()` no longer stops at the first matching definition that refuses to start (an `on_behalf_of` definition emitted without a user, one retired meanwhile): the other definitions still start, the waits on the event are still resumed, and the refusal is returned in the new `EmitResult::$failed` list (`EmitFailure` with the definition key and the exception). A mapped Laravel event reports the refusal to the exception handler instead of failing the host's request.
- A `start_workflow` step (with or without `wait`) and a `start_workflow` escalation action no longer treat a child the start-rate limit refused as started: the step or escalation fails retryably with `child_not_started` and retries with backoff, starting the child once the window has room. Before, the step completed with `started` (or took `failed` with `wait: true`) and the escalation was marked fired, while the child never ran.
- A team-owned `for_each` schedule now reads its subjects and evaluates `where` inside the owner's context (`Teams::runAs()`), like the webhook subject lookup. `workflows:wake` runs with no team context, so a team-scoped subject model found no subjects (`teams.scoping.without_context = empty`) or aborted the wake pass (`throw`).
- Under `Workflows::fake()`, `emit()` now refuses the event keys the real emit refuses (an internal `@` key, a malformed key such as `Order Placed`) with `InvalidEventKeyException` and records nothing — the fake and the real code share one key check — so `assertEmitted()` no longer passes for an emit that would throw in production.
- `Workflows::wake($now)` now runs the whole pass at `$now`: it reclaims what has expired at `$now`, stamps its claims with `$now`, and a retry it fires runs in that pass. Before, a retry due before `$now` but after the real clock was marked fired while its attempt stayed queued until real time caught up. (`workflows:wake` passes no time and is unaffected.)
- The README example now runs on a fresh install: the Installation installs `roundly-consulting/approvals-for-laravel` (and publishes its migrations) for the example's approval step, says to raise the queue connection's `retry_after` above the 570-second step job timeout (`DB_QUEUE_RETRY_AFTER=600` for Laravel's default `database` queue, which `workflows:doctor` otherwise fails), and the example's status comment reads `Running` (a queue worker takes it on to the approval step) instead of `Waiting`.

## 1.0.0 - 2026-11-08

Initial public release.

### Added

- Workflow definitions stored as versioned JSON graphs: drafts with optimistic checksums, publish, retire, activate, restore, version diffs and portable templates with id remapping and owner-specific review flags.
- Definitions kept as files: `Workflows::definitions()->sync()` and `workflows:sync` create, draft and (with `--publish`) publish definitions from JSON files in the template envelope — unchanged files do nothing, nothing is retired, untracked definitions are reported, `--dry` writes nothing — and `workflows:export` writes them; `workflows:validate --file` checks one without a definition.
- A fluent graph builder (`Workflows::graph()` with `When`, `Party`, `After`, `Ref`, `Trigger`, `Input`, `Stage` and `Escalate`) that writes the same JSON document; every method taking a graph also takes the builder.
- A published JSON Schema for the graph and the template, a step catalogue with per-type config schemas, and registered subject types with typed fields.
- Graph validation with machine-readable codes: reachability, cycles, limits, config schemas, field and party references, calendars, trigger forms and missing adapters; an unlabelled edge stands for `next` only, so a node with any other outcome must name it (`outcome_label_required`); a cycle is legal only through a loop's `continue` edge or a delay of a positive `for` (`cycle_without_breaker`).
- Triggers: manual (with validated input or a form), app events (`Workflows::emit()` and Laravel events mapped in config or in code with `Workflows::triggers()->map()` / `->listen()`, with a payload and an idempotency key), schedules (cron or presets, also once per matching subject with `for_each`) and an opt-in signed inbound webhook route.
- Built-in steps: condition, branch, set_field, transition, delay, wait (event — optionally filtered by its payload with `where` — condition, timeout), loop, start_workflow and end; host step types through one `StepType` class, with `ConfigSchema` to write their config schema from the supported keywords only, `StepContext::once()` for exactly-once effects and `recall()` to read one back in a `cancel()` clean-up; cancelling an instance cleans up after its live step whatever its attempt is doing, and cancels a child a `start_workflow` step started.
- A durable engine: step runs per attempt, waits as rows, leases, retries with backoff and a stable idempotency key (a failed resume is retried as a resume with the same signal), `once()` effect records, queue jobs or an inline runner, and `workflows:wake` for timers, retries, timeouts, polls, escalations and schedules — it also delivers again a claimed event whose resume job was lost, re-pushes a lost probe, and holds a signal that lands while its step runs until the step waits again.
- Limits on steps per instance, nesting depth and starts per definition per minute; a start the rate limit refuses comes back `refused` (`StartResult::wasRefused()`, 429 with `Retry-After` on the webhook route) and leaves its idempotency key free, so the sender can send it again.
- Business time: weekday and opening-hours calendars (opening-hours does the arithmetic itself), business-day delays and expiries, DST-safe.
- Timezone-safe dates: a `date` field or input stored at midnight keeps its calendar day in any version timezone (conditions, `between`, `for_each.where`, dry runs and `delay {until_field}`); a datetime compares as an instant.
- Escalations per waiting step: notify, reassign and start_workflow, timed in business time. A reassign hands a named open stage of a staged approval round to the new approvers in place — decisions already made keep counting and the round keeps its expiry — and replaces a flat round or an unnamed stage with a new round.
- Errors a developer can act on: an invalid-graph message lists its first problems, an unknown definition says which scope it was looked up in, an unknown step type, subject type or calendar suggests the closest registered key (or names the package a bridged step needs), and every exception adds its code and key to the log context.
- Typed failure codes: the `FailureCode` enum (every code the engine, built-ins and bridges write, each with an English and Slovak message), `WorkflowInstance::failure()` and `StepRun::error()`; host step codes stay plain strings.
- Dry runs that write nothing (with an opt-in log) and show each step's resolved input: one path, or `->explore()` for every branch an assumed outcome could take.
- A per-node run overlay and the step log, where every attempt records its input: the node config with each value reference resolved, models as `{id, type}`, capped by `workflows.steps_input.max_bytes`.
- Condition waits re-check a subject after an update only when the update changed a registered field (or a belongs-to field's foreign key), so ordinary saves add no query.
- Owners and teams: per-owner definitions, owner-scoped instances run in the owner's context, role and membership checks.
- An authorization hook (`Contracts\AuthorizesSteps`, `workflows.authorization.authorizer`) called before every side-effect step and every escalation action — also when the type names no ability, which the default `GateStepAuthorizer` allows and a host's own hook decides.
- Bridges, each optional: approvals, lifecycle (opt-in: every lifecycle transition emits `lifecycle.<lifecycle>.<transition>`, `workflows.bridges.lifecycle.emit_transitions`), notifications, opening hours, forms and teams.
- HTTP resources with swappable owner, subject and user reference resources — no class names over the wire; `Workflows::instances()->detail()` loads an instance's step log, pending waits and pending escalations in a fixed number of queries for `InstanceResource` (`WaitResource`, `EscalationResource`).
- `Workflows` facade, injectable `WorkflowsManager`, actions, and a record-only `Workflows::fake()`: non-null return types throughout, faked mutations return unsaved stand-ins, and every recorded operation has an assertion and its negative (`assertCreated`, `assertEdited`, `assertPublished`, `assertWebhookRotated`, `assertTouched($subject)`, `assertNothingRecorded`, …), plus Pest expectations and the `InteractsWithWorkflows` test helpers: drain the queue, travel and wake, and `fakeStep()` to script a step type's result (the engine, waits, escalations and authorization still run) with `assertStepRan()` / `assertStepNotRan()`.
- Commands: `workflows:install`, `wake`, `prune`, `catalogue`, `validate`, `retry`, `cancel`, `sync`, `export`, `list` (filter by status, definition and owner), `show` (status, path, step log, pending waits, next escalation; `--json`), `make:workflow-step` (a host step type with its config schema) and `doctor` (`--json` for CI and health checks, `--strict` to fail on warnings; it checks the installation, every host config schema, active versions — unregistered step types, missing adapters and calendars, opening-hours owners, condition waits on subjects without `HasWorkflows` — event mappings, stuck instances, the wake backlog and the last day's failures).
- English and Slovak translations.
- The optional bridges need approvals-for-laravel and opening-hours-for-laravel 2.1 or newer (declared as conflicts with older versions).
