<?php

namespace App\Models;

use App\Models\Traits\Signable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

class Contracts extends Model
{
    use HasFactory;
    use Signable;
    use LogsActivity;

    protected $fillable = [
        'envelope_id',
        'author_id',
        'status',
        'asset_url',
        'custom_terms',
        'buyer_name_override',
        'balance_due_days',
    ];

    protected $casts = [
        'custom_terms' => 'array',
        'balance_due_days' => 'integer',
        'updated_at' => 'date:Y-m-d h:i a',
        'signed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // signed_at follows status on every path that completes a contract, so
        // later edits to a signed contract can't move its deposit due date.
        static::saving(function (Contracts $contract) {
            if ($contract->isDirty('status')) {
                $contract->signed_at = $contract->status === 'completed'
                    ? ($contract->signed_at ?? now())
                    : null;
            }
        });
    }

    /** Days before the performance the balance is due when none is set. */
    public const DEFAULT_BALANCE_DUE_DAYS = 10;

    /** Days before the performance the balance is due; 0 is the day of the performance. */
    public function balanceDueDays(): int
    {
        return $this->balance_due_days ?? self::DEFAULT_BALANCE_DUE_DAYS;
    }

    /**
     * When the balance is due, as the contract words it: "on the day of the
     * Performance" or "at least ten (10) days before the Performance".
     */
    public function balanceDueClause(): string
    {
        $days = $this->balanceDueDays();

        if ($days === 0)
        {
            return 'on the day of the Performance';
        }

        $words = class_exists(\NumberFormatter::class)
            ? (new \NumberFormatter('en', \NumberFormatter::SPELLOUT))->format($days)
            : (string) $days;

        return sprintf('at least %s (%d) %s before the Performance', $words, $days, $days === 1 ? 'day' : 'days');
    }

    public function contractable(): MorphTo
    {
        return $this->morphTo();
    }

    public function amendments(): HasMany
    {
        return $this->hasMany(ContractAmendment::class, 'contract_id')->orderBy('number');
    }

    /**
     * Get the PDF URL for PandaDoc or external access
     * Returns a publicly accessible URL for the contract PDF
     */
    public function getPdfUrl(): string
    {
        // If asset_url is already a full URL, return it
        if (filter_var($this->asset_url, FILTER_VALIDATE_URL)) {
            return $this->asset_url;
        }
        
        $filePath = ltrim($this->asset_url, '/');
        
        // Check if we're using MinIO (local development)
        $endpoint = config('filesystems.disks.s3.endpoint');
        
        if ($endpoint && str_contains($endpoint, 'minio')) {
            // For local development with MinIO, use a Laravel route as public proxy
            // This allows PandaDoc to access files during development
            return route('contracts.public.view', [
                'contractId' => $this->id,
                'token' => $this->generateAccessToken()
            ]);
        }
        
        // For production (AWS S3), generate a temporary signed URL
        return Storage::disk('s3')->temporaryUrl(
            $filePath,
            now()->addHours(24) // 24 hours for PandaDoc processing
        );
    }
    
    /**
     * Generate a temporary access token for public contract viewing
     */
    public function generateAccessToken(): string
    {
        return hash_hmac('sha256', $this->id . $this->updated_at, config('app.key'));
    }
    
    /**
     * Verify the access token for public contract viewing
     */
    public function verifyAccessToken(string $token): bool
    {
        return hash_equals($this->generateAccessToken(), $token);
    }

    /**
     * Get the relative file path for internal storage reference
     */
    public function getFilePath(): string
    {
        return ltrim($this->asset_url, '/');
    }

    public function getContractRecipients(): array
    {
        return $this->contractable->getContractRecipients();
    }

    public function getContractName(): string
    {
        return $this->contractable->getContractName();
    }

    public function uploadContract($pdf): void
    {
        $path = $pdf->store('contracts', 'public');
        
        // Generate the full URL for public disk
        $url = Storage::disk('public')->url($path);
        
        // If it's a relative path, make it absolute
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            $url = config('app.url') . $url;
        }
        
        $this->asset_url = $url;
        $this->save();
    }

    public function getCustomTermsAttribute($value)
    {
        return $value ? json_decode($value, true) : [];
    }

    /**
     * Configure activity logging options
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'envelope_id',
                'author_id',
                'status',
                'asset_url',
                'contractable_type',
                'contractable_id',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('contracts')
            ->setDescriptionForEvent(fn(string $eventName) => "Contract has been {$eventName}");
    }
}
