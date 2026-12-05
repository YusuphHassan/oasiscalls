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

    if ($method !== 'POST') {
        header('Location: /?tab=superadmin');
        exit;
    }

    $pdo = $engine->pdo;
    $now = gmdate('Y-m-d H:i:s');

    // 1. Update Subscription Plan Prices & Limits
    if ($uri === '/superadmin/plans/update') {
        $code = strtolower(trim((string) ($_POST['plan_code'] ?? '')));
        if (!in_array($code, ['starter', 'growth', 'enterprise'], true)) {
            $_SESSION['flash_error'] = 'Invalid subscription plan code.';
            header('Location: /?tab=superadmin');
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

        $_SESSION['flash_status'] = "Updated '{$name}' plan pricing & limits (TZS " . number_format($monthlyTzs) . "/mo, up to {$maxAgents} phones).";
        header('Location: /?tab=superadmin');
        exit;
    }

    // 2. Activate / Deactivate Client Organization Account (Tenant)
    if ($uri === '/superadmin/tenants/toggle') {
        $targetTenantId = (int) ($_POST['tenant_id'] ?? 0);
        if ($targetTenantId <= 0) {
            header('Location: /?tab=superadmin');
            exit;
        }
        if ($targetTenantId === (int) $currentUser['tenant_id']) {
            $_SESSION['flash_error'] = 'You cannot deactivate your own active Super Admin organization.';
            header('Location: /?tab=superadmin');
            exit;
        }
        $stmt = $pdo->prepare("SELECT id, name, COALESCE(is_active, 1) AS is_active FROM tenants WHERE id = ? LIMIT 1");
        $stmt->execute([$targetTenantId]);
        $targetTenant = $stmt->fetch();
        if ($targetTenant) {
            $newState = ((int) $targetTenant['is_active'] === 1) ? 0 : 1;
            $pdo->prepare("UPDATE tenants SET is_active = ?, updated_at = ? WHERE id = ?")
                ->execute([$newState, $now, $targetTenantId]);
            $verb = $newState === 1 ? 'Activated' : 'Deactivated';
            $_SESSION['flash_status'] = "{$verb} organization '{$targetTenant['name']}'.";
        }
        header('Location: /?tab=superadmin');
        exit;
    }

    // 3. Super Admin Override Client Organization Plan
    if ($uri === '/superadmin/tenants/plan') {
        $targetTenantId = (int) ($_POST['tenant_id'] ?? 0);
        $planCode = strtolower(trim((string) ($_POST['plan_code'] ?? 'growth')));
        if ($targetTenantId > 0 && in_array($planCode, ['starter', 'growth', 'enterprise'], true)) {
            $pdo->prepare("UPDATE tenants SET plan_code = ?, updated_at = ? WHERE id = ?")
                ->execute([$planCode, $now, $targetTenantId]);
            $_SESSION['flash_status'] = "Updated client organization plan to " . strtoupper($planCode) . ".";
        }
        header('Location: /?tab=superadmin');
        exit;
    }

    // 4. Reset Password for Any Client User
    if ($uri === '/superadmin/users/reset-password') {
        $targetUserId = (int) ($_POST['user_id'] ?? 0);
        $customPassword = trim((string) ($_POST['new_password'] ?? ''));

        if ($targetUserId <= 0) {
            $_SESSION['flash_error'] = 'Select a valid user to reset password.';
            header('Location: /?tab=superadmin');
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
            header('Location: /?tab=superadmin');
            exit;
        }

        if ($customPassword !== '' && strlen($customPassword) < 6) {
            $_SESSION['flash_error'] = 'Custom password must be at least 6 characters (or leave blank to auto-generate).';
            header('Location: /?tab=superadmin');
            exit;
        }

        // Auto-generate readable strong temporary password if blank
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

        $_SESSION['superadmin_reset_result'] = [
            'name' => $targetUser['name'],
            'email' => $targetUser['email'],
            'tenant' => $targetUser['tenant_name'],
            'password' => $newPassword,
        ];
        $_SESSION['flash_status'] = "Password reset successfully for {$targetUser['email']}.";
        header('Location: /?tab=superadmin');
        exit;
    }

    // 5. Enable / Disable Individual Client User
    if ($uri === '/superadmin/users/toggle-active') {
        $targetUserId = (int) ($_POST['user_id'] ?? 0);
        if ($targetUserId > 0 && $targetUserId !== (int) $currentUser['id']) {
            $pdo->prepare("UPDATE portal_users SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END, updated_at = ? WHERE id = ?")
                ->execute([$now, $targetUserId]);
            $_SESSION['flash_status'] = 'Updated user login status.';
        }
        header('Location: /?tab=superadmin');
        exit;
    }

    // 6. Grant / Revoke Super Admin Role
    if ($uri === '/superadmin/users/toggle-superadmin') {
        $targetUserId = (int) ($_POST['user_id'] ?? 0);
        if ($targetUserId > 0 && $targetUserId !== (int) $currentUser['id']) {
            $pdo->prepare("UPDATE portal_users SET is_super_admin = CASE WHEN is_super_admin = 1 THEN 0 ELSE 1 END, updated_at = ? WHERE id = ?")
                ->execute([$now, $targetUserId]);
            $_SESSION['flash_status'] = 'Updated Super Admin privileges.';
        }
        header('Location: /?tab=superadmin');
        exit;
    }

    header('Location: /?tab=superadmin');
    exit;
}

/**
 * Render the Super Admin Control Center UI.
 */
function renderOasisSuperAdminTab(PortalEngine $engine, array $currentUser, array $plans): void
{
    if (!oasisIsSuperAdmin($currentUser)) {
        echo '<div class="rounded-2xl bg-rose-500/10 border border-rose-500/30 p-6 text-rose-600 dark:text-rose-400 font-bold">Access denied. Super Admin privileges are required.</div>';
        return;
    }

    $pdo = $engine->pdo;
    $resetResult = $_SESSION['superadmin_reset_result'] ?? null;
    unset($_SESSION['superadmin_reset_result']);

    $allTenants = $pdo->query("
        SELECT t.*,
               COALESCE(t.is_active, 1) AS is_active,
               (SELECT COUNT(*) FROM portal_users u WHERE u.tenant_id = t.id) AS users_count,
               (SELECT COUNT(*) FROM agents a WHERE a.tenant_id = t.id) AS agents_count,
               (SELECT COUNT(*) FROM agents a WHERE a.tenant_id = t.id AND a.device_uuid IS NOT NULL AND a.device_uuid != '') AS paired_phones_count,
               (SELECT COUNT(*) FROM call_logs c WHERE c.tenant_id = t.id) AS calls_count
        FROM tenants t
        ORDER BY t.id ASC
    ")->fetchAll();

    $allUsers = $pdo->query("
        SELECT u.id, u.tenant_id, u.name, u.email, u.role, u.is_active, COALESCE(u.is_super_admin, 0) AS is_super_admin,
               u.last_login_at, u.created_at, t.name AS tenant_name, COALESCE(t.is_active, 1) AS tenant_is_active
        FROM portal_users u
        JOIN tenants t ON t.id = u.tenant_id
        ORDER BY t.id ASC, u.id ASC
    ")->fetchAll();

    $totalOrgs = count($allTenants);
    $activeOrgs = count(array_filter($allTenants, fn (array $t) => (int) $t['is_active'] === 1));
    $totalPhones = array_sum(array_map(fn (array $t) => (int) $t['paired_phones_count'], $allTenants));
    $totalPlatformCalls = array_sum(array_map(fn (array $t) => (int) $t['calls_count'], $allTenants));
    ?>

    <div class="space-y-6">
        <!-- Password Reset Result Banner -->
        <?php if (is_array($resetResult)): ?>
            <div class="rounded-2xl bg-gradient-to-r from-emerald-500/15 to-sky-500/15 border border-emerald-500/40 p-5 flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-extrabold uppercase tracking-wider text-emerald-600 dark:text-emerald-400">Client Password Reset Complete</p>
                    <p class="text-sm font-bold text-[#1A1D21] dark:text-white mt-1">
                        <?= htmlspecialchars((string) $resetResult['name']) ?> (<?= htmlspecialchars((string) $resetResult['email']) ?>) — <?= htmlspecialchars((string) $resetResult['tenant']) ?>
                    </p>
                    <p class="text-xs text-slate-600 dark:text-slate-300 mt-1">Share this new temporary password securely with the client:</p>
                </div>
                <div class="flex items-center gap-2">
                    <code id="saNewPwdCode" class="px-4 py-2 rounded-xl bg-[#0F172A] text-[#38BDF8] font-mono text-base font-extrabold tracking-wider select-all"><?= htmlspecialchars((string) $resetResult['password']) ?></code>
                    <button type="button" onclick="navigator.clipboard && navigator.clipboard.writeText(document.getElementById('saNewPwdCode').textContent); this.textContent='Copied!';"
                            class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition">Copy</button>
                </div>
            </div>
        <?php endif; ?>

        <!-- Platform Overview KPI Strip -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
            <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-5">
                <p class="text-xs font-bold uppercase tracking-wider text-slate-400">Client Organizations</p>
                <div class="mt-1.5 flex items-baseline gap-2">
                    <span class="text-2xl font-extrabold text-[#1A1D21] dark:text-white"><?= $totalOrgs ?></span>
                    <span class="text-xs font-bold text-emerald-500"><?= $activeOrgs ?> active</span>
                </div>
            </div>
            <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-5">
                <p class="text-xs font-bold uppercase tracking-wider text-slate-400">Platform Users</p>
                <div class="mt-1.5 text-2xl font-extrabold text-[#0288D1] dark:text-[#29B6F6]"><?= count($allUsers) ?></div>
            </div>
            <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-5">
                <p class="text-xs font-bold uppercase tracking-wider text-slate-400">Paired Android Phones</p>
                <div class="mt-1.5 text-2xl font-extrabold text-[#F47F16]"><?= $totalPhones ?></div>
            </div>
            <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-5">
                <p class="text-xs font-bold uppercase tracking-wider text-slate-400">Total Synced Calls</p>
                <div class="mt-1.5 text-2xl font-extrabold text-[#1A1D21] dark:text-white"><?= number_format($totalPlatformCalls) ?></div>
            </div>
        </div>

        <!-- 1. Subscription Plan Pricing & Limits Manager -->
        <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6 space-y-4">
            <div>
                <h2 class="text-base font-extrabold text-[#1A1D21] dark:text-white">Subscription Plans &amp; Pricing Control</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400">Changes update live immediately across all client Billing pages, Invoices, and Multi-Phone device limits.</p>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
                <?php foreach ($plans as $code => $p): ?>
                    <form method="POST" action="/superadmin/plans/update" class="rounded-2xl bg-slate-50 dark:bg-[#1A2232] border border-slate-200/80 dark:border-slate-700/70 p-5 space-y-3">
                        <input type="hidden" name="plan_code" value="<?= htmlspecialchars($code) ?>">
                        <div class="flex items-center justify-between">
                            <span class="px-2.5 py-1 rounded-lg bg-[#29B6F6]/15 text-[#0288D1] dark:text-[#29B6F6] text-xs font-extrabold uppercase"><?= htmlspecialchars($code) ?></span>
                            <input type="text" name="badge" value="<?= htmlspecialchars((string) ($p['badge'] ?? '')) ?>" placeholder="Badge"
                                   class="w-32 text-right rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-2.5 py-1 text-xs font-semibold">
                        </div>

                        <div>
                            <label class="block text-[11px] font-bold text-slate-500 mb-1">Plan Display Name</label>
                            <input type="text" name="name" required value="<?= htmlspecialchars((string) $p['name']) ?>"
                                   class="w-full rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-3 py-1.5 text-sm font-bold">
                        </div>

                        <div class="grid grid-cols-2 gap-2.5">
                            <div>
                                <label class="block text-[11px] font-bold text-slate-500 mb-1">Monthly (TZS)</label>
                                <input type="number" step="100" min="0" name="monthly_tzs" value="<?= (float) $p['monthly_tzs'] ?>"
                                       class="w-full rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-3 py-1.5 text-xs font-bold">
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold text-slate-500 mb-1">Annual /mo (TZS)</label>
                                <input type="number" step="100" min="0" name="annual_tzs" value="<?= (float) $p['annual_tzs'] ?>"
                                       class="w-full rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-3 py-1.5 text-xs font-bold">
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold text-slate-500 mb-1">Monthly (KES)</label>
                                <input type="number" step="50" min="0" name="monthly_kes" value="<?= (float) $p['monthly_kes'] ?>"
                                       class="w-full rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-3 py-1.5 text-xs font-bold">
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold text-slate-500 mb-1">Annual /mo (KES)</label>
                                <input type="number" step="50" min="0" name="annual_kes" value="<?= (float) $p['annual_kes'] ?>"
                                       class="w-full rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-3 py-1.5 text-xs font-bold">
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold text-slate-500 mb-1">Monthly (USD)</label>
                                <input type="number" step="1" min="0" name="monthly_usd" value="<?= (float) $p['monthly_usd'] ?>"
                                       class="w-full rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-3 py-1.5 text-xs font-bold">
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold text-slate-500 mb-1">Annual /mo (USD)</label>
                                <input type="number" step="1" min="0" name="annual_usd" value="<?= (float) $p['annual_usd'] ?>"
                                       class="w-full rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-3 py-1.5 text-xs font-bold">
                            </div>
                        </div>

                        <div class="grid grid-cols-3 gap-2">
                            <div>
                                <label class="block text-[10px] font-bold text-slate-500 mb-1">Max Phones</label>
                                <input type="number" min="1" name="max_agents" value="<?= (int) $p['max_agents'] ?>"
                                       class="w-full rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-2.5 py-1.5 text-xs font-bold">
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-500 mb-1">API Keys</label>
                                <input type="number" min="1" name="max_api_keys" value="<?= (int) $p['max_api_keys'] ?>"
                                       class="w-full rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-2.5 py-1.5 text-xs font-bold">
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-500 mb-1">Days Kept</label>
                                <input type="number" min="7" name="retention_days" value="<?= (int) $p['retention_days'] ?>"
                                       class="w-full rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-2.5 py-1.5 text-xs font-bold">
                            </div>
                        </div>

                        <div>
                            <label class="block text-[11px] font-bold text-slate-500 mb-1">Tagline</label>
                            <input type="text" name="tagline" value="<?= htmlspecialchars((string) $p['tagline']) ?>"
                                   class="w-full rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-[#111827] px-3 py-1.5 text-xs">
                        </div>

                        <button type="submit" class="w-full py-2 rounded-xl bg-[#29B6F6] hover:bg-[#0288D1] text-white text-xs font-extrabold shadow-sm transition">
                            Save <?= htmlspecialchars((string) $p['name']) ?> Pricing
                        </button>
                    </form>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- 2. Client Organizations — Activate / Deactivate & Plan Control -->
        <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6 space-y-4">
            <div>
                <h2 class="text-base font-extrabold text-[#1A1D21] dark:text-white">Client Accounts (Activate / Deactivate &amp; Plans)</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400">Deactivating a client organization immediately blocks portal login and Android sync until reactivated.</p>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-sm">
                    <thead>
                        <tr class="border-b border-slate-200 dark:border-slate-800 text-xs uppercase text-slate-400">
                            <th class="py-3 px-2">Organization</th>
                            <th class="py-3 px-2">Plan</th>
                            <th class="py-3 px-2">Users</th>
                            <th class="py-3 px-2">Phones (Paired / Slots)</th>
                            <th class="py-3 px-2">Calls</th>
                            <th class="py-3 px-2">Status</th>
                            <th class="py-3 px-2">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <?php foreach ($allTenants as $t):
                            $isOwn = ((int) $t['id'] === (int) $currentUser['tenant_id']);
                            $tActive = ((int) $t['is_active'] === 1);
                        ?>
                            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                <td class="py-3 px-2">
                                    <p class="font-bold text-[#1A1D21] dark:text-white">
                                        <?= htmlspecialchars((string) $t['name']) ?>
                                        <?php if ($isOwn): ?>
                                            <span class="ml-1.5 px-2 py-0.5 rounded bg-sky-500/15 text-[#0288D1] dark:text-[#29B6F6] text-[10px] font-bold">YOUR WORKSPACE</span>
                                        <?php endif; ?>
                                    </p>
                                    <p class="text-xs text-slate-500">ID #<?= (int) $t['id'] ?> • <?= htmlspecialchars((string) $t['slug']) ?> • <?= htmlspecialchars((string) ($t['currency'] ?? 'TZS')) ?></p>
                                </td>
                                <td class="py-3 px-2">
                                    <form method="POST" action="/superadmin/tenants/plan" class="flex items-center gap-1.5">
                                        <input type="hidden" name="tenant_id" value="<?= (int) $t['id'] ?>">
                                        <select name="plan_code" onchange="this.form.submit()" class="rounded-lg border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-2.5 py-1 text-xs font-bold uppercase">
                                            <?php foreach ($plans as $pCode => $pItem): ?>
                                                <option value="<?= htmlspecialchars($pCode) ?>" <?= ($t['plan_code'] ?? 'growth') === $pCode ? 'selected' : '' ?>><?= htmlspecialchars($pItem['name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </form>
                                </td>
                                <td class="py-3 px-2 text-xs font-bold"><?= (int) $t['users_count'] ?></td>
                                <td class="py-3 px-2 text-xs font-bold text-[#F47F16]"><?= (int) $t['paired_phones_count'] ?> / <?= (int) $t['agents_count'] ?></td>
                                <td class="py-3 px-2 text-xs font-bold"><?= number_format((int) $t['calls_count']) ?></td>
                                <td class="py-3 px-2 text-xs font-extrabold">
                                    <?= $tActive
                                        ? '<span class="px-2.5 py-1 rounded-full bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">ACTIVE</span>'
                                        : '<span class="px-2.5 py-1 rounded-full bg-rose-500/15 text-rose-500">DEACTIVATED</span>' ?>
                                </td>
                                <td class="py-3 px-2 text-xs">
                                    <?php if (!$isOwn): ?>
                                        <form method="POST" action="/superadmin/tenants/toggle">
                                            <input type="hidden" name="tenant_id" value="<?= (int) $t['id'] ?>">
                                            <button type="submit" class="px-3 py-1.5 rounded-lg font-bold transition <?= $tActive
                                                ? 'bg-rose-500/15 text-rose-600 dark:text-rose-400 hover:bg-rose-500 hover:text-white'
                                                : 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 hover:bg-emerald-500 hover:text-white' ?>">
                                                <?= $tActive ? 'Deactivate' : 'Activate' ?>
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-slate-400">Protected</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- 3. Client Users & Password Reset Manager -->
        <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-extrabold text-[#1A1D21] dark:text-white">Client Users &amp; Password Reset</h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400">Enter a custom new password or leave blank to auto-generate a secure temporary password for any client.</p>
                </div>
                <input type="text" id="saUserSearch" oninput="filterSaUsers(this.value)" placeholder="Filter by client name, email, or org..."
                       class="w-full sm:w-72 rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2 text-xs">
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-sm" id="saUsersTable">
                    <thead>
                        <tr class="border-b border-slate-200 dark:border-slate-800 text-xs uppercase text-slate-400">
                            <th class="py-3 px-2">User &amp; Organization</th>
                            <th class="py-3 px-2">Role / Status</th>
                            <th class="py-3 px-2">Reset Client Password</th>
                            <th class="py-3 px-2">Access Control</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <?php foreach ($allUsers as $u):
                            $isSelf = ((int) $u['id'] === (int) $currentUser['id']);
                            $uActive = ((int) $u['is_active'] === 1);
                            $uSuper = ((int) $u['is_super_admin'] === 1);
                            $searchStr = strtolower($u['name'] . ' ' . $u['email'] . ' ' . $u['tenant_name']);
                        ?>
                            <tr class="sa-user-row hover:bg-slate-50 dark:hover:bg-slate-800/40" data-search="<?= htmlspecialchars($searchStr) ?>">
                                <td class="py-3 px-2">
                                    <p class="font-bold text-[#1A1D21] dark:text-white">
                                        <?= htmlspecialchars((string) $u['name']) ?>
                                        <?php if ($uSuper): ?>
                                            <span class="ml-1 px-1.5 py-0.5 rounded bg-orange-500/20 text-[#F47F16] text-[10px] font-extrabold">SUPER ADMIN</span>
                                        <?php endif; ?>
                                    </p>
                                    <p class="text-xs text-slate-500"><?= htmlspecialchars((string) $u['email']) ?></p>
                                    <p class="text-[11px] font-semibold text-[#0288D1] dark:text-[#29B6F6]"><?= htmlspecialchars((string) $u['tenant_name']) ?></p>
                                </td>
                                <td class="py-3 px-2 text-xs">
                                    <span class="px-2 py-0.5 rounded bg-slate-100 dark:bg-slate-800 font-bold uppercase"><?= htmlspecialchars((string) $u['role']) ?></span>
                                    <div class="mt-1 font-bold <?= $uActive ? 'text-emerald-500' : 'text-rose-500' ?>">
                                        <?= $uActive ? 'Active' : 'Disabled' ?>
                                    </div>
                                    <div class="text-[10px] text-slate-400">Last login: <?= htmlspecialchars((string) ($u['last_login_at'] ?: 'Never')) ?></div>
                                </td>
                                <td class="py-3 px-2">
                                    <form method="POST" action="/superadmin/users/reset-password" class="flex flex-wrap items-center gap-2">
                                        <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                        <input type="text" name="new_password" placeholder="New password (blank = auto)" minlength="6"
                                               class="w-48 rounded-lg border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-2.5 py-1.5 text-xs">
                                        <button type="submit" class="px-3 py-1.5 rounded-lg bg-[#F47F16] hover:bg-orange-600 text-white text-xs font-bold transition whitespace-nowrap">
                                            Reset Password
                                        </button>
                                    </form>
                                </td>
                                <td class="py-3 px-2 text-xs">
                                    <?php if (!$isSelf): ?>
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <form method="POST" action="/superadmin/users/toggle-active">
                                                <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                                <button type="submit" class="px-2.5 py-1.5 rounded-lg font-bold transition <?= $uActive
                                                    ? 'bg-rose-500/15 text-rose-500 hover:bg-rose-500 hover:text-white'
                                                    : 'bg-emerald-500/15 text-emerald-600 hover:bg-emerald-500 hover:text-white' ?>">
                                                    <?= $uActive ? 'Disable' : 'Enable' ?>
                                                </button>
                                            </form>
                                            <form method="POST" action="/superadmin/users/toggle-superadmin">
                                                <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                                <button type="submit" class="px-2.5 py-1.5 rounded-lg bg-slate-100 dark:bg-slate-800 hover:bg-[#29B6F6] hover:text-white text-slate-600 dark:text-slate-300 font-bold transition">
                                                    <?= $uSuper ? 'Remove SA' : 'Make SA' ?>
                                                </button>
                                            </form>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-slate-400">Current Session</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <script>
        function filterSaUsers(q) {
            const needle = String(q || '').toLowerCase().trim();
            document.querySelectorAll('#saUsersTable .sa-user-row').forEach(row => {
                const hay = row.getAttribute('data-search') || '';
                row.style.display = (needle === '' || hay.includes(needle)) ? '' : 'none';
            });
        }
    </script>
    <?php
}
