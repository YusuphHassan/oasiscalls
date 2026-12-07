<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

/**
 * Resolve GSM MMI activation and cancellation codes for a call redirect mode.
 */
function oasisRedirectMmiCodes(string $mode, string $forwardNumber): array
{
    $clean = preg_replace('/[^\d+]/', '', trim($forwardNumber)) ?: '';
    $m = strtoupper(trim($mode));
    return match ($m) {
        'NO_ANSWER' => ['activate' => "*61*{$clean}#", 'cancel' => '##61#', 'label' => 'When Unanswered'],
        'BUSY' => ['activate' => "*67*{$clean}#", 'cancel' => '##67#', 'label' => 'When Busy'],
        'UNREACHABLE' => ['activate' => "*62*{$clean}#", 'cancel' => '##62#', 'label' => 'When Unreachable'],
        default => ['activate' => "*21*{$clean}#", 'cancel' => '##21#', 'label' => 'All Calls'],
    };
}

/**
 * Determine if a scheduled redirect rule is active right now (in server/portal local timezone).
 * Supports both same-day windows (e.g. 12:00 -> 13:00) and overnight windows (e.g. 17:00 -> 08:00).
 */
function oasisIsRedirectRuleActiveNow(array $rule, ?int $nowTs = null): bool
{
    if ((int) ($rule['is_enabled'] ?? 0) !== 1) {
        return false;
    }
    $ts = $nowTs ?? time();
    $startStr = trim((string) ($rule['start_time'] ?? '17:00'));
    $endStr = trim((string) ($rule['end_time'] ?? '08:00'));

    if (!preg_match('/^(\d{1,2}):(\d{2})$/', $startStr, $ms) || !preg_match('/^(\d{1,2}):(\d{2})$/', $endStr, $me)) {
        return false;
    }
    $startMin = ((int) $ms[1]) * 60 + (int) $ms[2];
    $endMin = ((int) $me[1]) * 60 + (int) $me[2];
    $nowMin = ((int) date('G', $ts)) * 60 + (int) date('i', $ts);
    $todayIso = (int) date('N', $ts); // 1=Mon .. 7=Sun
    $yesterdayIso = $todayIso === 1 ? 7 : ($todayIso - 1);

    $daysRaw = array_filter(array_map('intval', explode(',', (string) ($rule['days_of_week'] ?? '1,2,3,4,5'))));
    if (empty($daysRaw)) {
        $daysRaw = [1, 2, 3, 4, 5, 6, 7];
    }

    if ($startMin === $endMin) {
        // 24-hour rule on selected days
        return in_array($todayIso, $daysRaw, true);
    }

    if ($startMin < $endMin) {
        // Same-day window (e.g. 09:00 -> 17:00 or 12:00 -> 13:00)
        return in_array($todayIso, $daysRaw, true) && $nowMin >= $startMin && $nowMin < $endMin;
    }

    // Overnight window (e.g. 17:00 -> 08:00):
    // Active if today is scheduled and time >= start_time, OR yesterday was scheduled and time < end_time.
    if (in_array($todayIso, $daysRaw, true) && $nowMin >= $startMin) {
        return true;
    }
    if (in_array($yesterdayIso, $daysRaw, true) && $nowMin < $endMin) {
        return true;
    }
    return false;
}

/**
 * Format comma-separated ISO days ("1,2,3,4,5") into readable text ("Mon–Fri", "Every day", etc.).
 */
function oasisFormatRedirectDays(string $daysCsv): string
{
    $days = array_values(array_unique(array_filter(array_map('intval', explode(',', $daysCsv)), fn ($d) => $d >= 1 && $d <= 7)));
    sort($days);
    if ($days === [1, 2, 3, 4, 5, 6, 7]) {
        return 'Every day';
    }
    if ($days === [1, 2, 3, 4, 5]) {
        return 'Mon – Fri';
    }
    if ($days === [6, 7]) {
        return 'Sat – Sun';
    }
    $map = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
    return implode(', ', array_map(fn ($d) => $map[$d] ?? '', $days)) ?: 'Every day';
}

/**
 * Compute live Today & This Month call counts and duration minutes (total + per agent)
 * for accurate target progress tracking.
 */
function oasisComputeTargetsSummary(array $tenant, array $agents, array $allCalls): array
{
    $todayStart = strtotime('today 00:00:00');
    $todayEnd = strtotime('today 23:59:59');
    $weekStart = strtotime('monday this week 00:00:00');
    $weekEnd = strtotime('sunday this week 23:59:59');
    $monthStart = strtotime(date('Y-m-01 00:00:00'));
    $monthEnd = strtotime(date('Y-m-t 23:59:59'));

    $teamTodayCalls = 0;
    $teamTodaySec = 0;
    $teamWeekCalls = 0;
    $teamWeekSec = 0;
    $teamMonthCalls = 0;
    $teamMonthSec = 0;
    $perAgent = [];

    foreach ($agents as $ag) {
        $aid = (int) $ag['id'];
        $perAgent[$aid] = [
            'today_calls' => 0,
            'today_sec' => 0,
            'today_mins' => 0,
            'week_calls' => 0,
            'week_sec' => 0,
            'week_mins' => 0,
            'month_calls' => 0,
            'month_sec' => 0,
            'month_mins' => 0,
            'daily_calls_target' => (int) ($ag['daily_calls_target'] ?? 0),
            'daily_duration_target_mins' => (int) ($ag['daily_duration_target_mins'] ?? 0),
            'weekly_calls_target' => (int) ($ag['weekly_calls_target'] ?? 0),
            'weekly_duration_target_mins' => (int) ($ag['weekly_duration_target_mins'] ?? 0),
            'monthly_calls_target' => (int) ($ag['monthly_calls_target'] ?? 0),
            'monthly_duration_target_mins' => (int) ($ag['monthly_duration_target_mins'] ?? 0),
        ];
    }

    foreach ($allCalls as $call) {
        $raw = (int) ($call['call_timestamp'] ?? 0);
        $sec = $raw > 20000000000 ? (int) floor($raw / 1000) : $raw;
        $dur = max(0, (int) ($call['duration_seconds'] ?? 0));
        $aid = isset($call['agent_id']) ? (int) $call['agent_id'] : 0;

        if ($sec >= $monthStart && $sec <= $monthEnd) {
            $teamMonthCalls++;
            $teamMonthSec += $dur;
            if ($aid > 0 && isset($perAgent[$aid])) {
                $perAgent[$aid]['month_calls']++;
                $perAgent[$aid]['month_sec'] += $dur;
            }
        }
        if ($sec >= $weekStart && $sec <= $weekEnd) {
            $teamWeekCalls++;
            $teamWeekSec += $dur;
            if ($aid > 0 && isset($perAgent[$aid])) {
                $perAgent[$aid]['week_calls']++;
                $perAgent[$aid]['week_sec'] += $dur;
            }
        }
        if ($sec >= $todayStart && $sec <= $todayEnd) {
            $teamTodayCalls++;
            $teamTodaySec += $dur;
            if ($aid > 0 && isset($perAgent[$aid])) {
                $perAgent[$aid]['today_calls']++;
                $perAgent[$aid]['today_sec'] += $dur;
            }
        }
    }

    $sumAgentDailyCalls = 0;
    $sumAgentDailyMins = 0;
    $sumAgentWeeklyCalls = 0;
    $sumAgentWeeklyMins = 0;
    $sumAgentMonthlyCalls = 0;
    $sumAgentMonthlyMins = 0;
    foreach ($perAgent as $aid => $row) {
        $perAgent[$aid]['today_mins'] = (int) round($row['today_sec'] / 60);
        $perAgent[$aid]['week_mins'] = (int) round($row['week_sec'] / 60);
        $perAgent[$aid]['month_mins'] = (int) round($row['month_sec'] / 60);
        $sumAgentDailyCalls += $row['daily_calls_target'];
        $sumAgentDailyMins += $row['daily_duration_target_mins'];
        $sumAgentWeeklyCalls += $row['weekly_calls_target'];
        $sumAgentWeeklyMins += $row['weekly_duration_target_mins'];
        $sumAgentMonthlyCalls += $row['monthly_calls_target'];
        $sumAgentMonthlyMins += $row['monthly_duration_target_mins'];
    }

    $teamDailyCallsTarget = (int) ($tenant['daily_calls_target'] ?? 0) ?: $sumAgentDailyCalls;
    $teamDailyMinsTarget = (int) ($tenant['daily_duration_target_mins'] ?? 0) ?: $sumAgentDailyMins;
    $teamWeeklyCallsTarget = (int) ($tenant['weekly_calls_target'] ?? 0) ?: $sumAgentWeeklyCalls;
    $teamWeeklyMinsTarget = (int) ($tenant['weekly_duration_target_mins'] ?? 0) ?: $sumAgentWeeklyMins;
    $teamMonthlyCallsTarget = (int) ($tenant['monthly_calls_target'] ?? 0) ?: $sumAgentMonthlyCalls;
    $teamMonthlyMinsTarget = (int) ($tenant['monthly_duration_target_mins'] ?? 0) ?: $sumAgentMonthlyMins;

    $pct = fn (int $actual, int $target): int => $target > 0 ? min(100, (int) round(($actual / $target) * 100)) : 0;
    $teamTodayMins = (int) round($teamTodaySec / 60);
    $teamWeekMins = (int) round($teamWeekSec / 60);
    $teamMonthMins = (int) round($teamMonthSec / 60);

    return [
        'has_any_target' => ($teamDailyCallsTarget > 0 || $teamDailyMinsTarget > 0 || $teamWeeklyCallsTarget > 0 || $teamWeeklyMinsTarget > 0 || $teamMonthlyCallsTarget > 0 || $teamMonthlyMinsTarget > 0),
        'today_calls' => $teamTodayCalls,
        'today_mins' => $teamTodayMins,
        'week_calls' => $teamWeekCalls,
        'week_mins' => $teamWeekMins,
        'month_calls' => $teamMonthCalls,
        'month_mins' => $teamMonthMins,
        'daily_calls_target' => $teamDailyCallsTarget,
        'daily_duration_target_mins' => $teamDailyMinsTarget,
        'weekly_calls_target' => $teamWeeklyCallsTarget,
        'weekly_duration_target_mins' => $teamWeeklyMinsTarget,
        'monthly_calls_target' => $teamMonthlyCallsTarget,
        'monthly_duration_target_mins' => $teamMonthlyMinsTarget,
        'daily_calls_pct' => $pct($teamTodayCalls, $teamDailyCallsTarget),
        'daily_duration_pct' => $pct($teamTodayMins, $teamDailyMinsTarget),
        'weekly_calls_pct' => $pct($teamWeekCalls, $teamWeeklyCallsTarget),
        'weekly_duration_pct' => $pct($teamWeekMins, $teamWeeklyMinsTarget),
        'monthly_calls_pct' => $pct($teamMonthCalls, $teamMonthlyCallsTarget),
        'monthly_duration_pct' => $pct($teamMonthMins, $teamMonthlyMinsTarget),
        'per_agent' => $perAgent,
    ];
}

/**
 * Build the effective Agent Config payload (Targets + Call Redirect Schedules) for the Android app API.
 */
function oasisBuildAgentConfigPayload(PDO $pdo, array $agent): array
{
    $tenantId = (int) $agent['tenant_id'];
    $agentId = (int) $agent['id'];

    $tStmt = $pdo->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
    $tStmt->execute([$tenantId]);
    $tenant = $tStmt->fetch() ?: [];

    // Resolve effective targets (agent target overrides tenant default if > 0)
    $dailyCalls = (int) ($agent['daily_calls_target'] ?? 0) ?: (int) ($tenant['daily_calls_target'] ?? 0);
    $dailyMins = (int) ($agent['daily_duration_target_mins'] ?? 0) ?: (int) ($tenant['daily_duration_target_mins'] ?? 0);
    $weeklyCalls = (int) ($agent['weekly_calls_target'] ?? 0) ?: (int) ($tenant['weekly_calls_target'] ?? 0);
    $weeklyMins = (int) ($agent['weekly_duration_target_mins'] ?? 0) ?: (int) ($tenant['weekly_duration_target_mins'] ?? 0);
    $monthlyCalls = (int) ($agent['monthly_calls_target'] ?? 0) ?: (int) ($tenant['monthly_calls_target'] ?? 0);
    $monthlyMins = (int) ($agent['monthly_duration_target_mins'] ?? 0) ?: (int) ($tenant['monthly_duration_target_mins'] ?? 0);

    // Fetch enabled redirect rules for this specific agent OR workspace-wide (agent_id IS NULL)
    $rStmt = $pdo->prepare("
        SELECT * FROM call_redirect_rules
        WHERE tenant_id = ? AND is_enabled = 1 AND (agent_id IS NULL OR agent_id = ?)
        ORDER BY CASE WHEN agent_id = ? THEN 0 ELSE 1 END, id ASC
    ");
    $rStmt->execute([$tenantId, $agentId, $agentId]);
    $rules = $rStmt->fetchAll();

    $activeRule = null;
    $formattedRules = [];
    foreach ($rules as $r) {
        $isActive = oasisIsRedirectRuleActiveNow($r);
        $mmi = oasisRedirectMmiCodes((string) $r['redirect_mode'], (string) $r['forward_to_number']);
        $item = [
            'id' => (int) $r['id'],
            'label' => (string) $r['label'],
            'forward_to_number' => (string) $r['forward_to_number'],
            'redirect_mode' => (string) $r['redirect_mode'],
            'start_time' => (string) $r['start_time'],
            'end_time' => (string) $r['end_time'],
            'days_of_week' => (string) $r['days_of_week'],
            'is_active_now' => $isActive,
            'activate_mmi_code' => $mmi['activate'],
            'cancel_mmi_code' => $mmi['cancel'],
        ];
        $formattedRules[] = $item;
        if ($isActive && $activeRule === null) {
            $activeRule = $item;
        }
    }

    return [
        'targets' => [
            'daily_calls_target' => $dailyCalls,
            'daily_duration_target_mins' => $dailyMins,
            'weekly_calls_target' => $weeklyCalls,
            'weekly_duration_target_mins' => $weeklyMins,
            'monthly_calls_target' => $monthlyCalls,
            'monthly_duration_target_mins' => $monthlyMins,
        ],
        'redirect' => [
            'should_redirect_now' => $activeRule !== null,
            'active_rule_label' => $activeRule['label'] ?? null,
            'forward_to_number' => $activeRule['forward_to_number'] ?? null,
            'redirect_mode' => $activeRule['redirect_mode'] ?? 'ALL',
            'activate_mmi_code' => $activeRule['activate_mmi_code'] ?? null,
            'cancel_mmi_code' => $activeRule['cancel_mmi_code'] ?? '##21#',
            'rules' => $formattedRules,
        ],
        'timezone' => date_default_timezone_get(),
        'server_local_time' => date('Y-m-d H:i:s'),
    ];
}

/**
 * Handle POST routes for Targets & Auto Call Redirect rules.
 */
function handleOasisTargetsAndRedirectActions(PortalEngine $engine, int $tenantId, string $method, string $uri): void
{
    if ($method !== 'POST') {
        return;
    }
    $pdo = $engine->pdo;
    $now = gmdate('Y-m-d H:i:s');

    // 1. Save Team (Workspace-wide) Daily, Weekly & Monthly Targets
    if ($uri === '/targets/team') {
        $dailyCalls = max(0, (int) ($_POST['daily_calls_target'] ?? 0));
        $dailyMins = max(0, (int) ($_POST['daily_duration_target_mins'] ?? 0));
        $weeklyCalls = max(0, (int) ($_POST['weekly_calls_target'] ?? 0));
        $weeklyMins = max(0, (int) ($_POST['weekly_duration_target_mins'] ?? 0));
        $monthlyCalls = max(0, (int) ($_POST['monthly_calls_target'] ?? 0));
        $monthlyMins = max(0, (int) ($_POST['monthly_duration_target_mins'] ?? 0));

        $pdo->prepare("
            UPDATE tenants
            SET daily_calls_target = ?, daily_duration_target_mins = ?,
                weekly_calls_target = ?, weekly_duration_target_mins = ?,
                monthly_calls_target = ?, monthly_duration_target_mins = ?, updated_at = ?
            WHERE id = ?
        ")->execute([$dailyCalls, $dailyMins, $weeklyCalls, $weeklyMins, $monthlyCalls, $monthlyMins, $now, $tenantId]);

        $_SESSION['flash_status'] = 'Saved daily, weekly & monthly team call targets.';
        header('Location: /?tab=targets');
        exit;
    }

    // 2. Save Per-Phone / Per-Agent Daily, Weekly & Monthly Targets
    if ($uri === '/targets/agent') {
        $agentId = (int) ($_POST['agent_id'] ?? 0);
        if ($agentId > 0) {
            $dailyCalls = max(0, (int) ($_POST['daily_calls_target'] ?? 0));
            $dailyMins = max(0, (int) ($_POST['daily_duration_target_mins'] ?? 0));
            $weeklyCalls = max(0, (int) ($_POST['weekly_calls_target'] ?? 0));
            $weeklyMins = max(0, (int) ($_POST['weekly_duration_target_mins'] ?? 0));
            $monthlyCalls = max(0, (int) ($_POST['monthly_calls_target'] ?? 0));
            $monthlyMins = max(0, (int) ($_POST['monthly_duration_target_mins'] ?? 0));

            $pdo->prepare("
                UPDATE agents
                SET daily_calls_target = ?, daily_duration_target_mins = ?,
                    weekly_calls_target = ?, weekly_duration_target_mins = ?,
                    monthly_calls_target = ?, monthly_duration_target_mins = ?, updated_at = ?
                WHERE id = ? AND tenant_id = ?
            ")->execute([$dailyCalls, $dailyMins, $weeklyCalls, $weeklyMins, $monthlyCalls, $monthlyMins, $now, $agentId, $tenantId]);

            $_SESSION['flash_status'] = 'Updated daily, weekly & monthly target for selected phone.';
        }
        header('Location: /?tab=targets');
        exit;
    }

    // 3. Create Auto Call Redirect Schedule Rule
    if ($uri === '/redirect-rules/create') {
        $label = trim((string) ($_POST['label'] ?? 'After-Hours Redirect')) ?: 'After-Hours Redirect';
        $forwardTo = preg_replace('/[^\d+\s-]/', '', trim((string) ($_POST['forward_to_number'] ?? ''))) ?: '';
        $mode = strtoupper(trim((string) ($_POST['redirect_mode'] ?? 'ALL')));
        if (!in_array($mode, ['ALL', 'NO_ANSWER', 'BUSY', 'UNREACHABLE'], true)) {
            $mode = 'ALL';
        }
        $startTime = trim((string) ($_POST['start_time'] ?? '17:00'));
        $endTime = trim((string) ($_POST['end_time'] ?? '08:00'));
        $agentIdRaw = trim((string) ($_POST['agent_id'] ?? ''));
        $agentId = ($agentIdRaw !== '' && (int) $agentIdRaw > 0) ? (int) $agentIdRaw : null;

        $daysArr = $_POST['days'] ?? ['1', '2', '3', '4', '5'];
        if (!is_array($daysArr) || empty($daysArr)) {
            $daysArr = ['1', '2', '3', '4', '5'];
        }
        $cleanDays = array_values(array_unique(array_filter(array_map('intval', $daysArr), fn ($d) => $d >= 1 && $d <= 7)));
        sort($cleanDays);
        $daysCsv = implode(',', $cleanDays ?: [1, 2, 3, 4, 5]);

        if (strlen(preg_replace('/\D/', '', $forwardTo) ?: '') < 6) {
            $_SESSION['flash_error'] = 'Enter a valid destination phone number to redirect calls to (e.g. +255712345678).';
            header('Location: /?tab=targets');
            exit;
        }
        if (!preg_match('/^\d{2}:\d{2}$/', $startTime) || !preg_match('/^\d{2}:\d{2}$/', $endTime)) {
            $_SESSION['flash_error'] = 'Please pick valid start and end times.';
            header('Location: /?tab=targets');
            exit;
        }

        $pdo->prepare("
            INSERT INTO call_redirect_rules (
                tenant_id, agent_id, label, forward_to_number, redirect_mode,
                start_time, end_time, days_of_week, is_enabled, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
        ")->execute([$tenantId, $agentId, $label, $forwardTo, $mode, $startTime, $endTime, $daysCsv, $now, $now]);

        $_SESSION['flash_status'] = "Scheduled auto call redirect '{$label}' ({$startTime}–{$endTime} → {$forwardTo}). Synced to Android phones automatically.";
        header('Location: /?tab=targets');
        exit;
    }

    // 4. Pause / Resume Call Redirect Rule
    if ($uri === '/redirect-rules/toggle') {
        $ruleId = (int) ($_POST['rule_id'] ?? 0);
        if ($ruleId > 0) {
            $pdo->prepare("
                UPDATE call_redirect_rules
                SET is_enabled = CASE WHEN is_enabled = 1 THEN 0 ELSE 1 END, updated_at = ?
                WHERE id = ? AND tenant_id = ?
            ")->execute([$now, $ruleId, $tenantId]);
            $_SESSION['flash_status'] = 'Updated call redirect schedule status.';
        }
        header('Location: /?tab=targets');
        exit;
    }

    // 5. Delete Call Redirect Rule
    if ($uri === '/redirect-rules/delete') {
        $ruleId = (int) ($_POST['rule_id'] ?? 0);
        if ($ruleId > 0) {
            $pdo->prepare("DELETE FROM call_redirect_rules WHERE id = ? AND tenant_id = ?")
                ->execute([$ruleId, $tenantId]);
            $_SESSION['flash_status'] = 'Removed call redirect schedule.';
        }
        header('Location: /?tab=targets');
        exit;
    }
}

/**
 * Render the clean Google Workspace style Targets & Auto Call Redirect tab (`/?tab=targets`).
 */
function renderOasisTargetsAndRedirectTab(
    PDO $pdo,
    array $tenant,
    array $agents,
    array $targetsSummary,
    string $csrfToken
): void {
    $tenantId = (int) $tenant['id'];
    $rStmt = $pdo->prepare("
        SELECT r.*, a.name AS agent_name
        FROM call_redirect_rules r
        LEFT JOIN agents a ON a.id = r.agent_id
        WHERE r.tenant_id = ?
        ORDER BY r.is_enabled DESC, r.id DESC
    ");
    $rStmt->execute([$tenantId]);
    $redirectRules = $rStmt->fetchAll();

    $dayChoices = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
    ?>
    <div class="space-y-6">
        <!-- SECTION A: Daily & Monthly Call Targets -->
        <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold text-[#202124] dark:text-white">Call Targets (Per Day, Per Week &amp; Per Month)</h2>
                    <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-0.5">Set target number of calls and talk duration (minutes) for your team or individually per phone.</p>
                </div>
                <div class="flex items-center gap-2">
                    <span class="px-2.5 py-1 rounded-full bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] text-xs font-medium">
                        Week: <?= (int) $targetsSummary['week_calls'] ?> calls • <?= (int) $targetsSummary['week_mins'] ?> min
                    </span>
                    <a href="/?tab=analytics" class="px-3 py-1 rounded-lg bg-[#202124] dark:bg-white text-white dark:text-[#202124] text-xs font-medium">Target vs Actual Report &rarr;</a>
                </div>
            </div>

            <!-- Team Default Target Form -->
            <form method="POST" action="/targets/team" class="rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] p-4 space-y-4">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-[#5F6368] dark:text-slate-400">Workspace / Team Targets</h3>
                    <span class="text-[11px] text-[#5F6368] dark:text-slate-400">Enter 0 to leave a target unset</span>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-[#3C4043] dark:text-slate-300 mb-1">Calls / Day</label>
                        <input type="number" min="0" name="daily_calls_target" value="<?= (int) ($tenant['daily_calls_target'] ?? 0) ?>"
                               class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#1B1F27] px-3 py-2 text-sm font-medium">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-[#3C4043] dark:text-slate-300 mb-1">Mins / Day</label>
                        <input type="number" min="0" name="daily_duration_target_mins" value="<?= (int) ($tenant['daily_duration_target_mins'] ?? 0) ?>"
                               class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#1B1F27] px-3 py-2 text-sm font-medium">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-[#3C4043] dark:text-slate-300 mb-1">Calls / Week</label>
                        <input type="number" min="0" name="weekly_calls_target" value="<?= (int) ($tenant['weekly_calls_target'] ?? 0) ?>"
                               class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#1B1F27] px-3 py-2 text-sm font-medium">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-[#3C4043] dark:text-slate-300 mb-1">Mins / Week</label>
                        <input type="number" min="0" name="weekly_duration_target_mins" value="<?= (int) ($tenant['weekly_duration_target_mins'] ?? 0) ?>"
                               class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#1B1F27] px-3 py-2 text-sm font-medium">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-[#3C4043] dark:text-slate-300 mb-1">Calls / Month</label>
                        <input type="number" min="0" name="monthly_calls_target" value="<?= (int) ($tenant['monthly_calls_target'] ?? 0) ?>"
                               class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#1B1F27] px-3 py-2 text-sm font-medium">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-[#3C4043] dark:text-slate-300 mb-1">Mins / Month</label>
                        <input type="number" min="0" name="monthly_duration_target_mins" value="<?= (int) ($tenant['monthly_duration_target_mins'] ?? 0) ?>"
                               class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#1B1F27] px-3 py-2 text-sm font-medium">
                    </div>
                </div>
                <div class="flex justify-end">
                    <button type="submit" class="px-4 py-2 rounded-lg bg-[#1A73E8] hover:bg-blue-700 text-white text-xs font-medium transition">
                        Save Team Targets
                    </button>
                </div>
            </form>

            <!-- Per-Phone / Per-Agent Targets Table -->
            <div>
                <h3 class="text-xs font-semibold uppercase tracking-wider text-[#5F6368] dark:text-slate-400 mb-3">Per-Phone Targets &amp; Live Progress</h3>
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="border-b border-[#E8EAED] dark:border-[#2D333E] text-[#5F6368] dark:text-slate-400">
                                <th class="py-2.5 px-2 font-medium">Phone / Agent</th>
                                <th class="py-2.5 px-2 font-medium">Today / Week</th>
                                <th class="py-2.5 px-2 font-medium">Calls/Day</th>
                                <th class="py-2.5 px-2 font-medium">Mins/Day</th>
                                <th class="py-2.5 px-2 font-medium">Calls/Wk</th>
                                <th class="py-2.5 px-2 font-medium">Mins/Wk</th>
                                <th class="py-2.5 px-2 font-medium">Calls/Mo</th>
                                <th class="py-2.5 px-2 font-medium">Mins/Mo</th>
                                <th class="py-2.5 px-2 font-medium text-right">Save</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#F1F3F4] dark:divide-[#2D333E]">
                            <?php foreach ($agents as $ag):
                                $aid = (int) $ag['id'];
                                $pa = $targetsSummary['per_agent'][$aid] ?? [
                                    'today_calls' => 0, 'today_mins' => 0, 'week_calls' => 0, 'week_mins' => 0,
                                    'month_calls' => 0, 'month_mins' => 0,
                                    'daily_calls_target' => 0, 'daily_duration_target_mins' => 0,
                                    'weekly_calls_target' => 0, 'weekly_duration_target_mins' => 0,
                                    'monthly_calls_target' => 0, 'monthly_duration_target_mins' => 0,
                                ];
                                $formId = 'agentTargetForm_' . $aid;
                            ?>
                                <tr class="hover:bg-[#F8F9FA] dark:hover:bg-white/[0.02]">
                                    <td class="py-3 px-2">
                                        <p class="font-semibold text-sm text-[#202124] dark:text-white"><?= htmlspecialchars((string) $ag['name']) ?></p>
                                        <p class="text-[11px] text-[#5F6368] dark:text-slate-400"><?= htmlspecialchars((string) ($ag['device_model'] ?: 'Code ' . $ag['pairing_code'])) ?></p>
                                    </td>
                                    <td class="py-3 px-2 whitespace-nowrap">
                                        <p class="font-medium text-[#202124] dark:text-white">
                                            Today: <?= (int) $pa['today_calls'] ?> (<?= (int) $pa['today_mins'] ?>m)
                                        </p>
                                        <p class="text-[11px] text-[#5F6368] dark:text-slate-400">
                                            Week: <?= (int) $pa['week_calls'] ?> (<?= (int) $pa['week_mins'] ?>m)
                                        </p>
                                    </td>
                                    <td class="py-3 px-1">
                                        <form id="<?= $formId ?>" method="POST" action="/targets/agent">
                                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="agent_id" value="<?= $aid ?>">
                                        </form>
                                        <input form="<?= $formId ?>" type="number" min="0" name="daily_calls_target" value="<?= (int) $pa['daily_calls_target'] ?>"
                                               class="w-14 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#13161B] px-2 py-1.5 text-xs">
                                    </td>
                                    <td class="py-3 px-1">
                                        <input form="<?= $formId ?>" type="number" min="0" name="daily_duration_target_mins" value="<?= (int) $pa['daily_duration_target_mins'] ?>"
                                               class="w-14 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#13161B] px-2 py-1.5 text-xs">
                                    </td>
                                    <td class="py-3 px-1">
                                        <input form="<?= $formId ?>" type="number" min="0" name="weekly_calls_target" value="<?= (int) $pa['weekly_calls_target'] ?>"
                                               class="w-16 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#13161B] px-2 py-1.5 text-xs">
                                    </td>
                                    <td class="py-3 px-1">
                                        <input form="<?= $formId ?>" type="number" min="0" name="weekly_duration_target_mins" value="<?= (int) $pa['weekly_duration_target_mins'] ?>"
                                               class="w-16 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#13161B] px-2 py-1.5 text-xs">
                                    </td>
                                    <td class="py-3 px-1">
                                        <input form="<?= $formId ?>" type="number" min="0" name="monthly_calls_target" value="<?= (int) $pa['monthly_calls_target'] ?>"
                                               class="w-16 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#13161B] px-2 py-1.5 text-xs">
                                    </td>
                                    <td class="py-3 px-1">
                                        <input form="<?= $formId ?>" type="number" min="0" name="monthly_duration_target_mins" value="<?= (int) $pa['monthly_duration_target_mins'] ?>"
                                               class="w-16 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#13161B] px-2 py-1.5 text-xs">
                                    </td>
                                    <td class="py-3 px-2 text-right">
                                        <button form="<?= $formId ?>" type="submit" class="px-3 py-1.5 rounded-lg bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] hover:bg-[#1A73E8] hover:text-white font-medium transition">
                                            Save
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- SECTION B: Scheduled Auto Call Redirect (Time-Based Call Forwarding) -->
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <!-- Create Schedule Card -->
            <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-4">
                <div>
                    <h2 class="text-base font-semibold text-[#202124] dark:text-white">Auto Call Redirect</h2>
                    <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-0.5">Automatically forward calls to another number during specific hours (after-hours, lunch break, weekends) using GSM carrier call forwarding.</p>
                </div>

                <form method="POST" action="/redirect-rules/create" class="space-y-3.5">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">

                    <div>
                        <label class="block text-xs font-medium text-[#3C4043] dark:text-slate-300 mb-1">Rule Name</label>
                        <input type="text" name="label" required placeholder="e.g. After-Hours to Manager" value="After-Hours Redirect"
                               class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-sm">
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-[#3C4043] dark:text-slate-300 mb-1">Apply to Phone</label>
                        <select name="agent_id" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-sm">
                            <option value="">All Connected Phones</option>
                            <?php foreach ($agents as $ag): ?>
                                <option value="<?= (int) $ag['id'] ?>"><?= htmlspecialchars((string) $ag['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-[#3C4043] dark:text-slate-300 mb-1">Redirect Calls To Number</label>
                        <input type="tel" name="forward_to_number" required placeholder="+255 712 345 678"
                               class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-sm font-mono">
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-[#3C4043] dark:text-slate-300 mb-1">Redirect Condition</label>
                        <select name="redirect_mode" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-sm">
                            <option value="ALL">All Incoming Calls (*21*)</option>
                            <option value="NO_ANSWER">When Unanswered (*61*)</option>
                            <option value="BUSY">When Busy (*67*)</option>
                            <option value="UNREACHABLE">When Phone Off / Unreachable (*62*)</option>
                        </select>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-[#3C4043] dark:text-slate-300 mb-1">Start Time</label>
                            <input type="time" name="start_time" value="17:00" required
                                   class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-[#3C4043] dark:text-slate-300 mb-1">End Time</label>
                            <input type="time" name="end_time" value="08:00" required
                                   class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-sm">
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-[#3C4043] dark:text-slate-300 mb-1.5">Active Days</label>
                        <div class="flex flex-wrap gap-1.5">
                            <?php foreach ($dayChoices as $dNum => $dLabel): ?>
                                <label class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] text-xs cursor-pointer">
                                    <input type="checkbox" name="days[]" value="<?= $dNum ?>" <?= $dNum <= 5 ? 'checked' : '' ?> class="accent-[#1A73E8]">
                                    <span><?= $dLabel ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <button type="submit" class="w-full py-2.5 rounded-lg bg-[#F47F16] hover:bg-orange-600 text-white text-sm font-medium transition">
                        + Add Auto-Redirect Schedule
                    </button>
                </form>

                <div class="rounded-lg bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] p-3 text-[11px] text-[#5F6368] dark:text-slate-400 leading-relaxed">
                    <strong>How it works:</strong> Paired Android phones receive these rules automatically and trigger standard GSM carrier call forwarding (<code>*21*number#</code> on / <code>##21#</code> off) at the scheduled hours — works on Vodacom, Airtel, Yas/Tigo, Halotel &amp; Safaricom SIMs.
                </div>
            </div>

            <!-- Active Schedules List -->
            <div class="lg:col-span-2 rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-4">
                <div class="flex items-center justify-between">
                    <div>
                        <h2 class="text-base font-semibold text-[#202124] dark:text-white">Active Redirect Schedules</h2>
                        <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-0.5">Local server time: <?= date('D, H:i') ?> (<?= htmlspecialchars(date_default_timezone_get()) ?>)</p>
                    </div>
                    <span class="text-xs font-medium text-[#5F6368] dark:text-slate-400"><?= count($redirectRules) ?> rule<?= count($redirectRules) === 1 ? '' : 's' ?></span>
                </div>

                <?php if (empty($redirectRules)): ?>
                    <div class="rounded-xl border border-dashed border-[#DADCE0] dark:border-[#2D333E] p-10 text-center space-y-1.5">
                        <p class="text-sm font-medium text-[#202124] dark:text-white">No call redirect schedules yet</p>
                        <p class="text-xs text-[#5F6368] dark:text-slate-400">Create a rule on the left to automatically forward after-hours, lunch-break, or weekend calls to another phone number.</p>
                    </div>
                <?php else: ?>
                    <div class="space-y-3">
                        <?php foreach ($redirectRules as $rule):
                            $isEnabled = (int) $rule['is_enabled'] === 1;
                            $isActiveNow = oasisIsRedirectRuleActiveNow($rule);
                            $mmi = oasisRedirectMmiCodes((string) $rule['redirect_mode'], (string) $rule['forward_to_number']);
                        ?>
                            <div class="rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-4 flex flex-wrap items-center justify-between gap-4">
                                <div class="space-y-1 min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <p class="text-sm font-semibold text-[#202124] dark:text-white"><?= htmlspecialchars((string) $rule['label']) ?></p>
                                        <?php if ($isActiveNow): ?>
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-emerald-500/15 text-emerald-700 dark:text-emerald-400 text-[10px] font-semibold">
                                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span> ACTIVE NOW
                                            </span>
                                        <?php elseif ($isEnabled): ?>
                                            <span class="px-2 py-0.5 rounded-full bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] text-[10px] font-semibold">SCHEDULED</span>
                                        <?php else: ?>
                                            <span class="px-2 py-0.5 rounded-full bg-slate-200 dark:bg-slate-700 text-slate-600 dark:text-slate-300 text-[10px] font-semibold">PAUSED</span>
                                        <?php endif; ?>
                                    </div>
                                    <p class="text-xs text-[#3C4043] dark:text-slate-300">
                                        <strong><?= htmlspecialchars((string) ($rule['agent_name'] ?: 'All Connected Phones')) ?></strong>
                                        &rarr; Forward <strong><?= htmlspecialchars($mmi['label']) ?></strong> to
                                        <span class="font-mono font-semibold text-[#1A73E8] dark:text-[#8AB4F8]"><?= htmlspecialchars((string) $rule['forward_to_number']) ?></span>
                                    </p>
                                    <p class="text-[11px] text-[#5F6368] dark:text-slate-400">
                                        Hours: <strong><?= htmlspecialchars((string) $rule['start_time']) ?> – <?= htmlspecialchars((string) $rule['end_time']) ?></strong>
                                        • Days: <?= htmlspecialchars(oasisFormatRedirectDays((string) $rule['days_of_week'])) ?>
                                        • GSM: <code class="font-mono"><?= htmlspecialchars($mmi['activate']) ?></code> / <code class="font-mono"><?= htmlspecialchars($mmi['cancel']) ?></code>
                                    </p>
                                </div>

                                <div class="flex items-center gap-2 shrink-0">
                                    <form method="POST" action="/redirect-rules/toggle">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="rule_id" value="<?= (int) $rule['id'] ?>">
                                        <button type="submit" class="px-3 py-1.5 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] hover:bg-[#F1F3F4] dark:hover:bg-white/5 text-xs font-medium transition">
                                            <?= $isEnabled ? 'Pause' : 'Resume' ?>
                                        </button>
                                    </form>
                                    <form method="POST" action="/redirect-rules/delete">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="rule_id" value="<?= (int) $rule['id'] ?>">
                                        <button type="submit" class="px-3 py-1.5 rounded-lg bg-rose-500/10 text-rose-600 dark:text-rose-400 hover:bg-rose-600 hover:text-white text-xs font-medium transition">
                                            Delete
                                        </button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php
}
