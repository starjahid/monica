<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ImportJob extends Model
{
    use HasFactory;

    protected $fillable = [
        'account_id', 'user_id', 'filename', 'file_path', 
        'file_hash', 'total_rows', 'processed_rows', 'failed_rows', 'status', 'started_at', 'completed_at'
    ];

    protected $casts = [
        'account_id' => 'string',
        'user_id' => 'string',
    ];

    protected $appends = ['progress_pct', 'estimated_remaining_sec'];

    public function errors(): HasMany
    {
        return $this->hasMany(ImportJobError::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function getProgressPctAttribute(): int
    {
        if ($this->total_rows === 0) return 0;
        return (int) (($this->processed_rows / $this->total_rows) * 100);
    }

    public function getEstimatedRemainingSecAttribute(): int
    {
        if ($this->status !== 'processing' || $this->processed_rows === 0 || !$this->started_at) {
            return 0;
        }

        $elapsed = Carbon::parse($this->started_at)->diffInSeconds(now());
        $secPerRow = $elapsed / $this->processed_rows;
        $remainingRows = $this->total_rows - $this->processed_rows;

        return (int) ($remainingRows * $secPerRow);
    }

    public function scopeStuck($query)
    {
        return $query->where('status', 'processing')
                     ->where('updated_at', '<', now()->subMinutes(30));
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }
}