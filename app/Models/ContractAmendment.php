<?php

namespace App\Models;

use App\Models\Traits\Signable;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A signed addendum to a booking's already-signed contract.
 *
 * `changeset` records what the amendment changes, with the values in force
 * when it was drawn up (`from`) and the agreed ones (`to`):
 *
 *   [
 *     'price'  => ['from' => '5000.00', 'to' => '5500.00'] | null,
 *     'events' => [
 *       ['id' => 12, 'title' => '...', 'date' => 'Y-m-d',
 *        'start_time' => ['from' => 'H:i', 'to' => 'H:i'] | null,
 *        'end_time'   => ['from' => 'H:i', 'to' => 'H:i'] | null],
 *     ],
 *   ]
 *
 * The `to` values are applied to the booking when every signer has signed.
 *
 * @property array $changeset
 */
class ContractAmendment extends Model
{
    use Signable;
    use LogsActivity;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SENT = 'sent';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'booking_id',
        'contract_id',
        'number',
        'status',
        'changeset',
        'note',
        'asset_url',
        'envelope_id',
        'author_id',
        'signed_at',
    ];

    protected $casts = [
        'changeset' => 'array',
        'signed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (ContractAmendment $amendment) {
            if ($amendment->isDirty('status') && $amendment->status === self::STATUS_COMPLETED) {
                $amendment->signed_at ??= now();
            }
        });
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Bookings::class, 'booking_id');
    }

    /**
     * Signable reaches the booking (band name, contacts) as `contractable`.
     */
    public function contractable(): BelongsTo
    {
        return $this->booking();
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contracts::class, 'contract_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_SENT], true);
    }

    public function title(): string
    {
        return 'Amendment No. ' . $this->number;
    }

    /**
     * Human-readable lines describing each change, e.g.
     * "Sat 6/12/2027 – Reception: end time 11:00 PM → 11:30 PM".
     *
     * @return array<int, string>
     */
    public function summaryLines(): array
    {
        $lines = [];

        foreach ($this->changeset['events'] ?? [] as $event)
        {
            $parts = [];
            if (!empty($event['start_time']))
            {
                $parts[] = 'start ' . self::formatTime($event['start_time']['from']) . ' → ' . self::formatTime($event['start_time']['to']);
            }
            if (!empty($event['end_time']))
            {
                $parts[] = 'end ' . self::formatTime($event['end_time']['from']) . ' → ' . self::formatTime($event['end_time']['to']);
            }
            if ($parts)
            {
                $date = !empty($event['date']) ? Carbon::parse($event['date'])->format('D n/j/Y') : '';
                $label = trim($date . ' – ' . ($event['title'] ?? ''), ' –');
                $lines[] = $label . ': ' . implode(', ', $parts);
            }
        }

        if (!empty($this->changeset['price']))
        {
            $lines[] = 'Price: $' . number_format((float) $this->changeset['price']['from'], 2)
                . ' → $' . number_format((float) $this->changeset['price']['to'], 2);
        }

        return $lines;
    }

    /**
     * The shape the web page and the mobile API both show.
     */
    public function toSummaryArray(): array
    {
        return [
            'id'         => $this->id,
            'number'     => $this->number,
            'title'      => $this->title(),
            'status'     => $this->status,
            'changeset'  => $this->changeset,
            'summary'    => $this->summaryLines(),
            'note'       => $this->note,
            'has_pdf'    => filled($this->asset_url),
            'signed_at'  => $this->signed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'author'     => $this->relationLoaded('author') ? $this->author?->name : null,
        ];
    }

    public static function formatTime(?string $time): string
    {
        return $time ? Carbon::createFromFormat('H:i', substr($time, 0, 5))->format('g:i A') : 'TBD';
    }

    public function getPdfUrl(): string
    {
        if (filter_var($this->asset_url, FILTER_VALIDATE_URL))
        {
            return $this->asset_url;
        }

        return Storage::disk('s3')->temporaryUrl($this->getFilePath(), now()->addHours(24));
    }

    public function getFilePath(): string
    {
        return ltrim((string) $this->asset_url, '/');
    }

    public function getContractRecipients(): array
    {
        return $this->booking->getContractRecipients();
    }

    public function getContractName(): string
    {
        return $this->title() . ' – ' . $this->booking->getContractName();
    }

    protected function signingEmailSubject(): string
    {
        return $this->title() . ' to the contract for ' . $this->booking->name;
    }

    protected function signingEmailMessage(): string
    {
        return 'Please review and sign this amendment to your contract. Everything else in the original contract stays the same.';
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['number', 'status', 'changeset', 'note', 'envelope_id', 'asset_url'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('contracts')
            ->setDescriptionForEvent(fn (string $eventName) => "Contract amendment has been {$eventName}");
    }
}
