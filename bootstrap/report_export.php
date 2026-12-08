<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

/**
 * Normalize call_timestamp (ms or sec) into Unix seconds.
 */
function oasisCallTimestampSec(array $call): int
{
    $ts = (int) ($call['call_timestamp'] ?? 0);
    return $ts > 20000000000 ? (int) floor($ts / 1000) : $ts;
}

/**
 * Resolve a unified date window for Dashboard, Call Reports, CSV, and PDF exports.
 *
 * Supported ranges:
 *   today | yesterday | last_7_days | last_week | this_month | last_30_days | all | custom
 */
function oasisResolveDateWindow(string $range, string $dateFrom = '', string $dateTo = ''): array
{
    $range = strtolower(trim($range));
    $valid = ['today', 'yesterday', 'last_7_days', 'last_week', 'this_month', 'last_30_days', 'last_90_days', 'all', 'custom'];
    if (!in_array($range, $valid, true)) {
        $range = 'all';
    }

    $todayStr = date('Y-m-d');
    $cleanFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ? $dateFrom : '';
    $cleanTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) ? $dateTo : '';

    // If user explicitly supplied from/to dates without selecting custom, treat as custom
    if ($range === 'custom' || ($cleanFrom !== '' && $cleanTo !== '' && $range === 'custom')) {
        if ($cleanFrom === '' && $cleanTo === '') {
            $cleanFrom = date('Y-m-d', strtotime('-6 days'));
            $cleanTo = $todayStr;
        } elseif ($cleanFrom === '') {
            $cleanFrom = $cleanTo;
        } elseif ($cleanTo === '') {
            $cleanTo = $cleanFrom;
        }
        if ($cleanFrom > $cleanTo) {
            [$cleanFrom, $cleanTo] = [$cleanTo, $cleanFrom];
        }
        $startTs = strtotime($cleanFrom . ' 00:00:00') ?: 0;
        $endTs = strtotime($cleanTo . ' 23:59:59') ?: PHP_INT_MAX;
        $subtitle = ($cleanFrom === $cleanTo)
            ? date('d M Y', $startTs)
            : (date('d M Y', $startTs) . ' – ' . date('d M Y', $endTs));

        return [
            'range' => 'custom',
            'date_from' => $cleanFrom,
            'date_to' => $cleanTo,
            'start_ts' => $startTs,
            'end_ts' => $endTs,
            'label' => 'Custom Range',
            'subtitle' => $subtitle,
        ];
    }

    if ($range === 'today') {
        $startTs = strtotime('today 00:00:00');
        $endTs = strtotime('today 23:59:59');
        return [
            'range' => 'today',
            'date_from' => $todayStr,
            'date_to' => $todayStr,
            'start_ts' => $startTs,
            'end_ts' => $endTs,
            'label' => 'Today',
            'subtitle' => date('d M Y', $startTs),
        ];
    }

    if ($range === 'yesterday') {
        $startTs = strtotime('yesterday 00:00:00');
        $endTs = strtotime('yesterday 23:59:59');
        $yStr = date('Y-m-d', $startTs);
        return [
            'range' => 'yesterday',
            'date_from' => $yStr,
            'date_to' => $yStr,
            'start_ts' => $startTs,
            'end_ts' => $endTs,
            'label' => 'Yesterday',
            'subtitle' => date('d M Y', $startTs),
        ];
    }

    if ($range === 'last_week' || $range === 'last_7_days') {
        $startTs = strtotime('-6 days 00:00:00');
        $endTs = strtotime('today 23:59:59');
        return [
            'range' => $range,
            'date_from' => date('Y-m-d', $startTs),
            'date_to' => $todayStr,
            'start_ts' => $startTs,
            'end_ts' => $endTs,
            'label' => 'Last 7 Days',
            'subtitle' => date('d M', $startTs) . ' – ' . date('d M Y', $endTs),
        ];
    }

    if ($range === 'this_month') {
        $startTs = strtotime(date('Y-m-01') . ' 00:00:00');
        $endTs = strtotime('today 23:59:59');
        return [
            'range' => 'this_month',
            'date_from' => date('Y-m-01'),
            'date_to' => $todayStr,
            'start_ts' => $startTs,
            'end_ts' => $endTs,
            'label' => 'This Month',
            'subtitle' => date('F Y', $startTs),
        ];
    }

    if ($range === 'last_30_days') {
        $startTs = strtotime('-29 days 00:00:00');
        $endTs = strtotime('today 23:59:59');
        return [
            'range' => 'last_30_days',
            'date_from' => date('Y-m-d', $startTs),
            'date_to' => $todayStr,
            'start_ts' => $startTs,
            'end_ts' => $endTs,
            'label' => 'Last 30 Days',
            'subtitle' => date('d M', $startTs) . ' – ' . date('d M Y', $endTs),
        ];
    }

    if ($range === 'last_90_days') {
        $startTs = strtotime('-89 days 00:00:00');
        $endTs = strtotime('today 23:59:59');
        return [
            'range' => 'last_90_days',
            'date_from' => date('Y-m-d', $startTs),
            'date_to' => $todayStr,
            'start_ts' => $startTs,
            'end_ts' => $endTs,
            'label' => 'Last 90 Days',
            'subtitle' => date('d M Y', $startTs) . ' – ' . date('d M Y', $endTs),
        ];
    }

    return [
        'range' => 'all',
        'date_from' => '',
        'date_to' => '',
        'start_ts' => null,
        'end_ts' => null,
        'label' => 'All Time',
        'subtitle' => 'Complete Synced History',
    ];
}

/**
 * Filter calls by date window, category filter, optional agent ID, and search query.
 */
function oasisFilterCalls(
    array $allCalls,
    array $window,
    string $filter = 'all',
    string $searchQuery = '',
    ?int $agentId = null
): array {
    $startTs = $window['start_ts'];
    $endTs = $window['end_ts'];
    $needle = strtolower(trim($searchQuery));

    return array_values(array_filter($allCalls, function (array $c) use ($startTs, $endTs, $filter, $needle, $agentId): bool {
        $sec = oasisCallTimestampSec($c);
        if ($startTs !== null && $sec < $startTs) {
            return false;
        }
        if ($endTs !== null && $sec > $endTs) {
            return false;
        }

        if ($agentId !== null && $agentId > 0 && (int) ($c['agent_id'] ?? 0) !== $agentId) {
            return false;
        }

        $type = strtoupper((string) ($c['call_type'] ?? ''));
        $dur = (int) ($c['duration_seconds'] ?? 0);
        $resolved = (int) ($c['is_resolved'] ?? 1) === 1;

        $matchesFilter = match ($filter) {
            'incoming' => $type === 'INCOMING',
            'outgoing' => $type === 'OUTGOING',
            'missed' => $type === 'MISSED',
            'rejected' => $type === 'REJECTED',
            'never_attended' => !$resolved && in_array($type, ['MISSED', 'REJECTED'], true),
            'not_pickup' => $type === 'OUTGOING' && $dur === 0 && ($c['disposition_tag'] ?? '') !== 'Cancelled',
            'connected' => $dur > 0,
            'recordings' => !empty($c['cloud_recording_url']) && strpos((string) $c['cloud_recording_url'], '/recordings/') === 0,
            default => true,
        };
        if (!$matchesFilter) {
            return false;
        }

        if ($needle !== '') {
            $haystack = strtolower(
                ($c['contact_name'] ?? '') . ' ' .
                ($c['client_phone'] ?? '') . ' ' .
                ($c['disposition_tag'] ?? '') . ' ' .
                ($c['note'] ?? '') . ' ' .
                ($c['agent_name'] ?? '') . ' ' .
                ($c['sim_slot_label'] ?? '')
            );
            if (strpos($haystack, $needle) === false) {
                return false;
            }
        }

        return true;
    }));
}

/**
 * Aggregate per-client call counts & total call durations for Top Clients ranking and sorting.
 */
function oasisComputeTopClients(array $calls, string $sortBy = 'calls', int $limit = 10): array
{
    $clients = [];
    foreach ($calls as $c) {
        $rawPhone = trim((string) ($c['client_phone'] ?? ''));
        $key = trim((string) ($c['normalized_phone'] ?? '')) ?: $rawPhone;
        if ($key === '') {
            continue;
        }
        $type = strtoupper((string) ($c['call_type'] ?? ''));
        $dur = max(0, (int) ($c['duration_seconds'] ?? 0));
        $ts = oasisCallTimestampSec($c);
        $name = trim((string) ($c['contact_name'] ?? ''));

        if (!isset($clients[$key])) {
            $clients[$key] = [
                'key' => $key,
                'client_phone' => $rawPhone ?: $key,
                'contact_name' => $name !== '' ? $name : ($rawPhone ?: $key),
                'total_calls' => 0,
                'incoming' => 0,
                'outgoing' => 0,
                'missed' => 0,
                'connected' => 0,
                'total_duration_seconds' => 0,
                'last_call_ts' => $ts,
            ];
        } else {
            if ($name !== '' && ($clients[$key]['contact_name'] === $clients[$key]['client_phone'])) {
                $clients[$key]['contact_name'] = $name;
            }
            if ($ts > $clients[$key]['last_call_ts']) {
                $clients[$key]['last_call_ts'] = $ts;
            }
        }

        $clients[$key]['total_calls']++;
        $clients[$key]['total_duration_seconds'] += $dur;
        if ($dur > 0) {
            $clients[$key]['connected']++;
        }
        if ($type === 'INCOMING') {
            $clients[$key]['incoming']++;
        } elseif ($type === 'OUTGOING') {
            $clients[$key]['outgoing']++;
        } elseif ($type === 'MISSED' || $type === 'REJECTED') {
            $clients[$key]['missed']++;
        }
    }

    $list = array_values($clients);
    usort($list, function (array $a, array $b) use ($sortBy): int {
        if ($sortBy === 'duration') {
            $cmp = $b['total_duration_seconds'] <=> $a['total_duration_seconds'];
            return $cmp !== 0 ? $cmp : ($b['total_calls'] <=> $a['total_calls']);
        }
        $cmp = $b['total_calls'] <=> $a['total_calls'];
        return $cmp !== 0 ? $cmp : ($b['total_duration_seconds'] <=> $a['total_duration_seconds']);
    });

    return [
        'map' => $clients,
        'top' => array_slice($list, 0, $limit),
        'total_unique' => count($list),
    ];
}

/**
 * Sort filtered report calls by latest, duration, or client activity volume/duration.
 */
function oasisSortReportCalls(array $calls, string $sortBy, array $clientMap): array
{
    if ($sortBy === '' || $sortBy === 'latest') {
        return $calls;
    }
    usort($calls, function (array $a, array $b) use ($sortBy, $clientMap): int {
        $keyA = trim((string) ($a['normalized_phone'] ?? '')) ?: trim((string) ($a['client_phone'] ?? ''));
        $keyB = trim((string) ($b['normalized_phone'] ?? '')) ?: trim((string) ($b['client_phone'] ?? ''));
        $statA = $clientMap[$keyA] ?? ['total_calls' => 0, 'total_duration_seconds' => 0];
        $statB = $clientMap[$keyB] ?? ['total_calls' => 0, 'total_duration_seconds' => 0];

        return match ($sortBy) {
            'duration_desc' => ((int) $b['duration_seconds'] <=> (int) $a['duration_seconds'])
                ?: (oasisCallTimestampSec($b) <=> oasisCallTimestampSec($a)),
            'duration_asc' => ((int) $a['duration_seconds'] <=> (int) $b['duration_seconds'])
                ?: (oasisCallTimestampSec($b) <=> oasisCallTimestampSec($a)),
            'client_calls' => ($statB['total_calls'] <=> $statA['total_calls'])
                ?: ($statB['total_duration_seconds'] <=> $statA['total_duration_seconds'])
                ?: (oasisCallTimestampSec($b) <=> oasisCallTimestampSec($a)),
            'client_duration' => ($statB['total_duration_seconds'] <=> $statA['total_duration_seconds'])
                ?: ($statB['total_calls'] <=> $statA['total_calls'])
                ?: (oasisCallTimestampSec($b) <=> oasisCallTimestampSec($a)),
            default => oasisCallTimestampSec($b) <=> oasisCallTimestampSec($a),
        };
    });
    return $calls;
}

/**
 * Compute dynamic per-agent leaderboard stats for a given filtered call slice.
 */
function oasisComputeAgentBreakdown(array $agents, array $calls): array
{
    $stats = [];
    foreach ($agents as $ag) {
        $id = (int) $ag['id'];
        $stats[$id] = [
            'id' => $id,
            'name' => (string) ($ag['name'] ?: 'Agent'),
            'pairing_code' => (string) ($ag['pairing_code'] ?? ''),
            'device_uuid' => $ag['device_uuid'] ?? null,
            'total_calls' => 0,
            'incoming' => 0,
            'outgoing' => 0,
            'missed' => 0,
            'connected' => 0,
            'talk_seconds' => 0,
        ];
    }

    foreach ($calls as $c) {
        $aid = (int) ($c['agent_id'] ?? 0);
        if (!isset($stats[$aid])) {
            $stats[$aid] = [
                'id' => $aid,
                'name' => (string) ($c['agent_name'] ?: 'Unassigned Agent'),
                'pairing_code' => '',
                'device_uuid' => null,
                'total_calls' => 0,
                'incoming' => 0,
                'outgoing' => 0,
                'missed' => 0,
                'connected' => 0,
                'talk_seconds' => 0,
            ];
        }
        $type = strtoupper((string) ($c['call_type'] ?? ''));
        $dur = max(0, (int) ($c['duration_seconds'] ?? 0));
        $stats[$aid]['total_calls']++;
        $stats[$aid]['talk_seconds'] += $dur;
        if ($dur > 0) {
            $stats[$aid]['connected']++;
        }
        if ($type === 'INCOMING') {
            $stats[$aid]['incoming']++;
        } elseif ($type === 'OUTGOING') {
            $stats[$aid]['outgoing']++;
        } elseif ($type === 'MISSED' || $type === 'REJECTED') {
            $stats[$aid]['missed']++;
        }
    }

    $list = array_values($stats);
    usort($list, fn (array $a, array $b) => ($b['total_calls'] <=> $a['total_calls']) ?: ($b['talk_seconds'] <=> $a['talk_seconds']));
    return $list;
}

/**
 * Build a clean URL query string for links preserving active date/filter parameters.
 */
function oasisBuildQuery(array $params): string
{
    $clean = [];
    foreach ($params as $k => $v) {
        if ($v === null || $v === '' || $v === 0 || $v === '0') {
            continue;
        }
        $clean[$k] = $v;
    }
    return http_build_query($clean);
}

/**
 * Render an executive A4 Call Analytics PDF Report page with one-click vector PDF download (jsPDF + AutoTable)
 * and native Print-to-PDF (@media print) support.
 */
function oasisRenderPdfReportPage(
    array $tenant,
    array $currentUser,
    array $window,
    array $filteredCalls,
    array $metrics,
    array $agentBreakdown,
    string $reportFilter,
    string $searchQuery,
    ?int $agentFilterId
): void {
    $filterLabels = [
        'all' => 'All Calls',
        'incoming' => 'Incoming Calls',
        'outgoing' => 'Outgoing Calls',
        'missed' => 'Missed Calls',
        'rejected' => 'Rejected Calls',
        'never_attended' => 'Never Attended',
        'not_pickup' => 'Not Pickup by Client',
        'connected' => 'Connected Calls',
    ];
    $filterLabel = $filterLabels[$reportFilter] ?? 'All Calls';
    $generatedAt = date('d M Y, H:i');
    $safeSlug = preg_replace('/[^a-zA-Z0-9_-]+/', '_', (string) ($tenant['name'] ?: 'Oasis_Calls')) ?: 'Oasis_Calls';
    $pdfFilename = trim($safeSlug, '_') . '_Call_Report_' . date('Ymd_His') . '.pdf';

    $backQuery = oasisBuildQuery([
        'tab' => ($_GET['from_tab'] ?? 'reports') === 'summary' ? 'summary' : 'reports',
        'range' => $window['range'],
        'date_from' => $window['range'] === 'custom' ? $window['date_from'] : '',
        'date_to' => $window['range'] === 'custom' ? $window['date_to'] : '',
        'filter' => $reportFilter !== 'all' ? $reportFilter : '',
        'agent_id' => $agentFilterId,
        'q' => $searchQuery,
    ]);
    $csvQuery = oasisBuildQuery([
        'range' => $window['range'],
        'date_from' => $window['range'] === 'custom' ? $window['date_from'] : '',
        'date_to' => $window['range'] === 'custom' ? $window['date_to'] : '',
        'filter' => $reportFilter,
        'agent_id' => $agentFilterId,
        'q' => $searchQuery,
    ]);

    $incomingDurFmt = PortalEngine::formatDuration((int) $metrics['incoming_duration_seconds']);
    $outgoingDurFmt = PortalEngine::formatDuration((int) $metrics['outgoing_duration_seconds']);

    // Prepare compact JSON payload for vector jsPDF generator (supports thousands of rows cleanly)
    $jsPayload = [
        'filename' => $pdfFilename,
        'orgName' => (string) ($tenant['name'] ?? 'Oasis Calls'),
        'periodLabel' => $window['label'] . ' (' . $window['subtitle'] . ')',
        'filterLabel' => $filterLabel . ($searchQuery !== '' ? ' • Search: "' . $searchQuery . '"' : ''),
        'generatedAt' => $generatedAt,
        'preparedBy' => (string) ($currentUser['name'] ?? 'Admin'),
        'metrics' => [
            'total_calls' => (int) $metrics['total_calls'],
            'call_duration' => (string) $metrics['call_duration'],
            'incoming' => (int) $metrics['incoming'],
            'incoming_duration' => $incomingDurFmt,
            'outgoing' => (int) $metrics['outgoing'],
            'outgoing_duration' => $outgoingDurFmt,
            'missed' => (int) $metrics['missed'],
            'rejected' => (int) $metrics['rejected'],
            'never_attended' => (int) $metrics['never_attended'],
            'not_pickup_by_client' => (int) $metrics['not_pickup_by_client'],
            'connected_calls' => (int) $metrics['connected_calls'],
            'connect_rate_percent' => $metrics['connect_rate_percent'],
            'unique_clients' => (int) $metrics['unique_clients'],
            'working_hours' => (string) $metrics['working_hours'],
        ],
        'agents' => array_map(fn (array $ag) => [
            $ag['name'],
            (string) $ag['total_calls'],
            (string) $ag['incoming'],
            (string) $ag['outgoing'],
            (string) $ag['missed'],
            (string) $ag['connected'],
            ($ag['total_calls'] > 0 ? round(($ag['connected'] / $ag['total_calls']) * 100, 1) . '%' : '0%'),
            PortalEngine::formatDuration((int) $ag['talk_seconds']),
        ], $agentBreakdown),
        'rows' => array_map(function (array $c, int $idx): array {
            $sec = oasisCallTimestampSec($c);
            $contact = trim((string) ($c['contact_name'] ?? ''));
            $phone = (string) ($c['client_phone'] ?? '');
            $caller = ($contact !== '' && $contact !== $phone) ? ($contact . "\n" . $phone) : $phone;
            $noteParts = [];
            if (!empty($c['disposition_tag'])) {
                $noteParts[] = '[' . $c['disposition_tag'] . ']';
            }
            if (!empty($c['note'])) {
                $noteParts[] = $c['note'];
            }
            return [
                (string) ($idx + 1),
                date('d M Y H:i', $sec),
                $caller,
                strtoupper((string) ($c['call_type'] ?? '')),
                PortalEngine::formatDuration((int) ($c['duration_seconds'] ?? 0)),
                trim(($c['sim_slot_label'] ?? 'SIM') . ' • ' . ($c['agent_name'] ?: 'Agent')),
                implode(' ', $noteParts) ?: '—',
                ((int) ($c['is_resolved'] ?? 1) === 1 ? 'Resolved' : 'Never Attended'),
            ];
        }, $filteredCalls, array_keys($filteredCalls)),
    ];
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Call Analytics Report — <?= htmlspecialchars((string) $tenant['name']) ?></title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg?v=4">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=4">
    <link rel="shortcut icon" href="/favicon.ico?v=4">
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jspdf-autotable@3.8.4/dist/jspdf.plugin.autotable.min.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif; background: #EEF2F7; color: #0F172A; }
        .a4-sheet { max-width: 960px; margin: 24px auto 48px; background: #FFFFFF; border-radius: 16px; box-shadow: 0 20px 50px rgba(15, 23, 42, 0.10); overflow: hidden; }
        @page { size: A4 portrait; margin: 12mm; }
        @media print {
            body { background: #FFFFFF !important; -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
            .no-print { display: none !important; }
            .a4-sheet { margin: 0 !important; max-width: 100% !important; box-shadow: none !important; border-radius: 0 !important; }
            thead { display: table-header-group; }
            tr { page-break-inside: avoid; }
            .avoid-break { page-break-inside: avoid; }
        }
    </style>
</head>
<body>
    <!-- Sticky Top Export Toolbar (Hidden in Print) -->
    <div class="no-print sticky top-0 z-30 bg-[#0F172A] text-white border-b border-slate-800 px-6 py-3.5 shadow-lg">
        <div class="max-w-[960px] mx-auto flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <a href="/?<?= htmlspecialchars($backQuery) ?>" class="px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs font-bold text-slate-200 transition">&larr; Back to Portal</a>
                <div class="text-xs text-slate-300 hidden sm:block">
                    <span class="font-bold text-white"><?= htmlspecialchars($window['label']) ?></span>
                    <span class="text-slate-400">• <?= htmlspecialchars($window['subtitle']) ?> • <?= count($filteredCalls) ?> calls</span>
                </div>
            </div>
            <div class="flex items-center gap-2.5">
                <a href="/reports/export-csv?<?= htmlspecialchars($csvQuery) ?>" class="px-3.5 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 text-xs font-bold text-slate-200 transition">Download CSV</a>
                <button type="button" onclick="window.print()" class="px-3.5 py-2 rounded-xl bg-[#29B6F6] hover:bg-[#0288D1] text-xs font-bold text-white transition">Print / Save PDF</button>
                <button type="button" id="downloadPdfBtn" onclick="downloadVectorPdf()" class="px-4 py-2 rounded-xl bg-[#F47F16] hover:bg-orange-600 text-xs font-extrabold text-white shadow-md transition flex items-center gap-1.5">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    <span id="downloadPdfLabel">Download PDF</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Printable Executive A4 Report -->
    <div class="a4-sheet">
        <!-- Brand Header Banner -->
        <div class="bg-gradient-to-r from-[#0F172A] via-[#172536] to-[#083344] text-white px-8 py-7 flex flex-wrap items-center justify-between gap-4">
            <div class="flex items-center gap-4">
                <div class="w-14 h-14 rounded-2xl bg-white p-2 shadow-md shrink-0 flex items-center justify-center">
                    <img src="/oasis-logo.png" alt="Oasis Calls" class="w-full h-full object-contain">
                </div>
                <div>
                    <div class="text-xs font-extrabold tracking-widest uppercase text-[#29B6F6]">Oasis Calls • Executive Call Analytics Report</div>
                    <h1 class="text-2xl font-extrabold tracking-tight mt-0.5"><?= htmlspecialchars((string) $tenant['name']) ?></h1>
                    <p class="text-xs text-slate-300 mt-1">
                        Period: <strong class="text-white"><?= htmlspecialchars($window['label']) ?> (<?= htmlspecialchars($window['subtitle']) ?>)</strong>
                        &nbsp;|&nbsp; Filter: <strong class="text-white"><?= htmlspecialchars($filterLabel) ?></strong>
                        <?php if ($searchQuery !== ''): ?>
                            &nbsp;|&nbsp; Search: <strong class="text-white">"<?= htmlspecialchars($searchQuery) ?>"</strong>
                        <?php endif; ?>
                    </p>
                </div>
            </div>
            <div class="text-right text-xs text-slate-300">
                <p>Generated: <strong class="text-white"><?= htmlspecialchars($generatedAt) ?></strong></p>
                <p class="mt-0.5">Prepared by: <strong class="text-white"><?= htmlspecialchars((string) $currentUser['name']) ?></strong></p>
                <p class="mt-1 inline-block px-2.5 py-0.5 rounded-full bg-[#29B6F6]/20 text-[#38BDF8] font-bold"><?= count($filteredCalls) ?> Matching Calls</p>
            </div>
        </div>

        <div class="p-8 space-y-7">
            <!-- Section 1: 10-Card Call Summary Matrix -->
            <div class="avoid-break">
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-sm font-extrabold uppercase tracking-wider text-slate-500">1. Executive Call Summary</h2>
                    <div class="flex items-center gap-3 text-xs text-slate-500">
                        <span>Connected: <strong class="text-slate-900"><?= (int) $metrics['connected_calls'] ?> (<?= $metrics['connect_rate_percent'] ?>%)</strong></span>
                        <span>•</span>
                        <span>Unique Clients: <strong class="text-slate-900"><?= (int) $metrics['unique_clients'] ?></strong></span>
                        <span>•</span>
                        <span>Working Span: <strong class="text-slate-900"><?= htmlspecialchars((string) $metrics['working_hours']) ?></strong></span>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div class="p-4 rounded-xl bg-slate-50 border border-slate-200/80">
                        <div class="text-2xl font-extrabold text-slate-900"><?= (int) $metrics['total_calls'] ?></div>
                        <div class="text-xs font-semibold text-slate-500 mt-0.5">Total Calls</div>
                    </div>
                    <div class="p-4 rounded-xl bg-slate-50 border border-slate-200/80">
                        <div class="text-2xl font-extrabold text-slate-900"><?= htmlspecialchars((string) $metrics['call_duration']) ?></div>
                        <div class="text-xs font-semibold text-slate-500 mt-0.5">Call Duration</div>
                    </div>

                    <div class="p-4 rounded-xl bg-emerald-50/80 border border-emerald-200/80">
                        <div class="text-2xl font-extrabold text-slate-900"><?= (int) $metrics['incoming'] ?></div>
                        <div class="text-xs font-bold text-emerald-700 mt-0.5">&#8601; Incoming</div>
                    </div>
                    <div class="p-4 rounded-xl bg-emerald-50/80 border border-emerald-200/80">
                        <div class="text-2xl font-extrabold text-slate-900"><?= htmlspecialchars($incomingDurFmt) ?></div>
                        <div class="text-xs font-bold text-emerald-700 mt-0.5">&#8601; Incoming Duration</div>
                    </div>

                    <div class="p-4 rounded-xl bg-orange-50/80 border border-orange-200/80">
                        <div class="text-2xl font-extrabold text-slate-900"><?= (int) $metrics['outgoing'] ?></div>
                        <div class="text-xs font-bold text-amber-700 mt-0.5">&#8598; Outgoing</div>
                    </div>
                    <div class="p-4 rounded-xl bg-orange-50/80 border border-orange-200/80">
                        <div class="text-2xl font-extrabold text-slate-900"><?= htmlspecialchars($outgoingDurFmt) ?></div>
                        <div class="text-xs font-bold text-amber-700 mt-0.5">&#8598; Outgoing Duration</div>
                    </div>

                    <div class="p-4 rounded-xl bg-rose-50/80 border border-rose-200/80">
                        <div class="text-2xl font-extrabold text-slate-900"><?= (int) $metrics['missed'] ?></div>
                        <div class="text-xs font-bold text-rose-700 mt-0.5">Missed</div>
                    </div>
                    <div class="p-4 rounded-xl bg-rose-50/80 border border-rose-200/80">
                        <div class="text-2xl font-extrabold text-slate-900"><?= (int) $metrics['rejected'] ?></div>
                        <div class="text-xs font-bold text-rose-700 mt-0.5">Rejected</div>
                    </div>

                    <div class="p-4 rounded-xl bg-rose-50/80 border border-rose-200/80">
                        <div class="text-2xl font-extrabold text-slate-900"><?= (int) $metrics['never_attended'] ?></div>
                        <div class="text-xs font-bold text-rose-700 mt-0.5">Never Attended</div>
                    </div>
                    <div class="p-4 rounded-xl bg-rose-50/80 border border-rose-200/80">
                        <div class="text-2xl font-extrabold text-slate-900"><?= (int) $metrics['not_pickup_by_client'] ?></div>
                        <div class="text-xs font-bold text-rose-700 mt-0.5">Not Pickup by Client</div>
                    </div>
                </div>
            </div>

            <!-- Section 2: Agent Performance Breakdown -->
            <?php if (!empty($agentBreakdown)): ?>
            <div class="avoid-break">
                <h2 class="text-sm font-extrabold uppercase tracking-wider text-slate-500 mb-3">2. Agent &amp; Device Performance</h2>
                <div class="overflow-hidden rounded-xl border border-slate-200">
                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="bg-slate-100 text-slate-600 uppercase text-[10px] font-bold">
                                <th class="py-2.5 px-3">Agent / Device</th>
                                <th class="py-2.5 px-3 text-right">Total</th>
                                <th class="py-2.5 px-3 text-right">Incoming</th>
                                <th class="py-2.5 px-3 text-right">Outgoing</th>
                                <th class="py-2.5 px-3 text-right">Missed</th>
                                <th class="py-2.5 px-3 text-right">Connected</th>
                                <th class="py-2.5 px-3 text-right">Rate</th>
                                <th class="py-2.5 px-3 text-right">Talk Time</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php foreach ($agentBreakdown as $ag):
                                $rate = $ag['total_calls'] > 0 ? round(($ag['connected'] / $ag['total_calls']) * 100, 1) : 0;
                            ?>
                            <tr>
                                <td class="py-2.5 px-3 font-bold text-slate-900"><?= htmlspecialchars($ag['name']) ?></td>
                                <td class="py-2.5 px-3 text-right font-extrabold"><?= (int) $ag['total_calls'] ?></td>
                                <td class="py-2.5 px-3 text-right text-emerald-700 font-semibold"><?= (int) $ag['incoming'] ?></td>
                                <td class="py-2.5 px-3 text-right text-amber-700 font-semibold"><?= (int) $ag['outgoing'] ?></td>
                                <td class="py-2.5 px-3 text-right text-rose-600 font-semibold"><?= (int) $ag['missed'] ?></td>
                                <td class="py-2.5 px-3 text-right font-semibold"><?= (int) $ag['connected'] ?></td>
                                <td class="py-2.5 px-3 text-right font-bold text-[#0288D1]"><?= $rate ?>%</td>
                                <td class="py-2.5 px-3 text-right font-semibold"><?= htmlspecialchars(PortalEngine::formatDuration((int) $ag['talk_seconds'])) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>

            <!-- Section 3: Detailed Call Log -->
            <div>
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-sm font-extrabold uppercase tracking-wider text-slate-500">3. Detailed Call Log (<?= count($filteredCalls) ?> Records)</h2>
                    <?php if (count($filteredCalls) > 250): ?>
                        <span class="text-[11px] text-slate-500">Preview shows first 250 rows • <strong>Download PDF</strong> includes all <?= count($filteredCalls) ?> records</span>
                    <?php endif; ?>
                </div>
                <div class="overflow-hidden rounded-xl border border-slate-200">
                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="bg-slate-900 text-white uppercase text-[10px] font-bold">
                                <th class="py-2.5 px-2.5">#</th>
                                <th class="py-2.5 px-2.5">Date &amp; Time</th>
                                <th class="py-2.5 px-2.5">Client / Phone</th>
                                <th class="py-2.5 px-2.5">Type</th>
                                <th class="py-2.5 px-2.5">Duration</th>
                                <th class="py-2.5 px-2.5">SIM / Agent</th>
                                <th class="py-2.5 px-2.5">Disposition / Note</th>
                                <th class="py-2.5 px-2.5">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (empty($filteredCalls)): ?>
                                <tr><td colspan="8" class="py-8 text-center text-slate-400">No calls recorded for this selected period and filter.</td></tr>
                            <?php else: ?>
                                <?php foreach (array_slice($filteredCalls, 0, 250) as $idx => $call):
                                    $sec = oasisCallTimestampSec($call);
                                    $type = strtoupper((string) $call['call_type']);
                                    $badgeCls = $type === 'INCOMING'
                                        ? 'bg-emerald-100 text-emerald-700'
                                        : ($type === 'OUTGOING' ? 'bg-orange-100 text-amber-700' : 'bg-rose-100 text-rose-700');
                                ?>
                                <tr class="<?= $idx % 2 === 1 ? 'bg-slate-50/70' : '' ?>">
                                    <td class="py-2 px-2.5 text-slate-400 font-semibold"><?= $idx + 1 ?></td>
                                    <td class="py-2 px-2.5 whitespace-nowrap">
                                        <div class="font-semibold text-slate-800"><?= date('d M Y', $sec) ?></div>
                                        <div class="text-[10px] text-slate-500"><?= date('H:i:s', $sec) ?></div>
                                    </td>
                                    <td class="py-2 px-2.5">
                                        <div class="font-bold text-slate-900"><?= htmlspecialchars($call['contact_name'] ?: $call['client_phone']) ?></div>
                                        <?php if (!empty($call['contact_name']) && $call['contact_name'] !== $call['client_phone']): ?>
                                            <div class="text-[10px] text-slate-500"><?= htmlspecialchars($call['client_phone']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-2 px-2.5">
                                        <span class="px-2 py-0.5 rounded text-[10px] font-bold <?= $badgeCls ?>"><?= htmlspecialchars($type) ?></span>
                                    </td>
                                    <td class="py-2 px-2.5 font-semibold whitespace-nowrap"><?= htmlspecialchars(PortalEngine::formatDuration((int) $call['duration_seconds'])) ?></td>
                                    <td class="py-2 px-2.5 text-slate-600"><?= htmlspecialchars($call['sim_slot_label']) ?> • <?= htmlspecialchars($call['agent_name'] ?: 'Agent') ?></td>
                                    <td class="py-2 px-2.5 text-slate-600">
                                        <?php if (!empty($call['disposition_tag'])): ?>
                                            <span class="font-bold text-[#0288D1]">[<?= htmlspecialchars($call['disposition_tag']) ?>]</span>
                                        <?php endif; ?>
                                        <?= htmlspecialchars((string) ($call['note'] ?: (empty($call['disposition_tag']) ? '—' : ''))) ?>
                                    </td>
                                    <td class="py-2 px-2.5 font-bold whitespace-nowrap">
                                        <?= (int) $call['is_resolved'] === 1 ? '<span class="text-emerald-600">Resolved</span>' : '<span class="text-rose-600">Never Attended</span>' ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Footer -->
            <div class="pt-4 border-t border-slate-200 flex items-center justify-between text-[11px] text-slate-400">
                <span>Generated by <strong class="text-slate-600">Oasis Calls</strong> — Call Analytics &amp; Telecalling Intelligence</span>
                <span><?= htmlspecialchars((string) $tenant['name']) ?> • <?= htmlspecialchars($generatedAt) ?></span>
            </div>
        </div>
    </div>

    <script>
        const REPORT_DATA = <?= json_encode($jsPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

        function downloadVectorPdf() {
            const btn = document.getElementById('downloadPdfBtn');
            const lbl = document.getElementById('downloadPdfLabel');
            if (!window.jspdf || !window.jspdf.jsPDF) {
                window.print();
                return;
            }
            btn.disabled = true;
            lbl.textContent = 'Generating PDF...';

            try {
                const { jsPDF } = window.jspdf;
                const doc = new jsPDF({ orientation: 'portrait', unit: 'mm', format: 'a4' });
                const pageW = doc.internal.pageSize.getWidth();
                const pageH = doc.internal.pageSize.getHeight();
                const margin = 12;

                // Header Banner
                doc.setFillColor(15, 23, 42);
                doc.rect(0, 0, pageW, 34, 'F');
                doc.setFillColor(41, 182, 246);
                doc.rect(0, 34, pageW * 0.55, 1.5, 'F');
                doc.setFillColor(244, 127, 22);
                doc.rect(pageW * 0.55, 34, pageW * 0.45, 1.5, 'F');

                doc.setTextColor(56, 189, 248);
                doc.setFont('helvetica', 'bold');
                doc.setFontSize(8.5);
                doc.text('OASIS CALLS  |  EXECUTIVE CALL ANALYTICS REPORT', margin, 10.5);

                doc.setTextColor(255, 255, 255);
                doc.setFontSize(16);
                doc.text(REPORT_DATA.orgName, margin, 18.5);

                doc.setFont('helvetica', 'normal');
                doc.setFontSize(8.5);
                doc.setTextColor(203, 213, 225);
                doc.text('Period: ' + REPORT_DATA.periodLabel + '   |   Filter: ' + REPORT_DATA.filterLabel, margin, 25.5);
                doc.text('Generated: ' + REPORT_DATA.generatedAt + '   |   Prepared by: ' + REPORT_DATA.preparedBy, margin, 30.5);

                // Section 1: 10-Card Executive Summary Grid
                let y = 43;
                doc.setTextColor(71, 85, 105);
                doc.setFont('helvetica', 'bold');
                doc.setFontSize(9.5);
                doc.text('1. EXECUTIVE CALL SUMMARY', margin, y);
                doc.setFont('helvetica', 'normal');
                doc.setFontSize(8);
                doc.text(
                    'Connected: ' + REPORT_DATA.metrics.connected_calls + ' (' + REPORT_DATA.metrics.connect_rate_percent + '%)  •  Unique Clients: ' + REPORT_DATA.metrics.unique_clients + '  •  Working Span: ' + REPORT_DATA.metrics.working_hours,
                    pageW - margin, y, { align: 'right' }
                );
                y += 4;

                const m = REPORT_DATA.metrics;
                const cards = [
                    { val: String(m.total_calls), lbl: 'Total Calls', bg: [248, 250, 252], br: [226, 232, 240], lc: [71, 85, 105] },
                    { val: m.call_duration, lbl: 'Call Duration', bg: [248, 250, 252], br: [226, 232, 240], lc: [71, 85, 105] },
                    { val: String(m.incoming), lbl: 'Incoming', bg: [236, 253, 245], br: [167, 243, 208], lc: [4, 120, 87] },
                    { val: m.incoming_duration, lbl: 'Incoming Duration', bg: [236, 253, 245], br: [167, 243, 208], lc: [4, 120, 87] },
                    { val: String(m.outgoing), lbl: 'Outgoing', bg: [255, 247, 237], br: [254, 215, 170], lc: [194, 65, 12] },
                    { val: m.outgoing_duration, lbl: 'Outgoing Duration', bg: [255, 247, 237], br: [254, 215, 170], lc: [194, 65, 12] },
                    { val: String(m.missed), lbl: 'Missed', bg: [255, 241, 242], br: [254, 205, 211], lc: [190, 18, 60] },
                    { val: String(m.rejected), lbl: 'Rejected', bg: [255, 241, 242], br: [254, 205, 211], lc: [190, 18, 60] },
                    { val: String(m.never_attended), lbl: 'Never Attended', bg: [255, 241, 242], br: [254, 205, 211], lc: [190, 18, 60] },
                    { val: String(m.not_pickup_by_client), lbl: 'Not Pickup by Client', bg: [255, 241, 242], br: [254, 205, 211], lc: [190, 18, 60] },
                ];

                const colGap = 4;
                const rowGap = 3;
                const cardW = (pageW - margin * 2 - colGap) / 2;
                const cardH = 15.5;

                cards.forEach((card, idx) => {
                    const col = idx % 2;
                    const row = Math.floor(idx / 2);
                    const cx = margin + col * (cardW + colGap);
                    const cy = y + row * (cardH + rowGap);

                    doc.setFillColor(...card.bg);
                    doc.setDrawColor(...card.br);
                    doc.setLineWidth(0.3);
                    doc.roundedRect(cx, cy, cardW, cardH, 2.5, 2.5, 'FD');

                    doc.setTextColor(15, 23, 42);
                    doc.setFont('helvetica', 'bold');
                    doc.setFontSize(12.5);
                    doc.text(card.val, cx + 4, cy + 7.2);

                    doc.setTextColor(...card.lc);
                    doc.setFont('helvetica', 'bold');
                    doc.setFontSize(8);
                    doc.text(card.lbl, cx + 4, cy + 12.6);
                });

                y += 5 * (cardH + rowGap) + 4;

                // Section 2: Agent Performance Breakdown
                if (REPORT_DATA.agents.length > 0) {
                    doc.setTextColor(71, 85, 105);
                    doc.setFont('helvetica', 'bold');
                    doc.setFontSize(9.5);
                    doc.text('2. AGENT & DEVICE PERFORMANCE', margin, y);
                    y += 3;

                    doc.autoTable({
                        startY: y,
                        margin: { left: margin, right: margin },
                        head: [['Agent / Device', 'Total', 'Incoming', 'Outgoing', 'Missed', 'Connected', 'Rate', 'Talk Time']],
                        body: REPORT_DATA.agents,
                        theme: 'grid',
                        headStyles: { fillColor: [30, 41, 59], textColor: 255, fontSize: 7.5, fontStyle: 'bold' },
                        bodyStyles: { fontSize: 7.5, textColor: [15, 23, 42] },
                        alternateRowStyles: { fillColor: [248, 250, 252] },
                        columnStyles: {
                            1: { halign: 'right', fontStyle: 'bold' },
                            2: { halign: 'right' },
                            3: { halign: 'right' },
                            4: { halign: 'right' },
                            5: { halign: 'right' },
                            6: { halign: 'right', fontStyle: 'bold' },
                            7: { halign: 'right' },
                        },
                    });
                    y = doc.lastAutoTable.finalY + 8;
                }

                // Section 3: Detailed Call Log Table
                if (y > pageH - 35) {
                    doc.addPage();
                    y = 16;
                }
                doc.setTextColor(71, 85, 105);
                doc.setFont('helvetica', 'bold');
                doc.setFontSize(9.5);
                doc.text('3. DETAILED CALL LOG (' + REPORT_DATA.rows.length + ' RECORDS)', margin, y);
                y += 3;

                doc.autoTable({
                    startY: y,
                    margin: { left: margin, right: margin, bottom: 16 },
                    head: [['#', 'Date & Time', 'Client / Phone', 'Type', 'Duration', 'SIM / Agent', 'Disposition / Note', 'Status']],
                    body: REPORT_DATA.rows.length > 0 ? REPORT_DATA.rows : [['—', '—', 'No calls match selected period/filter', '—', '—', '—', '—', '—']],
                    theme: 'striped',
                    headStyles: { fillColor: [15, 23, 42], textColor: 255, fontSize: 7.2, fontStyle: 'bold' },
                    bodyStyles: { fontSize: 7.0, textColor: [30, 41, 59], cellPadding: 2 },
                    alternateRowStyles: { fillColor: [248, 250, 252] },
                    columnStyles: {
                        0: { cellWidth: 8 },
                        1: { cellWidth: 24 },
                        2: { cellWidth: 34, fontStyle: 'bold' },
                        3: { cellWidth: 18, fontStyle: 'bold' },
                        4: { cellWidth: 17 },
                        5: { cellWidth: 28 },
                        6: { cellWidth: 37 },
                        7: { cellWidth: 20, fontStyle: 'bold' },
                    },
                    didParseCell: function (data) {
                        if (data.section === 'body' && data.column.index === 3) {
                            const v = String(data.cell.raw || '');
                            if (v === 'INCOMING') data.cell.styles.textColor = [4, 120, 87];
                            else if (v === 'OUTGOING') data.cell.styles.textColor = [194, 65, 12];
                            else data.cell.styles.textColor = [190, 18, 60];
                        }
                        if (data.section === 'body' && data.column.index === 7) {
                            const v = String(data.cell.raw || '');
                            data.cell.styles.textColor = v === 'Resolved' ? [4, 120, 87] : [190, 18, 60];
                        }
                    },
                });

                // Add consistent Page X of Y footers across every page
                const totalPages = doc.internal.getNumberOfPages();
                for (let p = 1; p <= totalPages; p++) {
                    doc.setPage(p);
                    doc.setDrawColor(226, 232, 240);
                    doc.setLineWidth(0.25);
                    doc.line(margin, pageH - 11, pageW - margin, pageH - 11);
                    doc.setFont('helvetica', 'normal');
                    doc.setFontSize(7.5);
                    doc.setTextColor(100, 116, 139);
                    doc.text('Oasis Calls  •  ' + REPORT_DATA.orgName + '  •  ' + REPORT_DATA.periodLabel, margin, pageH - 6.5);
                    doc.text('Page ' + p + ' of ' + totalPages, pageW - margin, pageH - 6.5, { align: 'right' });
                }

                doc.save(REPORT_DATA.filename);
            } catch (err) {
                console.error('PDF generation fallback to print:', err);
                window.print();
            } finally {
                btn.disabled = false;
                lbl.textContent = 'Download PDF';
            }
        }

        <?php if (($_GET['autodownload'] ?? '') === '1'): ?>
        window.addEventListener('load', function () {
            setTimeout(downloadVectorPdf, 450);
        });
        <?php endif; ?>
    </script>
</body>
</html>
    <?php
    exit;
}
