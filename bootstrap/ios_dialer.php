<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

/**
 * Handle POST /ios-dialer/log-call from the installable iOS Web App / PWA.
 */
function handleOasisIosDialerActions(
    PortalEngine $engine,
    array $currentUser,
    int $tenantId,
    string $method,
    string $uri
): void {
    if ($uri !== '/ios-dialer/log-call' || $method !== 'POST') {
        return;
    }

    $pdo = $engine->pdo;
    $now = gmdate('Y-m-d H:i:s');

    $clientPhone = trim((string) ($_POST['client_phone'] ?? ''));
    $contactName = trim((string) ($_POST['contact_name'] ?? ''));
    $callType = strtoupper(trim((string) ($_POST['call_type'] ?? 'OUTGOING')));
    if (!in_array($callType, ['OUTGOING', 'INCOMING', 'MISSED', 'REJECTED'], true)) {
        $callType = 'OUTGOING';
    }
    $durationSeconds = max(0, (int) ($_POST['duration_seconds'] ?? 0));
    if ($callType === 'MISSED' || $callType === 'REJECTED') {
        $durationSeconds = 0;
    }
    $dispositionTag = trim((string) ($_POST['disposition_tag'] ?? ''));
    $note = trim((string) ($_POST['note'] ?? ''));
    $leadId = (int) ($_POST['lead_id'] ?? 0);
    $leadStage = strtoupper(trim((string) ($_POST['lead_stage'] ?? '')));

    if ($clientPhone === '') {
        $_SESSION['flash_error'] = 'Please enter a valid client phone number to log the call.';
        header('Location: /?tab=ios_dialer');
        exit;
    }

    // Resolve an Agent record for the signed-in iPhone staff user (match by name or fallback to primary agent)
    $staffName = trim((string) ($currentUser['name'] ?? 'iPhone Agent'));
    $agStmt = $pdo->prepare("SELECT id, name FROM agents WHERE tenant_id = ? AND LOWER(name) = LOWER(?) LIMIT 1");
    $agStmt->execute([$tenantId, $staffName]);
    $agent = $agStmt->fetch();
    if (!$agent) {
        $agFallback = $pdo->prepare("SELECT id, name FROM agents WHERE tenant_id = ? ORDER BY id ASC LIMIT 1");
        $agFallback->execute([$tenantId]);
        $agent = $agFallback->fetch();
    }
    $agentId = $agent ? (int) $agent['id'] : null;

    $normalizedPhone = PortalEngine::normalizePhone($clientPhone);
    $callTimestampMs = (int) round(microtime(true) * 1000);
    $syncHash = hash('sha256', 'ios_pwa_' . $tenantId . '_' . $currentUser['id'] . '_' . $callTimestampMs . '_' . $normalizedPhone . '_' . random_int(100, 99999));

    $isConnected = ($durationSeconds > 0 && in_array($callType, ['INCOMING', 'OUTGOING'], true));
    $isResolved = ($callType === 'MISSED' || $callType === 'REJECTED') ? 0 : 1;

    $pdo->prepare("
        INSERT INTO call_logs (
            tenant_id, agent_id, sync_hash, client_phone, normalized_phone, contact_name,
            call_type, duration_seconds, call_timestamp, sim_slot_index, sim_slot_label,
            is_resolved, disposition_tag, note, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 'iPhone', ?, ?, ?, ?, ?)
    ")->execute([
        $tenantId,
        $agentId,
        $syncHash,
        $clientPhone,
        $normalizedPhone,
        $contactName !== '' ? $contactName : null,
        $callType,
        $durationSeconds,
        $callTimestampMs,
        $isResolved,
        $dispositionTag !== '' ? $dispositionTag : null,
        $note !== '' ? $note : null,
        $now,
        $now,
    ]);
    $callLogId = (int) $pdo->lastInsertId();

    if ($note !== '' || $dispositionTag !== '') {
        $pdo->prepare("
            INSERT INTO call_notes (tenant_id, call_log_id, sync_hash, note_text, disposition_tag, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $tenantId,
            $callLogId,
            $syncHash,
            $note !== '' ? $note : null,
            $dispositionTag !== '' ? $dispositionTag : null,
            $now,
            $now,
        ]);
    }

    // Auto-resolve any prior Never Attended missed calls for this caller when connected
    if ($isConnected && $normalizedPhone !== '') {
        $pdo->prepare("
            UPDATE call_logs
            SET is_resolved = 1, updated_at = ?
            WHERE tenant_id = ?
              AND call_type IN ('MISSED', 'REJECTED')
              AND is_resolved = 0
              AND (normalized_phone = ? OR client_phone = ?)
        ")->execute([$now, $tenantId, $normalizedPhone, $clientPhone]);
    }

    // Update CRM Lead stage & notes if this call came from the Leads queue
    if ($leadId > 0) {
        $validStages = ['NEW', 'CONTACTED', 'FOLLOW_UP', 'CONVERTED', 'LOST'];
        if (in_array($leadStage, $validStages, true)) {
            $pdo->prepare("UPDATE leads SET stage = ?, updated_at = ? WHERE id = ? AND tenant_id = ?")
                ->execute([$leadStage, $now, $leadId, $tenantId]);
        } elseif ($isConnected) {
            $pdo->prepare("UPDATE leads SET stage = CASE WHEN stage = 'NEW' THEN 'CONTACTED' ELSE stage END, updated_at = ? WHERE id = ? AND tenant_id = ?")
                ->execute([$now, $leadId, $tenantId]);
        }
        if ($note !== '') {
            $pdo->prepare("UPDATE leads SET notes = ?, updated_at = ? WHERE id = ? AND tenant_id = ?")
                ->execute([$note, $now, $leadId, $tenantId]);
        }
    }

    $engine->dispatchWebhooks($tenantId, 'call.synced', [
        'source' => 'ios_pwa',
        'agent_id' => $agentId,
        'synced_count' => 1,
        'calls' => [[
            'sync_hash' => $syncHash,
            'phone_number' => $clientPhone,
            'contact_name' => $contactName ?: null,
            'call_type' => $callType,
            'duration_seconds' => $durationSeconds,
            'call_timestamp' => $callTimestampMs,
            'disposition_tag' => $dispositionTag ?: null,
            'note' => $note ?: null,
            'agent_name' => $staffName,
        ]],
    ]);

    $durFmt = PortalEngine::formatDuration($durationSeconds);
    $_SESSION['flash_status'] = "Synced iPhone {$callType} call with " . ($contactName ?: $clientPhone) . " ({$durFmt}) to Dashboard & Reports.";
    header('Location: /?tab=ios_dialer');
    exit;
}

/**
 * Render the iPhone Staff Outbound Dialer & Call Logger tab (?tab=ios_dialer).
 */
function renderOasisIosDialerTab(
    array $currentUser,
    array $leads,
    array $allCalls,
    array $neverAttendedGroups
): void {
    $activeLeads = array_values(array_filter($leads, fn (array $l) => !in_array($l['stage'], ['CONVERTED', 'LOST'], true)));
    $recentIphoneCalls = array_slice(
        array_values(array_filter($allCalls, fn (array $c) => strcasecmp((string) ($c['sim_slot_label'] ?? ''), 'iPhone') === 0)),
        0,
        10
    );
    ?>
    <div class="space-y-5 pb-16 lg:pb-0">
        <!-- Live Active Call Timer Banner (hidden until user taps Call) -->
        <div id="iosLiveCallBanner" class="hidden rounded-2xl bg-gradient-to-r from-emerald-600 to-teal-600 text-white p-4 shadow-lg flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <span class="w-3 h-3 rounded-full bg-white animate-ping shrink-0"></span>
                <div>
                    <p class="text-[11px] uppercase font-extrabold tracking-wider text-emerald-100">Active iPhone Call Timer</p>
                    <p class="text-base font-extrabold" id="iosLiveCallerLabel">Calling...</p>
                </div>
            </div>
            <div class="flex items-center gap-3">
                <span id="iosLiveTimerDisplay" class="font-mono text-2xl font-extrabold tracking-wider">00:00</span>
                <button type="button" onclick="finishIosCallAndOpenLogger()"
                        class="px-4 py-2 rounded-xl bg-white text-emerald-700 hover:bg-emerald-50 text-xs font-extrabold shadow transition">
                    End &amp; Log Call
                </button>
            </div>
        </div>

        <!-- Top Grid: Quick iPhone Dialer + Call Logger -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <!-- Left: Quick Outbound Dialer -->
            <div class="lg:col-span-5 rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-5 shadow-sm space-y-4">
                <div class="flex items-center justify-between">
                    <div>
                        <span class="px-2.5 py-0.5 rounded-full bg-sky-500/15 text-[#0288D1] dark:text-[#29B6F6] text-[10px] font-extrabold uppercase tracking-wider">iPhone Staff Dialer</span>
                        <h2 class="text-lg font-extrabold text-[#1A1D21] dark:text-white mt-1">Dial &amp; Sync Client Call</h2>
                    </div>
                    <button type="button" onclick="openManualLogModal()"
                            class="px-3 py-1.5 rounded-xl bg-slate-100 dark:bg-[#1A2232] hover:bg-[#29B6F6] hover:text-white text-xs font-bold transition">
                        + Log Call
                    </button>
                </div>

                <p class="text-xs text-slate-500 dark:text-slate-400">
                    Tap <strong>Call on iPhone</strong> to launch the native iPhone Phone dialer. When you switch back to Oasis Calls, your call duration is automatically captured for 1-tap disposition &amp; sync.
                </p>

                <div class="space-y-3">
                    <div>
                        <label class="block text-xs font-bold text-slate-600 dark:text-slate-300 mb-1">Client Phone Number *</label>
                        <input type="tel" id="iosQuickPhone" placeholder="+255 7XX XXX XXX"
                               class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-4 py-3 text-base font-bold tracking-wide">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-600 dark:text-slate-300 mb-1">Client Name (Optional)</label>
                        <input type="text" id="iosQuickName" placeholder="e.g. Amina Hassan"
                               class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-4 py-2.5 text-sm">
                    </div>
                    <button type="button" onclick="startIosTrackedCall(document.getElementById('iosQuickPhone').value, document.getElementById('iosQuickName').value, 0, '')"
                            class="w-full py-3.5 rounded-xl bg-gradient-to-r from-[#29B6F6] to-[#0288D1] hover:opacity-95 text-white text-sm font-extrabold shadow-md transition flex items-center justify-center gap-2">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path d="M22 16.92v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07 19.5 19.5 0 01-6-6 19.79 19.79 0 01-3.07-8.67A2 2 0 014.11 2h3a2 2 0 012 1.72 12.84 12.84 0 00.7 2.81 2 2 0 01-.45 2.11L8.09 9.91a16 16 0 006 6l1.27-1.27a2 2 0 012.11-.45 12.84 12.84 0 002.81.7A2 2 0 0122 16.92z"/></svg>
                        Call on iPhone &amp; Track Duration
                    </button>
                </div>

                <!-- Never Attended Quick Callbacks -->
                <?php if (!empty($neverAttendedGroups)): ?>
                <div class="pt-3 border-t border-slate-100 dark:border-slate-800 space-y-2.5">
                    <div class="flex items-center justify-between">
                        <h3 class="text-xs font-extrabold uppercase tracking-wider text-rose-500">Missed Callbacks Pending (<?= count($neverAttendedGroups) ?>)</h3>
                        <a href="/?tab=missed" class="text-[11px] font-bold text-[#0288D1] dark:text-[#29B6F6]">See all</a>
                    </div>
                    <?php foreach (array_slice($neverAttendedGroups, 0, 3) as $grp): ?>
                        <div class="p-3 rounded-xl bg-rose-50/70 dark:bg-rose-500/10 border border-rose-200/70 dark:border-rose-500/20 flex items-center justify-between gap-2">
                            <div class="min-w-0">
                                <p class="text-xs font-bold text-[#1A1D21] dark:text-white truncate"><?= htmlspecialchars($grp['contact_name'] ?: $grp['client_phone']) ?></p>
                                <p class="text-[11px] text-rose-600 dark:text-rose-400"><?= htmlspecialchars($grp['client_phone']) ?> • <?= (int) $grp['count'] ?> missed</p>
                            </div>
                            <button type="button"
                                    onclick="startIosTrackedCall(<?= htmlspecialchars(json_encode((string) $grp['client_phone'])) ?>, <?= htmlspecialchars(json_encode((string) ($grp['contact_name'] ?: ''))) ?>, 0, 'Callback Resolved')"
                                    class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[11px] font-bold shrink-0">
                                Call Back
                            </button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>

            <!-- Right: Assigned Leads Outbound Queue -->
            <div class="lg:col-span-7 rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-5 shadow-sm space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-base font-extrabold text-[#1A1D21] dark:text-white">Assigned Leads Queue (<?= count($activeLeads) ?>)</h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">Tap any lead to dial from your iPhone, log outcome, and update CRM stage</p>
                    </div>
                    <a href="/?tab=leads" class="text-xs font-bold text-[#0288D1] dark:text-[#29B6F6] hover:underline">+ Manage Leads</a>
                </div>

                <?php if (empty($activeLeads)): ?>
                    <div class="p-8 rounded-2xl bg-slate-50 dark:bg-[#1A2232] text-center space-y-2">
                        <p class="text-sm font-bold text-slate-600 dark:text-slate-300">No active leads in queue yet.</p>
                        <p class="text-xs text-slate-400">Add or upload CSV leads in <strong>Leads &amp; Dialer CRM</strong>, or use the Quick Dialer on the left.</p>
                    </div>
                <?php else: ?>
                    <div class="space-y-2.5 max-h-[520px] overflow-y-auto pr-1">
                        <?php foreach (array_slice($activeLeads, 0, 25) as $lead):
                            $waDigits = preg_replace('/\D+/', '', (string) $lead['phone_number']);
                            if (strpos($waDigits, '0') === 0) {
                                $waDigits = '255' . substr($waDigits, 1);
                            }
                        ?>
                            <div class="p-4 rounded-xl bg-slate-50 dark:bg-[#1A2232] border border-slate-200/70 dark:border-slate-700/70 space-y-2.5">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <p class="text-sm font-extrabold text-[#1A1D21] dark:text-white truncate"><?= htmlspecialchars((string) $lead['name']) ?></p>
                                        <p class="text-xs text-slate-500"><?= htmlspecialchars((string) $lead['phone_number']) ?> • <?= htmlspecialchars((string) ($lead['assigned_campaign'] ?: 'General')) ?></p>
                                        <?php if (!empty($lead['notes'])): ?>
                                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1"><?= htmlspecialchars((string) $lead['notes']) ?></p>
                                        <?php endif; ?>
                                    </div>
                                    <span class="px-2 py-0.5 rounded-md bg-sky-500/15 text-[#0288D1] dark:text-[#29B6F6] text-[10px] font-extrabold uppercase shrink-0">
                                        <?= htmlspecialchars((string) $lead['stage']) ?>
                                    </span>
                                </div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <button type="button"
                                            onclick="startIosTrackedCall(<?= htmlspecialchars(json_encode((string) $lead['phone_number'])) ?>, <?= htmlspecialchars(json_encode((string) $lead['name'])) ?>, <?= (int) $lead['id'] ?>, '')"
                                            class="flex-1 sm:flex-none px-4 py-2 rounded-xl bg-[#F47F16] hover:bg-orange-600 text-white text-xs font-extrabold transition">
                                        Dial &amp; Track
                                    </button>
                                    <a href="https://wa.me/<?= htmlspecialchars($waDigits) ?>" target="_blank"
                                       class="px-3.5 py-2 rounded-xl bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 hover:bg-emerald-600 hover:text-white text-xs font-bold transition">
                                        WhatsApp
                                    </a>
                                    <a href="sms:<?= htmlspecialchars((string) $lead['phone_number']) ?>"
                                       class="px-3.5 py-2 rounded-xl bg-slate-200/80 dark:bg-slate-800 text-slate-700 dark:text-slate-300 text-xs font-bold transition">
                                        SMS
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Recently Synced iPhone Calls -->
        <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-5 shadow-sm">
            <div class="flex items-center justify-between mb-3">
                <div>
                    <h3 class="text-base font-bold text-[#1A1D21] dark:text-white">Recent iPhone Synced Calls</h3>
                    <p class="text-xs text-slate-500">Logged directly into your organization's live Executive Dashboard &amp; Reports</p>
                </div>
                <a href="/?tab=reports" class="text-xs font-bold text-[#0288D1] dark:text-[#29B6F6] hover:underline">All Reports &rarr;</a>
            </div>
            <?php if (empty($recentIphoneCalls)): ?>
                <p class="text-xs text-slate-400 py-4 text-center">No iPhone calls logged yet — dial a client above and your synced calls will appear here instantly.</p>
            <?php else: ?>
                <div class="divide-y divide-slate-100 dark:divide-slate-800 text-sm">
                    <?php foreach ($recentIphoneCalls as $c):
                        $sec = oasisCallTimestampSec($c);
                    ?>
                        <div class="py-3 flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <p class="font-bold text-[#1A1D21] dark:text-white"><?= htmlspecialchars($c['contact_name'] ?: $c['client_phone']) ?></p>
                                <p class="text-xs text-slate-500"><?= htmlspecialchars($c['client_phone']) ?> • <?= date('d M, H:i', $sec) ?></p>
                                <?php if (!empty($c['note'])): ?>
                                    <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5"><?= htmlspecialchars((string) $c['note']) ?></p>
                                <?php endif; ?>
                            </div>
                            <div class="text-right">
                                <span class="px-2 py-0.5 rounded text-[11px] font-bold <?= $c['call_type'] === 'INCOMING' ? 'bg-emerald-500/15 text-emerald-600' : ($c['call_type'] === 'OUTGOING' ? 'bg-orange-500/15 text-[#F47F16]' : 'bg-rose-500/15 text-rose-500') ?>">
                                    <?= htmlspecialchars((string) $c['call_type']) ?> • <?= htmlspecialchars(PortalEngine::formatDuration((int) $c['duration_seconds'])) ?>
                                </span>
                                <?php if (!empty($c['disposition_tag'])): ?>
                                    <div class="text-[11px] font-bold text-[#0288D1] dark:text-[#29B6F6] mt-1"><?= htmlspecialchars((string) $c['disposition_tag']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Post-Call Outcome & Disposition Modal -->
    <div id="iosLogModal" class="hidden fixed inset-0 z-50 bg-slate-950/70 backdrop-blur-sm flex items-end sm:items-center justify-center p-0 sm:p-4">
        <div class="w-full max-w-lg rounded-t-3xl sm:rounded-3xl bg-white dark:bg-[#111827] border border-slate-200 dark:border-slate-800 p-6 shadow-2xl space-y-4 max-h-[92vh] overflow-y-auto">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-[11px] font-extrabold uppercase tracking-wider text-[#29B6F6]">Post-Call Sync</p>
                    <h3 class="text-lg font-extrabold text-[#1A1D21] dark:text-white">Log iPhone Call Outcome</h3>
                </div>
                <button type="button" onclick="closeIosLogModal()" class="px-3 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-xs font-bold">Close</button>
            </div>

            <form method="POST" action="/ios-dialer/log-call" class="space-y-3.5">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(function_exists('oasisCsrfToken') ? oasisCsrfToken() : '') ?>">
                <input type="hidden" name="lead_id" id="iosModalLeadId" value="0">

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold text-slate-500 mb-1">Client Phone *</label>
                        <input type="tel" name="client_phone" id="iosModalPhone" required
                               class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm font-bold">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-500 mb-1">Contact Name</label>
                        <input type="text" name="contact_name" id="iosModalName"
                               class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold text-slate-500 mb-1">Call Outcome</label>
                        <select name="call_type" id="iosModalType" onchange="if(this.value==='MISSED'||this.value==='REJECTED') document.getElementById('iosModalDuration').value=0;"
                                class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2 text-sm font-bold">
                            <option value="OUTGOING">Outgoing Call</option>
                            <option value="INCOMING">Incoming Call</option>
                            <option value="MISSED">Missed Call</option>
                            <option value="REJECTED">Rejected / Busy</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-500 mb-1">Duration (Seconds)</label>
                        <input type="number" min="0" name="duration_seconds" id="iosModalDuration" value="0"
                               class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm font-extrabold">
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-500 mb-1.5">Quick Disposition</label>
                    <div class="flex flex-wrap gap-1.5 mb-2">
                        <?php foreach (['Interested', 'Follow-Up', 'Quoted', 'Converted', 'Not Pickup', 'Not Interested'] as $tag): ?>
                            <button type="button" onclick="pickIosDisposition('<?= $tag ?>')"
                                    class="px-2.5 py-1 rounded-lg bg-sky-500/10 hover:bg-[#29B6F6] text-[#0288D1] dark:text-[#29B6F6] hover:text-white text-xs font-bold transition">
                                <?= $tag ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <input type="text" name="disposition_tag" id="iosModalDisposition" placeholder="Custom disposition tag..."
                           class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                </div>

                <div id="iosModalStageWrap" class="hidden">
                    <label class="block text-xs font-bold text-slate-500 mb-1">Update Lead Stage</label>
                    <select name="lead_stage" id="iosModalStage" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2 text-sm font-bold">
                        <option value="">Keep Current Stage</option>
                        <option value="CONTACTED">CONTACTED</option>
                        <option value="FOLLOW_UP">FOLLOW_UP</option>
                        <option value="CONVERTED">CONVERTED</option>
                        <option value="LOST">LOST</option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-500 mb-1">Call Notes</label>
                    <textarea name="note" id="iosModalNote" rows="3" placeholder="Summary of conversation, next step..."
                              class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm"></textarea>
                </div>

                <button type="submit" class="w-full py-3 rounded-xl bg-[#F47F16] hover:bg-orange-600 text-white text-sm font-extrabold shadow-md transition">
                    Save &amp; Sync Call to Dashboard
                </button>
            </form>
        </div>
    </div>

    <script>
        let iosActiveCall = null;
        let iosTimerInterval = null;

        function fmtTimer(sec) {
            const m = Math.floor(sec / 60);
            const s = sec % 60;
            return String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
        }

        function startIosTrackedCall(phone, name, leadId, defaultDisp) {
            const cleaned = String(phone || '').trim();
            if (!cleaned) {
                alert('Please enter a client phone number first.');
                return;
            }
            iosActiveCall = {
                phone: cleaned,
                name: String(name || '').trim(),
                leadId: Number(leadId || 0),
                defaultDisp: String(defaultDisp || ''),
                startedAt: Date.now()
            };
            sessionStorage.setItem('oasis_ios_active_call', JSON.stringify(iosActiveCall));
            showIosLiveBanner();

            // Launch native iPhone Phone dialer
            const dialHref = 'tel:' + cleaned.replace(/[^\d+*#]/g, '');
            window.location.href = dialHref;
        }

        function showIosLiveBanner() {
            if (!iosActiveCall) return;
            const banner = document.getElementById('iosLiveCallBanner');
            const label = document.getElementById('iosLiveCallerLabel');
            const timerEl = document.getElementById('iosLiveTimerDisplay');
            if (!banner) return;
            label.textContent = (iosActiveCall.name || iosActiveCall.phone) + ' (' + iosActiveCall.phone + ')';
            banner.classList.remove('hidden');
            if (iosTimerInterval) clearInterval(iosTimerInterval);
            const tick = () => {
                if (!iosActiveCall) return;
                const elapsed = Math.max(0, Math.floor((Date.now() - iosActiveCall.startedAt) / 1000));
                timerEl.textContent = fmtTimer(elapsed);
            };
            tick();
            iosTimerInterval = setInterval(tick, 1000);
        }

        function finishIosCallAndOpenLogger() {
            const saved = iosActiveCall || JSON.parse(sessionStorage.getItem('oasis_ios_active_call') || 'null');
            if (iosTimerInterval) clearInterval(iosTimerInterval);
            document.getElementById('iosLiveCallBanner')?.classList.add('hidden');
            sessionStorage.removeItem('oasis_ios_active_call');
            iosActiveCall = null;

            const elapsed = saved ? Math.max(0, Math.floor((Date.now() - saved.startedAt) / 1000)) : 0;
            // Subtract ~4s dial handshake when call lasted > 10s for realistic talk duration
            const estDur = elapsed > 10 ? (elapsed - 4) : elapsed;
            openIosLogModal(saved?.phone || '', saved?.name || '', saved?.leadId || 0, estDur, saved?.defaultDisp || '');
        }

        function openManualLogModal() {
            openIosLogModal(
                document.getElementById('iosQuickPhone')?.value || '',
                document.getElementById('iosQuickName')?.value || '',
                0, 60, ''
            );
        }

        function openIosLogModal(phone, name, leadId, durationSec, defaultDisp) {
            document.getElementById('iosModalPhone').value = phone;
            document.getElementById('iosModalName').value = name;
            document.getElementById('iosModalLeadId').value = String(leadId || 0);
            document.getElementById('iosModalDuration').value = String(Math.max(0, durationSec || 0));
            document.getElementById('iosModalDisposition').value = defaultDisp || '';
            document.getElementById('iosModalType').value = 'OUTGOING';
            const stageWrap = document.getElementById('iosModalStageWrap');
            if (leadId > 0) stageWrap.classList.remove('hidden');
            else stageWrap.classList.add('hidden');
            document.getElementById('iosLogModal').classList.remove('hidden');
        }

        function closeIosLogModal() {
            document.getElementById('iosLogModal').classList.add('hidden');
        }

        function pickIosDisposition(tag) {
            document.getElementById('iosModalDisposition').value = tag;
            if (tag === 'Not Pickup') {
                document.getElementById('iosModalDuration').value = '0';
                document.getElementById('iosModalType').value = 'OUTGOING';
            }
        }

        // Automatically detect when staff returns from the native iPhone Phone app!
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                const pending = iosActiveCall || JSON.parse(sessionStorage.getItem('oasis_ios_active_call') || 'null');
                if (pending && (Date.now() - pending.startedAt) >= 4000) {
                    iosActiveCall = pending;
                    finishIosCallAndOpenLogger();
                }
            }
        });

        // Restore active timer if iOS Safari reloaded the page on return
        window.addEventListener('load', () => {
            const pending = JSON.parse(sessionStorage.getItem('oasis_ios_active_call') || 'null');
            if (pending) {
                iosActiveCall = pending;
                if ((Date.now() - pending.startedAt) >= 4000) {
                    finishIosCallAndOpenLogger();
                } else {
                    showIosLiveBanner();
                }
            }
        });
    </script>
    <?php
}
