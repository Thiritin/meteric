<?php

declare(strict_types=1);

namespace Meteric\Models;

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Meteric\Casts\MoneyCast;
use Meteric\Casts\PeriodCast;
use Meteric\Contracts\LineLabeller;
use Meteric\Enums\BillingMode;
use Meteric\Enums\ChargeReason;
use Meteric\Enums\ChargeState;
use Meteric\Enums\LineKind;
use Meteric\Invoicing\LineContext;
use Meteric\Support\Models;
use Meteric\Support\Period;

/**
 * Money owed — the source of truth. Accrues independently of invoicing.
 *
 * @property string $id
 * @property string $account_id
 * @property ?string $subscription_id
 * @property ?string $dimension_id
 * @property string $origin_type
 * @property string $origin_id
 * @property ChargeState $state
 * @property BillingMode $billing_mode
 * @property LineKind $kind
 * @property ChargeReason $reason
 * @property ?string $title
 * @property ?string $group
 * @property ?string $line_group
 * @property ?string $description
 * @property float $quantity
 * @property ?string $unit
 * @property ?int $unit_minor
 * @property ?string $unit_rate
 * @property Money $amount
 * @property int $amount_minor
 * @property string $currency
 * @property ?Period $covers
 * @property ?array $metadata
 * @property ?Carbon $created_at
 */
class Charge extends MetericModel
{
    use SoftDeletes;

    protected string $baseTable = 'charges';

    protected $guarded = [];

    /**
     * Create a pending charge whose ledger fields derive from a subscription
     * item. Site-specific columns merge over the item-derived defaults, so a
     * caller only states what varies: kind, amounts, covers, idempotency_key,
     * and an origin when the charge stems from an option or addon rather than
     * the item itself.
     *
     * $reason says what meteric was doing. It reaches a configured
     * `LineLabeller` so a site can word the line for the event rather than
     * for the product, and it is stored on the row itself, so a reader can
     * tell a renewal accrual from a mid-cycle plan change without
     * re-deriving it from `kind`.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function pendingForItem(SubscriptionItem $item, array $attributes, ChargeReason $reason = ChargeReason::Other): self
    {
        $sub = $item->subscription;

        $attributes = [
            'account_id' => $sub->account_id,
            'subscription_id' => $sub->id,
            'origin_type' => 'subscription_item',
            'origin_id' => $item->id,
            'billing_mode' => $item->billingMode(),
            'state' => ChargeState::Pending,
            'title' => $item->lineTitle(),
            'group' => $item->group,
            'line_group' => $item->id,
            'currency' => $sub->currency,
            'reason' => $reason,
            ...$attributes,
        ];

        return Models::query(self::class)->create(self::labelled($item, $attributes, $reason));
    }

    /**
     * The configured labeller's wording, or meteric's own where it declines.
     * A label answers for both fields at once, so a labeller can also take a
     * description away.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function labelled(SubscriptionItem $item, array $attributes, ChargeReason $reason): array
    {
        $title = (string) ($attributes['title'] ?? '');
        $description = $attributes['description'] ?? null;

        $label = app(LineLabeller::class)->label(new LineContext(
            item: $item,
            reason: $reason,
            title: $title,
            description: $description === null ? null : (string) $description,
            attributes: $attributes,
        ));

        if ($label === null) {
            return $attributes;
        }

        return [...$attributes, 'title' => $label->title, 'description' => $label->description];
    }

    protected function casts(): array
    {
        return [
            'state' => ChargeState::class,
            'deleted_at' => 'immutable_datetime',
            'billing_mode' => BillingMode::class,
            'kind' => LineKind::class,
            'reason' => ChargeReason::class,
            'quantity' => 'float',
            'unit_minor' => 'integer',
            'unit_rate' => 'string',
            'amount_minor' => 'integer',
            'amount' => MoneyCast::class.':amount_minor,currency',
            'covers' => PeriodCast::class,
            'version' => 'integer',
            'metadata' => 'array',
        ];
    }

    /** @return BelongsTo<BillingAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Models::for(BillingAccount::class), 'account_id');
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Models::for(Subscription::class), 'subscription_id');
    }

    public function money(): Money
    {
        return Money::ofMinor($this->amount_minor, $this->currency);
    }

    public function isCredit(): bool
    {
        return $this->amount_minor < 0;
    }

    /** The part of `covers` this charge pays for: a change inside a paid period bills from `metadata.from` on. */
    public function servicePeriod(): ?Period
    {
        $from = $this->metadata['from'] ?? null;

        if ($this->covers === null || $from === null) {
            return $this->covers;
        }

        $from = CarbonImmutable::parse($from);

        return $this->covers->contains($from) ? new Period($from, $this->covers->end) : $this->covers;
    }

    /**
     * Flip to invoiced: a line now references this charge on a non-void invoice.
     * The charge<->invoice link lives on invoice_lines.charge_id, not here.
     *
     * The state guard is defense in depth behind the FOR UPDATE lock the caller
     * holds: a charge can only leave the pending pool once, so a competing run
     * that already invoiced it cannot be silently re-billed here.
     */
    public function markInvoiced(): void
    {
        $flipped = static::query()
            ->whereKey($this->getKey())
            ->where('state', ChargeState::Pending->value)
            ->update(['state' => ChargeState::Invoiced->value]);

        if ($flipped === 0) {
            throw new \RuntimeException("Charge {$this->getKey()} was not pending when billed; concurrent run detected.");
        }

        $this->setAttribute('state', ChargeState::Invoiced)->syncOriginalAttribute('state');
    }

    /** Flip invoiced → settled once the invoice carrying this charge is paid. */
    public function markSettled(): void
    {
        if ($this->state === ChargeState::Settled) {
            return;
        }

        $this->update(['state' => ChargeState::Settled]);
    }

    /**
     * Flip settled -> invoiced when the payment that settled it is reversed.
     *
     * The charge is still on the document it was billed on, so it goes back to
     * `invoiced` rather than to `pending`: returning it to the pool would bill
     * the same period on a second invoice.
     */
    public function unsettle(): void
    {
        if ($this->state !== ChargeState::Settled) {
            return;
        }

        $this->update(['state' => ChargeState::Invoiced]);
    }

    /**
     * Return a charge to the billable pool when its last live line is removed
     * (void or draft line deletion). A settled or discarded charge never reverts.
     */
    public function revertToPending(): void
    {
        if ($this->trashed() || $this->state === ChargeState::Settled) {
            return;
        }

        $this->update(['state' => ChargeState::Pending]);
    }

    public function void(): void
    {
        $this->update(['state' => ChargeState::Void]);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('state', ChargeState::Pending->value);
    }
}
