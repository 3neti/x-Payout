<?php

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use LBHurtado\Voucher\Models\Voucher;

it('authorizes only the configured owner on their commissioned BST pilot voucher', function (): void {
    $reviewer = User::factory()->make();
    $reviewer->setRawAttributes(['id' => 73], true);
    $reviewer->exists = true;
    $other = User::factory()->make();
    $other->setRawAttributes(['id' => 74], true);
    $other->exists = true;
    $voucher = new Voucher;
    $voucher->forceFill([
        'code' => 'DEMO',
        'owner_type' => $reviewer->getMorphClass(),
        'owner_id' => $reviewer->getKey(),
        'metadata' => ['instructions' => ['execution' => [
            'schema' => 'voucher.execution.v2',
            'settlement' => ['driver' => 'philhealth-bst'],
            'events' => ['review' => ['actor' => 'hospital_reviewer']],
        ]]],
    ]);
    $voucher->exists = true;

    $ability = 'x-change.settlement.verify-amount';
    $gate = Gate::forUser($reviewer);
    config()->set('settlement_pilot.reviewer_user_id', $reviewer->getKey());
    config()->set('settlement_pilot.voucher_code', '');
    expect($gate->allows($ability, $voucher))->toBeFalse();

    config()->set('settlement_pilot.voucher_code', 'DEMO');
    expect($gate->allows($ability, $voucher))->toBeTrue()
        ->and($gate->allows($ability))->toBeFalse()
        ->and(Gate::forUser($other)->allows($ability, $voucher))->toBeFalse()
        ->and($gate->allows($ability, (clone $voucher)->forceFill(['code' => 'NEXT'])))->toBeFalse()
        ->and($gate->allows($ability, (clone $voucher)->forceFill(['owner_id' => $other->getKey()])))->toBeFalse()
        ->and($gate->allows($ability, (clone $voucher)->forceFill(['metadata' => []])))->toBeFalse();
});
