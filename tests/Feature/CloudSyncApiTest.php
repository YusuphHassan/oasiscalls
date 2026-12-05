<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\CallLog;
use App\Models\Lead;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CloudSyncApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_can_pair_with_six_digit_code_and_batch_sync_resolves_missed_calls(): void
    {
        $tenant = Tenant::create([
            'name' => 'Acme Telecalling HQ',
            'slug' => 'acme-telecalling-hq',
        ]);

        $agent = Agent::create([
            'tenant_id' => $tenant->id,
            'name' => 'Sarah Jenkins',
            'phone_number' => '+254712345678',
            'pairing_code' => '654321',
            'tracked_sim_slot' => 'BOTH',
        ]);

        Lead::create([
            'tenant_id' => $tenant->id,
            'agent_id' => $agent->id,
            'name' => 'Grace Mwangi',
            'phone_number' => '0712345678',
            'normalized_phone' => '712345678',
            'stage' => 'NEW',
            'assigned_campaign' => 'Q4 Launch',
        ]);

        // 1. Pair Android device via POST /api/v1/agent/pair
        $pairResponse = $this->postJson('/api/v1/agent/pair', [
            'pairing_code' => '654321',
            'device_uuid' => 'android-device-uuid-001',
            'device_model' => 'Pixel 8 Pro',
            'tracked_sim_slot' => 'SIM_1',
        ]);

        $pairResponse->assertOk()
            ->assertJsonPath('tenant_name', 'Acme Telecalling HQ')
            ->assertJsonPath('agent_name', 'Sarah Jenkins');

        $token = $pairResponse->json('token');
        $this->assertNotEmpty($token);

        // 2. Sync an unresolved MISSED call first
        $missedTimestamp = 1731650000000;
        $syncMissedResponse = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/calls/batch-sync', [
                'device_uuid' => 'android-device-uuid-001',
                'calls' => [
                    [
                        'sync_hash' => str_repeat('a', 64),
                        'phone_number' => '0712345678',
                        'normalized_number' => '712345678',
                        'contact_name' => 'Grace Mwangi',
                        'call_type' => 'MISSED',
                        'duration_seconds' => 0,
                        'call_timestamp' => $missedTimestamp,
                        'sim_slot_index' => 0,
                        'sim_slot_label' => 'SIM 1',
                        'is_resolved' => false,
                        'disposition_tag' => 'Follow-Up',
                        'note' => 'Missed inbound inquiry',
                    ],
                ],
            ]);

        $syncMissedResponse->assertOk()
            ->assertJsonPath('synced_count', 1)
            ->assertJsonPath('synced_hashes.0', str_repeat('a', 64));

        $this->assertDatabaseHas('call_logs', [
            'sync_hash' => str_repeat('a', 64),
            'is_resolved' => 0,
        ]);

        // 3. Sync a subsequent connected call (duration_seconds > 0) for the same phone number
        $connectedTimestamp = $missedTimestamp + 60000;
        $syncConnectedResponse = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/calls/batch-sync', [
                'device_uuid' => 'android-device-uuid-001',
                'calls' => [
                    [
                        'sync_hash' => str_repeat('b', 64),
                        'phone_number' => '+254712345678',
                        'normalized_number' => '712345678',
                        'contact_name' => 'Grace Mwangi',
                        'call_type' => 'OUTGOING',
                        'duration_seconds' => 145,
                        'call_timestamp' => $connectedTimestamp,
                        'sim_slot_index' => 0,
                        'sim_slot_label' => 'SIM 1',
                        'is_resolved' => true,
                        'disposition_tag' => 'Interested',
                        'note' => 'Called back and booked demo',
                    ],
                ],
            ]);

        $syncConnectedResponse->assertOk()
            ->assertJsonPath('synced_count', 1);

        // Verify the earlier MISSED call was automatically resolved!
        $this->assertDatabaseHas('call_logs', [
            'sync_hash' => str_repeat('a', 64),
            'is_resolved' => 1,
        ]);

        // 4. Fetch assigned leads via GET /api/v1/leads/assigned
        $leadsResponse = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/leads/assigned');

        $leadsResponse->assertOk()
            ->assertJsonCount(1, 'leads')
            ->assertJsonPath('leads.0.name', 'Grace Mwangi');
    }
}
