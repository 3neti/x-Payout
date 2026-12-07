<?php

use App\Deployment\Cloud\LaravelCloudAdapterException;
use App\Deployment\Cloud\LaravelCloudClient;
use App\Deployment\Cloud\LaravelCloudIssuanceQueueCoverage;
use App\Deployment\Cloud\LaravelCloudManagedSecretTransport;
use App\Deployment\Cloud\LaravelCloudResourceDiscovery;
use App\Deployment\Controller\ContinuousDeploymentException;
use App\Deployment\Support\CommandExecutor;
use App\Deployment\Support\CommandResult;

function fakeCloudExecutor(array $responses): CommandExecutor
{
    return new class($responses) implements CommandExecutor
    {
        public array $calls = [];

        public function __construct(private array $responses) {}

        public function run(array $command, ?string $input = null): CommandResult
        {
            $this->calls[] = ['command' => $command, 'input' => $input];
            $operation = $command[1] ?? '';
            $payload = $this->responses[$operation] ?? null;

            if ($payload instanceof Closure) {
                $payload = $payload($command);
            }

            if ($payload === null) {
                return new CommandResult(1, '', 'unexpected fake command');
            }

            return new CommandResult(0, json_encode($payload, JSON_THROW_ON_ERROR), '');
        }
    };
}

function cloudDiscoveryProfile(): array
{
    return [
        'identity' => ['id' => '01M420J9JMF2FFBN1PE6JADZCA', 'display_name' => 'x-PayOut'],
        'release' => ['repository' => '3neti/x-Payout'],
        'runtime' => ['APP_ENV' => 'production'],
        'public' => ['canonical_url' => 'https://payout.disburse.cash'],
    ];
}

function completeCloudResponses(): array
{
    return [
        'application:list' => [[
            'id' => 'app-one',
            'name' => 'x-PayOut',
            'repositoryFullName' => '3neti/x-Payout',
        ]],
        'environment:list' => [[
            'id' => 'env-one',
            'name' => 'production',
            'databaseSchemaId' => 'database-one',
            'cacheId' => 'cache-one',
        ]],
        'instance:list' => [['id' => 'instance-one', 'name' => 'App', 'type' => 'app', 'isDefault' => null]],
        'database-cluster:list' => [[
            'id' => 'cluster-one',
            'schemas' => [['id' => 'database-one']],
        ]],
        'cache:list' => [['id' => 'cache-one']],
        'background-process:list' => [[
            'id' => 'worker-one',
            'command' => 'php artisan queue:work --queue=x-change-funding',
        ]],
        'domain:list' => [['id' => 'domain-one', 'name' => 'payout.disburse.cash']],
        'environment-secret:list' => [
            ['id' => 'secret-netbank', 'key' => 'NETBANK_CLIENT_SECRET'],
        ],
    ];
}

it('rediscovers one complete Laravel Cloud resource set using official list commands', function (): void {
    $executor = fakeCloudExecutor(completeCloudResponses());
    $discovered = (new LaravelCloudResourceDiscovery(new LaravelCloudClient($executor)))
        ->discover(cloudDiscoveryProfile());

    expect($discovered)->toBe([
        'resources' => [
            'application_id' => 'app-one',
            'cache_id' => 'cache-one',
            'database_cluster_id' => 'cluster-one',
            'database_id' => 'database-one',
            'domain_id' => 'domain-one',
            'environment_id' => 'env-one',
            'instance_id' => 'instance-one',
            'worker_process_id' => 'worker-one',
        ],
        'managed_secret_ids' => ['NETBANK_CLIENT_SECRET' => 'secret-netbank'],
        'missing' => [],
    ]);

    foreach ($executor->calls as $call) {
        expect(array_slice($call['command'], -2))->toBe(['--json', '-n']);
    }
});

it('recovers detached foundation resources by current or legacy stable name', function (string $clusterName, string $cacheName): void {
    $responses = completeCloudResponses();
    $responses['environment:list'][0]['databaseSchemaId'] = null;
    $responses['environment:list'][0]['cacheId'] = null;
    $responses['database-cluster:list'][0]['name'] = $clusterName;
    $responses['database-cluster:list'][0]['schemas'][0]['name'] = 'x_payout';
    $responses['cache:list'][0]['name'] = $cacheName;

    $discovered = (new LaravelCloudResourceDiscovery(new LaravelCloudClient(fakeCloudExecutor($responses))))
        ->discover(cloudDiscoveryProfile());

    expect($discovered['resources'])
        ->toMatchArray([
            'database_cluster_id' => 'cluster-one',
            'database_id' => 'database-one',
            'cache_id' => 'cache-one',
        ])
        ->and($discovered['missing'])->not->toContain(
            'database_cluster_id',
            'database_id',
            'cache_id',
        );
})->with([
    'corrected normalized names' => [
        '01m420j9jmf2ffbn1pe6jadzca-production',
        '01m420j9jmf2ffbn1pe6jadzca-production',
    ],
    'previously emitted names' => [
        '01M420J9JMF2FFBN1PE6JADZCA-production',
        '01M420J9JMF2FFBN1PE6JADZCA-production',
    ],
]);

it('fails closed when detached foundation identity is ambiguous', function (string $resource): void {
    $responses = completeCloudResponses();
    $responses['environment:list'][0]['databaseSchemaId'] = null;
    $responses['environment:list'][0]['cacheId'] = null;
    $responses['database-cluster:list'][0]['name'] = '01m420j9jmf2ffbn1pe6jadzca-production';
    $responses['database-cluster:list'][0]['schemas'][0]['name'] = 'x_payout';
    $responses['cache:list'][0]['name'] = '01m420j9jmf2ffbn1pe6jadzca-production';

    if ($resource === 'database') {
        $responses['database-cluster:list'][] = array_merge(
            $responses['database-cluster:list'][0],
            ['id' => 'cluster-two', 'name' => '01M420J9JMF2FFBN1PE6JADZCA-production'],
        );
    } else {
        $responses['cache:list'][] = [
            'id' => 'cache-two',
            'name' => '01M420J9JMF2FFBN1PE6JADZCA-production',
        ];
    }

    expect(fn () => (new LaravelCloudResourceDiscovery(new LaravelCloudClient(fakeCloudExecutor($responses))))
        ->discover(cloudDiscoveryProfile()))
        ->toThrow(LaravelCloudAdapterException::class, "detached {$resource}");
})->with(['database', 'cache']);

it('returns a missing plan for an absent foundation and fails on ambiguous identity', function (): void {
    $missing = new LaravelCloudResourceDiscovery(new LaravelCloudClient(fakeCloudExecutor([
        'application:list' => [],
    ])));

    expect($missing->discover(cloudDiscoveryProfile())['missing'])
        ->toContain('application_id', 'environment_id', 'domain_id');

    $responses = completeCloudResponses();
    $responses['application:list'][] = array_merge($responses['application:list'][0], ['id' => 'app-two']);
    $ambiguous = new LaravelCloudResourceDiscovery(new LaravelCloudClient(fakeCloudExecutor($responses)));

    expect(fn () => $ambiguous->discover(cloudDiscoveryProfile()))
        ->toThrow(LaravelCloudAdapterException::class, 'application discovery is ambiguous');
});

it('pipes secret values to the official Cloud commands and never places them in arguments', function (): void {
    $executor = fakeCloudExecutor([
        'environment-secret:list' => [['id' => 'secret-existing', 'key' => 'EXISTING']],
        'secret:list' => [['id' => 'secret-existing', 'key' => 'EXISTING']],
        'secret:create' => ['id' => 'secret-created'],
        'secret:update' => ['id' => 'secret-existing'],
        'environment-secret:attach' => ['id' => 'env-one'],
    ]);
    $transport = new LaravelCloudManagedSecretTransport(new LaravelCloudClient($executor));

    expect($transport->attached('env-one'))->toBe(['EXISTING' => ['secret-existing']])
        ->and($transport->available())->toBe(['EXISTING' => ['secret-existing']])
        ->and($transport->create('CREATED', 'private-create-value'))->toBe('secret-created');
    $transport->rotate('secret-existing', 'private-rotate-value');
    $transport->attach('env-one', 'secret-created');

    $serializedCommands = json_encode(array_column($executor->calls, 'command'), JSON_THROW_ON_ERROR);

    expect($serializedCommands)
        ->not->toContain('private-create-value', 'private-rotate-value')
        ->and($executor->calls[2]['input'])->toBe('private-create-value')
        ->and($executor->calls[3]['input'])->toBe('private-rotate-value')
        ->and($executor->calls[2]['command'])->toContain('secret:create', '--name=CREATED', '--json', '-n')
        ->and($executor->calls[3]['command'])->toContain('secret:update', 'secret-existing', '--force');
});

it('requires coverage of each configured issuance queue on the deployed connection', function (): void {
    $runtime = ['connection' => 'redis', 'on_demand' => 'issuance', 'reserve' => 'reserve'];
    $executor = fakeCloudExecutor([
        'instance:list' => [
            ['id' => 'app'],
            ['id' => 'workers'],
        ],
        'background-process:list' => fn (array $command): array => $command[2] === 'app'
            ? [['type' => 'worker', 'processes' => 1, 'queue' => 'funding, issuance', 'connection' => 'redis']]
            : [['type' => 'worker', 'processes' => 1, 'queue' => 'reserve']],
    ]);
    $coverage = new LaravelCloudIssuanceQueueCoverage(new LaravelCloudClient($executor));

    expect($coverage->check('env-one', $runtime))->toBe([
        'connection' => 'redis',
        'queues' => ['issuance', 'reserve'],
    ]);
});

it('fails coverage for the funding-only incident, wrong connections and paused workers', function (): void {
    $executor = fakeCloudExecutor([
        'instance:list' => [['id' => 'app'], ['id' => 'paused', 'paused' => true]],
        'background-process:list' => [
            ['type' => 'worker', 'processes' => 1, 'queue' => 'x-change-funding', 'connection' => 'redis'],
            ['type' => 'worker', 'processes' => 1, 'queue' => 'x-change-issuance', 'connection' => 'database'],
            ['type' => 'worker', 'processes' => 0, 'queue' => 'x-change-issuance', 'connection' => 'redis'],
        ],
    ]);
    $coverage = new LaravelCloudIssuanceQueueCoverage(new LaravelCloudClient($executor));

    expect(fn () => $coverage->check('env-one', [
        'connection' => 'redis',
        'on_demand' => 'x-change-issuance',
        'reserve' => 'x-change-issuance',
    ]))->toThrow(ContinuousDeploymentException::class, 'missing on [redis] for [x-change-issuance]');
    expect(fn () => $coverage->check('env-one', []))
        ->toThrow(ContinuousDeploymentException::class, 'Could not determine');
});
