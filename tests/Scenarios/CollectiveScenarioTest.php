<?php

declare(strict_types=1);

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\InvoiceSchedule;
use Meteric\Enums\InvoiceSplit;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Invoice;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

/** Server S and Server M as two subscriptions plus an Extra IPv4 one-off, all pending. */
function collectiveScenarioAccrue(BillingAccount $acme): void
{
    Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    Meteric::subscribe()->account($acme)->add(Story::plan('Server M', 2000))->create();
    Meteric::charge($acme, Money::ofMinor(300, 'EUR'), 'Extra IPv4');
}

/** @param list<Invoice> $invoices */
function collectiveScenarioDocuments(array $invoices): array
{
    return collect($invoices)
        ->map(fn (Invoice $i) => [$i->total_minor, collect(Story::lines($i))->pluck(0)->sort()->values()->all()])
        ->sortBy(0)->values()->all();
}

it('turns the same pending pool into documents by schedule and split', function (InvoiceSchedule $schedule, InvoiceSplit $split, string $issuedOn, array $documents) {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    Meteric::setInvoiceSchedule($acme, $schedule, $schedule === InvoiceSchedule::Collective ? 1 : null);
    Meteric::setInvoiceSplit($acme, $split);
    collectiveScenarioAccrue($acme);

    $now = Meteric::invoiceAllPending($acme);
    $sameDayRun = Meteric::invoiceCollective($acme);

    Story::at('2026-04-01 06:00');
    $collectionDay = Meteric::invoiceCollective($acme->fresh());
    $repeat = Meteric::invoiceCollective($acme->fresh());

    $issued = $issuedOn === '2026-03-10' ? $now : $collectionDay;

    expect(collectiveScenarioDocuments($issued))->toBe($documents)
        ->and(array_merge($now, $collectionDay, $sameDayRun, $repeat))->toHaveCount(count($documents))
        ->and(collect($issued)->map(fn ($i) => $i->issued_at->toDateString())->unique()->all())->toBe([$issuedOn])
        ->and(collect($issued)->map(fn ($i) => $i->due_at->toDateString())->unique()->all())
        ->toBe([CarbonImmutable::parse($issuedOn)->addDays(14)->toDateString()]);
})->with([
    'immediate, pooled' => [InvoiceSchedule::Immediate, InvoiceSplit::Pooled, '2026-03-10', [
        [3300, ['Extra IPv4', 'Server M', 'Server S']],
    ]],
    'immediate, per subscription' => [InvoiceSchedule::Immediate, InvoiceSplit::PerSubscription, '2026-03-10', [
        [300, ['Extra IPv4']], [1000, ['Server S']], [2000, ['Server M']],
    ]],
    'collective on the 1st, pooled' => [InvoiceSchedule::Collective, InvoiceSplit::Pooled, '2026-04-01', [
        [3300, ['Extra IPv4', 'Server M', 'Server S']],
    ]],
    'collective on the 1st, per subscription' => [InvoiceSchedule::Collective, InvoiceSplit::PerSubscription, '2026-04-01', [
        [300, ['Extra IPv4']], [1000, ['Server S']], [2000, ['Server M']],
    ]],
]);

it('lists a collective account for the run and bills early only when forced', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $other = Story::acme();
    Meteric::setInvoiceSchedule($acme, InvoiceSchedule::Collective, day: 15);
    collectiveScenarioAccrue($acme);

    expect(Meteric::invoicePending($acme))->toBeNull()
        ->and($acme->nextCollectionAt()->toDateString())->toBe('2026-03-15')
        ->and($acme->isDueForCollection(CarbonImmutable::parse('2026-03-15')))->toBeTrue()
        ->and(Meteric::dueForCollection(CarbonImmutable::parse('2026-03-15'))->pluck('id')->all())->toBe([$acme->id])
        ->and(Meteric::dueForCollection(CarbonImmutable::parse('2026-03-15'))->pluck('id'))->not->toContain($other->id);

    $forced = Meteric::invoiceAllPending($acme, force: true);

    expect(collectiveScenarioDocuments($forced))->toBe([[3300, ['Extra IPv4', 'Server M', 'Server S']]]);

    Story::at('2026-03-15 06:00');
    expect(Meteric::invoiceCollective($acme->fresh()))->toBe([])
        ->and($acme->fresh()->collected_through->toDateString())->toBe('2026-03-15');
});

it('bills a payer and its child accounts on one consolidated invoice', function () {
    Story::at('2026-03-10 12:00');
    $payer = Story::acme('DE');
    $east = Story::acme('US', ['parent_id' => $payer->id]);
    $west = Story::acme('US', ['parent_id' => $payer->id]);
    Meteric::subscribe()->account($east)->add(Story::plan('Server S', 1000))->create();
    Meteric::subscribe()->account($west)->add(Story::plan('Server M', 2000))->create();
    Meteric::charge($payer, Money::ofMinor(500, 'EUR'), 'Backup slot');

    Meteric::setInvoiceSchedule($payer, InvoiceSchedule::Collective);
    expect(Meteric::invoiceConsolidated($payer))->toBeNull();

    $invoice = Meteric::invoiceConsolidated($payer, force: true);

    expect($invoice->account_id)->toBe($payer->id)
        ->and(collect(Story::lines($invoice))->sortBy(2)->values()->all())->toBe([
            ['Backup slot', 'one_off', 500], ['Server S', 'recurring', 1000], ['Server M', 'recurring', 2000],
        ])
        ->and($invoice->billedCharges()->pluck('account_id')->sort()->values()->all())
        ->toBe(collect([$payer->id, $east->id, $west->id])->sort()->values()->all())
        // Taxed under the payer's German profile, whatever the children's.
        ->and([$invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor])->toBe([3500, 95 + 190 + 380, 4165])
        ->and(Meteric::invoicePending($east))->toBeNull();
});
