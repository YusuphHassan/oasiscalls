<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

const OASIS_REMEMBER_COOKIE = 'oasis_remember';
const OASIS_REMEMBER_TTL = 86400 * 365; // 365 days sliding — stays signed in until explicit logout

function oasisStartSecureSession(): void
{
    if (function_exists('oasisSendSecurityHeaders')) {
        oasisSendSecurityHeaders();
    }
    if (session_status() === PHP_SESSION_NONE) {
        $sessionLifetime = 86400 * 30; // 30 days
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.gc_maxlifetime', (string) $sessionLifetime);
        @ini_set('session.cookie_lifetime', (string) $sessionLifetime);

        // Persist session files inside the persistent database directory (survives /tmp cleanup)
        $sessionDir = dirname(__DIR__) . '/database/sessions';
        if (!is_dir($sessionDir)) {
            @mkdir($sessionDir, 0700, true);
        }
        if (is_dir($sessionDir) && is_writable($sessionDir)) {
            @session_save_path($sessionDir);
        }

        $isSecure = function_exists('oasisIsHttpsRequest') ? oasisIsHttpsRequest() : false;
        session_set_cookie_params([
            'lifetime' => $sessionLifetime,
            'path' => '/',
            'secure' => $isSecure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
    }
}

function oasisSetRememberCookie(string $value, int $expiresTs): void
{
    if ($value === '' || $expiresTs <= time()) {
        unset($_COOKIE[OASIS_REMEMBER_COOKIE]);
    } else {
        $_COOKIE[OASIS_REMEMBER_COOKIE] = $value;
    }
    if (!headers_sent()) {
        $isSecure = function_exists('oasisIsHttpsRequest') ? oasisIsHttpsRequest() : false;
        setcookie(OASIS_REMEMBER_COOKIE, $value, [
            'expires' => $expiresTs,
            'path' => '/',
            'secure' => $isSecure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

function oasisIssueRememberToken(PDO $pdo, int $userId): string
{
    $nowTs = time();
    $expiresTs = $nowTs + OASIS_REMEMBER_TTL;
    $nowIso = gmdate('Y-m-d H:i:s', $nowTs);

    // Prune expired tokens and keep at most 10 active remember tokens per user (supports multiple devices)
    $pdo->prepare("DELETE FROM portal_remember_tokens WHERE expires_at < ?")->execute([$nowTs]);
    $pdo->prepare("
        DELETE FROM portal_remember_tokens
        WHERE user_id = ? AND id NOT IN (
            SELECT id FROM portal_remember_tokens WHERE user_id = ? ORDER BY id DESC LIMIT 9
        )
    ")->execute([$userId, $userId]);

    $selector = bin2hex(random_bytes(8));
    $validator = bin2hex(random_bytes(32));
    $validatorHash = hash('sha256', $validator);

    $pdo->prepare("
        INSERT INTO portal_remember_tokens (user_id, selector, validator_hash, expires_at, last_used_at, created_at)
        VALUES (?, ?, ?, ?, NULL, ?)
    ")->execute([$userId, $selector, $validatorHash, $expiresTs, $nowIso]);

    $cookieValue = $selector . ':' . $validator;
    oasisSetRememberCookie($cookieValue, $expiresTs);
    return $cookieValue;
}

function oasisRevokeRememberCookie(PDO $pdo): void
{
    $raw = (string) ($_COOKIE[OASIS_REMEMBER_COOKIE] ?? '');
    if ($raw !== '' && str_contains($raw, ':')) {
        [$selector] = explode(':', $raw, 2);
        if ($selector !== '' && ctype_xdigit($selector)) {
            $pdo->prepare("DELETE FROM portal_remember_tokens WHERE selector = ?")->execute([$selector]);
        }
    }
    oasisSetRememberCookie('', time() - 42000);
}

function oasisRevokeAllUserRememberTokens(PDO $pdo, int $userId): void
{
    $pdo->prepare("DELETE FROM portal_remember_tokens WHERE user_id = ?")->execute([$userId]);
}

function oasisRevokeTenantRememberTokens(PDO $pdo, int $tenantId): void
{
    $pdo->prepare("
        DELETE FROM portal_remember_tokens
        WHERE user_id IN (SELECT id FROM portal_users WHERE tenant_id = ?)
    ")->execute([$tenantId]);
}

function oasisCsrfToken(): string
{
    return (string) ($_SESSION['csrf_token'] ?? '');
}

function oasisVerifyCsrf(): bool
{
    $sent = (string) ($_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $expected = (string) ($_SESSION['csrf_token'] ?? '');
    return $expected !== '' && hash_equals($expected, $sent);
}

function oasisCurrentUser(PDO $pdo): ?array
{
    $userId = $_SESSION['portal_user_id'] ?? null;
    $restoredFromRemember = false;
    $rememberRowId = null;
    $rememberSelector = null;

    if (!$userId && !empty($_COOKIE[OASIS_REMEMBER_COOKIE])) {
        $raw = (string) $_COOKIE[OASIS_REMEMBER_COOKIE];
        if (str_contains($raw, ':')) {
            [$selector, $validator] = explode(':', $raw, 2);
            if ($selector !== '' && $validator !== '' && ctype_xdigit($selector) && ctype_xdigit($validator)) {
                $tStmt = $pdo->prepare("
                    SELECT id, user_id, validator_hash, expires_at
                    FROM portal_remember_tokens
                    WHERE selector = ?
                    LIMIT 1
                ");
                $tStmt->execute([$selector]);
                $tokenRow = $tStmt->fetch();
                if ($tokenRow && (int) $tokenRow['expires_at'] >= time() && hash_equals((string) $tokenRow['validator_hash'], hash('sha256', $validator))) {
                    $userId = (int) $tokenRow['user_id'];
                    $restoredFromRemember = true;
                    $rememberRowId = (int) $tokenRow['id'];
                    $rememberSelector = $selector;
                } else {
                    if ($tokenRow) {
                        $pdo->prepare("DELETE FROM portal_remember_tokens WHERE id = ?")->execute([(int) $tokenRow['id']]);
                    }
                    oasisSetRememberCookie('', time() - 42000);
                }
            } else {
                oasisSetRememberCookie('', time() - 42000);
            }
        } else {
            oasisSetRememberCookie('', time() - 42000);
        }
    }

    if (!$userId) {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT u.*, t.name AS tenant_name, COALESCE(t.is_active, 1) AS tenant_is_active
        FROM portal_users u
        JOIN tenants t ON t.id = u.tenant_id
        WHERE u.id = ? AND u.is_active = 1
        LIMIT 1
    ");
    $stmt->execute([(int) $userId]);
    $user = $stmt->fetch();
    if (!$user) {
        unset($_SESSION['portal_user_id'], $_SESSION['portal_tenant_id']);
        if ($restoredFromRemember) {
            oasisRevokeRememberCookie($pdo);
        }
        return null;
    }
    if ((int) ($user['tenant_is_active'] ?? 1) !== 1 && (int) ($user['is_super_admin'] ?? 0) !== 1) {
        unset($_SESSION['portal_user_id'], $_SESSION['portal_tenant_id']);
        if ($restoredFromRemember) {
            oasisRevokeRememberCookie($pdo);
        }
        $_SESSION['auth_error'] = 'This organization account has been deactivated by the platform administrator. Please contact support.';
        return null;
    }

    if ($restoredFromRemember && $rememberRowId !== null && $rememberSelector !== null) {
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
        $_SESSION['portal_user_id'] = (int) $user['id'];
        $_SESSION['portal_tenant_id'] = (int) $user['tenant_id'];
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
        }

        // Rotate validator & slide expiration forward another 365 days
        $newValidator = bin2hex(random_bytes(32));
        $newExpires = time() + OASIS_REMEMBER_TTL;
        $nowIso = gmdate('Y-m-d H:i:s');
        $pdo->prepare("
            UPDATE portal_remember_tokens
            SET validator_hash = ?, expires_at = ?, last_used_at = ?
            WHERE id = ?
        ")->execute([hash('sha256', $newValidator), $newExpires, $nowIso, $rememberRowId]);
        oasisSetRememberCookie($rememberSelector . ':' . $newValidator, $newExpires);
    }

    return $user;
}

function handleOasisAuthRoutes(PortalEngine $engine, string $method, string $uri): void
{
    $pdo = $engine->pdo;
    $now = gmdate('Y-m-d H:i:s');

    // POST /logout (CSRF-protected)
    if ($uri === '/logout') {
        if ($method !== 'POST' || !oasisVerifyCsrf()) {
            $_SESSION['flash_error'] = 'Invalid logout request. Please use the Sign out button.';
            header('Location: /?tab=summary');
            exit;
        }
        oasisRevokeRememberCookie($pdo);
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', (bool) $p['secure'], (bool) $p['httponly']);
        }
        session_destroy();
        oasisStartSecureSession();
        $_SESSION['auth_notice'] = 'You have been securely signed out.';
        header('Location: /login');
        exit;
    }

    // POST /login
    if ($method === 'POST' && $uri === '/login') {
        if (!oasisVerifyCsrf()) {
            $_SESSION['auth_error'] = 'Session expired. Please try signing in again.';
            header('Location: /login');
            exit;
        }
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $ip = function_exists('oasisClientIp') ? oasisClientIp() : '127.0.0.1';
        $loginBucket = 'login:' . $ip . ':' . $email;

        if (function_exists('oasisCheckRateLimit')) {
            $rl = oasisCheckRateLimit($pdo, $loginBucket, 10, 900, false);
            if (!$rl['allowed']) {
                $mins = max(1, (int) ceil($rl['retry_after'] / 60));
                if (function_exists('oasisDebugLog')) {
                    oasisDebugLog($pdo, 'WARN', 'auth_ratelimit', "Login rate limit triggered for {$email}.", ['retry_after_sec' => $rl['retry_after']]);
                }
                $_SESSION['auth_error'] = "Too many failed login attempts. Please wait {$mins} minute(s) before trying again.";
                $_SESSION['auth_old_email'] = $email;
                header('Location: /login');
                exit;
            }
        }

        $stmt = $pdo->prepare("
            SELECT u.*, COALESCE(t.is_active, 1) AS tenant_is_active
            FROM portal_users u
            JOIN tenants t ON t.id = u.tenant_id
            WHERE LOWER(u.email) = ?
            LIMIT 1
        ");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, (string) $user['password_hash'])) {
            if (function_exists('oasisCheckRateLimit')) {
                oasisCheckRateLimit($pdo, $loginBucket, 10, 900, true);
            }
            if (function_exists('oasisDebugLog')) {
                oasisDebugLog($pdo, 'AUTH', 'auth_login', "Failed login attempt for {$email}.", ['email' => $email, 'user_found' => (bool) $user]);
            }
            $_SESSION['auth_error'] = 'Invalid email address or password.';
            $_SESSION['auth_old_email'] = $email;
            header('Location: /login');
            exit;
        }
        if (function_exists('oasisClearRateLimit')) {
            oasisClearRateLimit($pdo, $loginBucket);
        }
        if ((int) $user['is_active'] !== 1) {
            $_SESSION['auth_error'] = 'This account has been deactivated by your workspace admin.';
            header('Location: /login');
            exit;
        }
        if ((int) ($user['tenant_is_active'] ?? 1) !== 1 && (int) ($user['is_super_admin'] ?? 0) !== 1) {
            $_SESSION['auth_error'] = 'This organization account has been deactivated by the platform administrator. Please contact Oasis Technologies support.';
            header('Location: /login');
            exit;
        }

        session_regenerate_id(true);
        $_SESSION['portal_user_id'] = (int) $user['id'];
        $_SESSION['portal_tenant_id'] = (int) $user['tenant_id'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(24));

        if (!empty($_POST['remember_me'])) {
            oasisIssueRememberToken($pdo, (int) $user['id']);
        } else {
            oasisRevokeRememberCookie($pdo);
        }

        $pdo->prepare("UPDATE portal_users SET last_login_at = ?, updated_at = ? WHERE id = ?")
            ->execute([$now, $now, $user['id']]);

        $destTab = ((int) ($user['is_super_admin'] ?? 0) === 1 || strtolower((string) ($user['email'] ?? '')) === 'admin@oasistech.co.tz')
            ? 'sa_overview'
            : 'summary';
        header('Location: /?tab=' . $destTab);
        exit;
    }

    // POST /register
    if ($method === 'POST' && $uri === '/register') {
        if (!oasisVerifyCsrf()) {
            $_SESSION['auth_error'] = 'Session expired. Please submit the form again.';
            header('Location: /register');
            exit;
        }

        if (function_exists('oasisCheckRateLimit')) {
            $ip = function_exists('oasisClientIp') ? oasisClientIp() : '127.0.0.1';
            $rl = oasisCheckRateLimit($pdo, 'register:' . $ip, 5, 3600, true);
            if (!$rl['allowed']) {
                $_SESSION['auth_error'] = 'Too many registration attempts from this network. Please try again later.';
                header('Location: /register');
                exit;
            }
        }

        $name = trim((string) ($_POST['name'] ?? ''));
        $company = trim((string) ($_POST['company_name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['password_confirmation'] ?? '');
        $currency = in_array(strtoupper((string) ($_POST['currency'] ?? 'TZS')), ['TZS', 'KES', 'USD'], true)
            ? strtoupper((string) $_POST['currency'])
            : 'TZS';

        if ($name === '' || $company === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['auth_error'] = 'Please enter your full name, company name, and a valid work email.';
            header('Location: /register');
            exit;
        }
        if (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            $_SESSION['auth_error'] = 'Password must be at least 8 characters and include both letters and numbers.';
            header('Location: /register');
            exit;
        }
        if ($password !== $confirm) {
            $_SESSION['auth_error'] = 'Passwords do not match.';
            header('Location: /register');
            exit;
        }

        $existsStmt = $pdo->prepare("SELECT 1 FROM portal_users WHERE LOWER(email) = ? LIMIT 1");
        $existsStmt->execute([$email]);
        if ($existsStmt->fetchColumn()) {
            $_SESSION['auth_error'] = 'An account with this email already exists. Please sign in instead.';
            header('Location: /login');
            exit;
        }

        $baseSlug = preg_replace('/[^a-z0-9]+/', '-', strtolower($company)) ?: 'workspace';
        $slug = trim($baseSlug, '-') . '-' . random_int(1000, 9999);
        $trialDays = function_exists('oasisGetLifecycleSettings') ? (int) (oasisGetLifecycleSettings($pdo)['trial_days'] ?? 7) : 7;
        $trialEndsAt = gmdate('Y-m-d H:i:s', time() + ($trialDays * 86400));

        $pdo->prepare("
            INSERT INTO tenants (name, slug, plan_code, billing_cycle, currency, business_phone, business_email, trial_ends_at, billing_status, created_at, updated_at)
            VALUES (?, ?, 'starter', 'monthly', ?, ?, ?, ?, 'TRIAL', ?, ?)
        ")->execute([$company, $slug, $currency, $phone !== '' ? mb_substr($phone, 0, 40) : null, $email, $trialEndsAt, $now, $now]);
        $newTenantId = (int) $pdo->lastInsertId();

        $pdo->prepare("
            INSERT INTO portal_users (tenant_id, name, email, phone, password_hash, role, is_active, last_login_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, 'owner', 1, ?, ?, ?)
        ")->execute([$newTenantId, $name, $email, $phone !== '' ? mb_substr($phone, 0, 40) : null, password_hash($password, PASSWORD_DEFAULT), $now, $now, $now]);
        $newUserId = (int) $pdo->lastInsertId();

        // Provision first agent + unique 6-digit pairing code
        do {
            $code = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            $chk = $pdo->prepare("SELECT 1 FROM agents WHERE pairing_code = ?");
            $chk->execute([$code]);
        } while ($chk->fetchColumn());

        $pdo->prepare("
            INSERT INTO agents (tenant_id, name, phone_number, pairing_code, tracked_sim_slot, created_at, updated_at)
            VALUES (?, ?, ?, ?, 'BOTH', ?, ?)
        ")->execute([$newTenantId, $name . ' (Primary)', $phone !== '' ? mb_substr($phone, 0, 40) : null, $code, $now, $now]);

        // Provision initial Operational System API Key (store masked preview only)
        $apiKey = 'oas_live_' . bin2hex(random_bytes(16));
        $maskedKey = function_exists('oasisMaskApiKey') ? oasisMaskApiKey($apiKey) : (substr($apiKey, 0, 12) . '••••••••' . substr($apiKey, -4));
        $pdo->prepare("
            INSERT INTO integration_api_keys (tenant_id, label, key_prefix, key_hash, plain_preview, scopes, is_active, created_at)
            VALUES (?, 'Main Operational System Key', ?, ?, ?, 'calls:read,reports:read,leads:read,leads:write,agents:read', 1, ?)
        ")->execute([$newTenantId, substr($apiKey, 0, 14), hash('sha256', $apiKey), $maskedKey, $now]);

        // Send instant Welcome SMS & WhatsApp if phone provided
        if ($phone !== '' && function_exists('oasisSendCustomerWelcome')) {
            try {
                oasisSendCustomerWelcome($pdo, $newTenantId, $name, $company, $phone, $code);
            } catch (\Throwable $ignored) {
            }
        }

        session_regenerate_id(true);
        $_SESSION['portal_user_id'] = $newUserId;
        $_SESSION['portal_tenant_id'] = $newTenantId;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
        oasisIssueRememberToken($pdo, $newUserId);
        $_SESSION['flash_status'] = "Welcome to Oasis Calls, {$name}! Your {$trialDays}-day free trial is active. Pairing Code: {$code}.";

        header('Location: /?tab=summary');
        exit;
    }

    // GET /login or GET /register
    $isRegister = ($uri === '/register');
    $authError = $_SESSION['auth_error'] ?? null;
    $authNotice = $_SESSION['auth_notice'] ?? null;
    $oldEmail = $_SESSION['auth_old_email'] ?? '';
    unset($_SESSION['auth_error'], $_SESSION['auth_notice'], $_SESSION['auth_old_email']);
    $csrf = oasisCsrfToken();
    ?>
<!DOCTYPE html>
<html lang="en" class="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= $isRegister ? 'Enroll Your Business' : 'Client & Operator Portal' ?> — Oasis Calls Managed Call Operations</title>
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
    <script>tailwind.config = { darkMode: 'class' }</script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://vdk-viber-runtime-prod.bot.botpress.host/edge/webchat.css" />
    <style>body { font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif; }</style>
</head>
<body class="min-h-screen bg-[#F4F7FB] dark:bg-[#0B0F17] text-[#1A1D21] dark:text-slate-100 flex items-center justify-center p-4">
    <div class="w-full max-w-4xl grid grid-cols-1 md:grid-cols-5 rounded-3xl overflow-hidden shadow-2xl border border-slate-200/80 dark:border-slate-800 bg-white dark:bg-[#111827]">

        <!-- Brand Left Panel -->
        <div class="md:col-span-2 bg-gradient-to-br from-[#061826] via-[#0B2235] to-[#083344] p-8 text-white flex flex-col justify-between">
            <div>
                <a href="/" class="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-300 hover:text-white mb-6 transition">
                    &larr; Back to Oasis Calls
                </a>
                <div class="flex items-center gap-3 mb-5">
                    <img src="/favicon.svg?v=4" alt="Oasis Calls" class="w-12 h-12 rounded-2xl shadow-lg">
                    <div>
                        <h1 class="text-xl font-extrabold tracking-tight leading-tight">
                            <span class="text-[#38BDF8]">OASIS</span> CALLS
                        </h1>
                        <p class="text-[11px] text-slate-300">by Oasis Technologies</p>
                    </div>
                </div>
                <p class="text-xs text-slate-300 leading-relaxed">Hybrid Human + AI Call Operations managed by Oasis Technologies — we recover missed calls, audit recordings, and report daily outcomes for your business.</p>

                <ul class="mt-6 space-y-2.5 text-xs text-slate-200">
                    <li class="flex items-center gap-2.5"><span class="w-5 h-5 rounded-full bg-[#29B6F6]/20 text-[#38BDF8] flex items-center justify-center font-bold">&#10003;</span>24/7 AI + Human missed-call recovery</li>
                    <li class="flex items-center gap-2.5"><span class="w-5 h-5 rounded-full bg-[#F47F16]/20 text-[#F47F16] flex items-center justify-center font-bold">&#10003;</span>2-minute QR phone pairing with staff lock</li>
                    <li class="flex items-center gap-2.5"><span class="w-5 h-5 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center font-bold">&#10003;</span>Permanent 2AM archive &amp; executive briefings</li>
                </ul>

                <div class="mt-7">
                    <a href="https://play.google.com/store/apps/details?id=tz.co.oasistech.callsanalyzer" target="_blank" rel="noopener"
                       class="inline-flex items-center gap-2.5 px-4 py-2 rounded-full bg-black/60 hover:bg-black border border-white/20 text-white text-xs font-bold transition">
                        <svg class="w-4 h-4 shrink-0" viewBox="0 0 512 512" aria-hidden="true">
                            <path fill="#00D2FF" d="M32.5 28.4C26.7 34.5 23.3 44 23.3 56.3v399.4c0 12.3 3.4 21.8 9.2 27.9l1.5 1.4 223.7-223.7v-5.3L34 27l-1.5 1.4z"/>
                            <path fill="#00F076" d="M332.3 336l-74.6-74.7v-5.3l74.6-74.7 1.7 1 88.4 50.2c25.2 14.3 25.2 37.8 0 52.1l-88.4 50.2-1.7 1.2z"/>
                            <path fill="#FF3A44" d="M334 334.8L257.7 258.6 32.5 483.8c8.3 8.8 22 9.9 37.6 1.1L334 334.8z"/>
                            <path fill="#FFC900" d="M334 182.3L70.1 32.2C54.5 23.4 40.8 24.5 32.5 33.3l225.2 225.3L334 182.3z"/>
                        </svg>
                        <span>Get App on Google Play</span>
                    </a>
                </div>
            </div>

            <div class="pt-6 mt-6 border-t border-white/10 text-[11px] text-slate-400">
                Protected by encrypted password hashing, CSRF tokens &amp; multi-tenant isolation.
            </div>
        </div>

        <!-- Auth Form Right Panel -->
        <div class="md:col-span-3 p-8 sm:p-10 flex flex-col justify-center">
            <div class="flex items-center justify-between mb-6">
                <div>
                    <h2 class="text-2xl font-extrabold text-[#1A1D21] dark:text-white"><?= $isRegister ? 'Enroll your business' : 'Client &amp; Operator Portal' ?></h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                        <?= $isRegister ? 'Start your Free 7-Day Managed Call Audit & connect your office Android phones.' : 'Sign in to view your managed call reports, recordings, and connected phones.' ?>
                    </p>
                </div>
                <button type="button" onclick="toggleAuthTheme()" class="p-2 rounded-xl border border-slate-200 dark:border-slate-700 text-xs font-bold">
                    <span class="dark:hidden">🌙</span><span class="hidden dark:inline">☀️</span>
                </button>
            </div>

            <?php if ($authError): ?>
                <div class="mb-4 rounded-xl bg-rose-500/10 border border-rose-500/30 px-4 py-3 text-xs font-semibold text-rose-600 dark:text-rose-400">
                    <?= htmlspecialchars($authError) ?>
                </div>
            <?php endif; ?>

            <?php if ($authNotice): ?>
                <div class="mb-4 rounded-xl bg-emerald-500/10 border border-emerald-500/30 px-4 py-3 text-xs font-semibold text-emerald-600 dark:text-emerald-400">
                    <?= htmlspecialchars($authNotice) ?>
                </div>
            <?php endif; ?>

            <?php if ($isRegister): ?>
                <form method="POST" action="/register" class="space-y-4">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf) ?>">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label class="block text-xs font-bold mb-1">Full Name</label>
                            <input type="text" name="name" required placeholder="e.g. Asha Juma" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#29B6F6]">
                        </div>
                        <div>
                            <label class="block text-xs font-bold mb-1">Company / Organization</label>
                            <input type="text" name="company_name" required placeholder="e.g. Oasis Technologies" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#29B6F6]">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label class="block text-xs font-bold mb-1">Work Email</label>
                            <input type="email" name="email" required placeholder="you@company.co.tz" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#29B6F6]">
                        </div>
                        <div>
                            <label class="block text-xs font-bold mb-1">WhatsApp / Phone Number</label>
                            <input type="tel" name="phone" required placeholder="e.g. +255 7XX XXX XXX" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#29B6F6]">
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-bold mb-1">Billing Currency</label>
                        <select name="currency" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2.5 text-sm font-bold">
                            <option value="TZS" selected>TZS (Tanzanian Shilling — Default)</option>
                            <option value="KES">KES (Kenyan Shilling)</option>
                            <option value="USD">USD ($)</option>
                        </select>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label class="block text-xs font-bold mb-1">Password (min 8 chars)</label>
                            <input type="password" name="password" required minlength="8" placeholder="••••••••" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#29B6F6]">
                        </div>
                        <div>
                            <label class="block text-xs font-bold mb-1">Confirm Password</label>
                            <input type="password" name="password_confirmation" required minlength="8" placeholder="••••••••" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#29B6F6]">
                        </div>
                    </div>

                    <button type="submit" class="w-full rounded-xl bg-gradient-to-r from-[#29B6F6] to-[#0288D1] hover:opacity-95 py-3 text-sm font-extrabold text-white shadow-lg shadow-sky-500/20 transition">
                        Enroll &amp; Start Free 7-Day Managed Audit
                    </button>

                    <?php
                    $waBotNum = function_exists('oasisGetLifecycleSettings')
                        ? (oasisGetLifecycleSettings($pdo)['wa_bot_number'] ?? '255757929972')
                        : '255757929972';
                    ?>
                    <a href="https://wa.me/<?= htmlspecialchars($waBotNum) ?>?text=JOIN" target="_blank" rel="noopener"
                       class="block text-center w-full rounded-xl bg-[#25D366]/15 hover:bg-[#25D366]/25 border border-[#25D366]/40 py-2.5 text-xs font-extrabold text-emerald-700 dark:text-emerald-300 transition">
                        Or Register Directly on WhatsApp (30 Seconds) &rarr;
                    </a>
                </form>

                <p class="text-xs text-center text-slate-500 dark:text-slate-400 mt-5">
                    Already have an account? <a href="/login" class="font-bold text-[#F47F16] hover:underline">Sign In</a>
                </p>
            <?php else: ?>
                <form method="POST" action="/login" class="space-y-4">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf) ?>">
                    <div>
                        <label class="block text-xs font-bold mb-1">Work Email</label>
                        <input type="email" name="email" required value="<?= htmlspecialchars($oldEmail) ?>" placeholder="you@company.co.tz" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#29B6F6]">
                    </div>
                    <div>
                        <label class="block text-xs font-bold mb-1">Password</label>
                        <input type="password" name="password" required placeholder="••••••••" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3.5 py-2.5 text-sm focus:outline-none focus:border-[#29B6F6]">
                    </div>

                    <div class="flex items-center justify-between pt-0.5">
                        <label class="inline-flex items-center gap-2 text-xs font-medium text-slate-600 dark:text-slate-300 cursor-pointer select-none">
                            <input type="checkbox" name="remember_me" value="1" checked class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 accent-[#0288D1] focus:ring-[#29B6F6]">
                            <span>Remember me <span class="text-slate-400 dark:text-slate-500">(stay signed in until I sign out)</span></span>
                        </label>
                    </div>

                    <button type="submit" class="w-full rounded-full bg-[#061826] dark:bg-[#29B6F6] hover:opacity-95 py-3 text-sm font-extrabold text-white dark:text-[#061826] shadow-lg transition">
                        Sign In Securely
                    </button>
                </form>

                <p class="text-xs text-center text-slate-500 dark:text-slate-400 mt-6">
                    New organization? <a href="/register" class="font-bold text-[#F47F16] hover:underline">Create an Account (Sign Up)</a>
                </p>
            <?php endif; ?>
        </div>
    </div>

    <a href="https://wa.me/255659699101?text=Habari!%20Nahitaji%20msaada%20au%20demo%20ya%20Oasis%20Calls." target="_blank" rel="noopener"
       aria-label="WhatsApp Support"
       class="fixed bottom-5 left-5 z-40 inline-flex items-center gap-2 px-3.5 py-2.5 rounded-full bg-[#25D366] hover:bg-[#1EBE5D] text-[#061826] shadow-xl border border-white/25 text-xs font-extrabold transition hover:scale-105">
        <svg class="w-4 h-4 shrink-0" viewBox="0 0 32 32" fill="currentColor" aria-hidden="true"><path d="M16.004 3.2C8.94 3.2 3.2 8.938 3.2 16c0 2.256.59 4.46 1.712 6.4L3.2 28.8l6.584-1.724A12.74 12.74 0 0016.004 28.8C23.066 28.8 28.8 23.062 28.8 16S23.066 3.2 16.004 3.2zm0 23.434a10.6 10.6 0 01-5.408-1.482l-.388-.23-3.908 1.024 1.044-3.81-.252-.4A10.58 10.58 0 015.37 16c0-5.864 4.77-10.634 10.634-10.634S26.638 10.136 26.638 16 21.868 26.634 16.004 26.634zm5.83-7.962c-.32-.16-1.89-.932-2.182-1.038-.294-.106-.508-.16-.722.16-.214.32-.826 1.038-1.014 1.252-.186.214-.374.24-.694.08-.32-.16-1.35-.498-2.572-1.586-.95-.848-1.592-1.894-1.778-2.214-.188-.32-.02-.494.14-.652.144-.144.32-.374.48-.56.16-.186.214-.32.32-.534.106-.214.054-.4-.026-.56-.08-.16-.722-1.738-.988-2.378-.26-.624-.524-.54-.722-.55h-.614c-.214 0-.56.08-.854.4-.294.32-1.12 1.094-1.12 2.668s1.148 3.094 1.308 3.308c.16.214 2.256 3.446 5.466 4.832.764.33 1.36.526 1.824.674.766.244 1.464.21 2.016.126.614-.092 1.89-.772 2.156-1.518.268-.748.268-1.388.188-1.52-.08-.134-.294-.214-.614-.374z"/></svg>
        <span>WhatsApp</span>
    </a>

    <script src="https://vdk-viber-runtime-prod.bot.botpress.host/edge/webchat.js"></script>
    <script>
        fetch("https://vdk-viber-runtime-prod.bot.botpress.host/edge/bots/f7d25603-28da-4bdb-802e-325ee2310a42/config")
            .then((res) => res.json())
            .then(({ webchat }) =>
                VdkEdgeWebchat.mount({ ...webchat, mode: "bubble", baseUrl: "https://vdk-viber-runtime-prod.bot.botpress.host", botId: "f7d25603-28da-4bdb-802e-325ee2310a42" })
            )
            .catch(() => {});
    </script>

    <script>
        function toggleAuthTheme() {
            const h = document.documentElement;
            if (h.classList.contains('dark')) {
                h.classList.remove('dark'); h.classList.add('light'); localStorage.setItem('oasis_theme', 'light');
            } else {
                h.classList.add('dark'); h.classList.remove('light'); localStorage.setItem('oasis_theme', 'dark');
            }
        }
    </script>
</body>
</html>
    <?php
    exit;
}
