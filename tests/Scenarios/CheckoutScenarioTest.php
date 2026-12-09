<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Facades\Meteric;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

it('subscribes Acme to Server S and invoices the first month on the anniversary', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000);

    $sub = Meteric::subscribe()->account($acme)->add($serverS)->create();
    $invoice = Meteric::invoicePending($acme);

    expect($invoice->total_minor)->toBe(1000)
        ->and(Story::lines($invoice))->toBe([['Server S', 'recurring', 1000]])
        ->and($sub->fresh()->items->first()->current_period->end->toDateString())->toBe('2026-04-10');
});
