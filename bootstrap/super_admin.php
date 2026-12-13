<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

function oasisIsSuperAdmin(?array $user): bool
{
    if (!$user) {
        return false;
    }
    if ((int) ($user['is_super_admin'] ?? 0) === 1) {
        return true;
    }
    $email = strtolower(trim((string) ($user['email'] ?? '')));
    if ($email === 'admin@oasistech.co.tz') {
        return true;
    }
    $envEmails = trim((string) (getenv('SUPER_ADMIN_EMAILS') ?: ''));
    if ($envEmails !== '') {
        foreach (explode(',', $envEmails) as $e) {
            if ($email !== '' && $email === strtolower(trim($e))) {
                return true;
            }
        }
    }
    return false;
}

function oasisIsSuperAdminTab(string $tab): bool
{
    return in_array($tab, ['sa_overview', 'sa_accounts', 'sa_users', 'sa_plans', 'sa_customers', 'sa_gateways', 'sa_debug', 'superadmin'], true);
}

/**
 * Handle all POST /superadmin/* routes securely.
 */
function handleOasisSuperAdminActions(PortalEngine $engine, array $currentUser, string $method, string $uri): void
{
    if (strpos($uri, '/superadmin/') !== 0) {
        return;
    }

    if (!oasisIsSuperAdmin($currentUser)) {
        $_SESSION['flash_error'] = 'Access denied. Super Admin privileges are required.';
        header('Location: /?tab=summary');
        exit;
    }

    $returnTab = trim((string) ($_POST['return_tab'] ?? 'sa_overview'));
    if (!oasisIsSuperAdminTab($returnTab)) {
        $returnTab = 'sa_overview';
    }

    if ($method === 'GET' && $uri === '/superadmin/debug/export') {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="oasis_system_diagnostics_' . gmdate('Ymd_His') . '.json"');
        $health = function_exists('oasisCollectSystemHealth') ? oasisCollectSystemHealth($engine) : ['error' => 'debug_monitor not loaded'];
        $recentLogs = $engine->pdo->query("SELECT * FROM system_debug_logs ORDER BY id DESC LIMIT 100")->fetchAll();
        echo json_encode([
            'exported_at_utc' => gmdate('c'),
            'health' => $health,
            'recent_logs' => $recentLogs,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($method === 'GET' && $uri === '/superadmin/gateways/export-history') {
        if (function_exists('oasisExportSuperAdminMessageHistoryCsv')) {
            oasisExportSuperAdminMessageHistoryCsv($engine->pdo);
        }
        exit;
    }

    if ($method !== 'POST') {
        header('Location: /?tab=' . urlencode($returnTab));
        exit;
    }

    $pdo = $engine->pdo;
    $now = gmdate('Y-m-d H:i:s');

    // 1. Update Subscription Plan Prices & Limits
    if ($uri === '/superadmin/plans/update') {
        $code = strtolower(trim((string) ($_POST['plan_code'] ?? '')));
        if (!in_array($code, ['starter', 'growth', 'enterprise'], true)) {
            $_SESSION['flash_error'] = 'Invalid subscription plan code.';
            header('Location: /?tab=sa_plans');
            exit;
        }

        $name = trim((string) ($_POST['name'] ?? ucfirst($code)));
        $tagline = trim((string) ($_POST['tagline'] ?? ''));
        $badge = trim((string) ($_POST['badge'] ?? ''));
        $monthlyTzs = max(0, (float) ($_POST['monthly_tzs'] ?? 0));
        $annualTzs = max(0, (float) ($_POST['annual_tzs'] ?? 0));
        $monthlyKes = max(0, (float) ($_POST['monthly_kes'] ?? 0));
        $annualKes = max(0, (float) ($_POST['annual_kes'] ?? 0));
        $monthlyUsd = max(0, (float) ($_POST['monthly_usd'] ?? 0));
        $annualUsd = max(0, (float) ($_POST['annual_usd'] ?? 0));
        $maxAgents = max(1, (int) ($_POST['max_agents'] ?? 2));
        $maxApiKeys = max(1, (int) ($_POST['max_api_keys'] ?? 1));
        $retentionDays = max(7, (int) ($_POST['retention_days'] ?? 30));

        $pdo->prepare("
            INSERT INTO subscription_plans (
                code, name, tagline, monthly_tzs, annual_tzs, monthly_usd, annual_usd,
                monthly_kes, annual_kes, max_agents, max_api_keys, retention_days, badge, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(code) DO UPDATE SET
                name = excluded.name,
                tagline = excluded.tagline,
                monthly_tzs = excluded.monthly_tzs,
                annual_tzs = excluded.annual_tzs,
                monthly_usd = excluded.monthly_usd,
                annual_usd = excluded.annual_usd,
                monthly_kes = excluded.monthly_kes,
                annual_kes = excluded.annual_kes,
                max_agents = excluded.max_agents,
                max_api_keys = excluded.max_api_keys,
                retention_days = excluded.retention_days,
                badge = excluded.badge,
                updated_at = excluded.updated_at
        ")->execute([
            $code, $name ?: ucfirst($code), $tagline,
            $monthlyTzs, $annualTzs, $monthlyUsd, $annualUsd,
            $monthlyKes, $annualKes, $maxAgents, $maxApiKeys, $retentionDays, $badge, $now,
        ]);

        $_SESSION['flash_status'] = "Saved '{$name}' plan pricing (TZS " . number_format($monthlyTzs) . "/mo, up to {$maxAgents} phones).";
        header('Location: /?tab=sa_plans');
        exit;
    }

    // 2. Activate / Deactivate Client Organization Account
    if ($uri === '/superadmin/tenants/toggle') {
        $targetTenantId = (int) ($_POST['tenant_id'] ?? 0);
        if ($targetTenantId <= 0) {
            header('Location: /?tab=sa_accounts');
            exit;
        }
        if ($targetTenantId === (int) $currentUser['tenant_id']) {
            $_SESSION['flash_error'] = 'You cannot deactivate your own active Super Admin organization.';
            header('Location: /?tab=sa_accounts');
            exit;
        }
        $stmt = $pdo->prepare("SELECT id, name, COALESCE(is_active, 1) AS is_active FROM tenants WHERE id = ? LIMIT 1");
        $stmt->execute([$targetTenantId]);
        $targetTenant = $stmt->fetch();
        if ($targetTenant) {
            $newState = ((int) $targetTenant['is_active'] === 1) ? 0 : 1;
            $pdo->prepare("UPDATE tenants SET is_active = ?, updated_at = ? WHERE id = ?")
                ->execute([$newState, $now, $targetTenantId]);
            if ($newState === 0 && function_exists('oasisRevokeTenantRememberTokens')) {
                oasisRevokeTenantRememberTokens($pdo, $targetTenantId);
            }
            $verb = $newState === 1 ? 'Activated' : 'Deactivated';
            $_SESSION['flash_status'] = "{$verb} account '{$targetTenant['name']}'.";
        }
        header('Location: /?tab=sa_accounts');
        exit;
    }

    // 3. Super Admin Change Client Plan
    if ($uri === '/superadmin/tenants/plan') {
        $targetTenantId = (int) ($_POST['tenant_id'] ?? 0);
        $planCode = strtolower(trim((string) ($_POST['plan_code'] ?? 'growth')));
        if ($targetTenantId > 0 && in_array($planCode, ['starter', 'growth', 'enterprise'], true)) {
            $pdo->prepare("UPDATE tenants SET plan_code = ?, updated_at = ? WHERE id = ?")
                ->execute([$planCode, $now, $targetTenantId]);
            $_SESSION['flash_status'] = 'Updated organization plan to ' . ucfirst($planCode) . '.';
        }
        header('Location: /?tab=sa_accounts');
        exit;
    }

    // 4. Reset Password for Any Client User
    if ($uri === '/superadmin/users/reset-password') {
        $targetUserId = (int) ($_POST['user_id'] ?? 0);
        $customPassword = trim((string) ($_POST['new_password'] ?? ''));

        if ($targetUserId <= 0) {
            $_SESSION['flash_error'] = 'Select a valid user to reset password.';
            header('Location: /?tab=sa_users');
            exit;
        }

        $stmt = $pdo->prepare("
            SELECT u.id, u.name, u.email, t.name AS tenant_name
            FROM portal_users u
            JOIN tenants t ON t.id = u.tenant_id
            WHERE u.id = ?
            LIMIT 1
        ");
        $stmt->execute([$targetUserId]);
        $targetUser = $stmt->fetch();
        if (!$targetUser) {
            $_SESSION['flash_error'] = 'Client user not found.';
            header('Location: /?tab=sa_users');
            exit;
        }

        if ($customPassword !== '' && strlen($customPassword) < 6) {
            $_SESSION['flash_error'] = 'Custom password must be at least 6 characters (or leave blank to auto-generate).';
            header('Location: /?tab=sa_users');
            exit;
        }

        if ($customPassword === '') {
            $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
            $gen = 'Oasis@';
            for ($i = 0; $i < 6; $i++) {
                $gen .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $newPassword = $gen;
        } else {
            $newPassword = $customPassword;
        }

        $pdo->prepare("UPDATE portal_users SET password_hash = ?, updated_at = ? WHERE id = ?")
            ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $now, $targetUserId]);
        if (function_exists('oasisRevokeAllUserRememberTokens')) {
            oasisRevokeAllUserRememberTokens($pdo, $targetUserId);
        }

        $_SESSION['superadmin_reset_result'] = [
            'name' => $targetUser['name'],
            'email' => $targetUser['email'],
            'tenant' => $targetUser['tenant_name'],
            'password' => $newPassword,
        ];
        $_SESSION['flash_status'] = "Password reset for {$targetUser['email']}.";
        header('Location: /?tab=sa_users');
        exit;
    }

    // 5. Enable / Disable Client User
    if ($uri === '/superadmin/users/toggle-active') {
        $targetUserId = (int) ($_POST['user_id'] ?? 0);
        if ($targetUserId > 0 && $targetUserId !== (int) $currentUser['id']) {
            $pdo->prepare("UPDATE portal_users SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END, updated_at = ? WHERE id = ?")
                ->execute([$now, $targetUserId]);
            if (function_exists('oasisRevokeAllUserRememberTokens')) {
                oasisRevokeAllUserRememberTokens($pdo, $targetUserId);
            }
            $_SESSION['flash_status'] = 'Updated user login access.';
        }
        header('Location: /?tab=sa_users');
        exit;
    }

    // 6. Grant / Revoke Super Admin Role
    if ($uri === '/superadmin/users/toggle-superadmin') {
        $targetUserId = (int) ($_POST['user_id'] ?? 0);
        if ($targetUserId > 0 && $targetUserId !== (int) $currentUser['id']) {
            $pdo->prepare("UPDATE portal_users SET is_super_admin = CASE WHEN is_super_admin = 1 THEN 0 ELSE 1 END, updated_at = ? WHERE id = ?")
                ->execute([$now, $targetUserId]);
            $_SESSION['flash_status'] = 'Updated Super Admin permission.';
        }
        header('Location: /?tab=sa_users');
        exit;
    }

    // 7. Platform Messaging Gateways (OasisTech BulkSMS & Ghala WhatsApp API)
    if (str_starts_with($uri, '/superadmin/gateways/') && function_exists('handleOasisSuperAdminGatewayActions')) {
        handleOasisSuperAdminGatewayActions($engine, $currentUser, $method, $uri);
    }

    // 7b. Customer Lifecycle, Trials, Invoices, Payment Reminders & Holiday Broadcasts
    if (str_starts_with($uri, '/superadmin/lifecycle/') && function_exists('handleOasisSuperAdminLifecycleActions')) {
        handleOasisSuperAdminLifecycleActions($engine, $currentUser, $method, $uri);
    }

    // 8. Debug Mode & System Health Actions
    if ($uri === '/superadmin/debug/toggle-mode') {
        if (function_exists('oasisIsDebugModeEnabled') && function_exists('oasisSetDebugMode')) {
            $next = !oasisIsDebugModeEnabled($pdo);
            oasisSetDebugMode($pdo, $next, (int) $currentUser['id']);
            $_SESSION['flash_status'] = $next
                ? 'Verbose Debug Mode is now ON. Incoming API, sync, and recording events will be logged.'
                : 'Verbose Debug Mode is now OFF. Critical errors remain automatically logged.';
        }
        header('Location: /?tab=sa_debug');
        exit;
    }

    if ($uri === '/superadmin/debug/self-test') {
        if (function_exists('oasisRunHealthSelfTest')) {
            $_SESSION['superadmin_self_test'] = oasisRunHealthSelfTest($engine, (int) $currentUser['id']);
            $_SESSION['flash_status'] = 'System Health Self-Test completed.';
        }
        header('Location: /?tab=sa_debug');
        exit;
    }

    if ($uri === '/superadmin/debug/clear-logs') {
        $pdo->exec("DELETE FROM system_debug_logs");
        $_SESSION['flash_status'] = 'Cleared all system debug logs.';
        header('Location: /?tab=sa_debug');
        exit;
    }

    if ($uri === '/superadmin/debug/clear-rate-limits') {
        $pdo->exec("DELETE FROM security_rate_limits");
        if (function_exists('oasisDebugLog')) {
            oasisDebugLog($pdo, 'INFO', 'security', 'Super Admin cleared all active rate-limit buckets.', [], null, (int) $currentUser['id'], true);
        }
        $_SESSION['flash_status'] = 'Cleared all active rate-limit blocks.';
        header('Location: /?tab=sa_debug');
        exit;
    }

    header('Location: /?tab=sa_overview');
    exit;
}

/**
 * Render the Google-Clean Super Admin Platform Console (Overview & Revenue | Accounts | Users | Plans).
 */
function renderOasisSuperAdminSection(PortalEngine $engine, array $currentUser, array $plans, string $activeTab): void
{
    if (!oasisIsSuperAdmin($currentUser)) {
        echo '<div class="rounded-xl bg-rose-50 dark:bg-rose-500/10 border border-rose-200 dark:border-rose-500/30 p-5 text-sm text-rose-700 dark:text-rose-300 font-medium">Access denied. Super Admin privileges are required.</div>';
        return;
    }

    $section = ($activeTab === 'superadmin') ? 'sa_overview' : $activeTab;
    $pdo = $engine->pdo;
    $saCsrf = function_exists('oasisCsrfToken') ? oasisCsrfToken() : '';
    $resetResult = $_SESSION['superadmin_reset_result'] ?? null;
    unset($_SESSION['superadmin_reset_result']);

    $allTenants = $pdo->query("
        SELECT t.*,
               COALESCE(t.is_active, 1) AS is_active,
               (SELECT COUNT(*) FROM portal_users u WHERE u.tenant_id = t.id) AS users_count,
               (SELECT COUNT(*) FROM agents a WHERE a.tenant_id = t.id) AS agents_count,
               (SELECT COUNT(*) FROM agents a WHERE a.tenant_id = t.id AND a.device_uuid IS NOT NULL AND a.device_uuid != '') AS paired_phones_count,
               (SELECT COUNT(*) FROM call_logs c WHERE c.tenant_id = t.id) AS calls_count,
               (SELECT MAX(a.last_sync_at) FROM agents a WHERE a.tenant_id = t.id) AS last_device_sync
        FROM tenants t
        ORDER BY t.id DESC
    ")->fetchAll();

    $allUsers = $pdo->query("
        SELECT u.id, u.tenant_id, u.name, u.email, u.role, u.is_active, COALESCE(u.is_super_admin, 0) AS is_super_admin,
               u.last_login_at, u.created_at, t.name AS tenant_name, COALESCE(t.is_active, 1) AS tenant_is_active
        FROM portal_users u
        JOIN tenants t ON t.id = u.tenant_id
        ORDER BY u.id DESC
    ")->fetchAll();

    $recentInvoices = $pdo->query("
        SELECT inv.*, t.name AS tenant_name
        FROM subscription_invoices inv
        LEFT JOIN tenants t ON t.id = inv.tenant_id
        ORDER BY inv.id DESC
        LIMIT 20
    ")->fetchAll();

    // Compute real Platform Revenue & MRR metrics
    $mrrTzs = 0.0;
    $activeOrgs = 0;
    $suspendedOrgs = 0;
    $totalPairedPhones = 0;
    $totalPlatformCalls = 0;
    $planStats = [
        'starter' => ['count' => 0, 'mrr_tzs' => 0.0],
        'growth' => ['count' => 0, 'mrr_tzs' => 0.0],
        'enterprise' => ['count' => 0, 'mrr_tzs' => 0.0],
    ];

    foreach ($allTenants as $t) {
        $isAct = ((int) $t['is_active'] === 1);
        $isInternalOwnerOrg = strtolower((string) ($t['slug'] ?? '')) === 'oasis-technologies';
        $pCode = strtolower((string) ($t['plan_code'] ?? 'starter'));
        if (!isset($plans[$pCode])) {
            $pCode = 'starter';
        }
        $cycle = strtolower((string) ($t['billing_cycle'] ?? 'monthly'));
        $planPriceTzs = ($cycle === 'annual')
            ? (float) ($plans[$pCode]['annual_tzs'] ?? 0)
            : (float) ($plans[$pCode]['monthly_tzs'] ?? 0);

        $totalPairedPhones += (int) $t['paired_phones_count'];
        $totalPlatformCalls += (int) $t['calls_count'];

        if ($isAct) {
            $activeOrgs++;
            if (!$isInternalOwnerOrg) {
                $mrrTzs += $planPriceTzs;
                if (isset($planStats[$pCode])) {
                    $planStats[$pCode]['count']++;
                    $planStats[$pCode]['mrr_tzs'] += $planPriceTzs;
                }
            }
        } else {
            $suspendedOrgs++;
        }
    }

    $collectedTzs = 0.0;
    foreach ($recentInvoices as $inv) {
        if (strtoupper((string) ($inv['status'] ?? '')) === 'PAID') {
            $cur = strtoupper((string) ($inv['currency'] ?? 'TZS'));
            $amt = (float) ($inv['amount_local'] ?? 0);
            if ($amt <= 0) {
                $amt = (float) ($inv['amount_usd'] ?? 0) * 2600;
            }
            if ($cur === 'USD') {
                $amt = (float) ($inv['amount_usd'] ?? 0) * 2600;
            } elseif ($cur === 'KES') {
                $amt = $amt * 20;
            }
            $collectedTzs += $amt;
        }
    }

    // Platform 7-day call activity trend for Super Admin Chart
    $saDayKeys = [];
    $saDayLabels = [];
    $saDayCounts = [];
    $saDayIndex = [];
    for ($d = 6; $d >= 0; $d--) {
        $dayTs = strtotime("-{$d} days");
        $key = date('Y-m-d', $dayTs);
        $saDayIndex[$key] = count($saDayKeys);
        $saDayKeys[] = $key;
        $saDayLabels[] = date('D d', $dayTs);
        $saDayCounts[] = 0;
    }
    $sevenDaysAgoSec = strtotime('-6 days 00:00:00');
    $sevenDaysAgoMs = $sevenDaysAgoSec * 1000;
    $stmtTrend = $pdo->prepare("
        SELECT call_timestamp
        FROM call_logs
        WHERE (call_timestamp > 9999999999 AND call_timestamp >= ?)
           OR (call_timestamp <= 9999999999 AND call_timestamp >= ?)
    ");
    $stmtTrend->execute([$sevenDaysAgoMs, $sevenDaysAgoSec]);
    foreach ($stmtTrend->fetchAll() as $row) {
        $rawTs = (int) ($row['call_timestamp'] ?? 0);
        $sec = $rawTs > 9999999999 ? (int) floor($rawTs / 1000) : $rawTs;
        $k = date('Y-m-d', $sec);
        if (isset($saDayIndex[$k])) {
            $saDayCounts[$saDayIndex[$k]]++;
        }
    }
    $saSevenDayTotal = array_sum($saDayCounts);

    // Plan distribution (all active accounts including owner org so chart always reflects active orgs cleanly)
    $saPlanAccountCounts = ['starter' => 0, 'growth' => 0, 'enterprise' => 0];
    foreach ($allTenants as $t) {
        if ((int) $t['is_active'] === 1) {
            $pc = strtolower((string) ($t['plan_code'] ?? 'starter'));
            if (!isset($saPlanAccountCounts[$pc])) {
                $pc = 'starter';
            }
            $saPlanAccountCounts[$pc]++;
        }
    }
    ?>

    <!-- Copyable Password Reset Confirmation (shown whenever Super Admin resets a password) -->
    <?php if (is_array($resetResult)): ?>
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-500/10 border border-emerald-200 dark:border-emerald-500/30 p-4 flex flex-wrap items-center justify-between gap-4">
            <div>
                <p class="text-xs font-semibold text-emerald-700 dark:text-emerald-400">New temporary password ready</p>
                <p class="text-sm font-medium text-[#202124] dark:text-white mt-0.5">
                    <?= htmlspecialchars((string) $resetResult['name']) ?> (<?= htmlspecialchars((string) $resetResult['email']) ?>) — <?= htmlspecialchars((string) $resetResult['tenant']) ?>
                </p>
            </div>
            <div class="flex items-center gap-2">
                <code id="saNewPwdCode" class="px-3.5 py-1.5 rounded-lg bg-white dark:bg-[#13161B] border border-emerald-300 dark:border-emerald-500/40 font-mono text-sm font-bold text-[#202124] dark:text-white select-all"><?= htmlspecialchars((string) $resetResult['password']) ?></code>
                <button type="button" onclick="navigator.clipboard && navigator.clipboard.writeText(document.getElementById('saNewPwdCode').textContent); this.textContent='Copied';"
                        class="px-3 py-1.5 rounded-lg bg-[#1A73E8] hover:bg-blue-700 text-white text-xs font-medium transition">Copy</button>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($section === 'sa_overview'): ?>
        <!-- SUPER ADMIN OVERVIEW & REVENUE -->
        <div class="space-y-6">
            <!-- 4 Clean Google-Style Headline Metrics -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-5">
                    <p class="text-xs font-medium text-[#5F6368] dark:text-slate-400">Est. Monthly Revenue (MRR)</p>
                    <p class="text-2xl font-semibold text-[#202124] dark:text-white mt-2 tracking-tight">TZS <?= number_format($mrrTzs) ?></p>
                    <p class="text-xs text-emerald-600 dark:text-emerald-400 mt-1.5"><?= $activeOrgs ?> active subscription<?= $activeOrgs === 1 ? '' : 's' ?></p>
                </div>

                <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-5">
                    <p class="text-xs font-medium text-[#5F6368] dark:text-slate-400">Collected Invoices</p>
                    <p class="text-2xl font-semibold text-[#202124] dark:text-white mt-2 tracking-tight">TZS <?= number_format($collectedTzs) ?></p>
                    <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-1.5"><?= count($recentInvoices) ?> invoice record<?= count($recentInvoices) === 1 ? '' : 's' ?></p>
                </div>

                <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-5">
                    <p class="text-xs font-medium text-[#5F6368] dark:text-slate-400">Total Users</p>
                    <p class="text-2xl font-semibold text-[#202124] dark:text-white mt-2 tracking-tight"><?= count($allUsers) ?></p>
                    <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-1.5">Across <?= count($allTenants) ?> organization<?= count($allTenants) === 1 ? '' : 's' ?><?= $suspendedOrgs > 0 ? " ({$suspendedOrgs} suspended)" : '' ?></p>
                </div>

                <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-5">
                    <p class="text-xs font-medium text-[#5F6368] dark:text-slate-400">Connected Phones</p>
                    <p class="text-2xl font-semibold text-[#202124] dark:text-white mt-2 tracking-tight"><?= $totalPairedPhones ?></p>
                    <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-1.5"><?= number_format($totalPlatformCalls) ?> total calls synced</p>
                </div>
            </div>

            <!-- Platform Charts Row (Clean Google Workspace Style) -->
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
                <div class="lg:col-span-2 rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-5">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h2 class="text-sm font-semibold text-[#202124] dark:text-white">Platform Synced Calls</h2>
                            <p class="text-xs text-[#5F6368] dark:text-slate-400">Last 7 days across all client organizations</p>
                        </div>
                        <span class="px-2.5 py-1 rounded-full bg-[#E8F0FE] dark:bg-[#1A73E8]/20 text-[#1967D2] dark:text-[#8AB4F8] text-xs font-medium">
                            <?= number_format($saSevenDayTotal) ?> calls
                        </span>
                    </div>
                    <div class="h-56">
                        <canvas id="saPlatformCallsChart"></canvas>
                    </div>
                </div>

                <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-5 flex flex-col justify-between">
                    <div>
                        <h2 class="text-sm font-semibold text-[#202124] dark:text-white">Accounts by Plan</h2>
                        <p class="text-xs text-[#5F6368] dark:text-slate-400">Active organizations distribution</p>
                    </div>
                    <div class="h-44 my-2 flex items-center justify-center">
                        <canvas id="saPlanMixChart"></canvas>
                    </div>
                    <div class="grid grid-cols-3 gap-2 pt-2 border-t border-[#F1F3F4] dark:border-[#2D333E] text-center text-xs">
                        <div>
                            <p class="font-semibold text-[#1A73E8]"><?= (int) $saPlanAccountCounts['starter'] ?></p>
                            <p class="text-[11px] text-[#5F6368] dark:text-slate-400">Starter</p>
                        </div>
                        <div>
                            <p class="font-semibold text-[#F47F16]"><?= (int) $saPlanAccountCounts['growth'] ?></p>
                            <p class="text-[11px] text-[#5F6368] dark:text-slate-400">Growth</p>
                        </div>
                        <div>
                            <p class="font-semibold text-emerald-600 dark:text-emerald-400"><?= (int) $saPlanAccountCounts['enterprise'] ?></p>
                            <p class="text-[11px] text-[#5F6368] dark:text-slate-400">Enterprise</p>
                        </div>
                    </div>
                </div>
            </div>

            <script>
                (function initSuperAdminCharts() {
                    if (typeof Chart === 'undefined') return;
                    const isDark = document.documentElement.classList.contains('dark');
                    const gridColor = isDark ? 'rgba(148,163,184,0.12)' : 'rgba(95,99,104,0.10)';
                    const tickColor = isDark ? '#94A3B8' : '#5F6368';

                    const callsCanvas = document.getElementById('saPlatformCallsChart');
                    if (callsCanvas) {
                        const labels = <?= json_encode($saDayLabels) ?>;
                        const data = <?= json_encode($saDayCounts) ?>;
                        const maxVal = Math.max(...data, 0);
                        const colors = data.map(v => (v > 0 && v === maxVal) ? '#F47F16' : '#1A73E8');

                        new Chart(callsCanvas, {
                            type: 'bar',
                            data: {
                                labels,
                                datasets: [{
                                    label: 'Synced Calls',
                                    data,
                                    backgroundColor: colors,
                                    borderRadius: 6,
                                    maxBarThickness: 36,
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
                                        cornerRadius: 8,
                                    }
                                },
                                scales: {
                                    x: { grid: { display: false }, ticks: { color: tickColor, font: { size: 11 } } },
                                    y: { beginAtZero: true, grid: { color: gridColor }, ticks: { precision: 0, color: tickColor, font: { size: 11 } } }
                                }
                            }
                        });
                    }

                    const planCanvas = document.getElementById('saPlanMixChart');
                    if (planCanvas) {
                        const planData = [
                            <?= (int) $saPlanAccountCounts['starter'] ?>,
                            <?= (int) $saPlanAccountCounts['growth'] ?>,
                            <?= (int) $saPlanAccountCounts['enterprise'] ?>
                        ];
                        const hasAny = planData.some(v => v > 0);
                        new Chart(planCanvas, {
                            type: 'doughnut',
                            data: {
                                labels: ['Starter', 'Growth', 'Enterprise'],
                                datasets: [{
                                    data: hasAny ? planData : [1],
                                    backgroundColor: hasAny ? ['#1A73E8', '#F47F16', '#10B981'] : ['#E8EAED'],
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

            <!-- Revenue by Plan (Simple 3-Column Strip) -->
            <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6">
                <div class="flex items-center justify-between mb-4">
                    <h2 class="text-sm font-semibold text-[#202124] dark:text-white">Revenue by Plan</h2>
                    <a href="/?tab=sa_plans" class="text-xs font-medium text-[#1A73E8] dark:text-[#38BDF8] hover:underline">Edit plan prices</a>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <?php foreach (['starter', 'growth', 'enterprise'] as $pKey):
                        $p = $plans[$pKey] ?? null;
                        if (!$p) continue;
                        $st = $planStats[$pKey];
                    ?>
                        <div class="rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-4 flex items-center justify-between">
                            <div>
                                <p class="text-sm font-semibold text-[#202124] dark:text-white"><?= htmlspecialchars((string) $p['name']) ?></p>
                                <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-0.5">TZS <?= number_format((float) $p['monthly_tzs']) ?>/mo • <?= (int) $st['count'] ?> active</p>
                            </div>
                            <div class="text-right">
                                <p class="text-sm font-semibold text-[#202124] dark:text-white">TZS <?= number_format($st['mrr_tzs']) ?></p>
                                <p class="text-[11px] text-[#5F6368] dark:text-slate-400">per month</p>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Two-Column Clean Tables: Recent Accounts & Recent Invoices -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-sm font-semibold text-[#202124] dark:text-white">Client Accounts</h2>
                        <a href="/?tab=sa_accounts" class="text-xs font-medium text-[#1A73E8] dark:text-[#38BDF8] hover:underline">Manage all</a>
                    </div>
                    <div class="divide-y divide-[#F1F3F4] dark:divide-[#2D333E] text-sm">
                        <?php foreach (array_slice($allTenants, 0, 6) as $t):
                            $tAct = ((int) $t['is_active'] === 1);
                        ?>
                            <div class="py-3 flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="font-medium text-[#202124] dark:text-white truncate"><?= htmlspecialchars((string) $t['name']) ?></p>
                                    <p class="text-xs text-[#5F6368] dark:text-slate-400"><?= ucfirst((string) ($t['plan_code'] ?? 'starter')) ?> • <?= (int) $t['paired_phones_count'] ?> phone(s) • <?= (int) $t['users_count'] ?> user(s)</p>
                                </div>
                                <span class="inline-flex items-center gap-1.5 text-xs font-medium <?= $tAct ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' ?>">
                                    <span class="w-1.5 h-1.5 rounded-full <?= $tAct ? 'bg-emerald-500' : 'bg-rose-500' ?>"></span>
                                    <?= $tAct ? 'Active' : 'Suspended' ?>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-sm font-semibold text-[#202124] dark:text-white">Recent Invoices</h2>
                        <span class="text-xs text-[#5F6368] dark:text-slate-400">Latest billing activity</span>
                    </div>
                    <?php if (empty($recentInvoices)): ?>
                        <p class="text-xs text-[#5F6368] py-6 text-center">No invoices recorded yet.</p>
                    <?php else: ?>
                        <div class="divide-y divide-[#F1F3F4] dark:divide-[#2D333E] text-sm">
                            <?php foreach (array_slice($recentInvoices, 0, 6) as $inv):
                                $cur = strtoupper((string) ($inv['currency'] ?? 'TZS'));
                                $amt = (float) ($inv['amount_local'] ?: $inv['amount_usd']);
                            ?>
                                <div class="py-3 flex items-center justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="font-medium text-[#202124] dark:text-white truncate"><?= htmlspecialchars((string) ($inv['tenant_name'] ?: 'Client')) ?></p>
                                        <p class="text-xs text-[#5F6368] dark:text-slate-400"><?= htmlspecialchars((string) $inv['invoice_number']) ?> • <?= ucfirst((string) $inv['plan_code']) ?> (<?= htmlspecialchars((string) $inv['billing_cycle']) ?>)</p>
                                    </div>
                                    <div class="text-right shrink-0">
                                        <p class="font-medium text-[#202124] dark:text-white"><?= htmlspecialchars($cur) ?> <?= number_format($amt) ?></p>
                                        <p class="text-[11px] text-emerald-600 dark:text-emerald-400"><?= htmlspecialchars((string) $inv['status']) ?></p>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

    <?php elseif ($section === 'sa_accounts'): ?>
        <!-- SUPER ADMIN CLIENT ACCOUNTS -->
        <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold text-[#202124] dark:text-white">Client Accounts</h2>
                    <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-0.5">Activate or suspend organizations and adjust subscription plans.</p>
                </div>
                <input type="text" oninput="filterSaTable('saAccountsTable', this.value)" placeholder="Search organization..."
                       class="w-full sm:w-64 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2 text-xs">
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-sm" id="saAccountsTable">
                    <thead>
                        <tr class="border-b border-[#E8EAED] dark:border-[#2D333E] text-xs text-[#5F6368] dark:text-slate-400">
                            <th class="py-3 px-2 font-medium">Organization</th>
                            <th class="py-3 px-2 font-medium">Plan</th>
                            <th class="py-3 px-2 font-medium">Users</th>
                            <th class="py-3 px-2 font-medium">Phones</th>
                            <th class="py-3 px-2 font-medium">Calls</th>
                            <th class="py-3 px-2 font-medium">Status</th>
                            <th class="py-3 px-2 font-medium text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#F1F3F4] dark:divide-[#2D333E]">
                        <?php foreach ($allTenants as $t):
                            $isOwn = ((int) $t['id'] === (int) $currentUser['tenant_id']);
                            $tActive = ((int) $t['is_active'] === 1);
                            $rowSearch = strtolower($t['name'] . ' ' . $t['slug'] . ' ' . ($t['plan_code'] ?? ''));
                        ?>
                            <tr class="sa-filter-row hover:bg-[#F8F9FA] dark:hover:bg-white/[0.02]" data-search="<?= htmlspecialchars($rowSearch) ?>">
                                <td class="py-3.5 px-2">
                                    <p class="font-medium text-[#202124] dark:text-white"><?= htmlspecialchars((string) $t['name']) ?></p>
                                    <p class="text-xs text-[#5F6368] dark:text-slate-400"><?= htmlspecialchars((string) $t['slug']) ?> • <?= htmlspecialchars((string) ($t['currency'] ?? 'TZS')) ?></p>
                                </td>
                                <td class="py-3.5 px-2">
                                    <form method="POST" action="/superadmin/tenants/plan">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($saCsrf) ?>">
                                        <input type="hidden" name="tenant_id" value="<?= (int) $t['id'] ?>">
                                        <select name="plan_code" onchange="this.form.submit()" class="rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-white dark:bg-[#13161B] px-2.5 py-1 text-xs font-medium">
                                            <?php foreach ($plans as $pCode => $pItem): ?>
                                                <option value="<?= htmlspecialchars($pCode) ?>" <?= ($t['plan_code'] ?? 'growth') === $pCode ? 'selected' : '' ?>><?= htmlspecialchars((string) $pItem['name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </form>
                                </td>
                                <td class="py-3.5 px-2 text-xs text-[#202124] dark:text-slate-200"><?= (int) $t['users_count'] ?></td>
                                <td class="py-3.5 px-2 text-xs text-[#202124] dark:text-slate-200"><?= (int) $t['paired_phones_count'] ?> / <?= (int) $t['agents_count'] ?></td>
                                <td class="py-3.5 px-2 text-xs text-[#5F6368] dark:text-slate-400"><?= number_format((int) $t['calls_count']) ?></td>
                                <td class="py-3.5 px-2 text-xs font-medium">
                                    <span class="inline-flex items-center gap-1.5 <?= $tActive ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' ?>">
                                        <span class="w-1.5 h-1.5 rounded-full <?= $tActive ? 'bg-emerald-500' : 'bg-rose-500' ?>"></span>
                                        <?= $tActive ? 'Active' : 'Suspended' ?>
                                    </span>
                                </td>
                                <td class="py-3.5 px-2 text-xs text-right">
                                    <?php if (!$isOwn): ?>
                                        <form method="POST" action="/superadmin/tenants/toggle" class="inline">
                                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($saCsrf) ?>">
                                            <input type="hidden" name="tenant_id" value="<?= (int) $t['id'] ?>">
                                            <button type="submit" class="px-3 py-1.5 rounded-lg border text-xs font-medium transition <?= $tActive
                                                ? 'border-rose-200 dark:border-rose-500/30 text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-500/10'
                                                : 'border-emerald-200 dark:border-emerald-500/30 text-emerald-600 dark:text-emerald-400 hover:bg-emerald-50 dark:hover:bg-emerald-500/10' ?>">
                                                <?= $tActive ? 'Deactivate' : 'Activate' ?>
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-[#5F6368] dark:text-slate-500">Primary</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($section === 'sa_users'): ?>
        <!-- SUPER ADMIN USERS & PASSWORD RESET -->
        <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold text-[#202124] dark:text-white">System Users &amp; Password Reset</h2>
                    <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-0.5">Type a custom password or leave blank to generate a temporary password.</p>
                </div>
                <input type="text" oninput="filterSaTable('saUsersTable', this.value)" placeholder="Search name, email, or organization..."
                       class="w-full sm:w-72 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3.5 py-2 text-xs">
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-sm" id="saUsersTable">
                    <thead>
                        <tr class="border-b border-[#E8EAED] dark:border-[#2D333E] text-xs text-[#5F6368] dark:text-slate-400">
                            <th class="py-3 px-2 font-medium">User</th>
                            <th class="py-3 px-2 font-medium">Organization</th>
                            <th class="py-3 px-2 font-medium">Reset Password</th>
                            <th class="py-3 px-2 font-medium text-right">Access</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#F1F3F4] dark:divide-[#2D333E]">
                        <?php foreach ($allUsers as $u):
                            $isSelf = ((int) $u['id'] === (int) $currentUser['id']);
                            $uActive = ((int) $u['is_active'] === 1);
                            $uSuper = ((int) $u['is_super_admin'] === 1);
                            $searchStr = strtolower($u['name'] . ' ' . $u['email'] . ' ' . $u['tenant_name']);
                        ?>
                            <tr class="sa-filter-row hover:bg-[#F8F9FA] dark:hover:bg-white/[0.02]" data-search="<?= htmlspecialchars($searchStr) ?>">
                                <td class="py-3.5 px-2">
                                    <p class="font-medium text-[#202124] dark:text-white">
                                        <?= htmlspecialchars((string) $u['name']) ?>
                                        <?php if ($uSuper): ?>
                                            <span class="ml-1.5 text-[11px] font-medium text-[#1A73E8] dark:text-[#38BDF8]">• Super Admin</span>
                                        <?php endif; ?>
                                    </p>
                                    <p class="text-xs text-[#5F6368] dark:text-slate-400"><?= htmlspecialchars((string) $u['email']) ?></p>
                                </td>
                                <td class="py-3.5 px-2 text-xs">
                                    <p class="font-medium text-[#202124] dark:text-slate-200"><?= htmlspecialchars((string) $u['tenant_name']) ?></p>
                                    <p class="text-[#5F6368] dark:text-slate-400"><?= ucfirst((string) $u['role']) ?> • <?= $uActive ? 'Active' : 'Disabled' ?></p>
                                </td>
                                <td class="py-3.5 px-2">
                                    <form method="POST" action="/superadmin/users/reset-password" class="flex flex-wrap items-center gap-2">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($saCsrf) ?>">
                                        <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                        <input type="text" name="new_password" placeholder="Blank = auto-generate" minlength="6"
                                               class="w-44 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs">
                                        <button type="submit" class="px-3 py-1.5 rounded-lg bg-[#1A73E8] hover:bg-blue-700 text-white text-xs font-medium transition">Reset</button>
                                    </form>
                                </td>
                                <td class="py-3.5 px-2 text-xs text-right">
                                    <?php if (!$isSelf): ?>
                                        <div class="inline-flex items-center gap-1.5">
                                            <form method="POST" action="/superadmin/users/toggle-active">
                                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($saCsrf) ?>">
                                                <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                                <button type="submit" class="px-2.5 py-1.5 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] text-xs font-medium hover:bg-[#F1F3F4] dark:hover:bg-slate-800 transition">
                                                    <?= $uActive ? 'Disable' : 'Enable' ?>
                                                </button>
                                            </form>
                                            <form method="POST" action="/superadmin/users/toggle-superadmin">
                                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($saCsrf) ?>">
                                                <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                                <button type="submit" class="px-2.5 py-1.5 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] text-xs font-medium hover:bg-[#F1F3F4] dark:hover:bg-slate-800 transition">
                                                    <?= $uSuper ? 'Remove Admin' : 'Make Admin' ?>
                                                </button>
                                            </form>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-[#5F6368] dark:text-slate-500">You</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($section === 'sa_plans'): ?>
        <!-- SUPER ADMIN PLANS & PRICING -->
        <div class="space-y-4">
            <div>
                <h2 class="text-base font-semibold text-[#202124] dark:text-white">Subscription Plans &amp; Pricing</h2>
                <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-0.5">Updates take effect immediately on every client's Billing page and phone limits.</p>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
                <?php foreach ($plans as $code => $p): ?>
                    <form method="POST" action="/superadmin/plans/update" class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-5 space-y-3.5">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($saCsrf) ?>">
                        <input type="hidden" name="plan_code" value="<?= htmlspecialchars($code) ?>">
                        <input type="hidden" name="badge" value="<?= htmlspecialchars((string) ($p['badge'] ?? '')) ?>">
                        <input type="hidden" name="tagline" value="<?= htmlspecialchars((string) ($p['tagline'] ?? '')) ?>">

                        <div class="flex items-center justify-between pb-3 border-b border-[#F1F3F4] dark:border-[#2D333E]">
                            <input type="text" name="name" required value="<?= htmlspecialchars((string) $p['name']) ?>"
                                   class="text-base font-semibold text-[#202124] dark:text-white bg-transparent border-0 p-0 focus:outline-none">
                            <span class="text-xs text-[#5F6368] dark:text-slate-400 uppercase"><?= htmlspecialchars($code) ?></span>
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="block text-[11px] font-medium text-[#5F6368] mb-1">Monthly (TZS)</label>
                                <input type="number" step="100" min="0" name="monthly_tzs" value="<?= (float) $p['monthly_tzs'] ?>"
                                       class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-1.5 text-sm font-medium">
                            </div>
                            <div>
                                <label class="block text-[11px] font-medium text-[#5F6368] mb-1">Annual /mo (TZS)</label>
                                <input type="number" step="100" min="0" name="annual_tzs" value="<?= (float) $p['annual_tzs'] ?>"
                                       class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-1.5 text-sm font-medium">
                            </div>
                            <div>
                                <label class="block text-[11px] font-medium text-[#5F6368] mb-1">Monthly (KES)</label>
                                <input type="number" step="50" min="0" name="monthly_kes" value="<?= (float) $p['monthly_kes'] ?>"
                                       class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-1.5 text-sm font-medium">
                            </div>
                            <div>
                                <label class="block text-[11px] font-medium text-[#5F6368] mb-1">Annual /mo (KES)</label>
                                <input type="number" step="50" min="0" name="annual_kes" value="<?= (float) $p['annual_kes'] ?>"
                                       class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-1.5 text-sm font-medium">
                            </div>
                            <div>
                                <label class="block text-[11px] font-medium text-[#5F6368] mb-1">Monthly (USD)</label>
                                <input type="number" step="1" min="0" name="monthly_usd" value="<?= (float) $p['monthly_usd'] ?>"
                                       class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-1.5 text-sm font-medium">
                            </div>
                            <div>
                                <label class="block text-[11px] font-medium text-[#5F6368] mb-1">Annual /mo (USD)</label>
                                <input type="number" step="1" min="0" name="annual_usd" value="<?= (float) $p['annual_usd'] ?>"
                                       class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-1.5 text-sm font-medium">
                            </div>
                        </div>

                        <div class="grid grid-cols-3 gap-2 pt-1">
                            <div>
                                <label class="block text-[11px] font-medium text-[#5F6368] mb-1">Max Phones</label>
                                <input type="number" min="1" name="max_agents" value="<?= (int) $p['max_agents'] ?>"
                                       class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs font-medium">
                            </div>
                            <div>
                                <label class="block text-[11px] font-medium text-[#5F6368] mb-1">API Keys</label>
                                <input type="number" min="1" name="max_api_keys" value="<?= (int) $p['max_api_keys'] ?>"
                                       class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs font-medium">
                            </div>
                            <div>
                                <label class="block text-[11px] font-medium text-[#5F6368] mb-1">Days Kept</label>
                                <input type="number" min="7" name="retention_days" value="<?= (int) $p['retention_days'] ?>"
                                       class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs font-medium">
                            </div>
                        </div>

                        <button type="submit" class="w-full py-2 rounded-lg bg-[#1A73E8] hover:bg-blue-700 text-white text-xs font-medium transition">
                            Save changes
                        </button>
                    </form>
                <?php endforeach; ?>
            </div>
        </div>
    <?php elseif ($section === 'sa_customers'): ?>
        <?php
        if (function_exists('renderOasisSuperAdminCustomersLifecycleSection')) {
            renderOasisSuperAdminCustomersLifecycleSection($engine, $plans, $saCsrf);
        } else {
            echo '<div class="rounded-xl bg-rose-50 border border-rose-200 p-5 text-xs text-rose-700">Customer lifecycle module is missing.</div>';
        }
        ?>
    <?php elseif ($section === 'sa_gateways'): ?>
        <?php
        if (function_exists('renderOasisSuperAdminGatewaysSection')) {
            renderOasisSuperAdminGatewaysSection($engine, $saCsrf);
        } else {
            echo '<div class="rounded-xl bg-rose-50 border border-rose-200 p-5 text-xs text-rose-700">Messaging gateways module is missing.</div>';
        }
        ?>
    <?php elseif ($section === 'sa_debug'): ?>
        <?php
        if (function_exists('renderOasisSuperAdminDebugSection')) {
            renderOasisSuperAdminDebugSection($engine, $currentUser, $saCsrf);
        } else {
            echo '<div class="rounded-xl bg-rose-50 border border-rose-200 p-5 text-xs text-rose-700">Debug monitor module is missing.</div>';
        }
        ?>
    <?php endif; ?>

    <script>
        function filterSaTable(tableId, q) {
            const needle = String(q || '').toLowerCase().trim();
            document.querySelectorAll('#' + tableId + ' .sa-filter-row').forEach(row => {
                const hay = row.getAttribute('data-search') || '';
                row.style.display = (needle === '' || hay.includes(needle)) ? '' : 'none';
            });
        }
    </script>
    <?php
}
