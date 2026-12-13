<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

/**
 * Oasis Calls Platform Messaging & Automated Follow-Up Engine
 * - SMS Gateway: OasisTech BulkSMS (https://bulksms.oasistech.co.tz/v1/sms & /v1/balance)
 * - WhatsApp Gateway: Ghala Developer API v2 (https://v2.ghala.io/api/v2/messages & /api/v2/templates)
 * - Master API keys are stored centrally in Super Admin (system_settings) — never exposed to client accounts.
 * - 100% server-side (Google Play compliant; zero Android SEND_SMS permission required).
 */

const OASIS_BULKSMS_DEFAULT_BASE_URL = 'https://bulksms.oasistech.co.tz';
const OASIS_GHALA_DEFAULT_BASE_URL = 'https://v2.ghala.io';

/**
 * Format phone number to international digits WITHOUT '+' (e.g. "255659699101").
 * Required by Ghala API v2 (`to`).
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

/**
 * Format phone number to E.164 WITH leading '+' (e.g. "+255659699101").
 * Recommended by OasisTech BulkSMS (`POST /v1/sms`).
 */
function oasisFormatE164Phone(string $rawPhone): string
{
    $msisdn = oasisFormatTzMsisdn($rawPhone);
    return $msisdn !== '' ? ('+' . $msisdn) : '';
}

function oasisGetSystemSetting(PDO $pdo, string $key, string $default = ''): string
{
    try {
        $stmt = $pdo->prepare("SELECT value FROM system_settings WHERE key = ? LIMIT 1");
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        return ($val !== false && $val !== null) ? (string) $val : $default;
    } catch (\Throwable $e) {
        return $default;
    }
}

function oasisSetSystemSetting(PDO $pdo, string $key, string $value): void
{
    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare("
        INSERT INTO system_settings (key, value, updated_at)
        VALUES (?, ?, ?)
        ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at
    ")->execute([$key, $value, $now]);
}

/**
 * Load global Super Admin gateway credentials for OasisTech BulkSMS & Ghala WhatsApp API.
 */
function oasisGetPlatformGatewayConfig(PDO $pdo): array
{
    return [
        'bulksms' => [
            'enabled' => oasisGetSystemSetting($pdo, 'gateway_bulksms_enabled', '0') === '1',
            'base_url' => rtrim(oasisGetSystemSetting($pdo, 'gateway_bulksms_base_url', OASIS_BULKSMS_DEFAULT_BASE_URL), '/'),
            'api_key' => oasisGetSystemSetting($pdo, 'gateway_bulksms_api_key', ''),
            'sender_id' => oasisGetSystemSetting($pdo, 'gateway_bulksms_sender_id', 'BULK SMS TZ'),
        ],
        'ghala' => [
            'enabled' => oasisGetSystemSetting($pdo, 'gateway_ghala_enabled', '0') === '1',
            'base_url' => rtrim(oasisGetSystemSetting($pdo, 'gateway_ghala_base_url', OASIS_GHALA_DEFAULT_BASE_URL), '/'),
            'access_token' => oasisGetSystemSetting($pdo, 'gateway_ghala_access_token', ''),
            'phone_number_id' => oasisGetSystemSetting($pdo, 'gateway_ghala_phone_number_id', ''),
            'message_mode' => oasisGetSystemSetting($pdo, 'gateway_ghala_message_mode', 'template'), // 'template' | 'text'
            'template_name' => oasisGetSystemSetting($pdo, 'gateway_ghala_template_name', ''),
            'template_language' => oasisGetSystemSetting($pdo, 'gateway_ghala_template_language', 'en_US'),
            'template_params' => oasisGetSystemSetting($pdo, 'gateway_ghala_template_params', ''),
        ],
    ];
}

/**
 * Load per-tenant follow-up automation preferences (including client's own SMS Sender ID & WhatsApp sender/template config).
 */
function oasisGetTenantFollowupSettings(PDO $pdo, array $tenant): array
{
    $tenantId = (int) ($tenant['id'] ?? 0);
    $defaults = [
        'tenant_id' => $tenantId,
        'is_enabled' => 0,
        'whatsapp_enabled' => 0,
        'sender_id' => '',
        'whatsapp_access_token' => '',
        'whatsapp_phone_number_id' => '',
        'whatsapp_message_mode' => 'template',
        'whatsapp_template_name' => '',
        'whatsapp_template_language' => 'en_US',
        'whatsapp_template_params' => '',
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

/**
 * Resolve effective BulkSMS & Ghala WhatsApp config for a specific client workspace.
 * Uses the client's own Sender ID / WhatsApp token / Phone Number ID / Template when filled,
 * falling back cleanly to Super Admin platform credentials.
 */
function oasisResolveTenantEffectiveGateways(array $platformGw, array $tenantCfg): array
{
    $clientSender = trim((string) ($tenantCfg['sender_id'] ?? ''));
    $effectiveSender = $clientSender !== '' ? $clientSender : trim((string) ($platformGw['bulksms']['sender_id'] ?? ''));

    $clientWaToken = trim((string) ($tenantCfg['whatsapp_access_token'] ?? ''));
    $clientWaPhoneId = trim((string) ($tenantCfg['whatsapp_phone_number_id'] ?? ''));
    $clientWaTpl = trim((string) ($tenantCfg['whatsapp_template_name'] ?? ''));
    $clientWaLang = trim((string) ($tenantCfg['whatsapp_template_language'] ?? ''));
    $clientWaMode = strtolower(trim((string) ($tenantCfg['whatsapp_message_mode'] ?? '')));
    $clientWaParams = trim((string) ($tenantCfg['whatsapp_template_params'] ?? ''));

    $hasClientWaToken = $clientWaToken !== '';
    $effectiveWaToken = $hasClientWaToken ? $clientWaToken : trim((string) ($platformGw['ghala']['access_token'] ?? ''));
    $effectiveWaPhoneId = $clientWaPhoneId !== '' ? $clientWaPhoneId : trim((string) ($platformGw['ghala']['phone_number_id'] ?? ''));
    $effectiveWaMode = in_array($clientWaMode, ['template', 'text'], true) ? $clientWaMode : ($platformGw['ghala']['message_mode'] ?? 'template');
    $effectiveWaTpl = $clientWaTpl !== '' ? $clientWaTpl : trim((string) ($platformGw['ghala']['template_name'] ?? ''));
    $effectiveWaLang = $clientWaLang !== '' ? $clientWaLang : trim((string) ($platformGw['ghala']['template_language'] ?? 'en_US'));
    $effectiveWaParams = ($clientWaTpl !== '') ? $clientWaParams : (string) ($platformGw['ghala']['template_params'] ?? '');

    return [
        'bulksms' => [
            'ready' => $platformGw['bulksms']['enabled'] && trim((string) $platformGw['bulksms']['api_key']) !== '' && $effectiveSender !== '',
            'base_url' => (string) $platformGw['bulksms']['base_url'],
            'api_key' => (string) $platformGw['bulksms']['api_key'],
            'sender_id' => $effectiveSender,
        ],
        'ghala' => [
            'ready' => ($hasClientWaToken || $platformGw['ghala']['enabled']) && $effectiveWaToken !== '',
            'base_url' => (string) $platformGw['ghala']['base_url'],
            'access_token' => $effectiveWaToken,
            'phone_number_id' => $effectiveWaPhoneId,
            'message_mode' => $effectiveWaMode,
            'template_name' => $effectiveWaTpl,
            'template_language' => $effectiveWaLang ?: 'en_US',
            'template_params' => $effectiveWaParams,
        ],
    ];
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
    return mb_substr($rendered, 0, 1000);
}

/**
 * Low-level safe HTTP JSON helper with SSRF protection.
 */
function oasisHttpJsonRequest(string $method, string $url, array $headers, ?array $body = null, int $timeoutSec = 15): array
{
    $cleanUrl = trim($url);
    if (function_exists('oasisValidatePublicWebhookUrl')) {
        $check = oasisValidatePublicWebhookUrl($cleanUrl);
        if (empty($check['ok'])) {
            return ['ok' => false, 'http_status' => 0, 'response' => '', 'json' => null, 'error' => 'Blocked unsafe API URL: ' . ($check['error'] ?? 'Invalid URL')];
        }
    }

    $jsonBody = ($body !== null) ? json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;

    if (function_exists('curl_init')) {
        $ch = curl_init($cleanUrl);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => $timeoutSec,
            CURLOPT_SSL_VERIFYPEER => true,
        ];
        if ($jsonBody !== null) {
            $opts[CURLOPT_POSTFIELDS] = $jsonBody;
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($resp === false) {
            return ['ok' => false, 'http_status' => $httpCode, 'response' => '', 'json' => null, 'error' => $err ?: 'Network error'];
        }
        $decoded = json_decode((string) $resp, true);
        $ok = ($httpCode >= 200 && $httpCode < 300);
        return [
            'ok' => $ok,
            'http_status' => $httpCode,
            'response' => substr((string) $resp, 0, 600),
            'json' => is_array($decoded) ? $decoded : null,
            'error' => $ok ? null : ('HTTP ' . $httpCode . ': ' . substr((string) $resp, 0, 240)),
        ];
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => strtoupper($method),
            'header' => implode("\r\n", $headers) . "\r\n",
            'content' => $jsonBody ?? '',
            'timeout' => $timeoutSec,
            'ignore_errors' => true,
        ],
    ]);
    $resp = @file_get_contents($cleanUrl, false, $ctx);
    $httpCode = 0;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $httpCode = (int) $m[1];
    }
    if ($resp === false) {
        return ['ok' => false, 'http_status' => $httpCode, 'response' => '', 'json' => null, 'error' => 'Failed to reach API endpoint'];
    }
    $decoded = json_decode((string) $resp, true);
    $ok = ($httpCode >= 200 && $httpCode < 300);
    return [
        'ok' => $ok,
        'http_status' => $httpCode,
        'response' => substr((string) $resp, 0, 600),
        'json' => is_array($decoded) ? $decoded : null,
        'error' => $ok ? null : ('HTTP ' . $httpCode . ': ' . substr((string) $resp, 0, 240)),
    ];
}

/**
 * Send an SMS via OasisTech BulkSMS (`POST https://bulksms.oasistech.co.tz/v1/sms`).
 */
function oasisSendOasisBulkSms(
    string $baseUrl,
    string $apiKey,
    string $senderId,
    string $toPhone,
    string $message,
    string $idempotencyKey
): array {
    $e164 = oasisFormatE164Phone($toPhone);
    if ($apiKey === '' || $senderId === '') {
        return ['ok' => false, 'http_status' => 0, 'response' => '', 'error' => 'OasisTech BulkSMS API Key and Sender ID are required.'];
    }
    if ($e164 === '' || trim($message) === '') {
        return ['ok' => false, 'http_status' => 0, 'response' => '', 'error' => 'Valid phone number and SMS message are required.'];
    }

    $endpoint = rtrim($baseUrl ?: OASIS_BULKSMS_DEFAULT_BASE_URL, '/') . '/v1/sms';
    return oasisHttpJsonRequest('POST', $endpoint, [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json',
        'Accept: application/json',
        'Idempotency-Key: ' . substr(preg_replace('/\s+/', '-', $idempotencyKey) ?: $idempotencyKey, 0, 64),
    ], [
        'to' => $e164,
        'sender' => $senderId,
        'message' => $message,
    ], 15);
}

/**
 * Check OasisTech BulkSMS credit balance (`GET https://bulksms.oasistech.co.tz/v1/balance`).
 */
function oasisCheckOasisBulkSmsBalance(string $baseUrl, string $apiKey): array
{
    if ($apiKey === '') {
        return ['ok' => false, 'http_status' => 0, 'credits' => null, 'error' => 'Save your OasisTech BulkSMS API Key first.'];
    }
    $endpoint = rtrim($baseUrl ?: OASIS_BULKSMS_DEFAULT_BASE_URL, '/') . '/v1/balance';
    $res = oasisHttpJsonRequest('GET', $endpoint, [
        'Authorization: Bearer ' . $apiKey,
        'Accept: application/json',
    ], null, 12);
    $res['credits'] = is_array($res['json']) && isset($res['json']['credits']) ? $res['json']['credits'] : null;
    return $res;
}

/**
 * Send a WhatsApp message via Ghala Developer API v2 (`POST https://v2.ghala.io/api/v2/messages`).
 * Supports both `template` (works outside 24h Meta window) and `text` (inside 24h window).
 */
function oasisSendGhalaWhatsApp(
    array $ghalaCfg,
    string $toPhone,
    string $textMessage,
    array $templateVars,
    string $idempotencyKey
): array {
    $msisdn = oasisFormatTzMsisdn($toPhone); // Ghala requires digits WITHOUT '+'
    $token = trim((string) ($ghalaCfg['access_token'] ?? ''));
    if ($token === '') {
        return ['ok' => false, 'http_status' => 0, 'response' => '', 'error' => 'Ghala WhatsApp Access Token is not configured in Super Admin.'];
    }
    if ($msisdn === '') {
        return ['ok' => false, 'http_status' => 0, 'response' => '', 'error' => 'Valid international phone number is required.'];
    }

    $baseUrl = rtrim((string) ($ghalaCfg['base_url'] ?: OASIS_GHALA_DEFAULT_BASE_URL), '/');
    $endpoint = $baseUrl . '/api/v2/messages';
    $headers = [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json',
        'Accept: application/json',
        'Idempotency-Key: ' . substr(preg_replace('/\s+/', '-', $idempotencyKey) ?: $idempotencyKey, 0, 64),
    ];
    $phoneNumberId = trim((string) ($ghalaCfg['phone_number_id'] ?? ''));
    if ($phoneNumberId !== '') {
        $headers[] = 'X-Phone-Number-Id: ' . $phoneNumberId;
    }

    $mode = strtolower(trim((string) ($ghalaCfg['message_mode'] ?? 'template')));
    $tplName = trim((string) ($ghalaCfg['template_name'] ?? ''));
    $tplLang = trim((string) ($ghalaCfg['template_language'] ?? 'en_US')) ?: 'en_US';

    if ($mode === 'template' && $tplName !== '') {
        $payload = [
            'to' => $msisdn,
            'type' => 'template',
            'template_name' => $tplName,
            'template_language' => $tplLang,
        ];
        $paramSpec = trim((string) ($ghalaCfg['template_params'] ?? ''));
        if ($paramSpec !== '') {
            $params = [];
            foreach (explode(',', $paramSpec) as $p) {
                $pTrim = trim($p);
                if ($pTrim === '') {
                    continue;
                }
                $resolved = oasisRenderSmsTemplate($pTrim, $templateVars);
                $params[] = ['type' => 'text', 'text' => $resolved];
            }
            if (!empty($params)) {
                $payload['template_components'] = [
                    ['type' => 'body', 'parameters' => $params],
                ];
            }
        }
    } else {
        $payload = [
            'to' => $msisdn,
            'type' => 'text',
            'text' => mb_substr($textMessage, 0, 4096),
        ];
    }

    return oasisHttpJsonRequest('POST', $endpoint, $headers, $payload, 15);
}

/**
 * Fetch approved sendable WhatsApp templates from Ghala (`GET https://v2.ghala.io/api/v2/templates?sendable=true&limit=25`).
 */
function oasisFetchGhalaTemplates(array $ghalaCfg): array
{
    $token = trim((string) ($ghalaCfg['access_token'] ?? ''));
    if ($token === '') {
        return ['ok' => false, 'templates' => [], 'error' => 'Save your Ghala WhatsApp Access Token first.'];
    }
    $baseUrl = rtrim((string) ($ghalaCfg['base_url'] ?: OASIS_GHALA_DEFAULT_BASE_URL), '/');
    $endpoint = $baseUrl . '/api/v2/templates?sendable=true&limit=25';
    $headers = [
        'Authorization: Bearer ' . $token,
        'Accept: application/json',
    ];
    $phoneNumberId = trim((string) ($ghalaCfg['phone_number_id'] ?? ''));
    if ($phoneNumberId !== '') {
        $headers[] = 'X-Phone-Number-Id: ' . $phoneNumberId;
    }
    $res = oasisHttpJsonRequest('GET', $endpoint, $headers, null, 12);
    $list = [];
    if (!empty($res['ok']) && is_array($res['json'])) {
        $items = $res['json']['templates'] ?? $res['json']['data'] ?? (array_is_list($res['json']) ? $res['json'] : []);
        if (is_array($items)) {
            $list = $items;
        }
    }
    $res['templates'] = $list;
    return $res;
}

/**
 * Process automated follow-ups for newly synced recent calls:
 * 1) Auto-queue unanswered outbound calls into Leads & Dialer with configurable cooldown (default 4h)
 * 2) Trigger OasisTech BulkSMS and/or Ghala WhatsApp using Super Admin master credentials, with per-number cooldown
 */
function oasisProcessCallAutoFollowUps(
    PDO $pdo,
    array $agent,
    array $newlyInsertedCalls,
    ?callable $smsTransport = null,
    ?callable $waTransport = null
): array {
    $summary = [
        'queued_leads' => 0,
        'sms_sent' => 0,
        'sms_failed' => 0,
        'whatsapp_sent' => 0,
        'whatsapp_failed' => 0,
        'skipped_cooldown' => 0,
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

    $tenantCfg = oasisGetTenantFollowupSettings($pdo, $tenant);
    $platformGw = oasisGetPlatformGatewayConfig($pdo);
    $gw = oasisResolveTenantEffectiveGateways($platformGw, $tenantCfg);

    $autoQueue = (int) ($tenantCfg['auto_queue_leads'] ?? 1) === 1;
    $smsActive = (int) ($tenantCfg['is_enabled'] ?? 0) === 1 && $gw['bulksms']['ready'];
    $waActive = (int) ($tenantCfg['whatsapp_enabled'] ?? 0) === 1 && $gw['ghala']['ready'];

    $trigOutbound = (int) ($tenantCfg['trigger_unanswered_outbound'] ?? 1) === 1;
    $trigInbound = (int) ($tenantCfg['trigger_missed_inbound'] ?? 0) === 1;

    if (!$autoQueue && !$smsActive && !$waActive) {
        return $summary;
    }

    $leadCooldownHrs = max(1, min(48, (int) ($tenantCfg['cooldown_hours'] ?? 4)));
    $msgCooldownHrs = max(1, min(168, (int) ($tenantCfg['sms_cooldown_hours'] ?? 24)));
    $nowTs = time();
    $nowIso = gmdate('Y-m-d H:i:s', $nowTs);
    $recentCutoffMs = ($nowTs - 7200) * 1000; // Only trigger on recent calls (<2h), never historical imports
    $nextFollowupMs = ($nowTs + ($leadCooldownHrs * 3600)) * 1000;
    $cooldownCutoffIso = gmdate('Y-m-d H:i:s', $nowTs - ($msgCooldownHrs * 3600));

    $companyPhone = trim((string) ($tenant['business_phone'] ?? '')) ?: trim((string) ($agent['phone_number'] ?? '')) ?: 'our office';
    $dispatchesThisBatch = 0;

    foreach ($newlyInsertedCalls as $call) {
        $callTs = (int) ($call['call_timestamp'] ?? 0);
        if ($callTs > 0 && $callTs < 100000000000) {
            $callTs *= 1000;
        }
        if ($callTs < $recentCutoffMs) {
            continue;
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
                        UPDATE leads SET stage = 'FOLLOW_UP', next_followup_at = ?, updated_at = ?
                        WHERE id = ? AND tenant_id = ?
                    ")->execute([$nextFollowupMs, $nowIso, (int) $existingLead['id'], $tenantId]);
                    $summary['queued_leads']++;
                }
            }
        }

        $matchesTrigger = ($isUnansweredOutbound && $trigOutbound) || ($isMissedInbound && $trigInbound);
        if (!$matchesTrigger || $dispatchesThisBatch >= 10) {
            continue;
        }

        $msisdn = oasisFormatTzMsisdn($clientPhone);
        if ($msisdn === '') {
            continue;
        }

        $triggerType = $isUnansweredOutbound ? 'UNANSWERED_OUTBOUND' : 'MISSED_INBOUND';
        $tpl = $isUnansweredOutbound ? (string) $tenantCfg['outbound_template'] : (string) $tenantCfg['inbound_template'];
        $vars = [
            'client_name' => $contactName,
            'company_name' => (string) $tenant['name'],
            'company_phone' => $companyPhone,
            'agent_name' => (string) ($agent['name'] ?? 'Our Team'),
        ];
        $msgText = oasisRenderSmsTemplate($tpl, $vars);

        // 2. Dispatch via OasisTech BulkSMS
        if ($smsActive) {
            $cdStmt = $pdo->prepare("
                SELECT 1 FROM sms_followup_logs
                WHERE tenant_id = ? AND msisdn = ? AND channel = 'SMS' AND status = 'SENT' AND created_at >= ?
                LIMIT 1
            ");
            $cdStmt->execute([$tenantId, $msisdn, $cooldownCutoffIso]);
            if ($cdStmt->fetchColumn()) {
                $summary['skipped_cooldown']++;
            } else {
                $ref = 'oas-sms-' . bin2hex(random_bytes(10));
                $res = $smsTransport
                    ? $smsTransport($gw['bulksms']['base_url'], $gw['bulksms']['api_key'], $gw['bulksms']['sender_id'], $clientPhone, $msgText, $ref)
                    : oasisSendOasisBulkSms($gw['bulksms']['base_url'], $gw['bulksms']['api_key'], $gw['bulksms']['sender_id'], $clientPhone, $msgText, $ref);
                $status = !empty($res['ok']) ? 'SENT' : 'FAILED';
                $pdo->prepare("
                    INSERT INTO sms_followup_logs (
                        tenant_id, agent_id, call_log_id, channel, client_phone, msisdn, trigger_type,
                        message_text, sender_id, reference, status, http_status, response_snippet, created_at
                    ) VALUES (?, ?, ?, 'SMS', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $tenantId, $agentId ?: null, (int) ($call['call_log_id'] ?? 0) ?: null,
                    $clientPhone, $msisdn, $triggerType, $msgText, $gw['bulksms']['sender_id'], $ref,
                    $status, (int) ($res['http_status'] ?? 0),
                    substr((string) ($res['error'] ?? $res['response'] ?? ''), 0, 400), $nowIso,
                ]);
                if (function_exists('oasisDebugLog')) {
                    oasisDebugLog($pdo, $status === 'SENT' ? 'API' : 'ERROR', 'oasis_bulksms', "Oasis BulkSMS {$status} to +{$msisdn} ({$triggerType})", ['http_status' => $res['http_status'] ?? 0, 'ref' => $ref], $tenantId);
                }
                if ($status === 'SENT') {
                    $summary['sms_sent']++;
                } else {
                    $summary['sms_failed']++;
                }
                $dispatchesThisBatch++;
            }
        }

        // 3. Dispatch via Ghala WhatsApp API (Respects Super Admin "Free 24h Window Only" guard when using platform Ghala key)
        if ($waActive && $dispatchesThisBatch < 10) {
            $usingPlatformWa = trim((string) ($tenantCfg['whatsapp_access_token'] ?? '')) === '';
            $freeOnlyGuard = $usingPlatformWa && oasisGetSystemSetting($pdo, 'lifecycle_wa_free_window_only', '1') === '1';
            $hasFreeWin = function_exists('oasisHasFreeWhatsAppWindow') && oasisHasFreeWhatsAppWindow($pdo, $msisdn);

            if ($freeOnlyGuard && !$hasFreeWin) {
                $summary['skipped_cooldown']++;
            } else {
                $cdWa = $pdo->prepare("
                    SELECT 1 FROM sms_followup_logs
                    WHERE tenant_id = ? AND msisdn = ? AND channel = 'WHATSAPP' AND status = 'SENT' AND created_at >= ?
                    LIMIT 1
                ");
                $cdWa->execute([$tenantId, $msisdn, $cooldownCutoffIso]);
                if ($cdWa->fetchColumn()) {
                    $summary['skipped_cooldown']++;
                } else {
                    $ref = 'oas-wa-' . bin2hex(random_bytes(10));
                    $waSendCfg = $gw['ghala'];
                    if ($hasFreeWin) {
                        $waSendCfg['message_mode'] = 'text';
                        $waSendCfg['template_name'] = '';
                    }
                    $res = $waTransport
                        ? $waTransport($waSendCfg, $clientPhone, $msgText, $vars, $ref)
                        : oasisSendGhalaWhatsApp($waSendCfg, $clientPhone, $msgText, $vars, $ref);
                    $status = !empty($res['ok']) ? 'SENT' : 'FAILED';
                    $label = ($waSendCfg['message_mode'] === 'template' && $waSendCfg['template_name'] !== '')
                        ? ('[Template: ' . $waSendCfg['template_name'] . '] ' . $msgText)
                        : $msgText;
                    $waSenderLabel = $waSendCfg['phone_number_id'] !== ''
                        ? ('WA #' . substr($waSendCfg['phone_number_id'], -6))
                        : ($waSendCfg['template_name'] !== '' ? $waSendCfg['template_name'] : 'Ghala WA (Free 24h)');
                    $pdo->prepare("
                        INSERT INTO sms_followup_logs (
                            tenant_id, agent_id, call_log_id, channel, client_phone, msisdn, trigger_type,
                            message_text, sender_id, reference, status, http_status, response_snippet, created_at
                        ) VALUES (?, ?, ?, 'WHATSAPP', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ")->execute([
                        $tenantId, $agentId ?: null, (int) ($call['call_log_id'] ?? 0) ?: null,
                        $clientPhone, $msisdn, $triggerType, mb_substr($label, 0, 500), mb_substr($waSenderLabel, 0, 40), $ref,
                        $status, (int) ($res['http_status'] ?? 0),
                        substr((string) ($res['error'] ?? $res['response'] ?? ''), 0, 400), $nowIso,
                    ]);
                    if (function_exists('oasisDebugLog')) {
                        oasisDebugLog($pdo, $status === 'SENT' ? 'API' : 'ERROR', 'ghala_whatsapp', "Ghala WhatsApp {$status} to {$msisdn} ({$triggerType})", ['http_status' => $res['http_status'] ?? 0, 'ref' => $ref], $tenantId);
                    }
                    if ($status === 'SENT') {
                        $summary['whatsapp_sent']++;
                    } else {
                        $summary['whatsapp_failed']++;
                    }
                    $dispatchesThisBatch++;
                }
            }
        }
    }

    return $summary;
}

/**
 * Super Admin POST actions for OasisTech BulkSMS & Ghala WhatsApp master credentials + live testing.
 */
function handleOasisSuperAdminGatewayActions(PortalEngine $engine, array $currentUser, string $method, string $uri): void
{
    if ($method !== 'POST' || !str_starts_with($uri, '/superadmin/gateways/')) {
        return;
    }

    $pdo = $engine->pdo;
    $now = gmdate('Y-m-d H:i:s');
    $gw = oasisGetPlatformGatewayConfig($pdo);

    if ($uri === '/superadmin/gateways/save-bulksms') {
        $enabled = !empty($_POST['enabled']) ? '1' : '0';
        $baseUrl = rtrim(trim((string) ($_POST['base_url'] ?? '')) ?: OASIS_BULKSMS_DEFAULT_BASE_URL, '/');
        $newKey = trim((string) ($_POST['api_key'] ?? ''));
        $apiKey = $newKey !== '' ? $newKey : $gw['bulksms']['api_key'];
        $senderId = substr(trim((string) ($_POST['sender_id'] ?? '')) ?: 'BULK SMS TZ', 0, 20);

        if (function_exists('oasisValidatePublicWebhookUrl')) {
            $chk = oasisValidatePublicWebhookUrl($baseUrl . '/v1/sms');
            if (empty($chk['ok'])) {
                $_SESSION['flash_error'] = 'Invalid OasisTech BulkSMS URL: ' . ($chk['error'] ?? 'Blocked for security');
                header('Location: /?tab=sa_gateways');
                exit;
            }
        }
        if ($enabled === '1' && ($apiKey === '' || $senderId === '')) {
            $_SESSION['flash_error'] = 'Enter your OasisTech BulkSMS API Key and approved Sender ID before enabling.';
            header('Location: /?tab=sa_gateways');
            exit;
        }

        oasisSetSystemSetting($pdo, 'gateway_bulksms_enabled', $enabled);
        oasisSetSystemSetting($pdo, 'gateway_bulksms_base_url', $baseUrl);
        oasisSetSystemSetting($pdo, 'gateway_bulksms_api_key', $apiKey);
        oasisSetSystemSetting($pdo, 'gateway_bulksms_sender_id', $senderId);
        $_SESSION['flash_status'] = $enabled === '1'
            ? "Saved & enabled OasisTech BulkSMS ({$baseUrl}, Sender ID: {$senderId})."
            : 'Saved OasisTech BulkSMS configuration (currently disabled).';
        header('Location: /?tab=sa_gateways');
        exit;
    }

    if ($uri === '/superadmin/gateways/check-bulksms-balance') {
        $res = oasisCheckOasisBulkSmsBalance($gw['bulksms']['base_url'], $gw['bulksms']['api_key']);
        if (!empty($res['ok'])) {
            $credits = $res['credits'] !== null ? number_format((float) $res['credits']) : ($res['response'] ?: 'OK');
            $_SESSION['flash_status'] = "OasisTech BulkSMS connected! Current credit balance: {$credits}.";
        } else {
            $_SESSION['flash_error'] = 'OasisTech BulkSMS balance check failed: ' . ($res['error'] ?: 'Check API key');
        }
        header('Location: /?tab=sa_gateways');
        exit;
    }

    if ($uri === '/superadmin/gateways/test-bulksms') {
        $testPhone = trim((string) ($_POST['test_phone'] ?? ''));
        $msg = trim((string) ($_POST['test_message'] ?? '')) ?: 'Habari! Test SMS from Oasis Calls via bulksms.oasistech.co.tz.';
        $msisdn = oasisFormatTzMsisdn($testPhone);
        if ($msisdn === '') {
            $_SESSION['flash_error'] = 'Enter a valid Tanzanian phone number (e.g. +255 659 699 101).';
            header('Location: /?tab=sa_gateways');
            exit;
        }
        $ref = 'oas-test-sms-' . bin2hex(random_bytes(8));
        $res = oasisSendOasisBulkSms($gw['bulksms']['base_url'], $gw['bulksms']['api_key'], $gw['bulksms']['sender_id'], $testPhone, $msg, $ref);
        $status = !empty($res['ok']) ? 'SENT' : 'FAILED';
        $pdo->prepare("
            INSERT INTO sms_followup_logs (
                tenant_id, agent_id, call_log_id, channel, client_phone, msisdn, trigger_type,
                message_text, sender_id, reference, status, http_status, response_snippet, created_at
            ) VALUES (?, NULL, NULL, 'SMS', ?, ?, 'SUPERADMIN_TEST', ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            (int) $currentUser['tenant_id'], $testPhone, $msisdn, $msg, $gw['bulksms']['sender_id'], $ref,
            $status, (int) ($res['http_status'] ?? 0), substr((string) ($res['error'] ?? $res['response'] ?? ''), 0, 400), $now,
        ]);
        if ($status === 'SENT') {
            $_SESSION['flash_status'] = "Test SMS sent to +{$msisdn} via OasisTech BulkSMS (HTTP {$res['http_status']}).";
        } else {
            $_SESSION['flash_error'] = 'OasisTech BulkSMS test failed: ' . ($res['error'] ?: 'Check API key & Sender ID');
        }
        header('Location: /?tab=sa_gateways');
        exit;
    }

    if ($uri === '/superadmin/gateways/save-ghala') {
        $enabled = !empty($_POST['enabled']) ? '1' : '0';
        $baseUrl = rtrim(trim((string) ($_POST['base_url'] ?? '')) ?: OASIS_GHALA_DEFAULT_BASE_URL, '/');
        $newTok = trim((string) ($_POST['access_token'] ?? ''));
        $token = $newTok !== '' ? $newTok : $gw['ghala']['access_token'];
        $phoneNumId = trim((string) ($_POST['phone_number_id'] ?? ''));
        $mode = in_array(strtolower(trim((string) ($_POST['message_mode'] ?? 'template'))), ['template', 'text'], true)
            ? strtolower(trim((string) $_POST['message_mode']))
            : 'template';
        $tplName = trim((string) ($_POST['template_name'] ?? ''));
        $tplLang = trim((string) ($_POST['template_language'] ?? 'en_US')) ?: 'en_US';
        $tplParams = trim((string) ($_POST['template_params'] ?? ''));

        if (function_exists('oasisValidatePublicWebhookUrl')) {
            $chk = oasisValidatePublicWebhookUrl($baseUrl . '/api/v2/messages');
            if (empty($chk['ok'])) {
                $_SESSION['flash_error'] = 'Invalid Ghala API Base URL: ' . ($chk['error'] ?? 'Blocked for security');
                header('Location: /?tab=sa_gateways');
                exit;
            }
        }
        if ($enabled === '1' && $token === '') {
            $_SESSION['flash_error'] = 'Enter your Ghala WhatsApp Access Token before enabling.';
            header('Location: /?tab=sa_gateways');
            exit;
        }

        oasisSetSystemSetting($pdo, 'gateway_ghala_enabled', $enabled);
        oasisSetSystemSetting($pdo, 'gateway_ghala_base_url', $baseUrl);
        oasisSetSystemSetting($pdo, 'gateway_ghala_access_token', $token);
        oasisSetSystemSetting($pdo, 'gateway_ghala_phone_number_id', $phoneNumId);
        oasisSetSystemSetting($pdo, 'gateway_ghala_message_mode', $mode);
        oasisSetSystemSetting($pdo, 'gateway_ghala_template_name', $tplName);
        oasisSetSystemSetting($pdo, 'gateway_ghala_template_language', $tplLang);
        oasisSetSystemSetting($pdo, 'gateway_ghala_template_params', $tplParams);

        $_SESSION['flash_status'] = $enabled === '1'
            ? 'Saved & enabled Ghala WhatsApp API (' . strtoupper($mode) . ' mode).'
            : 'Saved Ghala WhatsApp API configuration (currently disabled).';
        header('Location: /?tab=sa_gateways');
        exit;
    }

    if ($uri === '/superadmin/gateways/fetch-ghala-templates') {
        $res = oasisFetchGhalaTemplates($gw['ghala']);
        if (!empty($res['ok'])) {
            $_SESSION['sa_ghala_templates'] = array_slice($res['templates'], 0, 25);
            $_SESSION['flash_status'] = 'Fetched ' . count($res['templates']) . ' approved sendable template(s) from Ghala.';
        } else {
            $_SESSION['flash_error'] = 'Could not fetch Ghala templates: ' . ($res['error'] ?: 'Check Access Token & plan');
        }
        header('Location: /?tab=sa_gateways');
        exit;
    }

    if ($uri === '/superadmin/gateways/test-ghala') {
        $testPhone = trim((string) ($_POST['test_phone'] ?? ''));
        $msg = trim((string) ($_POST['test_message'] ?? '')) ?: 'Habari! Test WhatsApp message from Oasis Calls via Ghala API v2.';
        $msisdn = oasisFormatTzMsisdn($testPhone);
        if ($msisdn === '') {
            $_SESSION['flash_error'] = 'Enter a valid WhatsApp phone number (e.g. +255 659 699 101).';
            header('Location: /?tab=sa_gateways');
            exit;
        }
        $ref = 'oas-test-wa-' . bin2hex(random_bytes(8));
        $vars = [
            'client_name' => 'Test Client',
            'company_name' => 'Oasis Technologies',
            'company_phone' => '+255 659 699 101',
            'agent_name' => 'Admin',
        ];
        $res = oasisSendGhalaWhatsApp($gw['ghala'], $testPhone, $msg, $vars, $ref);
        $status = !empty($res['ok']) ? 'SENT' : 'FAILED';
        $pdo->prepare("
            INSERT INTO sms_followup_logs (
                tenant_id, agent_id, call_log_id, channel, client_phone, msisdn, trigger_type,
                message_text, sender_id, reference, status, http_status, response_snippet, created_at
            ) VALUES (?, NULL, NULL, 'WHATSAPP', ?, ?, 'SUPERADMIN_TEST', ?, 'Ghala WA', ?, ?, ?, ?, ?)
        ")->execute([
            (int) $currentUser['tenant_id'], $testPhone, $msisdn, $msg, $ref,
            $status, (int) ($res['http_status'] ?? 0), substr((string) ($res['error'] ?? $res['response'] ?? ''), 0, 400), $now,
        ]);
        if ($status === 'SENT') {
            $_SESSION['flash_status'] = "Test WhatsApp message sent to {$msisdn} via Ghala API v2 (HTTP {$res['http_status']}).";
        } else {
            $_SESSION['flash_error'] = 'Ghala WhatsApp test failed: ' . ($res['error'] ?: 'Check Access Token, 24h window, or template name');
        }
        header('Location: /?tab=sa_gateways');
        exit;
    }
}

/**
 * Client Workspace POST action (client toggles SMS/WhatsApp on/off and fills their own Sender ID & WhatsApp sender/template details).
 */
function handleOasisBulkSmsActions(PortalEngine $engine, array $tenant, int $tenantId, string $method, string $uri): void
{
    if ($method !== 'POST' || $uri !== '/automation/sms/save') {
        return;
    }

    $pdo = $engine->pdo;
    $now = gmdate('Y-m-d H:i:s');
    $existing = oasisGetTenantFollowupSettings($pdo, $tenant);

    $smsEnabled = !empty($_POST['is_enabled']) ? 1 : 0;
    $waEnabled = !empty($_POST['whatsapp_enabled']) ? 1 : 0;
    $senderId = substr(trim((string) ($_POST['sender_id'] ?? '')), 0, 20);
    $newWaTok = trim((string) ($_POST['whatsapp_access_token'] ?? ''));
    $clearWaTok = !empty($_POST['clear_whatsapp_token']);
    $waToken = $clearWaTok ? '' : ($newWaTok !== '' ? $newWaTok : (string) ($existing['whatsapp_access_token'] ?? ''));
    $waPhoneId = substr(trim((string) ($_POST['whatsapp_phone_number_id'] ?? '')), 0, 64);
    $waModeRaw = strtolower(trim((string) ($_POST['whatsapp_message_mode'] ?? 'template')));
    $waMode = in_array($waModeRaw, ['template', 'text'], true) ? $waModeRaw : 'template';
    $waTplName = substr(trim((string) ($_POST['whatsapp_template_name'] ?? '')), 0, 120);
    $waTplLang = substr(trim((string) ($_POST['whatsapp_template_language'] ?? 'en_US')) ?: 'en_US', 0, 20);
    $waTplParams = substr(trim((string) ($_POST['whatsapp_template_params'] ?? '')), 0, 200);

    $trigOut = !empty($_POST['trigger_unanswered_outbound']) ? 1 : 0;
    $trigIn = !empty($_POST['trigger_missed_inbound']) ? 1 : 0;
    $autoQueue = !empty($_POST['auto_queue_leads']) ? 1 : 0;
    $cooldownHrs = max(1, min(48, (int) ($_POST['cooldown_hours'] ?? 4)));
    $msgCooldownHrs = max(1, min(168, (int) ($_POST['sms_cooldown_hours'] ?? 24)));
    $outTpl = trim((string) ($_POST['outbound_template'] ?? '')) ?: (string) $existing['outbound_template'];
    $inTpl = trim((string) ($_POST['inbound_template'] ?? '')) ?: (string) $existing['inbound_template'];

    $pdo->prepare("
        INSERT INTO sms_automation_settings (
            tenant_id, is_enabled, whatsapp_enabled, sender_id,
            whatsapp_access_token, whatsapp_phone_number_id, whatsapp_message_mode,
            whatsapp_template_name, whatsapp_template_language, whatsapp_template_params,
            trigger_unanswered_outbound, trigger_missed_inbound, auto_queue_leads,
            cooldown_hours, sms_cooldown_hours, outbound_template, inbound_template, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT(tenant_id) DO UPDATE SET
            is_enabled = excluded.is_enabled,
            whatsapp_enabled = excluded.whatsapp_enabled,
            sender_id = excluded.sender_id,
            whatsapp_access_token = excluded.whatsapp_access_token,
            whatsapp_phone_number_id = excluded.whatsapp_phone_number_id,
            whatsapp_message_mode = excluded.whatsapp_message_mode,
            whatsapp_template_name = excluded.whatsapp_template_name,
            whatsapp_template_language = excluded.whatsapp_template_language,
            whatsapp_template_params = excluded.whatsapp_template_params,
            trigger_unanswered_outbound = excluded.trigger_unanswered_outbound,
            trigger_missed_inbound = excluded.trigger_missed_inbound,
            auto_queue_leads = excluded.auto_queue_leads,
            cooldown_hours = excluded.cooldown_hours,
            sms_cooldown_hours = excluded.sms_cooldown_hours,
            outbound_template = excluded.outbound_template,
            inbound_template = excluded.inbound_template,
            updated_at = excluded.updated_at
    ")->execute([
        $tenantId, $smsEnabled, $waEnabled, $senderId,
        $waToken, $waPhoneId, $waMode, $waTplName, $waTplLang, $waTplParams,
        $trigOut, $trigIn, $autoQueue, $cooldownHrs, $msgCooldownHrs, $outTpl, $inTpl, $now,
    ]);

    $_SESSION['flash_status'] = 'Saved notification settings (SMS: ' . ($smsEnabled ? 'ON' : 'OFF') . ($senderId !== '' ? " [{$senderId}]" : '') . ', WhatsApp: ' . ($waEnabled ? 'ON' : 'OFF') . ", Dialer Cooldown: {$cooldownHrs}h).";
    header('Location: /?tab=leads#bulksms-tz');
    exit;
}

/**
 * Query filtered Platform Message History (both Bulk SMS & WhatsApp) for Super Admin.
 */
function oasisQuerySuperAdminMessageHistory(PDO $pdo, array $filters, int $limit = 200): array
{
    $channel = strtoupper(trim((string) ($filters['channel'] ?? 'ALL')));
    $status = strtoupper(trim((string) ($filters['status'] ?? 'ALL')));
    $tenantFilter = (int) ($filters['tenant_id'] ?? 0);
    $q = trim((string) ($filters['q'] ?? ''));

    $sql = "
        SELECT l.*, t.name AS tenant_name
        FROM sms_followup_logs l
        LEFT JOIN tenants t ON t.id = l.tenant_id
        WHERE 1=1
    ";
    $params = [];
    if (in_array($channel, ['SMS', 'WHATSAPP'], true)) {
        $sql .= " AND UPPER(COALESCE(l.channel, 'SMS')) = ?";
        $params[] = $channel;
    }
    if (in_array($status, ['SENT', 'FAILED'], true)) {
        $sql .= " AND UPPER(l.status) = ?";
        $params[] = $status;
    }
    if ($tenantFilter > 0) {
        $sql .= " AND l.tenant_id = ?";
        $params[] = $tenantFilter;
    }
    if ($q !== '') {
        $sql .= " AND (l.msisdn LIKE ? OR l.client_phone LIKE ? OR l.sender_id LIKE ? OR l.message_text LIKE ? OR l.reference LIKE ? OR l.response_snippet LIKE ? OR COALESCE(t.name,'') LIKE ?)";
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like, $like, $like, $like);
    }
    $sql .= " ORDER BY l.id DESC LIMIT " . max(1, min(1000, $limit));
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Export filtered Super Admin SMS & WhatsApp Message History as a formula-safe CSV.
 */
function oasisExportSuperAdminMessageHistoryCsv(PDO $pdo): void
{
    $rows = oasisQuerySuperAdminMessageHistory($pdo, [
        'channel' => $_GET['mh_channel'] ?? 'ALL',
        'status' => $_GET['mh_status'] ?? 'ALL',
        'tenant_id' => $_GET['mh_tenant'] ?? 0,
        'q' => $_GET['mh_q'] ?? '',
    ], 1000);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="oasis_message_history_' . gmdate('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Time (UTC)', 'Channel', 'Client Account', 'Sender / Template', 'Recipient (MSISDN)', 'Trigger', 'Status', 'HTTP', 'Reference', 'Message', 'Gateway Response']);
    $safe = fn ($v) => function_exists('oasisCsvSafeCell') ? oasisCsvSafeCell($v) : (string) ($v ?? '');
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['id'],
            $safe($r['created_at']),
            $safe($r['channel'] ?: 'SMS'),
            $safe($r['tenant_name'] ?: 'Platform'),
            $safe($r['sender_id']),
            $safe($r['msisdn']),
            $safe($r['trigger_type']),
            $safe($r['status']),
            $r['http_status'] ?? '',
            $safe($r['reference']),
            $safe($r['message_text']),
            $safe($r['response_snippet']),
        ]);
    }
    fclose($out);
}

/**
 * Render Super Admin Master Gateways UI (`/?tab=sa_gateways`) for OasisTech BulkSMS & Ghala WhatsApp API.
 */
function renderOasisSuperAdminGatewaysSection(PortalEngine $engine, string $csrfToken): void
{
    $pdo = $engine->pdo;
    $gw = oasisGetPlatformGatewayConfig($pdo);
    $hasBulkKey = trim($gw['bulksms']['api_key']) !== '';
    $hasGhalaTok = trim($gw['ghala']['access_token']) !== '';
    $fetchedTemplates = $_SESSION['sa_ghala_templates'] ?? null;
    unset($_SESSION['sa_ghala_templates']);

    $mhChannel = strtoupper(trim((string) ($_GET['mh_channel'] ?? 'ALL')));
    if (!in_array($mhChannel, ['ALL', 'SMS', 'WHATSAPP'], true)) {
        $mhChannel = 'ALL';
    }
    $mhStatus = strtoupper(trim((string) ($_GET['mh_status'] ?? 'ALL')));
    if (!in_array($mhStatus, ['ALL', 'SENT', 'FAILED'], true)) {
        $mhStatus = 'ALL';
    }
    $mhTenant = (int) ($_GET['mh_tenant'] ?? 0);
    $mhSearch = trim((string) ($_GET['mh_q'] ?? ''));

    $logs = oasisQuerySuperAdminMessageHistory($pdo, [
        'channel' => $mhChannel,
        'status' => $mhStatus,
        'tenant_id' => $mhTenant,
        'q' => $mhSearch,
    ], 200);

    $tenantsList = $pdo->query("SELECT id, name FROM tenants ORDER BY name ASC")->fetchAll();
    $smsSentTotal = (int) ($pdo->query("SELECT COUNT(*) FROM sms_followup_logs WHERE UPPER(COALESCE(channel,'SMS')) = 'SMS' AND status = 'SENT'")->fetchColumn() ?: 0);
    $smsSent24h = (int) ($pdo->query("SELECT COUNT(*) FROM sms_followup_logs WHERE UPPER(COALESCE(channel,'SMS')) = 'SMS' AND status = 'SENT' AND created_at >= datetime('now', '-24 hours')")->fetchColumn() ?: 0);
    $smsFailTotal = (int) ($pdo->query("SELECT COUNT(*) FROM sms_followup_logs WHERE UPPER(COALESCE(channel,'SMS')) = 'SMS' AND status = 'FAILED'")->fetchColumn() ?: 0);
    $waSentTotal = (int) ($pdo->query("SELECT COUNT(*) FROM sms_followup_logs WHERE UPPER(COALESCE(channel,'SMS')) = 'WHATSAPP' AND status = 'SENT'")->fetchColumn() ?: 0);
    $waSent24h = (int) ($pdo->query("SELECT COUNT(*) FROM sms_followup_logs WHERE UPPER(COALESCE(channel,'SMS')) = 'WHATSAPP' AND status = 'SENT' AND created_at >= datetime('now', '-24 hours')")->fetchColumn() ?: 0);
    $waFailTotal = (int) ($pdo->query("SELECT COUNT(*) FROM sms_followup_logs WHERE UPPER(COALESCE(channel,'SMS')) = 'WHATSAPP' AND status = 'FAILED'")->fetchColumn() ?: 0);

    $exportQuery = http_build_query([
        'mh_channel' => $mhChannel,
        'mh_status' => $mhStatus,
        'mh_tenant' => $mhTenant,
        'mh_q' => $mhSearch,
    ]);
    ?>
    <div class="space-y-6">
        <!-- Messaging Overview KPIs (Bulk SMS + WhatsApp) -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
            <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-4">
                <p class="text-[11px] font-semibold text-[#5F6368] dark:text-slate-400">Bulk SMS Sent</p>
                <p class="text-2xl font-bold text-[#0288D1] dark:text-[#38BDF8] mt-1"><?= number_format($smsSentTotal) ?></p>
                <p class="text-[11px] text-[#5F6368] dark:text-slate-400 mt-0.5"><?= number_format($smsSent24h) ?> in last 24h</p>
            </div>
            <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-4">
                <p class="text-[11px] font-semibold text-[#5F6368] dark:text-slate-400">WhatsApp Sent</p>
                <p class="text-2xl font-bold text-emerald-600 dark:text-emerald-400 mt-1"><?= number_format($waSentTotal) ?></p>
                <p class="text-[11px] text-[#5F6368] dark:text-slate-400 mt-0.5"><?= number_format($waSent24h) ?> in last 24h</p>
            </div>
            <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-4">
                <p class="text-[11px] font-semibold text-[#5F6368] dark:text-slate-400">Bulk SMS Failed</p>
                <p class="text-2xl font-bold <?= $smsFailTotal > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-[#202124] dark:text-white' ?> mt-1"><?= number_format($smsFailTotal) ?></p>
                <p class="text-[11px] text-[#5F6368] dark:text-slate-400 mt-0.5">All-time failures</p>
            </div>
            <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-4">
                <p class="text-[11px] font-semibold text-[#5F6368] dark:text-slate-400">WhatsApp Failed</p>
                <p class="text-2xl font-bold <?= $waFailTotal > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-[#202124] dark:text-white' ?> mt-1"><?= number_format($waFailTotal) ?></p>
                <p class="text-[11px] text-[#5F6368] dark:text-slate-400 mt-0.5">All-time failures</p>
            </div>
        </div>
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <!-- CARD 1: OasisTech BulkSMS (bulksms.oasistech.co.tz) -->
            <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-5">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <div class="flex items-center gap-2">
                            <h2 class="text-base font-semibold text-[#202124] dark:text-white">OasisTech BulkSMS API</h2>
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= ($gw['bulksms']['enabled'] && $hasBulkKey) ? 'bg-emerald-100 dark:bg-emerald-500/20 text-emerald-700 dark:text-emerald-300' : 'bg-slate-100 dark:bg-slate-800 text-slate-500' ?>">
                                <?= ($gw['bulksms']['enabled'] && $hasBulkKey) ? 'CONNECTED' : 'NOT ENABLED' ?>
                            </span>
                        </div>
                        <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-1">
                            Endpoint: <code>POST <?= htmlspecialchars($gw['bulksms']['base_url']) ?>/v1/sms</code> (Bearer Token auth)
                        </p>
                    </div>
                    <form method="POST" action="/superadmin/gateways/check-bulksms-balance">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                        <button type="submit" class="px-3 py-1.5 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] hover:bg-[#F1F3F4] dark:hover:bg-white/5 text-xs font-semibold transition">
                            Check Balance
                        </button>
                    </form>
                </div>

                <form method="POST" action="/superadmin/gateways/save-bulksms" autocomplete="off" class="space-y-3.5">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <label class="flex items-center gap-2.5 p-3 rounded-lg bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] cursor-pointer">
                        <input type="checkbox" name="enabled" value="1" <?= $gw['bulksms']['enabled'] ? 'checked' : '' ?> class="w-4 h-4 accent-[#1A73E8]">
                        <span class="text-xs font-semibold text-[#202124] dark:text-white">Enable OasisTech BulkSMS across client workspaces</span>
                    </label>

                    <div>
                        <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Base URL</label>
                        <input type="url" name="base_url" required value="<?= htmlspecialchars($gw['bulksms']['base_url']) ?>"
                               class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                    </div>

                    <div>
                        <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">
                            API Key (Bearer Token)
                            <?php if ($hasBulkKey): ?><span class="text-[10px] text-emerald-600 dark:text-emerald-400 ml-1">Saved ✓ (masked)</span><?php endif; ?>
                        </label>
                        <input type="password" name="api_key" value="" autocomplete="new-password" data-lpignore="true" placeholder="<?= $hasBulkKey ? 'Leave blank to keep saved API key' : 'Paste API Key from bulksms.oasistech.co.tz' ?>"
                               class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                    </div>

                    <div>
                        <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Approved Sender ID</label>
                        <input type="text" name="sender_id" maxlength="20" required value="<?= htmlspecialchars($gw['bulksms']['sender_id']) ?>" placeholder="e.g. BULK SMS TZ or OASISTECH"
                               class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                    </div>

                    <button type="submit" class="w-full py-2.5 rounded-lg bg-[#1A73E8] hover:bg-blue-700 text-white text-xs font-semibold transition">
                        Save OasisTech BulkSMS Key
                    </button>
                </form>

                <!-- Test OasisTech BulkSMS -->
                <div class="pt-4 border-t border-[#E8EAED] dark:border-[#2D333E]">
                    <p class="text-xs font-semibold text-[#202124] dark:text-white mb-2">Send Test SMS</p>
                    <form method="POST" action="/superadmin/gateways/test-bulksms" class="flex flex-col sm:flex-row gap-2">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="text" name="test_phone" required placeholder="+255 659 699 101"
                               class="flex-1 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                        <button type="submit" class="px-4 py-2 rounded-lg bg-[#061826] dark:bg-[#29B6F6] text-white dark:text-[#061826] text-xs font-bold shrink-0">
                            Test SMS
                        </button>
                    </form>
                </div>
            </div>

            <!-- CARD 2: Ghala WhatsApp API v2 (v2.ghala.io) -->
            <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-5">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <div class="flex items-center gap-2">
                            <h2 class="text-base font-semibold text-[#202124] dark:text-white">Ghala WhatsApp API (v2)</h2>
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= ($gw['ghala']['enabled'] && $hasGhalaTok) ? 'bg-emerald-100 dark:bg-emerald-500/20 text-emerald-700 dark:text-emerald-300' : 'bg-slate-100 dark:bg-slate-800 text-slate-500' ?>">
                                <?= ($gw['ghala']['enabled'] && $hasGhalaTok) ? 'CONNECTED' : 'NOT ENABLED' ?>
                            </span>
                        </div>
                        <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-1">
                            Endpoint: <code>POST <?= htmlspecialchars($gw['ghala']['base_url']) ?>/api/v2/messages</code> (Meta/Ghala Access Token)
                        </p>
                    </div>
                    <form method="POST" action="/superadmin/gateways/fetch-ghala-templates">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                        <button type="submit" class="px-3 py-1.5 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] hover:bg-[#F1F3F4] dark:hover:bg-white/5 text-xs font-semibold transition">
                            Fetch Templates
                        </button>
                    </form>
                </div>

                <form method="POST" action="/superadmin/gateways/save-ghala" autocomplete="off" class="space-y-3.5">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <label class="flex items-center gap-2.5 p-3 rounded-lg bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] cursor-pointer">
                        <input type="checkbox" name="enabled" value="1" <?= $gw['ghala']['enabled'] ? 'checked' : '' ?> class="w-4 h-4 accent-[#25D366]">
                        <span class="text-xs font-semibold text-[#202124] dark:text-white">Enable Ghala WhatsApp follow-ups across client workspaces</span>
                    </label>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Ghala Base URL</label>
                            <input type="url" name="base_url" required value="<?= htmlspecialchars($gw['ghala']['base_url']) ?>"
                                   class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">X-Phone-Number-Id (Optional)</label>
                            <input type="text" name="phone_number_id" value="<?= htmlspecialchars($gw['ghala']['phone_number_id']) ?>" autocomplete="off" data-lpignore="true" placeholder="Only if multi-number WABA"
                                   class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">
                            WhatsApp Access Token (Developer &rarr; Credentials)
                            <?php if ($hasGhalaTok): ?><span class="text-[10px] text-emerald-600 dark:text-emerald-400 ml-1">Saved ✓ (masked)</span><?php endif; ?>
                        </label>
                        <input type="password" name="access_token" value="" autocomplete="new-password" data-lpignore="true" placeholder="<?= $hasGhalaTok ? 'Leave blank to keep saved Ghala token' : 'Paste Ghala WhatsApp Access Token' ?>"
                               class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Send Mode</label>
                            <select name="message_mode" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-2 text-xs font-semibold">
                                <option value="template" <?= $gw['ghala']['message_mode'] === 'template' ? 'selected' : '' ?>>Template (Recommended)</option>
                                <option value="text" <?= $gw['ghala']['message_mode'] === 'text' ? 'selected' : '' ?>>Text (24h window only)</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Template Name</label>
                            <input type="text" name="template_name" value="<?= htmlspecialchars($gw['ghala']['template_name']) ?>" placeholder="e.g. missed_call_followup"
                                   class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Language</label>
                            <input type="text" name="template_language" value="<?= htmlspecialchars($gw['ghala']['template_language']) ?>" placeholder="en_US or sw"
                                   class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold mb-1 text-[#3C4043] dark:text-slate-300">Template Body Variables (comma-separated, leave blank if none)</label>
                        <input type="text" name="template_params" value="<?= htmlspecialchars($gw['ghala']['template_params']) ?>" placeholder="{client_name},{company_name},{company_phone}"
                               class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                        <p class="text-[10px] text-[#5F6368] dark:text-slate-400 mt-1">Meta requires an approved <strong>Template</strong> to initiate WhatsApp messages outside the 24-hour customer chat window.</p>
                    </div>

                    <button type="submit" class="w-full py-2.5 rounded-lg bg-[#25D366] hover:bg-[#1EBE5D] text-[#061826] text-xs font-extrabold transition">
                        Save Ghala WhatsApp Credentials
                    </button>
                </form>

                <?php if (is_array($fetchedTemplates) && !empty($fetchedTemplates)): ?>
                    <div class="p-3 rounded-lg bg-emerald-50 dark:bg-emerald-500/10 border border-emerald-200 dark:border-emerald-500/30 text-xs">
                        <p class="font-bold text-emerald-700 dark:text-emerald-300 mb-1.5">Approved Ghala Templates:</p>
                        <div class="flex flex-wrap gap-1.5">
                            <?php foreach ($fetchedTemplates as $tpl): ?>
                                <span class="px-2 py-0.5 rounded bg-white dark:bg-[#13161B] border border-emerald-300/60 font-mono text-[11px]">
                                    <?= htmlspecialchars((string) ($tpl['name'] ?? 'unnamed')) ?> (<?= htmlspecialchars((string) ($tpl['language'] ?? '')) ?>)
                                </span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Test Ghala WhatsApp -->
                <div class="pt-4 border-t border-[#E8EAED] dark:border-[#2D333E]">
                    <p class="text-xs font-semibold text-[#202124] dark:text-white mb-2">Send Test WhatsApp Message</p>
                    <form method="POST" action="/superadmin/gateways/test-ghala" class="flex flex-col sm:flex-row gap-2">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="text" name="test_phone" required placeholder="+255 659 699 101"
                               class="flex-1 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                        <button type="submit" class="px-4 py-2 rounded-lg bg-[#25D366] hover:bg-[#1EBE5D] text-[#061826] text-xs font-extrabold shrink-0">
                            Test WhatsApp
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Platform-Wide SMS & WhatsApp Message History (Filterable + CSV Export) -->
        <div id="sa-message-history" class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-4">
            <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
                <div>
                    <h3 class="text-sm font-semibold text-[#202124] dark:text-white">Platform Message History (WhatsApp &amp; Bulk SMS)</h3>
                    <p class="text-[11px] text-[#5F6368] dark:text-slate-400">Showing <?= count($logs) ?> matching message(s) across all client accounts.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <?php foreach (['ALL' => 'All', 'SMS' => 'Bulk SMS', 'WHATSAPP' => 'WhatsApp'] as $chKey => $chLabel):
                        $activeCh = $mhChannel === $chKey;
                        $chHref = '/?tab=sa_gateways&' . http_build_query(['mh_channel' => $chKey, 'mh_status' => $mhStatus, 'mh_tenant' => $mhTenant, 'mh_q' => $mhSearch]) . '#sa-message-history';
                    ?>
                        <a href="<?= htmlspecialchars($chHref) ?>"
                           class="px-3 py-1.5 rounded-lg text-xs font-semibold border transition <?= $activeCh
                               ? 'bg-[#1A73E8] border-[#1A73E8] text-white'
                               : 'border-[#DADCE0] dark:border-[#2D333E] text-[#3C4043] dark:text-slate-300 hover:bg-[#F1F3F4] dark:hover:bg-white/5' ?>">
                            <?= $chLabel ?>
                        </a>
                    <?php endforeach; ?>
                    <a href="/superadmin/gateways/export-history?<?= htmlspecialchars($exportQuery) ?>"
                       class="px-3 py-1.5 rounded-lg bg-[#061826] dark:bg-[#29B6F6] text-white dark:text-[#061826] text-xs font-bold hover:opacity-95 transition">
                        Export CSV
                    </a>
                </div>
            </div>

            <form method="GET" action="/" class="flex flex-wrap items-center gap-2">
                <input type="hidden" name="tab" value="sa_gateways">
                <input type="hidden" name="mh_channel" value="<?= htmlspecialchars($mhChannel) ?>">
                <select name="mh_tenant" onchange="this.form.submit()" class="rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs">
                    <option value="0">All Client Accounts</option>
                    <?php foreach ($tenantsList as $tn): ?>
                        <option value="<?= (int) $tn['id'] ?>" <?= $mhTenant === (int) $tn['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string) $tn['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="mh_status" onchange="this.form.submit()" class="rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs">
                    <option value="ALL" <?= $mhStatus === 'ALL' ? 'selected' : '' ?>>All Statuses</option>
                    <option value="SENT" <?= $mhStatus === 'SENT' ? 'selected' : '' ?>>SENT Only</option>
                    <option value="FAILED" <?= $mhStatus === 'FAILED' ? 'selected' : '' ?>>FAILED Only</option>
                </select>
                <input type="text" name="mh_q" value="<?= htmlspecialchars($mhSearch) ?>" placeholder="Search phone, sender ID, message, reference…"
                       class="flex-1 min-w-[200px] rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-1.5 text-xs">
                <button type="submit" class="px-3.5 py-1.5 rounded-lg bg-[#1A73E8] text-white text-xs font-semibold">Filter</button>
            </form>

            <?php if (empty($logs)): ?>
                <p class="text-xs text-[#5F6368] dark:text-slate-400 py-4">No messages match this filter yet. Save your keys above and send a test message, or wait for client automated follow-ups.</p>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="border-b border-[#E8EAED] dark:border-[#2D333E] text-[11px] uppercase text-[#5F6368] dark:text-slate-400">
                                <th class="py-2 px-2">Time (UTC)</th>
                                <th class="py-2 px-2">Channel</th>
                                <th class="py-2 px-2">Account &amp; Sender</th>
                                <th class="py-2 px-2">Recipient</th>
                                <th class="py-2 px-2">Trigger &amp; Message</th>
                                <th class="py-2 px-2">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#F1F3F4] dark:divide-[#2D333E]">
                            <?php foreach ($logs as $lg):
                                $isWa = strtoupper((string) ($lg['channel'] ?? 'SMS')) === 'WHATSAPP';
                            ?>
                                <tr class="hover:bg-[#F8F9FA] dark:hover:bg-white/[0.02] align-top">
                                    <td class="py-2.5 px-2 font-mono text-[11px] text-[#5F6368] whitespace-nowrap">
                                        <div><?= htmlspecialchars((string) $lg['created_at']) ?></div>
                                        <div class="text-[10px] opacity-70"><?= htmlspecialchars(substr((string) ($lg['reference'] ?? ''), 0, 18)) ?></div>
                                    </td>
                                    <td class="py-2.5 px-2 whitespace-nowrap">
                                        <span class="px-2 py-0.5 rounded font-bold text-[10px] <?= $isWa ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300' : 'bg-sky-500/15 text-[#0288D1] dark:text-[#38BDF8]' ?>">
                                            <?= $isWa ? 'WHATSAPP' : 'BULK SMS' ?>
                                        </span>
                                    </td>
                                    <td class="py-2.5 px-2 whitespace-nowrap">
                                        <div class="font-semibold text-[#202124] dark:text-white"><?= htmlspecialchars((string) ($lg['tenant_name'] ?: 'Platform')) ?></div>
                                        <div class="text-[10px] font-mono text-[#5F6368] dark:text-slate-400">Sender: <?= htmlspecialchars((string) ($lg['sender_id'] ?: 'Default')) ?></div>
                                    </td>
                                    <td class="py-2.5 px-2 font-mono whitespace-nowrap"><?= htmlspecialchars((string) $lg['msisdn']) ?></td>
                                    <td class="py-2.5 px-2 max-w-md">
                                        <p class="text-[#202124] dark:text-slate-200 break-words"><strong><?= htmlspecialchars((string) $lg['trigger_type']) ?>:</strong> <?= htmlspecialchars((string) $lg['message_text']) ?></p>
                                        <?php if (!empty($lg['response_snippet'])): ?>
                                            <p class="text-[10px] font-mono mt-0.5 truncate <?= $lg['status'] === 'SENT' ? 'text-slate-400' : 'text-rose-500' ?>"><?= htmlspecialchars((string) $lg['response_snippet']) ?></p>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-2.5 px-2 whitespace-nowrap">
                                        <span class="px-2 py-0.5 rounded font-bold text-[10px] <?= $lg['status'] === 'SENT' ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : 'bg-rose-500/15 text-rose-600 dark:text-rose-400' ?>">
                                            <?= htmlspecialchars((string) $lg['status']) ?><?= !empty($lg['http_status']) ? (' · ' . (int) $lg['http_status']) : '' ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

/**
 * Render Client Workspace Automated Follow-Up Controls inside Leads & Dialer (`/?tab=leads#bulksms-tz`).
 * Each client independently toggles SMS & WhatsApp on/off and configures their own SMS Sender ID & WhatsApp sender/template details.
 * Never exposes Super Admin master API keys!
 */
function renderOasisBulkSmsSection(PDO $pdo, array $tenant, string $csrfToken): void
{
    $tenantId = (int) ($tenant['id'] ?? 0);
    $cfg = oasisGetTenantFollowupSettings($pdo, $tenant);
    $platformGw = oasisGetPlatformGatewayConfig($pdo);

    $smsPlatformReady = $platformGw['bulksms']['enabled'] && trim($platformGw['bulksms']['api_key']) !== '';
    $hasClientWaToken = trim((string) ($cfg['whatsapp_access_token'] ?? '')) !== '';
    $waPlatformReady = $hasClientWaToken || ($platformGw['ghala']['enabled'] && trim($platformGw['ghala']['access_token']) !== '');
    $smsOn = (int) ($cfg['is_enabled'] ?? 0) === 1;
    $waOn = (int) ($cfg['whatsapp_enabled'] ?? 0) === 1;

    $logStmt = $pdo->prepare("SELECT * FROM sms_followup_logs WHERE tenant_id = ? ORDER BY id DESC LIMIT 25");
    $logStmt->execute([$tenantId]);
    $logs = $logStmt->fetchAll();
    ?>
    <div id="bulksms-tz" class="mt-6 space-y-6">
        <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
            <div class="flex flex-wrap items-start justify-between gap-3 mb-5">
                <div>
                    <h3 class="text-base font-bold text-[#1A1D21] dark:text-white">Automated Follow-Up Notifications (Bulk SMS &amp; WhatsApp)</h3>
                    <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                        Turn SMS and/or WhatsApp notifications ON or OFF for your workspace, enter your own <strong>SMS Sender ID</strong> and <strong>WhatsApp sender/template details</strong>, and enforce a <strong><?= (int) $cfg['cooldown_hours'] ?>-hour dialer cooldown</strong>.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-[11px] font-bold">
                    <span class="px-2.5 py-1 rounded-full <?= $smsPlatformReady ? 'bg-sky-500/15 text-[#0288D1] dark:text-[#38BDF8]' : 'bg-slate-100 dark:bg-slate-800 text-slate-500' ?>">
                        Bulk SMS: <?= $smsPlatformReady ? ($smsOn ? 'ON' : 'OFF') : 'Admin Setup Pending' ?>
                    </span>
                    <span class="px-2.5 py-1 rounded-full <?= $waPlatformReady ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400' : 'bg-slate-100 dark:bg-slate-800 text-slate-500' ?>">
                        WhatsApp: <?= $waPlatformReady ? ($waOn ? 'ON' : 'OFF') : 'Admin Setup Pending' ?>
                    </span>
                </div>
            </div>

            <form method="POST" action="/automation/sms/save" class="space-y-5">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">

                <!-- Master Client Switches -->
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    <label class="flex items-start gap-2.5 p-3 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] cursor-pointer">
                        <input type="checkbox" name="is_enabled" value="1" <?= $smsOn ? 'checked' : '' ?> class="mt-0.5 w-4 h-4 accent-[#0288D1]">
                        <span class="text-xs">
                            <strong class="block text-[#1A1D21] dark:text-white">Bulk SMS Notifications</strong>
                            <span class="text-[11px] text-slate-500">Switch SMS follow-ups ON/OFF</span>
                        </span>
                    </label>
                    <label class="flex items-start gap-2.5 p-3 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] cursor-pointer">
                        <input type="checkbox" name="whatsapp_enabled" value="1" <?= $waOn ? 'checked' : '' ?> class="mt-0.5 w-4 h-4 accent-[#25D366]">
                        <span class="text-xs">
                            <strong class="block text-[#1A1D21] dark:text-white">WhatsApp Notifications</strong>
                            <span class="text-[11px] text-slate-500">Switch WhatsApp ON/OFF</span>
                        </span>
                    </label>
                    <label class="flex items-start gap-2.5 p-3 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] cursor-pointer">
                        <input type="checkbox" name="auto_queue_leads" value="1" <?= (int) $cfg['auto_queue_leads'] === 1 ? 'checked' : '' ?> class="mt-0.5 w-4 h-4 accent-[#0288D1]">
                        <span class="text-xs">
                            <strong class="block text-[#1A1D21] dark:text-white">Auto-Queue Leads</strong>
                            <span class="text-[11px] text-slate-500">Queue unanswered calls w/ cooldown</span>
                        </span>
                    </label>
                    <label class="flex items-start gap-2.5 p-3 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] cursor-pointer">
                        <input type="checkbox" name="trigger_unanswered_outbound" value="1" <?= (int) $cfg['trigger_unanswered_outbound'] === 1 ? 'checked' : '' ?> class="mt-0.5 w-4 h-4 accent-[#0288D1]">
                        <span class="text-xs">
                            <strong class="block text-[#1A1D21] dark:text-white">Unanswered Outbound</strong>
                            <span class="text-[11px] text-slate-500">Trigger on 0s outgoing calls</span>
                        </span>
                    </label>
                </div>

                <!-- Two-Column Per-Client Channel Identity Setup -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    <!-- Bulk SMS Sender ID & Message -->
                    <div class="rounded-xl border border-slate-200 dark:border-slate-700/80 bg-slate-50/70 dark:bg-[#1A2232]/70 p-4 space-y-3">
                        <p class="text-xs font-extrabold uppercase tracking-wider text-[#0288D1] dark:text-[#38BDF8]">Bulk SMS Settings</p>
                        <div>
                            <label class="block text-xs font-bold mb-1">Your Approved SMS Sender ID</label>
                            <input type="text" name="sender_id" maxlength="20" value="<?= htmlspecialchars((string) ($cfg['sender_id'] ?? '')) ?>"
                                   placeholder="e.g. MYCOMPANY (blank = platform default)"
                                   class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-[#111827] px-3 py-2 text-xs font-mono">
                            <p class="text-[10px] text-slate-500 mt-1">3–20 characters approved on OasisTech BulkSMS. Leave blank to use the platform default Sender ID.</p>
                        </div>
                        <div>
                            <div class="flex flex-wrap items-center justify-between gap-1 mb-1">
                                <label class="text-xs font-bold">Follow-Up Message Text</label>
                                <span class="text-[10px] text-slate-400"><code>{client_name}</code> <code>{company_name}</code> <code>{company_phone}</code></span>
                            </div>
                            <textarea name="outbound_template" rows="3" maxlength="480"
                                      class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-[#111827] px-3 py-2 text-xs"><?= htmlspecialchars((string) $cfg['outbound_template']) ?></textarea>
                        </div>
                    </div>

                    <!-- Client WhatsApp Sender & Template Settings -->
                    <div class="rounded-xl border border-slate-200 dark:border-slate-700/80 bg-slate-50/70 dark:bg-[#1A2232]/70 p-4 space-y-3">
                        <p class="text-xs font-extrabold uppercase tracking-wider text-emerald-600 dark:text-emerald-400">WhatsApp (Ghala) Settings</p>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <div>
                                <label class="block text-xs font-bold mb-1">WhatsApp Phone Number ID</label>
                                <input type="text" name="whatsapp_phone_number_id" value="<?= htmlspecialchars((string) ($cfg['whatsapp_phone_number_id'] ?? '')) ?>"
                                       placeholder="Optional X-Phone-Number-Id"
                                       class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-[#111827] px-3 py-2 text-xs font-mono">
                            </div>
                            <div>
                                <label class="block text-xs font-bold mb-1">Send Mode</label>
                                <select name="whatsapp_message_mode" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-[#111827] px-2.5 py-2 text-xs font-semibold">
                                    <option value="template" <?= ($cfg['whatsapp_message_mode'] ?? 'template') === 'template' ? 'selected' : '' ?>>Approved Template</option>
                                    <option value="text" <?= ($cfg['whatsapp_message_mode'] ?? '') === 'text' ? 'selected' : '' ?>>Text (24h window)</option>
                                </select>
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                            <div class="sm:col-span-2">
                                <label class="block text-xs font-bold mb-1">Approved Template Name</label>
                                <input type="text" name="whatsapp_template_name" value="<?= htmlspecialchars((string) ($cfg['whatsapp_template_name'] ?? '')) ?>"
                                       placeholder="e.g. call_attempt_notice (blank = platform default)"
                                       class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-[#111827] px-3 py-2 text-xs font-mono">
                            </div>
                            <div>
                                <label class="block text-xs font-bold mb-1">Language</label>
                                <input type="text" name="whatsapp_template_language" value="<?= htmlspecialchars((string) ($cfg['whatsapp_template_language'] ?? 'en_US')) ?>"
                                       placeholder="en_US / sw"
                                       class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-[#111827] px-3 py-2 text-xs font-mono">
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <div>
                                <label class="block text-xs font-bold mb-1">Template Variables (Optional)</label>
                                <input type="text" name="whatsapp_template_params" value="<?= htmlspecialchars((string) ($cfg['whatsapp_template_params'] ?? '')) ?>"
                                       placeholder="{client_name} or blank"
                                       class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-[#111827] px-3 py-2 text-xs font-mono">
                            </div>
                            <div>
                                <label class="block text-xs font-bold mb-1">
                                    Own Ghala Access Token (Optional)
                                    <?php if ($hasClientWaToken): ?><span class="text-[10px] text-emerald-500 ml-1">Saved ✓</span><?php endif; ?>
                                </label>
                                <input type="password" name="whatsapp_access_token" value="" autocomplete="new-password" data-lpignore="true"
                                       placeholder="<?= $hasClientWaToken ? 'Leave blank to keep saved token' : 'Blank = use platform WhatsApp' ?>"
                                       class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-[#111827] px-3 py-2 text-xs font-mono">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Cooldown Controls & Save -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold mb-1">Leads &amp; Dialer Retry Cooldown (Hours)</label>
                        <input type="number" min="1" max="48" name="cooldown_hours" value="<?= (int) $cfg['cooldown_hours'] ?>"
                               class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2 text-xs font-bold">
                    </div>
                    <div>
                        <label class="block text-xs font-bold mb-1">SMS / WhatsApp Cooldown per Client (Hours)</label>
                        <input type="number" min="1" max="168" name="sms_cooldown_hours" value="<?= (int) $cfg['sms_cooldown_hours'] ?>"
                               class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-[#1A2232] px-3 py-2 text-xs font-bold">
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                    <label class="inline-flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300 cursor-pointer">
                        <input type="checkbox" name="trigger_missed_inbound" value="1" <?= (int) $cfg['trigger_missed_inbound'] === 1 ? 'checked' : '' ?> class="w-4 h-4 accent-[#0288D1]">
                        <span>Also auto-follow-up on missed incoming calls</span>
                    </label>
                    <button type="submit" class="px-5 py-2.5 rounded-xl bg-[#061826] dark:bg-[#29B6F6] text-white dark:text-[#061826] text-xs font-extrabold hover:opacity-95 transition">
                        Save Notification Settings
                    </button>
                </div>
            </form>
        </div>

        <?php if (!empty($logs)): ?>
            <div class="rounded-2xl bg-white dark:bg-[#111827] border border-slate-200/80 dark:border-slate-800 p-6">
                <h4 class="text-sm font-bold text-[#1A1D21] dark:text-white mb-3">Your Workspace Notification History (Last <?= count($logs) ?>)</h4>
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="border-b border-slate-200 dark:border-slate-800 text-[11px] uppercase text-slate-400">
                                <th class="py-2.5 px-2">Time (UTC)</th>
                                <th class="py-2.5 px-2">Channel</th>
                                <th class="py-2.5 px-2">Sender</th>
                                <th class="py-2.5 px-2">Recipient</th>
                                <th class="py-2.5 px-2">Message</th>
                                <th class="py-2.5 px-2">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <?php foreach ($logs as $sl):
                                $isWa = strtoupper((string) ($sl['channel'] ?? 'SMS')) === 'WHATSAPP';
                            ?>
                                <tr>
                                    <td class="py-2.5 px-2 font-mono text-[11px] text-slate-500 whitespace-nowrap"><?= htmlspecialchars((string) $sl['created_at']) ?></td>
                                    <td class="py-2.5 px-2 whitespace-nowrap">
                                        <span class="px-2 py-0.5 rounded font-bold text-[10px] <?= $isWa ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400' : 'bg-sky-500/15 text-[#0288D1] dark:text-[#38BDF8]' ?>">
                                            <?= $isWa ? 'WHATSAPP' : 'BULK SMS' ?>
                                        </span>
                                    </td>
                                    <td class="py-2.5 px-2 font-mono text-[11px] whitespace-nowrap"><?= htmlspecialchars((string) ($sl['sender_id'] ?: 'Default')) ?></td>
                                    <td class="py-2.5 px-2 font-mono font-semibold whitespace-nowrap"><?= htmlspecialchars((string) $sl['msisdn']) ?></td>
                                    <td class="py-2.5 px-2 max-w-md text-slate-600 dark:text-slate-300 truncate"><?= htmlspecialchars((string) $sl['message_text']) ?></td>
                                    <td class="py-2.5 px-2 whitespace-nowrap">
                                        <span class="px-2 py-0.5 rounded font-bold text-[10px] <?= $sl['status'] === 'SENT' ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : 'bg-rose-500/15 text-rose-600 dark:text-rose-400' ?>">
                                            <?= htmlspecialchars((string) $sl['status']) ?>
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
