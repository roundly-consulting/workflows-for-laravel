<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Crypto\Facades\Crypto;
use RoundlyConsulting\Workflows\Exceptions\InvalidTriggerInputException;
use RoundlyConsulting\Workflows\Facades\Workflows;
use RoundlyConsulting\Workflows\Graph\Canonicalizer;
use RoundlyConsulting\Workflows\Http\Resources\CatalogueEntryResource;
use RoundlyConsulting\Workflows\Http\Resources\DryRunResultResource;
use RoundlyConsulting\Workflows\Http\Resources\InstanceResource;
use RoundlyConsulting\Workflows\Http\Resources\TemplateResource;
use RoundlyConsulting\Workflows\Support\Durations;
use RoundlyConsulting\Workflows\Support\FailureDetails;
use RoundlyConsulting\Workflows\Support\Schedule\CronExpression;
use RoundlyConsulting\Workflows\Support\Schema\GraphSchema;
use RoundlyConsulting\Workflows\Support\Schema\SharedDefinitions;
use RoundlyConsulting\Workflows\Support\TriggerInputs;

/*
 * The contract fixtures the Rust twin (workflows-for-rust-laravel) copies byte-identical: the
 * SQLite schema, the graph/template/definitions JSON schemas, canonical encodings and checksums,
 * idempotency digests, cron and duration vectors and failure-details normalisation. Run with
 * WORKFLOWS_WRITE_CONTRACT=1 to rewrite them.
 */

function workflowsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('WORKFLOWS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function workflowsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
}

/**
 * A stored row with its JSON columns decoded (MySQL/PostgreSQL reorder keys, so the twin compares
 * content) and its generated ids replaced by placeholders.
 *
 * @param  array<string, mixed>  $row
 * @return array<string, mixed>
 */
function workflowsContractRow(array $row): array
{
    return array_map(static function (mixed $value): mixed {
        if (! is_string($value)) {
            return $value;
        }

        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $value) === 1) {
            return '<ulid>';
        }

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) === 1) {
            return '<uuid>';
        }

        if (str_starts_with($value, 'wf:')) {
            return (string) preg_replace('/^wf:[0-9a-z]{26}:/', 'wf:<ulid>:', $value);
        }

        if (str_starts_with($value, '{') || str_starts_with($value, '[')) {
            $decoded = json_decode($value, true);

            return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
        }

        return $value;
    }, $row);
}

/**
 * @return array<string, list<array<string, mixed>>>
 */
function workflowsContractRows(): array
{
    $tables = [];

    foreach (['workflow_instances', 'workflow_step_runs', 'workflow_waits', 'workflow_escalations', 'workflow_idempotency_keys'] as $table) {
        $tables[$table] = DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => workflowsContractRow((array) $row))->all();
    }

    return $tables;
}

it('matches the stored state and resources contract fixtures', function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The stored-state fixture comes from SQLite.');
    }

    CarbonImmutable::setTestNow('2026-11-08 10:00:00');
    published('flow', escalatingWait());
    $document = document();
    $instance = Workflows::start('flow', $document)->idempotencyKey('order-7')->dispatch()->instance ?? throw new LogicException;
    $request = Request::create('/');
    $waiting = workflowsContractRows();
    $detail = workflowsContractRow((new InstanceResource(Workflows::instances()->detail($instance)))->resolve($request));

    CarbonImmutable::setTestNow('2026-11-08 11:30:00');
    Workflows::signal('doc.signed', $document, ['by' => 'Ada']);
    $instance = $instance->fresh() ?? throw new LogicException;

    workflowsContract('stored-state.json', workflowsContractJson(['waiting' => $waiting, 'completed' => workflowsContractRows()]));
    workflowsContract('resources.json', workflowsContractJson([
        'waiting' => $detail,
        'completed' => workflowsContractRow((new InstanceResource(Workflows::instances()->detail($instance)))->resolve($request)),
    ]));

    CarbonImmutable::setTestNow();
});

it('matches the catalogue, template and dry run contract fixtures', function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite') {
        // MySQL's json column hands stored graphs back with its own key order.
        $this->markTestSkipped('The template fixture comes from SQLite.');
    }

    CarbonImmutable::setTestNow('2026-11-08 10:00:00');
    $acme = company('Acme');
    published('helper', graph([node('start', 'trigger', ['trigger' => 'manual']), node('done', 'end')], [['start', 'done']]), $acme);
    published('review', reviewGraph(7), $acme);
    published('flow', graph([
        node('start', 'trigger', ['trigger' => 'manual']),
        node('task', 'acme.create_task', ['title' => 'Order']),
        node('done', 'end'),
    ], [['start', 'task'], ['task', 'done']]), null, null);
    $request = Request::create('/');
    $catalogue = array_map(static fn ($entry): array => (new CatalogueEntryResource($entry))->resolve($request), Workflows::catalogue()->export()->types);

    workflowsContract('catalogue.json', workflowsContractJson($catalogue));
    workflowsContract('template.json', workflowsContractJson((new TemplateResource(Workflows::definition('review', $acme)->export()))->resolve($request)));
    workflowsContract('dry-run.json', workflowsContractJson((new DryRunResultResource(Workflows::definition('flow')->dryRun()->run()))->resolve($request)));

    CarbonImmutable::setTestNow();
});

it('matches the schema contract fixture', function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema fixture comes from SQLite.');
    }

    $tables = [];

    foreach (['workflow_definitions', 'workflow_versions', 'workflow_instances', 'workflow_step_runs', 'workflow_waits', 'workflow_escalations', 'workflow_idempotency_keys', 'workflow_dry_runs'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    workflowsContract('schema.sqlite.json', workflowsContractJson($tables));
});

it('matches the json schema contract fixtures', function (): void {
    workflowsContract('graph-schema.json', workflowsContractJson(GraphSchema::graph()));
    workflowsContract('template-schema.json', workflowsContractJson(GraphSchema::template()));
    workflowsContract('definitions-schema.json', workflowsContractJson(SharedDefinitions::all()));
});

it('matches the checksum contract fixture', function (): void {
    $values = [
        'scalars' => ['b' => 1, 'a' => 'text', 'c' => true, 'd' => null, 'e' => 1.5],
        'nested' => ['z' => ['y' => [3, 2, 1], 'x' => ['b' => 2, 'a' => 1]], 'a' => []],
        'unicode' => ['name' => 'Schválenie – €', 'path' => 'a/b'],
        'float' => ['amount' => 10.0, 'rate' => 0.1],
        'graph' => [
            'schema' => 'roundly.workflows.graph/v1',
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger', 'config' => ['trigger' => 'manual']],
                ['id' => 'done', 'type' => 'end', 'config' => []],
            ],
            'edges' => [['from' => 'start', 'to' => 'done', 'outcome' => 'next']],
        ],
    ];

    $vectors = [];

    $values['exponents'] = ['tiny' => 1.0e-7, 'small' => 1.0e-5, 'fixed' => 1.0e15, 'big' => 1.0e17, 'huge' => 1.0e20, 'negative_zero' => -0.0, 'digits' => 1.5e-5];

    foreach ($values as $name => $value) {
        $vectors[] = ['name' => $name, 'value' => $value, 'encoded' => Canonicalizer::encode($value), 'checksum' => Canonicalizer::checksum($value)];
    }

    // Objects keyed 0..n-1: PHP decodes them to arrays. One keyed 0..n-1 in order is a list; any
    // other is sorted as strings, and a sorted run of 0..n-1 encodes as a list too (eleven keys
    // out of order sort "0", "1", "10", … and stay an object).
    $json = '{"z":{"1":"b","0":"a"},"a":{"0":1,"2":3},"m":{"0":0,"1":1,"2":2,"3":3,"4":4,"5":5,"6":6,"7":7,"8":8,"9":9,"10":10},"o":{"1":1,"0":0,"2":2,"3":3,"4":4,"5":5,"6":6,"7":7,"8":8,"9":9,"10":10}}';
    $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $vectors[] = ['name' => 'keyed_lists', 'value' => json_decode($json, false, 512, JSON_THROW_ON_ERROR), 'encoded' => Canonicalizer::encode($decoded), 'checksum' => Canonicalizer::checksum($decoded)];

    workflowsContract('checksums.json', workflowsContractJson($vectors));
});

it('matches the digests contract fixture', function (): void {
    $vectors = [];

    foreach ([[1, 'order-7'], [42, 'Ünïcode key'], [7, '']] as [$definition, $key]) {
        $vectors[] = ['kind' => 'start', 'definition_id' => $definition, 'key' => $key, 'digest' => Crypto::digest()->hex($definition.'|'.$key)];
    }

    foreach ([['wf:9:approve:1', 'round'], ['wf:9:notify:2', 'delivery']] as [$stepKey, $name]) {
        $vectors[] = ['kind' => 'effect', 'step_key' => $stepKey, 'name' => $name, 'digest' => Crypto::digest()->hex($stepKey.'|'.$name)];
    }

    workflowsContract('digests.json', workflowsContractJson($vectors));
});

it('matches the cron contract fixture', function (): void {
    $after = CarbonImmutable::parse('2026-03-28 22:30:00', 'Europe/Bratislava');
    $vectors = [];

    foreach (['* * * * *', '0 9 * * 1-5', '*/15 8-18 * * *', '30 2 * * *', '0 0 1 * *', '0 0 29 2 *', '0 12 * * 0,6', 'bad', '60 * * * *', '* * 31 2 *'] as $expression) {
        $valid = CronExpression::isValid($expression);
        $next = $valid ? CronExpression::parse($expression)->nextAfter($after) : null;
        $vectors[] = ['expression' => $expression, 'valid' => $valid, 'next' => $next?->toIso8601String()];
    }

    workflowsContract('cron.json', workflowsContractJson(['after' => $after->toIso8601String(), 'vectors' => $vectors]));
});

it('matches the durations contract fixture', function (): void {
    $from = CarbonImmutable::parse('2026-10-24 20:00:00', 'UTC');
    $vectors = [];

    foreach ([
        'PT90M', 'P1D', 'P1M', 'bad',
        ['amount' => 2, 'unit' => 'hours'],
        ['amount' => 1, 'unit' => 'days'],
        ['amount' => 1, 'unit' => 'months'],
        ['amount' => 2, 'unit' => 'business_days'],
        ['amount' => 3, 'unit' => 'business_hours'],
        ['amount' => 1, 'unit' => 'fortnights'],
    ] as $value) {
        $duration = Durations::parse($value);
        $vectors[] = [
            'value' => $value,
            'valid' => $duration !== null,
            'at' => $duration === null ? null : Durations::add($duration, $from, 'Europe/Bratislava')->toIso8601String(),
        ];
    }

    workflowsContract('durations.json', workflowsContractJson(['from' => $from->toIso8601String(), 'timezone' => 'Europe/Bratislava', 'vectors' => $vectors]));
});

it('matches the failure details contract fixture', function (): void {
    $vectors = [];

    foreach ([
        null,
        [],
        ['status' => 503, 'service' => 'billing'],
        ['password' => 'hunter2', 'api_key' => 'k', 'nested' => ['token' => 't', 'ok' => 1]],
        ['list' => [1, 2, 3], 'flag' => true, 'none' => null],
    ] as $details) {
        $vectors[] = ['details' => $details, 'normalised' => FailureDetails::normalise($details)];
    }

    workflowsContract('failure-details.json', workflowsContractJson($vectors));
});

it('matches the trigger inputs contract fixture', function (): void {
    $trigger = ['trigger' => 'manual', 'inputs' => [
        ['name' => 'title', 'type' => 'string', 'required' => true, 'rules' => ['max:5']],
        ['name' => 'count', 'type' => 'integer', 'rules' => ['min:2', 'max:9']],
        ['name' => 'amount', 'type' => 'decimal', 'rules' => ['max:10']],
        ['name' => 'urgent', 'type' => 'boolean'],
        ['name' => 'due_on', 'type' => 'date'],
        ['name' => 'at', 'type' => 'datetime'],
        ['name' => 'tags', 'type' => 'list', 'rules' => ['max:2']],
        ['name' => 'priority', 'type' => 'enum', 'options' => ['low', 'high', 3]],
        ['name' => 'level', 'type' => 'string', 'options' => ['a', 'b']],
        ['name' => 'mail', 'type' => 'string', 'rules' => ['email', 'regex:/x/']],
        ['name' => 'site', 'type' => 'string', 'rules' => ['url']],
        ['name' => 'note', 'type' => 'text', 'rules' => ['min:3']],
        ['name' => 'kind', 'type' => 'unknown'],
        ['type' => 'string'],
    ]];
    $vectors = [];

    foreach ([
        [],
        ['title' => 'Ok'],
        ['title' => '   '],
        ['title' => 'Too long'],
        ['title' => 12],
        ['title' => 'Ok', 'count' => '5', 'amount' => '9.5', 'urgent' => '1', 'due_on' => '2026-11-09', 'at' => '2026-11-09 10:00', 'tags' => ['a'], 'priority' => 'low', 'level' => 'a', 'mail' => 'a@b.c', 'site' => 'https://example.com/x', 'note' => 'abc', 'kind' => 'x', 'extra' => 'dropped'],
        ['title' => 'Ok', 'count' => 1, 'amount' => 11, 'urgent' => 'yes', 'due_on' => 'soon', 'at' => '', 'tags' => ['a', 'b', 'c'], 'priority' => 'mid', 'level' => 'c', 'mail' => 'nope', 'site' => 'example', 'note' => 'ab'],
        ['title' => 'Ok', 'count' => 1.5, 'amount' => 'abc', 'urgent' => 2, 'tags' => 'a', 'priority' => 3, 'level' => ['a'], 'note' => 5],
        ['title' => 'Ok', 'count' => '07', 'amount' => ' 1e1', 'urgent' => false, 'priority' => '3', 'mail' => null, 'site' => 'ftp://host:21/p?q#f'],
        ['title' => 'Ok', 'count' => true, 'amount' => '0x1A', 'urgent' => 0, 'due_on' => 20261109, 'note' => '  a  '],
        ['title' => ['x'], 'count' => '+3', 'amount' => '1_000', 'tags' => [], 'site' => 'http://[::1]:8080/'],
        ['title' => 'Ok', 'count' => 1.0e15, 'mail' => 'a..x@c.com', 'site' => 'javascript://x/%0aalert(1)'],
        ['title' => 'Ok', 'mail' => '<script>x</script>@x', 'site' => 'foo://bar'],
        ['title' => 'Ok', 'mail' => '"a x"@c.com', 'site' => 'http://exa_mple.com'],
    ] as $input) {
        try {
            $vectors[] = ['input' => $input, 'validated' => TriggerInputs::validate($trigger, $input), 'errors' => null];
        } catch (InvalidTriggerInputException $exception) {
            $vectors[] = ['input' => $input, 'validated' => null, 'errors' => $exception->errors()];
        }
    }

    workflowsContract('trigger-inputs.json', workflowsContractJson(['trigger' => $trigger, 'vectors' => $vectors]));
});
