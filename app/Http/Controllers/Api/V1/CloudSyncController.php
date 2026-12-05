<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\CallLog;
use App\Models\CallNote;
use App\Models\Lead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CloudSyncController extends Controller
{
    /**
     * POST /api/v1/agent/pair
     * Validates the 6-digit pairing_code, binds device_uuid, and returns a Sanctum Bearer token + tenant details.
     */
    public function pair(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pairing_code' => ['required', 'string', 'size:6'],
            'device_uuid' => ['required', 'string', 'max:191'],
            'device_model' => ['nullable', 'string', 'max:191'],
            'tracked_sim_slot' => ['nullable', 'string', 'max:64'],
        ]);

        $agent = Agent::with('tenant')
            ->where('pairing_code', $validated['pairing_code'])
            ->first();

        if (!$agent) {
            return response()->json([
                'message' => 'Invalid 6-digit pairing code.',
            ], 422);
        }

        $agent->update([
            'device_uuid' => $validated['device_uuid'],
            'device_model' => $validated['device_model'] ?? $agent->device_model ?? 'Android Device',
            'tracked_sim_slot' => $validated['tracked_sim_slot'] ?? 'BOTH',
            'last_sync_at' => now(),
        ]);

        $plainTextToken = $agent->createToken($validated['device_uuid'])->plainTextToken;

        return response()->json([
            'status' => 'paired',
            'token' => $plainTextToken,
            'access_token' => $plainTextToken,
            'tenant_id' => $agent->tenant_id,
            'tenant_name' => $agent->tenant?->name ?? 'Calls Cloud Tenant',
            'agent_id' => $agent->id,
            'agent_name' => $agent->name,
        ]);
    }

    /**
     * POST /api/v1/calls/batch-sync
     * Protected by auth:sanctum; upserts batches of call logs and notes from the Android app,
     * automatically marks earlier MISSED/REJECTED calls for the same tenant_id & client_phone
     * as is_resolved = true whenever a connected call (duration_seconds > 0) is synced,
     * and returns synced sync_hash arrays.
     */
    public function batchSync(Request $request): JsonResponse
    {
        /** @var Agent $agent */
        $agent = $request->user();

        $validated = $request->validate([
            'device_uuid' => ['nullable', 'string'],
            'calls' => ['required', 'array'],
            'calls.*.sync_hash' => ['required', 'string', 'max:64'],
            'calls.*.phone_number' => ['required', 'string'],
            'calls.*.normalized_number' => ['nullable', 'string'],
            'calls.*.contact_name' => ['nullable', 'string'],
            'calls.*.call_type' => ['required', 'string'],
            'calls.*.duration_seconds' => ['required', 'integer', 'min:0'],
            'calls.*.call_timestamp' => ['required', 'integer'],
            'calls.*.sim_slot_index' => ['nullable', 'integer'],
            'calls.*.sim_slot_label' => ['nullable', 'string'],
            'calls.*.is_resolved' => ['nullable', 'boolean'],
            'calls.*.disposition_tag' => ['nullable', 'string'],
            'calls.*.note' => ['nullable', 'string'],
            'calls.*.follow_up_timestamp' => ['nullable', 'integer'],
            'calls.*.local_recording_uri' => ['nullable', 'string'],
            'calls.*.cloud_recording_url' => ['nullable', 'string'],
        ]);

        $syncedHashes = [];

        foreach ($validated['calls'] as $item) {
            $clientPhone = trim($item['phone_number']);
            $normalizedPhone = !empty($item['normalized_number'])
                ? trim($item['normalized_number'])
                : self::normalizePhone($clientPhone);
            $callType = strtoupper(trim($item['call_type']));
            $durationSeconds = (int) $item['duration_seconds'];
            $callTimestamp = (int) $item['call_timestamp'];

            $isConnectedCall = $durationSeconds > 0 || $callType === 'OUTGOING';
            $isResolved = $isConnectedCall ? true : (bool) ($item['is_resolved'] ?? false);

            // Check if a later connected call already exists for this tenant + phone
            if (!$isResolved && in_array($callType, ['MISSED', 'REJECTED'], true)) {
                $hasLaterConnected = CallLog::where('tenant_id', $agent->tenant_id)
                    ->where(function ($q) use ($clientPhone, $normalizedPhone) {
                        $q->where('client_phone', $clientPhone)
                          ->orWhere('normalized_phone', $normalizedPhone);
                    })
                    ->where('call_timestamp', '>=', $callTimestamp)
                    ->where(function ($q) {
                        $q->where('duration_seconds', '>', 0)
                          ->orWhere('call_type', 'OUTGOING');
                    })
                    ->exists();

                if ($hasLaterConnected) {
                    $isResolved = true;
                }
            }

            $callLog = CallLog::updateOrCreate(
                ['sync_hash' => $item['sync_hash']],
                [
                    'tenant_id' => $agent->tenant_id,
                    'agent_id' => $agent->id,
                    'client_phone' => $clientPhone,
                    'normalized_phone' => $normalizedPhone,
                    'contact_name' => $item['contact_name'] ?? null,
                    'call_type' => $callType,
                    'duration_seconds' => $durationSeconds,
                    'call_timestamp' => $callTimestamp,
                    'sim_slot_index' => (int) ($item['sim_slot_index'] ?? 0),
                    'sim_slot_label' => $item['sim_slot_label'] ?? 'SIM 1',
                    'is_resolved' => $isResolved,
                    'disposition_tag' => $item['disposition_tag'] ?? null,
                    'note' => $item['note'] ?? null,
                    'follow_up_timestamp' => $item['follow_up_timestamp'] ?? null,
                    'local_recording_uri' => $item['local_recording_uri'] ?? null,
                    'cloud_recording_url' => $item['cloud_recording_url'] ?? null,
                ]
            );

            if (!empty($item['note']) || !empty($item['disposition_tag']) || !empty($item['follow_up_timestamp'])) {
                CallNote::updateOrCreate(
                    [
                        'call_log_id' => $callLog->id,
                        'sync_hash' => $callLog->sync_hash,
                    ],
                    [
                        'tenant_id' => $agent->tenant_id,
                        'note_text' => $item['note'] ?? null,
                        'disposition_tag' => $item['disposition_tag'] ?? null,
                        'follow_up_timestamp' => $item['follow_up_timestamp'] ?? null,
                    ]
                );
            }

            // Automatically mark earlier MISSED or REJECTED calls for the same tenant_id and client_phone as is_resolved = true
            if ($durationSeconds > 0 || $callType === 'OUTGOING') {
                CallLog::where('tenant_id', $agent->tenant_id)
                    ->whereIn('call_type', ['MISSED', 'REJECTED'])
                    ->where('is_resolved', false)
                    ->where('call_timestamp', '<=', $callTimestamp)
                    ->where(function ($q) use ($clientPhone, $normalizedPhone) {
                        $q->where('client_phone', $clientPhone);
                        if ($normalizedPhone !== '') {
                            $q->orWhere('normalized_phone', $normalizedPhone);
                        }
                    })
                    ->update(['is_resolved' => true]);
            }

            $syncedHashes[] = $callLog->sync_hash;
        }

        $agent->update(['last_sync_at' => now()]);

        return response()->json([
            'status' => 'ok',
            'synced_count' => count($syncedHashes),
            'synced_hashes' => $syncedHashes,
        ]);
    }

    /**
     * GET /api/v1/leads/assigned
     * Returns leads assigned to the authenticated agent for the Android Auto-Dialer.
     */
    public function assignedLeads(Request $request): JsonResponse
    {
        /** @var Agent $agent */
        $agent = $request->user();

        $leads = Lead::where('tenant_id', $agent->tenant_id)
            ->where(function ($q) use ($agent) {
                $q->where('agent_id', $agent->id)
                  ->orWhereNull('agent_id');
            })
            ->orderByDesc('id')
            ->get()
            ->map(fn (Lead $lead) => [
                'id' => $lead->id,
                'name' => $lead->name,
                'phone_number' => $lead->phone_number,
                'normalized_phone' => $lead->normalized_phone,
                'stage' => $lead->stage,
                'notes' => $lead->notes,
                'assigned_campaign' => $lead->assigned_campaign,
                'next_followup_at' => $lead->next_followup_at,
            ]);

        return response()->json([
            'status' => 'ok',
            'leads' => $leads,
        ]);
    }

    public static function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return trim($raw);
        }
        return strlen($digits) > 9 ? substr($digits, -9) : $digits;
    }
}
