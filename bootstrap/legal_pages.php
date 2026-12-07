<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

/**
 * Public Google Play compliance routes:
 *  - GET /privacy-policy
 *  - GET/POST /delete-account
 */
function handleOasisLegalRoutes(PortalEngine $engine, string $method, string $uri): void
{
    if (!in_array($uri, ['/privacy-policy', '/delete-account'], true)) {
        return;
    }

    $pdo = $engine->pdo;
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS data_deletion_requests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT NOT NULL,
            organization TEXT,
            phone_number TEXT,
            scope TEXT NOT NULL DEFAULT 'full_account',
            reason TEXT,
            reference_code TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'PENDING',
            created_at TEXT
        );
    ");

    if ($uri === '/privacy-policy') {
        $effectiveDate = 'December 5, 2026';
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Privacy Policy — Oasis Calls (Oasis Technologies)</title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg?v=4">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=4">
    <link rel="shortcut icon" href="/favicon.ico?v=4">
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>body { font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif; }</style>
</head>
<body class="min-h-screen bg-[#F4F7FB] text-[#1A1D21]">
    <header class="bg-[#0F172A] text-white py-8 px-6 border-b-4 border-[#29B6F6]">
        <div class="max-w-4xl mx-auto flex flex-wrap items-center justify-between gap-4">
            <div class="flex items-center gap-3.5">
                <img src="/favicon.svg?v=4" alt="Oasis Calls" class="w-12 h-12 rounded-xl shadow">
                <div>
                    <div class="text-xs font-extrabold uppercase tracking-widest text-[#38BDF8]">Oasis Technologies Ltd</div>
                    <h1 class="text-2xl font-extrabold">Oasis Calls — Privacy Policy</h1>
                </div>
            </div>
            <div class="flex items-center gap-2 text-xs">
                <a href="/delete-account" class="px-3.5 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 font-bold text-slate-200 transition">Data Deletion</a>
                <a href="/login" class="px-3.5 py-2 rounded-xl bg-[#29B6F6] hover:bg-[#0288D1] font-bold text-white transition">Portal Login</a>
            </div>
        </div>
    </header>

    <main class="max-w-4xl mx-auto p-6 sm:p-10 my-6 bg-white rounded-3xl shadow-sm border border-slate-200/80 space-y-7 text-sm leading-relaxed text-slate-700">
        <div class="flex flex-wrap items-center justify-between gap-2 pb-4 border-b border-slate-100 text-xs text-slate-500">
            <span><strong>Effective Date:</strong> <?= htmlspecialchars($effectiveDate) ?></span>
            <span><strong>App Package ID:</strong> <code>tz.co.oasistech.callsanalyzer</code></span>
            <span><strong>Contact:</strong> <a href="mailto:admin@oasistech.co.tz" class="text-[#0288D1] font-bold">admin@oasistech.co.tz</a></span>
        </div>

        <section class="space-y-2">
            <h2 class="text-lg font-extrabold text-[#0F172A]">1. Overview</h2>
            <p>
                <strong>Oasis Calls</strong> is a business call analytics, Dual-SIM call tracking, Never Attended missed-call recovery, and Auto-Dialer CRM application developed by <strong>Oasis Technologies Ltd</strong>. This Privacy Policy explains what information the Android app and the Oasis Calls Cloud Portal (<code>https://oasiscalls-production.up.railway.app</code>) access, how it is used, how it is protected, and how you can delete your data at any time.
            </p>
        </section>

        <section class="space-y-3">
            <h2 class="text-lg font-extrabold text-[#0F172A]">2. Information &amp; Android Permissions We Access</h2>
            <p>Oasis Calls requests only the permissions strictly required to deliver business call tracking and CRM features after showing an explicit in-app disclosure and receiving your consent:</p>
            <ul class="list-disc pl-5 space-y-2">
                <li><strong>Call Log History (<code>READ_CALL_LOG</code>):</strong> Accesses incoming, outgoing, missed, and rejected call metadata (phone number, call direction, call duration, timestamp, and SIM slot) to generate call analytics dashboards, identify Never Attended calls, and—only when you explicitly pair your phone with a 6-digit organization code—sync those call records to your organization's Oasis Calls portal.</li>
                <li><strong>Contacts (<code>READ_CONTACTS</code>):</strong> Reads contact display names associated with phone numbers so reports and synced call logs show readable caller names. We do not bulk-upload your entire address book or sell contacts.</li>
                <li><strong>Phone &amp; Dual-SIM State (<code>READ_PHONE_STATE</code>, <code>CALL_PHONE</code>):</strong> Detects Dual-SIM slot labels (SIM 1 / SIM 2), detects when a business call ends to trigger immediate analytics refresh, and initiates calls when you tap dial in the Auto-Dialer CRM.</li>
                <li><strong>Foreground Sync &amp; Notifications (<code>FOREGROUND_SERVICE_DATA_SYNC</code>, <code>POST_NOTIFICATIONS</code>):</strong> Keeps real-time call tracking and cloud synchronization active reliably in the background with a persistent, visible Android status notification.</li>
                <li><strong>Optional Call Recording Folder (Android SAF):</strong> Only if you manually select a local recordings folder via Android's system folder picker, Oasis Calls matches local recording filenames to calls for playback on your device.</li>
                <li><strong>Account &amp; Device Identifiers:</strong> Organization name, user email, hashed password, device model, and a randomly generated installation UUID used to authenticate your paired phone via HTTPS Bearer tokens.</li>
            </ul>
        </section>

        <section class="space-y-2">
            <h2 class="text-lg font-extrabold text-[#0F172A]">3. How We Use Your Data</h2>
            <ul class="list-disc pl-5 space-y-1.5">
                <li>Provide local and cloud-synced Call Analytics Reports (Today, Yesterday, Last 7 Days, Custom Date Ranges, CSV &amp; PDF exports).</li>
                <li>Track and resolve missed/rejected ("Never Attended") client calls across your team's paired phones.</li>
                <li>Support lead management, call disposition notes, and optional organization ERP/CRM API &amp; webhook integrations configured by your workspace administrator.</li>
            </ul>
            <p class="font-semibold text-[#0F172A] pt-1">
                We never sell, rent, or share your call logs, contacts, or personal data with advertisers or third-party data brokers.
            </p>
        </section>

        <section class="space-y-2">
            <h2 class="text-lg font-extrabold text-[#0F172A]">4. Data Security &amp; Encryption</h2>
            <ul class="list-disc pl-5 space-y-1.5">
                <li>All data synced between the Android app and our cloud servers is encrypted in transit using <strong>HTTPS / TLS</strong>.</li>
                <li>Authentication tokens on Android are stored using Android Keystore-backed <code>EncryptedSharedPreferences</code>, and portal passwords are stored using strong one-way bcrypt hashing.</li>
                <li>Each organization's data is strictly isolated by tenant ID and accessible only to authorized workspace users and administrators.</li>
            </ul>
        </section>

        <section class="space-y-2">
            <h2 class="text-lg font-extrabold text-[#0F172A]">5. Data Retention &amp; Deletion</h2>
            <p>
                Call logs and workspace data are retained only as long as your organization's account remains active or according to your subscription plan's retention window. You may unpair your Android phone at any time from <strong>Settings</strong> in the app, clear synced call logs from the web portal, or request complete account and data deletion at:
            </p>
            <p>
                <a href="/delete-account" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-rose-50 text-rose-700 border border-rose-200 font-bold hover:bg-rose-100 transition">
                    Request Account or Data Deletion &rarr;
                </a>
            </p>
        </section>

        <section class="space-y-2">
            <h2 class="text-lg font-extrabold text-[#0F172A]">6. Contact Us</h2>
            <p>
                If you have any questions about this Privacy Policy or how Oasis Calls handles your data, contact <strong>Oasis Technologies Ltd</strong> at
                <a href="mailto:admin@oasistech.co.tz" class="text-[#0288D1] font-bold underline">admin@oasistech.co.tz</a>.
            </p>
        </section>
    </main>
</body>
</html>
        <?php
        exit;
    }

    // /delete-account (GET / POST — CSRF & Rate-Limit protected)
    $submittedRef = null;
    $formError = null;
    $csrfToken = function_exists('oasisCsrfToken') ? oasisCsrfToken() : '';
    if ($method === 'POST') {
        if (function_exists('oasisVerifyCsrf') && !oasisVerifyCsrf()) {
            $formError = 'Security session expired. Please reload the page and submit again.';
        } elseif (function_exists('oasisCheckRateLimit')) {
            $ip = function_exists('oasisClientIp') ? oasisClientIp() : '127.0.0.1';
            $rl = oasisCheckRateLimit($pdo, 'delete_account:' . $ip, 5, 3600, true);
            if (!$rl['allowed']) {
                $formError = 'Too many deletion requests submitted from this network. Please try again later.';
            }
        }

        if ($formError === null) {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $org = trim((string) ($_POST['organization'] ?? ''));
            $phone = trim((string) ($_POST['phone_number'] ?? ''));
            $scope = in_array((string) ($_POST['scope'] ?? 'full_account'), ['full_account', 'call_logs_only'], true)
                ? (string) $_POST['scope']
                : 'full_account';
            $reason = trim((string) ($_POST['reason'] ?? ''));

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $formError = 'Please enter a valid account email address so we can locate and verify your workspace.';
            } else {
                $ref = 'DEL-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
                $pdo->prepare("
                    INSERT INTO data_deletion_requests (email, organization, phone_number, scope, reason, reference_code, status, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, 'PENDING', ?)
                ")->execute([$email, $org ?: null, $phone ?: null, $scope, $reason ?: null, $ref, gmdate('Y-m-d H:i:s')]);
                $submittedRef = $ref;
            }
        }
    }
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Account &amp; Data Deletion — Oasis Calls</title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg?v=4">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=4">
    <link rel="shortcut icon" href="/favicon.ico?v=4">
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>body { font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif; }</style>
</head>
<body class="min-h-screen bg-[#F4F7FB] text-[#1A1D21]">
    <header class="bg-[#0F172A] text-white py-8 px-6 border-b-4 border-[#F47F16]">
        <div class="max-w-3xl mx-auto flex flex-wrap items-center justify-between gap-4">
            <div class="flex items-center gap-3.5">
                <img src="/favicon.svg?v=4" alt="Oasis Calls" class="w-12 h-12 rounded-xl shadow">
                <div>
                    <div class="text-xs font-extrabold uppercase tracking-widest text-[#38BDF8]">Oasis Technologies Ltd</div>
                    <h1 class="text-2xl font-extrabold">Oasis Calls — Account &amp; Data Deletion</h1>
                </div>
            </div>
            <div class="flex items-center gap-2 text-xs">
                <a href="/privacy-policy" class="px-3.5 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 font-bold text-slate-200 transition">Privacy Policy</a>
                <a href="/login" class="px-3.5 py-2 rounded-xl bg-[#29B6F6] hover:bg-[#0288D1] font-bold text-white transition">Portal Login</a>
            </div>
        </div>
    </header>

    <main class="max-w-3xl mx-auto p-6 sm:p-10 my-6 bg-white rounded-3xl shadow-sm border border-slate-200/80 space-y-6 text-sm text-slate-700">
        <?php if ($submittedRef !== null): ?>
            <div class="rounded-2xl bg-emerald-50 border border-emerald-200 p-5 space-y-2">
                <p class="text-xs font-extrabold uppercase tracking-wider text-emerald-700">Deletion Request Received</p>
                <p class="text-base font-extrabold text-slate-900">Reference Code: <span class="font-mono text-[#0288D1]"><?= htmlspecialchars($submittedRef) ?></span></p>
                <p class="text-xs text-slate-600">Our Oasis Technologies support team has logged your request and will permanently delete the requested data within <strong>7 business days</strong> (typically within 24 hours) and confirm by email.</p>
            </div>
        <?php endif; ?>

        <?php if ($formError !== null): ?>
            <div class="rounded-xl bg-rose-50 border border-rose-200 p-4 text-rose-700 text-xs font-bold">
                <?= htmlspecialchars($formError) ?>
            </div>
        <?php endif; ?>

        <section class="space-y-2">
            <h2 class="text-lg font-extrabold text-[#0F172A]">How to Delete Your Data Immediately</h2>
            <ul class="list-disc pl-5 space-y-1.5 text-xs sm:text-sm">
                <li><strong>Stop Syncing on Android:</strong> Open <em>Oasis Calls</em> &rarr; <strong>Settings</strong> &rarr; tap <strong>Unpair Device</strong>, or uninstall the app to remove all local Room database call logs from your phone immediately.</li>
                <li><strong>Delete Cloud Call Logs Yourself:</strong> Sign in at <a href="/login" class="text-[#0288D1] font-bold underline">Oasis Calls Portal</a> &rarr; <strong>Settings</strong> &rarr; click <strong>Clear All Call Logs</strong>.</li>
                <li><strong>Request Full Account &amp; Organization Deletion:</strong> Submit the verified form below and we will permanently erase your account, paired device records, synced call logs, notes, and leads.</li>
            </ul>
        </section>

        <form method="POST" action="/delete-account" class="space-y-4 pt-3 border-t border-slate-100">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
            <h3 class="text-base font-extrabold text-[#0F172A]">Submit Deletion Request</h3>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold text-slate-600 mb-1">Registered Account Email *</label>
                    <input type="email" name="email" required placeholder="you@company.co.tz"
                           class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3.5 py-2.5 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-600 mb-1">Organization / Workspace Name</label>
                    <input type="text" name="organization" placeholder="e.g. Somait Institute"
                           class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3.5 py-2.5 text-sm">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold text-slate-600 mb-1">Paired Phone Number (Optional)</label>
                    <input type="text" name="phone_number" placeholder="+255 7XX XXX XXX"
                           class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3.5 py-2.5 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-600 mb-1">What Should Be Deleted?</label>
                    <select name="scope" class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3.5 py-2.5 text-sm font-semibold">
                        <option value="full_account">Delete Entire Account &amp; All Synced Data</option>
                        <option value="call_logs_only">Delete Synced Call Logs Only (Keep Account)</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-600 mb-1">Additional Details (Optional)</label>
                <textarea name="reason" rows="3" placeholder="Any extra instructions for our support team..."
                          class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3.5 py-2.5 text-sm"></textarea>
            </div>

            <button type="submit" class="px-6 py-3 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-sm font-extrabold shadow-sm transition">
                Submit Verified Deletion Request
            </button>
        </form>

        <p class="text-xs text-slate-500 pt-2 border-t border-slate-100">
            Questions? Email <a href="mailto:admin@oasistech.co.tz" class="text-[#0288D1] font-bold underline">admin@oasistech.co.tz</a>. Data deleted includes synced call logs, contact names, call notes, leads, device pairing tokens, and portal user credentials. Financial invoices required by tax law may be retained only as legally mandated.
        </p>
    </main>
</body>
</html>
    <?php
    exit;
}
