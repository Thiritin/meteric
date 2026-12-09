<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Meteric\Enums\ChargeReason;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\LineKind;
use Meteric\Enums\OptionType;
use Meteric\Enums\UpgradePolicy;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\CreditNote;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\Subscription;
use Meteric\Models\SubscriptionItem;

uses(RefreshDatabase::class);

function pcmAccount(): BillingAccount
{
    return BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
}

function pcmPlan(int $minor, string $mode = 'in_advance'): Price
{
    $p = Product::create(['type' => 'vps', 'slug' => 'pcm-'.uniqid(), 'name' => 'VPS '.$minor, 'pricing_model' => 'fixed']);

    return Price::create([
        'product_id' => $p->id, 'currency' => 'EUR', 'amount_minor' => $minor,
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1, 'billing_mode' => $mode,
    ]);
}

function pcmExtra(string $product, string $purpose, int $minor): Price
{
    return Price::create([
        'product_id' => $product, 'currency' => 'EUR', 'purpose' => $purpose,
        'pricing_model' => 'fixed', 'amount_minor' => $minor, 'interval' => 'month', 'interval_count' => 1,
    ]);
}

/** Subscribe one labelled, grouped base item. Returns the live item with relations set. */
function pcmItem(BillingAccount $acc, Price $base, string $label = 'web1.example', string $group = 'Servers'): SubscriptionItem
{
    $sub = Meteric::subscribe()->account($acc)->at(CarbonImmutable::parse('2026-06-01Z'))
        ->add($base, 1, null, label: $label, group: $group)->create();
    $item = $sub->items->first();
    $item->setRelation('subscription', $sub)->setRelation('price', $base);

    return $item;
}

function pcmJuly(Subscription $sub): Collection
{
    return Charge::where('subscription_id', $sub->id)->whereRaw("lower(covers) = '2026-07-01 00:00:00+00'")->get();
}

it('a change on an in-arrears item is rate-forward with no proration', function () {
    $acc = pcmAccount();
    $a = pcmPlan(1000, 'in_arrears');
    $b = pcmPlan(2000, 'in_arrears');
    $item = pcmItem($acc, $a);
    $before = Charge::where('subscription_id', $item->subscription_id)->count();

    Meteric::changePlan($item, $b, at: CarbonImmutable::parse('2026-06-16Z'));

    // Swapped with no credit or refund: postpaid has no prepaid value. The old
    // price bills the half month it delivered, the new one the rest at period end.
    $settled = Charge::where('subscription_id', $item->subscription_id)->get();
    expect($item->fresh()->price_id)->toBe($b->id)
        ->and($before)->toBe(0)
        ->and($settled->pluck('amount_minor')->all())->toBe([1000 * 15 / 30]);

    Meteric::renew($item->subscription->fresh(), CarbonImmutable::parse('2026-07-01Z'));
    expect(Charge::where('subscription_id', $item->subscription_id)->orderBy('created_at')->pluck('amount_minor')->all())
        ->toBe([1000 * 15 / 30, 2000 * 15 / 30]);
});

it('upgrading the base keeps options and addons recurring next cycle', function () {
    $acc = pcmAccount();
    $small = pcmPlan(1000);
    $large = pcmPlan(3000);
    $item = pcmItem($acc, $small);
    $sub = $item->subscription;

    Meteric::setOption($item, 'slots', '4', OptionType::Quantity->value, pcmExtra($small->product_id, 'option', 200), 4, CarbonImmutable::parse('2026-06-02Z'));
    Meteric::addAddon($item->fresh()->setRelation('subscription', $sub), pcmExtra($small->product_id, 'addon', 300), null, 1, CarbonImmutable::parse('2026-06-03Z'));

    Meteric::changePlan($item->fresh()->setRelation('subscription', $sub)->setRelation('price', $small), $large, upgrade: UpgradePolicy::Prorate, at: CarbonImmutable::parse('2026-06-16Z'));
    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-07-02Z'));

    $july = pcmJuly($sub);
    expect($july->where('kind', LineKind::Recurring->value)->where('amount_minor', 3000)->count())->toBe(1)  // upgraded base
        ->and($july->where('kind', LineKind::Option->value)->where('amount_minor', 800)->count())->toBe(1)    // 4 slots x 2.00
        ->and($july->where('kind', LineKind::Addon->value)->where('amount_minor', 300)->count())->toBe(1);
});

it('refund downgrade credits the base and leaves the option recurring', function () {
    $acc = pcmAccount();
    $large = pcmPlan(3000);
    $small = pcmPlan(1000);
    $item = pcmItem($acc, $large);
    $sub = $item->subscription;

    Meteric::setOption($item, 'slots', '2', OptionType::Quantity->value, pcmExtra($large->product_id, 'option', 200), 2, CarbonImmutable::parse('2026-06-02Z'));
    $invoice = Meteric::invoicePending($acc);
    Meteric::changePlan($item->fresh()->setRelation('subscription', $sub)->setRelation('price', $large), $small, DowngradePolicy::Refund, at: CarbonImmutable::parse('2026-06-16Z'));

    expect($item->fresh()->price_id)->toBe($small->id)
        ->and($invoice->fresh()->creditNotes()->sole()->amount_minor)->toBe(1000) // 15.00 unused large less 5.00 small
        ->and(Charge::where('kind', LineKind::Credit->value)->count())->toBe(0)
        ->and($item->options()->where('key', 'slots')->exists())->toBeTrue();

    // Next cycle still bills the option.
    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-07-02Z'));
    expect(pcmJuly($sub)->where('kind', LineKind::Option->value)->count())->toBe(1);
});

it('produces an itemized, readable invoice across base, option and addon', function () {
    $acc = pcmAccount();
    $base = pcmPlan(1000);
    $item = pcmItem($acc, $base, label: 'web1.example', group: 'Servers');
    $sub = $item->subscription;

    Meteric::setOption($item, 'slots', '4', OptionType::Quantity->value, pcmExtra($base->product_id, 'option', 200), 4, CarbonImmutable::parse('2026-06-02Z'));
    Meteric::addAddon($item->fresh()->setRelation('subscription', $sub), pcmExtra($base->product_id, 'addon', 300), null, 1, CarbonImmutable::parse('2026-06-03Z'));

    $invoice = Meteric::invoicePending($acc);
    $lines = $invoice->lines;

    // One line per thing, each itemized with a title (no single lumped line).
    expect($lines->count())->toBe(3)
        ->and($lines->whereNull('title')->count())->toBe(0)
        ->and($lines->firstWhere('kind', LineKind::Recurring)->title)->toBe('VPS 1000 - web1.example')
        ->and($lines->firstWhere('kind', LineKind::Recurring)->group)->toBe('Servers')
        ->and($lines->firstWhere('kind', LineKind::Recurring)->unit)->toBe('month')
        ->and($lines->firstWhere('kind', LineKind::Option)->description)->toBe('Slots')
        ->and($lines->firstWhere('kind', LineKind::Addon))->not->toBeNull();
});

it('refund downgrade nets the unused old value against the new remainder', function () {
    $acc = pcmAccount();
    $large = pcmPlan(3000);
    $small = pcmPlan(1000);
    $item = pcmItem($acc, $large);
    $sub = $item->subscription;

    $invoice = Meteric::invoicePending($acc);

    // Halfway through June: 15.00 of the large plan unused, 5.00 of the small plan owed.
    Meteric::changePlan($item, $small, DowngradePolicy::Refund, at: CarbonImmutable::parse('2026-06-16Z'));

    $note = $invoice->fresh()->creditNotes()->sole();
    expect($note->lines)->toHaveCount(1)
        ->and($note->lines->first()->net_minor)->toBe(1000)
        ->and($note->reason)->toBe('Downgrade to VPS 1000')
        ->and(Charge::where('subscription_id', $sub->id)->whereIn('kind', [LineKind::Credit->value, LineKind::Prorated->value])->count())->toBe(0)
        ->and($item->fresh()->price_id)->toBe($small->id);

    // July renews at the small rate.
    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-07-01Z'));
    expect(pcmJuly($sub)->where('kind', LineKind::Recurring->value)->first()->amount_minor)->toBe(1000);
});

it('refund downgrade to an equal price writes no line', function () {
    $acc = pcmAccount();
    $a = pcmPlan(2000);
    $b = pcmPlan(2000);
    $item = pcmItem($acc, $a);
    Meteric::invoicePending($acc);

    Meteric::changePlan($item, $b, DowngradePolicy::Refund, at: CarbonImmutable::parse('2026-06-16Z'));

    expect(Charge::whereIn('kind', [LineKind::Credit->value, LineKind::Prorated->value])->count())->toBe(0)
        ->and(CreditNote::count())->toBe(0)
        ->and($item->fresh()->price_id)->toBe($b->id);
});

it('refund downgrade credits the net of the remainder by credit note', function () {
    $acc = pcmAccount();
    $large = pcmPlan(3000);
    $small = pcmPlan(1000);
    $item = pcmItem($acc, $large);
    $sub = $item->subscription;
    $invoice = Meteric::invoicePending($acc);

    Meteric::changePlan($item, $small, DowngradePolicy::Refund, at: CarbonImmutable::parse('2026-06-16Z'));

    $note = CreditNote::where('invoice_id', $invoice->id)->firstOrFail();
    expect($note->amount_minor)->toBe(1000)
        ->and($note->reason)->toBe('Downgrade to VPS 1000')
        ->and(Charge::whereIn('kind', [LineKind::Credit->value, LineKind::Prorated->value])->count())->toBe(0)
        ->and($item->fresh()->price_id)->toBe($small->id);
});

it('refund downgrade with nothing invoiced swaps with no credit', function () {
    $acc = pcmAccount();
    $large = pcmPlan(3000);
    $small = pcmPlan(1000);
    $item = pcmItem($acc, $large);

    Meteric::changePlan($item, $small, DowngradePolicy::Refund, at: CarbonImmutable::parse('2026-06-16Z'));

    expect($item->fresh()->price_id)->toBe($small->id)
        ->and(Charge::where('kind', LineKind::Credit->value)->count())->toBe(0)
        ->and(CreditNote::count())->toBe(0);
});

it('a prorated upgrade is tagged reason Change, not Renewal, and a refunded downgrade writes no charge', function () {
    $acc = pcmAccount();
    $small = pcmPlan(1000);
    $large = pcmPlan(3000);
    $item = pcmItem($acc, $small);
    $sub = $item->subscription;

    Meteric::changePlan($item->fresh()->setRelation('subscription', $sub)->setRelation('price', $small), $large, upgrade: UpgradePolicy::Prorate, at: CarbonImmutable::parse('2026-06-16Z'));

    $proration = Charge::where('subscription_id', $sub->id)->where('kind', LineKind::Prorated->value)->firstOrFail();
    expect($proration->reason)->toBe(ChargeReason::Change);

    $item2 = pcmItem($acc, $large);
    Meteric::invoicePending($acc);
    Meteric::changePlan($item2, $small, DowngradePolicy::Refund, at: CarbonImmutable::parse('2026-06-16Z'));

    expect(Charge::where('subscription_id', $item2->subscription_id)->where('reason', ChargeReason::Change->value)->count())->toBe(0);

    // The next renewal, by contrast, is Renewal: a bought period, not a change.
    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-07-02Z'));
    $renewal = pcmJuly($sub)->firstWhere('kind', LineKind::Recurring->value);
    expect($renewal->reason)->toBe(ChargeReason::Renewal);
});

it('discard upgrade swaps now and charges nothing for the rest of the cycle', function () {
    $acc = pcmAccount();
    $small = pcmPlan(1000);
    $large = pcmPlan(3000);
    $item = pcmItem($acc, $small);
    $before = Charge::where('subscription_id', $item->subscription_id)->count();

    Meteric::changePlan($item, $large, upgrade: UpgradePolicy::Discard, at: CarbonImmutable::parse('2026-06-16Z'));

    expect(Charge::where('subscription_id', $item->subscription_id)->count())->toBe($before)
        ->and($item->fresh()->price_id)->toBe($large->id);

    // Free until the cycle ends, then the better plan bills in full.
    Meteric::renew($item->subscription->fresh(), CarbonImmutable::parse('2026-07-02Z'));

    expect((int) pcmJuly($item->subscription)->firstWhere('kind', LineKind::Recurring)->amount_minor)->toBe(3000);
});
