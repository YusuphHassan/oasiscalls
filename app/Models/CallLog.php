<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CallLog extends Model
{
    protected $fillable = [
        'tenant_id',
        'agent_id',
        'sync_hash',
        'client_phone',
        'normalized_phone',
        'contact_name',
        'call_type',
        'duration_seconds',
        'call_timestamp',
        'sim_slot_index',
        'sim_slot_label',
        'is_resolved',
        'disposition_tag',
        'note',
        'follow_up_timestamp',
        'local_recording_uri',
        'cloud_recording_url',
    ];

    protected $casts = [
        'is_resolved' => 'boolean',
        'duration_seconds' => 'integer',
        'call_timestamp' => 'integer',
        'sim_slot_index' => 'integer',
        'follow_up_timestamp' => 'integer',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(CallNote::class);
    }
}
