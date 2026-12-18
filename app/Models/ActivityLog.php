<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityLog extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id', 'visitor_id', 'action', 'subject_type', 'subject_id',
        'meta', 'ip', 'user_agent', 'created_at',
    ];

    protected $casts = [
        'meta' => 'array',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        // Deleted accounts still show who did what.
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays((int) config('tessa.activity_log_days', 180)));
    }
}
