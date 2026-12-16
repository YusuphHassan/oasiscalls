<?php

declare(strict_types=1);

date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Africa/Dar_es_Salaam');

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/standalone.php';
require_once __DIR__ . '/debug_monitor.php';
require_once __DIR__ . '/external_api.php';
require_once __DIR__ . '/portal_auth.php';
require_once __DIR__ . '/report_export.php';
require_once __DIR__ . '/super_admin.php';
require_once __DIR__ . '/legal_pages.php';
require_once __DIR__ . '/landing_page.php';
require_once __DIR__ . '/targets_redirect.php';
require_once __DIR__ . '/analytics_reports.php';
require_once __DIR__ . '/bulk_sms_tz.php';
require_once __DIR__ . '/customer_lifecycle.php';

use CallsCloudStandalone\PortalEngine;

oasisStartSecureSession();
$engine = new PortalEngine();
$pdo = $engine->pdo;
if (function_exists('oasisRegisterDebugHandlers')) {
    oasisRegisterDebugHandlers($pdo);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// Route all /api/v1/* endpoints cleanly through external_api.php
if (strpos($uri, '/api/v1/') === 0) {
    handleOasisApiRequest($engine, $method, $uri);
    exit;
}

// Public Legal & Google Play Compliance Pages (/privacy-policy, /delete-account)
if (in_array($uri, ['/privacy-policy', '/delete-account'], true)) {
    handleOasisLegalRoutes($engine, $method, $uri);
    exit;
}

// Public Auth Routes (/login, /register, /logout)
if (in_array($uri, ['/login', '/register', '/logout'], true)) {
    handleOasisAuthRoutes($engine, $method, $uri);
    exit;
}

// Public Landing Page (/landing or /home always shows landing; / shows landing to visitors)
if ($uri === '/brochure' && function_exists('renderOasisSalesBrochurePage')) {
    renderOasisSalesBrochurePage($engine);
    exit;
}
$currentUser = oasisCurrentUser($pdo);
if (in_array($uri, ['/landing', '/home'], true)) {
    renderOasisLandingPage($engine, $currentUser);
    exit;
}

if (!$currentUser) {
    if ($method === 'GET' && ($uri === '/' || $uri === '')) {
        renderOasisLandingPage($engine, null);
        exit;
    }
    header('Location: /login');
    exit;
}

// Verify CSRF token on every authenticated POST request
if ($method === 'POST' && !oasisVerifyCsrf()) {
    $_SESSION['flash_error'] = 'Security token expired. Please try that action again.';
    header('Location: /?tab=summary');
    exit;
}

$csrfToken = oasisCsrfToken();
$isSuperAdmin = oasisIsSuperAdmin($currentUser);
handleOasisSuperAdminActions($engine, $currentUser, $method, $uri);

$tenantId = (int) $currentUser['tenant_id'];
handleOasisTargetsAndRedirectActions($engine, $tenantId, $method, $uri);
$tenantStmt = $pdo->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
$tenantStmt->execute([$tenantId]);
$tenant = $tenantStmt->fetch();
if (function_exists('handleOasisBulkSmsActions') && is_array($tenant)) {
    handleOasisBulkSmsActions($engine, $tenant, $tenantId, $method, $uri);
}
$now = gmdate('Y-m-d H:i:s');
$plans = $engine->getActiveSubscriptionPlans();

// =========================================================================
// Web Portal Interactive Actions (POST / Download / Audio Playback)
// =========================================================================

// Tenant-scoped authenticated Call Recording audio streaming (GET /recordings/{id})
if ($method === 'GET' && preg_match('#^/recordings/(\d+)$#', $uri, $recMatch)) {
    $callRecId = (int) $recMatch[1];
    $recStmt = $pdo->prepare("SELECT id, sync_hash FROM call_logs WHERE id = ? AND tenant_id = ? LIMIT 1");
    $recStmt->execute([$callRecId, $tenantId]);
    $recRow = $recStmt->fetch();
    if ($recRow) {
        $dir = dirname($engine->dbPath) . DIRECTORY_SEPARATOR . 'recordings' . DIRECTORY_SEPARATOR . 'tenant_' . $tenantId;
        $matches = glob($dir . DIRECTORY_SEPARATOR . 'rec_' . $callRecId . '_*.*');
        if (!empty($matches) && is_file($matches[0])) {
            $filePath = $matches[0];
            $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            $audioMime = match ($ext) {
                'mp3' => 'audio/mpeg',
                'wav' => 'audio/wav',
                'ogg' => 'audio/ogg',
                'amr' => 'audio/amr',
                '3gp' => 'audio/3gpp',
                'aac' => 'audio/aac',
                default => 'audio/mp4',
            };
            $fileSize = (int) filesize($filePath);
            $isDownload = (($_GET['download'] ?? '') === '1');
            header('Content-Type: ' . $audioMime);
            header('Accept-Ranges: bytes');
            header('Content-Disposition: ' . ($isDownload ? 'attachment' : 'inline') . '; filename="oasis_call_' . $callRecId . '.' . $ext . '"');
            header('Cache-Control: private, max-age=3600');

            // Support HTTP Range requests so Chrome/Edge/Safari can seek & display duration reliably
            $rangeHeader = $_SERVER['HTTP_RANGE'] ?? '';
            if (!$isDownload && $fileSize > 0 && preg_match('/bytes=(\d*)-(\d*)/i', $rangeHeader, $rm)) {
                $start = $rm[1] !== '' ? (int) $rm[1] : 0;
                $end = $rm[2] !== '' ? (int) $rm[2] : ($fileSize - 1);
                if ($start >= $fileSize || $start > $end) {
                    http_response_code(416);
                    header("Content-Range: bytes */{$fileSize}");
                    exit;
                }
                $end = min($end, $fileSize - 1);
                $length = $end - $start + 1;
                http_response_code(206);
                header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
                header('Content-Length: ' . $length);
                $fp = fopen($filePath, 'rb');
                if ($fp !== false) {
                    fseek($fp, $start);
                    echo fread($fp, $length);
                    fclose($fp);
                }
                exit;
            }

            header('Content-Length: ' . $fileSize);
            readfile($filePath);
            exit;
        }
    }
    http_response_code(404);
    echo 'Recording not found.';
    exit;
}

// Authenticated Tenant-Scoped Client Call History JSON API (GET /calls/client-history?phone=...)
if ($method === 'GET' && $uri === '/calls/client-history') {
    header('Content-Type: application/json; charset=utf-8');
    $rawPhone = trim((string) ($_GET['phone'] ?? ''));
    $normPhone = PortalEngine::normalizePhone($rawPhone);
    $digitsTail = preg_replace('/\D+/', '', $rawPhone) ?: '';
    $tail9 = strlen($digitsTail) >= 9 ? substr($digitsTail, -9) : $digitsTail;

    if ($rawPhone === '' && $normPhone === '') {
        http_response_code(422);
        echo json_encode(['status' => 'error', 'message' => 'Phone number is required.']);
        exit;
    }

    $params = [$tenantId, $rawPhone, $normPhone];
    $whereTail = '';
    if (strlen($tail9) >= 7) {
        $whereTail = ' OR c.normalized_phone LIKE ? OR c.client_phone LIKE ?';
        $params[] = '%' . $tail9;
        $params[] = '%' . $tail9;
    }

    $hStmt = $pdo->prepare("
        SELECT c.*, a.name AS agent_name
        FROM call_logs c
        LEFT JOIN agents a ON a.id = c.agent_id
        WHERE c.tenant_id = ?
          AND (c.client_phone = ? OR c.normalized_phone = ?{$whereTail})
        ORDER BY c.call_timestamp DESC
        LIMIT 200
    ");
    $hStmt->execute($params);
    $rows = $hStmt->fetchAll();

    $contactName = $rawPhone;
    $displayPhone = $rawPhone;
    $totDur = 0;
    $inc = 0; $out = 0; $mis = 0;
    $historyItems = [];
    foreach ($rows as $r) {
        if (!empty($r['contact_name']) && $contactName === $rawPhone) {
            $contactName = (string) $r['contact_name'];
        }
        if (!empty($r['client_phone']) && $displayPhone === $rawPhone) {
            $displayPhone = (string) $r['client_phone'];
        }
        $type = strtoupper((string) ($r['call_type'] ?? ''));
        $dur = max(0, (int) ($r['duration_seconds'] ?? 0));
        $totDur += $dur;
        if ($type === 'INCOMING') $inc++;
        elseif ($type === 'OUTGOING') $out++;
        else $mis++;

        $sec = oasisCallTimestampSec($r);
        $recUrl = (!empty($r['cloud_recording_url']) && strpos((string) $r['cloud_recording_url'], '/recordings/') === 0)
            ? (string) $r['cloud_recording_url']
            : null;
        $historyItems[] = [
            'id' => (int) $r['id'],
            'date' => date('d M Y', $sec),
            'time' => date('H:i', $sec),
            'call_type' => $type,
            'duration_seconds' => $dur,
            'duration_formatted' => PortalEngine::formatDuration($dur),
            'agent_name' => (string) ($r['agent_name'] ?: $r['sim_slot_label'] ?: 'Phone'),
            'sim_slot' => (string) ($r['sim_slot_label'] ?: ''),
            'is_resolved' => (int) ($r['is_resolved'] ?? 1) === 1,
            'disposition_tag' => (string) ($r['disposition_tag'] ?? ''),
            'note' => (string) ($r['note'] ?? ''),
            'recording_url' => $recUrl,
        ];
    }

    echo json_encode([
        'status' => 'ok',
        'contact_name' => $contactName,
        'client_phone' => $displayPhone,
        'total_calls' => count($historyItems),
        'incoming' => $inc,
        'outgoing' => $out,
        'missed' => $mis,
        'total_duration_formatted' => PortalEngine::formatDuration($totDur),
        'calls' => $historyItems,
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

if ($method === 'GET' && ($uri === '/reports/export-csv' || $uri === '/reports/export-pdf')) {
    $expRange = trim((string) ($_GET['range'] ?? 'all'));
    $expFrom = trim((string) ($_GET['date_from'] ?? ''));
    $expTo = trim((string) ($_GET['date_to'] ?? ''));
    if ($expRange === '' && ($expFrom !== '' || $expTo !== '')) {
        $expRange = 'custom';
    }
    $expFilter = trim((string) ($_GET['filter'] ?? 'all'));
    $expQuery = trim((string) ($_GET['q'] ?? ''));
    $expAgentId = (isset($_GET['agent_id']) && $_GET['agent_id'] !== '') ? (int) $_GET['agent_id'] : null;

    $expWindow = oasisResolveDateWindow($expRange, $expFrom, $expTo);
    $allExportRows = $pdo->query("
        SELECT c.*, a.name AS agent_name FROM call_logs c
        LEFT JOIN agents a ON a.id = c.agent_id
        WHERE c.tenant_id = {$tenantId} ORDER BY c.call_timestamp DESC
    ")->fetchAll();
    $filteredExportRows = oasisFilterCalls($allExportRows, $expWindow, $expFilter, $expQuery, $expAgentId);

    if ($uri === '/reports/export-pdf') {
        $exportAgents = $pdo->query("SELECT * FROM agents WHERE tenant_id = {$tenantId} ORDER BY id ASC")->fetchAll();
        $exportMetrics = $engine->computePeriodMetrics($filteredExportRows);
        $exportAgentBreakdown = oasisComputeAgentBreakdown($exportAgents, $filteredExportRows);
        oasisRenderPdfReportPage(
            $tenant,
            $currentUser,
            $expWindow,
            $filteredExportRows,
            $exportMetrics,
            $exportAgentBreakdown,
            $expFilter,
            $expQuery,
            $expAgentId
        );
    }

    $fileTag = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $expWindow['range'] . ($expWindow['date_from'] ? '_' . $expWindow['date_from'] : '')) ?: 'all';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="oasis_call_reports_' . $fileTag . '_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Date', 'Time', 'ClientPhone', 'ContactName', 'CallType', 'DurationSeconds', 'FormattedDuration', 'SimSlot', 'Agent', 'Status', 'Disposition', 'Note']);
    foreach ($filteredExportRows as $r) {
        $sec = oasisCallTimestampSec($r);
        $safe = fn ($v) => oasisCsvSafeCell($v);
        fputcsv($out, [
            $r['id'], date('Y-m-d', $sec), date('H:i:s', $sec), $safe($r['client_phone']), $safe($r['contact_name']), $safe($r['call_type']),
            $r['duration_seconds'], PortalEngine::formatDuration((int) $r['duration_seconds']),
            $safe($r['sim_slot_label']), $safe($r['agent_name'] ?: 'Agent'),
            ((int) $r['is_resolved'] === 1 ? 'Resolved' : 'Never Attended'),
            $safe($r['disposition_tag']), $safe($r['note']),
        ]);
    }
    fclose($out);
    exit;
}

if ($method === 'POST' && $uri === '/agents') {
    $name = trim((string) ($_POST['name'] ?? 'Field Agent'));
    $phone = trim((string) ($_POST['phone_number'] ?? ''));
    $simSlot = trim((string) ($_POST['tracked_sim_slot'] ?? 'BOTH'));

    $currentPlan = $plans[$tenant['plan_code'] ?? 'growth'] ?? $plans['growth'];
    $currentAgentCount = (int) $pdo->query("SELECT COUNT(*) FROM agents WHERE tenant_id = {$tenantId}")->fetchColumn();
    if ($currentAgentCount >= $currentPlan['max_agents']) {
        $_SESSION['flash_error'] = "Your {$currentPlan['name']} plan allows up to {$currentPlan['max_agents']} Android devices. Upgrade in Subscription Plans to add more.";
        header('Location: /?tab=billing');
        exit;
    }

    do {
        $code = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        $chk = $pdo->prepare("SELECT 1 FROM agents WHERE pairing_code = ?");
        $chk->execute([$code]);
    } while ($chk->fetchColumn());

    $pdo->prepare("INSERT INTO agents (tenant_id, name, phone_number, pairing_code, tracked_sim_slot, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)")
        ->execute([$tenantId, $name, $phone ?: null, $code, $simSlot ?: 'BOTH', $now, $now]);

    $_SESSION['flash_status'] = "Phone slot '{$name}' created! Pair the Android phone with 6-digit code: {$code}";
    header('Location: /?tab=agents');
    exit;
}

if ($method === 'POST' && $uri === '/agents/rename') {
    $agentId = (int) ($_POST['agent_id'] ?? 0);
    $newName = trim((string) ($_POST['name'] ?? ''));
    $newPhone = trim((string) ($_POST['phone_number'] ?? ''));
    $simSlot = strtoupper(trim((string) ($_POST['tracked_sim_slot'] ?? '')));

    if ($agentId <= 0 || $newName === '') {
        $_SESSION['flash_error'] = 'Please enter a valid device name.';
    } else {
        $newName = mb_substr($newName, 0, 80);
        $curStmt = $pdo->prepare("SELECT id, tracked_sim_slot FROM agents WHERE id = ? AND tenant_id = ? LIMIT 1");
        $curStmt->execute([$agentId, $tenantId]);
        $existing = $curStmt->fetch();
        if (!$existing) {
            $_SESSION['flash_error'] = 'Device not found for your account.';
        } else {
            $validSim = in_array($simSlot, ['BOTH', 'SIM_1', 'SIM_2'], true) ? $simSlot : (string) ($existing['tracked_sim_slot'] ?: 'BOTH');
            $pdo->prepare("UPDATE agents SET name = ?, phone_number = ?, tracked_sim_slot = ?, updated_at = ? WHERE id = ? AND tenant_id = ?")
                ->execute([$newName, $newPhone !== '' ? mb_substr($newPhone, 0, 40) : null, $validSim, $now, $agentId, $tenantId]);
            $_SESSION['flash_status'] = "Device renamed to '{$newName}'.";
        }
    }
    header('Location: /?tab=agents');
    exit;
}

if ($method === 'POST' && $uri === '/agents/unpair') {
    $agentId = (int) ($_POST['agent_id'] ?? 0);
    if ($agentId > 0) {
        $pdo->prepare("UPDATE agents SET device_uuid = NULL, device_model = NULL, api_token = NULL, updated_at = ? WHERE id = ? AND tenant_id = ?")
            ->execute([$now, $agentId, $tenantId]);
        $pdo->prepare("DELETE FROM personal_access_tokens WHERE tokenable_type = 'App\\Models\\Agent' AND tokenable_id = ?")
            ->execute([$agentId]);
        $_SESSION['flash_status'] = 'Phone unpaired successfully. You can now pair a new Android device with that code.';
    }
    header('Location: /?tab=agents');
    exit;
}

if ($method === 'POST' && $uri === '/agents/delete') {
    $agentId = (int) ($_POST['agent_id'] ?? 0);
    $totalSlots = (int) $pdo->query("SELECT COUNT(*) FROM agents WHERE tenant_id = {$tenantId}")->fetchColumn();
    if ($agentId > 0 && $totalSlots > 1) {
        $pdo->prepare("DELETE FROM personal_access_tokens WHERE tokenable_type = 'App\\Models\\Agent' AND tokenable_id = ?")
            ->execute([$agentId]);
        $pdo->prepare("UPDATE call_logs SET agent_id = NULL WHERE agent_id = ? AND tenant_id = ?")
            ->execute([$agentId, $tenantId]);
        $pdo->prepare("DELETE FROM agents WHERE id = ? AND tenant_id = ?")
            ->execute([$agentId, $tenantId]);
        $_SESSION['flash_status'] = 'Removed extra phone slot from this account.';
    } else {
        $_SESSION['flash_error'] = 'You must keep at least 1 primary phone slot on your account.';
    }
    header('Location: /?tab=agents');
    exit;
}

if ($method === 'POST' && $uri === '/calls/resolve') {
    $norm = trim((string) ($_POST['normalized_phone'] ?? ''));
    $redirectTab = $_POST['redirect_tab'] ?? 'missed';
    if ($norm !== '') {
        $pdo->prepare("UPDATE call_logs SET is_resolved = 1, updated_at = ? WHERE tenant_id = ? AND (normalized_phone = ? OR client_phone = ?)")
            ->execute([$now, $tenantId, $norm, $norm]);
        $_SESSION['flash_status'] = "Marked missed calls for {$norm} as Resolved.";
    }
    header('Location: /?tab=' . urlencode($redirectTab));
    exit;
}

if ($method === 'POST' && $uri === '/leads') {
    $name = trim((string) ($_POST['name'] ?? ''));
    $phone = trim((string) ($_POST['phone_number'] ?? ''));
    $campaign = trim((string) ($_POST['assigned_campaign'] ?? 'Outbound Campaign')) ?: 'Outbound Campaign';
    $agentId = !empty($_POST['agent_id']) ? (int) $_POST['agent_id'] : null;
    $notes = trim((string) ($_POST['notes'] ?? '')) ?: null;

    if ($phone !== '') {
        $pdo->prepare("INSERT INTO leads (tenant_id, agent_id, name, phone_number, normalized_phone, stage, assigned_campaign, notes, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'NEW', ?, ?, ?, ?)")
            ->execute([$tenantId, $agentId, $name ?: $phone, $phone, PortalEngine::normalizePhone($phone), $campaign, $notes, $now, $now]);
        $_SESSION['flash_status'] = "Lead '{$name}' queued for Android Auto-Dialer.";
    }
    header('Location: /?tab=leads');
    exit;
}

if ($method === 'POST' && $uri === '/leads/stage') {
    $leadId = (int) ($_POST['lead_id'] ?? 0);
    $stage = strtoupper(trim((string) ($_POST['stage'] ?? 'NEW')));
    if ($leadId > 0) {
        $pdo->prepare("UPDATE leads SET stage = ?, updated_at = ? WHERE id = ? AND tenant_id = ?")
            ->execute([$stage, $now, $leadId, $tenantId]);
        $engine->dispatchWebhooks($tenantId, 'lead.updated', ['lead_id' => $leadId, 'stage' => $stage]);
        $_SESSION['flash_status'] = "Updated lead #{$leadId} stage to {$stage}.";
    }
    header('Location: /?tab=leads');
    exit;
}

if ($method === 'POST' && $uri === '/leads/import-csv') {
    $agentId = !empty($_POST['agent_id']) ? (int) $_POST['agent_id'] : null;
    $imported = 0;
    if (!empty($_FILES['csv_file']['tmp_name']) && is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
        $lines = file($_FILES['csv_file']['tmp_name'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $idx => $line) {
            $cols = str_getcsv($line);
            if (empty($cols)) continue;
            if ($idx === 0 && (stripos($cols[0], 'name') !== false || stripos($cols[0], 'phone') !== false)) continue;
            $name = trim($cols[0] ?? '');
            $phone = trim($cols[1] ?? $cols[0] ?? '');
            if ($phone === '' || !preg_match('/\d/', $phone)) continue;
            $campaign = trim($cols[2] ?? '') ?: 'CSV Campaign';
            $notes = trim($cols[3] ?? '') ?: null;
            $pdo->prepare("INSERT INTO leads (tenant_id, agent_id, name, phone_number, normalized_phone, stage, assigned_campaign, notes, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'NEW', ?, ?, ?, ?)")
                ->execute([$tenantId, $agentId, $name ?: $phone, $phone, PortalEngine::normalizePhone($phone), $campaign, $notes, $now, $now]);
            $imported++;
        }
    }
    $_SESSION['flash_status'] = "Imported {$imported} lead(s) from CSV.";
    header('Location: /?tab=leads');
    exit;
}

if ($method === 'POST' && $uri === '/api-keys/create') {
    $label = trim((string) ($_POST['label'] ?? 'Operational System Key')) ?: 'Operational System Key';
    $plainKey = 'oas_live_' . bin2hex(random_bytes(16));
    $maskedPreview = oasisMaskApiKey($plainKey);
    $pdo->prepare("
        INSERT INTO integration_api_keys (tenant_id, label, key_prefix, key_hash, plain_preview, scopes, is_active, created_at)
        VALUES (?, ?, ?, ?, ?, 'calls:read,reports:read,leads:read,leads:write,agents:read', 1, ?)
    ")->execute([$tenantId, $label, substr($plainKey, 0, 14), hash('sha256', $plainKey), $maskedPreview, $now]);
    $_SESSION['flash_status'] = "Generated API Key '{$label}': {$plainKey} (Copy now — stored masked for security.)";
    header('Location: /?tab=api');
    exit;
}

if ($method === 'POST' && $uri === '/api-keys/revoke') {
    $keyId = (int) ($_POST['key_id'] ?? 0);
    if ($keyId > 0) {
        $pdo->prepare("UPDATE integration_api_keys SET is_active = 0 WHERE id = ? AND tenant_id = ?")->execute([$keyId, $tenantId]);
        $_SESSION['flash_status'] = "API Key revoked.";
    }
    header('Location: /?tab=api');
    exit;
}

if ($method === 'POST' && $uri === '/webhooks/create') {
    $name = trim((string) ($_POST['name'] ?? 'Main ERP Webhook')) ?: 'Main ERP Webhook';
    $targetUrl = trim((string) ($_POST['target_url'] ?? ''));
    $events = trim((string) ($_POST['events'] ?? 'call.synced,call.missed,lead.updated')) ?: 'call.synced,call.missed,lead.updated';
    if ($targetUrl !== '') {
        $urlCheck = oasisValidatePublicWebhookUrl($targetUrl);
        if (!$urlCheck['ok']) {
            $_SESSION['flash_error'] = 'Webhook blocked: ' . ($urlCheck['error'] ?? 'Use a valid public HTTPS URL.');
            header('Location: /?tab=api');
            exit;
        }
        $secret = 'whsec_' . bin2hex(random_bytes(16));
        $pdo->prepare("
            INSERT INTO webhook_endpoints (tenant_id, name, target_url, signing_secret, events, is_active, created_at)
            VALUES (?, ?, ?, ?, ?, 1, ?)
        ")->execute([$tenantId, $name, $targetUrl, $secret, $events, $now]);
        $_SESSION['flash_status'] = "Webhook '{$name}' configured with HMAC secret {$secret}.";
    }
    header('Location: /?tab=api');
    exit;
}

if ($method === 'POST' && $uri === '/webhooks/test') {
    $sent = $engine->dispatchWebhooks($tenantId, 'call.synced', [
        'test' => true,
        'message' => 'Oasis Technologies Operational System Webhook Verification',
        'sample_call' => [
            'client_phone' => '+254712345678',
            'call_type' => 'OUTGOING',
            'duration_seconds' => 145,
            'disposition_tag' => 'Interested',
        ],
    ]);
    $_SESSION['flash_status'] = $sent > 0 ? "Dispatched test webhook to {$sent} active endpoint(s)." : "No active webhooks configured yet.";
    header('Location: /?tab=api');
    exit;
}

if ($method === 'POST' && $uri === '/webhooks/delete') {
    $hookId = (int) ($_POST['webhook_id'] ?? 0);
    if ($hookId > 0) {
        $pdo->prepare("DELETE FROM webhook_endpoints WHERE id = ? AND tenant_id = ?")->execute([$hookId, $tenantId]);
        $_SESSION['flash_status'] = "Webhook endpoint removed.";
    }
    header('Location: /?tab=api');
    exit;
}

if ($method === 'POST' && $uri === '/billing/select-plan') {
    $planCode = trim((string) ($_POST['plan_code'] ?? 'growth'));
    $billingCycle = ($_POST['billing_cycle'] ?? 'monthly') === 'annual' ? 'annual' : 'monthly';
    if (isset($plans[$planCode])) {
        $chosen = $plans[$planCode];
        $cur = strtoupper((string) ($tenant['currency'] ?? 'TZS'));
        if (!in_array($cur, ['TZS', 'KES', 'USD'], true)) {
            $cur = 'TZS';
        }
        $amountUsd = $billingCycle === 'annual' ? ($chosen['annual_usd'] * 12) : $chosen['monthly_usd'];
        $amountLocal = PortalEngine::planNumericAmount($chosen, $cur, $billingCycle);
        $pdo->prepare("UPDATE tenants SET plan_code = ?, billing_cycle = ?, updated_at = ? WHERE id = ?")
            ->execute([$planCode, $billingCycle, $now, $tenantId]);
        $invNum = 'INV-' . date('Ymd') . '-' . random_int(100, 999);
        $pdo->prepare("INSERT INTO subscription_invoices (tenant_id, invoice_number, plan_code, billing_cycle, amount_usd, currency, amount_local, status, issued_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'PAID', ?)")
            ->execute([$tenantId, $invNum, $planCode, $billingCycle, $amountUsd, $cur, $amountLocal, $now]);
        $_SESSION['flash_status'] = "Switched to {$chosen['name']} Plan (" . ucfirst($billingCycle) . "). Invoice {$invNum} generated in {$cur}.";
    }
    header('Location: /?tab=billing');
    exit;
}

if ($method === 'POST' && $uri === '/tenant/update') {
    $newName = trim((string) ($_POST['tenant_name'] ?? 'Oasis Technologies'));
    $rawCur = strtoupper(trim((string) ($_POST['currency'] ?? 'TZS')));
    $currency = in_array($rawCur, ['TZS', 'KES', 'USD'], true) ? $rawCur : 'TZS';
    if ($newName !== '') {
        $pdo->prepare("UPDATE tenants SET name = ?, currency = ?, updated_at = ? WHERE id = ?")
            ->execute([$newName, $currency, $now, $tenantId]);
        $_SESSION['flash_status'] = "Organization settings saved (Currency: {$currency}).";
    }
    header('Location: /?tab=settings');
    exit;
}

if ($method === 'POST' && $uri === '/users/create') {
    $uName = trim((string) ($_POST['name'] ?? ''));
    $uEmail = strtolower(trim((string) ($_POST['email'] ?? '')));
    $uPass = (string) ($_POST['password'] ?? '');
    $uRole = in_array($_POST['role'] ?? 'manager', ['admin', 'manager', 'viewer'], true) ? $_POST['role'] : 'manager';

    if ($uName === '' || !filter_var($uEmail, FILTER_VALIDATE_EMAIL) || strlen($uPass) < 8 || !preg_match('/[A-Za-z]/', $uPass) || !preg_match('/[0-9]/', $uPass)) {
        $_SESSION['flash_error'] = 'Provide a valid name, email, and strong password (min 8 chars with letters and numbers).';
    } else {
        $chk = $pdo->prepare("SELECT 1 FROM portal_users WHERE LOWER(email) = ? LIMIT 1");
        $chk->execute([$uEmail]);
        if ($chk->fetchColumn()) {
            $_SESSION['flash_error'] = "Email '{$uEmail}' is already registered.";
        } else {
            $pdo->prepare("
                INSERT INTO portal_users (tenant_id, name, email, password_hash, role, is_active, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, 1, ?, ?)
            ")->execute([$tenantId, $uName, $uEmail, password_hash($uPass, PASSWORD_DEFAULT), $uRole, $now, $now]);
            $_SESSION['flash_status'] = "Team user '{$uName}' ({$uEmail}) created with role " . strtoupper($uRole) . ".";
        }
    }
    header('Location: /?tab=users');
    exit;
}

if ($method === 'POST' && $uri === '/users/toggle') {
    $targetId = (int) ($_POST['user_id'] ?? 0);
    if ($targetId > 0 && $targetId !== (int) $currentUser['id']) {
        $pdo->prepare("UPDATE portal_users SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END, updated_at = ? WHERE id = ? AND tenant_id = ?")
            ->execute([$now, $targetId, $tenantId]);
        if (function_exists('oasisRevokeAllUserRememberTokens')) {
            oasisRevokeAllUserRememberTokens($pdo, $targetId);
        }
        $_SESSION['flash_status'] = "Updated team user status.";
    }
    header('Location: /?tab=users');
    exit;
}

if ($method === 'POST' && $uri === '/users/change-password') {
    $currentPass = (string) ($_POST['current_password'] ?? '');
    $newPass = (string) ($_POST['new_password'] ?? '');
    $destTab = (($_POST['return_tab'] ?? '') === 'profile') ? 'profile' : 'users';
    if (!password_verify($currentPass, (string) $currentUser['password_hash'])) {
        $_SESSION['flash_error'] = 'Current password is incorrect.';
    } elseif (strlen($newPass) < 8 || !preg_match('/[A-Za-z]/', $newPass) || !preg_match('/[0-9]/', $newPass)) {
        $_SESSION['flash_error'] = 'New password must be at least 8 characters and include both letters and numbers.';
    } else {
        $pdo->prepare("UPDATE portal_users SET password_hash = ?, updated_at = ? WHERE id = ?")
            ->execute([password_hash($newPass, PASSWORD_DEFAULT), $now, $currentUser['id']]);
        $hadRemember = !empty($_COOKIE['oasis_remember']);
        if (function_exists('oasisRevokeAllUserRememberTokens')) {
            oasisRevokeAllUserRememberTokens($pdo, (int) $currentUser['id']);
        }
        if ($hadRemember && function_exists('oasisIssueRememberToken')) {
            oasisIssueRememberToken($pdo, (int) $currentUser['id']);
        }
        $_SESSION['flash_status'] = 'Your password has been updated securely.';
    }
    header('Location: /?tab=' . $destTab);
    exit;
}

if ($method === 'POST' && $uri === '/profile/update') {
    $pName = trim((string) ($_POST['name'] ?? ''));
    $pEmail = strtolower(trim((string) ($_POST['email'] ?? '')));
    $pPhone = trim((string) ($_POST['phone'] ?? ''));
    $pTitle = trim((string) ($_POST['job_title'] ?? ''));

    if ($pName === '' || !filter_var($pEmail, FILTER_VALIDATE_EMAIL)) {
        $_SESSION['flash_error'] = 'Please enter a valid full name and email address.';
    } else {
        $dupStmt = $pdo->prepare("SELECT id FROM portal_users WHERE LOWER(email) = ? AND id != ? LIMIT 1");
        $dupStmt->execute([$pEmail, (int) $currentUser['id']]);
        if ($dupStmt->fetchColumn()) {
            $_SESSION['flash_error'] = 'That email address is already registered to another account.';
        } else {
            $pdo->prepare("UPDATE portal_users SET name = ?, email = ?, phone = ?, job_title = ?, updated_at = ? WHERE id = ?")
                ->execute([
                    mb_substr($pName, 0, 100),
                    $pEmail,
                    $pPhone !== '' ? mb_substr($pPhone, 0, 40) : null,
                    $pTitle !== '' ? mb_substr($pTitle, 0, 80) : null,
                    $now,
                    (int) $currentUser['id'],
                ]);
            $_SESSION['flash_status'] = 'Your personal profile has been updated.';
        }
    }
    header('Location: /?tab=profile');
    exit;
}

if ($method === 'POST' && $uri === '/profile/organization') {
    $canEditOrg = $isSuperAdmin || in_array(strtolower((string) ($currentUser['role'] ?? '')), ['owner', 'admin'], true);
    if (!$canEditOrg) {
        $_SESSION['flash_error'] = 'Only workspace owners or admins can update organization details.';
    } else {
        $orgName = trim((string) ($_POST['company_name'] ?? ''));
        $bizPhone = trim((string) ($_POST['business_phone'] ?? ''));
        $bizEmail = strtolower(trim((string) ($_POST['business_email'] ?? '')));
        $industry = trim((string) ($_POST['industry'] ?? ''));
        $country = trim((string) ($_POST['country'] ?? 'Tanzania')) ?: 'Tanzania';
        $curr = strtoupper(trim((string) ($_POST['currency'] ?? 'TZS')));
        if (!in_array($curr, ['TZS', 'KES', 'USD'], true)) {
            $curr = 'TZS';
        }
        if ($orgName === '') {
            $_SESSION['flash_error'] = 'Organization name cannot be empty.';
        } elseif ($bizEmail !== '' && !filter_var($bizEmail, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['flash_error'] = 'Please enter a valid business email address.';
        } else {
            $pdo->prepare("
                UPDATE tenants
                SET name = ?, business_phone = ?, business_email = ?, industry = ?, country = ?, currency = ?, updated_at = ?
                WHERE id = ?
            ")->execute([
                mb_substr($orgName, 0, 120),
                $bizPhone !== '' ? mb_substr($bizPhone, 0, 40) : null,
                $bizEmail !== '' ? $bizEmail : null,
                $industry !== '' ? mb_substr($industry, 0, 80) : null,
                mb_substr($country, 0, 60),
                $curr,
                $now,
                $tenantId,
            ]);
            $_SESSION['flash_status'] = 'Organization profile updated successfully.';
        }
    }
    header('Location: /?tab=profile');
    exit;
}

if ($method === 'POST' && $uri === '/profile/revoke-other-sessions') {
    $hadRemember = !empty($_COOKIE['oasis_remember']);
    if (function_exists('oasisRevokeAllUserRememberTokens')) {
        oasisRevokeAllUserRememberTokens($pdo, (int) $currentUser['id']);
    }
    if ($hadRemember && function_exists('oasisIssueRememberToken')) {
        oasisIssueRememberToken($pdo, (int) $currentUser['id']);
    }
    $_SESSION['flash_status'] = 'Signed out of all other remembered devices.';
    header('Location: /?tab=profile');
    exit;
}

if ($method === 'POST' && $uri === '/data/clear-calls') {
    $pdo->prepare("DELETE FROM call_notes WHERE tenant_id = ?")->execute([$tenantId]);
    $pdo->prepare("DELETE FROM call_logs WHERE tenant_id = ?")->execute([$tenantId]);
    $_SESSION['flash_status'] = "Cleared all call logs. Ready for live Android phone sync!";
    header('Location: /?tab=summary');
    exit;
}

if ($method === 'POST' && $uri === '/data/simulate-sync') {
    $agent = $pdo->query("SELECT * FROM agents WHERE tenant_id = {$tenantId} ORDER BY id ASC LIMIT 1")->fetch();
    if ($agent) {
        $nowMs = time() * 1000;
        $engine->apiBatchSync($agent, [
            'device_uuid' => $agent['device_uuid'] ?: 'live-test-device',
            'calls' => [
                [
                    'sync_hash' => hash('sha256', 'live_sim_' . $nowMs . '_1'),
                    'phone_number' => '+254 712 345 678',
                    'normalized_number' => '712345678',
                    'contact_name' => 'Grace Mwangi',
                    'call_type' => 'INCOMING',
                    'duration_seconds' => 215,
                    'call_timestamp' => $nowMs - 600000,
                    'sim_slot_index' => 0,
                    'sim_slot_label' => 'SIM 1',
                    'is_resolved' => true,
                    'disposition_tag' => 'Interested',
                    'note' => 'Verified live cloud sync & ERP webhook',
                ],
                [
                    'sync_hash' => hash('sha256', 'live_sim_' . $nowMs . '_2'),
                    'phone_number' => '+254 722 111 444',
                    'normalized_number' => '722111444',
                    'contact_name' => 'Kevin Otieno',
                    'call_type' => 'MISSED',
                    'duration_seconds' => 0,
                    'call_timestamp' => $nowMs - 180000,
                    'sim_slot_index' => 1,
                    'sim_slot_label' => 'SIM 2',
                    'is_resolved' => false,
                    'disposition_tag' => 'Follow-Up',
                    'note' => 'Missed inbound inquiry — needs callback',
                ],
            ],
        ]);
        $_SESSION['flash_status'] = "Simulated live batch sync (2 Today calls added to Dashboard & Webhooks triggered).";
    }
    header('Location: /?tab=summary');
    exit;
}

// =========================================================================
// Load Dashboard Data
// =========================================================================

$tenantStmtReload = $pdo->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
$tenantStmtReload->execute([$tenantId]);
$tenant = $tenantStmtReload->fetch();
$activePlanCode = $tenant['plan_code'] ?? 'growth';
$activeBillingCycle = $tenant['billing_cycle'] ?? 'monthly';
$currency = strtoupper((string) ($tenant['currency'] ?? 'TZS'));
if (!in_array($currency, ['TZS', 'KES', 'USD'], true)) {
    $currency = 'TZS';
}
$activePlan = $plans[$activePlanCode] ?? $plans['growth'];
$portalUsers = $pdo->query("SELECT id, name, email, role, is_active, last_login_at, created_at FROM portal_users WHERE tenant_id = {$tenantId} ORDER BY id ASC")->fetchAll();

ob_start(function (string $html) use ($csrfToken): string {
    $hidden = '<input type="hidden" name="_csrf" value="' . htmlspecialchars($csrfToken, ENT_QUOTES) . '">';
    return (string) preg_replace('/(<form\b[^>]*method=["\']POST["\'][^>]*>)/i', '$1' . $hidden, $html);
});

$activeTab = $_GET['tab'] ?? ($isSuperAdmin ? 'sa_overview' : 'summary');
if ($activeTab === 'superadmin') {
    $activeTab = 'sa_overview';
}
$isInSuperAdminMode = $isSuperAdmin && oasisIsSuperAdminTab($activeTab);

$reportFilter = $_GET['filter'] ?? 'all';
$rawRangeParam = trim((string) ($_GET['range'] ?? ''));
$dateFromParam = trim((string) ($_GET['date_from'] ?? ''));
$dateToParam = trim((string) ($_GET['date_to'] ?? ''));
$agentFilterId = (isset($_GET['agent_id']) && $_GET['agent_id'] !== '') ? (int) $_GET['agent_id'] : null;
$searchQuery = trim((string) ($_GET['q'] ?? ''));
$showAllReportRows = (($_GET['limit'] ?? '') === 'all');

$flashStatus = $_SESSION['flash_status'] ?? null;
$flashError = $_SESSION['flash_error'] ?? null;
unset($_SESSION['flash_status'], $_SESSION['flash_error']);

$allCalls = $pdo->query("
    SELECT c.*, a.name AS agent_name
    FROM call_logs c
    LEFT JOIN agents a ON a.id = c.agent_id
    WHERE c.tenant_id = {$tenantId}
    ORDER BY c.call_timestamp DESC
")->fetchAll();

$agents = $pdo->query("
    SELECT a.*,
           (SELECT COUNT(*) FROM call_logs c WHERE c.agent_id = a.id) AS total_calls_count,
           (SELECT COUNT(*) FROM call_logs c WHERE c.agent_id = a.id AND c.duration_seconds > 0) AS connected_calls_count,
           (SELECT COALESCE(SUM(c.duration_seconds), 0) FROM call_logs c WHERE c.agent_id = a.id) AS total_talk_seconds
    FROM agents a
    WHERE a.tenant_id = {$tenantId}
    ORDER BY total_calls_count DESC, a.id ASC
")->fetchAll();

$primaryPairingCode = $agents[0]['pairing_code'] ?? '123456';

$leads = $pdo->query("
    SELECT l.*, a.name AS agent_name
    FROM leads l
    LEFT JOIN agents a ON a.id = l.agent_id
    WHERE l.tenant_id = {$tenantId}
    ORDER BY l.id DESC
")->fetchAll();

$apiKeys = $pdo->query("SELECT * FROM integration_api_keys WHERE tenant_id = {$tenantId} ORDER BY id DESC")->fetchAll();
$webhooks = $pdo->query("SELECT * FROM webhook_endpoints WHERE tenant_id = {$tenantId} ORDER BY id DESC")->fetchAll();
$invoices = $pdo->query("SELECT * FROM subscription_invoices WHERE tenant_id = {$tenantId} ORDER BY id DESC LIMIT 20")->fetchAll();

$activeApiKeyPreview = 'oas_live_...';
foreach ($apiKeys as $k) {
    if ((int) $k['is_active'] === 1) {
        $activeApiKeyPreview = $k['plain_preview'];
        break;
    }
}

$scheme = (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) ? $_SERVER['HTTP_X_FORWARDED_PROTO'] : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http'));
$hostHeader = $_SERVER['HTTP_HOST'] ?? 'localhost:8000';
$portalBaseUrl = $scheme . '://' . $hostHeader;

// Time Windows (Today, Yesterday, Last 7 Days for side-by-side comparison cards)
$todayStart = strtotime('today 00:00:00');
$todayEnd = strtotime('today 23:59:59');
$yesterdayStart = strtotime('yesterday 00:00:00');
$yesterdayEnd = strtotime('yesterday 23:59:59');
$lastWeekStart = strtotime('-6 days 00:00:00');
$lastWeekEnd = $todayEnd;

$todayCalls = [];
$yesterdayCalls = [];
$lastWeekCalls = [];
$neverAttendedCalls = [];

foreach ($allCalls as $call) {
    $tsSec = oasisCallTimestampSec($call);

    if ($tsSec >= $todayStart && $tsSec <= $todayEnd) {
        $todayCalls[] = $call;
    } elseif ($tsSec >= $yesterdayStart && $tsSec <= $yesterdayEnd) {
        $yesterdayCalls[] = $call;
    }
    if ($tsSec >= $lastWeekStart && $tsSec <= $lastWeekEnd) {
        $lastWeekCalls[] = $call;
    }

    if ((int) $call['is_resolved'] === 0 && in_array($call['call_type'], ['MISSED', 'REJECTED'], true)) {
        $neverAttendedCalls[] = $call;
    }
}

// Resolve Active Date Window (shared across Executive Dashboard & Call Reports)
if ($rawRangeParam !== '') {
    $effectiveRange = $rawRangeParam;
} elseif ($dateFromParam !== '' || $dateToParam !== '') {
    $effectiveRange = 'custom';
} elseif ($activeTab === 'summary') {
    $effectiveRange = count($todayCalls) > 0 ? 'today' : 'all';
} else {
    $effectiveRange = 'all';
}

$activeWindow = oasisResolveDateWindow($effectiveRange, $dateFromParam, $dateToParam);
$dateScope = $activeWindow['range'];
$dateFromValue = $activeWindow['date_from'] ?: date('Y-m-d');
$dateToValue = $activeWindow['date_to'] ?: date('Y-m-d');

// Dynamic Dashboard Slice (changes summary, charts, leaderboard & stream when date changes!)
$dashboardCalls = oasisFilterCalls($allCalls, $activeWindow, 'all', '', $agentFilterId);
$dashboardMetrics = $engine->computePeriodMetrics($dashboardCalls);
$dashboardIncomingDur = PortalEngine::formatDuration((int) $dashboardMetrics['incoming_duration_seconds']);
$dashboardOutgoingDur = PortalEngine::formatDuration((int) $dashboardMetrics['outgoing_duration_seconds']);
$dashboardAgentLeaderboard = oasisComputeAgentBreakdown($agents, $dashboardCalls);

$hourlyBuckets = array_fill(0, 24, 0);
foreach ($dashboardCalls as $call) {
    $tsSec = oasisCallTimestampSec($call);
    $hour = (int) date('G', $tsSec);
    if ($hour >= 0 && $hour < 24) {
        $hourlyBuckets[$hour]++;
    }
}

$allMetrics = $engine->computePeriodMetrics($allCalls);
$todayMetrics = $engine->computePeriodMetrics($todayCalls);
$yesterdayMetrics = $engine->computePeriodMetrics($yesterdayCalls);
$lastWeekMetrics = $engine->computePeriodMetrics($lastWeekCalls);

$periodCards = [
    ['title' => 'Today', 'subtitle' => date('d M Y', $todayStart), 'accent' => 'sky', 'range' => 'today', 'metrics' => $todayMetrics],
    ['title' => 'Yesterday', 'subtitle' => date('d M Y', $yesterdayStart), 'accent' => 'orange', 'range' => 'yesterday', 'metrics' => $yesterdayMetrics],
    ['title' => 'Last 7 Days', 'subtitle' => date('d M', $lastWeekStart) . ' – ' . date('d M Y', $lastWeekEnd), 'accent' => 'sky', 'range' => 'last_7_days', 'metrics' => $lastWeekMetrics],
];

// Group Never Attended by Caller
$neverAttendedGroups = [];
foreach ($neverAttendedCalls as $mc) {
    $key = $mc['normalized_phone'] ?: $mc['client_phone'];
    if (!isset($neverAttendedGroups[$key])) {
        $neverAttendedGroups[$key] = [
            'normalized_phone' => $key,
            'client_phone' => $mc['client_phone'],
            'contact_name' => $mc['contact_name'],
            'count' => 1,
            'last_timestamp' => (int) $mc['call_timestamp'],
            'sim_slot_label' => $mc['sim_slot_label'],
            'agent_name' => $mc['agent_name'],
            'note' => $mc['note'],
            'disposition_tag' => $mc['disposition_tag'],
        ];
    } else {
        $neverAttendedGroups[$key]['count']++;
        if ((int) $mc['call_timestamp'] > $neverAttendedGroups[$key]['last_timestamp']) {
            $neverAttendedGroups[$key]['last_timestamp'] = (int) $mc['call_timestamp'];
        }
    }
}

// Filtered Report Rows + Metrics + Top Clients & Sorting (used by Call Reports tab, preserving custom date + agent + search)
$reportSort = strtolower(trim((string) ($_GET['sort'] ?? 'latest')));
if (!in_array($reportSort, ['latest', 'duration_desc', 'duration_asc', 'client_calls', 'client_duration'], true)) {
    $reportSort = 'latest';
}
$topClientsMode = strtolower(trim((string) ($_GET['top_by'] ?? 'calls'))) === 'duration' ? 'duration' : 'calls';

$filteredReportRows = oasisFilterCalls($allCalls, $activeWindow, $reportFilter, $searchQuery, $agentFilterId);
$topClientsData = oasisComputeTopClients($filteredReportRows, $topClientsMode, 10);
$filteredReportRows = oasisSortReportCalls($filteredReportRows, $reportSort, $topClientsData['map']);
$reportMetrics = $engine->computePeriodMetrics($filteredReportRows);
$reportIncomingDur = PortalEngine::formatDuration((int) $reportMetrics['incoming_duration_seconds']);
$reportOutgoingDur = PortalEngine::formatDuration((int) $reportMetrics['outgoing_duration_seconds']);

$dashboardExportQuery = oasisBuildQuery([
    'range' => $activeWindow['range'],
    'date_from' => $activeWindow['range'] === 'custom' ? $activeWindow['date_from'] : '',
    'date_to' => $activeWindow['range'] === 'custom' ? $activeWindow['date_to'] : '',
    'agent_id' => $agentFilterId,
    'from_tab' => 'summary',
]);
$reportExportQuery = oasisBuildQuery([
    'range' => $activeWindow['range'],
    'date_from' => $activeWindow['range'] === 'custom' ? $activeWindow['date_from'] : '',
    'date_to' => $activeWindow['range'] === 'custom' ? $activeWindow['date_to'] : '',
    'filter' => $reportFilter,
    'agent_id' => $agentFilterId,
    'q' => $searchQuery,
    'from_tab' => 'reports',
]);

$unattendedMissedCount = count($neverAttendedCalls);
$pairedDevicesCount = count(array_filter($agents, fn ($a) => !empty($a['device_uuid'])));

// Compute human-readable phone sync health status for each connected phone
$phoneSyncCards = [];
$agentMetricsMap = [];
foreach ($dashboardAgentLeaderboard as $am) {
    $agentMetricsMap[(int) $am['id']] = $am;
}
$nowUtcTs = time();
foreach ($agents as $ag) {
    $aid = (int) $ag['id'];
    $hasDevice = !empty($ag['device_uuid']);
    $lastSyncRaw = trim((string) ($ag['last_sync_at'] ?? ''));
    $lastSyncTs = $lastSyncRaw !== '' ? strtotime($lastSyncRaw . ' UTC') : false;
    $diffSec = ($lastSyncTs !== false) ? max(0, $nowUtcTs - $lastSyncTs) : null;

    if (!$hasDevice) {
        $syncState = 'unpaired';
        $syncLabel = 'Waiting to pair • Code ' . ($ag['pairing_code'] ?? '');
    } elseif ($diffSec === null) {
        $syncState = 'idle';
        $syncLabel = 'Paired • No sync yet';
    } elseif ($diffSec < 120) {
        $syncState = 'live';
        $syncLabel = 'Synced just now';
    } elseif ($diffSec < 3600) {
        $syncState = 'live';
        $syncLabel = 'Synced ' . (int) floor($diffSec / 60) . 'm ago';
    } elseif ($diffSec < 86400) {
        $syncState = 'idle';
        $syncLabel = 'Synced ' . (int) floor($diffSec / 3600) . 'h ago';
    } else {
        $syncState = 'idle';
        $syncLabel = 'Last sync ' . (int) floor($diffSec / 86400) . 'd ago';
    }

    $am = $agentMetricsMap[$aid] ?? ['total_calls' => 0, 'connected' => 0, 'talk_seconds' => 0, 'missed' => 0];
    $phoneSyncCards[] = [
        'id' => $aid,
        'name' => (string) ($ag['name'] ?: 'Phone'),
        'device_model' => (string) ($ag['device_model'] ?: 'Android Phone'),
        'sim_slot' => (string) ($ag['tracked_sim_slot'] ?: 'BOTH'),
        'pairing_code' => (string) ($ag['pairing_code'] ?? ''),
        'sync_state' => $syncState,
        'sync_label' => $syncLabel,
        'period_calls' => (int) $am['total_calls'],
        'period_connected' => (int) $am['connected'],
        'period_missed' => (int) $am['missed'],
        'period_talk_seconds' => (int) $am['talk_seconds'],
    ];
}
$totalTalkMinutes = (int) round(((int) $dashboardMetrics['call_duration_seconds']) / 60);
$targetsSummary = oasisComputeTargetsSummary($tenant, $agents, $allCalls);
$activeRedirectCount = 0;
$rtStmt = $pdo->prepare("SELECT * FROM call_redirect_rules WHERE tenant_id = ? AND is_enabled = 1");
$rtStmt->execute([$tenantId]);
foreach ($rtStmt->fetchAll() as $rr) {
    if (oasisIsRedirectRuleActiveNow($rr)) {
        $activeRedirectCount++;
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= $isInSuperAdminMode ? 'Super Admin — Oasis Calls' : (htmlspecialchars($tenant['name']) . ' — Oasis Calls') ?></title>
    <link rel="manifest" href="/manifest.json?v=4">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Oasis Calls">
    <link rel="icon" type="image/svg+xml" href="/favicon.svg?v=4">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=4">
    <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=4">
    <link rel="shortcut icon" href="/favicon.ico?v=4">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=4">
    <meta name="theme-color" content="#FFFFFF">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrfToken) ?>">
    <link rel="stylesheet" href="https://vdk-viber-runtime-prod.bot.botpress.host/edge/webchat.css" />
    <script>
        (function() {
            const saved = localStorage.getItem('oasis_theme');
            const prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
            if (saved === 'dark' || (!saved && prefersDark)) {
                document.documentElement.classList.add('dark');
                document.documentElement.classList.remove('light');
            }
        })();
    </script>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    colors: {
                        oasis: {
                            sky: '#1A73E8',
                            skyDark: '#1557B0',
                            orange: '#F47F16',
                            charcoal: '#202124'
                        }
                    }
                }
            }
        }
    </script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; -webkit-font-smoothing: antialiased; }
        .clean-tile { transition: border-color 0.15s ease, background-color 0.15s ease; }
    </style>
</head>
<body class="min-h-screen bg-[#F8F9FA] dark:bg-[#13161B] text-[#202124] dark:text-slate-100 flex transition-colors duration-150">

    <!-- Google-Clean Minimalist Sidebar (Completely Separated for Super Admin vs Client User) -->
    <aside class="w-60 bg-white dark:bg-[#1B1F27] border-r border-[#E8EAED] dark:border-[#2D333E] hidden lg:flex flex-col justify-between shrink-0 sticky top-0 h-screen">
        <div>
            <!-- Clean Brand Header -->
            <a href="<?= $isInSuperAdminMode ? '/?tab=sa_overview' : '/?tab=summary' ?>" class="h-16 px-5 border-b border-[#E8EAED] dark:border-[#2D333E] flex items-center gap-3">
                <img src="/favicon.svg?v=4" alt="Oasis Calls" class="w-8 h-8 rounded-lg shrink-0">
                <div class="min-w-0">
                    <div class="text-sm font-semibold tracking-tight text-[#202124] dark:text-white leading-tight">Oasis Calls</div>
                    <p class="text-[11px] text-[#5F6368] dark:text-slate-400 truncate">
                        <?= $isInSuperAdminMode ? 'Platform Super Admin' : htmlspecialchars($tenant['name']) ?>
                    </p>
                </div>
            </a>

            <!-- Role-Specific Navigation -->
            <nav class="p-3 space-y-0.5">
                <?php
                if ($isInSuperAdminMode) {
                    $saDebugOn = function_exists('oasisIsDebugModeEnabled') ? oasisIsDebugModeEnabled($pdo) : false;
                    $saErr24h = 0;
                    try {
                        $saErr24h = (int) ($pdo->query("SELECT COUNT(*) FROM system_debug_logs WHERE level IN ('ERROR','CRITICAL') AND created_at >= datetime('now', '-24 hours')")->fetchColumn() ?: 0);
                    } catch (\Throwable $ignored) {}
                    $nav = [
                        ['tab' => 'sa_overview', 'label' => 'Overview & Revenue', 'badge' => null, 'icon' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/>'],
                        ['tab' => 'sa_accounts', 'label' => 'Client Accounts', 'badge' => null, 'icon' => '<path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/>'],
                        ['tab' => 'sa_users', 'label' => 'Users & Passwords', 'badge' => null, 'icon' => '<path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/>'],
                        ['tab' => 'sa_plans', 'label' => 'Plans & Pricing', 'badge' => null, 'icon' => '<rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/>'],
                        ['tab' => 'sa_customers', 'label' => 'Customer Messaging', 'badge' => null, 'icon' => '<path d="M22 2L11 13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>'],
                        ['tab' => 'sa_gateways', 'label' => 'SMS & WhatsApp APIs', 'badge' => null, 'icon' => '<path d="M21 11.5a8.38 8.38 0 01-.9 3.8 8.5 8.5 0 01-7.6 4.7 8.38 8.38 0 01-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 01-.9-3.8 8.5 8.5 0 014.7-7.6 8.38 8.38 0 013.8-.9h.5a8.48 8.48 0 018 8v.5z"/>'],
                        ['tab' => 'sa_debug', 'label' => 'Debug & Health', 'badge' => $saErr24h > 0 ? $saErr24h : ($saDebugOn ? 'ON' : null), 'badge_danger' => $saErr24h > 0, 'icon' => '<path d="M12 20v-6"/><path d="M8 20v-2a4 4 0 018 0v2"/><path d="M6 12h12"/><path d="M12 4a4 4 0 014 4v4H8V8a4 4 0 014-4z"/><path d="M4 8l4 2"/><path d="M20 8l-4 2"/><path d="M4 16l4-2"/><path d="M20 16l-4-2"/>'],
                    ];
                } else {
                    $nav = [
                        ['tab' => 'summary', 'label' => 'Overview', 'badge' => null, 'icon' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/>'],
                        ['tab' => 'analytics', 'label' => 'Analytics & Insights', 'badge' => null, 'icon' => '<path d="M3 3v18h18"/><rect x="7" y="10" width="3" height="7" rx="0.5"/><rect x="12" y="6" width="3" height="11" rx="0.5"/><rect x="17" y="13" width="3" height="4" rx="0.5"/>'],
                        ['tab' => 'reports', 'label' => 'Call Reports', 'badge' => count($allCalls), 'icon' => '<path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>'],
                        ['tab' => 'missed', 'label' => 'Missed Calls', 'badge' => $unattendedMissedCount, 'badge_danger' => true, 'icon' => '<path d="M10.68 13.31a16 16 0 003.41 2.6l1.27-1.27a2 2 0 012.11-.45 12.84 12.84 0 002.81.7 2 2 0 011.72 2v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07"/><line x1="22" y1="2" x2="2" y2="22"/>'],
                        ['tab' => 'agents', 'label' => 'Connected Phones', 'badge' => $pairedDevicesCount, 'icon' => '<rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/>'],
                        ['tab' => 'targets', 'label' => 'Targets & Redirect', 'badge' => $activeRedirectCount > 0 ? 'LIVE' : null, 'icon' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.5"/>'],
                        ['tab' => 'leads', 'label' => 'Leads & Dialer', 'badge' => count($leads), 'icon' => '<path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/>'],
                        ['tab' => 'billing', 'label' => 'Plan & Billing', 'badge' => null, 'icon' => '<rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/>'],
                        ['tab' => 'users', 'label' => 'Team', 'badge' => count($portalUsers), 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>'],
                        ['tab' => 'api', 'label' => 'API & Webhooks', 'badge' => null, 'icon' => '<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>'],
                        ['tab' => 'profile', 'label' => 'My Profile', 'badge' => null, 'icon' => '<path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/>'],
                        ['tab' => 'settings', 'label' => 'Settings', 'badge' => null, 'icon' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 01-2.83 2.83l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09a1.65 1.65 0 00-1-1.51 1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 01-2.83-2.83l.06-.06a1.65 1.65 0 00.33-1.82 1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09A1.65 1.65 0 004.6 9a1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 012.83-2.83l.06.06a1.65 1.65 0 001.82.33H9a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 012.83 2.83l-.06.06a1.65 1.65 0 00-.33 1.82V9c.26.6.85 1 1.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z"/>'],
                    ];
                }
                foreach ($nav as $item):
                    $isActive = $activeTab === $item['tab'];
                ?>
                    <a href="/?tab=<?= $item['tab'] ?>"
                       class="flex items-center justify-between px-3.5 py-2.5 rounded-full text-[13px] font-medium transition <?= $isActive
                           ? 'bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8]'
                           : 'text-[#3C4043] dark:text-slate-300 hover:bg-[#F1F3F4] dark:hover:bg-white/5' ?>">
                        <span class="flex items-center gap-3 min-w-0">
                            <svg class="w-4 h-4 shrink-0 <?= $isActive ? 'text-[#1967D2] dark:text-[#8AB4F8]' : 'text-[#5F6368] dark:text-slate-400' ?>" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24">
                                <?= $item['icon'] ?>
                            </svg>
                            <span class="truncate"><?= $item['label'] ?></span>
                        </span>
                        <?php if ($item['badge'] !== null && $item['badge'] !== 0): ?>
                            <span class="text-[11px] font-medium <?= !empty($item['badge_danger'])
                                ? 'px-1.5 py-0.5 rounded-full bg-rose-500 text-white text-[10px]'
                                : 'text-[#5F6368] dark:text-slate-400' ?>">
                                <?= htmlspecialchars((string) $item['badge']) ?>
                            </span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </nav>
        </div>

        <!-- Minimal Footer (Role-Aware: No Pairing Clutter on Super Admin!) -->
        <div class="p-4 border-t border-[#E8EAED] dark:border-[#2D333E] space-y-3">
            <?php if ($isInSuperAdminMode): ?>
                <a href="/?tab=summary" class="block text-center px-3 py-2 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] text-xs font-medium text-[#5F6368] dark:text-slate-300 hover:bg-[#F1F3F4] dark:hover:bg-white/5 transition">
                    Open client view
                </a>
            <?php else: ?>
                <div class="rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] p-3">
                    <div class="flex items-center justify-between text-[11px] text-[#5F6368] dark:text-slate-400">
                        <a href="/?tab=agents" class="hover:text-[#1A73E8] transition">Pairing Code</a>
                        <span class="text-emerald-600 dark:text-emerald-400 font-medium"><?= $pairedDevicesCount ?>/<?= (int) $activePlan['max_agents'] ?> phones</span>
                    </div>
                    <div class="flex items-center justify-between gap-2 mt-1">
                        <a href="/?tab=agents" class="font-mono text-base font-semibold tracking-widest text-[#202124] dark:text-white hover:text-[#1A73E8] transition"><?= htmlspecialchars($primaryPairingCode) ?></a>
                        <button type="button"
                                onclick="openOasisPairingQr('<?= htmlspecialchars($primaryPairingCode, ENT_QUOTES) ?>', 'Quick Pair')"
                                class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] text-[11px] font-medium hover:bg-[#1A73E8] hover:text-white transition"
                                title="Show scannable QR code">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM20 14v3h-3M14 20h6"/></svg>
                            QR
                        </button>
                    </div>
                </div>
            <?php endif; ?>

            <div class="flex items-center justify-between gap-2 px-1">
                <a href="/?tab=profile" class="min-w-0 group" title="View & edit your profile">
                    <p class="text-xs font-medium text-[#202124] dark:text-white group-hover:text-[#1A73E8] truncate transition"><?= htmlspecialchars($currentUser['name']) ?></p>
                    <p class="text-[11px] text-[#5F6368] dark:text-slate-400 truncate"><?= $isSuperAdmin ? 'Super Admin' : ucfirst((string) $currentUser['role']) ?> · Profile</p>
                </a>
                <form method="POST" action="/logout">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <button type="submit" class="px-2.5 py-1 rounded-lg text-xs font-medium text-[#5F6368] hover:text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-500/10 transition">Sign out</button>
                </form>
            </div>
        </div>
    </aside>

    <!-- Main Right Column -->
    <div class="flex-1 flex flex-col min-w-0">
        <!-- Clean Google-Style Top Bar -->
        <header class="h-16 bg-white dark:bg-[#1B1F27] border-b border-[#E8EAED] dark:border-[#2D333E] px-5 sm:px-8 flex items-center justify-between gap-4 sticky top-0 z-20">
            <div class="flex items-center gap-3 min-w-0">
                <img src="/favicon.svg?v=4" alt="Oasis Calls" class="w-7 h-7 rounded-lg lg:hidden">
                <h1 class="text-base sm:text-lg font-semibold text-[#202124] dark:text-white truncate">
                    <?= match ($activeTab) {
                        'sa_overview' => 'Overview & Revenue',
                        'sa_accounts' => 'Client Accounts',
                        'sa_users' => 'Users & Passwords',
                        'sa_plans' => 'Plans & Pricing',
                        'sa_customers' => 'Customer Messaging, Trials & Broadcasts',
                        'sa_gateways' => 'SMS & WhatsApp APIs',
                        'sa_debug' => 'Debug & System Health',
                        'analytics' => 'Analytics, Target vs Actual & Insights',
                        'reports' => 'Call Reports',
                        'missed' => 'Missed Calls',
                        'leads' => 'Leads & Dialer',
                        'agents' => 'Connected Phones',
                        'targets' => 'Targets & Call Redirect',
                        'api' => 'API & Webhooks',
                        'billing' => 'Plan & Billing',
                        'users' => 'Team',
                        'profile' => 'My Profile',
                        'settings' => 'Settings',
                        default => 'Overview',
                    } ?>
                </h1>
            </div>

            <div class="flex items-center gap-2.5">
                <?php if ($isSuperAdmin && function_exists('oasisIsDebugModeEnabled') && oasisIsDebugModeEnabled($pdo)): ?>
                    <a href="/?tab=sa_debug" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-amber-500/15 border border-amber-400/40 text-amber-700 dark:text-amber-300 text-[11px] font-bold">
                        <span class="w-1.5 h-1.5 rounded-full bg-amber-500 animate-pulse"></span>
                        DEBUG ON
                    </a>
                <?php endif; ?>
                <?php if ($isSuperAdmin && !$isInSuperAdminMode): ?>
                    <a href="/?tab=sa_overview" class="px-3 py-1.5 rounded-lg bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] text-xs font-medium transition">
                        &larr; Super Admin
                    </a>
                <?php elseif (!$isInSuperAdminMode): ?>
                    <a href="/?tab=agents" class="hidden sm:inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] hover:bg-[#F1F3F4] dark:hover:bg-white/5 text-xs font-medium text-[#3C4043] dark:text-slate-200 transition">
                        + Connect phone
                    </a>
                <?php endif; ?>

                <button type="button" onclick="toggleOasisTheme()"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#13161B] hover:bg-[#F1F3F4] dark:hover:bg-white/5 text-xs font-medium text-[#3C4043] dark:text-slate-200 transition">
                    <svg class="w-4 h-4 text-[#F47F16] hidden dark:block" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/></svg>
                    <svg class="w-4 h-4 text-[#5F6368] block dark:hidden" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M21 12.79A9 9 0 1111.21 3 7 7 0 0021 12.79z"/></svg>
                    <span class="hidden sm:inline dark:hidden">Dark</span>
                    <span class="hidden dark:sm:inline">Light</span>
                </button>

                <form method="POST" action="/logout" class="lg:hidden">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <button type="submit" class="px-2.5 py-1.5 rounded-lg text-xs font-medium text-rose-600">Sign out</button>
                </form>
            </div>
        </header>

        <!-- Page Body -->
        <main class="p-4 sm:p-8 pb-24 lg:pb-10 max-w-[1200px] w-full mx-auto space-y-6">
            <?php if ($flashStatus): ?>
                <div class="rounded-xl bg-emerald-500/10 border border-emerald-500/30 px-4 py-3 text-emerald-700 dark:text-emerald-300 text-sm font-medium flex items-center justify-between">
                    <span><?= htmlspecialchars($flashStatus) ?></span>
                </div>
            <?php endif; ?>
            <?php if ($flashError): ?>
                <div class="rounded-xl bg-rose-500/10 border border-rose-500/30 px-4 py-3 text-rose-700 dark:text-rose-300 text-sm font-medium">
                    <?= htmlspecialchars($flashError) ?>
                </div>
            <?php endif; ?>

            <?php if ($isInSuperAdminMode): ?>
                <?php renderOasisSuperAdminSection($engine, $currentUser, $plans, $activeTab); ?>

            <?php elseif ($activeTab === 'summary'): ?>
                <?php
                $drillParams = [
                    'tab' => 'reports',
                    'range' => $activeWindow['range'],
                    'date_from' => $activeWindow['range'] === 'custom' ? $activeWindow['date_from'] : '',
                    'date_to' => $activeWindow['range'] === 'custom' ? $activeWindow['date_to'] : '',
                    'agent_id' => $agentFilterId,
                ];
                $drillUrl = fn (string $f): string => '/?' . oasisBuildQuery(array_merge($drillParams, ['filter' => $f]));
                $dashPresets = [
                    'today' => 'Today',
                    'last_7_days' => '7D',
                    'last_30_days' => '30D',
                    'last_90_days' => '90D',
                    'all' => 'All',
                ];
                ?>

                <!-- 1. Clean Pill-Tile Date & Export Bar (Today | 7D | 30D | 90D | All | Custom) -->
                <div class="space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <?php foreach ($dashPresets as $pKey => $pLabel):
                                $pUrl = '/?' . oasisBuildQuery(['tab' => 'summary', 'range' => $pKey, 'agent_id' => $agentFilterId]);
                                $isCurrent = ($dateScope === $pKey) || ($pKey === 'last_7_days' && $dateScope === 'last_week');
                            ?>
                                <a href="<?= htmlspecialchars($pUrl) ?>"
                                   class="px-4 py-2 rounded-xl text-sm font-medium border transition <?= $isCurrent
                                       ? 'bg-[#5B9A3D] border-[#5B9A3D] text-white shadow-sm'
                                       : 'bg-white dark:bg-[#1B1F27] border-[#E5E7EB] dark:border-[#2D333E] text-[#1F2937] dark:text-slate-200 hover:bg-[#F8F9FA] dark:hover:bg-white/5' ?>">
                                    <?= $pLabel ?>
                                </a>
                            <?php endforeach; ?>

                            <button type="button" onclick="toggleDateCustomPanel('summaryCustomDateForm')"
                                    class="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-medium border transition <?= $dateScope === 'custom'
                                        ? 'bg-[#5B9A3D] border-[#5B9A3D] text-white shadow-sm'
                                        : 'bg-white dark:bg-[#1B1F27] border-[#E5E7EB] dark:border-[#2D333E] text-[#1F2937] dark:text-slate-200 hover:bg-[#F8F9FA] dark:hover:bg-white/5' ?>">
                                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                <span>Custom</span>
                            </button>
                        </div>

                        <div class="flex items-center gap-2">
                            <span class="text-xs text-[#5F6368] dark:text-slate-400 hidden md:inline mr-1"><?= htmlspecialchars($activeWindow['subtitle']) ?></span>
                            <a href="/reports/export-pdf?<?= htmlspecialchars($dashboardExportQuery) ?>" target="_blank"
                               class="px-3.5 py-2 rounded-xl bg-[#1A73E8] hover:bg-blue-700 text-white text-xs font-medium transition">
                                Export PDF
                            </a>
                            <a href="/reports/export-csv?<?= htmlspecialchars($dashboardExportQuery) ?>"
                               class="px-3.5 py-2 rounded-xl border border-[#E5E7EB] dark:border-[#2D333E] bg-white dark:bg-[#1B1F27] hover:bg-[#F8F9FA] dark:hover:bg-white/5 text-xs font-medium text-[#3C4043] dark:text-slate-200 transition">
                                CSV
                            </a>
                        </div>
                    </div>

                    <form id="summaryCustomDateForm" method="GET" action="/"
                          class="<?= ($dateScope === 'custom' || count($agents) > 1 && $agentFilterId) ? 'flex' : 'hidden' ?> flex-wrap items-center gap-2.5 rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-3.5 text-xs">
                        <input type="hidden" name="tab" value="summary">
                        <input type="hidden" name="range" value="custom">
                        <span class="text-[#5F6368] dark:text-slate-400 font-medium">Custom range:</span>
                        <input type="date" name="date_from" value="<?= htmlspecialchars($dateFromValue) ?>"
                               class="rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs">
                        <span class="text-[#5F6368]">to</span>
                        <input type="date" name="date_to" value="<?= htmlspecialchars($dateToValue) ?>"
                               class="rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs">
                        <?php if (count($agents) > 1): ?>
                            <select name="agent_id" class="rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs">
                                <option value="">All phones</option>
                                <?php foreach ($agents as $ag): ?>
                                    <option value="<?= (int) $ag['id'] ?>" <?= $agentFilterId === (int) $ag['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ag['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php endif; ?>
                        <button type="submit" class="px-3.5 py-1.5 rounded-lg bg-[#5B9A3D] hover:bg-emerald-700 text-white text-xs font-medium transition">Apply</button>
                    </form>
                </div>

                <!-- 2. Connected Phones Live Sync Health (Know in 2 Seconds If Phones Are Syncing) -->
                <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-5">
                    <div class="flex items-center justify-between mb-3.5">
                        <div>
                            <h2 class="text-sm font-semibold text-[#202124] dark:text-white">Connected Phones</h2>
                            <p class="text-xs text-[#5F6368] dark:text-slate-400"><?= $pairedDevicesCount ?> of <?= count($phoneSyncCards) ?> phone slot<?= count($phoneSyncCards) === 1 ? '' : 's' ?> actively syncing</p>
                        </div>
                        <a href="/?tab=agents" class="text-xs font-medium text-[#1A73E8] dark:text-[#8AB4F8] hover:underline">Manage phones</a>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                        <?php foreach ($phoneSyncCards as $ps):
                            $dotCls = $ps['sync_state'] === 'live'
                                ? 'bg-emerald-500'
                                : ($ps['sync_state'] === 'idle' ? 'bg-amber-400' : 'bg-slate-300 dark:bg-slate-600');
                            $labelCls = $ps['sync_state'] === 'live'
                                ? 'text-emerald-700 dark:text-emerald-400'
                                : 'text-[#5F6368] dark:text-slate-400';
                            $phoneMins = (int) round($ps['period_talk_seconds'] / 60);
                        ?>
                            <div class="rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-3.5 flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2">
                                        <span class="w-2 h-2 rounded-full shrink-0 <?= $dotCls ?>"></span>
                                        <p class="text-sm font-medium text-[#202124] dark:text-white truncate"><?= htmlspecialchars($ps['name']) ?></p>
                                    </div>
                                    <p class="text-xs mt-1 <?= $labelCls ?>"><?= htmlspecialchars($ps['sync_label']) ?></p>
                                </div>
                                <div class="text-right shrink-0">
                                    <p class="text-sm font-semibold text-[#202124] dark:text-white"><?= $phoneMins ?> min</p>
                                    <p class="text-[11px] text-[#5F6368] dark:text-slate-400"><?= (int) $ps['period_calls'] ?> calls</p>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- 3. Work Done & Minutes Talked (4 Calm Google Headline Metrics) -->
                <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                    <a href="<?= htmlspecialchars($drillUrl('connected')) ?>" class="clean-tile rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] hover:border-[#1A73E8] p-5">
                        <p class="text-xs font-medium text-[#5F6368] dark:text-slate-400">Minutes talked</p>
                        <p class="text-2xl font-semibold text-[#202124] dark:text-white mt-2 tracking-tight"><?= $totalTalkMinutes ?> min</p>
                        <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-1"><?= htmlspecialchars((string) $dashboardMetrics['call_duration']) ?></p>
                    </a>

                    <a href="<?= htmlspecialchars($drillUrl('all')) ?>" class="clean-tile rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] hover:border-[#1A73E8] p-5">
                        <p class="text-xs font-medium text-[#5F6368] dark:text-slate-400">Work done (calls)</p>
                        <p class="text-2xl font-semibold text-[#202124] dark:text-white mt-2 tracking-tight"><?= (int) $dashboardMetrics['total_calls'] ?></p>
                        <p class="text-xs text-emerald-600 dark:text-emerald-400 mt-1"><?= $dashboardMetrics['connect_rate_percent'] ?>% answered</p>
                    </a>

                    <a href="<?= htmlspecialchars($drillUrl('outgoing')) ?>" class="clean-tile rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] hover:border-[#1A73E8] p-5">
                        <p class="text-xs font-medium text-[#5F6368] dark:text-slate-400">In / Out calls</p>
                        <p class="text-2xl font-semibold text-[#202124] dark:text-white mt-2 tracking-tight"><?= (int) $dashboardMetrics['incoming'] ?> / <?= (int) $dashboardMetrics['outgoing'] ?></p>
                        <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-1"><?= (int) $dashboardMetrics['unique_clients'] ?> unique clients</p>
                    </a>

                    <a href="/?tab=missed" class="clean-tile rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] hover:border-rose-400 p-5">
                        <p class="text-xs font-medium text-[#5F6368] dark:text-slate-400">Needs callback</p>
                        <p class="text-2xl font-semibold <?= (int) $dashboardMetrics['never_attended'] > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-[#202124] dark:text-white' ?> mt-2 tracking-tight"><?= (int) $dashboardMetrics['never_attended'] ?></p>
                        <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-1"><?= (int) $dashboardMetrics['not_pickup_by_client'] ?> not picked up</p>
                    </a>
                </div>

                <!-- 3b. Daily, Weekly & Monthly Call Targets Progress (Calls + Talk Duration) -->
                <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-5">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                        <div>
                            <h2 class="text-sm font-semibold text-[#202124] dark:text-white">Daily, Weekly &amp; Monthly Targets</h2>
                            <p class="text-xs text-[#5F6368] dark:text-slate-400">Live progress for number of calls and call duration</p>
                        </div>
                        <div class="flex items-center gap-3">
                            <?php if ($activeRedirectCount > 0): ?>
                                <a href="/?tab=targets" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-emerald-500/15 text-emerald-700 dark:text-emerald-400 text-xs font-medium">
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                                    Auto-redirect active
                                </a>
                            <?php endif; ?>
                            <a href="/?tab=analytics" class="text-xs font-medium text-[#1A73E8] dark:text-[#8AB4F8] hover:underline">Target vs Actual &rarr;</a>
                            <a href="/?tab=targets" class="text-xs font-medium text-[#5F6368] dark:text-slate-300 hover:underline">
                                <?= $targetsSummary['has_any_target'] ? 'Edit' : 'Set targets' ?>
                            </a>
                        </div>
                    </div>

                    <?php if (!$targetsSummary['has_any_target']): ?>
                        <div class="rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-dashed border-[#DADCE0] dark:border-[#2D333E] p-4 flex flex-wrap items-center justify-between gap-3">
                            <p class="text-xs text-[#5F6368] dark:text-slate-400">No daily, weekly, or monthly call targets set yet. Set call count &amp; talk-time goals to track team performance live.</p>
                            <a href="/?tab=targets" class="px-3.5 py-1.5 rounded-lg bg-[#1A73E8] hover:bg-blue-700 text-white text-xs font-medium transition shrink-0">Configure Targets</a>
                        </div>
                    <?php else: ?>
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3.5">
                            <?php
                            $targetBars = [
                                ['label' => 'Today Calls', 'actual' => (int) $targetsSummary['today_calls'], 'target' => (int) $targetsSummary['daily_calls_target'], 'unit' => 'calls', 'pct' => (int) $targetsSummary['daily_calls_pct'], 'color' => 'bg-[#1A73E8]'],
                                ['label' => 'Today Duration', 'actual' => (int) $targetsSummary['today_mins'], 'target' => (int) $targetsSummary['daily_duration_target_mins'], 'unit' => 'min', 'pct' => (int) $targetsSummary['daily_duration_pct'], 'color' => 'bg-emerald-500'],
                                ['label' => 'Week Calls', 'actual' => (int) $targetsSummary['week_calls'], 'target' => (int) $targetsSummary['weekly_calls_target'], 'unit' => 'calls', 'pct' => (int) $targetsSummary['weekly_calls_pct'], 'color' => 'bg-sky-500'],
                                ['label' => 'Week Duration', 'actual' => (int) $targetsSummary['week_mins'], 'target' => (int) $targetsSummary['weekly_duration_target_mins'], 'unit' => 'min', 'pct' => (int) $targetsSummary['weekly_duration_pct'], 'color' => 'bg-teal-500'],
                                ['label' => 'Month Calls', 'actual' => (int) $targetsSummary['month_calls'], 'target' => (int) $targetsSummary['monthly_calls_target'], 'unit' => 'calls', 'pct' => (int) $targetsSummary['monthly_calls_pct'], 'color' => 'bg-[#F47F16]'],
                                ['label' => 'Month Duration', 'actual' => (int) $targetsSummary['month_mins'], 'target' => (int) $targetsSummary['monthly_duration_target_mins'], 'unit' => 'min', 'pct' => (int) $targetsSummary['monthly_duration_pct'], 'color' => 'bg-indigo-500'],
                            ];
                            foreach ($targetBars as $tb):
                                $barColor = $tb['pct'] >= 100 ? 'bg-emerald-500' : $tb['color'];
                            ?>
                                <div class="rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-3.5 space-y-2">
                                    <div class="flex items-center justify-between text-xs">
                                        <span class="font-medium text-[#5F6368] dark:text-slate-400"><?= $tb['label'] ?></span>
                                        <span class="font-semibold <?= $tb['pct'] >= 100 ? 'text-emerald-600 dark:text-emerald-400' : 'text-[#202124] dark:text-white' ?>">
                                            <?= $tb['target'] > 0 ? ($tb['pct'] . '%') : '—' ?>
                                        </span>
                                    </div>
                                    <div class="text-sm font-semibold text-[#202124] dark:text-white">
                                        <?= number_format($tb['actual']) ?>
                                        <span class="text-xs font-normal text-[#5F6368] dark:text-slate-400">
                                            / <?= $tb['target'] > 0 ? number_format($tb['target']) . ' ' . $tb['unit'] : 'Not set' ?>
                                        </span>
                                    </div>
                                    <div class="w-full h-1.5 rounded-full bg-[#F1F3F4] dark:bg-[#2D333E] overflow-hidden">
                                        <div class="h-full rounded-full <?= $barColor ?>" style="width: <?= $tb['target'] > 0 ? $tb['pct'] : 0 ?>%;"></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 4. Clean 10-Item Call Summary Grid (Minimalist Google Styling) -->
                <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-5">
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-sm font-semibold text-[#202124] dark:text-white">Call Summary — <?= htmlspecialchars($activeWindow['label']) ?></h2>
                        <a href="<?= htmlspecialchars($drillUrl('all')) ?>" class="text-xs font-medium text-[#1A73E8] dark:text-[#8AB4F8] hover:underline">Open full report</a>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <a href="<?= htmlspecialchars($drillUrl('all')) ?>" class="clean-tile p-4 rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] hover:border-[#1A73E8]">
                            <div class="text-xl font-semibold text-[#202124] dark:text-white"><?= (int) $dashboardMetrics['total_calls'] ?></div>
                            <div class="text-xs text-[#5F6368] dark:text-slate-400 mt-0.5">Total Calls</div>
                        </a>
                        <a href="<?= htmlspecialchars($drillUrl('connected')) ?>" class="clean-tile p-4 rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] hover:border-[#1A73E8]">
                            <div class="text-xl font-semibold text-[#202124] dark:text-white"><?= htmlspecialchars((string) $dashboardMetrics['call_duration']) ?></div>
                            <div class="text-xs text-[#5F6368] dark:text-slate-400 mt-0.5">Call Duration</div>
                        </a>

                        <a href="<?= htmlspecialchars($drillUrl('incoming')) ?>" class="clean-tile p-4 rounded-xl bg-white dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] hover:border-emerald-500">
                            <div class="text-xl font-semibold text-[#202124] dark:text-white"><?= (int) $dashboardMetrics['incoming'] ?></div>
                            <div class="text-xs font-medium text-emerald-700 dark:text-emerald-400 mt-0.5">&#8601; Incoming</div>
                        </a>
                        <a href="<?= htmlspecialchars($drillUrl('incoming')) ?>" class="clean-tile p-4 rounded-xl bg-white dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] hover:border-emerald-500">
                            <div class="text-xl font-semibold text-[#202124] dark:text-white"><?= htmlspecialchars($dashboardIncomingDur) ?></div>
                            <div class="text-xs font-medium text-emerald-700 dark:text-emerald-400 mt-0.5">&#8601; Incoming Duration</div>
                        </a>

                        <a href="<?= htmlspecialchars($drillUrl('outgoing')) ?>" class="clean-tile p-4 rounded-xl bg-white dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] hover:border-[#F47F16]">
                            <div class="text-xl font-semibold text-[#202124] dark:text-white"><?= (int) $dashboardMetrics['outgoing'] ?></div>
                            <div class="text-xs font-medium text-[#C2410C] dark:text-[#FF9E44] mt-0.5">&#8598; Outgoing</div>
                        </a>
                        <a href="<?= htmlspecialchars($drillUrl('outgoing')) ?>" class="clean-tile p-4 rounded-xl bg-white dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] hover:border-[#F47F16]">
                            <div class="text-xl font-semibold text-[#202124] dark:text-white"><?= htmlspecialchars($dashboardOutgoingDur) ?></div>
                            <div class="text-xs font-medium text-[#C2410C] dark:text-[#FF9E44] mt-0.5">&#8598; Outgoing Duration</div>
                        </a>

                        <a href="<?= htmlspecialchars($drillUrl('missed')) ?>" class="clean-tile p-4 rounded-xl bg-white dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] hover:border-rose-400">
                            <div class="text-xl font-semibold text-[#202124] dark:text-white"><?= (int) $dashboardMetrics['missed'] ?></div>
                            <div class="text-xs font-medium text-rose-600 dark:text-rose-400 mt-0.5">Missed</div>
                        </a>
                        <a href="<?= htmlspecialchars($drillUrl('rejected')) ?>" class="clean-tile p-4 rounded-xl bg-white dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] hover:border-rose-400">
                            <div class="text-xl font-semibold text-[#202124] dark:text-white"><?= (int) $dashboardMetrics['rejected'] ?></div>
                            <div class="text-xs font-medium text-rose-600 dark:text-rose-400 mt-0.5">Rejected</div>
                        </a>

                        <a href="<?= htmlspecialchars($drillUrl('never_attended')) ?>" class="clean-tile p-4 rounded-xl bg-white dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] hover:border-rose-400">
                            <div class="text-xl font-semibold text-[#202124] dark:text-white"><?= (int) $dashboardMetrics['never_attended'] ?></div>
                            <div class="text-xs font-medium text-rose-600 dark:text-rose-400 mt-0.5">Never Attended</div>
                        </a>
                        <a href="<?= htmlspecialchars($drillUrl('not_pickup')) ?>" class="clean-tile p-4 rounded-xl bg-white dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] hover:border-rose-400">
                            <div class="text-xl font-semibold text-[#202124] dark:text-white"><?= (int) $dashboardMetrics['not_pickup_by_client'] ?></div>
                            <div class="text-xs font-medium text-rose-600 dark:text-rose-400 mt-0.5">Not Pickup by Client</div>
                        </a>
                    </div>
                </div>

                <!-- 4b. Analytics Charts (Clean Google Workspace Style) -->
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
                    <div class="lg:col-span-2 rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-5">
                        <div class="flex items-center justify-between mb-4">
                            <div>
                                <h2 class="text-sm font-semibold text-[#202124] dark:text-white">Hourly Call Activity</h2>
                                <p class="text-xs text-[#5F6368] dark:text-slate-400">24-hour distribution for <?= htmlspecialchars($activeWindow['label']) ?></p>
                            </div>
                            <span class="px-2.5 py-1 rounded-full bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] text-xs font-medium">
                                <?= (int) $dashboardMetrics['total_calls'] ?> calls
                            </span>
                        </div>
                        <div class="h-56">
                            <canvas id="clientHourlyCallsChart"></canvas>
                        </div>
                    </div>

                    <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-5 flex flex-col justify-between">
                        <div>
                            <h2 class="text-sm font-semibold text-[#202124] dark:text-white">Call Outcome Mix</h2>
                            <p class="text-xs text-[#5F6368] dark:text-slate-400"><?= htmlspecialchars($activeWindow['label']) ?> breakdown</p>
                        </div>
                        <div class="h-44 my-2 flex items-center justify-center">
                            <canvas id="clientOutcomeMixChart"></canvas>
                        </div>
                        <div class="grid grid-cols-3 gap-2 pt-2 border-t border-[#F1F3F4] dark:border-[#2D333E] text-center text-xs">
                            <div>
                                <p class="font-semibold text-emerald-600 dark:text-emerald-400"><?= (int) $dashboardMetrics['incoming'] ?></p>
                                <p class="text-[11px] text-[#5F6368] dark:text-slate-400">Incoming</p>
                            </div>
                            <div>
                                <p class="font-semibold text-[#F47F16]"><?= (int) $dashboardMetrics['outgoing'] ?></p>
                                <p class="text-[11px] text-[#5F6368] dark:text-slate-400">Outgoing</p>
                            </div>
                            <div>
                                <p class="font-semibold text-rose-600 dark:text-rose-400"><?= (int) $dashboardMetrics['missed'] + (int) $dashboardMetrics['rejected'] ?></p>
                                <p class="text-[11px] text-[#5F6368] dark:text-slate-400">Missed</p>
                            </div>
                        </div>
                    </div>
                </div>

                <script>
                    (function initClientDashboardCharts() {
                        if (typeof Chart === 'undefined') return;
                        const isDark = document.documentElement.classList.contains('dark');
                        const gridColor = isDark ? 'rgba(148,163,184,0.12)' : 'rgba(95,99,104,0.10)';
                        const tickColor = isDark ? '#94A3B8' : '#5F6368';

                        const hourlyEl = document.getElementById('clientHourlyCallsChart');
                        if (hourlyEl) {
                            const buckets = <?= json_encode(array_values($hourlyBuckets)) ?>;
                            const labels = Array.from({ length: 24 }, (_, h) => String(h).padStart(2, '0') + ':00');
                            const peak = Math.max(...buckets, 0);
                            const barColors = buckets.map(v => (v > 0 && v === peak) ? '#F47F16' : '#1A73E8');

                            new Chart(hourlyEl, {
                                type: 'bar',
                                data: {
                                    labels,
                                    datasets: [{
                                        label: 'Calls',
                                        data: buckets,
                                        backgroundColor: barColors,
                                        borderRadius: 5,
                                        maxBarThickness: 22
                                    }]
                                },
                                options: {
                                    responsive: true,
                                    maintainAspectRatio: false,
                                    plugins: {
                                        legend: { display: false },
                                        tooltip: {
                                            backgroundColor: '#202124',
                                            padding: 10,
                                            cornerRadius: 8
                                        }
                                    },
                                    scales: {
                                        x: {
                                            grid: { display: false },
                                            ticks: { color: tickColor, maxRotation: 0, autoSkip: true, maxTicksLimit: 12, font: { size: 11 } }
                                        },
                                        y: {
                                            beginAtZero: true,
                                            grid: { color: gridColor },
                                            ticks: { precision: 0, color: tickColor, font: { size: 11 } }
                                        }
                                    }
                                }
                            });
                        }

                        const mixEl = document.getElementById('clientOutcomeMixChart');
                        if (mixEl) {
                            const inc = <?= (int) $dashboardMetrics['incoming'] ?>;
                            const out = <?= (int) $dashboardMetrics['outgoing'] ?>;
                            const mis = <?= (int) $dashboardMetrics['missed'] + (int) $dashboardMetrics['rejected'] ?>;
                            const hasAny = (inc + out + mis) > 0;

                            new Chart(mixEl, {
                                type: 'doughnut',
                                data: {
                                    labels: ['Incoming', 'Outgoing', 'Missed / Rejected'],
                                    datasets: [{
                                        data: hasAny ? [inc, out, mis] : [1],
                                        backgroundColor: hasAny ? ['#10B981', '#F47F16', '#EF4444'] : ['#E8EAED'],
                                        borderWidth: 0,
                                        hoverOffset: 4
                                    }]
                                },
                                options: {
                                    responsive: true,
                                    maintainAspectRatio: false,
                                    cutout: '68%',
                                    plugins: {
                                        legend: { display: false },
                                        tooltip: {
                                            enabled: hasAny,
                                            backgroundColor: '#202124',
                                            padding: 10,
                                            cornerRadius: 8
                                        }
                                    }
                                }
                            });
                        }
                    })();
                </script>

                <!-- 5. Latest Synced Calls (Simple Clean List) -->
                <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-5">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h2 class="text-sm font-semibold text-[#202124] dark:text-white">Recent Activity</h2>
                            <p class="text-xs text-[#5F6368] dark:text-slate-400">Latest <?= min(10, count($dashboardCalls)) ?> of <?= count($dashboardCalls) ?> calls in <?= htmlspecialchars($activeWindow['label']) ?></p>
                        </div>
                        <a href="<?= htmlspecialchars($drillUrl('all')) ?>" class="text-xs font-medium text-[#1A73E8] dark:text-[#8AB4F8] hover:underline">View all</a>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left border-collapse text-sm">
                            <thead>
                                <tr class="border-b border-[#E8EAED] dark:border-[#2D333E] text-xs text-[#5F6368] dark:text-slate-400">
                                    <th class="py-2.5 px-2 font-medium">Time</th>
                                    <th class="py-2.5 px-2 font-medium">Caller</th>
                                    <th class="py-2.5 px-2 font-medium">Type</th>
                                    <th class="py-2.5 px-2 font-medium">Duration</th>
                                    <th class="py-2.5 px-2 font-medium">Phone</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[#F1F3F4] dark:divide-[#2D333E]">
                                <?php if (empty($dashboardCalls)): ?>
                                    <tr><td colspan="5" class="py-8 text-center text-xs text-[#5F6368]">No calls recorded for <?= htmlspecialchars($activeWindow['label']) ?>.</td></tr>
                                <?php else: ?>
                                    <?php foreach (array_slice($dashboardCalls, 0, 10) as $call):
                                        $cSec = oasisCallTimestampSec($call);
                                    ?>
                                        <tr class="hover:bg-[#F8F9FA] dark:hover:bg-white/[0.02]">
                                            <td class="py-3 px-2 text-xs text-[#5F6368] dark:text-slate-400 whitespace-nowrap"><?= date('d M, H:i', $cSec) ?></td>
                                            <td class="py-3 px-2">
                                                <button type="button"
                                                        onclick="openOasisClientHistory('<?= htmlspecialchars((string) $call['client_phone'], ENT_QUOTES) ?>', '<?= htmlspecialchars((string) ($call['contact_name'] ?: $call['client_phone']), ENT_QUOTES) ?>')"
                                                        class="text-left group">
                                                    <p class="font-medium text-[#202124] dark:text-white group-hover:text-[#1A73E8] dark:group-hover:text-[#8AB4F8] group-hover:underline transition"><?= htmlspecialchars($call['contact_name'] ?: $call['client_phone']) ?></p>
                                                    <?php if (!empty($call['contact_name']) && $call['contact_name'] !== $call['client_phone']): ?>
                                                        <p class="text-xs text-[#5F6368] dark:text-slate-400"><?= htmlspecialchars($call['client_phone']) ?></p>
                                                    <?php endif; ?>
                                                </button>
                                            </td>
                                            <td class="py-3 px-2 text-xs font-medium">
                                                <span class="<?= $call['call_type'] === 'INCOMING' ? 'text-emerald-700 dark:text-emerald-400' : ($call['call_type'] === 'OUTGOING' ? 'text-[#C2410C] dark:text-[#FF9E44]' : 'text-rose-600 dark:text-rose-400') ?>">
                                                    <?= ucfirst(strtolower((string) $call['call_type'])) ?>
                                                </span>
                                            </td>
                                            <td class="py-3 px-2 text-xs font-medium text-[#202124] dark:text-slate-200 whitespace-nowrap"><?= htmlspecialchars(PortalEngine::formatDuration((int) $call['duration_seconds'])) ?></td>
                                            <td class="py-3 px-2 text-xs text-[#5F6368] dark:text-slate-400"><?= htmlspecialchars($call['agent_name'] ?: $call['sim_slot_label']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            <?php elseif ($activeTab === 'reports'): ?>
                <?php
                $reportDatePresets = [
                    'today' => 'Today',
                    'last_7_days' => '7D',
                    'last_30_days' => '30D',
                    'last_90_days' => '90D',
                    'all' => 'All',
                ];
                ?>
                <!-- Full Searchable, Custom-Date Filterable Reports Tab with Top Clients, Sorting & Click-to-History -->
                <div class="space-y-5">
                    <!-- Exact Clean Date Filter Row (Today | 7D | 30D | 90D | All | Custom) -->
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <?php foreach ($reportDatePresets as $rKey => $rLabel):
                                $rUrl = '/?' . oasisBuildQuery([
                                    'tab' => 'reports',
                                    'range' => $rKey,
                                    'filter' => $reportFilter,
                                    'sort' => $reportSort,
                                    'top_by' => $topClientsMode,
                                    'agent_id' => $agentFilterId,
                                    'q' => $searchQuery,
                                ]);
                                $isCurRange = ($dateScope === $rKey) || ($rKey === 'last_7_days' && $dateScope === 'last_week');
                            ?>
                                <a href="<?= htmlspecialchars($rUrl) ?>"
                                   class="px-4 py-2 rounded-xl text-sm font-medium border transition <?= $isCurRange
                                       ? 'bg-[#5B9A3D] border-[#5B9A3D] text-white shadow-sm'
                                       : 'bg-white dark:bg-[#1B1F27] border-[#E5E7EB] dark:border-[#2D333E] text-[#1F2937] dark:text-slate-200 hover:bg-[#F8F9FA] dark:hover:bg-white/5' ?>">
                                    <?= $rLabel ?>
                                </a>
                            <?php endforeach; ?>

                            <button type="button" onclick="toggleDateCustomPanel('reportCustomDateRow')"
                                    class="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-medium border transition <?= $dateScope === 'custom'
                                        ? 'bg-[#5B9A3D] border-[#5B9A3D] text-white shadow-sm'
                                        : 'bg-white dark:bg-[#1B1F27] border-[#E5E7EB] dark:border-[#2D333E] text-[#1F2937] dark:text-slate-200 hover:bg-[#F8F9FA] dark:hover:bg-white/5' ?>">
                                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                <span>Custom</span>
                            </button>
                        </div>

                        <div class="flex items-center gap-2">
                            <a href="/reports/export-pdf?<?= htmlspecialchars($reportExportQuery) ?>" target="_blank"
                               class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-[#1A73E8] hover:bg-blue-700 text-white text-xs font-semibold transition">
                                Export PDF
                            </a>
                            <a href="/reports/export-csv?<?= htmlspecialchars($reportExportQuery) ?>"
                               class="px-3.5 py-2 rounded-xl border border-[#E5E7EB] dark:border-[#2D333E] bg-white dark:bg-[#1B1F27] hover:bg-[#F8F9FA] dark:hover:bg-white/5 text-xs font-semibold text-[#3C4043] dark:text-slate-200 transition">
                                CSV
                            </a>
                        </div>
                    </div>

                    <div class="rounded-2xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-5">
                        <form method="GET" action="/" id="reportsFilterForm" class="space-y-3">
                            <input type="hidden" name="tab" value="reports">
                            <input type="hidden" name="filter" value="<?= htmlspecialchars($reportFilter) ?>">
                            <input type="hidden" name="range" id="reportRangeHidden" value="<?= htmlspecialchars($dateScope) ?>">
                            <input type="hidden" name="top_by" value="<?= htmlspecialchars($topClientsMode) ?>">

                            <div class="flex flex-wrap items-center gap-2.5">
                                <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Search caller, phone, agent, disposition, or note..."
                                       class="flex-1 min-w-[200px] rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2 text-sm">

                                <select name="sort" onchange="this.form.submit()"
                                        class="rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-semibold">
                                    <option value="latest" <?= $reportSort === 'latest' ? 'selected' : '' ?>>Sort: Latest First</option>
                                    <option value="duration_desc" <?= $reportSort === 'duration_desc' ? 'selected' : '' ?>>Sort: Longest Call Duration</option>
                                    <option value="client_calls" <?= $reportSort === 'client_calls' ? 'selected' : '' ?>>Sort: Highest Client Calls</option>
                                    <option value="client_duration" <?= $reportSort === 'client_duration' ? 'selected' : '' ?>>Sort: Highest Client Duration</option>
                                    <option value="duration_asc" <?= $reportSort === 'duration_asc' ? 'selected' : '' ?>>Sort: Shortest Duration</option>
                                </select>

                                <?php if (count($agents) > 1): ?>
                                    <select name="agent_id" onchange="this.form.submit()" class="rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-semibold">
                                        <option value="">All Phones</option>
                                        <?php foreach ($agents as $ag): ?>
                                            <option value="<?= (int) $ag['id'] ?>" <?= $agentFilterId === (int) $ag['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ag['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php endif; ?>

                                <button type="submit" class="px-4 py-2 rounded-xl bg-[#202124] dark:bg-white text-white dark:text-[#202124] text-xs font-semibold transition">Search</button>
                            </div>

                            <!-- Inline Collapsible Custom Date Range Pickers -->
                            <div id="reportCustomDateRow" class="<?= $dateScope === 'custom' ? 'flex' : 'hidden' ?> flex-wrap items-center gap-3 p-3.5 rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E]">
                                <span class="text-xs font-semibold text-[#5F6368] dark:text-slate-300">Custom Range:</span>
                                <div class="flex items-center gap-2">
                                    <label class="text-xs text-[#5F6368]">From</label>
                                    <input type="date" name="date_from" value="<?= htmlspecialchars($dateFromValue) ?>"
                                           onchange="document.getElementById('reportRangeHidden').value='custom'"
                                           class="rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#1B1F27] px-3 py-1.5 text-xs">
                                </div>
                                <div class="flex items-center gap-2">
                                    <label class="text-xs text-[#5F6368]">To</label>
                                    <input type="date" name="date_to" value="<?= htmlspecialchars($dateToValue) ?>"
                                           onchange="document.getElementById('reportRangeHidden').value='custom'"
                                           class="rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#1B1F27] px-3 py-1.5 text-xs">
                                </div>
                                <button type="submit" onclick="document.getElementById('reportRangeHidden').value='custom'"
                                        class="px-3.5 py-1.5 rounded-lg bg-[#5B9A3D] hover:bg-emerald-700 text-white text-xs font-semibold transition">Apply Custom Dates</button>
                            </div>
                        </form>

                        <!-- Live Filtered Report Summary Strip -->
                        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-2.5">
                            <div class="p-3 rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E]">
                                <div class="text-lg font-bold text-[#202124] dark:text-white"><?= (int) $reportMetrics['total_calls'] ?></div>
                                <div class="text-[11px] font-medium text-[#5F6368]">Total • <?= htmlspecialchars((string) $reportMetrics['call_duration']) ?></div>
                            </div>
                            <div class="p-3 rounded-xl bg-emerald-50/75 dark:bg-emerald-500/10 border border-emerald-200/80 dark:border-emerald-500/20">
                                <div class="text-lg font-bold text-[#202124] dark:text-white"><?= (int) $reportMetrics['incoming'] ?></div>
                                <div class="text-[11px] font-semibold text-emerald-700 dark:text-emerald-400">&#8601; Incoming • <?= htmlspecialchars($reportIncomingDur) ?></div>
                            </div>
                            <div class="p-3 rounded-xl bg-orange-50/75 dark:bg-orange-500/10 border border-orange-200/80 dark:border-orange-500/20">
                                <div class="text-lg font-bold text-[#202124] dark:text-white"><?= (int) $reportMetrics['outgoing'] ?></div>
                                <div class="text-[11px] font-semibold text-amber-700 dark:text-[#F47F16]">&#8598; Outgoing • <?= htmlspecialchars($reportOutgoingDur) ?></div>
                            </div>
                            <div class="p-3 rounded-xl bg-rose-50/75 dark:bg-rose-500/10 border border-rose-200/80 dark:border-rose-500/20">
                                <div class="text-lg font-bold text-[#202124] dark:text-white"><?= (int) $reportMetrics['missed'] ?> / <?= (int) $reportMetrics['rejected'] ?></div>
                                <div class="text-[11px] font-semibold text-rose-700 dark:text-rose-400">Missed / Rejected</div>
                            </div>
                            <div class="p-3 rounded-xl bg-rose-50/75 dark:bg-rose-500/10 border border-rose-200/80 dark:border-rose-500/20">
                                <div class="text-lg font-bold text-[#202124] dark:text-white"><?= (int) $reportMetrics['never_attended'] ?> / <?= (int) $reportMetrics['not_pickup_by_client'] ?></div>
                                <div class="text-[11px] font-semibold text-rose-700 dark:text-rose-400">Never Att. / Not Pickup</div>
                            </div>
                        </div>

                        <!-- Inline Top Clients Panel (Highest Calls & Longest Call Duration — Right Inside Call Reports!) -->
                        <?php if (!empty($topClientsData['top'])): ?>
                            <div class="rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] p-4 space-y-3">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <h3 class="text-xs font-semibold text-[#202124] dark:text-white">
                                            Top Clients (<?= (int) $topClientsData['total_unique'] ?> unique in <?= htmlspecialchars($activeWindow['label']) ?>)
                                        </h3>
                                        <p class="text-[11px] text-[#5F6368] dark:text-slate-400">Click any client to inspect their full call history</p>
                                    </div>
                                    <div class="inline-flex items-center gap-1 rounded-lg bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-0.5 text-xs">
                                        <?php
                                        $topCallsUrl = '/?' . oasisBuildQuery([
                                            'tab' => 'reports', 'range' => $dateScope,
                                            'date_from' => $dateScope === 'custom' ? $activeWindow['date_from'] : '',
                                            'date_to' => $dateScope === 'custom' ? $activeWindow['date_to'] : '',
                                            'filter' => $reportFilter, 'sort' => $reportSort,
                                            'top_by' => 'calls', 'agent_id' => $agentFilterId, 'q' => $searchQuery,
                                        ]);
                                        $topDurUrl = '/?' . oasisBuildQuery([
                                            'tab' => 'reports', 'range' => $dateScope,
                                            'date_from' => $dateScope === 'custom' ? $activeWindow['date_from'] : '',
                                            'date_to' => $dateScope === 'custom' ? $activeWindow['date_to'] : '',
                                            'filter' => $reportFilter, 'sort' => $reportSort,
                                            'top_by' => 'duration', 'agent_id' => $agentFilterId, 'q' => $searchQuery,
                                        ]);
                                        ?>
                                        <a href="<?= htmlspecialchars($topCallsUrl) ?>"
                                           class="px-2.5 py-1 rounded-md font-medium transition <?= $topClientsMode === 'calls' ? 'bg-[#5B9A3D] text-white' : 'text-[#5F6368] dark:text-slate-300 hover:bg-[#F1F3F4] dark:hover:bg-white/5' ?>">
                                            Most Calls
                                        </a>
                                        <a href="<?= htmlspecialchars($topDurUrl) ?>"
                                           class="px-2.5 py-1 rounded-md font-medium transition <?= $topClientsMode === 'duration' ? 'bg-[#5B9A3D] text-white' : 'text-[#5F6368] dark:text-slate-300 hover:bg-[#F1F3F4] dark:hover:bg-white/5' ?>">
                                            Longest Duration
                                        </a>
                                    </div>
                                </div>

                                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5">
                                    <?php foreach (array_slice($topClientsData['top'], 0, 6) as $idx => $tc): ?>
                                        <button type="button"
                                                onclick="openOasisClientHistory('<?= htmlspecialchars((string) $tc['client_phone'], ENT_QUOTES) ?>', '<?= htmlspecialchars((string) $tc['contact_name'], ENT_QUOTES) ?>')"
                                                class="text-left rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] hover:border-[#1A73E8] p-3 flex items-center justify-between gap-2 transition">
                                            <div class="min-w-0">
                                                <div class="flex items-center gap-1.5">
                                                    <span class="w-5 h-5 rounded-full bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] text-[10px] font-bold flex items-center justify-center shrink-0"><?= $idx + 1 ?></span>
                                                    <p class="text-xs font-semibold text-[#202124] dark:text-white truncate"><?= htmlspecialchars((string) $tc['contact_name']) ?></p>
                                                </div>
                                                <p class="text-[11px] text-[#5F6368] dark:text-slate-400 truncate mt-0.5"><?= htmlspecialchars((string) $tc['client_phone']) ?></p>
                                            </div>
                                            <div class="text-right shrink-0">
                                                <p class="text-xs font-bold text-[#202124] dark:text-white"><?= (int) $tc['total_calls'] ?> calls</p>
                                                <p class="text-[11px] font-medium text-emerald-600 dark:text-emerald-400"><?= htmlspecialchars(PortalEngine::formatDuration((int) $tc['total_duration_seconds'])) ?></p>
                                            </div>
                                        </button>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex flex-wrap gap-1.5 text-xs">
                                <?php
                                $recordingsCountInWindow = 0;
                                foreach ($allCalls as $rcCheck) {
                                    if (!empty($rcCheck['cloud_recording_url']) && strpos((string) $rcCheck['cloud_recording_url'], '/recordings/') === 0) {
                                        $recordingsCountInWindow++;
                                    }
                                }
                                $reportPills = [
                                    'all' => 'All Calls',
                                    'incoming' => 'Incoming',
                                    'outgoing' => 'Outgoing',
                                    'missed' => 'Missed',
                                    'rejected' => 'Rejected',
                                    'never_attended' => 'Never Attended',
                                    'not_pickup' => 'Not Pickup',
                                    'connected' => 'Connected',
                                    'recordings' => 'Recordings' . ($recordingsCountInWindow > 0 ? ' (' . $recordingsCountInWindow . ')' : ''),
                                ];
                                foreach ($reportPills as $k => $lbl):
                                    $pillQuery = oasisBuildQuery([
                                        'tab' => 'reports',
                                        'range' => $dateScope,
                                        'date_from' => $dateScope === 'custom' ? $activeWindow['date_from'] : '',
                                        'date_to' => $dateScope === 'custom' ? $activeWindow['date_to'] : '',
                                        'filter' => $k,
                                        'sort' => $reportSort,
                                        'top_by' => $topClientsMode,
                                        'agent_id' => $agentFilterId,
                                        'q' => $searchQuery,
                                    ]);
                                ?>
                                    <a href="/?<?= htmlspecialchars($pillQuery) ?>"
                                       class="px-3 py-1.5 rounded-lg font-medium transition <?= $reportFilter === $k
                                           ? 'bg-[#1A73E8] text-white'
                                           : 'bg-[#F8F9FA] dark:bg-[#13161B] text-[#5F6368] dark:text-slate-300 hover:bg-[#F1F3F4] dark:hover:bg-white/10' ?>">
                                        <?= $lbl ?>
                                    </a>
                                <?php endforeach; ?>
                            </div>

                            <div class="text-xs text-[#5F6368] dark:text-slate-400">
                                Period: <strong class="text-[#202124] dark:text-white"><?= htmlspecialchars($activeWindow['label']) ?></strong> (<?= htmlspecialchars($activeWindow['subtitle']) ?>)
                            </div>
                        </div>

                        <?php
                        $displayRows = $showAllReportRows ? $filteredReportRows : array_slice($filteredReportRows, 0, 250);
                        ?>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-sm">
                                <thead>
                                    <tr class="border-b border-[#E8EAED] dark:border-[#2D333E] text-xs uppercase text-[#5F6368] dark:text-slate-400">
                                        <th class="py-3 px-3">Date &amp; Time</th>
                                        <th class="py-3 px-3">Client / Phone</th>
                                        <th class="py-3 px-3">Type</th>
                                        <th class="py-3 px-3">Duration</th>
                                        <th class="py-3 px-3">SIM / Agent</th>
                                        <th class="py-3 px-3">Disposition / Note</th>
                                        <th class="py-3 px-3">Status</th>
                                        <th class="py-3 px-3">Action</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-[#F1F3F4] dark:divide-[#2D333E]">
                                    <?php if (empty($displayRows)): ?>
                                        <tr><td colspan="8" class="py-10 text-center text-slate-400">No calls match your selected date range and filters.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($displayRows as $call):
                                            $cSec = oasisCallTimestampSec($call);
                                            $cKey = trim((string) ($call['normalized_phone'] ?? '')) ?: trim((string) ($call['client_phone'] ?? ''));
                                            $cStat = $topClientsData['map'][$cKey] ?? null;
                                        ?>
                                            <tr class="hover:bg-[#F8F9FA] dark:hover:bg-white/[0.02]">
                                                <td class="py-3 px-3 text-xs whitespace-nowrap">
                                                    <p class="font-semibold text-[#202124] dark:text-white"><?= date('d M Y', $cSec) ?></p>
                                                    <p class="text-[11px] text-[#5F6368]"><?= date('H:i:s', $cSec) ?></p>
                                                </td>
                                                <td class="py-3 px-3">
                                                    <button type="button"
                                                            onclick="openOasisClientHistory('<?= htmlspecialchars((string) $call['client_phone'], ENT_QUOTES) ?>', '<?= htmlspecialchars((string) ($call['contact_name'] ?: $call['client_phone']), ENT_QUOTES) ?>')"
                                                            class="text-left group">
                                                        <p class="font-semibold text-[#202124] dark:text-white group-hover:text-[#1A73E8] dark:group-hover:text-[#8AB4F8] group-hover:underline transition"><?= htmlspecialchars($call['contact_name'] ?: $call['client_phone']) ?></p>
                                                        <p class="text-xs text-[#5F6368] dark:text-slate-400">
                                                            <?= htmlspecialchars($call['client_phone']) ?>
                                                            <?php if ($cStat && $cStat['total_calls'] > 1): ?>
                                                                <span class="ml-1 px-1.5 py-0.5 rounded bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] text-[10px] font-semibold"><?= (int) $cStat['total_calls'] ?> calls</span>
                                                            <?php endif; ?>
                                                        </p>
                                                    </button>
                                                </td>
                                                <td class="py-3 px-3">
                                                    <span class="px-2.5 py-1 rounded-md text-xs font-bold <?= $call['call_type'] === 'INCOMING' ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : ($call['call_type'] === 'OUTGOING' ? 'bg-orange-500/15 text-[#F47F16]' : 'bg-rose-500/15 text-rose-500') ?>">
                                                        <?= htmlspecialchars($call['call_type']) ?>
                                                    </span>
                                                </td>
                                                <td class="py-3 px-3 font-medium whitespace-nowrap"><?= htmlspecialchars(PortalEngine::formatDuration((int) $call['duration_seconds'])) ?></td>
                                                <td class="py-3 px-3 text-xs text-[#5F6368] dark:text-slate-400"><?= htmlspecialchars($call['sim_slot_label']) ?> • <?= htmlspecialchars($call['agent_name'] ?: 'Agent') ?></td>
                                                <td class="py-3 px-3 text-xs">
                                                    <?php if (!empty($call['disposition_tag'])): ?>
                                                        <span class="px-2 py-0.5 rounded bg-sky-500/15 text-[#0288D1] dark:text-[#29B6F6] font-bold"><?= htmlspecialchars($call['disposition_tag']) ?></span>
                                                    <?php endif; ?>
                                                    <?php if (!empty($call['note'])): ?>
                                                        <p class="text-[#5F6368] dark:text-slate-400 mt-0.5"><?= htmlspecialchars($call['note']) ?></p>
                                                    <?php endif; ?>
                                                    <?php if (!empty($call['cloud_recording_url']) && strpos((string) $call['cloud_recording_url'], '/recordings/') === 0): ?>
                                                        <div class="mt-1.5 flex items-center gap-2 flex-wrap">
                                                            <audio controls preload="metadata" src="<?= htmlspecialchars((string) $call['cloud_recording_url']) ?>" class="h-8 max-w-[210px]"></audio>
                                                            <a href="<?= htmlspecialchars((string) $call['cloud_recording_url']) ?>?download=1"
                                                               class="inline-flex items-center px-2 py-1 rounded-md bg-slate-100 dark:bg-slate-800 hover:bg-[#1A73E8] hover:text-white text-[10px] font-semibold text-slate-600 dark:text-slate-300 transition"
                                                               title="Download call recording audio">
                                                                ⬇ Audio
                                                            </a>
                                                        </div>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="py-3 px-3 text-xs font-bold whitespace-nowrap">
                                                    <?= (int) $call['is_resolved'] === 1 ? '<span class="text-emerald-500">Resolved</span>' : '<span class="text-rose-500">Never Attended</span>' ?>
                                                </td>
                                                <td class="py-3 px-3 text-xs">
                                                    <div class="flex items-center gap-1.5">
                                                        <button type="button"
                                                                onclick="openOasisClientHistory('<?= htmlspecialchars((string) $call['client_phone'], ENT_QUOTES) ?>', '<?= htmlspecialchars((string) ($call['contact_name'] ?: $call['client_phone']), ENT_QUOTES) ?>')"
                                                                class="px-2.5 py-1 rounded-lg bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] font-semibold hover:bg-[#1A73E8] hover:text-white transition">
                                                            History
                                                        </button>
                                                        <?php if ((int) $call['is_resolved'] === 0): ?>
                                                            <form method="POST" action="/calls/resolve">
                                                                <input type="hidden" name="normalized_phone" value="<?= htmlspecialchars($call['normalized_phone']) ?>">
                                                                <input type="hidden" name="redirect_tab" value="reports">
                                                                <button type="submit" class="px-2.5 py-1 rounded-lg bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 font-bold hover:bg-emerald-500 hover:text-white transition">Resolve</button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <?php if (count($filteredReportRows) > 0): ?>
                        <div class="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-[#F1F3F4] dark:border-[#2D333E] text-xs text-[#5F6368]">
                            <span>Showing <strong><?= count($displayRows) ?></strong> of <strong><?= count($filteredReportRows) ?></strong> matching calls</span>
                            <?php if (!$showAllReportRows && count($filteredReportRows) > 250):
                                $showAllUrl = '/?' . oasisBuildQuery([
                                    'tab' => 'reports',
                                    'range' => $dateScope,
                                    'date_from' => $dateScope === 'custom' ? $activeWindow['date_from'] : '',
                                    'date_to' => $dateScope === 'custom' ? $activeWindow['date_to'] : '',
                                    'filter' => $reportFilter,
                                    'sort' => $reportSort,
                                    'top_by' => $topClientsMode,
                                    'agent_id' => $agentFilterId,
                                    'q' => $searchQuery,
                                    'limit' => 'all',
                                ]);
                            ?>
                                <a href="<?= htmlspecialchars($showAllUrl) ?>" class="font-semibold text-[#1A73E8] dark:text-[#8AB4F8] hover:underline">Show all <?= count($filteredReportRows) ?> rows &rarr;</a>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

            <?php elseif ($activeTab === 'missed'): ?>
                <!-- Never Attended Recovery Queue -->
                <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                    <div class="flex items-center justify-between mb-5">
                        <div>
                            <h2 class="text-lg font-bold text-[#1A1D21] dark:text-white">Missed &amp; Rejected Call Recovery Queue</h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400">Grouped by caller • Auto-resolves as soon as an agent calls back from the Android app</p>
                        </div>
                        <span class="px-3 py-1 rounded-full bg-rose-500/15 text-rose-500 text-xs font-extrabold"><?= count($neverAttendedGroups) ?> Callers Pending</span>
                    </div>

                    <?php if (empty($neverAttendedGroups)): ?>
                        <div class="py-12 text-center text-emerald-500 font-bold">All missed and rejected calls have been attended!</div>
                    <?php else: ?>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <?php foreach ($neverAttendedGroups as $grp):
                                $waDigits = preg_replace('/\D+/', '', $grp['client_phone']);
                                if (strpos($waDigits, '0') === 0) $waDigits = '254' . substr($waDigits, 1);
                            ?>
                                <div class="p-4 rounded-xl bg-slate-50 dark:bg-[#1A2232] border border-rose-500/20 flex items-center justify-between gap-4">
                                    <div>
                                        <div class="flex items-center gap-2">
                                            <button type="button"
                                                    onclick="openOasisClientHistory('<?= htmlspecialchars((string) $grp['client_phone'], ENT_QUOTES) ?>', '<?= htmlspecialchars((string) ($grp['contact_name'] ?: $grp['client_phone']), ENT_QUOTES) ?>')"
                                                    class="font-bold text-[#1A1D21] dark:text-white hover:text-[#1A73E8] hover:underline text-left">
                                                <?= htmlspecialchars($grp['contact_name'] ?: $grp['client_phone']) ?>
                                            </button>
                                            <span class="px-2 py-0.5 rounded-full bg-rose-500 text-white text-[10px] font-bold"><?= $grp['count'] ?> missed</span>
                                        </div>
                                        <p class="text-xs text-slate-500 mt-0.5"><?= htmlspecialchars($grp['client_phone']) ?> • <?= htmlspecialchars($grp['sim_slot_label']) ?> • <?= htmlspecialchars($grp['agent_name'] ?: 'Agent') ?></p>
                                        <?php if (!empty($grp['note'])): ?>
                                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">Note: <?= htmlspecialchars($grp['note']) ?></p>
                                        <?php endif; ?>
                                    </div>
                                    <div class="flex items-center gap-2 shrink-0">
                                        <a href="https://wa.me/<?= htmlspecialchars($waDigits) ?>" target="_blank" class="px-3 py-1.5 rounded-lg bg-emerald-500 hover:bg-emerald-600 text-white text-xs font-bold">WhatsApp</a>
                                        <form method="POST" action="/calls/resolve">
                                            <input type="hidden" name="normalized_phone" value="<?= htmlspecialchars($grp['normalized_phone']) ?>">
                                            <input type="hidden" name="redirect_tab" value="missed">
                                            <button type="submit" class="px-3 py-1.5 rounded-lg bg-slate-200 dark:bg-slate-700 hover:bg-[#29B6F6] hover:text-white text-xs font-bold transition">Resolve</button>
                                        </form>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

            <?php elseif ($activeTab === 'leads'): ?>
                <!-- Leads & Auto-Dialer CRM -->
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    <div class="space-y-6">
                        <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                            <h3 class="text-base font-bold mb-1">Add Lead to Auto-Dialer</h3>
                            <p class="text-xs text-slate-500 mb-4">Synced automatically to paired Android phones via <code>GET /api/v1/leads/assigned</code></p>
                            <form method="POST" action="/leads" class="space-y-3">
                                <input type="text" name="name" required placeholder="Client / Lead Name" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                                <input type="text" name="phone_number" required placeholder="Phone Number (e.g. +254 712 345 678)" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                                <input type="text" name="assigned_campaign" placeholder="Campaign Name" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                                <select name="agent_id" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                                    <option value="">Assign to All Agents</option>
                                    <?php foreach ($agents as $ag): ?>
                                        <option value="<?= (int) $ag['id'] ?>"><?= htmlspecialchars($ag['name']) ?> (<?= htmlspecialchars($ag['pairing_code']) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                                <textarea name="notes" rows="2" placeholder="Notes / call script" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm"></textarea>
                                <button type="submit" class="w-full rounded-xl bg-[#29B6F6] hover:bg-[#0288D1] py-2.5 text-sm font-bold text-white transition">Add &amp; Push Lead</button>
                            </form>
                        </div>

                        <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                            <h3 class="text-base font-bold mb-1">Bulk Upload CSV</h3>
                            <p class="text-xs text-slate-500 mb-3">Format: <code>Name, Phone, Campaign, Notes</code></p>
                            <form method="POST" action="/leads/import-csv" enctype="multipart/form-data" class="space-y-3">
                                <input type="file" name="csv_file" accept=".csv,.txt" required class="w-full text-xs">
                                <select name="agent_id" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                                    <option value="">Assign to All Agents</option>
                                    <?php foreach ($agents as $ag): ?>
                                        <option value="<?= (int) $ag['id'] ?>"><?= htmlspecialchars($ag['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="w-full rounded-xl bg-[#F47F16] hover:bg-orange-600 py-2.5 text-sm font-bold text-white transition">Import CSV Leads</button>
                            </form>
                        </div>
                    </div>

                    <div class="lg:col-span-2 rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                        <h3 class="text-base font-bold mb-4">Active Leads Pipeline (<?= count($leads) ?>)</h3>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-sm">
                                <thead>
                                    <tr class="border-b border-slate-200 dark:border-slate-800 text-xs uppercase text-slate-400">
                                        <th class="py-3 px-2">Lead</th>
                                        <th class="py-3 px-2">Campaign</th>
                                        <th class="py-3 px-2">Agent</th>
                                        <th class="py-3 px-2">Stage</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                    <?php foreach ($leads as $lead):
                                        $nfRaw = (int) ($lead['next_followup_at'] ?? 0);
                                        $nfSec = $nfRaw > 9999999999 ? (int) floor($nfRaw / 1000) : $nfRaw;
                                        $cooldownLeftSec = $nfSec > time() ? ($nfSec - time()) : 0;
                                    ?>
                                        <tr>
                                            <td class="py-3 px-2">
                                                <button type="button"
                                                        onclick="openOasisClientHistory(<?= htmlspecialchars(json_encode((string) $lead['phone_number']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode((string) $lead['name']), ENT_QUOTES) ?>)"
                                                        class="text-left group">
                                                    <p class="font-bold text-[#1A1D21] dark:text-white group-hover:text-[#1A73E8] transition"><?= htmlspecialchars($lead['name']) ?></p>
                                                    <p class="text-xs text-[#1A73E8] dark:text-[#8AB4F8] group-hover:underline"><?= htmlspecialchars($lead['phone_number']) ?></p>
                                                </button>
                                                <?php if ($cooldownLeftSec > 0):
                                                    $cdH = (int) floor($cooldownLeftSec / 3600);
                                                    $cdM = (int) floor(($cooldownLeftSec % 3600) / 60);
                                                ?>
                                                    <span class="inline-block mt-1 px-2 py-0.5 rounded-full bg-amber-500/15 text-amber-700 dark:text-amber-300 text-[10px] font-bold">
                                                        Cooldown: retry in <?= $cdH > 0 ? ($cdH . 'h ' . $cdM . 'm') : ($cdM . 'm') ?>
                                                    </span>
                                                <?php elseif ($nfSec > 0): ?>
                                                    <span class="inline-block mt-1 px-2 py-0.5 rounded-full bg-emerald-500/15 text-emerald-700 dark:text-emerald-400 text-[10px] font-bold">
                                                        Ready for Follow-Up
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="py-3 px-2 text-xs text-slate-500"><?= htmlspecialchars($lead['assigned_campaign'] ?: 'General') ?></td>
                                            <td class="py-3 px-2 text-xs text-slate-500"><?= htmlspecialchars($lead['agent_name'] ?: 'All Agents') ?></td>
                                            <td class="py-3 px-2">
                                                <form method="POST" action="/leads/stage" class="flex items-center gap-1.5">
                                                    <input type="hidden" name="lead_id" value="<?= (int) $lead['id'] ?>">
                                                    <select name="stage" onchange="this.form.submit()" class="rounded-lg border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-2 py-1 text-xs font-bold">
                                                        <?php foreach (['NEW', 'CONTACTED', 'FOLLOW_UP', 'CONVERTED', 'LOST'] as $st): ?>
                                                            <option value="<?= $st ?>" <?= $lead['stage'] === $st ? 'selected' : '' ?>><?= $st ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <?php
                if (function_exists('renderOasisBulkSmsSection')) {
                    renderOasisBulkSmsSection($pdo, $tenant, $csrfToken);
                }
                ?>

            <?php elseif ($activeTab === 'agents'): ?>
                <!-- Multi-Phone Connection & Agents / SIM Devices -->
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                        <div class="flex items-center justify-between mb-1">
                            <h3 class="text-base font-bold">Connect Another Phone</h3>
                            <span class="px-2.5 py-0.5 rounded-full bg-sky-500/15 text-[#0288D1] dark:text-[#29B6F6] text-xs font-extrabold">
                                <?= count($agents) ?> / <?= (int) $activePlan['max_agents'] ?>
                            </span>
                        </div>
                        <p class="text-xs text-slate-500 mb-4">Connect multiple Android phones under <strong><?= htmlspecialchars($tenant['name']) ?></strong>. Each phone gets its own agent profile &amp; 6-digit pairing code.</p>

                        <form method="POST" action="/agents" class="space-y-3.5">
                            <input type="text" name="name" required placeholder="Phone / Agent Label (e.g. Reception Phone, Sales 2)" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2.5 text-sm">
                            <input type="text" name="phone_number" placeholder="Work SIM Number (Optional)" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2.5 text-sm">
                            <select name="tracked_sim_slot" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2.5 text-sm">
                                <option value="BOTH">Track Both SIMs</option>
                                <option value="SIM_1">Track SIM 1 Only</option>
                                <option value="SIM_2">Track SIM 2 Only</option>
                            </select>
                            <button type="submit" class="w-full rounded-xl bg-[#F47F16] hover:bg-orange-600 py-2.5 text-sm font-bold text-white shadow-sm transition">+ Add Phone &amp; Generate Code</button>
                        </form>

                        <div class="mt-5 p-4 rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] text-xs space-y-3">
                            <div class="flex items-center justify-between gap-2">
                                <div>
                                    <p class="font-semibold text-[#202124] dark:text-white">Scan QR or Enter Code</p>
                                    <p class="text-[11px] text-[#5F6368] dark:text-slate-400">Quick pair code: <span class="font-mono font-bold text-[#F47F16]"><?= htmlspecialchars($primaryPairingCode) ?></span></p>
                                </div>
                                <button type="button"
                                        onclick="openOasisPairingQr('<?= htmlspecialchars($primaryPairingCode, ENT_QUOTES) ?>', 'Quick Pair')"
                                        class="px-2.5 py-1.5 rounded-lg bg-[#1A73E8] hover:bg-blue-700 text-white text-[11px] font-medium transition shrink-0">
                                    Enlarge QR
                                </button>
                            </div>
                            <div class="flex items-center gap-3.5">
                                <div id="inlinePrimaryQrBox"
                                     data-code="<?= htmlspecialchars($primaryPairingCode) ?>"
                                     onclick="openOasisPairingQr('<?= htmlspecialchars($primaryPairingCode, ENT_QUOTES) ?>', 'Quick Pair')"
                                     class="bg-white p-2 rounded-lg border border-[#E8EAED] shrink-0 cursor-pointer hover:border-[#1A73E8] transition"
                                     title="Click to enlarge QR code"></div>
                                <div class="space-y-1.5 text-[11px] text-[#5F6368] dark:text-slate-400 leading-relaxed">
                                    <p>Open <strong>Oasis Calls</strong> on Android &rarr; <strong>Settings</strong> &rarr; tap <strong>Scan QR / Barcode</strong> (or type the 6-digit code).</p>
                                    <p>Scanning automatically sets the Server URL and starts syncing immediately.</p>
                                </div>
                            </div>
                            <p class="text-[11px] text-[#5F6368] dark:text-slate-400 pt-1 border-t border-[#E8EAED] dark:border-[#2D333E]">Server URL: <code class="font-mono break-all"><?= htmlspecialchars($portalBaseUrl) ?>/</code></p>
                        </div>
                    </div>

                    <div class="lg:col-span-2 rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                        <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                            <div>
                                <h3 class="text-base font-bold">Connected Phones &amp; SIM Devices</h3>
                                <p class="text-xs text-slate-500"><?= $pairedDevicesCount ?> paired phone(s) actively syncing to this account</p>
                            </div>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-sm">
                                <thead>
                                    <tr class="border-b border-slate-200 dark:border-slate-800 text-xs uppercase text-slate-400">
                                        <th class="py-3 px-2">Phone / Agent</th>
                                        <th class="py-3 px-2">Pairing Code</th>
                                        <th class="py-3 px-2">Android Device</th>
                                        <th class="py-3 px-2">SIM Policy</th>
                                        <th class="py-3 px-2">Calls</th>
                                        <th class="py-3 px-2">Last Sync</th>
                                        <th class="py-3 px-2">Manage</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                    <?php foreach ($agents as $ag): ?>
                                        <tr>
                                            <td class="py-3 px-2">
                                                <div class="flex items-center gap-1.5">
                                                    <p class="font-bold text-[#1A1D21] dark:text-white"><?= htmlspecialchars($ag['name']) ?></p>
                                                    <button type="button"
                                                            onclick="openOasisRenameDevice(<?= (int) $ag['id'] ?>, <?= htmlspecialchars(json_encode((string) $ag['name']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode((string) ($ag['phone_number'] ?? '')), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode((string) ($ag['tracked_sim_slot'] ?: 'BOTH')), ENT_QUOTES) ?>)"
                                                            class="p-1 rounded-md text-slate-400 hover:text-[#1A73E8] hover:bg-[#E8F0FE] dark:hover:bg-[#1A73E8]/20 transition"
                                                            title="Rename device">
                                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 113 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                                                    </button>
                                                </div>
                                                <p class="text-xs text-slate-500"><?= htmlspecialchars($ag['phone_number'] ?: '—') ?></p>
                                            </td>
                                            <td class="py-3 px-2">
                                                <div class="inline-flex items-center gap-1.5">
                                                    <span class="px-2.5 py-1 rounded-lg bg-orange-500/15 border border-orange-500/30 font-mono font-bold text-[#F47F16] tracking-widest text-xs"><?= htmlspecialchars($ag['pairing_code']) ?></span>
                                                    <button type="button"
                                                            onclick="openOasisPairingQr('<?= htmlspecialchars($ag['pairing_code'], ENT_QUOTES) ?>', '<?= htmlspecialchars($ag['name'], ENT_QUOTES) ?>')"
                                                            class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] hover:bg-[#1A73E8] hover:text-white text-xs font-medium transition"
                                                            title="Show pairing QR code for <?= htmlspecialchars($ag['name']) ?>">
                                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM20 14v3h-3M14 20h6"/></svg>
                                                        QR
                                                    </button>
                                                </div>
                                            </td>
                                            <td class="py-3 px-2 text-xs">
                                                <?php if (!empty($ag['device_uuid'])): ?>
                                                    <p class="font-bold text-emerald-500"><?= htmlspecialchars($ag['device_model'] ?: 'Android Phone') ?></p>
                                                    <p class="font-mono text-slate-400"><?= htmlspecialchars(substr($ag['device_uuid'], 0, 14)) ?>…</p>
                                                <?php else: ?>
                                                    <span class="px-2 py-0.5 rounded bg-amber-500/15 text-amber-600 dark:text-amber-400 font-semibold">Waiting to Pair</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="py-3 px-2 text-xs font-semibold"><?= htmlspecialchars($ag['tracked_sim_slot']) ?></td>
                                            <td class="py-3 px-2 font-extrabold text-[#29B6F6]"><?= (int) $ag['total_calls_count'] ?></td>
                                            <td class="py-3 px-2 text-xs text-slate-500 whitespace-nowrap"><?= htmlspecialchars($ag['last_sync_at'] ?: 'Never') ?></td>
                                            <td class="py-3 px-2 text-xs">
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <button type="button"
                                                            onclick="openOasisRenameDevice(<?= (int) $ag['id'] ?>, <?= htmlspecialchars(json_encode((string) $ag['name']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode((string) ($ag['phone_number'] ?? '')), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode((string) ($ag['tracked_sim_slot'] ?: 'BOTH')), ENT_QUOTES) ?>)"
                                                            class="px-2 py-1 rounded-lg bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] hover:bg-[#1A73E8] hover:text-white font-bold transition">
                                                        Rename
                                                    </button>
                                                    <?php if (!empty($ag['device_uuid'])): ?>
                                                        <form method="POST" action="/agents/unpair">
                                                            <input type="hidden" name="agent_id" value="<?= (int) $ag['id'] ?>">
                                                            <button type="submit" class="px-2 py-1 rounded-lg bg-amber-500/15 text-amber-600 dark:text-amber-400 hover:bg-amber-500 hover:text-white font-bold transition">Unpair</button>
                                                        </form>
                                                    <?php endif; ?>
                                                    <?php if (count($agents) > 1): ?>
                                                        <form method="POST" action="/agents/delete">
                                                            <input type="hidden" name="agent_id" value="<?= (int) $ag['id'] ?>">
                                                            <button type="submit" class="px-2 py-1 rounded-lg bg-rose-500/15 text-rose-500 hover:bg-rose-500 hover:text-white font-bold transition">Remove</button>
                                                        </form>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

            <?php elseif ($activeTab === 'analytics'): ?>
                <?php renderOasisAnalyticsTab($pdo, $tenant, $agents, $allCalls, trim((string) ($_GET['month'] ?? date('Y-m'))), $agentFilterId); ?>

            <?php elseif ($activeTab === 'targets'): ?>
                <?php renderOasisTargetsAndRedirectTab($pdo, $tenant, $agents, $targetsSummary, $csrfToken); ?>

            <?php elseif ($activeTab === 'api'): ?>
                <!-- External Main Operational System Integration API & Webhooks -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <!-- API Keys Management -->
                    <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6 space-y-4">
                        <div>
                            <h2 class="text-base font-bold text-[#1A1D21] dark:text-white">Operational System API Keys</h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400">Authenticate your ERP, CRM, Billing, or BI system using the <code>X-API-Key</code> header.</p>
                        </div>

                        <form method="POST" action="/api-keys/create" class="flex gap-2">
                            <input type="text" name="label" required placeholder="System label (e.g. Main ERP Sync)" class="flex-1 rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                            <button type="submit" class="px-4 py-2 rounded-xl bg-[#29B6F6] hover:bg-[#0288D1] text-white text-sm font-bold shrink-0">Generate Key</button>
                        </form>

                        <div class="space-y-2.5">
                            <?php foreach ($apiKeys as $k): ?>
                                <div class="p-3.5 rounded-xl bg-slate-50 dark:bg-[#1A2232] border border-slate-200/70 dark:border-slate-700/70 flex items-center justify-between gap-3">
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-2">
                                            <p class="text-sm font-bold truncate"><?= htmlspecialchars($k['label']) ?></p>
                                            <span class="px-2 py-0.5 rounded text-[10px] font-bold <?= (int) $k['is_active'] === 1 ? 'bg-emerald-500/15 text-emerald-500' : 'bg-rose-500/15 text-rose-500' ?>">
                                                <?= (int) $k['is_active'] === 1 ? 'ACTIVE' : 'REVOKED' ?>
                                            </span>
                                        </div>
                                        <p class="font-mono text-xs text-[#0288D1] dark:text-[#29B6F6] mt-1 break-all"><?= htmlspecialchars($k['plain_preview']) ?></p>
                                        <p class="text-[11px] text-slate-400 mt-0.5">Last used: <?= htmlspecialchars($k['last_used_at'] ?: 'Never') ?></p>
                                    </div>
                                    <?php if ((int) $k['is_active'] === 1): ?>
                                        <form method="POST" action="/api-keys/revoke">
                                            <input type="hidden" name="key_id" value="<?= (int) $k['id'] ?>">
                                            <button type="submit" class="px-2.5 py-1 rounded-lg bg-rose-500/15 text-rose-500 text-xs font-bold hover:bg-rose-500 hover:text-white transition">Revoke</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Outbound Real-Time Webhooks -->
                    <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6 space-y-4">
                        <div class="flex items-center justify-between">
                            <div>
                                <h2 class="text-base font-bold text-[#1A1D21] dark:text-white">Real-Time Outbound Webhooks</h2>
                                <p class="text-xs text-slate-500 dark:text-slate-400">Push JSON events automatically to your main operational system on every call sync.</p>
                            </div>
                            <form method="POST" action="/webhooks/test">
                                <button type="submit" class="px-3 py-1.5 rounded-lg bg-[#F47F16]/15 text-[#F47F16] hover:bg-[#F47F16] hover:text-white text-xs font-bold transition">Test Push</button>
                            </form>
                        </div>

                        <form method="POST" action="/webhooks/create" class="space-y-2.5">
                            <input type="text" name="name" required placeholder="Webhook Name (e.g. ERP Call Receiver)" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                            <input type="url" name="target_url" required placeholder="https://erp.yourcompany.com/api/webhooks/oasis-calls" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                            <input type="text" name="events" value="call.synced,call.missed,lead.updated" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-xs font-mono">
                            <button type="submit" class="w-full rounded-xl bg-[#F47F16] hover:bg-orange-600 py-2 text-sm font-bold text-white transition">Add Webhook Endpoint</button>
                        </form>

                        <div class="space-y-2">
                            <?php if (empty($webhooks)): ?>
                                <p class="text-xs text-slate-400 py-2">No outbound webhooks configured yet.</p>
                            <?php else: ?>
                                <?php foreach ($webhooks as $wh): ?>
                                    <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232] border border-slate-200/70 dark:border-slate-700/70 flex items-center justify-between gap-2 text-xs">
                                        <div class="min-w-0">
                                            <p class="font-bold"><?= htmlspecialchars($wh['name']) ?></p>
                                            <p class="font-mono text-[#29B6F6] truncate"><?= htmlspecialchars($wh['target_url']) ?></p>
                                            <p class="text-slate-400">Events: <?= htmlspecialchars($wh['events']) ?> • Last HTTP: <?= htmlspecialchars((string) ($wh['last_status_code'] ?? '—')) ?></p>
                                        </div>
                                        <form method="POST" action="/webhooks/delete">
                                            <input type="hidden" name="webhook_id" value="<?= (int) $wh['id'] ?>">
                                            <button type="submit" class="px-2 py-1 rounded bg-rose-500/15 text-rose-500 font-bold">Delete</button>
                                        </form>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Interactive REST API Reference -->
                <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6 space-y-5">
                    <div>
                        <h3 class="text-base font-bold text-[#1A1D21] dark:text-white">Operational System REST API Endpoints</h3>
                        <p class="text-xs text-slate-500 dark:text-slate-400">Base URL: <code class="font-mono text-[#0288D1] dark:text-[#29B6F6] font-bold"><?= htmlspecialchars($portalBaseUrl) ?></code> • Header: <code>X-API-Key: <?= htmlspecialchars($activeApiKeyPreview) ?></code></p>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                        <div class="p-4 rounded-xl bg-slate-900 text-slate-100 space-y-2">
                            <div class="flex items-center justify-between">
                                <span class="px-2 py-0.5 rounded bg-emerald-500/20 text-emerald-400 font-mono font-bold">GET /api/v1/external/calls</span>
                                <span class="text-[11px] text-slate-400 font-medium">Header auth only</span>
                            </div>
                            <p class="text-slate-400">Pull synced calls with filters (<code>call_type</code>, <code>phone</code>, <code>from</code>, <code>to</code>, <code>unresolved_only</code>, <code>limit</code>).</p>
                            <pre class="bg-slate-950 p-3 rounded-lg overflow-x-auto text-[11px] text-sky-300">curl -H "X-API-Key: <?= htmlspecialchars($activeApiKeyPreview) ?>" \
  "<?= htmlspecialchars($portalBaseUrl) ?>/api/v1/external/calls?limit=50"</pre>
                        </div>

                        <div class="p-4 rounded-xl bg-slate-900 text-slate-100 space-y-2">
                            <div class="flex items-center justify-between">
                                <span class="px-2 py-0.5 rounded bg-emerald-500/20 text-emerald-400 font-mono font-bold">GET /api/v1/external/reports/summary</span>
                                <span class="text-[11px] text-slate-400 font-medium">Header auth only</span>
                            </div>
                            <p class="text-slate-400">Returns all 13 KPI metrics for <code>today</code>, <code>yesterday</code>, <code>last_week</code>, and <code>all_time</code>.</p>
                            <pre class="bg-slate-950 p-3 rounded-lg overflow-x-auto text-[11px] text-sky-300">curl -H "X-API-Key: <?= htmlspecialchars($activeApiKeyPreview) ?>" \
  "<?= htmlspecialchars($portalBaseUrl) ?>/api/v1/external/reports/summary"</pre>
                        </div>

                        <div class="p-4 rounded-xl bg-slate-900 text-slate-100 space-y-2">
                            <div class="flex items-center justify-between">
                                <span class="px-2 py-0.5 rounded bg-orange-500/20 text-[#F47F16] font-mono font-bold">POST /api/v1/external/leads</span>
                                <span class="text-slate-400">Push ERP Leads &rarr; Auto-Dialer</span>
                            </div>
                            <p class="text-slate-400">Push customer records from your main operational system directly into the Android Auto-Dialer queue.</p>
                            <pre class="bg-slate-950 p-3 rounded-lg overflow-x-auto text-[11px] text-amber-300">curl -X POST -H "X-API-Key: <?= htmlspecialchars($activeApiKeyPreview) ?>" \
  -H "Content-Type: application/json" \
  -d '{"name":"John Kamau","phone_number":"+254712000111","external_ref":"ERP-904"}' \
  "<?= htmlspecialchars($portalBaseUrl) ?>/api/v1/external/leads"</pre>
                        </div>

                        <div class="p-4 rounded-xl bg-slate-900 text-slate-100 space-y-2">
                            <div class="flex items-center justify-between">
                                <span class="px-2 py-0.5 rounded bg-emerald-500/20 text-emerald-400 font-mono font-bold">GET /api/v1/external/agents</span>
                                <a href="/api/v1/external/agents?api_key=<?= urlencode($activeApiKeyPreview) ?>" target="_blank" class="text-[#29B6F6] hover:underline font-semibold">Try Live JSON &nearr;</a>
                            </div>
                            <p class="text-slate-400">List all field agents, device sync status, total call counts, and talk duration for HR/payroll BI.</p>
                            <pre class="bg-slate-950 p-3 rounded-lg overflow-x-auto text-[11px] text-sky-300">curl -H "X-API-Key: <?= htmlspecialchars($activeApiKeyPreview) ?>" \
  "<?= htmlspecialchars($portalBaseUrl) ?>/api/v1/external/export/csv" -o calls.csv</pre>
                        </div>
                    </div>
                </div>

            <?php elseif ($activeTab === 'billing'): ?>
                <!-- SaaS Subscription Plans & Usage -->
                <div class="space-y-6">
                    <!-- Current Subscription Banner + Billing Cycle Toggle -->
                    <div class="rounded-2xl bg-gradient-to-r from-[#1A1D21] via-[#1E293B] to-[#0C364D] p-6 text-white flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <span class="px-2.5 py-1 rounded-full bg-[#F47F16]/20 text-[#F47F16] text-xs font-bold uppercase">Active Subscription</span>
                            <h2 class="text-2xl font-extrabold mt-2"><?= htmlspecialchars($activePlan['name']) ?> Plan <span class="text-sm font-normal text-slate-300">(<?= ucfirst($activeBillingCycle) ?>)</span></h2>
                            <p class="text-xs text-slate-300 mt-1">Devices Used: <strong><?= count($agents) ?> / <?= $activePlan['max_agents'] ?></strong> • Active API Keys: <strong><?= count(array_filter($apiKeys, fn($k) => (int)$k['is_active'] === 1)) ?> / <?= $activePlan['max_api_keys'] ?></strong> • Retention: <strong><?= $activePlan['retention_days'] ?> days</strong></p>
                        </div>

                        <div class="flex items-center gap-2 bg-white/10 p-1.5 rounded-xl text-xs font-bold">
                            <button type="button" onclick="setBillingCycle('monthly')" id="btnMonthly" class="px-3.5 py-1.5 rounded-lg bg-[#29B6F6] text-white">Monthly</button>
                            <button type="button" onclick="setBillingCycle('annual')" id="btnAnnual" class="px-3.5 py-1.5 rounded-lg text-slate-200">Annual (Save 20%)</button>
                        </div>
                    </div>

                    <!-- 3 Pricing Tiers -->
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                        <?php foreach ($plans as $plan):
                            $isCurrent = $plan['code'] === $activePlanCode;
                            $isPopular = $plan['code'] === 'growth';
                        ?>
                            <div class="rounded-2xl bg-white dark:bg-[#111827] border <?= $isPopular ? 'border-2 border-[#29B6F6] shadow-lg shadow-sky-500/10' : 'border-slate-200 dark:border-slate-800' ?> p-6 flex flex-col justify-between">
                                <div>
                                    <div class="flex items-center justify-between mb-3">
                                        <h3 class="text-lg font-extrabold text-[#1A1D21] dark:text-white"><?= htmlspecialchars($plan['name']) ?></h3>
                                        <span class="px-2.5 py-1 rounded-full text-[11px] font-bold <?= $isPopular ? 'bg-[#F47F16]/15 text-[#F47F16]' : 'bg-slate-100 dark:bg-slate-800 text-slate-500 dark:text-slate-300' ?>">
                                            <?= htmlspecialchars($plan['badge']) ?>
                                        </span>
                                    </div>
                                    <p class="text-xs text-slate-500 dark:text-slate-400 mb-5"><?= htmlspecialchars($plan['tagline']) ?></p>

                                    <div class="mb-5">
                                        <div class="price-monthly">
                                            <span class="text-3xl font-extrabold text-[#1A1D21] dark:text-white"><?= htmlspecialchars(PortalEngine::formatPrice($plan, $currency, 'monthly')) ?></span>
                                            <span class="text-xs text-slate-500">/ month</span>
                                        </div>
                                        <div class="price-annual hidden">
                                            <span class="text-3xl font-extrabold text-[#1A1D21] dark:text-white"><?= htmlspecialchars(PortalEngine::formatPrice($plan, $currency, 'annual')) ?></span>
                                            <span class="text-xs text-slate-500">/ month (billed annually)</span>
                                        </div>
                                    </div>

                                    <ul class="space-y-2.5 text-xs text-slate-600 dark:text-slate-300 mb-6">
                                        <?php foreach ($plan['features'] as $feat): ?>
                                            <li class="flex items-start gap-2">
                                                <span class="text-emerald-500 font-bold">✓</span>
                                                <span><?= htmlspecialchars($feat) ?></span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>

                                <form method="POST" action="/billing/select-plan">
                                    <input type="hidden" name="plan_code" value="<?= htmlspecialchars($plan['code']) ?>">
                                    <input type="hidden" name="billing_cycle" class="cycle-input" value="monthly">
                                    <button type="submit" <?= $isCurrent ? 'disabled' : '' ?>
                                            class="w-full py-2.5 rounded-xl text-sm font-bold transition <?= $isCurrent
                                                ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 cursor-default'
                                                : ($isPopular ? 'bg-[#29B6F6] hover:bg-[#0288D1] text-white' : 'bg-[#1A1D21] dark:bg-slate-800 hover:bg-[#F47F16] text-white') ?>">
                                        <?= $isCurrent ? 'Current Active Plan' : ('Switch to ' . $plan['name']) ?>
                                    </button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <!-- Invoice History -->
                    <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                        <h3 class="text-base font-bold mb-4">Billing &amp; Invoice History</h3>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-sm">
                                <thead>
                                    <tr class="border-b border-slate-200 dark:border-slate-800 text-xs uppercase text-slate-400">
                                        <th class="py-2.5 px-2">Invoice #</th>
                                        <th class="py-2.5 px-2">Plan</th>
                                        <th class="py-2.5 px-2">Cycle</th>
                                        <th class="py-2.5 px-2">Amount</th>
                                        <th class="py-2.5 px-2">Status</th>
                                        <th class="py-2.5 px-2">Date</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                    <?php foreach ($invoices as $inv):
                                        $invCur = strtoupper((string) ($inv['currency'] ?: $currency));
                                        $invAmt = (float) ($inv['amount_local'] ?? 0) > 0
                                            ? ($invCur === 'USD' ? ('$' . number_format((float) $inv['amount_local'], 2)) : ($invCur . ' ' . number_format((float) $inv['amount_local'])))
                                            : ($invCur === 'TZS' ? ('TZS ' . number_format((float) $inv['amount_usd'] * 2586)) : ('$' . number_format((float) $inv['amount_usd'], 2)));
                                    ?>
                                        <tr>
                                            <td class="py-2.5 px-2 font-mono font-bold text-xs"><?= htmlspecialchars($inv['invoice_number']) ?></td>
                                            <td class="py-2.5 px-2 font-semibold capitalize"><?= htmlspecialchars($inv['plan_code']) ?></td>
                                            <td class="py-2.5 px-2 text-xs capitalize text-slate-500"><?= htmlspecialchars($inv['billing_cycle']) ?></td>
                                            <td class="py-2.5 px-2 font-bold"><?= htmlspecialchars($invAmt) ?></td>
                                            <td class="py-2.5 px-2"><span class="px-2 py-0.5 rounded bg-emerald-500/15 text-emerald-500 text-xs font-bold"><?= htmlspecialchars($inv['status']) ?></span></td>
                                            <td class="py-2.5 px-2 text-xs text-slate-500"><?= htmlspecialchars($inv['issued_at']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <script>
                    function setBillingCycle(cycle) {
                        const isAnnual = cycle === 'annual';
                        document.querySelectorAll('.price-monthly').forEach(el => el.classList.toggle('hidden', isAnnual));
                        document.querySelectorAll('.price-annual').forEach(el => el.classList.toggle('hidden', !isAnnual));
                        document.querySelectorAll('.cycle-input').forEach(el => el.value = cycle);
                        document.getElementById('btnMonthly').className = 'px-3.5 py-1.5 rounded-lg ' + (!isAnnual ? 'bg-[#29B6F6] text-white' : 'text-slate-200');
                        document.getElementById('btnAnnual').className = 'px-3.5 py-1.5 rounded-lg ' + (isAnnual ? 'bg-[#F47F16] text-white' : 'text-slate-200');
                    }
                </script>

            <?php elseif ($activeTab === 'users'): ?>
                <!-- Team Users & Security Management -->
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    <div class="space-y-6">
                        <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                            <h3 class="text-base font-bold mb-1">Add Team User</h3>
                            <p class="text-xs text-slate-500 mb-4">Create a login account for a manager, supervisor, or analyst in <?= htmlspecialchars($tenant['name']) ?>.</p>
                            <form method="POST" action="/users/create" class="space-y-3">
                                <input type="text" name="name" required placeholder="Full Name" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                                <input type="email" name="email" required placeholder="Work Email" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                                <input type="password" name="password" required minlength="8" placeholder="Temporary Password (min 8 chars)" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                                <select name="role" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm font-semibold">
                                    <option value="admin">Admin (Full Access)</option>
                                    <option value="manager" selected>Manager (Reports, Leads &amp; Agents)</option>
                                    <option value="viewer">Viewer (Read-Only Reports)</option>
                                </select>
                                <button type="submit" class="w-full rounded-xl bg-[#29B6F6] hover:bg-[#0288D1] py-2.5 text-sm font-bold text-white transition">Create User Account</button>
                            </form>
                        </div>

                        <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                            <h3 class="text-base font-bold mb-1">Change My Password</h3>
                            <p class="text-xs text-slate-500 mb-4">Signed in as <strong><?= htmlspecialchars($currentUser['email']) ?></strong></p>
                            <form method="POST" action="/users/change-password" class="space-y-3">
                                <input type="password" name="current_password" required placeholder="Current Password" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                                <input type="password" name="new_password" required minlength="8" placeholder="New Password (min 8 chars)" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                                <button type="submit" class="w-full rounded-xl bg-[#F47F16] hover:bg-orange-600 py-2.5 text-sm font-bold text-white transition">Update Password</button>
                            </form>
                        </div>
                    </div>

                    <div class="lg:col-span-2 rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                        <h3 class="text-base font-bold mb-4">Authorized Portal Users (<?= count($portalUsers) ?>)</h3>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-sm">
                                <thead>
                                    <tr class="border-b border-slate-200 dark:border-slate-800 text-xs uppercase text-slate-400">
                                        <th class="py-3 px-2">User</th>
                                        <th class="py-3 px-2">Role</th>
                                        <th class="py-3 px-2">Status</th>
                                        <th class="py-3 px-2">Last Sign In</th>
                                        <th class="py-3 px-2">Action</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                    <?php foreach ($portalUsers as $pu): ?>
                                        <tr>
                                            <td class="py-3 px-2">
                                                <p class="font-bold text-[#1A1D21] dark:text-white"><?= htmlspecialchars($pu['name']) ?></p>
                                                <p class="text-xs text-slate-500"><?= htmlspecialchars($pu['email']) ?></p>
                                            </td>
                                            <td class="py-3 px-2"><span class="px-2.5 py-0.5 rounded-md bg-sky-500/15 text-[#0288D1] dark:text-[#29B6F6] text-xs font-bold uppercase"><?= htmlspecialchars($pu['role']) ?></span></td>
                                            <td class="py-3 px-2 text-xs font-bold">
                                                <?= (int) $pu['is_active'] === 1 ? '<span class="text-emerald-500">Active</span>' : '<span class="text-rose-500">Disabled</span>' ?>
                                            </td>
                                            <td class="py-3 px-2 text-xs text-slate-500"><?= htmlspecialchars($pu['last_login_at'] ?: 'Never') ?></td>
                                            <td class="py-3 px-2 text-xs">
                                                <?php if ((int) $pu['id'] !== (int) $currentUser['id']): ?>
                                                    <form method="POST" action="/users/toggle">
                                                        <input type="hidden" name="user_id" value="<?= (int) $pu['id'] ?>">
                                                        <button type="submit" class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 hover:bg-rose-500 hover:text-white font-bold transition">
                                                            <?= (int) $pu['is_active'] === 1 ? 'Disable' : 'Enable' ?>
                                                        </button>
                                                    </form>
                                                <?php else: ?>
                                                    <span class="text-slate-400">You</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

            <?php elseif ($activeTab === 'profile'): ?>
                <?php
                $nameParts = preg_split('/\s+/', trim((string) ($currentUser['name'] ?? 'U'))) ?: ['U'];
                $initials = strtoupper(substr($nameParts[0] ?? 'U', 0, 1) . (isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : substr($nameParts[0] ?? '', 1, 1)));
                $canEditOrg = $isSuperAdmin || in_array(strtolower((string) ($currentUser['role'] ?? '')), ['owner', 'admin'], true);
                $activeRememberSessions = 0;
                try {
                    $rsStmt = $pdo->prepare("SELECT COUNT(*) FROM portal_remember_tokens WHERE user_id = ? AND expires_at >= ?");
                    $rsStmt->execute([(int) $currentUser['id'], time()]);
                    $activeRememberSessions = (int) ($rsStmt->fetchColumn() ?: 0);
                } catch (\Throwable $ignored) {}
                ?>
                <div class="space-y-6">
                    <!-- Profile Summary Header Card -->
                    <div class="rounded-2xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 flex flex-col md:flex-row md:items-center md:justify-between gap-5">
                        <div class="flex items-center gap-4 min-w-0">
                            <div class="w-16 h-16 rounded-2xl bg-gradient-to-br from-[#061826] via-[#0B2235] to-[#0288D1] text-white flex items-center justify-center text-xl font-extrabold shadow-md shrink-0">
                                <?= htmlspecialchars($initials ?: 'U') ?>
                            </div>
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h2 class="text-lg font-bold text-[#202124] dark:text-white truncate"><?= htmlspecialchars((string) $currentUser['name']) ?></h2>
                                    <span class="px-2.5 py-0.5 rounded-full bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] text-[11px] font-bold uppercase">
                                        <?= htmlspecialchars((string) ($isSuperAdmin ? 'Super Admin' : $currentUser['role'])) ?>
                                    </span>
                                </div>
                                <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-0.5 truncate">
                                    <?= htmlspecialchars((string) $currentUser['email']) ?>
                                    <?php if (!empty($currentUser['job_title'])): ?>
                                        · <?= htmlspecialchars((string) $currentUser['job_title']) ?>
                                    <?php endif; ?>
                                    · <strong><?= htmlspecialchars((string) $tenant['name']) ?></strong>
                                </p>
                                <p class="text-[11px] text-[#5F6368] dark:text-slate-400 mt-1">
                                    Member since <?= htmlspecialchars(substr((string) ($currentUser['created_at'] ?? ''), 0, 10) ?: '—') ?>
                                    · Last sign-in: <?= htmlspecialchars((string) ($currentUser['last_login_at'] ?: 'Now')) ?>
                                </p>
                            </div>
                        </div>

                        <div class="grid grid-cols-3 gap-3 shrink-0 text-center">
                            <div class="px-3.5 py-2.5 rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E]">
                                <p class="text-base font-bold text-[#202124] dark:text-white"><?= $pairedDevicesCount ?>/<?= (int) $activePlan['max_agents'] ?></p>
                                <p class="text-[10px] text-[#5F6368] dark:text-slate-400 font-medium">Phones</p>
                            </div>
                            <div class="px-3.5 py-2.5 rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E]">
                                <p class="text-base font-bold text-[#202124] dark:text-white"><?= number_format(count($allCalls)) ?></p>
                                <p class="text-[10px] text-[#5F6368] dark:text-slate-400 font-medium">Synced Calls</p>
                            </div>
                            <div class="px-3.5 py-2.5 rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E]">
                                <p class="text-base font-bold text-[#1A73E8] dark:text-[#8AB4F8]"><?= htmlspecialchars((string) $activePlan['name']) ?></p>
                                <p class="text-[10px] text-[#5F6368] dark:text-slate-400 font-medium">Plan</p>
                            </div>
                        </div>
                    </div>

                    <!-- Personal Details + Organization Profile -->
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <div class="rounded-2xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6">
                            <h3 class="text-base font-bold text-[#202124] dark:text-white mb-1">Personal Details</h3>
                            <p class="text-xs text-[#5F6368] dark:text-slate-400 mb-4">Keep your name, contact phone, job title, and sign-in email up to date.</p>
                            <form method="POST" action="/profile/update" class="space-y-3.5">
                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                <div>
                                    <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Full Name</label>
                                    <input type="text" name="name" required value="<?= htmlspecialchars((string) $currentUser['name']) ?>"
                                           class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#1A73E8]">
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Work Email</label>
                                    <input type="email" name="email" required value="<?= htmlspecialchars((string) $currentUser['email']) ?>"
                                           class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#1A73E8]">
                                </div>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                                    <div>
                                        <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Phone Number</label>
                                        <input type="text" name="phone" value="<?= htmlspecialchars((string) ($currentUser['phone'] ?? '')) ?>" placeholder="e.g. +255 7XX XXX XXX"
                                               class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#1A73E8]">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Job Title / Department</label>
                                        <input type="text" name="job_title" value="<?= htmlspecialchars((string) ($currentUser['job_title'] ?? '')) ?>" placeholder="e.g. Sales Manager"
                                               class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#1A73E8]">
                                    </div>
                                </div>
                                <button type="submit" class="px-5 py-2.5 rounded-xl bg-[#1A73E8] hover:bg-blue-700 text-white text-xs font-bold transition">
                                    Save Personal Details
                                </button>
                            </form>
                        </div>

                        <div class="rounded-2xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6">
                            <div class="flex items-center justify-between gap-2 mb-1">
                                <h3 class="text-base font-bold text-[#202124] dark:text-white">Organization Profile</h3>
                                <?php if (!$canEditOrg): ?>
                                    <span class="px-2 py-0.5 rounded bg-slate-100 dark:bg-slate-800 text-[10px] font-semibold text-slate-500">Read-only</span>
                                <?php endif; ?>
                            </div>
                            <p class="text-xs text-[#5F6368] dark:text-slate-400 mb-4">Company details shown on reports, PDF exports, and billing invoices.</p>
                            <form method="POST" action="/profile/organization" class="space-y-3.5">
                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                <div>
                                    <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Company / Organization Name</label>
                                    <input type="text" name="company_name" required <?= $canEditOrg ? '' : 'disabled' ?> value="<?= htmlspecialchars((string) $tenant['name']) ?>"
                                           class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2.5 text-sm disabled:opacity-60 focus:outline-none focus:border-[#1A73E8]">
                                </div>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                                    <div>
                                        <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Business Phone</label>
                                        <input type="text" name="business_phone" <?= $canEditOrg ? '' : 'disabled' ?> value="<?= htmlspecialchars((string) ($tenant['business_phone'] ?? '')) ?>" placeholder="e.g. +255 22 ..."
                                               class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2.5 text-sm disabled:opacity-60 focus:outline-none focus:border-[#1A73E8]">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Business Email</label>
                                        <input type="email" name="business_email" <?= $canEditOrg ? '' : 'disabled' ?> value="<?= htmlspecialchars((string) ($tenant['business_email'] ?? '')) ?>" placeholder="info@company.co.tz"
                                               class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2.5 text-sm disabled:opacity-60 focus:outline-none focus:border-[#1A73E8]">
                                    </div>
                                </div>
                                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                    <div>
                                        <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Industry</label>
                                        <input type="text" name="industry" <?= $canEditOrg ? '' : 'disabled' ?> value="<?= htmlspecialchars((string) ($tenant['industry'] ?? '')) ?>" placeholder="e.g. Sales, Logistics"
                                               class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2.5 text-sm disabled:opacity-60 focus:outline-none focus:border-[#1A73E8]">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Country</label>
                                        <input type="text" name="country" <?= $canEditOrg ? '' : 'disabled' ?> value="<?= htmlspecialchars((string) ($tenant['country'] ?? 'Tanzania')) ?>"
                                               class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2.5 text-sm disabled:opacity-60 focus:outline-none focus:border-[#1A73E8]">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Currency</label>
                                        <select name="currency" <?= $canEditOrg ? '' : 'disabled' ?> class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2.5 text-sm disabled:opacity-60">
                                            <option value="TZS" <?= $currency === 'TZS' ? 'selected' : '' ?>>TZS</option>
                                            <option value="KES" <?= $currency === 'KES' ? 'selected' : '' ?>>KES</option>
                                            <option value="USD" <?= $currency === 'USD' ? 'selected' : '' ?>>USD ($)</option>
                                        </select>
                                    </div>
                                </div>
                                <?php if ($canEditOrg): ?>
                                    <button type="submit" class="px-5 py-2.5 rounded-xl bg-[#061826] dark:bg-[#29B6F6] text-white dark:text-[#061826] text-xs font-bold hover:opacity-95 transition">
                                        Save Organization Profile
                                    </button>
                                <?php endif; ?>
                            </form>
                        </div>
                    </div>

                    <!-- Password & Active Sessions Security -->
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <div class="rounded-2xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6">
                            <h3 class="text-base font-bold text-[#202124] dark:text-white mb-1">Change Password</h3>
                            <p class="text-xs text-[#5F6368] dark:text-slate-400 mb-4">Use at least 8 characters with both letters and numbers.</p>
                            <form method="POST" action="/users/change-password" class="space-y-3">
                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="return_tab" value="profile">
                                <input type="password" name="current_password" required placeholder="Current Password"
                                       class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2.5 text-sm">
                                <input type="password" name="new_password" required minlength="8" placeholder="New Password (8+ chars, letters &amp; numbers)"
                                       class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2.5 text-sm">
                                <button type="submit" class="px-5 py-2.5 rounded-xl bg-[#1A73E8] hover:bg-blue-700 text-white text-xs font-bold transition">
                                    Update Password
                                </button>
                            </form>
                        </div>

                        <div class="rounded-2xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 flex flex-col justify-between gap-4">
                            <div>
                                <h3 class="text-base font-bold text-[#202124] dark:text-white mb-1">Active Remembered Sessions</h3>
                                <p class="text-xs text-[#5F6368] dark:text-slate-400">
                                    You currently have <strong><?= $activeRememberSessions ?></strong> remembered browser session(s) signed in with "Remember me".
                                </p>
                            </div>
                            <div class="flex flex-wrap items-center gap-3">
                                <form method="POST" action="/profile/revoke-other-sessions">
                                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                    <button type="submit" class="px-4 py-2.5 rounded-xl border border-rose-300 dark:border-rose-500/40 text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-500/10 text-xs font-bold transition">
                                        Sign Out All Other Devices
                                    </button>
                                </form>
                                <a href="/?tab=agents" class="px-4 py-2.5 rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#DADCE0] dark:border-[#2D333E] text-xs font-semibold text-[#3C4043] dark:text-slate-200 hover:bg-[#F1F3F4] transition">
                                    Manage Connected Phones &rarr;
                                </a>
                            </div>
                        </div>
                    </div>
                </div>

            <?php else: ?>
                <!-- Workspace Settings -->
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                        <h3 class="text-base font-bold mb-1">Organization Preferences</h3>
                        <p class="text-xs text-slate-500 mb-4">Customize your Oasis Technologies portal branding &amp; billing currency.</p>
                        <form method="POST" action="/tenant/update" class="space-y-4">
                            <div>
                                <label class="block text-xs font-bold mb-1">Organization Name</label>
                                <input type="text" name="tenant_name" value="<?= htmlspecialchars($tenant['name']) ?>" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-bold mb-1">Billing Display Currency</label>
                                <select name="currency" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-sm">
                                    <option value="TZS" <?= $currency === 'TZS' ? 'selected' : '' ?>>TZS (Tanzanian Shilling — Default)</option>
                                    <option value="KES" <?= $currency === 'KES' ? 'selected' : '' ?>>KES (Kenyan Shilling)</option>
                                    <option value="USD" <?= $currency === 'USD' ? 'selected' : '' ?>>USD ($)</option>
                                </select>
                            </div>
                            <button type="submit" class="px-5 py-2.5 rounded-xl bg-[#29B6F6] hover:bg-[#0288D1] text-white text-sm font-bold transition">Save Changes</button>
                        </form>
                    </div>

                    <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6 space-y-4">
                        <h3 class="text-base font-bold">Sync Data Management</h3>
                        <p class="text-xs text-slate-500">Clear call logs from this workspace if you want to start fresh before syncing from your paired Android phones.</p>
                        <div class="flex flex-wrap gap-3">
                            <form method="POST" action="/data/clear-calls">
                                <button type="submit" class="px-4 py-2.5 rounded-xl bg-rose-500/15 hover:bg-rose-500 text-rose-500 hover:text-white text-sm font-bold transition">Clear All Call Logs</button>
                            </form>
                            <a href="/?tab=agents" class="px-4 py-2.5 rounded-xl bg-[#29B6F6]/15 hover:bg-[#29B6F6] text-[#0288D1] dark:text-[#29B6F6] hover:text-white text-sm font-bold transition">Manage Connected Phones</a>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </main>
    </div>

    <!-- Role-Aware Mobile Bottom Tab Bar -->
    <nav class="lg:hidden fixed bottom-0 inset-x-0 z-30 bg-white/95 dark:bg-[#1B1F27]/95 backdrop-blur border-t border-[#E8EAED] dark:border-[#2D333E] px-2 pt-1.5 pb-[max(0.5rem,env(safe-area-inset-bottom))]">
        <?php if ($isInSuperAdminMode): ?>
            <div class="grid grid-cols-6 gap-1 text-center text-[10px] font-medium">
                <a href="/?tab=sa_overview" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'sa_overview' ? 'text-[#1967D2] dark:text-[#8AB4F8] bg-[#E8F0FE] dark:bg-[#1A73E8]/20' : 'text-[#5F6368] dark:text-slate-400' ?>">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/></svg>
                    <span>Revenue</span>
                </a>
                <a href="/?tab=sa_accounts" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'sa_accounts' ? 'text-[#1967D2] dark:text-[#8AB4F8] bg-[#E8F0FE] dark:bg-[#1A73E8]/20' : 'text-[#5F6368] dark:text-slate-400' ?>">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/></svg>
                    <span>Accounts</span>
                </a>
                <a href="/?tab=sa_users" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'sa_users' ? 'text-[#1967D2] dark:text-[#8AB4F8] bg-[#E8F0FE] dark:bg-[#1A73E8]/20' : 'text-[#5F6368] dark:text-slate-400' ?>">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
                    <span>Users</span>
                </a>
                <a href="/?tab=sa_plans" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'sa_plans' ? 'text-[#1967D2] dark:text-[#8AB4F8] bg-[#E8F0FE] dark:bg-[#1A73E8]/20' : 'text-[#5F6368] dark:text-slate-400' ?>">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                    <span>Pricing</span>
                </a>
                <a href="/?tab=sa_gateways" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'sa_gateways' ? 'text-[#1967D2] dark:text-[#8AB4F8] bg-[#E8F0FE] dark:bg-[#1A73E8]/20' : 'text-[#5F6368] dark:text-slate-400' ?>">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path d="M21 11.5a8.38 8.38 0 01-.9 3.8 8.5 8.5 0 01-7.6 4.7 8.38 8.38 0 01-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 01-.9-3.8 8.5 8.5 0 014.7-7.6 8.38 8.38 0 013.8-.9h.5a8.48 8.48 0 018 8v.5z"/></svg>
                    <span>APIs</span>
                </a>
                <a href="/?tab=sa_debug" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'sa_debug' ? 'text-[#1967D2] dark:text-[#8AB4F8] bg-[#E8F0FE] dark:bg-[#1A73E8]/20' : 'text-[#5F6368] dark:text-slate-400' ?>">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path d="M12 20v-6"/><path d="M6 12h12"/><path d="M12 4a4 4 0 014 4v4H8V8a4 4 0 014-4z"/></svg>
                    <span>Debug</span>
                </a>
            </div>
        <?php else: ?>
            <div class="grid grid-cols-5 gap-1 text-center text-[10px] font-medium">
                <a href="/?tab=summary" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'summary' ? 'text-[#1967D2] dark:text-[#8AB4F8] bg-[#E8F0FE] dark:bg-[#1A73E8]/20' : 'text-[#5F6368] dark:text-slate-400' ?>">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/></svg>
                    <span>Overview</span>
                </a>
                <a href="/?tab=analytics" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'analytics' ? 'text-[#1967D2] dark:text-[#8AB4F8] bg-[#E8F0FE] dark:bg-[#1A73E8]/20' : 'text-[#5F6368] dark:text-slate-400' ?>">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path d="M3 3v18h18"/><rect x="7" y="10" width="3" height="7" rx="0.5"/><rect x="12" y="6" width="3" height="11" rx="0.5"/><rect x="17" y="13" width="3" height="4" rx="0.5"/></svg>
                    <span>Analytics</span>
                </a>
                <a href="/?tab=reports" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'reports' ? 'text-[#1967D2] dark:text-[#8AB4F8] bg-[#E8F0FE] dark:bg-[#1A73E8]/20' : 'text-[#5F6368] dark:text-slate-400' ?>">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>
                    <span>Reports</span>
                </a>
                <a href="/?tab=missed" class="relative py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'missed' ? 'text-rose-600 bg-rose-50 dark:bg-rose-500/15' : 'text-[#5F6368] dark:text-slate-400' ?>">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path d="M10.68 13.31a16 16 0 003.41 2.6l1.27-1.27a2 2 0 012.11-.45 12.84 12.84 0 002.81.7 2 2 0 011.72 2v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07"/><line x1="22" y1="2" x2="2" y2="22"/></svg>
                    <?php if ($unattendedMissedCount > 0): ?>
                        <span class="absolute top-0.5 right-3 px-1.5 rounded-full bg-rose-500 text-white text-[9px] font-semibold"><?= $unattendedMissedCount ?></span>
                    <?php endif; ?>
                    <span>Missed</span>
                </a>
                <button type="button" onclick="toggleMobileMoreSheet()" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 text-[#5F6368] dark:text-slate-400">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><circle cx="12" cy="12" r="1.5"/><circle cx="19" cy="12" r="1.5"/><circle cx="5" cy="12" r="1.5"/></svg>
                    <span>More</span>
                </button>
            </div>
        <?php endif; ?>
    </nav>

    <!-- iOS Mobile "More" Action Sheet -->
    <div id="mobileMoreSheet" class="hidden lg:hidden fixed inset-0 z-40 bg-slate-950/60 backdrop-blur-sm flex items-end" onclick="if(event.target===this) toggleMobileMoreSheet()">
        <div class="w-full rounded-t-3xl bg-white dark:bg-[#111827] border-t border-slate-200 dark:border-slate-800 p-5 pb-[max(1.5rem,env(safe-area-inset-bottom))] space-y-3">
            <div class="flex items-center justify-between">
                <p class="text-sm font-extrabold text-[#1A1D21] dark:text-white"><?= htmlspecialchars($tenant['name']) ?></p>
                <button type="button" onclick="toggleMobileMoreSheet()" class="px-3 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-xs font-bold">Done</button>
            </div>
            <div class="grid grid-cols-2 gap-2.5 text-xs font-bold">
                <a href="/?tab=leads" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">Leads &amp; Dialer CRM</a>
                <a href="/?tab=agents" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">Connected Phones</a>
                <a href="/?tab=analytics" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">Analytics &amp; Insights</a>
                <a href="/?tab=targets" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">Targets &amp; Redirect</a>
                <a href="/?tab=api" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">ERP / Ops API</a>
                <a href="/?tab=billing" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">Subscription Plans</a>
                <a href="/?tab=users" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">Team Users</a>
                <a href="/?tab=profile" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">My Profile</a>
                <a href="/?tab=settings" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">Settings</a>
                <?php if ($isSuperAdmin): ?>
                    <a href="/?tab=superadmin" class="col-span-2 p-3 rounded-xl bg-orange-500/15 text-[#F47F16]">Super Admin Control Center</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Rename / Edit Connected Device Modal -->
    <div id="oasisRenameDeviceModal" class="hidden fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-sm flex items-center justify-center p-4" onclick="if(event.target===this) closeOasisRenameDevice()">
        <div class="w-full max-w-md rounded-2xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] shadow-2xl p-6 space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-base font-bold text-[#202124] dark:text-white">Rename Connected Device</h3>
                    <p class="text-xs text-[#5F6368] dark:text-slate-400">Update the label, work SIM number, or SIM tracking policy.</p>
                </div>
                <button type="button" onclick="closeOasisRenameDevice()" class="w-8 h-8 rounded-full hover:bg-[#F1F3F4] dark:hover:bg-white/10 text-[#5F6368] dark:text-slate-300 flex items-center justify-center text-xl">&times;</button>
            </div>
            <form method="POST" action="/agents/rename" class="space-y-3.5">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="agent_id" id="renameDeviceId" value="">
                <div>
                    <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Device / Staff Name</label>
                    <input type="text" name="name" id="renameDeviceName" required maxlength="80" placeholder="e.g. Reception Desk Phone"
                           class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#1A73E8]">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Work SIM Number (Optional)</label>
                    <input type="text" name="phone_number" id="renameDevicePhone" maxlength="40" placeholder="e.g. +255 7XX XXX XXX"
                           class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#1A73E8]">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">SIM Tracking Policy</label>
                    <select name="tracked_sim_slot" id="renameDeviceSim" class="w-full rounded-xl border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2.5 text-sm">
                        <option value="BOTH">Track Both SIMs</option>
                        <option value="SIM_1">Track SIM 1 Only</option>
                        <option value="SIM_2">Track SIM 2 Only</option>
                    </select>
                </div>
                <div class="flex items-center justify-end gap-2 pt-2">
                    <button type="button" onclick="closeOasisRenameDevice()" class="px-4 py-2 rounded-xl border border-[#DADCE0] dark:border-[#2D333E] text-xs font-semibold text-[#5F6368] dark:text-slate-300 hover:bg-[#F1F3F4] dark:hover:bg-white/5 transition">Cancel</button>
                    <button type="submit" class="px-5 py-2 rounded-xl bg-[#1A73E8] hover:bg-blue-700 text-white text-xs font-bold transition">Save Device</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Click-to-View Client Call History Drawer/Modal -->
    <div id="oasisClientHistoryModal" class="hidden fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-sm flex items-center justify-end" onclick="if(event.target===this) closeOasisClientHistory()">
        <div class="w-full max-w-lg h-full bg-white dark:bg-[#1B1F27] border-l border-[#E8EAED] dark:border-[#2D333E] shadow-2xl flex flex-col">
            <div class="p-5 border-b border-[#E8EAED] dark:border-[#2D333E] flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-[#5B9A3D]">Client Call History</p>
                    <h3 id="chModalName" class="text-lg font-bold text-[#202124] dark:text-white truncate mt-0.5">Loading...</h3>
                    <p id="chModalPhone" class="text-xs font-mono text-[#5F6368] dark:text-slate-400 mt-0.5"></p>
                </div>
                <button type="button" onclick="closeOasisClientHistory()" class="w-8 h-8 rounded-full hover:bg-[#F1F3F4] dark:hover:bg-white/10 text-[#5F6368] dark:text-slate-300 flex items-center justify-center text-xl shrink-0">&times;</button>
            </div>

            <div class="p-4 border-b border-[#F1F3F4] dark:border-[#2D333E] flex flex-wrap items-center gap-2">
                <a id="chCallBtn" href="#" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-[#5B9A3D] hover:bg-emerald-700 text-white text-xs font-semibold transition">
                    &#128222; Call Now
                </a>
                <a id="chWaBtn" href="#" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl border border-[#DADCE0] dark:border-[#2D333E] hover:bg-[#F8F9FA] dark:hover:bg-white/5 text-xs font-semibold text-[#202124] dark:text-slate-200 transition">
                    WhatsApp
                </a>
                <a id="chFilterReportsBtn" href="#" class="ml-auto text-xs font-medium text-[#1A73E8] dark:text-[#8AB4F8] hover:underline">
                    Open in Reports &rarr;
                </a>
            </div>

            <div id="chStatsGrid" class="grid grid-cols-4 gap-2 p-4 bg-[#F8F9FA] dark:bg-[#13161B] border-b border-[#E8EAED] dark:border-[#2D333E] text-center text-xs">
                <div><p id="chStatTotal" class="text-base font-bold text-[#202124] dark:text-white">—</p><p class="text-[10px] text-[#5F6368]">Calls</p></div>
                <div><p id="chStatDur" class="text-base font-bold text-[#1A73E8] dark:text-[#8AB4F8]">—</p><p class="text-[10px] text-[#5F6368]">Talk Time</p></div>
                <div><p id="chStatInOut" class="text-base font-bold text-emerald-600 dark:text-emerald-400">—</p><p class="text-[10px] text-[#5F6368]">In / Out</p></div>
                <div><p id="chStatMis" class="text-base font-bold text-rose-600 dark:text-rose-400">—</p><p class="text-[10px] text-[#5F6368]">Missed</p></div>
            </div>

            <div id="chTimelineBody" class="flex-1 overflow-y-auto p-4 space-y-2.5 text-xs">
                <p class="text-center text-[#5F6368] py-8">Loading call history...</p>
            </div>
        </div>
    </div>

    <!-- Clean Pairing QR Code Modal (Scannable by Oasis Calls Android App) -->
    <div id="oasisPairingQrModal" class="hidden fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-sm flex items-center justify-center p-4" onclick="if(event.target===this) closeOasisPairingQr()">
        <div class="w-full max-w-sm rounded-2xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] shadow-2xl p-6 text-center space-y-4">
            <div class="flex items-center justify-between">
                <div class="text-left">
                    <h3 class="text-base font-semibold text-[#202124] dark:text-white">Scan to Connect Phone</h3>
                    <p id="oasisQrSlotLabel" class="text-xs text-[#5F6368] dark:text-slate-400">Primary Device</p>
                </div>
                <button type="button" onclick="closeOasisPairingQr()" class="w-8 h-8 rounded-full hover:bg-[#F1F3F4] dark:hover:bg-white/10 text-[#5F6368] dark:text-slate-300 flex items-center justify-center text-lg">&times;</button>
            </div>

            <div class="flex justify-center py-2">
                <div id="oasisQrCanvasHolder" class="bg-white p-4 rounded-xl border border-[#E8EAED] shadow-sm inline-block"></div>
            </div>

            <div class="rounded-xl bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] p-3">
                <p class="text-[11px] text-[#5F6368] dark:text-slate-400">Or enter 6-digit pairing code manually</p>
                <p id="oasisQrCodeText" class="font-mono text-2xl font-bold tracking-[0.25em] text-[#F47F16] mt-0.5 select-all">------</p>
            </div>

            <p class="text-xs text-[#5F6368] dark:text-slate-400 leading-relaxed">
                In the <strong>Oasis Calls</strong> Android app, open <strong>Settings</strong> and tap <strong>Scan QR / Barcode</strong>. Both the Server URL and Pairing Code are filled automatically.
            </p>
        </div>
    </div>

    <script>
        const OASIS_PORTAL_BASE_URL = <?= json_encode(rtrim($portalBaseUrl, '/') . '/') ?>;

        function toggleDateCustomPanel(panelId) {
            const el = document.getElementById(panelId);
            if (!el) return;
            if (el.classList.contains('hidden')) {
                el.classList.remove('hidden');
                el.classList.add('flex');
            } else {
                el.classList.add('hidden');
                el.classList.remove('flex');
            }
        }

        function oasisEscHtml(s) {
            return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        }

        async function openOasisClientHistory(phone, displayName) {
            const modal = document.getElementById('oasisClientHistoryModal');
            const nameEl = document.getElementById('chModalName');
            const phoneEl = document.getElementById('chModalPhone');
            const bodyEl = document.getElementById('chTimelineBody');
            const callBtn = document.getElementById('chCallBtn');
            const waBtn = document.getElementById('chWaBtn');
            const repBtn = document.getElementById('chFilterReportsBtn');
            if (!modal || !bodyEl) return;

            const cleanPhone = String(phone || '').trim();
            nameEl.textContent = displayName || cleanPhone || 'Client';
            phoneEl.textContent = cleanPhone;
            callBtn.href = 'tel:' + encodeURIComponent(cleanPhone);
            let waDigits = cleanPhone.replace(/\D+/g, '');
            if (waDigits.startsWith('0')) waDigits = '255' + waDigits.slice(1);
            waBtn.href = 'https://wa.me/' + waDigits;
            repBtn.href = '/?tab=reports&range=all&q=' + encodeURIComponent(cleanPhone);

            document.getElementById('chStatTotal').textContent = '…';
            document.getElementById('chStatDur').textContent = '…';
            document.getElementById('chStatInOut').textContent = '…';
            document.getElementById('chStatMis').textContent = '…';
            bodyEl.innerHTML = '<p class="text-center text-[#5F6368] py-8">Loading call history...</p>';
            modal.classList.remove('hidden');

            try {
                const resp = await fetch('/calls/client-history?phone=' + encodeURIComponent(cleanPhone), { credentials: 'same-origin' });
                const data = await resp.json();
                if (!resp.ok || data.status !== 'ok') {
                    bodyEl.innerHTML = '<p class="text-center text-rose-500 py-8">Could not load call history.</p>';
                    return;
                }
                nameEl.textContent = data.contact_name || displayName || cleanPhone;
                phoneEl.textContent = data.client_phone || cleanPhone;
                document.getElementById('chStatTotal').textContent = String(data.total_calls ?? 0);
                document.getElementById('chStatDur').textContent = data.total_duration_formatted || '0s';
                document.getElementById('chStatInOut').textContent = (data.incoming ?? 0) + ' / ' + (data.outgoing ?? 0);
                document.getElementById('chStatMis').textContent = String(data.missed ?? 0);

                const items = Array.isArray(data.calls) ? data.calls : [];
                if (items.length === 0) {
                    bodyEl.innerHTML = '<p class="text-center text-[#5F6368] py-8">No synced calls found for this number.</p>';
                    return;
                }

                bodyEl.innerHTML = items.map(c => {
                    const badgeCls = c.call_type === 'INCOMING'
                        ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400'
                        : (c.call_type === 'OUTGOING' ? 'bg-orange-500/15 text-[#C2410C] dark:text-[#F47F16]' : 'bg-rose-500/15 text-rose-600 dark:text-rose-400');
                    const noteHtml = c.note ? '<p class="text-[11px] text-[#5F6368] dark:text-slate-400 mt-1">' + oasisEscHtml(c.note) + '</p>' : '';
                    const dispHtml = c.disposition_tag ? '<span class="ml-1.5 px-1.5 py-0.5 rounded bg-sky-500/15 text-[#0288D1] dark:text-[#29B6F6] text-[10px] font-semibold">' + oasisEscHtml(c.disposition_tag) + '</span>' : '';
                    const audioHtml = c.recording_url
                        ? '<div class="mt-2 flex items-center gap-2"><audio controls preload="metadata" src="' + oasisEscHtml(c.recording_url) + '" class="h-8 flex-1"></audio><a href="' + oasisEscHtml(c.recording_url) + '?download=1" class="px-2 py-1 rounded bg-slate-100 dark:bg-slate-800 text-[10px] font-semibold hover:bg-[#1A73E8] hover:text-white transition">⬇</a></div>'
                        : '';
                    return '<div class="rounded-xl border border-[#E8EAED] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] p-3">'
                        + '<div class="flex items-center justify-between gap-2">'
                        + '<div><span class="px-2 py-0.5 rounded text-[10px] font-bold ' + badgeCls + '">' + oasisEscHtml(c.call_type) + '</span>' + dispHtml + '</div>'
                        + '<span class="text-[11px] font-semibold text-[#202124] dark:text-white">' + oasisEscHtml(c.duration_formatted) + '</span>'
                        + '</div>'
                        + '<div class="flex items-center justify-between text-[11px] text-[#5F6368] dark:text-slate-400 mt-1.5">'
                        + '<span>' + oasisEscHtml(c.date) + ' • ' + oasisEscHtml(c.time) + '</span>'
                        + '<span>' + oasisEscHtml(c.agent_name) + '</span>'
                        + '</div>'
                        + noteHtml + audioHtml + '</div>';
                }).join('');
            } catch (e) {
                bodyEl.innerHTML = '<p class="text-center text-rose-500 py-8">Network error loading history.</p>';
            }
        }

        function closeOasisClientHistory() {
            document.getElementById('oasisClientHistoryModal')?.classList.add('hidden');
        }

        function buildOasisPairPayload(code) {
            return 'oasiscalls://pair?url=' + encodeURIComponent(OASIS_PORTAL_BASE_URL) + '&code=' + encodeURIComponent(String(code || '').trim());
        }

        function openOasisPairingQr(code, label) {
            const modal = document.getElementById('oasisPairingQrModal');
            const holder = document.getElementById('oasisQrCanvasHolder');
            const labelEl = document.getElementById('oasisQrSlotLabel');
            const codeEl = document.getElementById('oasisQrCodeText');
            if (!modal || !holder) return;

            if (labelEl) labelEl.textContent = label || 'Connect Android Phone';
            if (codeEl) codeEl.textContent = String(code || '').trim();
            holder.innerHTML = '';

            if (typeof QRCode !== 'undefined') {
                new QRCode(holder, {
                    text: buildOasisPairPayload(code),
                    width: 210,
                    height: 210,
                    colorDark: '#202124',
                    colorLight: '#FFFFFF',
                    correctLevel: QRCode.CorrectLevel.M
                });
            } else {
                holder.innerHTML = '<p class="text-xs text-rose-500 p-4">QR generator unavailable offline — use code ' + String(code || '') + '</p>';
            }

            modal.classList.remove('hidden');
        }

        function closeOasisPairingQr() {
            document.getElementById('oasisPairingQrModal')?.classList.add('hidden');
        }

        (function initInlinePairingQr() {
            const box = document.getElementById('inlinePrimaryQrBox');
            if (!box || typeof QRCode === 'undefined') return;
            const code = box.getAttribute('data-code') || '';
            if (!code) return;
            box.innerHTML = '';
            new QRCode(box, {
                text: buildOasisPairPayload(code),
                width: 88,
                height: 88,
                colorDark: '#202124',
                colorLight: '#FFFFFF',
                correctLevel: QRCode.CorrectLevel.M
            });
        })();

        function toggleOasisTheme() {
            const html = document.documentElement;
            const isDark = html.classList.contains('dark');
            if (isDark) {
                html.classList.remove('dark');
                html.classList.add('light');
                localStorage.setItem('oasis_theme', 'light');
            } else {
                html.classList.add('dark');
                html.classList.remove('light');
                localStorage.setItem('oasis_theme', 'dark');
            }
        }
        function toggleMobileMoreSheet() {
            document.getElementById('mobileMoreSheet')?.classList.toggle('hidden');
        }
        function openOasisRenameDevice(id, name, phone, simSlot) {
            document.getElementById('renameDeviceId').value = id;
            document.getElementById('renameDeviceName').value = name || '';
            document.getElementById('renameDevicePhone').value = phone || '';
            const simEl = document.getElementById('renameDeviceSim');
            if (simEl) simEl.value = ['BOTH', 'SIM_1', 'SIM_2'].includes(simSlot) ? simSlot : 'BOTH';
            document.getElementById('oasisRenameDeviceModal')?.classList.remove('hidden');
            setTimeout(() => document.getElementById('renameDeviceName')?.focus(), 50);
        }
        function closeOasisRenameDevice() {
            document.getElementById('oasisRenameDeviceModal')?.classList.add('hidden');
        }
        (function initOasisSecurityCsrf() {
            const meta = document.querySelector('meta[name="csrf-token"]');
            const token = meta ? meta.getAttribute('content') : '';
            if (!token) return;
            document.querySelectorAll('form[method="POST"], form[method="post"]').forEach(form => {
                if (!form.querySelector('input[name="_csrf"]')) {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = '_csrf';
                    input.value = token;
                    form.appendChild(input);
                }
            });
        })();

        (function initOasisPwa() {
            if ('serviceWorker' in navigator) {
                navigator.serviceWorker.register('/sw.js').catch(() => {});
            }
        })();
    </script>
    <script src="https://vdk-viber-runtime-prod.bot.botpress.host/edge/webchat.js"></script>
    <script>
        fetch("https://vdk-viber-runtime-prod.bot.botpress.host/edge/bots/f7d25603-28da-4bdb-802e-325ee2310a42/config")
            .then((res) => res.json())
            .then(({ webchat }) =>
                VdkEdgeWebchat.mount({ ...webchat, mode: "bubble", baseUrl: "https://vdk-viber-runtime-prod.bot.botpress.host", botId: "f7d25603-28da-4bdb-802e-325ee2310a42" })
            )
            .catch(() => {});
    </script>
</body>
</html>
