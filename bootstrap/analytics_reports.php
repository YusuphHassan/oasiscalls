<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

/**
 * Compute full-month stacked category data, day-by-day Target vs Actual attainment,
 * and smart data-driven Analytical Recommendations for Oasis Calls.
 */
function oasisComputeMonthlyAnalytics(
    array $tenant,
    array $agents,
    array $allCalls,
    string $monthYm,
    ?int $agentFilterId = null
): array {
    if (!preg_match('/^\d{4}-\d{2}$/', $monthYm)) {
        $monthYm = date('Y-m');
    }
    $firstDayTs = strtotime($monthYm . '-01 00:00:00') ?: strtotime(date('Y-m-01 00:00:00'));
    $daysInMonth = (int) date('t', $firstDayTs);
    $monthLabel = date('F Y', $firstDayTs);
    $monthStart = $firstDayTs;
    $monthEnd = strtotime(date('Y-m-t 23:59:59', $firstDayTs));

    // Resolve effective Daily / Weekly / Monthly targets (filtered by selected agent if set)
    $dailyCallsTarget = 0;
    $dailyMinsTarget = 0;
    $weeklyCallsTarget = 0;
    $weeklyMinsTarget = 0;
    $monthlyCallsTarget = 0;
    $monthlyMinsTarget = 0;

    if ($agentFilterId !== null && $agentFilterId > 0) {
        foreach ($agents as $ag) {
            if ((int) $ag['id'] === $agentFilterId) {
                $dailyCallsTarget = (int) ($ag['daily_calls_target'] ?? 0) ?: (int) ($tenant['daily_calls_target'] ?? 0);
                $dailyMinsTarget = (int) ($ag['daily_duration_target_mins'] ?? 0) ?: (int) ($tenant['daily_duration_target_mins'] ?? 0);
                $weeklyCallsTarget = (int) ($ag['weekly_calls_target'] ?? 0) ?: (int) ($tenant['weekly_calls_target'] ?? 0);
                $weeklyMinsTarget = (int) ($ag['weekly_duration_target_mins'] ?? 0) ?: (int) ($tenant['weekly_duration_target_mins'] ?? 0);
                $monthlyCallsTarget = (int) ($ag['monthly_calls_target'] ?? 0) ?: (int) ($tenant['monthly_calls_target'] ?? 0);
                $monthlyMinsTarget = (int) ($ag['monthly_duration_target_mins'] ?? 0) ?: (int) ($tenant['monthly_duration_target_mins'] ?? 0);
                break;
            }
        }
    } else {
        $sumDC = 0; $sumDM = 0; $sumWC = 0; $sumWM = 0; $sumMC = 0; $sumMM = 0;
        foreach ($agents as $ag) {
            $sumDC += (int) ($ag['daily_calls_target'] ?? 0);
            $sumDM += (int) ($ag['daily_duration_target_mins'] ?? 0);
            $sumWC += (int) ($ag['weekly_calls_target'] ?? 0);
            $sumWM += (int) ($ag['weekly_duration_target_mins'] ?? 0);
            $sumMC += (int) ($ag['monthly_calls_target'] ?? 0);
            $sumMM += (int) ($ag['monthly_duration_target_mins'] ?? 0);
        }
        $dailyCallsTarget = (int) ($tenant['daily_calls_target'] ?? 0) ?: $sumDC;
        $dailyMinsTarget = (int) ($tenant['daily_duration_target_mins'] ?? 0) ?: $sumDM;
        $weeklyCallsTarget = (int) ($tenant['weekly_calls_target'] ?? 0) ?: $sumWC;
        $weeklyMinsTarget = (int) ($tenant['weekly_duration_target_mins'] ?? 0) ?: $sumWM;
        $monthlyCallsTarget = (int) ($tenant['monthly_calls_target'] ?? 0) ?: $sumMC;
        $monthlyMinsTarget = (int) ($tenant['monthly_duration_target_mins'] ?? 0) ?: $sumMM;
    }

    // Initialize day buckets 1..daysInMonth
    $days = [];
    for ($d = 1; $d <= $daysInMonth; $d++) {
        $dTs = strtotime(sprintf('%s-%02d 00:00:00', $monthYm, $d));
        $days[$d] = [
            'day' => $d,
            'date' => sprintf('%s-%02d', $monthYm, $d),
            'label' => date('d M', $dTs),
            'weekday' => date('D', $dTs),
            'is_future' => $dTs > strtotime('today 23:59:59'),
            'total' => 0,
            'incoming' => 0,
            'outgoing' => 0,
            'missed' => 0,
            'rejected' => 0,
            'connected' => 0,
            'duration_sec' => 0,
            'duration_mins' => 0,
            'calls_pct' => 0,
            'duration_pct' => 0,
            'achieved' => false,
        ];
    }

    $hourlyTotal = array_fill(0, 24, 0);
    $hourlyMissed = array_fill(0, 24, 0);
    $hourlyOutTotal = array_fill(0, 24, 0);
    $hourlyOutConnected = array_fill(0, 24, 0);
    $monthTotals = [
        'total' => 0, 'incoming' => 0, 'outgoing' => 0, 'missed' => 0, 'rejected' => 0,
        'connected' => 0, 'never_attended' => 0, 'not_pickup' => 0, 'duration_sec' => 0, 'recordings_count' => 0,
    ];
    $agentMonthCounts = [];
    foreach ($agents as $ag) {
        $agentMonthCounts[(int) $ag['id']] = ['name' => (string) $ag['name'], 'calls' => 0, 'mins' => 0, 'sec' => 0, 'missed' => 0];
    }

    // Current week bounds (Monday 00:00 .. Sunday 23:59)
    $weekStart = strtotime('monday this week 00:00:00');
    $weekEnd = strtotime('sunday this week 23:59:59');
    $weekCalls = 0;
    $weekSec = 0;

    foreach ($allCalls as $c) {
        if ($agentFilterId !== null && $agentFilterId > 0 && (int) ($c['agent_id'] ?? 0) !== $agentFilterId) {
            continue;
        }
        $rawTs = (int) ($c['call_timestamp'] ?? 0);
        $sec = $rawTs > 20000000000 ? (int) floor($rawTs / 1000) : $rawTs;
        $dur = max(0, (int) ($c['duration_seconds'] ?? 0));

        if ($sec >= $weekStart && $sec <= $weekEnd) {
            $weekCalls++;
            $weekSec += $dur;
        }

        if ($sec < $monthStart || $sec > $monthEnd) {
            continue;
        }

        $dayNum = (int) date('j', $sec);
        $hour = (int) date('G', $sec);
        $type = strtoupper((string) ($c['call_type'] ?? 'OUTGOING'));
        $isResolved = (int) ($c['is_resolved'] ?? 0) === 1;

        if (!isset($days[$dayNum])) {
            continue;
        }

        $days[$dayNum]['total']++;
        $days[$dayNum]['duration_sec'] += $dur;
        $monthTotals['total']++;
        $monthTotals['duration_sec'] += $dur;
        $hourlyTotal[$hour]++;

        if (!empty($c['cloud_recording_url']) || !empty($c['local_recording_uri'])) {
            $monthTotals['recordings_count']++;
        }

        if ($dur > 0) {
            $days[$dayNum]['connected']++;
            $monthTotals['connected']++;
        }

        if ($type === 'INCOMING') {
            $days[$dayNum]['incoming']++;
            $monthTotals['incoming']++;
        } elseif ($type === 'OUTGOING') {
            $days[$dayNum]['outgoing']++;
            $monthTotals['outgoing']++;
            $hourlyOutTotal[$hour]++;
            if ($dur > 0) {
                $hourlyOutConnected[$hour]++;
            } else {
                $monthTotals['not_pickup']++;
            }
        } elseif ($type === 'MISSED') {
            $days[$dayNum]['missed']++;
            $monthTotals['missed']++;
            $hourlyMissed[$hour]++;
            if (!$isResolved) {
                $monthTotals['never_attended']++;
            }
        } elseif ($type === 'REJECTED') {
            $days[$dayNum]['rejected']++;
            $monthTotals['rejected']++;
            $hourlyMissed[$hour]++;
            if (!$isResolved) {
                $monthTotals['never_attended']++;
            }
        }

        $aid = (int) ($c['agent_id'] ?? 0);
        if ($aid > 0 && isset($agentMonthCounts[$aid])) {
            $agentMonthCounts[$aid]['calls']++;
            $agentMonthCounts[$aid]['sec'] += $dur;
            if ($type === 'MISSED' || $type === 'REJECTED') {
                $agentMonthCounts[$aid]['missed']++;
            }
        }
    }

    // Compute per-day percentages & Target Achieved summary
    $daysAchievedCount = 0;
    $activeDaysCount = 0;
    $bestDay = null;
    foreach ($days as $d => $row) {
        $mins = (int) round($row['duration_sec'] / 60);
        $callsPct = $dailyCallsTarget > 0 ? (int) round(($row['total'] / $dailyCallsTarget) * 100) : 0;
        $durPct = $dailyMinsTarget > 0 ? (int) round(($mins / $dailyMinsTarget) * 100) : 0;

        $achieved = false;
        if ($dailyCallsTarget > 0 && $dailyMinsTarget > 0) {
            $achieved = ($callsPct >= 100 && $durPct >= 100);
        } elseif ($dailyCallsTarget > 0) {
            $achieved = ($callsPct >= 100);
        } elseif ($dailyMinsTarget > 0) {
            $achieved = ($durPct >= 100);
        }

        $days[$d]['duration_mins'] = $mins;
        $days[$d]['calls_pct'] = $callsPct;
        $days[$d]['duration_pct'] = $durPct;
        $days[$d]['achieved'] = $achieved;

        if ($row['total'] > 0) {
            $activeDaysCount++;
            if ($bestDay === null || $row['total'] > $bestDay['total']) {
                $bestDay = $days[$d];
            }
        }
        if ($achieved) {
            $daysAchievedCount++;
        }
    }

    foreach ($agentMonthCounts as $aid => $am) {
        $agentMonthCounts[$aid]['mins'] = (int) round($am['sec'] / 60);
    }

    $monthMins = (int) round($monthTotals['duration_sec'] / 60);
    $weekMins = (int) round($weekSec / 60);
    $avgConnSec = $monthTotals['connected'] > 0 ? (int) round($monthTotals['duration_sec'] / $monthTotals['connected']) : 0;
    $connectRate = $monthTotals['total'] > 0 ? round(($monthTotals['connected'] / $monthTotals['total']) * 100, 1) : 0.0;

    // Generate Smart Data-Driven Business Recommendations
    $recommendations = [];

    // 1. Missed Call & Peak Hour Recommendation
    $peakHour = array_keys($hourlyTotal, max($hourlyTotal))[0] ?? 9;
    $peakCount = $hourlyTotal[$peakHour] ?? 0;
    $peakMissedHour = array_keys($hourlyMissed, max($hourlyMissed))[0] ?? 9;
    $peakMissedCount = $hourlyMissed[$peakMissedHour] ?? 0;

    if ($monthTotals['never_attended'] > 0) {
        $recommendations[] = [
            'priority' => 'high',
            'category' => 'Missed Call Recovery',
            'title' => "{$monthTotals['never_attended']} unanswered caller(s) still need callbacks",
            'detail' => "You have {$monthTotals['never_attended']} unresolved Never Attended call(s) in {$monthLabel}. Calling back missed prospects within 15 minutes typically recovers 35–50% of lost inquiries.",
            'action_label' => 'Open Missed Calls',
            'action_url' => '/?tab=missed',
        ];
    }

    if ($peakMissedCount >= 2) {
        $hrStart = sprintf('%02d:00', $peakMissedHour);
        $hrEnd = sprintf('%02d:00', ($peakMissedHour + 1) % 24);
        $recommendations[] = [
            'priority' => 'high',
            'category' => 'Peak Hour Staffing & Auto-Redirect',
            'title' => "Highest missed calls happen between {$hrStart} and {$hrEnd}",
            'detail' => "{$peakMissedCount} call(s) were missed or rejected during {$hrStart}–{$hrEnd}. Add a backup phone or enable Scheduled Auto Call Redirect during that hour so overflow calls ring another agent.",
            'action_label' => 'Schedule Auto-Redirect',
            'action_url' => '/?tab=targets',
        ];
    } elseif ($peakCount > 0) {
        $hrStart = sprintf('%02d:00', $peakHour);
        $hrEnd = sprintf('%02d:00', ($peakHour + 1) % 24);
        $recommendations[] = [
            'priority' => 'info',
            'category' => 'Peak Demand Window',
            'title' => "Busiest call hour is {$hrStart} – {$hrEnd} ({$peakCount} calls)",
            'detail' => "Ensure all work phones are charged, online, and staffed during {$hrStart}–{$hrEnd} to keep answer rates high.",
            'action_label' => 'View Connected Phones',
            'action_url' => '/?tab=agents',
        ];
    }

    // 2. Target Pacing Recommendation (Daily / Weekly / Monthly)
    if ($dailyCallsTarget === 0 && $weeklyCallsTarget === 0 && $monthlyCallsTarget === 0) {
        $recommendations[] = [
            'priority' => 'medium',
            'category' => 'Goal Setting',
            'title' => 'Set Daily, Weekly & Monthly call targets',
            'detail' => 'No call targets are configured yet. Setting clear daily & weekly call and talk-time targets unlocks automated achievement tracking and daily pacing alerts.',
            'action_label' => 'Set Targets Now',
            'action_url' => '/?tab=targets',
        ];
    } else {
        if ($monthlyCallsTarget > 0 && $monthYm === date('Y-m')) {
            $remainingCalls = max(0, $monthlyCallsTarget - $monthTotals['total']);
            $remainingDays = max(1, $daysInMonth - (int) date('j') + 1);
            if ($remainingCalls > 0) {
                $neededPerDay = (int) ceil($remainingCalls / $remainingDays);
                $recommendations[] = [
                    'priority' => ($monthTotals['total'] / max(1, $monthlyCallsTarget)) < 0.5 ? 'high' : 'medium',
                    'category' => 'Monthly Target Pacing',
                    'title' => "Need {$neededPerDay} calls/day for the next {$remainingDays} day(s) to hit monthly goal",
                    'detail' => "Currently at {$monthTotals['total']} / {$monthlyCallsTarget} monthly calls (" . round(($monthTotals['total'] / $monthlyCallsTarget) * 100) . "%). Keep daily volume above {$neededPerDay} calls/day to finish on target.",
                    'action_label' => 'Adjust Targets',
                    'action_url' => '/?tab=targets',
                ];
            } else {
                $recommendations[] = [
                    'priority' => 'good',
                    'category' => 'Target Achieved',
                    'title' => "Monthly call target achieved ({$monthTotals['total']} / {$monthlyCallsTarget} calls)!",
                    'detail' => "Your team hit 100%+ of the monthly call goal. Consider raising next month's target by 10–15% to sustain growth.",
                    'action_label' => 'Review Targets',
                    'action_url' => '/?tab=targets',
                ];
            }
        }
        if ($weeklyCallsTarget > 0 && $weekCalls < $weeklyCallsTarget) {
            $remWeekCalls = $weeklyCallsTarget - $weekCalls;
            $remWeekDays = max(1, 7 - (int) date('N') + 1);
            $recDaily = (int) ceil($remWeekCalls / $remWeekDays);
            $recommendations[] = [
                'priority' => 'medium',
                'category' => 'Weekly Target Pacing',
                'title' => "{$remWeekCalls} call(s) remaining to hit this week's target",
                'detail' => "This week: {$weekCalls} / {$weeklyCallsTarget} calls ({$weekMins}" . ($weeklyMinsTarget > 0 ? " / {$weeklyMinsTarget}" : '') . " min). Aim for {$recDaily} calls/day over the remaining {$remWeekDays} day(s) this week.",
                'action_label' => 'Open Leads Dialer',
                'action_url' => '/?tab=leads',
            ];
        }
    }

    // 3. Best Outbound Calling Hour & Call Quality Coaching
    $bestOutHour = null;
    $bestOutRate = -1.0;
    for ($h = 0; $h < 24; $h++) {
        if ($hourlyOutTotal[$h] >= 2) {
            $rate = ($hourlyOutConnected[$h] / $hourlyOutTotal[$h]) * 100;
            if ($rate > $bestOutRate) {
                $bestOutRate = $rate;
                $bestOutHour = $h;
            }
        }
    }
    if ($bestOutHour !== null) {
        $bStart = sprintf('%02d:00', $bestOutHour);
        $bEnd = sprintf('%02d:00', ($bestOutHour + 1) % 24);
        $recommendations[] = [
            'priority' => 'good',
            'category' => 'Outbound Timing Insight',
            'title' => "Highest client answer rate is at {$bStart} – {$bEnd} (" . round($bestOutRate) . "%)",
            'detail' => "Clients answer outbound calls most reliably between {$bStart} and {$bEnd}. Schedule key sales follow-ups and Auto-Dialer campaigns during this window.",
            'action_label' => 'Launch Auto-Dialer',
            'action_url' => '/?tab=leads',
        ];
    }

    if ($monthTotals['connected'] >= 5 && $avgConnSec < 35) {
        $recommendations[] = [
            'priority' => 'medium',
            'category' => 'Conversation Quality',
            'title' => "Average connected call is short ({$avgConnSec}s)",
            'detail' => 'Short connected calls often mean prospects are dropping off early. Review opening scripts and enable Auto Call Recording so managers can coach agents on call openings.',
            'action_label' => 'Inspect Call Logs',
            'action_url' => '/?tab=reports',
        ];
    }

    // 4. Nightly 2:00 AM Backup & Anti-Deletion Hygiene
    $overdueBackupPhones = [];
    $cutoff24h = time() - 36 * 3600;
    foreach ($agents as $ag) {
        if (empty($ag['device_uuid'])) {
            continue;
        }
        $lastB = trim((string) ($ag['last_nightly_backup_at'] ?? ''));
        $lastBTs = $lastB !== '' ? strtotime($lastB . ' UTC') : false;
        if ($lastBTs === false || $lastBTs < $cutoff24h) {
            $overdueBackupPhones[] = (string) $ag['name'];
        }
    }
    if (!empty($overdueBackupPhones)) {
        $recommendations[] = [
            'priority' => 'info',
            'category' => '2:00 AM Permanent Backup',
            'title' => count($overdueBackupPhones) . ' paired phone(s) awaiting nightly 2:00 AM archive',
            'detail' => 'Phones (' . implode(', ', array_slice($overdueBackupPhones, 0, 3)) . ') will automatically upload their full call history at 2:00 AM once updated to the latest app build — protecting records permanently even if staff delete phone logs.',
            'action_label' => 'Check Connected Phones',
            'action_url' => '/?tab=agents',
        ];
    }

    if (empty($recommendations)) {
        $recommendations[] = [
            'priority' => 'good',
            'category' => 'All Systems Healthy',
            'title' => 'Strong call operations — keep syncing daily',
            'detail' => "Your workspace is tracking calls cleanly in {$monthLabel}. As more daily calls sync, Oasis Calls will surface peak-hour, staffing, and target-pacing recommendations automatically.",
            'action_label' => 'View Reports',
            'action_url' => '/?tab=reports',
        ];
    }

    return [
        'month_ym' => $monthYm,
        'month_label' => $monthLabel,
        'days_in_month' => $daysInMonth,
        'days' => $days,
        'totals' => $monthTotals,
        'month_mins' => $monthMins,
        'week_calls' => $weekCalls,
        'week_mins' => $weekMins,
        'avg_connected_sec' => $avgConnSec,
        'connect_rate' => $connectRate,
        'targets' => [
            'daily_calls' => $dailyCallsTarget,
            'daily_mins' => $dailyMinsTarget,
            'weekly_calls' => $weeklyCallsTarget,
            'weekly_mins' => $weeklyMinsTarget,
            'monthly_calls' => $monthlyCallsTarget,
            'monthly_mins' => $monthlyMinsTarget,
        ],
        'days_achieved' => $daysAchievedCount,
        'active_days' => $activeDaysCount,
        'best_day' => $bestDay,
        'recommendations' => $recommendations,
        'agent_month_counts' => array_values($agentMonthCounts),
    ];
}

/**
 * Render the clean Google Workspace style Analytics, Whole-Month Stacked Report,
 * Target vs Actual Report, Recommendations & 2:00 AM Backup Archive tab (`/?tab=analytics`).
 */
function renderOasisAnalyticsTab(
    PDO $pdo,
    array $tenant,
    array $agents,
    array $allCalls,
    string $selectedMonth,
    ?int $agentFilterId
): void {
    $tenantId = (int) $tenant['id'];
    $an = oasisComputeMonthlyAnalytics($tenant, $agents, $allCalls, $selectedMonth, $agentFilterId);
    $t = $an['targets'];

    // Fetch latest 2:00 AM permanent backups
    $bStmt = $pdo->prepare("
        SELECT b.*, a.name AS agent_name
        FROM call_backups b
        LEFT JOIN agents a ON a.id = b.agent_id
        WHERE b.tenant_id = ?
        ORDER BY b.id DESC
        LIMIT 10
    ");
    $bStmt->execute([$tenantId]);
    $recentBackups = $bStmt->fetchAll();

    // Prepare Chart.js arrays for Whole Month Stacked Bar Chart
    $dayLabels = [];
    $incSeries = [];
    $outSeries = [];
    $misSeries = [];
    $rejSeries = [];
    $actualCallsSeries = [];
    $actualPctSeries = [];
    foreach ($an['days'] as $dRow) {
        $dayLabels[] = (string) $dRow['day'];
        $incSeries[] = (int) $dRow['incoming'];
        $outSeries[] = (int) $dRow['outgoing'];
        $misSeries[] = (int) $dRow['missed'];
        $rejSeries[] = (int) $dRow['rejected'];
        $actualCallsSeries[] = (int) $dRow['total'];
        $actualPctSeries[] = (int) $dRow['calls_pct'];
    }

    $weekCallsPct = $t['weekly_calls'] > 0 ? round(($an['week_calls'] / $t['weekly_calls']) * 100) : 0;
    $monthCallsPct = $t['monthly_calls'] > 0 ? round(($an['totals']['total'] / $t['monthly_calls']) * 100) : 0;
    ?>
    <div class="space-y-6">
        <!-- Filter Header Bar -->
        <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-4 flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-base font-semibold text-[#202124] dark:text-white">Monthly Analytics &amp; Target Attainment</h2>
                <p class="text-xs text-[#5F6368] dark:text-slate-400">Whole-month category breakdown, Target vs Actual tracking, smart recommendations &amp; 2:00 AM backup archive</p>
            </div>
            <form method="GET" action="/" class="flex flex-wrap items-center gap-2 text-xs">
                <input type="hidden" name="tab" value="analytics">
                <input type="month" name="month" value="<?= htmlspecialchars($an['month_ym']) ?>"
                       class="rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-1.5 text-xs font-medium">
                <?php if (count($agents) > 1): ?>
                    <select name="agent_id" class="rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-1.5 text-xs font-medium">
                        <option value="">All phones</option>
                        <?php foreach ($agents as $ag): ?>
                            <option value="<?= (int) $ag['id'] ?>" <?= $agentFilterId === (int) $ag['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string) $ag['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <button type="submit" class="px-3.5 py-1.5 rounded-lg bg-[#1A73E8] hover:bg-blue-700 text-white font-medium transition">Apply</button>
            </form>
        </div>

        <!-- 1. WHOLE MONTH STACKED BAR CHART (Total Calls by Category in Single Color-Coded Bar per Day) -->
        <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-4">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h3 class="text-sm font-semibold text-[#202124] dark:text-white">Whole Month Calls by Category — <?= htmlspecialchars($an['month_label']) ?></h3>
                    <p class="text-xs text-[#5F6368] dark:text-slate-400">Each day shows total calls made in a single stacked bar, color-coded by category</p>
                </div>
                <div class="flex flex-wrap items-center gap-3 text-xs">
                    <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm bg-[#10B981]"></span>Incoming (<strong><?= (int) $an['totals']['incoming'] ?></strong>)</span>
                    <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm bg-[#F47F16]"></span>Outgoing (<strong><?= (int) $an['totals']['outgoing'] ?></strong>)</span>
                    <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm bg-[#EF4444]"></span>Missed (<strong><?= (int) $an['totals']['missed'] ?></strong>)</span>
                    <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm bg-[#8B5CF6]"></span>Rejected (<strong><?= (int) $an['totals']['rejected'] ?></strong>)</span>
                </div>
            </div>

            <div class="h-72">
                <canvas id="oasisMonthlyStackedChart"></canvas>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 pt-2 border-t border-[#F1F3F4] dark:border-[#2D333E] text-xs">
                <div class="rounded-lg bg-[#F8F9FA] dark:bg-[#13161B] p-3">
                    <p class="text-[#5F6368] dark:text-slate-400">Total Month Calls</p>
                    <p class="text-lg font-semibold text-[#202124] dark:text-white mt-0.5"><?= number_format((int) $an['totals']['total']) ?></p>
                </div>
                <div class="rounded-lg bg-[#F8F9FA] dark:bg-[#13161B] p-3">
                    <p class="text-[#5F6368] dark:text-slate-400">Month Talk Duration</p>
                    <p class="text-lg font-semibold text-[#202124] dark:text-white mt-0.5"><?= number_format((int) $an['month_mins']) ?> min</p>
                </div>
                <div class="rounded-lg bg-[#F8F9FA] dark:bg-[#13161B] p-3">
                    <p class="text-[#5F6368] dark:text-slate-400">Answer Rate</p>
                    <p class="text-lg font-semibold text-emerald-600 dark:text-emerald-400 mt-0.5"><?= $an['connect_rate'] ?>%</p>
                </div>
                <div class="rounded-lg bg-[#F8F9FA] dark:bg-[#13161B] p-3">
                    <p class="text-[#5F6368] dark:text-slate-400">Archived Recordings</p>
                    <p class="text-lg font-semibold text-[#1A73E8] dark:text-[#8AB4F8] mt-0.5"><?= (int) $an['totals']['recordings_count'] ?></p>
                </div>
            </div>
        </div>

        <!-- 2. SMART ANALYTICAL RECOMMENDATIONS -->
        <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-sm font-semibold text-[#202124] dark:text-white">Analytical Insights &amp; Recommendations</h3>
                    <p class="text-xs text-[#5F6368] dark:text-slate-400">Automated operational guidance based on your real call patterns in <?= htmlspecialchars($an['month_label']) ?></p>
                </div>
                <span class="px-2.5 py-1 rounded-full bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] text-xs font-medium"><?= count($an['recommendations']) ?> insights</span>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <?php foreach ($an['recommendations'] as $rec):
                    $borderCls = match ($rec['priority']) {
                        'high' => 'border-l-4 border-l-rose-500 bg-rose-50/40 dark:bg-rose-500/5',
                        'medium' => 'border-l-4 border-l-[#F47F16] bg-orange-50/40 dark:bg-orange-500/5',
                        'good' => 'border-l-4 border-l-emerald-500 bg-emerald-50/40 dark:bg-emerald-500/5',
                        default => 'border-l-4 border-l-[#1A73E8] bg-sky-50/40 dark:bg-sky-500/5',
                    };
                    $pillCls = match ($rec['priority']) {
                        'high' => 'text-rose-700 dark:text-rose-400',
                        'medium' => 'text-[#C2410C] dark:text-[#F47F16]',
                        'good' => 'text-emerald-700 dark:text-emerald-400',
                        default => 'text-[#1967D2] dark:text-[#8AB4F8]',
                    };
                ?>
                    <div class="rounded-xl border border-[#E8EAED] dark:border-[#2D333E] <?= $borderCls ?> p-4 flex flex-col justify-between gap-3">
                        <div>
                            <span class="text-[10px] font-bold uppercase tracking-wider <?= $pillCls ?>"><?= htmlspecialchars($rec['category']) ?></span>
                            <h4 class="text-sm font-semibold text-[#202124] dark:text-white mt-1"><?= htmlspecialchars($rec['title']) ?></h4>
                            <p class="text-xs text-[#5F6368] dark:text-slate-300 mt-1.5 leading-relaxed"><?= htmlspecialchars($rec['detail']) ?></p>
                        </div>
                        <div>
                            <a href="<?= htmlspecialchars($rec['action_url']) ?>" class="inline-flex items-center gap-1 text-xs font-medium text-[#1A73E8] dark:text-[#8AB4F8] hover:underline">
                                <?= htmlspecialchars($rec['action_label']) ?> &rarr;
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- 3. TARGET VS ACTUAL REPORT (Day-by-Day Achievement % + Weekly & Monthly Rollup) -->
        <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h3 class="text-sm font-semibold text-[#202124] dark:text-white">Target vs Actual Report — <?= htmlspecialchars($an['month_label']) ?></h3>
                    <p class="text-xs text-[#5F6368] dark:text-slate-400">
                        Daily Target: <strong><?= $t['daily_calls'] > 0 ? $t['daily_calls'] . ' calls' : 'Not set' ?></strong> /
                        <strong><?= $t['daily_mins'] > 0 ? $t['daily_mins'] . ' min' : 'Not set' ?></strong> •
                        Weekly Target: <strong><?= $t['weekly_calls'] > 0 ? $t['weekly_calls'] . ' calls' : 'Not set' ?></strong> •
                        Monthly Target: <strong><?= $t['monthly_calls'] > 0 ? $t['monthly_calls'] . ' calls' : 'Not set' ?></strong>
                    </p>
                </div>
                <a href="/?tab=targets" class="px-3.5 py-1.5 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] hover:bg-[#F1F3F4] dark:hover:bg-white/5 text-xs font-medium transition">Edit Targets</a>
            </div>

            <!-- Target Attainment KPI Strip -->
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
                <div class="rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-4">
                    <p class="text-xs text-[#5F6368] dark:text-slate-400">Days Target Achieved</p>
                    <p class="text-xl font-semibold text-emerald-600 dark:text-emerald-400 mt-1"><?= (int) $an['days_achieved'] ?> <span class="text-xs font-normal text-[#5F6368]">/ <?= (int) $an['active_days'] ?> active days</span></p>
                </div>
                <div class="rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-4">
                    <p class="text-xs text-[#5F6368] dark:text-slate-400">This Week Attainment</p>
                    <p class="text-xl font-semibold text-[#202124] dark:text-white mt-1"><?= $t['weekly_calls'] > 0 ? $weekCallsPct . '%' : '—' ?></p>
                    <p class="text-[11px] text-[#5F6368]"><?= (int) $an['week_calls'] ?> calls • <?= (int) $an['week_mins'] ?> min</p>
                </div>
                <div class="rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-4">
                    <p class="text-xs text-[#5F6368] dark:text-slate-400">Month Attainment</p>
                    <p class="text-xl font-semibold text-[#202124] dark:text-white mt-1"><?= $t['monthly_calls'] > 0 ? $monthCallsPct . '%' : '—' ?></p>
                    <p class="text-[11px] text-[#5F6368]"><?= (int) $an['totals']['total'] ?> / <?= $t['monthly_calls'] > 0 ? $t['monthly_calls'] : '—' ?> calls</p>
                </div>
                <div class="rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-4">
                    <p class="text-xs text-[#5F6368] dark:text-slate-400">Best Day in Month</p>
                    <p class="text-xl font-semibold text-[#1A73E8] dark:text-[#8AB4F8] mt-1"><?= $an['best_day'] ? htmlspecialchars($an['best_day']['label']) : '—' ?></p>
                    <p class="text-[11px] text-[#5F6368]"><?= $an['best_day'] ? ($an['best_day']['total'] . ' calls • ' . $an['best_day']['duration_mins'] . ' min') : 'No calls yet' ?></p>
                </div>
            </div>

            <!-- Visual Target vs Actual Bar Chart -->
            <div class="h-56">
                <canvas id="oasisTargetVsActualChart"></canvas>
            </div>

            <!-- Day-by-Day Achievement Table -->
            <div class="overflow-x-auto max-h-96 overflow-y-auto border border-[#E8EAED] dark:border-[#2D333E] rounded-xl">
                <table class="w-full text-left border-collapse text-xs">
                    <thead class="sticky top-0 bg-[#F8F9FA] dark:bg-[#13161B] border-b border-[#E8EAED] dark:border-[#2D333E] text-[#5F6368] dark:text-slate-400">
                        <tr>
                            <th class="py-2.5 px-3 font-medium">Date</th>
                            <th class="py-2.5 px-3 font-medium">Calls (Actual / Target)</th>
                            <th class="py-2.5 px-3 font-medium">Calls %</th>
                            <th class="py-2.5 px-3 font-medium">Duration (Actual / Target)</th>
                            <th class="py-2.5 px-3 font-medium">Duration %</th>
                            <th class="py-2.5 px-3 font-medium text-right">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#F1F3F4] dark:divide-[#2D333E]">
                        <?php foreach ($an['days'] as $dRow):
                            if ($dRow['is_future'] && $dRow['total'] === 0) continue;
                            $hasTarget = ($t['daily_calls'] > 0 || $t['daily_mins'] > 0);
                            $pctBadge = !$hasTarget
                                ? ['No Target', 'bg-slate-100 dark:bg-slate-800 text-slate-500']
                                : ($dRow['achieved']
                                    ? ['Achieved ✓', 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400']
                                    : ($dRow['total'] === 0
                                        ? ['No Calls', 'bg-slate-100 dark:bg-slate-800 text-slate-500']
                                        : (max($dRow['calls_pct'], $dRow['duration_pct']) >= 60
                                            ? ['Partial', 'bg-amber-500/15 text-amber-700 dark:text-amber-400']
                                            : ['Below Target', 'bg-rose-500/15 text-rose-600 dark:text-rose-400'])));
                        ?>
                            <tr class="hover:bg-[#F8F9FA] dark:hover:bg-white/[0.02]">
                                <td class="py-2.5 px-3 font-medium text-[#202124] dark:text-white whitespace-nowrap"><?= htmlspecialchars($dRow['weekday'] . ', ' . $dRow['label']) ?></td>
                                <td class="py-2.5 px-3">
                                    <strong><?= (int) $dRow['total'] ?></strong>
                                    <span class="text-[#5F6368]">/ <?= $t['daily_calls'] > 0 ? $t['daily_calls'] : '—' ?></span>
                                </td>
                                <td class="py-2.5 px-3 font-semibold <?= $dRow['calls_pct'] >= 100 ? 'text-emerald-600 dark:text-emerald-400' : 'text-[#202124] dark:text-slate-200' ?>">
                                    <?= $t['daily_calls'] > 0 ? ($dRow['calls_pct'] . '%') : '—' ?>
                                </td>
                                <td class="py-2.5 px-3">
                                    <strong><?= (int) $dRow['duration_mins'] ?> min</strong>
                                    <span class="text-[#5F6368]">/ <?= $t['daily_mins'] > 0 ? ($t['daily_mins'] . ' min') : '—' ?></span>
                                </td>
                                <td class="py-2.5 px-3 font-semibold <?= $dRow['duration_pct'] >= 100 ? 'text-emerald-600 dark:text-emerald-400' : 'text-[#202124] dark:text-slate-200' ?>">
                                    <?= $t['daily_mins'] > 0 ? ($dRow['duration_pct'] . '%') : '—' ?>
                                </td>
                                <td class="py-2.5 px-3 text-right">
                                    <span class="inline-block px-2 py-0.5 rounded-full text-[11px] font-medium <?= $pctBadge[1] ?>"><?= $pctBadge[0] ?></span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- 4. NIGHTLY 2:00 AM PERMANENT CLOUD BACKUP & ANTI-DELETION ARCHIVE -->
        <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h3 class="text-sm font-semibold text-[#202124] dark:text-white">Nightly 2:00 AM Permanent Backup &amp; Tamper Protection</h3>
                    <p class="text-xs text-[#5F6368] dark:text-slate-400">Every paired Android phone automatically archives its full call history at 2:00 AM. Archived cloud logs are append-only — even if staff delete phone call logs, your web data remains intact.</p>
                </div>
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-emerald-500/15 text-emerald-700 dark:text-emerald-400 text-xs font-medium">
                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                    <?= number_format(count($allCalls)) ?> calls permanently archived
                </span>
            </div>

            <?php if (empty($recentBackups)): ?>
                <div class="rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] p-4 text-xs text-[#5F6368] dark:text-slate-400">
                    Waiting for the first scheduled 2:00 AM nightly archive from your paired Android phone(s). Live call syncing continues automatically throughout the day, and every synced record is already stored permanently.
                </div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="border-b border-[#E8EAED] dark:border-[#2D333E] text-[#5F6368] dark:text-slate-400">
                                <th class="py-2 px-2 font-medium">Phone</th>
                                <th class="py-2 px-2 font-medium">Backup Type</th>
                                <th class="py-2 px-2 font-medium">Calls Backed Up</th>
                                <th class="py-2 px-2 font-medium">Total Archived</th>
                                <th class="py-2 px-2 font-medium">Timestamp (UTC)</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#F1F3F4] dark:divide-[#2D333E]">
                            <?php foreach ($recentBackups as $bk): ?>
                                <tr>
                                    <td class="py-2.5 px-2 font-medium text-[#202124] dark:text-white"><?= htmlspecialchars((string) ($bk['agent_name'] ?: 'Phone')) ?></td>
                                    <td class="py-2.5 px-2"><span class="px-2 py-0.5 rounded bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] font-medium">2:00 AM Nightly</span></td>
                                    <td class="py-2.5 px-2 font-semibold"><?= (int) $bk['calls_uploaded'] ?></td>
                                    <td class="py-2.5 px-2"><?= number_format((int) $bk['total_archived_calls']) ?></td>
                                    <td class="py-2.5 px-2 text-[#5F6368]"><?= htmlspecialchars((string) $bk['backed_up_at']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <script>
        (function initOasisAnalyticsCharts() {
            if (typeof Chart === 'undefined') return;
            const isDark = document.documentElement.classList.contains('dark');
            const gridColor = isDark ? 'rgba(148,163,184,0.12)' : 'rgba(95,99,104,0.10)';
            const tickColor = isDark ? '#94A3B8' : '#5F6368';

            const labels = <?= json_encode($dayLabels) ?>;
            const stackedEl = document.getElementById('oasisMonthlyStackedChart');
            if (stackedEl) {
                new Chart(stackedEl, {
                    type: 'bar',
                    data: {
                        labels,
                        datasets: [
                            { label: 'Incoming', data: <?= json_encode($incSeries) ?>, backgroundColor: '#10B981', borderRadius: 2 },
                            { label: 'Outgoing', data: <?= json_encode($outSeries) ?>, backgroundColor: '#F47F16', borderRadius: 2 },
                            { label: 'Missed', data: <?= json_encode($misSeries) ?>, backgroundColor: '#EF4444', borderRadius: 2 },
                            { label: 'Rejected', data: <?= json_encode($rejSeries) ?>, backgroundColor: '#8B5CF6', borderRadius: 2 }
                        ]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: { mode: 'index', intersect: false },
                        plugins: {
                            legend: { display: false },
                            tooltip: {
                                backgroundColor: '#202124',
                                padding: 10,
                                cornerRadius: 8,
                                callbacks: {
                                    title: (items) => 'Day ' + items[0].label + ' — <?= addslashes($an['month_label']) ?>',
                                    footer: (items) => {
                                        const sum = items.reduce((acc, it) => acc + (it.parsed.y || 0), 0);
                                        return 'Total Calls: ' + sum;
                                    }
                                }
                            }
                        },
                        scales: {
                            x: { stacked: true, grid: { display: false }, ticks: { color: tickColor, font: { size: 11 } } },
                            y: { stacked: true, beginAtZero: true, grid: { color: gridColor }, ticks: { precision: 0, color: tickColor, font: { size: 11 } } }
                        }
                    }
                });
            }

            const tvaEl = document.getElementById('oasisTargetVsActualChart');
            if (tvaEl) {
                const actualCalls = <?= json_encode($actualCallsSeries) ?>;
                const dailyTarget = <?= (int) $t['daily_calls'] ?>;
                const barColors = actualCalls.map(v => {
                    if (dailyTarget <= 0) return '#1A73E8';
                    const pct = (v / dailyTarget) * 100;
                    if (pct >= 100) return '#10B981';
                    if (pct >= 60) return '#F47F16';
                    return v > 0 ? '#EF4444' : '#CBD5E1';
                });
                const datasets = [{
                    type: 'bar',
                    label: 'Actual Calls',
                    data: actualCalls,
                    backgroundColor: barColors,
                    borderRadius: 4,
                    maxBarThickness: 20,
                }];
                if (dailyTarget > 0) {
                    datasets.push({
                        type: 'line',
                        label: 'Daily Target (' + dailyTarget + ')',
                        data: labels.map(() => dailyTarget),
                        borderColor: '#1A73E8',
                        borderWidth: 2,
                        borderDash: [5, 4],
                        pointRadius: 0,
                        fill: false,
                    });
                }
                new Chart(tvaEl, {
                    data: { labels, datasets },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: { mode: 'index', intersect: false },
                        plugins: {
                            legend: { display: dailyTarget > 0, labels: { color: tickColor, font: { size: 11 } } },
                            tooltip: {
                                backgroundColor: '#202124',
                                padding: 10,
                                cornerRadius: 8,
                                callbacks: {
                                    afterBody: (items) => {
                                        if (dailyTarget <= 0) return '';
                                        const val = items[0]?.parsed?.y || 0;
                                        return 'Achieved: ' + Math.round((val / dailyTarget) * 100) + '% of daily target';
                                    }
                                }
                            }
                        },
                        scales: {
                            x: { grid: { display: false }, ticks: { color: tickColor, font: { size: 11 } } },
                            y: { beginAtZero: true, grid: { color: gridColor }, ticks: { precision: 0, color: tickColor, font: { size: 11 } } }
                        }
                    }
                });
            }
        })();
    </script>
    <?php
}
