<?php

namespace App\Models;

use App\Casts\Price;
use App\Models\Traits\BroadcastsBandChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Money moved to one person on a booking's payout, with where it comes from.
 * Applied on top of the band's payout config by
 * BandPayoutConfig::applyMemberAdjustments().
 */
class PayoutMemberAdjustment extends Model
{
    use SoftDeletes, BroadcastsBandChanges;

    /** New money that is not part of the gross (e.g. a tip from the client). */
    public const SOURCE_EXTRA_INCOME = 'extra_income';

    /** Paid out of the band's cut. */
    public const SOURCE_BAND_CUT = 'band_cut';

    /** Taken from the other people paid by one payout group (flow node). */
    public const SOURCE_PAYOUT_GROUP = 'payout_group';

    /** Taken from everyone else being paid, in proportion to their pay. */
    public const SOURCE_EVERYONE_ELSE = 'everyone_else';

    public const SOURCES = [
        self::SOURCE_EXTRA_INCOME,
        self::SOURCE_BAND_CUT,
        self::SOURCE_PAYOUT_GROUP,
        self::SOURCE_EVERYONE_ELSE,
    ];

    protected $fillable = [
        'payout_id',
        'event_member_id',
        'user_id',
        'roster_member_id',
        'recipient_name',
        'amount',
        'source',
        'source_node_id',
        'reason',
        'created_by',
    ];

    protected $casts = [
        'amount' => Price::class,
    ];

    public function payout(): BelongsTo
    {
        return $this->belongsTo(Payout::class);
    }

    public function eventMember(): BelongsTo
    {
        return $this->belongsTo(EventMember::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected function broadcastBandId(): ?int
    {
        $bandId = $this->payout?->band_id;

        return $bandId ? (int) $bandId : null;
    }

    protected function broadcastParent(): ?array
    {
        return $this->payout && $this->payout->payable_type === Bookings::class
            ? ['model' => 'bookings', 'id' => (int) $this->payout->payable_id]
            : null;
    }
}
