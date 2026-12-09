<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

/**
 * Bulk SMS TZ (bulksms.fasthub.co.tz / bulksms.tz) Automated Follow-Up Engine
 * - Triggers strictly server-side (100% Google Play compliant, zero Android SEND_SMS permission)
 * - Auto-queues unanswered outbound calls into Leads & Dialer with configurable cooldown (default 4h)
 * - Sends branded Bulk SMS TZ messages with strict per-number cooldown (default 24h) & audit logs
 */

const OASIS_BULKSMS_TZ_DEFAULT_URL = 'https://bulksms.fasthub.co.tz/api/sms/send';

/**
 * Format a Tanzanian / East African phone number to Bulk SMS TZ MSISDN format (digits only, no leading +).
 * Examples: "+255 659 699 101" -> "255659699101", "0712345678" -> "255712345678".
 */
function oasisFormatTzMsisdn(string $rawPhone): string
{
    $digits = preg_replace('/\D+/', '', trim($rawPhone)) ?: '';
    if ($digits === '' || strlen($digits) < 9) {
        return '';
    }
    if (str_starts_with($digits, '00') && strlen($digits) >= 11) {
        $digits = substr($digits, 2);
    }
    if (strlen($digits) === 10 && str_starts_with($digits, '0')) {
        return '255' . substr($digits, 1);
    }
    if (strlen($digits) === 9 && (str_starts_with($digits, '6') || str_starts_with($digits, '7'))) {
        return '255' . $digits;
    }
    if (strlen($digits) >= 10 && strlen($digits) <= 15) {
        return $digits;
    }
    return '';
}

function oasisGetBulkSmsSettings(PDO $pdo, array $tenant): array
{
    $tenantId = (int) ($tenant['id'] ?? 0);
    $defaults = [
        'tenant_id' => $tenantId,
        'is_enabled' => 0,
        'api_url' => OASIS_BULKSMS_TZ_DEFAULT_URL,
        'client_id' => '',
        'client_secret' => '',
        'sender_id' => '',
        'trigger_unanswered_outbound' => 1,
        'trigger_missed_inbound' => 0,
        'auto_queue_leads' => 1,
        'cooldown_hours' => 4,
        'sms_cooldown_hours' => 24,
        'outbound_template' => 'Hi {client_name}, we tried reaching you from {company_name}. Please call us back or WhatsApp {company_phone} when free.',
        'inbound_template' => 'Hi {client_name}, sorry we missed your call at {company_name}. Our team will call you back shortly, or WhatsApp {company_phone}.',
        'updated_at' => null,
    ];
    if ($tenantId <= 0) {
        return $defaults;
    }
    try {
        $stmt = $pdo->prepare("SELECT * FROM sms_automation_settings WHERE tenant_id = ? LIMIT 1");
        $stmt->execute([$tenantId]);
        $row = $stmt->fetch();
        if (is_array($row)) {
            return array_merge($defaults, $row);
        }
    } catch (\Throwable $ignored) {
    }
    return $defaults;
}

function oasisRenderSmsTemplate(string $template, array $vars): string
{
    $clientName = trim((string) ($vars['client_name'] ?? ''));
    if ($clientName === '' || preg_match('/^[\d+\-\s()]+$/', $clientName)) {
        $clientName = 'there';
    }
    $companyName = trim((string) ($vars['company_name'] ?? 'our team')) ?: 'our team';
    $companyPhone = trim((string) ($vars['company_phone'] ?? 'us')) ?: 'us';
    $agentName = trim((string) ($vars['agent_name'] ?? 'our team')) ?: 'our team';

    $rendered = strtr($template, [
        '{client_name}' => $clientName,
        '{company_name}' => $companyName,
        '{company_phone}' => $companyPhone,
        '{agent_name}' => $agentName,
        '{time}' => date('H:i'),
    ]);
    $rendered = preg_replace('/\s{2,}/', ' ', trim($rendered)) ?: $rendered;
    return mb_substr($rendered, 0, 480);
}

/**
 * Send a single SMS via Bulk SMS TZ (FastHub API: POST /api/sms/send).
 * Uses SSRF validation so outbound URLs can never target localhost or private network IPs.
 */
function oasisSendBulkSmsTz(
    string $apiUrl,
    string $clientId,
    string $clientSecret,
    string $senderId,
    string $msisdn,
    string $text,
    string $reference
): array {
    $url = trim($apiUrl) ?: OASIS_BULKSMS_TZ_DEFAULT_URL;
    if (function_exists('oasisValidatePublicWebhookUrl')) {
        $check = oasisValidatePublicWebhookUrl($url);
        if (empty($check['ok'])) {
            return ['ok' => false, 'http_status' => 0, 'response' => '', 'error' => 'Blocked unsafe API URL: ' . ($check['error'] ?? 'Invalid URL')];
        }
    }

    if ($clientId === '' || $clientSecret === '' || $senderId === '') {
        return ['ok' => false, 'http_status' => 0, 'response' => '', 'error' => 'Bulk SMS TZ Client ID, Client Secret, and Sender ID are required.'];
    }
    if ($msisdn === '' || $text === '') {
        return ['ok' => false, 'http_status' => 0, 'response' => '', 'error' => 'Valid MSISDN and message text are required.'];
    }

    $payload = [
        'auth' => [
            'clientId' => $clientId,
            'clientSecret' => $clientSecret,
        ],
        'messages' => [
            [
                'text' => $text,
                'msisdn' => $msisdn,
                'source' => $senderId,
                'reference' => $reference,
            ],
        ],
    ];
    $jsonBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonBody,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($resp === false) {
            return ['ok' => false, 'http_status' => $httpCode, 'response' => '', 'error' => $err ?: 'Network error connecting to Bulk SMS TZ'];
        }
        $ok = ($httpCode >= 200 && $httpCode < 300);
        return [
            'ok' => $ok,
            'http_status' => $httpCode,
            'response' => substr((string) $resp, 0, 500),
            'error' => $ok ? null : ('HTTP ' . $httpCode . ': ' . substr((string) $resp, 0, 200)),
        ];
    }

    // Stream fallback when curl extension is unavailable
    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
            'content' => $jsonBody,
            'timeout' => 12,
            'ignore_errors' => true,
        ],
    ]);
    $resp = @file_get_contents($url, false, $ctx);
    $httpCode = 0;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $httpCode = (int) $m[1];
    }
    if ($resp === false) {
        return ['ok' => false, 'http_status' => $httpCode, 'response' => '', 'error' => 'Failed to reach Bulk SMS TZ endpoint'];
    }
    $ok = ($httpCode >= 200 && $httpCode < 300);
    return [
        'ok' => $ok,
        'http_status' => $httpCode,
        'response' => substr((string) $resp, 0, 500),
        'error' => $ok ? null : ('HTTP ' . $httpCode . ': ' . substr((string) $resp, 0, 200)),
    ];
}

/**
 * Process automated follow-ups for newly synced recent calls:
 * 1) Auto-queue unanswered outbound calls into Leads & Dialer with configurable cooldown (default 4h)
 * 2) Trigger Bulk SMS TZ message when enabled, respecting strict per-client SMS cooldown (default 24h)
 */
function oasisProcessCallAutoFollowUps(
    PDO $pdo,
    array $agent,
    array $newlyInsertedCalls,
    ?callable $transport = null
): array {
    $summary = [
        'queued_leads' => 0,
        'sms_sent' => 0,
        'sms_failed' => 0,
        'sms_skipped_cooldown' => 0,
    ];
    if (empty($newlyInsertedCalls)) {
        return $summary;
    }

    $tenantId = (int) ($agent['tenant_id'] ?? 0);
    $agentId = (int) ($agent['id'] ?? 0);
    if ($tenantId <= 0) {
        return $summary;
    }

    $tStmt = $pdo->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
    $tStmt->execute([$tenantId]);
    $tenant = $tStmt->fetch();
    if (!$tenant) {
        return $summary;
    }

    $cfg = oasisGetBulkSmsSettings($pdo, $tenant);
    $autoQueue = (int) ($cfg['auto_queue_leads'] ?? 1) === 1;
    $smsEnabled = (int) ($cfg['is_enabled'] ?? 0) === 1
        && trim((string) ($cfg['client_id'] ?? '')) !== ''
        && trim((string) ($cfg['client_secret'] ?? '')) !== ''
        && trim((string) ($cfg['sender_id'] ?? '')) !== '';
    $trigOutbound = (int) ($cfg['trigger_unanswered_outbound'] ?? 1) === 1;
    $trigInbound = (int) ($cfg['trigger_missed_inbound'] ?? 0) === 1;

    if (!$autoQueue && !$smsEnabled) {
        return $summary;
    }

    $leadCooldownHrs = max(1, min(48, (int) ($cfg['cooldown_hours'] ?? 4)));
    $smsCooldownHrs = max(1, min(168, (int) ($cfg['sms_cooldown_hours'] ?? 24)));
    $nowTs = time();
    $nowIso = gmdate('Y-m-d H:i:s', $nowTs);
    $recentCutoffMs = ($nowTs - 7200) * 1000; // Only trigger on fresh calls from the last 2 hours (never historical imports!)
    $nextFollowupMs = ($nowTs + ($leadCooldownHrs * 3600)) * 1000;
    $smsCooldownCutoffIso = gmdate('Y-m-d H:i:s', $nowTs - ($smsCooldownHrs * 3600));

    $companyPhone = trim((string) ($tenant['business_phone'] ?? '')) ?: trim((string) ($agent['phone_number'] ?? '')) ?: 'our office';
    $smsSentThisBatch = 0;

    foreach ($newlyInsertedCalls as $call) {
        $callTs = (int) ($call['call_timestamp'] ?? 0);
        if ($callTs > 0 && $callTs < 100000000000) {
            $callTs *= 1000; // normalize seconds -> ms if needed
        }
        if ($callTs < $recentCutoffMs) {
            continue; // Skip historical/backfilled calls
        }

        $callType = strtoupper((string) ($call['call_type'] ?? ''));
        $duration = (int) ($call['duration_seconds'] ?? 0);
        $isUnansweredOutbound = ($callType === 'OUTGOING' && $duration === 0);
        $isMissedInbound = ($callType === 'MISSED');

        if (!$isUnansweredOutbound && !$isMissedInbound) {
            continue;
        }

        $clientPhone = trim((string) ($call['client_phone'] ?? ''));
        $normPhone = trim((string) ($call['normalized_phone'] ?? PortalEngine::normalizePhone($clientPhone)));
        $contactName = trim((string) ($call['contact_name'] ?? ''));
        if ($clientPhone === '' || $normPhone === '') {
            continue;
        }

        // 1. Auto-Queue Unanswered Outbound Calls into Leads & Dialer with Cooldown
        if ($autoQueue && $isUnansweredOutbound) {
            $lStmt = $pdo->prepare("SELECT id, next_followup_at FROM leads WHERE tenant_id = ? AND normalized_phone = ? LIMIT 1");
            $lStmt->execute([$tenantId, $normPhone]);
            $existingLead = $lStmt->fetch();
            if (!$existingLead) {
                $pdo->prepare("
                    INSERT INTO leads (tenant_id, agent_id, name, phone_number, normalized_phone, stage, assigned_campaign, notes, next_followup_at, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, 'FOLLOW_UP', 'Unanswered Follow-Up', ?, ?, ?, ?)
                ")->execute([
                    $tenantId,
                    $agentId ?: null,
                    $contactName !== '' ? $contactName : $clientPhone,
                    $clientPhone,
                    $normPhone,
                    "Auto-queued after unanswered outbound call ({$leadCooldownHrs}h retry cooldown).",
                    $nextFollowupMs,
                    $nowIso,
                    $nowIso,
                ]);
                $summary['queued_leads']++;
            } else {
                $existingNext = (int) ($existingLead['next_followup_at'] ?? 0);
                if ($existingNext > 0 && $existingNext < 100000000000) {
                    $existingNext *= 1000;
                }
                if ($existingNext <= ($nowTs * 1000)) {
                    $pdo->prepare("
                        UPDATE leads
                        SET stage = 'FOLLOW_UP', next_followup_at = ?, updated_at = ?
                        WHERE id = ? AND tenant_id = ?
                    ")->execute([$nextFollowupMs, $nowIso, (int) $existingLead['id'], $tenantId]);
                    $summary['queued_leads']++;
                }
            }
        }

        // 2. Automated Bulk SMS TZ Follow-Up (strictly capped + per-client cooldown)
        $shouldSendSms = $smsEnabled && (
            ($isUnansweredOutbound && $trigOutbound) ||
            ($isMissedInbound && $trigInbound)
        );
        if (!$shouldSendSms || $smsSentThisBatch >= 10) {
            continue;
        }

        $msisdn = oasisFormatTzMsisdn($clientPhone);
        if ($msisdn === '') {
            continue;
        }

        // Cooldown guard: do not SMS the same number again within sms_cooldown_hours
        $cdStmt = $pdo->prepare("
            SELECT 1 FROM sms_followup_logs
            WHERE tenant_id = ? AND msisdn = ? AND status = 'SENT' AND created_at >= ?
            LIMIT 1
        ");
        $cdStmt->execute([$tenantId, $msisdn, $smsCooldownCutoffIso]);
        if ($cdStmt->fetchColumn()) {
            $summary['sms_skipped_cooldown']++;
            continue;
        }

        $triggerType = $isUnansweredOutbound ? 'UNANSWERED_OUTBOUND' : 'MISSED_INBOUND';
        $tpl = $isUnansweredOutbound ? (string) $cfg['outbound_template'] : (string) $cfg['inbound_template'];
        $msgText = oasisRenderSmsTemplate($tpl, [
            'client_name' => $contactName,
            'company_name' => (string) $tenant['name'],
            'company_phone' => $companyPhone,
            'agent_name' => (string) ($agent['name'] ?? 'Our Team'),
        ]);
        $reference = 'oas_' . bin2hex(random_bytes(12)); // 28 chars (>= 20 chars required by Bulk SMS TZ)

        $res = $transport
            ? $transport((string) $cfg['api_url'], (string) $cfg['client_id'], (string) $cfg['client_secret'], (string) $cfg['sender_id'], $msisdn, $msgText, $reference)
            : oasisSendBulkSmsTz((string) $cfg['api_url'], (string) $cfg['client_id'], (string) $cfg['client_secret'], (string) $cfg['sender_id'], $msisdn, $msgText, $reference);

        $status = !empty($res['ok']) ? 'SENT' : 'FAILED';
        $pdo->prepare("
            INSERT INTO sms_followup_logs (
                tenant_id, agent_id, call_log_id, client_phone, msisdn, trigger_type,
                message_text, sender_id, reference, status, http_status, response_snippet, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $tenantId,
            $agentId ?: null,
            (int) ($call['call_log_id'] ?? 0) ?: null,
            $clientPhone,
            $msisdn,
            $triggerType,
            $msgText,
            (string) $cfg['sender_id'],
            $reference,
            $status,
            (int) ($res['http_status'] ?? 0),
            substr((string) ($res['error'] ?? $res['response'] ?? ''), 0, 400),
            $nowIso,
        ]);

        if (function_exists('oasisDebugLog')) {
            oasisDebugLog(
                $pdo,
                $status === 'SENT' ? 'API' : 'ERROR',
                'bulksms_tz',
                $status === 'SENT'
                    ? "Bulk SMS TZ follow-up sent to {$msisdn} ({$triggerType})"
                    : "Bulk SMS TZ follow-up failed for {$msisdn}: " . ($res['error'] ?? 'Unknown error'),
                ['msisdn' => $msisdn, 'trigger' => $triggerType, 'http_status' => $res['http_status'] ?? 0, 'reference' => $reference],
                $tenantId
            );
        }

        if ($status === 'SENT') {
            $summary['sms_sent']++;
        } else {
            $summary['sms_failed']++;
        }
        $smsSentThisBatch++;
    }

    return $summary;
}

/**
 * Handle web portal POST actions for Bulk SMS TZ settings & test send.
 */
function handleOasisBulkSmsActions(PortalEngine $engine, array $tenant, int $tenantId, string $method, string $uri): void
{
    if ($method !== 'POST' || !str_starts_with($uri, '/automation/sms/')) {
        return;
    }

    $pdo = $engine->pdo;
    $now = gmdate('Y-m-d H:i:s');
    $existing = oasisGetBulkSmsSettings($pdo, $tenant);

    if ($uri === '/automation/sms/save') {
        $isEnabled = !empty($_POST['is_enabled']) ? 1 : 0;
        $apiUrl = trim((string) ($_POST['api_url'] ?? '')) ?: OASIS_BULKSMS_TZ_DEFAULT_URL;
        $clientId = trim((string) ($_POST['client_id'] ?? ''));
        $newSecret = trim((string) ($_POST['client_secret'] ?? ''));
        $clientSecret = $newSecret !== '' ? $newSecret : (string) ($existing['client_secret'] ?? '');
        $senderId = substr(trim((string) ($_POST['sender_id'] ?? '')), 0, 20);
        $trigOut = !empty($_POST['trigger_unanswered_outbound']) ? 1 : 0;
        $trigIn = !empty($_POST['trigger_missed_inbound']) ? 1 : 0;
        $autoQueue = !empty($_POST['auto_queue_leads']) ? 1 : 0;
        $cooldownHrs = max(1, min(48, (int) ($_POST['cooldown_hours'] ?? 4)));
        $smsCooldownHrs = max(1, min(168, (int) ($_POST['sms_cooldown_hours'] ?? 24)));
        $outTpl = trim((string) ($_POST['outbound_template'] ?? '')) ?: (string) $existing['outbound_template'];
        $inTpl = trim((string) ($_POST['inbound_template'] ?? '')) ?: (string) $existing['inbound_template'];

        if (function_exists('oasisValidatePublicWebhookUrl')) {
            $check = oasisValidatePublicWebhookUrl($apiUrl);
            if (empty($check['ok'])) {
                $_SESSION['flash_error'] = 'Invalid Bulk SMS TZ API URL: ' . ($check['error'] ?? 'Blocked for security');
                header('Location: /?tab=leads#bulksms-tz');
                exit;
            }
        }

        if ($isEnabled === 1 && ($clientId === '' || $clientSecret === '' || $senderId === '')) {
            $_SESSION['flash_error'] = 'Please enter your Bulk SMS TZ Client ID, Client Secret, and approved Sender ID before enabling automated SMS.';
            header('Location: /?tab=leads#bulksms-tz');
            exit;
        }

        $pdo->prepare("
            INSERT INTO sms_automation_settings (
                tenant_id, is_enabled, api_url, client_id, client_secret, sender_id,
                trigger_unanswered_outbound, trigger_missed_inbound, auto_queue_leads,
                cooldown_hours, sms_cooldown_hours, outbound_template, inbound_template, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(tenant_id) DO UPDATE SET
                is_enabled = excluded.is_enabled,
                api_url = excluded.api_url,
                client_id = excluded.client_id,
                client_secret = excluded.client_secret,
                sender_id = excluded.sender_id,
                trigger_unanswered_outbound = excluded.trigger_unanswered_outbound,
                trigger_missed_inbound = excluded.trigger_missed_inbound,
                auto_queue_leads = excluded.auto_queue_leads,
                cooldown_hours = excluded.cooldown_hours,
                sms_cooldown_hours = excluded.sms_cooldown_hours,
                outbound_template = excluded.outbound_template,
                inbound_template = excluded.inbound_template,
                updated_at = excluded.updated_at
        ")->execute([
            $tenantId, $isEnabled, $apiUrl, $clientId, $clientSecret, $senderId,
            $trigOut, $trigIn, $autoQueue, $cooldownHrs, $smsCooldownHrs, $outTpl, $inTpl, $now,
        ]);

        $_SESSION['flash_status'] = $isEnabled === 1
            ? "Bulk SMS TZ automated follow-ups enabled (Sender ID: {$senderId}, {$cooldownHrs}h dialer cooldown, {$smsCooldownHrs}h SMS cooldown)."
            : 'Saved Bulk SMS TZ & follow-up settings (Auto-SMS currently paused).';
        header('Location: /?tab=leads#bulksms-tz');
        exit;
    }

    if ($uri === '/automation/sms/test') {
        $testPhone = trim((string) ($_POST['test_phone'] ?? ''));
        $msisdn = oasisFormatTzMsisdn($testPhone);
        if ($msisdn === '') {
            $_SESSION['flash_error'] = 'Enter a valid Tanzanian phone number (e.g. +255 659 699 101 or 0712 345 678).';
            header('Location: /?tab=leads#bulksms-tz');
            exit;
        }
        if (trim((string) $existing['client_id']) === '' || trim((string) $existing['client_secret']) === '' || trim((string) $existing['sender_id']) === '') {
            $_SESSION['flash_error'] = 'Save your Bulk SMS TZ Client ID, Client Secret, and Sender ID first before sending a test SMS.';
            header('Location: /?tab=leads#bulksms-tz');
            exit;
        }

        $companyPhone = trim((string) ($tenant['business_phone'] ?? '')) ?: '+255 659 699 101';
        $customMsg = trim((string) ($_POST['test_message'] ?? ''));
        $msgText = $customMsg !== '' ? mb_substr($customMsg, 0, 480) : oasisRenderSmsTemplate((string) $existing['outbound_template'], [
            'client_name' => 'Test Client',
            'company_name' => (string) $tenant['name'],
            'company_phone' => $companyPhone,
            'agent_name' => 'Sales Team',
        ]);
        $reference = 'oas_' . bin2hex(random_bytes(12));
        $res = oasisSendBulkSmsTz(
            (string) $existing['api_url'],
            (string) $existing['client_id'],
            (string) $existing['client_secret'],
            (string) $existing['sender_id'],
            $msisdn,
            $msgText,
            $reference
        );
        $status = !empty($res['ok']) ? 'SENT' : 'FAILED';
        $pdo->prepare("
            INSERT INTO sms_followup_logs (
                tenant_id, agent_id, call_log_id, client_phone, msisdn, trigger_type,
                message_text, sender_id, reference, status, http_status, response_snippet, created_at
            ) VALUES (?, NULL, NULL, ?, ?, 'MANUAL_TEST', ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $tenantId,
            $testPhone,
            $msisdn,
            $msgText,
            (string) $existing['sender_id'],
            $reference,
            $status,
            (int) ($res['http_status'] ?? 0),
            substr((string) ($res['error'] ?? $res['response'] ?? ''), 0, 400),
            $now,
        ]);

        if ($status === 'SENT') {
            $_SESSION['flash_status'] = "Test SMS accepted by Bulk SMS TZ for {$msisdn} (HTTP {$res['http_status']}).";
        } else {
            $_SESSION['flash_error'] = 'Bulk SMS TZ test failed: ' . ($res['error'] ?: 'Check Client ID, Client Secret, and approved Sender ID.');
        }
        header('Location: /?tab=leads#bulksms-tz');
        exit;
    }
}

/**
 * Render the Bulk SMS TZ Automated Follow-Ups panel inside Leads & Dialer (/?tab=leads).
 */
function renderOasisBulkSmsSection(PDO $pdo, array $tenant, string $csrfToken): void
{
    $tenantId = (int) ($tenant['id'] ?? 0);
    $cfg = oasisGetBulkSmsSettings($pdo, $tenant);
    $hasSecret = trim((string) ($cfg['client_secret'] ?? '')) !== '';
    $isEnabled = (int) ($cfg['is_enabled'] ?? 0) === 1;

    $logStmt = $pdo->prepare("
        SELECT * FROM sms_followup_logs
        WHERE tenant_id = ?
        ORDER BY id DESC
        LIMIT 25
    ");
    $logStmt->execute([$tenantId]);
    $smsLogs = $logStmt->fetchAll();

    $sentCount = (int) ($pdo->query("SELECT COUNT(*) FROM sms_followup_logs WHERE tenant_id = {$tenantId} AND status = 'SENT'")->fetchColumn() ?: 0);
    $failedCount = (int) ($pdo->query("SELECT COUNT(*) FROM sms_followup_logs WHERE tenant_id = {$tenantId} AND status = 'FAILED'")->fetchColumn() ?: 0);
    ?>
    <div id="bulksms-tz" class="mt-6 space-y-6">
        <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
            <div class="flex flex-wrap items-start justify-between gap-3 mb-5">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="text-base font-bold text-[#1A1D21] dark:text-white">Automated Follow-Up SMS (Bulk SMS TZ)</h3>
                        <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold <?= $isEnabled ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : 'bg-slate-100 dark:bg-slate-800 text-slate-500 dark:text-slate-400' ?>">
                            <?= $isEnabled ? 'AUTO-SMS LIVE' : 'AUTO-SMS PAUSED' ?>
                        </span>
                    </div>
                    <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                        When an outgoing call goes unanswered (0s talk time), automatically queue the client with a <strong><?= (int) $cfg['cooldown_hours'] ?>-hour dialer cooldown</strong> and send a branded SMS via <strong>Bulk SMS TZ</strong> — 100% server-side &amp; Google Play safe.
                    </p>
                </div>
                <div class="flex items-center gap-2 text-xs">
                    <span class="px-2.5 py-1 rounded-lg bg-emerald-500/10 text-emerald-700 dark:text-emerald-400 font-bold"><?= $sentCount ?> Sent</span>
                    <?php if ($failedCount > 0): ?>
                        <span class="px-2.5 py-1 rounded-lg bg-rose-500/10 text-rose-600 dark:text-rose-400 font-bold"><?= $failedCount ?> Failed</span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <!-- Left 2 Cols: Bulk SMS TZ Credentials, Rules & Templates -->
                <form method="POST" action="/automation/sms/save" class="lg:col-span-2 space-y-4">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <label class="flex items-start gap-2.5 p-3 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] cursor-pointer">
                            <input type="checkbox" name="is_enabled" value="1" <?= $isEnabled ? 'checked' : '' ?> class="mt-0.5 w-4 h-4 accent-[#0288D1]">
                            <span class="text-xs">
                                <strong class="block text-[#1A1D21] dark:text-white">Enable Bulk SMS TZ</strong>
                                <span class="text-[11px] text-slate-500">Send automated SMS</span>
                            </span>
                        </label>
                        <label class="flex items-start gap-2.5 p-3 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] cursor-pointer">
                            <input type="checkbox" name="trigger_unanswered_outbound" value="1" <?= (int) $cfg['trigger_unanswered_outbound'] === 1 ? 'checked' : '' ?> class="mt-0.5 w-4 h-4 accent-[#0288D1]">
                            <span class="text-xs">
                                <strong class="block text-[#1A1D21] dark:text-white">Unanswered Outbound</strong>
                                <span class="text-[11px] text-slate-500">Outgoing call with 0s duration</span>
                            </span>
                        </label>
                        <label class="flex items-start gap-2.5 p-3 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] cursor-pointer">
                            <input type="checkbox" name="auto_queue_leads" value="1" <?= (int) $cfg['auto_queue_leads'] === 1 ? 'checked' : '' ?> class="mt-0.5 w-4 h-4 accent-[#0288D1]">
                            <span class="text-xs">
                                <strong class="block text-[#1A1D21] dark:text-white">Auto-Queue Leads</strong>
                                <span class="text-[11px] text-slate-500">Add to dialer with cooldown</span>
                            </span>
                        </label>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-xs font-bold mb-1">Bulk SMS TZ Client ID</label>
                            <input type="text" name="client_id" value="<?= htmlspecialchars((string) ($cfg['client_id'] ?? '')) ?>" placeholder="Your FastHub / Bulk SMS TZ clientId"
                                   class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2 text-xs font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-bold mb-1">
                                Client Secret
                                <?php if ($hasSecret): ?><span class="text-[10px] text-emerald-500 font-semibold ml-1">(Saved ✓)</span><?php endif; ?>
                            </label>
                            <input type="password" name="client_secret" value="" placeholder="<?= $hasSecret ? 'Leave blank to keep saved secret' : 'Your clientSecret' ?>"
                                   class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2 text-xs font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-bold mb-1">Approved Sender ID</label>
                            <input type="text" name="sender_id" maxlength="20" value="<?= htmlspecialchars((string) ($cfg['sender_id'] ?? '')) ?>" placeholder="e.g. OASISTECH"
                                   class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2 text-xs font-mono uppercase">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-xs font-bold mb-1">Dialer Retry Cooldown (Hours)</label>
                            <input type="number" min="1" max="48" name="cooldown_hours" value="<?= (int) $cfg['cooldown_hours'] ?>"
                                   class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2 text-xs font-bold">
                        </div>
                        <div>
                            <label class="block text-xs font-bold mb-1">SMS Cooldown per Client (Hours)</label>
                            <input type="number" min="1" max="168" name="sms_cooldown_hours" value="<?= (int) $cfg['sms_cooldown_hours'] ?>"
                                   class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2 text-xs font-bold">
                        </div>
                        <div>
                            <label class="block text-xs font-bold mb-1">Bulk SMS TZ Endpoint URL</label>
                            <input type="url" name="api_url" value="<?= htmlspecialchars((string) ($cfg['api_url'] ?: OASIS_BULKSMS_TZ_DEFAULT_URL)) ?>"
                                   class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2 text-xs font-mono">
                        </div>
                    </div>

                    <div>
                        <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
                            <label class="text-xs font-bold">Unanswered Outbound SMS Message</label>
                            <span class="text-[10px] text-slate-400">Variables: <code>{client_name}</code> <code>{company_name}</code> <code>{company_phone}</code> <code>{agent_name}</code></span>
                        </div>
                        <textarea name="outbound_template" rows="2" maxlength="480"
                                  class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2 text-xs"><?= htmlspecialchars((string) $cfg['outbound_template']) ?></textarea>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                        <label class="inline-flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300 cursor-pointer">
                            <input type="checkbox" name="trigger_missed_inbound" value="1" <?= (int) $cfg['trigger_missed_inbound'] === 1 ? 'checked' : '' ?> class="w-4 h-4 accent-[#0288D1]">
                            <span>Also auto-SMS on missed incoming calls</span>
                        </label>
                        <button type="submit" class="px-5 py-2.5 rounded-xl bg-[#061826] dark:bg-[#29B6F6] text-white dark:text-[#061826] text-xs font-extrabold hover:opacity-95 transition">
                            Save Bulk SMS TZ Settings
                        </button>
                    </div>
                </form>

                <!-- Right Col: Send Live Test SMS -->
                <div class="rounded-xl bg-slate-50 dark:bg-[#1A2232] border border-slate-200 dark:border-slate-700 p-4 flex flex-col justify-between gap-4">
                    <div>
                        <h4 class="text-sm font-bold text-[#1A1D21] dark:text-white">Send Live Test SMS</h4>
                        <p class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">
                            Verify your Bulk SMS TZ credentials &amp; approved Sender ID by sending a real test message to your phone right now.
                        </p>
                        <form method="POST" action="/automation/sms/test" class="mt-3 space-y-3">
                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                            <div>
                                <label class="block text-[11px] font-bold mb-1">Test Phone Number (TZ)</label>
                                <input type="text" name="test_phone" required placeholder="e.g. +255 659 699 101"
                                       class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-[#111827] px-3 py-2 text-xs font-mono">
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold mb-1">Custom Message (Optional)</label>
                                <textarea name="test_message" rows="2" placeholder="Leave blank to test your Unanswered Outbound template"
                                          class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-[#111827] px-3 py-2 text-xs"></textarea>
                            </div>
                            <button type="submit" class="w-full py-2.5 rounded-xl bg-[#1A73E8] hover:bg-blue-700 text-white text-xs font-extrabold transition">
                                Send Test SMS via Bulk SMS TZ
                            </button>
                        </form>
                    </div>
                    <p class="text-[10px] text-slate-500 dark:text-slate-400 border-t border-slate-200 dark:border-slate-700 pt-2.5">
                        Anti-spam guard: historical/2AM backup imports never trigger SMS, and the same number will not receive duplicate SMS during the cooldown window.
                    </p>
                </div>
            </div>
        </div>

        <!-- Recent Bulk SMS TZ Delivery Log -->
        <?php if (!empty($smsLogs)): ?>
            <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                <h4 class="text-sm font-bold text-[#1A1D21] dark:text-white mb-3">Recent Bulk SMS TZ Follow-Up Log (Last <?= count($smsLogs) ?>)</h4>
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="border-b border-slate-200 dark:border-slate-800 text-[11px] uppercase text-slate-400">
                                <th class="py-2.5 px-2">Time (UTC)</th>
                                <th class="py-2.5 px-2">Recipient</th>
                                <th class="py-2.5 px-2">Trigger</th>
                                <th class="py-2.5 px-2">Message</th>
                                <th class="py-2.5 px-2">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <?php foreach ($smsLogs as $sl): ?>
                                <tr>
                                    <td class="py-2.5 px-2 font-mono text-[11px] text-slate-500 whitespace-nowrap"><?= htmlspecialchars((string) $sl['created_at']) ?></td>
                                    <td class="py-2.5 px-2 font-mono font-semibold whitespace-nowrap"><?= htmlspecialchars((string) $sl['msisdn']) ?></td>
                                    <td class="py-2.5 px-2 whitespace-nowrap">
                                        <span class="px-2 py-0.5 rounded bg-sky-500/15 text-[#0288D1] dark:text-[#38BDF8] text-[10px] font-bold"><?= htmlspecialchars((string) $sl['trigger_type']) ?></span>
                                    </td>
                                    <td class="py-2.5 px-2 max-w-md text-slate-600 dark:text-slate-300">
                                        <p class="truncate"><?= htmlspecialchars((string) $sl['message_text']) ?></p>
                                        <?php if ($sl['status'] !== 'SENT' && !empty($sl['response_snippet'])): ?>
                                            <p class="text-[10px] text-rose-500 font-mono truncate"><?= htmlspecialchars((string) $sl['response_snippet']) ?></p>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-2.5 px-2 whitespace-nowrap">
                                        <span class="px-2 py-0.5 rounded font-bold text-[10px] <?= $sl['status'] === 'SENT' ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : 'bg-rose-500/15 text-rose-600 dark:text-rose-400' ?>">
                                            <?= htmlspecialchars((string) $sl['status']) ?><?= !empty($sl['http_status']) ? (' · ' . (int) $sl['http_status']) : '' ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <?php
}
