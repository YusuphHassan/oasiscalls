<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\V1\CloudSyncController;
use App\Models\Agent;
use App\Models\CallLog;
use App\Models\Lead;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminDashboardController extends Controller
{
    private function ensureDefaultTenantAndSeed(): Tenant
    {
        $tenant = Tenant::first();
        if (!$tenant) {
            $tenant = Tenant::create([
                'name' => 'Calls Telecalling HQ',
                'slug' => 'calls-telecalling-hq',
            ]);

            $agent = Agent::create([
                'tenant_id' => $tenant->id,
                'name' => 'Primary Field Agent',
                'phone_number' => '+254 712 345 678',
                'pairing_code' => '123456',
                'tracked_sim_slot' => 'BOTH',
            ]);

            Lead::insert([
                [
                    'tenant_id' => $tenant->id,
                    'agent_id' => $agent->id,
                    'name' => 'Grace Mwangi',
                    'phone_number' => '0712 345 678',
                    'normalized_phone' => '712345678',
                    'stage' => 'NEW',
                    'assigned_campaign' => 'Q4 Enterprise SaaS',
                    'notes' => 'Requested live demo of multi-SIM call analytics',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'tenant_id' => $tenant->id,
                    'agent_id' => $agent->id,
                    'name' => 'David Ochieng',
                    'phone_number' => '0722 987 654',
                    'normalized_phone' => '722987654',
                    'stage' => 'FOLLOW_UP',
                    'assigned_campaign' => 'Q4 Enterprise SaaS',
                    'notes' => 'Follow up on 10-agent team onboarding',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ]);
        }

        return $tenant;
    }

    public function index(Request $request): View
    {
        $tenant = $this->ensureDefaultTenantAndSeed();
        $activeTab = $request->query('tab', 'summary');

        $allCalls = CallLog::with('agent')
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('call_timestamp')
            ->get();

        $totalCalls = $allCalls->count();
        $connectedCalls = $allCalls->filter(fn (CallLog $c) => $c->duration_seconds > 0)->count();
        $totalTalkSeconds = (int) $allCalls->sum('duration_seconds');

        $neverAttendedCalls = $allCalls->filter(
            fn (CallLog $c) => !$c->is_resolved && in_array($c->call_type, ['MISSED', 'REJECTED'], true)
        )->values();

        $hourlyBuckets = array_fill(0, 24, 0);
        foreach ($allCalls as $call) {
            $tsSeconds = $call->call_timestamp > 20000000000
                ? (int) floor($call->call_timestamp / 1000)
                : (int) $call->call_timestamp;
            $hour = (int) date('G', $tsSeconds);
            if ($hour >= 0 && $hour < 24) {
                $hourlyBuckets[$hour]++;
            }
        }

        $agents = Agent::where('tenant_id', $tenant->id)
            ->withCount([
                'callLogs as total_calls_count',
                'callLogs as connected_calls_count' => function ($q) {
                    $q->where('duration_seconds', '>', 0);
                },
                'callLogs as unattended_missed_count' => function ($q) {
                    $q->whereIn('call_type', ['MISSED', 'REJECTED'])->where('is_resolved', false);
                },
            ])
            ->withSum('callLogs as total_talk_seconds', 'duration_seconds')
            ->orderByDesc('total_calls_count')
            ->get();

        $leads = Lead::with('agent')
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->get();

        return view('dashboard.index', [
            'tenant' => $tenant,
            'activeTab' => $activeTab,
            'totalCalls' => $totalCalls,
            'connectedCalls' => $connectedCalls,
            'totalTalkTimeFormatted' => self::formatDuration($totalTalkSeconds),
            'unattendedMissedCount' => $neverAttendedCalls->count(),
            'hourlyBuckets' => $hourlyBuckets,
            'allCalls' => $allCalls->take(100),
            'neverAttendedCalls' => $neverAttendedCalls,
            'agents' => $agents,
            'leads' => $leads,
        ]);
    }

    public function storeAgent(Request $request): RedirectResponse
    {
        $tenant = $this->ensureDefaultTenantAndSeed();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'phone_number' => ['nullable', 'string', 'max:64'],
            'tracked_sim_slot' => ['nullable', 'string', 'max:32'],
        ]);

        do {
            $code = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        } while (Agent::where('pairing_code', $code)->exists());

        $agent = Agent::create([
            'tenant_id' => $tenant->id,
            'name' => $validated['name'],
            'phone_number' => $validated['phone_number'] ?? null,
            'pairing_code' => $code,
            'tracked_sim_slot' => $validated['tracked_sim_slot'] ?? 'BOTH',
        ]);

        return redirect()->route('dashboard.index', ['tab' => 'agents'])
            ->with('status', "Agent {$agent->name} created with 6-digit Pairing Code: {$agent->pairing_code}");
    }

    public function storeLead(Request $request): RedirectResponse
    {
        $tenant = $this->ensureDefaultTenantAndSeed();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'phone_number' => ['required', 'string', 'max:64'],
            'assigned_campaign' => ['nullable', 'string', 'max:191'],
            'agent_id' => ['nullable', 'exists:agents,id'],
            'notes' => ['nullable', 'string'],
        ]);

        Lead::create([
            'tenant_id' => $tenant->id,
            'agent_id' => $validated['agent_id'] ?? null,
            'name' => $validated['name'],
            'phone_number' => $validated['phone_number'],
            'normalized_phone' => CloudSyncController::normalizePhone($validated['phone_number']),
            'stage' => 'NEW',
            'assigned_campaign' => $validated['assigned_campaign'] ?: 'General Outbound',
            'notes' => $validated['notes'] ?? null,
        ]);

        return redirect()->route('dashboard.index', ['tab' => 'leads'])
            ->with('status', 'Lead added and queued for Android Auto-Dialer.');
    }

    public function importLeadsCsv(Request $request): RedirectResponse
    {
        $tenant = $this->ensureDefaultTenantAndSeed();

        $request->validate([
            'csv_file' => ['required', 'file'],
            'agent_id' => ['nullable', 'exists:agents,id'],
            'assigned_campaign' => ['nullable', 'string', 'max:191'],
        ]);

        $path = $request->file('csv_file')->getRealPath();
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $campaign = $request->input('assigned_campaign') ?: 'CSV Campaign';
        $agentId = $request->input('agent_id') ?: null;
        $imported = 0;

        foreach ($lines as $index => $line) {
            $cols = str_getcsv($line);
            if (empty($cols)) {
                continue;
            }
            if ($index === 0 && (stripos($cols[0], 'name') !== false || stripos($cols[0], 'phone') !== false)) {
                continue;
            }

            $name = trim($cols[0] ?? '');
            $phone = trim($cols[1] ?? $cols[0] ?? '');
            if ($phone === '' || !preg_match('/\d/', $phone)) {
                continue;
            }

            Lead::create([
                'tenant_id' => $tenant->id,
                'agent_id' => $agentId,
                'name' => $name !== '' ? $name : $phone,
                'phone_number' => $phone,
                'normalized_phone' => CloudSyncController::normalizePhone($phone),
                'stage' => 'NEW',
                'assigned_campaign' => trim($cols[2] ?? '') ?: $campaign,
                'notes' => trim($cols[3] ?? '') ?: null,
            ]);
            $imported++;
        }

        return redirect()->route('dashboard.index', ['tab' => 'leads'])
            ->with('status', "Imported {$imported} lead(s) from CSV.");
    }

    public static function formatDuration(int $totalSeconds): string
    {
        $hours = intdiv($totalSeconds, 3600);
        $minutes = intdiv($totalSeconds % 3600, 60);
        $seconds = $totalSeconds % 60;
        if ($hours > 0) {
            return "{$hours}h {$minutes}m {$seconds}s";
        }
        if ($minutes > 0) {
            return "{$minutes}m {$seconds}s";
        }
        return "{$seconds}s";
    }
}
