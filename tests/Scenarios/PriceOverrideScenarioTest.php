<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\PriceScope;
use Meteric\Exceptions\AccrualNotRepriceable;
use Meteric\Facades\Meteric;
use Meteric\Models\CreditNote;
use Meteric\Models\Subscription;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

/** Acme on Server S at 10.00 a month from 1 April, agreed at 6.00 before the first invoice. */
function overrideAgreed(): array
{
    Story::at('2026-04-01');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000);
    $sub = Meteric::subscribe()->account($acme)->add($serverS)->create();
    $item = Meteric::overridePrice($sub->items->first(), 600);

    return [$acme, $serverS, $sub, $item, Meteric::repriceAccrual($item)];
}

function overrideRenew(Subscription $sub, string $at): array
{
    Meteric::renew($sub->fresh(), Story::at($at));

    return Story::lines(Meteric::invoicePending($sub->account));
}

it('bills Server S at the agreed amount until the override is cleared', function () {
    [$acme, $serverS, $sub, $item, $moved] = overrideAgreed();
    $april = Meteric::invoicePending($acme);

    expect($moved)->toHaveCount(1)
        ->and(Story::lines($april))->toBe([['Server S', 'recurring', 600]])
        ->and([$april->subtotal_minor, $april->tax_minor, $april->total_minor])->toBe([600, 0, 600])
        ->and($item->price_id)->toBe($serverS->id)
        ->and($item->price->scope)->toBe(PriceScope::Override)
        ->and($item->price->amount_minor)->toBe(600)
        ->and(overrideRenew($sub, '2026-05-01'))->toBe([['Server S', 'recurring', 600]]);

    Story::at('2026-05-10');
    $item = Meteric::clearPriceOverride($item);

    expect($item->price_override_id)->toBeNull()
        ->and(overrideRenew($sub, '2026-06-01'))->toBe([['Server S', 'recurring', 1000]]);
});

it('leaves an invoiced month at the old amount and bills the override from the renewal', function () {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    expect(Meteric::invoicePending($acme)->total_minor)->toBe(1000);

    $item = Meteric::overridePrice($sub->items->first(), 600);

    expect(fn () => Meteric::repriceAccrual($item))->toThrow(AccrualNotRepriceable::class)
        ->and(Meteric::invoicePending($acme))->toBeNull()
        ->and(overrideRenew($sub, '2026-05-01'))->toBe([['Server S', 'recurring', 600]]);
});

it('prorates an upgrade from the agreed amount and drops the override', function () {
    [$acme, , $sub, $item] = overrideAgreed();
    Meteric::invoicePending($acme);
    $serverM = Story::plan('Server M', 2000);

    $item = Meteric::changePlan($item, $serverM, at: Story::at('2026-04-16'));

    // Half of 20.00 less 6.00.
    expect(Story::lines(Meteric::invoicePending($acme)))->toBe([['Server S', 'prorated', 700]])
        ->and($item->price_override_id)->toBeNull()
        ->and(overrideRenew($sub, '2026-05-01'))->toBe([['Server M', 'recurring', 2000]]);
});

it('drops the override when Server S switches to the yearly term', function () {
    [$acme, $serverS, $sub, $item] = overrideAgreed();
    Meteric::invoicePending($acme);
    $yearly = Story::plan('Server S', 10000, 'year', product: $serverS->product);

    $item = Meteric::switchTerm($item, $yearly, Story::at('2026-04-16'), DowngradePolicy::Refund);

    // Half of the 6.00 billed for April comes back by credit note.
    expect(Story::lines(Meteric::invoicePending($acme)))->toBe([['Server S', 'recurring', 10000]])
        ->and((int) CreditNote::sum('amount_minor'))->toBe(300)
        ->and($item->price_override_id)->toBeNull()
        ->and($item->price->id)->toBe($yearly->id)
        ->and(overrideRenew($sub, '2027-04-16'))->toBe([['Server S', 'recurring', 10000]]);
});
