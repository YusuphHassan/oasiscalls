<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CallNote extends Model
{
    protected $fillable = [
        'tenant_id',
        'call_log_id',
        'sync_hash',
        'note_text',
        'disposition_tag',
        'follow_up_timestamp',
    ];

    public function callLog(): BelongsTo
    {
        return $this->belongsTo(CallLog::class);
    }
}
