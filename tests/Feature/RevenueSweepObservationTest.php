<?php

use App\Providers\AppServiceProvider;

it('scopes the observation policy to the configured escrow direction', function (?string $from, string $source, string $destination, string $expectedMode): void {
    config()->set('revenue_sweep_observation.account_pair_sha256', hash('sha256', 'fixture0068>fixture0019'));
    config()->set('revenue_sweep_observation.live_from', null);
    config()->set('revenue_sweep_observation.effective_at', $from);
    config()->set('x-change.reserve_transfer.immediate_submission', ['source_account' => $source, 'destination_account' => $destination]);
    config()->set('x-change.commercial.automatic_revenue_sweep.mode', 'off');

    (new ReflectionMethod(AppServiceProvider::class, 'configureRevenueSweepObservation'))->invoke(new AppServiceProvider(app()));

    $policy = config('x-change.commercial.automatic_revenue_sweep');
    expect($policy['mode'])->toBe($expectedMode);
    if ($expectedMode === 'observe') {
        expect($policy['effective_at'])->toBe($from)
            ->and($policy['per_sweep_minor'])->toBe(2500)
            ->and($policy['daily_minor'])->toBe(10000)
            ->and($policy['route']['source_account'])->toBe($source)
            ->and($policy['route']['destination_account'])->toBe($destination);
    }
})->with([
    'off by default' => [null, 'fixture-0068', 'fixture-0019', 'off'],
    'reversed route' => ['2026-12-25T00:00:00Z', 'fixture-0019', 'fixture-0068', 'off'],
    'matching suffix on a different account' => ['2026-12-25T00:00:00Z', 'other-0068', 'fixture-0019', 'off'],
    'commissioned observation' => ['2026-12-25T00:00:00Z', 'fixture-0068', 'fixture-0019', 'observe'],
]);

it('commissions the live limits from the explicit cutoff only on the approved route', function (string $destination, string $mode): void {
    $from = '2026-12-25T05:00:00Z';
    config()->set('revenue_sweep_observation.live_from', $from);
    config()->set('revenue_sweep_observation.effective_at', '2026-12-24T23:00:55Z');
    config()->set('revenue_sweep_observation.account_pair_sha256', hash('sha256', 'fixture0068>fixture0019'));
    config()->set('x-change.reserve_transfer.immediate_submission', ['source_account' => 'fixture-0068', 'destination_account' => $destination]);
    config()->set('x-change.commercial.automatic_revenue_sweep.mode', 'off');

    (new ReflectionMethod(AppServiceProvider::class, 'configureRevenueSweepObservation'))->invoke(new AppServiceProvider(app()));

    $policy = config('x-change.commercial.automatic_revenue_sweep');
    expect($policy['mode'])->toBe($mode);
    if ($mode === 'active') {
        expect($policy['effective_at'])->toBe($from)
            ->and($policy['version'])->toBe('payout-0068-live-v1')
            ->and($policy['per_sweep_minor'])->toBe(10000)
            ->and($policy['daily_minor'])->toBe(50000);
    }
})->with([['fixture-0019', 'active'], ['other-0019', 'off']]);
