<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\BillingMode;
use Meteric\Enums\ChargeState;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Exceptions\PeriodNotRebasable;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\Subscription;

uses(RefreshDatabase::class);

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-23T12:00:00Z');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/** Started on $start, its first period voided unless $void is false. */
function billFromSub(string $start = '2026-12-23T10:00:00Z', bool $void = true, ?BillingMode $mode = null): Subscription
{
    $account = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $product = Product::create(['type' => 'vps', 'slug' => 'bf-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed']);
    $price = Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => 3000,
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1,
        ...($mode === null ? [] : ['billing_mode' => $mode]),
    ]);
    $sub = Meteric::subscribe()->account($account)
        ->firstPeriod(FirstPeriodPolicy::FullPeriod)
        ->at(CarbonImmutable::parse($start))
        ->add($price)
        ->create();

    if ($void) {
        Charge::query()->pending()->get()->each(fn (Charge $charge) => $charge->void());
    }

    return $sub;
}

function billFromRanges(ChargeState $state = ChargeState::Invoiced): array
{
    return Charge::where('state', $state->value)->orderByRaw('lower(covers)')->get()
        ->map(fn (Charge $charge) => $charge->covers->start->toDateString().' '.$charge->covers->end->toDateString().' '.$charge->amount_minor)
        ->all();
}

it('bills a voided first period from a date before it started', function () {
    $sub = billFromSub();
    $item = $sub->items()->first();
    $from = CarbonImmutable::parse('2026-12-01T10:00:00Z');

    expect(Meteric::previewBillFrom($item, $from)->toRange())->toContain('2026-12-01')->toContain('2027-01-01');

    $item = Meteric::billFrom($item, $from);

    expect($item->current_period->end->equalTo($from))->toBeTrue()
        ->and($sub->fresh()->current_period->end->equalTo($from))->toBeTrue();

    $result = Meteric::runBilling($sub->account);

    expect($result->invoices)->toHaveCount(1)
        ->and(billFromRanges())->toBe(['2026-12-01 2027-01-01 3000'])
        ->and($item->fresh()->current_period->end->toDateString())->toBe('2027-01-01')
        ->and(Meteric::runBilling($sub->account)->invoices)->toBe([]);
});

it('bills from the day the voided period started', function () {
    $sub = billFromSub();

    Meteric::billFrom($sub->items()->first(), CarbonImmutable::parse('2026-12-23T10:00:00Z'));
    Meteric::runBilling($sub->account);

    expect(billFromRanges())->toBe(['2026-12-23 2027-01-23 3000']);
});

it('leaves the start of a voided period unbilled when billed from inside it', function () {
    $sub = billFromSub('2026-11-25T10:00:00Z');

    $item = Meteric::billFrom($sub->items()->first(), CarbonImmutable::parse('2026-12-01T10:00:00Z'));

    expect($item->current_period->start->toDateString())->toBe('2026-11-25');

    Meteric::runBilling($sub->account);

    expect(billFromRanges())->toBe(['2026-12-01 2027-01-01 3000']);
});

it('moves the date again before anything is billed, and again after that bill is voided', function () {
    $sub = billFromSub();

    Meteric::billFrom($sub->items()->first(), CarbonImmutable::parse('2026-12-05T10:00:00Z'));
    Meteric::billFrom($sub->items()->first(), CarbonImmutable::parse('2026-12-01T10:00:00Z'));
    $invoice = Meteric::runBilling($sub->account)->invoices[0];
    Meteric::voidInvoice($invoice, voidCharges: true);

    Meteric::billFrom($sub->items()->first(), CarbonImmutable::parse('2026-12-01T10:00:00Z'));
    Meteric::runBilling($sub->account);

    expect(billFromRanges())->toBe(['2026-12-01 2027-01-01 3000']);
});

it('bills an in-arrears item from the date at the end of its period', function () {
    $sub = billFromSub(mode: BillingMode::InArrears, void: false);

    Meteric::billFrom($sub->items()->first(), CarbonImmutable::parse('2026-12-01T10:00:00Z'));
    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-12-23T12:00:00Z'));

    expect(billFromRanges(ChargeState::Pending))->toBe([]);

    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2027-01-01T10:00:00Z'));

    expect(billFromRanges(ChargeState::Pending))->toBe(['2026-12-01 2027-01-01 3000']);
});

it('refuses a date a standing charge covers', function (bool $invoiced) {
    $sub = billFromSub(void: false);

    if ($invoiced) {
        Meteric::invoicePending($sub->account);
    }

    Meteric::billFrom($sub->items()->first(), CarbonImmutable::parse('2026-12-01T10:00:00Z'));
})->with([true, false])->throws(PeriodNotRebasable::class, 'The period from 2026-12-01 is already billed.');

it('refuses an item with no charge at all', function () {
    $sub = billFromSub();
    Charge::query()->delete();

    Meteric::billFrom($sub->items()->first(), CarbonImmutable::parse('2026-12-01T10:00:00Z'));
})->throws(PeriodNotRebasable::class);
