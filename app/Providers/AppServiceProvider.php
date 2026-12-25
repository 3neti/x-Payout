<?php

namespace App\Providers;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use LBHurtado\Voucher\Models\Voucher;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        config()->set('filesystems.disks.envelope-private', array_replace(
            (array) config('filesystems.disks.s3', []),
            ['visibility' => 'private', 'throw' => true, 'report' => true],
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRevenueSweepObservation();
        $this->configurePaymentNotifications();
        $this->configureStoredValueCollectors();
        $this->configureSettlementPilotReviewer();
        $this->configureDefaults();
    }

    protected function configureRevenueSweepObservation(): void
    {
        $liveFrom = config('revenue_sweep_observation.live_from');
        $live = is_string($liveFrom) && trim($liveFrom) !== '';
        $effectiveAt = $live ? $liveFrom : config('revenue_sweep_observation.effective_at');
        if (! is_string($effectiveAt) || trim($effectiveAt) === '') {
            return;
        }

        $escrow = config('x-change.reserve_transfer.immediate_submission');
        $source = (string) ($escrow['source_account'] ?? '');
        $destination = (string) ($escrow['destination_account'] ?? '');
        $pair = str_replace('-', '', $source.'>'.$destination);
        if (hash('sha256', $pair) !== config('revenue_sweep_observation.account_pair_sha256')) {
            return;
        }

        config()->set('x-change.commercial.automatic_revenue_sweep', [
            'mode' => $live ? 'active' : 'observe',
            'version' => $live ? 'payout-0068-live-v1' : 'payout-0068-observe-v1',
            'effective_at' => $effectiveAt,
            'operator_reference' => $live ? 'payout:commissioning:0068-live-20261225' : 'payout:commissioning:0068-observe-20261225',
            'per_sweep_minor' => $live ? 10000 : 2500,
            'daily_minor' => $live ? 50000 : 10000,
            'route' => [
                'source_account' => $source,
                'destination_account' => $destination,
                'source_position' => 'position:system:netbank:netbank-dedicated-000068:php:product-revenue',
                'held_position' => 'position:system:netbank:netbank-dedicated-000068:php:revenue-sweep-reserve',
                'destination_position' => 'position:system:netbank:netbank-primary:php:product-revenue',
            ],
        ]);
    }

    /**
     * Grant fare collection only to deployment-approved staff accounts.
     */
    protected function configureStoredValueCollectors(): void
    {
        $operatorIds = config('stored_value_collection.operator_user_ids', []);

        if (! is_array($operatorIds) || $operatorIds === []) {
            return;
        }

        Gate::define('x-change.stored-value.collect', static fn ($user): bool => in_array(
            (int) $user->getAuthIdentifier(),
            $operatorIds,
            true,
        ));
    }

    protected function configureSettlementPilotReviewer(): void
    {
        Gate::define('x-change.settlement.verify-amount', static function (User $user, ?Voucher $voucher = null): bool {
            $reviewerId = config('settlement_pilot.reviewer_user_id');

            return $user->exists
                && is_int($reviewerId) && $reviewerId > 0
                && (int) $user->getKey() === $reviewerId
                && $voucher?->exists === true
                && $voucher->getAttribute('owner_type') === $user->getMorphClass()
                && (string) $voucher->getAttribute('owner_id') === (string) $user->getKey()
                && data_get($voucher->metadata, 'instructions.execution.schema') === 'voucher.execution.v2'
                && data_get($voucher->metadata, 'instructions.execution.settlement.driver') === 'philhealth-bst'
                && is_array(data_get($voucher->metadata, 'instructions.execution.events.review'));
        });
    }

    /**
     * Configure the deployment-managed partner payment-event receiver.
     */
    protected function configurePaymentNotifications(): void
    {
        $partnerReference = config('payment_notifications.partner_reference');
        $receiverUrl = config('payment_notifications.receiver_url');
        $signingSecret = config('payment_notifications.signing_secret');

        if (! is_string($partnerReference) || $partnerReference === ''
            || ! is_string($receiverUrl) || $receiverUrl === ''
            || ! is_string($signingSecret) || strlen($signingSecret) < 32) {
            return;
        }

        $receiverHost = parse_url($receiverUrl, PHP_URL_HOST);

        if (! is_string($receiverHost) || $receiverHost === '') {
            return;
        }

        config()->set('x-change.partner_api.payment_events.receivers', array_replace(
            (array) config('x-change.partner_api.payment_events.receivers', []),
            [$partnerReference => ['url' => $receiverUrl, 'secret' => $signingSecret]],
        ));
        config()->set('x-change.partner_api.payment_events.allowed_hosts', array_values(array_unique([
            ...(array) config('x-change.partner_api.payment_events.allowed_hosts', []),
            strtolower($receiverHost),
        ])));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        if (parse_url((string) config('app.url'), PHP_URL_SCHEME) === 'https') {
            URL::forceHttps();
        }

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
