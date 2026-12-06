<?php

declare(strict_types=1);

date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Africa/Dar_es_Salaam');

require_once __DIR__ . '/standalone.php';
require_once __DIR__ . '/external_api.php';
require_once __DIR__ . '/portal_auth.php';
require_once __DIR__ . '/report_export.php';
require_once __DIR__ . '/super_admin.php';
require_once __DIR__ . '/legal_pages.php';
require_once __DIR__ . '/ios_dialer.php';

use CallsCloudStandalone\PortalEngine;

oasisStartSecureSession();
$engine = new PortalEngine();
$pdo = $engine->pdo;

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

// Require Authenticated User for all Web Portal routes
$currentUser = oasisCurrentUser($pdo);
if (!$currentUser) {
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
handleOasisIosDialerActions($engine, $currentUser, $tenantId, $method, $uri);
$tenantStmt = $pdo->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
$tenantStmt->execute([$tenantId]);
$tenant = $tenantStmt->fetch();
$now = gmdate('Y-m-d H:i:s');
$plans = $engine->getActiveSubscriptionPlans();

// =========================================================================
// Web Portal Interactive Actions (POST / Download)
// =========================================================================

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
        fputcsv($out, [
            $r['id'], date('Y-m-d', $sec), date('H:i:s', $sec), $r['client_phone'], $r['contact_name'], $r['call_type'],
            $r['duration_seconds'], PortalEngine::formatDuration((int) $r['duration_seconds']),
            $r['sim_slot_label'], $r['agent_name'] ?: 'Agent',
            ((int) $r['is_resolved'] === 1 ? 'Resolved' : 'Never Attended'),
            $r['disposition_tag'], $r['note'],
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
    $pdo->prepare("
        INSERT INTO integration_api_keys (tenant_id, label, key_prefix, key_hash, plain_preview, scopes, is_active, created_at)
        VALUES (?, ?, ?, ?, ?, 'calls:read,reports:read,leads:read,leads:write,agents:read', 1, ?)
    ")->execute([$tenantId, $label, substr($plainKey, 0, 14), hash('sha256', $plainKey), $plainKey, $now]);
    $_SESSION['flash_status'] = "Generated API Key '{$label}': {$plainKey}";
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

    if ($uName === '' || !filter_var($uEmail, FILTER_VALIDATE_EMAIL) || strlen($uPass) < 8) {
        $_SESSION['flash_error'] = 'Provide a valid name, email, and password (at least 8 characters).';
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
        $_SESSION['flash_status'] = "Updated team user status.";
    }
    header('Location: /?tab=users');
    exit;
}

if ($method === 'POST' && $uri === '/users/change-password') {
    $currentPass = (string) ($_POST['current_password'] ?? '');
    $newPass = (string) ($_POST['new_password'] ?? '');
    if (!password_verify($currentPass, (string) $currentUser['password_hash'])) {
        $_SESSION['flash_error'] = 'Current password is incorrect.';
    } elseif (strlen($newPass) < 8) {
        $_SESSION['flash_error'] = 'New password must be at least 8 characters.';
    } else {
        $pdo->prepare("UPDATE portal_users SET password_hash = ?, updated_at = ? WHERE id = ?")
            ->execute([password_hash($newPass, PASSWORD_DEFAULT), $now, $currentUser['id']]);
        $_SESSION['flash_status'] = 'Your password has been updated securely.';
    }
    header('Location: /?tab=users');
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

$activeTab = $_GET['tab'] ?? 'summary';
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

// Filtered Report Rows + Metrics (used by Call Reports tab, preserving custom date + agent + search)
$filteredReportRows = oasisFilterCalls($allCalls, $activeWindow, $reportFilter, $searchQuery, $agentFilterId);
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
?>
<!DOCTYPE html>
<html lang="en" class="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= htmlspecialchars($tenant['name']) ?> — Oasis Call Intelligence</title>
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
    <meta name="theme-color" content="#0F172A">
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
                            sky: '#29B6F6',
                            skyDark: '#0288D1',
                            orange: '#F47F16',
                            charcoal: '#1A1D21'
                        }
                    }
                }
            }
        }
    </script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif; }
        .glass-card { transition: transform 0.16s ease, box-shadow 0.16s ease, border-color 0.16s ease; }
        .glass-card:hover { transform: translateY(-1px); }
    </style>
</head>
<body class="min-h-screen bg-[#F4F7FB] dark:bg-[#0B0F17] text-[#1A1D21] dark:text-slate-100 flex transition-colors duration-200">

    <!-- Modern Full Sidebar -->
    <aside class="w-64 bg-white dark:bg-[#111827] border-r border-slate-200/80 dark:border-slate-800/90 hidden lg:flex flex-col justify-between shrink-0 sticky top-0 h-screen">
        <div>
            <!-- Brand Lockup -->
            <a href="/?tab=summary" class="h-18 px-5 py-4 border-b border-slate-200/70 dark:border-slate-800 flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-white p-1.5 border border-sky-200 dark:border-sky-500/30 shadow-sm shrink-0">
                    <img src="/oasis-logo.png" alt="Oasis Technologies" class="w-full h-full object-contain">
                </div>
                <div class="min-w-0">
                    <div class="text-base font-extrabold tracking-tight leading-tight flex items-center gap-1">
                        <span class="text-[#29B6F6]">OASIS</span>
                        <span class="text-[#1A1D21] dark:text-white">CALLS</span>
                    </div>
                    <p class="text-[11px] text-slate-500 dark:text-slate-400 truncate"><?= htmlspecialchars($tenant['name']) ?></p>
                </div>
            </a>

            <!-- Navigation Links -->
            <nav class="p-3 space-y-1">
                <?php
                $nav = [
                    ['tab' => 'summary', 'label' => 'Executive Dashboard', 'badge' => null, 'icon' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/>'],
                    ['tab' => 'ios_dialer', 'label' => 'iPhone Staff Dialer', 'badge' => 'iOS', 'icon' => '<path d="M22 16.92v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07 19.5 19.5 0 01-6-6 19.79 19.79 0 01-3.07-8.67A2 2 0 014.11 2h3a2 2 0 012 1.72 12.84 12.84 0 00.7 2.81 2 2 0 01-.45 2.11L8.09 9.91a16 16 0 006 6l1.27-1.27a2 2 0 012.11-.45 12.84 12.84 0 002.81.7A2 2 0 0122 16.92z"/>'],
                    ['tab' => 'reports', 'label' => 'Call Reports', 'badge' => count($allCalls), 'icon' => '<path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>'],
                    ['tab' => 'missed', 'label' => 'Never Attended', 'badge' => $unattendedMissedCount, 'badge_danger' => true, 'icon' => '<path d="M10.68 13.31a16 16 0 003.41 2.6l1.27-1.27a2 2 0 012.11-.45 12.84 12.84 0 002.81.7 2 2 0 011.72 2v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07"/><line x1="22" y1="2" x2="2" y2="22"/>'],
                    ['tab' => 'leads', 'label' => 'Leads & Dialer CRM', 'badge' => count($leads), 'icon' => '<path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/>'],
                    ['tab' => 'agents', 'label' => 'Agents & SIM Devices', 'badge' => count($agents), 'icon' => '<rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/>'],
                    ['tab' => 'api', 'label' => 'ERP / Ops System API', 'badge' => 'REST', 'icon' => '<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>'],
                    ['tab' => 'billing', 'label' => 'Subscription Plans', 'badge' => strtoupper($activePlan['name']), 'icon' => '<rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/>'],
                    ['tab' => 'users', 'label' => 'Team Users & Auth', 'badge' => count($portalUsers), 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>'],
                    ['tab' => 'settings', 'label' => 'Settings', 'badge' => null, 'icon' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 01-2.83 2.83l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09a1.65 1.65 0 00-1-1.51 1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 01-2.83-2.83l.06-.06a1.65 1.65 0 00.33-1.82 1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09A1.65 1.65 0 004.6 9a1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 012.83-2.83l.06.06a1.65 1.65 0 001.82.33H9a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 012.83 2.83l-.06.06a1.65 1.65 0 00-.33 1.82V9c.26.6.85 1 1.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z"/>'],
                ];
                if ($isSuperAdmin) {
                    $nav[] = [
                        'tab' => 'superadmin',
                        'label' => 'Super Admin',
                        'badge' => 'OWNER',
                        'icon' => '<path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/>',
                    ];
                }
                foreach ($nav as $item):
                    $isActive = $activeTab === $item['tab'];
                ?>
                    <a href="/?tab=<?= $item['tab'] ?>"
                       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl text-sm font-semibold transition <?= $isActive
                           ? 'bg-gradient-to-r from-[#29B6F6]/15 to-[#F47F16]/10 text-[#0288D1] dark:text-[#29B6F6] border border-[#29B6F6]/30'
                           : 'text-slate-600 dark:text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-800/60 hover:text-slate-900 dark:hover:text-white' ?>">
                        <span class="flex items-center gap-3 min-w-0">
                            <svg class="w-4 h-4 shrink-0 <?= $isActive ? 'text-[#F47F16]' : 'text-slate-400' ?>" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <?= $item['icon'] ?>
                            </svg>
                            <span class="truncate"><?= $item['label'] ?></span>
                        </span>
                        <?php if ($item['badge'] !== null && $item['badge'] !== 0): ?>
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= !empty($item['badge_danger'])
                                ? 'bg-rose-500 text-white'
                                : ($isActive ? 'bg-[#29B6F6] text-white' : 'bg-slate-200/80 dark:bg-slate-800 text-slate-600 dark:text-slate-300') ?>">
                                <?= htmlspecialchars((string) $item['badge']) ?>
                            </span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </nav>
        </div>

        <!-- Bottom Signed-In User & Pairing Card -->
        <div class="p-4 border-t border-slate-200/70 dark:border-slate-800 space-y-3">
            <div class="rounded-xl bg-gradient-to-br from-[#1A1D21] to-[#262E3B] p-3.5 text-white">
                <div class="flex items-center justify-between text-[11px] text-slate-300 mb-1">
                    <span>Android Pairing Code</span>
                    <span class="flex items-center gap-1 text-emerald-400 font-semibold"><span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span><?= $pairedDevicesCount ?>/<?= (int) $activePlan['max_agents'] ?></span>
                </div>
                <div class="flex items-center justify-between gap-2">
                    <div class="font-mono text-lg font-extrabold tracking-widest text-[#F47F16]"><?= htmlspecialchars($primaryPairingCode) ?></div>
                    <a href="/?tab=agents" class="px-2 py-1 rounded-lg bg-[#29B6F6]/20 hover:bg-[#29B6F6] text-[#38BDF8] hover:text-white text-[10px] font-bold transition">+ Add Phone</a>
                </div>
                <p class="text-[10px] text-slate-400 mt-1 truncate"><?= htmlspecialchars($portalBaseUrl) ?></p>
            </div>

            <div class="flex items-center justify-between gap-2 px-1">
                <div class="min-w-0">
                    <p class="text-xs font-bold text-[#1A1D21] dark:text-white truncate"><?= htmlspecialchars($currentUser['name']) ?></p>
                    <p class="text-[10px] text-slate-500 uppercase font-semibold"><?= htmlspecialchars($currentUser['role']) ?></p>
                </div>
                <form method="POST" action="/logout">
                    <button type="submit" class="px-2.5 py-1.5 rounded-lg bg-rose-500/10 hover:bg-rose-500 text-rose-500 hover:text-white text-[11px] font-bold transition">Sign Out</button>
                </form>
            </div>
        </div>
    </aside>

    <!-- Main Right Column -->
    <div class="flex-1 flex flex-col min-w-0">
        <!-- Top Header Bar -->
        <header class="h-16 bg-white/90 dark:bg-[#111827]/90 backdrop-blur border-b border-slate-200/80 dark:border-slate-800 px-6 flex items-center justify-between gap-4 sticky top-0 z-20">
            <div class="flex items-center gap-3 min-w-0">
                <img src="/oasis-logo.png" alt="Oasis" class="w-8 h-8 object-contain lg:hidden">
                <div class="min-w-0">
                    <h1 class="text-base sm:text-lg font-bold text-[#1A1D21] dark:text-white truncate">
                        <?= match ($activeTab) {
                            'ios_dialer' => 'iPhone Staff Outbound Dialer',
                            'reports' => 'Call Analytics Reports',
                            'missed' => 'Never Attended Recovery Queue',
                            'leads' => 'Leads & Auto-Dialer CRM',
                            'agents' => 'Agents & Paired SIM Devices',
                            'api' => 'Operational System API & Webhooks',
                            'billing' => 'Subscription Plans & Billing (' . $currency . ')',
                            'users' => 'Team Users & Portal Security',
                            'superadmin' => 'Super Admin Control Center',
                            'settings' => 'Workspace Settings',
                            default => 'Executive Call Intelligence',
                        } ?>
                    </h1>
                </div>
            </div>

            <!-- Mobile Nav Select + Quick Actions -->
            <div class="flex items-center gap-2.5">
                <select onchange="if(this.value) window.location='/?tab='+this.value"
                        class="lg:hidden rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs font-semibold px-2.5 py-1.5">
                    <?php foreach ($nav as $item): ?>
                        <option value="<?= $item['tab'] ?>" <?= $activeTab === $item['tab'] ? 'selected' : '' ?>><?= $item['label'] ?></option>
                    <?php endforeach; ?>
                </select>

                <a href="/?tab=billing" class="hidden sm:inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-gradient-to-r from-[#29B6F6]/15 to-[#F47F16]/15 border border-[#29B6F6]/30 text-xs font-bold text-[#0288D1] dark:text-[#29B6F6]">
                    <span><?= htmlspecialchars($activePlan['name']) ?> Plan</span>
                </a>

                <a href="/?tab=agents" class="hidden md:inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-slate-100 dark:bg-slate-800 hover:bg-[#29B6F6] hover:text-white text-xs font-semibold text-slate-700 dark:text-slate-200 transition">
                    + Connect Phone (<?= $pairedDevicesCount ?>)
                </a>

                <button type="button" onclick="toggleOasisTheme()"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 hover:border-[#29B6F6] text-xs font-semibold transition">
                    <svg class="w-4 h-4 text-[#F47F16] hidden dark:block" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/></svg>
                    <svg class="w-4 h-4 text-[#0288D1] block dark:hidden" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M21 12.79A9 9 0 1111.21 3 7 7 0 0021 12.79z"/></svg>
                    <span class="hidden sm:inline dark:hidden">Dark</span>
                    <span class="hidden dark:sm:inline">Light</span>
                </button>

                <form method="POST" action="/logout" class="lg:hidden">
                    <button type="submit" class="px-2.5 py-1.5 rounded-lg bg-rose-500/15 text-rose-500 text-xs font-bold">Logout</button>
                </form>
            </div>
        </header>

        <!-- Page Body -->
        <main class="p-4 sm:p-6 pb-24 lg:pb-6 max-w-[1440px] w-full mx-auto space-y-6">
            <!-- Smart iOS Install Banner (auto-shown only in iOS Safari before Add to Home Screen) -->
            <div id="iosInstallBanner" class="hidden rounded-2xl bg-gradient-to-r from-[#0F172A] to-[#1E3A5F] text-white p-4 shadow-md border border-[#29B6F6]/40 flex items-center justify-between gap-3">
                <div class="flex items-center gap-3 min-w-0">
                    <img src="/icon-192.png?v=4" alt="Oasis Calls" class="w-11 h-11 rounded-xl shrink-0 shadow">
                    <div class="min-w-0">
                        <p class="text-xs font-extrabold text-[#38BDF8]">Install Oasis Calls iPhone App</p>
                        <p class="text-[11px] text-slate-200 mt-0.5">Tap Safari <strong>Share (&#8593;)</strong> &rarr; <strong>Add to Home Screen</strong> for full-screen iOS app mode.</p>
                    </div>
                </div>
                <button type="button" onclick="dismissIosInstallBanner()" class="px-2.5 py-1.5 rounded-lg bg-white/15 hover:bg-white/25 text-xs font-bold shrink-0">Got it</button>
            </div>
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

            <?php if ($activeTab === 'summary'): ?>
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
                    'yesterday' => 'Yesterday',
                    'last_7_days' => 'Last 7 Days',
                    'this_month' => 'This Month',
                    'last_30_days' => 'Last 30 Days',
                    'all' => 'All Time',
                ];
                ?>

                <!-- 0. Top Dashboard Date Filter & Export Controls ("Pale Juu") -->
                <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-4 shadow-sm space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <?php foreach ($dashPresets as $pKey => $pLabel):
                                $pUrl = '/?' . oasisBuildQuery(['tab' => 'summary', 'range' => $pKey, 'agent_id' => $agentFilterId]);
                                $isCurrent = ($dateScope === $pKey) || ($pKey === 'last_7_days' && $dateScope === 'last_week');
                            ?>
                                <a href="<?= htmlspecialchars($pUrl) ?>"
                                   class="px-3 py-1.5 rounded-xl text-xs font-bold transition <?= $isCurrent
                                       ? 'bg-[#29B6F6] text-white shadow-sm'
                                       : 'bg-slate-100 dark:bg-[#1A2232] text-slate-600 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-700' ?>">
                                    <?= $pLabel ?>
                                </a>
                            <?php endforeach; ?>
                            <button type="button" onclick="toggleDashCustomDate()"
                                    class="px-3 py-1.5 rounded-xl text-xs font-bold transition <?= $dateScope === 'custom'
                                        ? 'bg-[#F47F16] text-white shadow-sm'
                                        : 'bg-orange-500/10 text-[#F47F16] hover:bg-[#F47F16] hover:text-white' ?>">
                                Custom Date
                            </button>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <a href="/reports/export-pdf?<?= htmlspecialchars($dashboardExportQuery) ?>" target="_blank"
                               class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-[#F47F16] hover:bg-orange-600 text-white text-xs font-bold shadow-sm transition">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                                Export PDF
                            </a>
                            <a href="/reports/export-csv?<?= htmlspecialchars($dashboardExportQuery) ?>"
                               class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-slate-100 dark:bg-[#1A2232] hover:bg-[#29B6F6] hover:text-white text-slate-700 dark:text-slate-200 text-xs font-bold transition">
                                Export CSV
                            </a>
                        </div>
                    </div>

                    <!-- Always-Visible Custom Date Range & Agent Filter Row -->
                    <form method="GET" action="/" id="dashCustomDateForm" class="flex flex-wrap items-end gap-3 pt-2.5 border-t border-slate-100 dark:border-slate-800">
                        <input type="hidden" name="tab" value="summary">
                        <input type="hidden" name="range" id="dashRangeHidden" value="custom">
                        <div>
                            <label class="block text-[11px] font-bold text-slate-500 dark:text-slate-400 mb-1">From Date</label>
                            <input type="date" name="date_from" value="<?= htmlspecialchars($dateFromValue) ?>"
                                   class="rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-1.5 text-xs font-semibold">
                        </div>
                        <div>
                            <label class="block text-[11px] font-bold text-slate-500 dark:text-slate-400 mb-1">To Date</label>
                            <input type="date" name="date_to" value="<?= htmlspecialchars($dateToValue) ?>"
                                   class="rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-1.5 text-xs font-semibold">
                        </div>
                        <?php if (count($agents) > 1): ?>
                        <div>
                            <label class="block text-[11px] font-bold text-slate-500 dark:text-slate-400 mb-1">Agent / Device</label>
                            <select name="agent_id" class="rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-1.5 text-xs font-semibold">
                                <option value="">All Agents</option>
                                <?php foreach ($agents as $ag): ?>
                                    <option value="<?= (int) $ag['id'] ?>" <?= $agentFilterId === (int) $ag['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ag['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>
                        <button type="submit" class="px-4 py-1.5 rounded-xl bg-[#29B6F6] hover:bg-[#0288D1] text-white text-xs font-bold shadow-sm transition">Apply Date</button>
                        <span class="text-xs text-slate-500 dark:text-slate-400 ml-auto">
                            Showing: <strong class="text-[#1A1D21] dark:text-white"><?= htmlspecialchars($activeWindow['label']) ?></strong> (<?= htmlspecialchars($activeWindow['subtitle']) ?>)
                        </span>
                    </form>
                </div>

                <!-- 1. Executive Call Summary Matrix (Top — Exact 10-Card Layout) + Call Outcome Mix -->
                <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
                    <!-- Left: 10-Card Call Summary Grid -->
                    <div class="lg:col-span-7 rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-5 shadow-sm">
                        <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                            <div>
                                <h2 class="text-base font-extrabold text-[#1A1D21] dark:text-white">Call Summary</h2>
                                <p class="text-xs text-slate-500 dark:text-slate-400">
                                    <?= htmlspecialchars($activeWindow['label']) ?> • <?= htmlspecialchars($activeWindow['subtitle']) ?> • Click any metric to inspect calls
                                </p>
                            </div>
                            <span class="px-2.5 py-1 rounded-lg bg-sky-500/10 text-[#0288D1] dark:text-[#29B6F6] text-xs font-bold">
                                <?= $dashboardMetrics['connect_rate_percent'] ?>% Connected
                            </span>
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <!-- Row 1: Total Calls | Call Duration -->
                            <a href="<?= htmlspecialchars($drillUrl('all')) ?>" class="glass-card p-4 rounded-2xl bg-[#F8FAFC] dark:bg-[#1A2232] border border-slate-200/70 dark:border-slate-700/60 hover:border-[#29B6F6]">
                                <div class="text-2xl font-extrabold text-[#1A1D21] dark:text-white leading-tight"><?= (int) $dashboardMetrics['total_calls'] ?></div>
                                <div class="text-xs font-semibold text-slate-500 dark:text-slate-400 mt-1">Total Calls</div>
                            </a>
                            <a href="<?= htmlspecialchars($drillUrl('connected')) ?>" class="glass-card p-4 rounded-2xl bg-[#F8FAFC] dark:bg-[#1A2232] border border-slate-200/70 dark:border-slate-700/60 hover:border-[#29B6F6]">
                                <div class="text-2xl font-extrabold text-[#1A1D21] dark:text-white leading-tight"><?= htmlspecialchars((string) $dashboardMetrics['call_duration']) ?></div>
                                <div class="text-xs font-semibold text-slate-500 dark:text-slate-400 mt-1">Call Duration</div>
                            </a>

                            <!-- Row 2: Incoming | Incoming Duration -->
                            <a href="<?= htmlspecialchars($drillUrl('incoming')) ?>" class="glass-card p-4 rounded-2xl bg-emerald-50/75 dark:bg-emerald-500/10 border border-emerald-200/80 dark:border-emerald-500/25 hover:border-emerald-500">
                                <div class="text-2xl font-extrabold text-[#1A1D21] dark:text-white leading-tight"><?= (int) $dashboardMetrics['incoming'] ?></div>
                                <div class="text-xs font-bold text-emerald-700 dark:text-emerald-400 mt-1">&#8601; Incoming</div>
                            </a>
                            <a href="<?= htmlspecialchars($drillUrl('incoming')) ?>" class="glass-card p-4 rounded-2xl bg-emerald-50/75 dark:bg-emerald-500/10 border border-emerald-200/80 dark:border-emerald-500/25 hover:border-emerald-500">
                                <div class="text-2xl font-extrabold text-[#1A1D21] dark:text-white leading-tight"><?= htmlspecialchars($dashboardIncomingDur) ?></div>
                                <div class="text-xs font-bold text-emerald-700 dark:text-emerald-400 mt-1">&#8601; Incoming Duration</div>
                            </a>

                            <!-- Row 3: Outgoing | Outgoing Duration -->
                            <a href="<?= htmlspecialchars($drillUrl('outgoing')) ?>" class="glass-card p-4 rounded-2xl bg-orange-50/75 dark:bg-orange-500/10 border border-orange-200/80 dark:border-orange-500/25 hover:border-[#F47F16]">
                                <div class="text-2xl font-extrabold text-[#1A1D21] dark:text-white leading-tight"><?= (int) $dashboardMetrics['outgoing'] ?></div>
                                <div class="text-xs font-bold text-amber-700 dark:text-[#F47F16] mt-1">&#8598; Outgoing</div>
                            </a>
                            <a href="<?= htmlspecialchars($drillUrl('outgoing')) ?>" class="glass-card p-4 rounded-2xl bg-orange-50/75 dark:bg-orange-500/10 border border-orange-200/80 dark:border-orange-500/25 hover:border-[#F47F16]">
                                <div class="text-2xl font-extrabold text-[#1A1D21] dark:text-white leading-tight"><?= htmlspecialchars($dashboardOutgoingDur) ?></div>
                                <div class="text-xs font-bold text-amber-700 dark:text-[#F47F16] mt-1">&#8598; Outgoing Duration</div>
                            </a>

                            <!-- Row 4: Missed | Rejected -->
                            <a href="<?= htmlspecialchars($drillUrl('missed')) ?>" class="glass-card p-4 rounded-2xl bg-rose-50/75 dark:bg-rose-500/10 border border-rose-200/80 dark:border-rose-500/25 hover:border-rose-500">
                                <div class="text-2xl font-extrabold text-[#1A1D21] dark:text-white leading-tight"><?= (int) $dashboardMetrics['missed'] ?></div>
                                <div class="text-xs font-bold text-rose-700 dark:text-rose-400 mt-1">Missed</div>
                            </a>
                            <a href="<?= htmlspecialchars($drillUrl('rejected')) ?>" class="glass-card p-4 rounded-2xl bg-rose-50/75 dark:bg-rose-500/10 border border-rose-200/80 dark:border-rose-500/25 hover:border-rose-500">
                                <div class="text-2xl font-extrabold text-[#1A1D21] dark:text-white leading-tight"><?= (int) $dashboardMetrics['rejected'] ?></div>
                                <div class="text-xs font-bold text-rose-700 dark:text-rose-400 mt-1">Rejected</div>
                            </a>

                            <!-- Row 5: Never Attended | Not Pickup by Client -->
                            <a href="<?= htmlspecialchars($drillUrl('never_attended')) ?>" class="glass-card p-4 rounded-2xl bg-rose-50/75 dark:bg-rose-500/10 border border-rose-200/80 dark:border-rose-500/25 hover:border-rose-500">
                                <div class="text-2xl font-extrabold text-[#1A1D21] dark:text-white leading-tight"><?= (int) $dashboardMetrics['never_attended'] ?></div>
                                <div class="text-xs font-bold text-rose-700 dark:text-rose-400 mt-1">Never Attended</div>
                            </a>
                            <a href="<?= htmlspecialchars($drillUrl('not_pickup')) ?>" class="glass-card p-4 rounded-2xl bg-rose-50/75 dark:bg-rose-500/10 border border-rose-200/80 dark:border-rose-500/25 hover:border-rose-500">
                                <div class="text-2xl font-extrabold text-[#1A1D21] dark:text-white leading-tight"><?= (int) $dashboardMetrics['not_pickup_by_client'] ?></div>
                                <div class="text-xs font-bold text-rose-700 dark:text-rose-400 mt-1">Not Pickup by Client</div>
                            </a>
                        </div>
                    </div>

                    <!-- Right: Selected Period Call Outcome Mix & Productivity KPIs -->
                    <div class="lg:col-span-5 rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-5 shadow-sm flex flex-col justify-between gap-4">
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <h3 class="text-base font-extrabold text-[#1A1D21] dark:text-white">Call Outcome Mix</h3>
                                <span class="text-xs font-semibold text-slate-400"><?= htmlspecialchars($activeWindow['label']) ?></span>
                            </div>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mb-4">Incoming vs Outgoing vs Missed/Rejected</p>
                            <div class="h-52"><canvas id="callMixChart"></canvas></div>
                        </div>

                        <div class="grid grid-cols-3 gap-2.5 pt-3 border-t border-slate-100 dark:border-slate-800 text-center">
                            <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">
                                <p class="text-lg font-extrabold text-[#0288D1] dark:text-[#29B6F6]"><?= (int) $dashboardMetrics['connected_calls'] ?></p>
                                <p class="text-[11px] text-slate-500 dark:text-slate-400 font-semibold">Connected</p>
                            </div>
                            <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">
                                <p class="text-lg font-extrabold text-[#1A1D21] dark:text-white"><?= (int) $dashboardMetrics['unique_clients'] ?></p>
                                <p class="text-[11px] text-slate-500 dark:text-slate-400 font-semibold">Unique Clients</p>
                            </div>
                            <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">
                                <p class="text-sm font-extrabold text-[#F47F16] mt-0.5"><?= htmlspecialchars((string) $dashboardMetrics['working_hours']) ?></p>
                                <p class="text-[11px] text-slate-500 dark:text-slate-400 font-semibold mt-0.5">Working Span</p>
                            </div>
                        </div>

                        <div class="grid grid-cols-3 gap-2 pt-2 border-t border-slate-100 dark:border-slate-800 text-center text-xs">
                            <div><p class="font-bold text-emerald-500"><?= (int) $dashboardMetrics['incoming'] ?></p><p class="text-slate-400">Inbound</p></div>
                            <div><p class="font-bold text-[#F47F16]"><?= (int) $dashboardMetrics['outgoing'] ?></p><p class="text-slate-400">Outbound</p></div>
                            <div><p class="font-bold text-rose-500"><?= (int) ($dashboardMetrics['missed'] + $dashboardMetrics['rejected']) ?></p><p class="text-slate-400">Missed / Rej</p></div>
                        </div>
                    </div>
                </div>

                <!-- 2. Hourly Activity Chart + Dynamic Agent Leaderboard (updates with selected date!) -->
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
                    <div class="lg:col-span-2 rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                        <div class="flex items-center justify-between mb-4">
                            <div>
                                <h3 class="text-base font-bold text-[#1A1D21] dark:text-white">Hourly Call Activity (24h)</h3>
                                <p class="text-xs text-slate-500 dark:text-slate-400">Filtered for <strong><?= htmlspecialchars($activeWindow['label']) ?></strong> (<?= htmlspecialchars($activeWindow['subtitle']) ?>) • Peak hour in Oasis Orange</p>
                            </div>
                        </div>
                        <div class="h-60"><canvas id="dashboardHourlyChart"></canvas></div>
                    </div>

                    <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                        <div class="flex items-center justify-between mb-4">
                            <div>
                                <h3 class="text-base font-bold text-[#1A1D21] dark:text-white">Agent Leaderboard</h3>
                                <p class="text-[11px] text-slate-400"><?= htmlspecialchars($activeWindow['label']) ?> performance</p>
                            </div>
                            <a href="/?tab=agents" class="text-xs font-bold text-[#29B6F6] hover:underline">Manage</a>
                        </div>
                        <div class="space-y-3">
                            <?php foreach ($dashboardAgentLeaderboard as $idx => $ag): ?>
                                <div class="p-3.5 rounded-xl bg-slate-50 dark:bg-[#1A2232] flex items-center justify-between">
                                    <div class="flex items-center gap-3 min-w-0">
                                        <div class="w-8 h-8 rounded-full flex items-center justify-center text-xs font-extrabold <?= $idx === 0 ? 'bg-[#F47F16]/20 text-[#F47F16]' : 'bg-[#29B6F6]/20 text-[#0288D1] dark:text-[#29B6F6]' ?>">
                                            #<?= $idx + 1 ?>
                                        </div>
                                        <div class="min-w-0">
                                            <p class="text-sm font-bold text-[#1A1D21] dark:text-white truncate"><?= htmlspecialchars($ag['name']) ?></p>
                                            <p class="text-[11px] text-slate-500">
                                                <?= (int) $ag['connected'] ?> connected • <?= (int) $ag['missed'] ?> missed
                                            </p>
                                        </div>
                                    </div>
                                    <div class="text-right shrink-0">
                                        <p class="text-sm font-extrabold text-[#0288D1] dark:text-[#29B6F6]"><?= (int) $ag['total_calls'] ?></p>
                                        <p class="text-[11px] text-slate-500"><?= htmlspecialchars(PortalEngine::formatDuration((int) $ag['talk_seconds'])) ?></p>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- 3. Synced Call Stream for Selected Date Range -->
                <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                        <div>
                            <h3 class="text-base font-bold text-[#1A1D21] dark:text-white">Synced Call Details — <?= htmlspecialchars($activeWindow['label']) ?></h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400">
                                Showing latest <?= min(12, count($dashboardCalls)) ?> of <?= count($dashboardCalls) ?> calls for <?= htmlspecialchars($activeWindow['subtitle']) ?>
                            </p>
                        </div>
                        <div class="flex items-center gap-2">
                            <a href="<?= htmlspecialchars($drillUrl('all')) ?>" class="px-3 py-1.5 rounded-lg bg-sky-500/10 text-[#0288D1] dark:text-[#29B6F6] hover:bg-[#29B6F6] hover:text-white text-xs font-bold transition">View All <?= count($dashboardCalls) ?> Calls &rarr;</a>
                            <a href="/reports/export-pdf?<?= htmlspecialchars($dashboardExportQuery) ?>" target="_blank" class="px-3 py-1.5 rounded-lg bg-[#F47F16] hover:bg-orange-600 text-white text-xs font-bold transition">Export PDF</a>
                            <a href="/reports/export-csv?<?= htmlspecialchars($dashboardExportQuery) ?>" class="px-3 py-1.5 rounded-lg bg-slate-100 dark:bg-slate-800 hover:bg-[#29B6F6] hover:text-white text-xs font-semibold transition">Export CSV</a>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left border-collapse text-sm">
                            <thead>
                                <tr class="border-b border-slate-200 dark:border-slate-800 text-[11px] uppercase text-slate-400">
                                    <th class="py-2.5 px-2">Date &amp; Time</th>
                                    <th class="py-2.5 px-2">Caller</th>
                                    <th class="py-2.5 px-2">Type</th>
                                    <th class="py-2.5 px-2">Duration</th>
                                    <th class="py-2.5 px-2">SIM / Agent</th>
                                    <th class="py-2.5 px-2">Note / Tag</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                <?php if (empty($dashboardCalls)): ?>
                                    <tr><td colspan="6" class="py-8 text-center text-slate-400 text-sm">No calls recorded for <?= htmlspecialchars($activeWindow['label']) ?> (<?= htmlspecialchars($activeWindow['subtitle']) ?>).</td></tr>
                                <?php else: ?>
                                    <?php foreach (array_slice($dashboardCalls, 0, 12) as $call):
                                        $cSec = oasisCallTimestampSec($call);
                                    ?>
                                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                            <td class="py-2.5 px-2 text-xs whitespace-nowrap">
                                                <p class="font-semibold text-[#1A1D21] dark:text-white"><?= date('d M Y', $cSec) ?></p>
                                                <p class="text-[11px] text-slate-400"><?= date('H:i:s', $cSec) ?></p>
                                            </td>
                                            <td class="py-2.5 px-2">
                                                <p class="font-semibold text-[#1A1D21] dark:text-white"><?= htmlspecialchars($call['contact_name'] ?: $call['client_phone']) ?></p>
                                                <p class="text-xs text-slate-500"><?= htmlspecialchars($call['client_phone']) ?></p>
                                            </td>
                                            <td class="py-2.5 px-2">
                                                <span class="px-2 py-0.5 rounded-md text-xs font-bold <?= $call['call_type'] === 'INCOMING' ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : ($call['call_type'] === 'OUTGOING' ? 'bg-orange-500/15 text-[#F47F16]' : 'bg-rose-500/15 text-rose-500') ?>">
                                                    <?= htmlspecialchars($call['call_type']) ?>
                                                </span>
                                            </td>
                                            <td class="py-2.5 px-2 text-xs font-semibold whitespace-nowrap"><?= htmlspecialchars(PortalEngine::formatDuration((int) $call['duration_seconds'])) ?></td>
                                            <td class="py-2.5 px-2 text-xs text-slate-500"><?= htmlspecialchars($call['sim_slot_label']) ?> • <?= htmlspecialchars($call['agent_name'] ?: 'Agent') ?></td>
                                            <td class="py-2.5 px-2 text-xs">
                                                <?php if (!empty($call['disposition_tag'])): ?>
                                                    <span class="px-2 py-0.5 rounded bg-sky-500/15 text-[#0288D1] dark:text-[#29B6F6] font-semibold"><?= htmlspecialchars($call['disposition_tag']) ?></span>
                                                <?php endif; ?>
                                                <?php if (!empty($call['note'])): ?>
                                                    <span class="text-slate-500 dark:text-slate-400 ml-1"><?= htmlspecialchars($call['note']) ?></span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- 4. Period Comparison Matrix (Today | Yesterday | Last 7 Days) -->
                <div>
                    <div class="flex items-center justify-between mb-3">
                        <div>
                            <h2 class="text-base font-bold text-[#1A1D21] dark:text-white">Period Comparison Snapshot</h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400">Quick side-by-side overview across Today, Yesterday, and Last 7 Days</p>
                        </div>
                        <a href="/?tab=reports" class="text-xs font-bold text-[#0288D1] dark:text-[#29B6F6] hover:underline">Open Full Reports &rarr;</a>
                    </div>

                    <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
                        <?php foreach ($periodCards as $card):
                            $m = $card['metrics'];
                            $rangeKey = $card['range'];
                            $barClass = $card['accent'] === 'orange' ? 'from-[#F47F16] to-amber-400' : 'from-[#29B6F6] to-cyan-400';
                        ?>
                            <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 shadow-sm overflow-hidden">
                                <div class="h-1.5 bg-gradient-to-r <?= $barClass ?>"></div>
                                <div class="p-5">
                                    <div class="flex items-center justify-between mb-4">
                                        <div>
                                            <h3 class="text-lg font-extrabold text-[#1A1D21] dark:text-white"><?= htmlspecialchars($card['title']) ?></h3>
                                            <p class="text-xs text-slate-500 dark:text-slate-400"><?= htmlspecialchars($card['subtitle']) ?></p>
                                        </div>
                                        <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-xs font-bold text-[#0288D1] dark:text-[#29B6F6]">
                                            <?= $m['connect_rate_percent'] ?>% Connected
                                        </span>
                                    </div>

                                    <div class="grid grid-cols-2 gap-2.5 text-xs">
                                        <a href="/?tab=reports&range=<?= $rangeKey ?>&filter=all" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232] hover:ring-1 hover:ring-[#29B6F6] transition">
                                            <div class="text-base font-extrabold text-[#1A1D21] dark:text-white"><?= $m['total_calls'] ?></div>
                                            <div class="text-slate-500 dark:text-slate-400 font-medium mt-0.5">Total Calls</div>
                                        </a>
                                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">
                                            <div class="text-base font-extrabold text-[#1A1D21] dark:text-white"><?= htmlspecialchars($m['call_duration']) ?></div>
                                            <div class="text-slate-500 dark:text-slate-400 font-medium mt-0.5">Call Duration</div>
                                        </div>
                                        <a href="/?tab=reports&range=<?= $rangeKey ?>&filter=incoming" class="p-3 rounded-xl bg-emerald-500/5 dark:bg-emerald-500/10 border border-emerald-500/15 hover:border-emerald-500/50 transition">
                                            <div class="text-base font-extrabold text-[#1A1D21] dark:text-white"><?= $m['incoming'] ?></div>
                                            <div class="text-emerald-600 dark:text-emerald-400 font-semibold mt-0.5">&#8601; Incoming</div>
                                        </a>
                                        <div class="p-3 rounded-xl bg-emerald-500/5 dark:bg-emerald-500/10 border border-emerald-500/15">
                                            <div class="text-base font-extrabold text-[#1A1D21] dark:text-white"><?= htmlspecialchars(PortalEngine::formatDuration((int) $m['incoming_duration_seconds'])) ?></div>
                                            <div class="text-emerald-600 dark:text-emerald-400 font-semibold mt-0.5">&#8601; Incoming Dur.</div>
                                        </div>
                                        <a href="/?tab=reports&range=<?= $rangeKey ?>&filter=outgoing" class="p-3 rounded-xl bg-orange-500/5 dark:bg-orange-500/10 border border-orange-500/15 hover:border-[#F47F16] transition">
                                            <div class="text-base font-extrabold text-[#1A1D21] dark:text-white"><?= $m['outgoing'] ?></div>
                                            <div class="text-[#F47F16] font-semibold mt-0.5">&#8598; Outgoing</div>
                                        </a>
                                        <div class="p-3 rounded-xl bg-orange-500/5 dark:bg-orange-500/10 border border-orange-500/15">
                                            <div class="text-base font-extrabold text-[#1A1D21] dark:text-white"><?= htmlspecialchars(PortalEngine::formatDuration((int) $m['outgoing_duration_seconds'])) ?></div>
                                            <div class="text-[#F47F16] font-semibold mt-0.5">&#8598; Outgoing Dur.</div>
                                        </div>
                                        <a href="/?tab=reports&range=<?= $rangeKey ?>&filter=missed" class="p-3 rounded-xl bg-rose-500/5 dark:bg-rose-500/10 border border-rose-500/15 hover:border-rose-500 transition">
                                            <div class="text-base font-extrabold text-[#1A1D21] dark:text-white"><?= $m['missed'] ?></div>
                                            <div class="text-rose-600 dark:text-rose-400 font-semibold mt-0.5">Missed</div>
                                        </a>
                                        <a href="/?tab=reports&range=<?= $rangeKey ?>&filter=not_pickup" class="p-3 rounded-xl bg-rose-500/5 dark:bg-rose-500/10 border border-rose-500/15 hover:border-rose-500 transition">
                                            <div class="text-base font-extrabold text-[#1A1D21] dark:text-white"><?= $m['not_pickup_by_client'] ?></div>
                                            <div class="text-rose-500 font-semibold mt-0.5">Not Pickup</div>
                                        </a>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <script>
                    function toggleDashCustomDate() {
                        const f = document.getElementById('dashCustomDateForm');
                        if (f) {
                            f.classList.remove('hidden');
                            f.classList.add('flex');
                        }
                    }
                    const hourlyCtx = document.getElementById('dashboardHourlyChart');
                    if (hourlyCtx) {
                        const labels = Array.from({length: 24}, (_, h) => `${String(h).padStart(2, '0')}h`);
                        const dataPoints = <?= json_encode(array_values($hourlyBuckets)) ?>;
                        const maxVal = Math.max(...dataPoints, 1);
                        new Chart(hourlyCtx, {
                            type: 'bar',
                            data: {
                                labels: labels,
                                datasets: [{
                                    label: 'Calls',
                                    data: dataPoints,
                                    backgroundColor: dataPoints.map(v => (v === maxVal && v > 0) ? '#F47F16' : '#29B6F6'),
                                    borderRadius: 6
                                }]
                            },
                            options: {
                                responsive: true,
                                maintainAspectRatio: false,
                                scales: {
                                    y: { beginAtZero: true, ticks: { precision: 0, color: '#94a3b8' }, grid: { color: 'rgba(148,163,184,0.14)' } },
                                    x: { ticks: { color: '#94a3b8' }, grid: { display: false } }
                                },
                                plugins: { legend: { display: false } }
                            }
                        });
                    }
                    const mixCtx = document.getElementById('callMixChart');
                    if (mixCtx) {
                        new Chart(mixCtx, {
                            type: 'doughnut',
                            data: {
                                labels: ['Incoming', 'Outgoing', 'Missed / Rejected'],
                                datasets: [{
                                    data: [<?= (int) $dashboardMetrics['incoming'] ?>, <?= (int) $dashboardMetrics['outgoing'] ?>, <?= (int) ($dashboardMetrics['missed'] + $dashboardMetrics['rejected']) ?>],
                                    backgroundColor: ['#10B981', '#F47F16', '#EF4444'],
                                    borderWidth: 0
                                }]
                            },
                            options: { responsive: true, maintainAspectRatio: false, cutout: '68%', plugins: { legend: { display: false } } }
                        });
                    }
                </script>

            <?php elseif ($activeTab === 'reports'): ?>
                <!-- Full Searchable, Custom-Date Filterable Reports Tab with Summary & PDF Export -->
                <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6 space-y-5">
                    <form method="GET" action="/" id="reportsFilterForm" class="space-y-3">
                        <input type="hidden" name="tab" value="reports">
                        <input type="hidden" name="filter" value="<?= htmlspecialchars($reportFilter) ?>">

                        <div class="flex flex-wrap items-center gap-3">
                            <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Search caller, phone, agent, disposition, or note..."
                                   class="flex-1 min-w-[220px] rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-4 py-2 text-sm">

                            <select name="range" id="reportRangeSelect" onchange="handleReportRangeChange(this.value)"
                                    class="rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2 text-sm font-semibold">
                                <option value="all" <?= $dateScope === 'all' ? 'selected' : '' ?>>All Time</option>
                                <option value="today" <?= $dateScope === 'today' ? 'selected' : '' ?>>Today</option>
                                <option value="yesterday" <?= $dateScope === 'yesterday' ? 'selected' : '' ?>>Yesterday</option>
                                <option value="last_7_days" <?= in_array($dateScope, ['last_7_days', 'last_week'], true) ? 'selected' : '' ?>>Last 7 Days</option>
                                <option value="this_month" <?= $dateScope === 'this_month' ? 'selected' : '' ?>>This Month</option>
                                <option value="last_30_days" <?= $dateScope === 'last_30_days' ? 'selected' : '' ?>>Last 30 Days</option>
                                <option value="custom" <?= $dateScope === 'custom' ? 'selected' : '' ?>>Custom Date Range</option>
                            </select>

                            <?php if (count($agents) > 1): ?>
                            <select name="agent_id" class="rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2 text-sm font-semibold">
                                <option value="">All Agents</option>
                                <?php foreach ($agents as $ag): ?>
                                    <option value="<?= (int) $ag['id'] ?>" <?= $agentFilterId === (int) $ag['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ag['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php endif; ?>

                            <button type="submit" class="px-4 py-2 rounded-xl bg-[#29B6F6] hover:bg-[#0288D1] text-white text-sm font-bold shadow-sm transition">Apply</button>
                            <a href="/reports/export-pdf?<?= htmlspecialchars($reportExportQuery) ?>" target="_blank"
                               class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-[#1A1D21] dark:bg-[#29B6F6] hover:bg-slate-800 dark:hover:bg-[#0288D1] text-white text-sm font-bold shadow-sm transition">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                                Export PDF
                            </a>
                            <a href="/reports/export-csv?<?= htmlspecialchars($reportExportQuery) ?>"
                               class="px-4 py-2 rounded-xl bg-[#F47F16] hover:bg-orange-600 text-white text-sm font-bold shadow-sm transition">Export CSV</a>
                        </div>

                        <!-- Custom Date Range Pickers -->
                        <div id="reportCustomDateRow" class="<?= $dateScope === 'custom' ? 'flex' : 'hidden' ?> flex-wrap items-center gap-3 p-3.5 rounded-xl bg-slate-50 dark:bg-[#1A2232] border border-slate-200 dark:border-slate-700/70">
                            <span class="text-xs font-extrabold uppercase tracking-wider text-[#F47F16]">Custom Range:</span>
                            <div class="flex items-center gap-2">
                                <label class="text-xs font-semibold text-slate-500">From</label>
                                <input type="date" name="date_from" value="<?= htmlspecialchars($dateFromValue) ?>"
                                       onchange="document.getElementById('reportRangeSelect').value='custom'"
                                       class="rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-3 py-1.5 text-xs font-semibold">
                            </div>
                            <div class="flex items-center gap-2">
                                <label class="text-xs font-semibold text-slate-500">To</label>
                                <input type="date" name="date_to" value="<?= htmlspecialchars($dateToValue) ?>"
                                       onchange="document.getElementById('reportRangeSelect').value='custom'"
                                       class="rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-3 py-1.5 text-xs font-semibold">
                            </div>
                            <button type="submit" class="px-3.5 py-1.5 rounded-lg bg-[#F47F16] hover:bg-orange-600 text-white text-xs font-bold transition">Apply Custom Dates</button>
                        </div>
                    </form>

                    <!-- Live Filtered Report Summary Strip -->
                    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-2.5">
                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232] border border-slate-200/70 dark:border-slate-700/60">
                            <div class="text-lg font-extrabold text-[#1A1D21] dark:text-white"><?= (int) $reportMetrics['total_calls'] ?></div>
                            <div class="text-[11px] font-semibold text-slate-500">Total • <?= htmlspecialchars((string) $reportMetrics['call_duration']) ?></div>
                        </div>
                        <div class="p-3 rounded-xl bg-emerald-50/75 dark:bg-emerald-500/10 border border-emerald-200/80 dark:border-emerald-500/20">
                            <div class="text-lg font-extrabold text-[#1A1D21] dark:text-white"><?= (int) $reportMetrics['incoming'] ?></div>
                            <div class="text-[11px] font-bold text-emerald-700 dark:text-emerald-400">&#8601; Incoming • <?= htmlspecialchars($reportIncomingDur) ?></div>
                        </div>
                        <div class="p-3 rounded-xl bg-orange-50/75 dark:bg-orange-500/10 border border-orange-200/80 dark:border-orange-500/20">
                            <div class="text-lg font-extrabold text-[#1A1D21] dark:text-white"><?= (int) $reportMetrics['outgoing'] ?></div>
                            <div class="text-[11px] font-bold text-amber-700 dark:text-[#F47F16]">&#8598; Outgoing • <?= htmlspecialchars($reportOutgoingDur) ?></div>
                        </div>
                        <div class="p-3 rounded-xl bg-rose-50/75 dark:bg-rose-500/10 border border-rose-200/80 dark:border-rose-500/20">
                            <div class="text-lg font-extrabold text-[#1A1D21] dark:text-white"><?= (int) $reportMetrics['missed'] ?> / <?= (int) $reportMetrics['rejected'] ?></div>
                            <div class="text-[11px] font-bold text-rose-700 dark:text-rose-400">Missed / Rejected</div>
                        </div>
                        <div class="p-3 rounded-xl bg-rose-50/75 dark:bg-rose-500/10 border border-rose-200/80 dark:border-rose-500/20">
                            <div class="text-lg font-extrabold text-[#1A1D21] dark:text-white"><?= (int) $reportMetrics['never_attended'] ?> / <?= (int) $reportMetrics['not_pickup_by_client'] ?></div>
                            <div class="text-[11px] font-bold text-rose-700 dark:text-rose-400">Never Att. / Not Pickup</div>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap gap-2 text-xs">
                            <?php
                            $reportPills = [
                                'all' => 'All Calls',
                                'incoming' => 'Incoming',
                                'outgoing' => 'Outgoing',
                                'missed' => 'Missed',
                                'rejected' => 'Rejected',
                                'never_attended' => 'Never Attended',
                                'not_pickup' => 'Not Pickup by Client',
                                'connected' => 'Connected',
                            ];
                            foreach ($reportPills as $k => $lbl):
                                $pillQuery = oasisBuildQuery([
                                    'tab' => 'reports',
                                    'range' => $dateScope,
                                    'date_from' => $dateScope === 'custom' ? $activeWindow['date_from'] : '',
                                    'date_to' => $dateScope === 'custom' ? $activeWindow['date_to'] : '',
                                    'filter' => $k,
                                    'agent_id' => $agentFilterId,
                                    'q' => $searchQuery,
                                ]);
                            ?>
                                <a href="/?<?= htmlspecialchars($pillQuery) ?>"
                                   class="px-3 py-1.5 rounded-lg font-bold transition <?= $reportFilter === $k
                                       ? 'bg-[#29B6F6] text-white'
                                       : 'bg-slate-100 dark:bg-[#1A2232] text-slate-600 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-700' ?>">
                                    <?= $lbl ?>
                                </a>
                            <?php endforeach; ?>
                        </div>

                        <div class="text-xs text-slate-500 dark:text-slate-400">
                            Period: <strong class="text-[#1A1D21] dark:text-white"><?= htmlspecialchars($activeWindow['label']) ?></strong> (<?= htmlspecialchars($activeWindow['subtitle']) ?>)
                        </div>
                    </div>

                    <?php
                    $displayRows = $showAllReportRows ? $filteredReportRows : array_slice($filteredReportRows, 0, 250);
                    ?>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left border-collapse text-sm">
                            <thead>
                                <tr class="border-b border-slate-200 dark:border-slate-800 text-xs uppercase text-slate-400">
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
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                <?php if (empty($displayRows)): ?>
                                    <tr><td colspan="8" class="py-10 text-center text-slate-400">No calls match your selected date range and filters.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($displayRows as $call):
                                        $cSec = oasisCallTimestampSec($call);
                                    ?>
                                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                            <td class="py-3 px-3 text-xs whitespace-nowrap">
                                                <p class="font-semibold text-[#1A1D21] dark:text-white"><?= date('d M Y', $cSec) ?></p>
                                                <p class="text-[11px] text-slate-400"><?= date('H:i:s', $cSec) ?></p>
                                            </td>
                                            <td class="py-3 px-3">
                                                <p class="font-semibold text-[#1A1D21] dark:text-white"><?= htmlspecialchars($call['contact_name'] ?: $call['client_phone']) ?></p>
                                                <p class="text-xs text-slate-500"><?= htmlspecialchars($call['client_phone']) ?></p>
                                            </td>
                                            <td class="py-3 px-3">
                                                <span class="px-2.5 py-1 rounded-md text-xs font-bold <?= $call['call_type'] === 'INCOMING' ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : ($call['call_type'] === 'OUTGOING' ? 'bg-orange-500/15 text-[#F47F16]' : 'bg-rose-500/15 text-rose-500') ?>">
                                                    <?= htmlspecialchars($call['call_type']) ?>
                                                </span>
                                            </td>
                                            <td class="py-3 px-3 font-medium whitespace-nowrap"><?= htmlspecialchars(PortalEngine::formatDuration((int) $call['duration_seconds'])) ?></td>
                                            <td class="py-3 px-3 text-xs text-slate-500"><?= htmlspecialchars($call['sim_slot_label']) ?> • <?= htmlspecialchars($call['agent_name'] ?: 'Agent') ?></td>
                                            <td class="py-3 px-3 text-xs">
                                                <?php if (!empty($call['disposition_tag'])): ?>
                                                    <span class="px-2 py-0.5 rounded bg-sky-500/15 text-[#0288D1] dark:text-[#29B6F6] font-bold"><?= htmlspecialchars($call['disposition_tag']) ?></span>
                                                <?php endif; ?>
                                                <?php if (!empty($call['note'])): ?>
                                                    <p class="text-slate-500 dark:text-slate-400 mt-0.5"><?= htmlspecialchars($call['note']) ?></p>
                                                <?php endif; ?>
                                            </td>
                                            <td class="py-3 px-3 text-xs font-bold whitespace-nowrap">
                                                <?= (int) $call['is_resolved'] === 1 ? '<span class="text-emerald-500">Resolved</span>' : '<span class="text-rose-500">Never Attended</span>' ?>
                                            </td>
                                            <td class="py-3 px-3 text-xs">
                                                <?php if ((int) $call['is_resolved'] === 0): ?>
                                                    <form method="POST" action="/calls/resolve">
                                                        <input type="hidden" name="normalized_phone" value="<?= htmlspecialchars($call['normalized_phone']) ?>">
                                                        <input type="hidden" name="redirect_tab" value="reports">
                                                        <button type="submit" class="px-2.5 py-1 rounded-lg bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 font-bold hover:bg-emerald-500 hover:text-white transition">Resolve</button>
                                                    </form>
                                                <?php else: ?>
                                                    <span class="text-slate-400">—</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if (count($filteredReportRows) > 0): ?>
                    <div class="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-slate-100 dark:border-slate-800 text-xs text-slate-500">
                        <span>Showing <strong><?= count($displayRows) ?></strong> of <strong><?= count($filteredReportRows) ?></strong> matching calls</span>
                        <?php if (!$showAllReportRows && count($filteredReportRows) > 250):
                            $showAllUrl = '/?' . oasisBuildQuery([
                                'tab' => 'reports',
                                'range' => $dateScope,
                                'date_from' => $dateScope === 'custom' ? $activeWindow['date_from'] : '',
                                'date_to' => $dateScope === 'custom' ? $activeWindow['date_to'] : '',
                                'filter' => $reportFilter,
                                'agent_id' => $agentFilterId,
                                'q' => $searchQuery,
                                'limit' => 'all',
                            ]);
                        ?>
                            <a href="<?= htmlspecialchars($showAllUrl) ?>" class="font-bold text-[#0288D1] dark:text-[#29B6F6] hover:underline">Show all <?= count($filteredReportRows) ?> rows &rarr;</a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <script>
                    function handleReportRangeChange(val) {
                        const row = document.getElementById('reportCustomDateRow');
                        if (!row) return;
                        if (val === 'custom') {
                            row.classList.remove('hidden');
                            row.classList.add('flex');
                        } else {
                            row.classList.add('hidden');
                            row.classList.remove('flex');
                            document.getElementById('reportsFilterForm').submit();
                        }
                    }
                </script>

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
                                            <p class="font-bold text-[#1A1D21] dark:text-white"><?= htmlspecialchars($grp['contact_name'] ?: $grp['client_phone']) ?></p>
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
                                    <?php foreach ($leads as $lead): ?>
                                        <tr>
                                            <td class="py-3 px-2">
                                                <p class="font-bold text-[#1A1D21] dark:text-white"><?= htmlspecialchars($lead['name']) ?></p>
                                                <p class="text-xs text-slate-500"><?= htmlspecialchars($lead['phone_number']) ?></p>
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

                        <div class="mt-5 p-4 rounded-xl bg-sky-500/10 border border-sky-500/20 text-xs space-y-2">
                            <p class="font-bold text-[#0288D1] dark:text-[#29B6F6]">2 Ways to Connect Multiple Phones</p>
                            <p class="text-slate-600 dark:text-slate-300"><strong>Option 1 (Recommended):</strong> Create a labeled slot above for each staff phone and enter its 6-digit code in the Android app.</p>
                            <p class="text-slate-600 dark:text-slate-300"><strong>Option 2 (Quick Pair):</strong> Enter your main code (<span class="font-mono font-bold text-[#F47F16]"><?= htmlspecialchars($primaryPairingCode) ?></span>) on another Android phone — Oasis Calls automatically adds it as a new device on your account (up to <?= (int) $activePlan['max_agents'] ?> phones) without overwriting existing phones.</p>
                            <p class="text-slate-500 dark:text-slate-400 pt-1">Server URL: <code class="font-mono break-all"><?= htmlspecialchars($portalBaseUrl) ?>/</code></p>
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
                                                <p class="font-bold text-[#1A1D21] dark:text-white"><?= htmlspecialchars($ag['name']) ?></p>
                                                <p class="text-xs text-slate-500"><?= htmlspecialchars($ag['phone_number'] ?: '—') ?></p>
                                            </td>
                                            <td class="py-3 px-2">
                                                <span class="px-3 py-1 rounded-lg bg-orange-500/15 border border-orange-500/30 font-mono font-extrabold text-[#F47F16] tracking-widest"><?= htmlspecialchars($ag['pairing_code']) ?></span>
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
                                                <div class="flex items-center gap-1.5">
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
                                <a href="/api/v1/external/calls?api_key=<?= urlencode($activeApiKeyPreview) ?>&limit=10" target="_blank" class="text-[#29B6F6] hover:underline font-semibold">Try Live JSON &nearr;</a>
                            </div>
                            <p class="text-slate-400">Pull synced calls with filters (<code>call_type</code>, <code>phone</code>, <code>from</code>, <code>to</code>, <code>unresolved_only</code>, <code>limit</code>).</p>
                            <pre class="bg-slate-950 p-3 rounded-lg overflow-x-auto text-[11px] text-sky-300">curl -H "X-API-Key: <?= htmlspecialchars($activeApiKeyPreview) ?>" \
  "<?= htmlspecialchars($portalBaseUrl) ?>/api/v1/external/calls?limit=50"</pre>
                        </div>

                        <div class="p-4 rounded-xl bg-slate-900 text-slate-100 space-y-2">
                            <div class="flex items-center justify-between">
                                <span class="px-2 py-0.5 rounded bg-emerald-500/20 text-emerald-400 font-mono font-bold">GET /api/v1/external/reports/summary</span>
                                <a href="/api/v1/external/reports/summary?api_key=<?= urlencode($activeApiKeyPreview) ?>" target="_blank" class="text-[#29B6F6] hover:underline font-semibold">Try Live JSON &nearr;</a>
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

            <?php elseif ($activeTab === 'ios_dialer'): ?>
                <?php renderOasisIosDialerTab($currentUser, $leads, $allCalls, $neverAttendedGroups); ?>

            <?php elseif ($activeTab === 'superadmin'): ?>
                <?php renderOasisSuperAdminTab($engine, $currentUser, $plans); ?>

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

    <!-- Native-Style iOS / Mobile Bottom Tab Bar -->
    <nav class="lg:hidden fixed bottom-0 inset-x-0 z-30 bg-white/95 dark:bg-[#111827]/95 backdrop-blur border-t border-slate-200 dark:border-slate-800 px-2 pt-1.5 pb-[max(0.5rem,env(safe-area-inset-bottom))]">
        <div class="grid grid-cols-5 gap-1 text-center text-[10px] font-bold">
            <a href="/?tab=summary" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'summary' ? 'text-[#0288D1] dark:text-[#29B6F6] bg-sky-500/10' : 'text-slate-500 dark:text-slate-400' ?>">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/></svg>
                <span>Dashboard</span>
            </a>
            <a href="/?tab=ios_dialer" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'ios_dialer' ? 'text-[#F47F16] bg-orange-500/10' : 'text-slate-500 dark:text-slate-400' ?>">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M22 16.92v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07 19.5 19.5 0 01-6-6 19.79 19.79 0 01-3.07-8.67A2 2 0 014.11 2h3a2 2 0 012 1.72 12.84 12.84 0 00.7 2.81 2 2 0 01-.45 2.11L8.09 9.91a16 16 0 006 6l1.27-1.27a2 2 0 012.11-.45 12.84 12.84 0 002.81.7A2 2 0 0122 16.92z"/></svg>
                <span>Dialer</span>
            </a>
            <a href="/?tab=reports" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'reports' ? 'text-[#0288D1] dark:text-[#29B6F6] bg-sky-500/10' : 'text-slate-500 dark:text-slate-400' ?>">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>
                <span>Reports</span>
            </a>
            <a href="/?tab=missed" class="relative py-1.5 rounded-xl flex flex-col items-center gap-0.5 <?= $activeTab === 'missed' ? 'text-rose-500 bg-rose-500/10' : 'text-slate-500 dark:text-slate-400' ?>">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M10.68 13.31a16 16 0 003.41 2.6l1.27-1.27a2 2 0 012.11-.45 12.84 12.84 0 002.81.7 2 2 0 011.72 2v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07"/><line x1="22" y1="2" x2="2" y2="22"/></svg>
                <?php if ($unattendedMissedCount > 0): ?>
                    <span class="absolute top-0.5 right-3 px-1.5 py-0.2 rounded-full bg-rose-500 text-white text-[9px] font-extrabold"><?= $unattendedMissedCount ?></span>
                <?php endif; ?>
                <span>Missed</span>
            </a>
            <button type="button" onclick="toggleMobileMoreSheet()" class="py-1.5 rounded-xl flex flex-col items-center gap-0.5 text-slate-500 dark:text-slate-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="1.5"/><circle cx="19" cy="12" r="1.5"/><circle cx="5" cy="12" r="1.5"/></svg>
                <span>More</span>
            </button>
        </div>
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
                <a href="/?tab=api" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">ERP / Ops API</a>
                <a href="/?tab=billing" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">Subscription Plans</a>
                <a href="/?tab=users" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">Team Users</a>
                <a href="/?tab=settings" class="p-3 rounded-xl bg-slate-50 dark:bg-[#1A2232]">Settings</a>
                <?php if ($isSuperAdmin): ?>
                    <a href="/?tab=superadmin" class="col-span-2 p-3 rounded-xl bg-orange-500/15 text-[#F47F16]">Super Admin Control Center</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script>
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
        function dismissIosInstallBanner() {
            localStorage.setItem('oasis_ios_install_dismissed', '1');
            document.getElementById('iosInstallBanner')?.classList.add('hidden');
        }
        (function initOasisPwa() {
            if ('serviceWorker' in navigator) {
                navigator.serviceWorker.register('/sw.js').catch(() => {});
            }
            const isIos = /iphone|ipad|ipod/i.test(navigator.userAgent);
            const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
            if (isIos && !isStandalone && localStorage.getItem('oasis_ios_install_dismissed') !== '1') {
                document.getElementById('iosInstallBanner')?.classList.remove('hidden');
            }
        })();
    </script>
</body>
</html>
