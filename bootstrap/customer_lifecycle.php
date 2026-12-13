<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

/**
 * Oasis Calls Customer Lifecycle Messaging & WhatsApp Self-Registration Engine
 * - Editable Super Admin settings: Default Trial Days, Trial Warning Days, Payment Details (Lipa Namba / Bank),
 *   Message Templates, Ghala Webhook Secret & Daily Cron Key.
 * - Automated Welcome Messages (Bulk SMS + Ghala WhatsApp) on Web & WhatsApp registration.
 * - Trial Ending Soon & Trial Expired reminders (1-click + daily cron endpoint).
 * - 1-Click Invoice Sending & Payment Reminders per client account.
 * - Holiday & Announcement Broadcasts (SMS, WhatsApp, or Both).
 * - Conversational WhatsApp Self-Registration via signed Ghala Webhook (`POST /api/v1/webhooks/ghala`).
 */

function oasisGetLifecycleSettings(PDO $pdo): array
{
    $cronKey = oasisGetSystemSetting($pdo, 'lifecycle_cron_key', '');
    if ($cronKey === '') {
        $cronKey = bin2hex(random_bytes(16));
        oasisSetSystemSetting($pdo, 'lifecycle_cron_key', $cronKey);
    }

    return [
        'trial_days' => max(1, min(90, (int) oasisGetSystemSetting($pdo, 'lifecycle_trial_days', '7'))),
        'trial_warn_days' => max(1, min(14, (int) oasisGetSystemSetting($pdo, 'lifecycle_trial_warn_days', '2'))),
        'payment_details' => oasisGetSystemSetting(
            $pdo,
            'lifecycle_payment_details',
            'M-Pesa / Mixx by Yas / Airtel Money • Contact +255 659 699 101 for Lipa Namba & activation'
        ),
        'auto_welcome_sms' => oasisGetSystemSetting($pdo, 'lifecycle_auto_welcome_sms', '1') === '1',
        'auto_welcome_wa' => oasisGetSystemSetting($pdo, 'lifecycle_auto_welcome_wa', '1') === '1',
        'wa_reg_enabled' => oasisGetSystemSetting($pdo, 'lifecycle_wa_reg_enabled', '1') === '1',
        'wa_free_window_only' => oasisGetSystemSetting($pdo, 'lifecycle_wa_free_window_only', '1') === '1',
        'wa_bot_number' => oasisFormatTzMsisdn(oasisGetSystemSetting($pdo, 'lifecycle_wa_bot_number', '255757929972')) ?: '255757929972',
        'ghala_webhook_secret' => oasisGetSystemSetting($pdo, 'lifecycle_ghala_webhook_secret', ''),
        'cron_key' => $cronKey,
        'portal_url' => rtrim(oasisGetSystemSetting($pdo, 'lifecycle_portal_url', 'https://oasiscalls-production.up.railway.app'), '/'),
        'tpl_welcome' => oasisGetSystemSetting(
            $pdo,
            'lifecycle_tpl_welcome',
            'Karibu {name}! Your Oasis Calls workspace ({company_name}) is ready ({trial_days}-day free trial). Login: {portal_url}/login | Pairing Code: {pairing_code} | WhatsApp setup guide: {wa_bot_link}'
        ),
        'tpl_trial_soon' => oasisGetSystemSetting(
            $pdo,
            'lifecycle_tpl_trial_soon',
            'Hi {name}, your Oasis Calls free trial for {company_name} ends in {days_left} day(s) ({trial_ends_date}). Renew ({plan_name} TZS {amount_tzs}/mo): {payment_details} | Chat free on WhatsApp: {wa_bot_link}'
        ),
        'tpl_trial_expired' => oasisGetSystemSetting(
            $pdo,
            'lifecycle_tpl_trial_expired',
            'Hi {name}, your Oasis Calls free trial for {company_name} has ended. Renew ({plan_name} TZS {amount_tzs}/mo): {payment_details} | Tap WhatsApp to renew: {wa_bot_link}'
        ),
        'tpl_invoice' => oasisGetSystemSetting(
            $pdo,
            'lifecycle_tpl_invoice',
            'Oasis Calls Invoice #{invoice_number} for {company_name}: {plan_name} Plan - TZS {amount_tzs} (Due: {due_date}). Pay via: {payment_details} | Get invoice on WhatsApp: {wa_bot_link}'
        ),
        'tpl_payment_reminder' => oasisGetSystemSetting(
            $pdo,
            'lifecycle_tpl_payment_reminder',
            'Payment Reminder for {company_name}: Oasis Calls {plan_name} renewal (TZS {amount_tzs}) is due. Pay via: {payment_details} | WhatsApp: {wa_bot_link}'
        ),
        'wa_tpl_welcome' => oasisGetSystemSetting($pdo, 'lifecycle_wa_tpl_welcome', ''),
        'wa_tpl_trial' => oasisGetSystemSetting($pdo, 'lifecycle_wa_tpl_trial', ''),
        'wa_tpl_invoice' => oasisGetSystemSetting($pdo, 'lifecycle_wa_tpl_invoice', ''),
        'wa_tpl_lang' => oasisGetSystemSetting($pdo, 'lifecycle_wa_tpl_lang', 'en_US'),
    ];
}

function oasisRecordInboundWhatsAppWindow(PDO $pdo, string $msisdn): void
{
    $clean = oasisFormatTzMsisdn($msisdn);
    if ($clean === '') {
        return;
    }
    try {
        $pdo->prepare("
            INSERT INTO whatsapp_free_windows (msisdn, last_inbound_at)
            VALUES (?, ?)
            ON CONFLICT(msisdn) DO UPDATE SET last_inbound_at = excluded.last_inbound_at
        ")->execute([$clean, gmdate('Y-m-d H:i:s')]);
    } catch (\Throwable $ignored) {
    }
}

/**
 * Returns true if the customer initiated a WhatsApp message within the last 23h 50m (FREE Meta service window!).
 */
function oasisHasFreeWhatsAppWindow(PDO $pdo, string $msisdn): bool
{
    $clean = oasisFormatTzMsisdn($msisdn);
    if ($clean === '') {
        return false;
    }
    try {
        $stmt = $pdo->prepare("SELECT last_inbound_at FROM whatsapp_free_windows WHERE msisdn = ? LIMIT 1");
        $stmt->execute([$clean]);
        $lastAt = (string) ($stmt->fetchColumn() ?: '');
        if ($lastAt === '') {
            return false;
        }
        $ts = strtotime($lastAt . ' UTC');
        return $ts !== false && (time() - $ts) < 85800; // 23h 50m safety margin inside Meta's free 24h window
    } catch (\Throwable $e) {
        return false;
    }
}

function oasisBuildWaInitiationLink(PDO $pdo, string $keyword = 'MENU'): string
{
    $lc = oasisGetLifecycleSettings($pdo);
    return 'https://wa.me/' . $lc['wa_bot_number'] . '?text=' . rawurlencode($keyword);
}

function oasisFindTenantByPhone(PDO $pdo, string $msisdn): ?array
{
    $tail9 = strlen($msisdn) >= 9 ? substr($msisdn, -9) : $msisdn;
    if (strlen($tail9) < 7) {
        return null;
    }
    $uStmt = $pdo->prepare("
        SELECT u.id AS user_id, u.name AS owner_name, u.email AS owner_email, u.phone AS owner_phone,
               t.*
        FROM portal_users u
        JOIN tenants t ON t.id = u.tenant_id
        WHERE REPLACE(REPLACE(REPLACE(COALESCE(u.phone, ''), '+', ''), ' ', ''), '-', '') LIKE ?
           OR REPLACE(REPLACE(REPLACE(COALESCE(t.business_phone, ''), '+', ''), ' ', ''), '-', '') LIKE ?
        ORDER BY u.id DESC
        LIMIT 1
    ");
    $like = '%' . $tail9;
    $uStmt->execute([$like, $like]);
    $row = $uStmt->fetch();
    return is_array($row) ? $row : null;
}

function oasisRenderLifecycleMessage(string $template, array $vars): string
{
    $map = [];
    foreach ($vars as $k => $v) {
        $map['{' . $k . '}'] = (string) ($v ?? '');
    }
    $rendered = strtr($template, $map);
    $rendered = preg_replace('/\s{2,}/', ' ', trim($rendered)) ?: $rendered;
    return mb_substr($rendered, 0, 1200);
}

/**
 * Resolve best contact phone number & name for a customer tenant (owner phone -> tenant business_phone -> primary agent phone).
 */
function oasisGetTenantPrimaryContact(PDO $pdo, int $tenantId): array
{
    $tStmt = $pdo->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
    $tStmt->execute([$tenantId]);
    $tenant = $tStmt->fetch() ?: [];

    $uStmt = $pdo->prepare("
        SELECT id, name, email, phone, role
        FROM portal_users
        WHERE tenant_id = ? AND is_active = 1
        ORDER BY CASE WHEN role = 'owner' THEN 0 WHEN role = 'admin' THEN 1 ELSE 2 END, id ASC
        LIMIT 1
    ");
    $uStmt->execute([$tenantId]);
    $owner = $uStmt->fetch() ?: [];

    $phone = trim((string) ($owner['phone'] ?? ''));
    if ($phone === '') {
        $phone = trim((string) ($tenant['business_phone'] ?? ''));
    }
    if ($phone === '') {
        $aStmt = $pdo->prepare("SELECT phone_number FROM agents WHERE tenant_id = ? AND phone_number IS NOT NULL AND phone_number != '' ORDER BY id ASC LIMIT 1");
        $aStmt->execute([$tenantId]);
        $phone = trim((string) ($aStmt->fetchColumn() ?: ''));
    }

    return [
        'tenant' => $tenant,
        'owner' => $owner,
        'name' => trim((string) ($owner['name'] ?? ($tenant['name'] ?? 'Customer'))),
        'email' => trim((string) ($owner['email'] ?? ($tenant['business_email'] ?? ''))),
        'phone' => $phone,
        'msisdn' => oasisFormatTzMsisdn($phone),
    ];
}

/**
 * Dispatch a platform customer lifecycle message via OasisTech BulkSMS and/or Ghala WhatsApp,
 * logging every delivery into `sms_followup_logs` so it appears in Super Admin Message History.
 */
function oasisDispatchCustomerLifecycleMessage(
    PDO $pdo,
    int $tenantId,
    string $phone,
    string $messageText,
    string $triggerType,
    string $channel = 'BOTH', // 'SMS' | 'WHATSAPP' | 'BOTH'
    string $waTemplateName = '',
    string $waTemplateLang = 'en_US',
    array $waTemplateVars = [],
    bool $forceWaTextMode = false,
    ?callable $smsTransport = null,
    ?callable $waTransport = null
): array {
    $result = ['sms_ok' => false, 'wa_ok' => false, 'sms_attempted' => false, 'wa_attempted' => false, 'errors' => []];
    $msisdn = oasisFormatTzMsisdn($phone);
    if ($msisdn === '') {
        $result['errors'][] = 'No valid phone number on file for this customer.';
        return $result;
    }

    $gw = oasisGetPlatformGatewayConfig($pdo);
    $chUpper = strtoupper($channel);
    $nowIso = gmdate('Y-m-d H:i:s');

    // 1. OasisTech BulkSMS
    if (($chUpper === 'SMS' || $chUpper === 'BOTH') && $gw['bulksms']['enabled'] && trim($gw['bulksms']['api_key']) !== '') {
        $result['sms_attempted'] = true;
        $ref = 'oas-lc-sms-' . bin2hex(random_bytes(8));
        $res = $smsTransport
            ? $smsTransport($gw['bulksms']['base_url'], $gw['bulksms']['api_key'], $gw['bulksms']['sender_id'], $phone, $messageText, $ref)
            : oasisSendOasisBulkSms($gw['bulksms']['base_url'], $gw['bulksms']['api_key'], $gw['bulksms']['sender_id'], $phone, $messageText, $ref);
        $ok = !empty($res['ok']);
        $result['sms_ok'] = $ok;
        if (!$ok) {
            $result['errors'][] = 'SMS: ' . ($res['error'] ?? 'Failed');
        }
        $pdo->prepare("
            INSERT INTO sms_followup_logs (
                tenant_id, agent_id, call_log_id, channel, client_phone, msisdn, trigger_type,
                message_text, sender_id, reference, status, http_status, response_snippet, created_at
            ) VALUES (?, NULL, NULL, 'SMS', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $tenantId, $phone, $msisdn, $triggerType, mb_substr($messageText, 0, 500), $gw['bulksms']['sender_id'], $ref,
            $ok ? 'SENT' : 'FAILED', (int) ($res['http_status'] ?? 0),
            substr((string) ($res['error'] ?? $res['response'] ?? ''), 0, 400), $nowIso,
        ]);
    }

    // 2. Ghala WhatsApp API (Respects "Free 24h Window Only" to guarantee $0 Meta/Facebook billing!)
    if (($chUpper === 'WHATSAPP' || $chUpper === 'BOTH') && $gw['ghala']['enabled'] && trim($gw['ghala']['access_token']) !== '') {
        $lc = oasisGetLifecycleSettings($pdo);
        $inFreeWindow = $forceWaTextMode || oasisHasFreeWhatsAppWindow($pdo, $msisdn);

        if ($lc['wa_free_window_only'] && !$inFreeWindow) {
            // Skip paid Meta outbound template completely so Facebook never bills the account!
            $result['wa_skipped_free_only'] = true;
            $result['errors'][] = 'WhatsApp skipped (Free 24h Window Only is ON — customer must initiate WhatsApp first; SMS sent with WhatsApp link).';
        } else {
            $result['wa_attempted'] = true;
            $ref = 'oas-lc-wa-' . bin2hex(random_bytes(8));
            $waCfg = $gw['ghala'];
            if ($forceWaTextMode || $inFreeWindow) {
                // Inside customer-initiated 24h window -> send FREE text reply ($0.00 Meta fee!)
                $waCfg['message_mode'] = 'text';
                $waCfg['template_name'] = '';
            } elseif (trim($waTemplateName) !== '') {
                $waCfg['message_mode'] = 'template';
                $waCfg['template_name'] = trim($waTemplateName);
                $waCfg['template_language'] = trim($waTemplateLang) ?: 'en_US';
                $waCfg['template_params'] = '';
            } else {
                $waCfg['message_mode'] = 'text';
                $waCfg['template_name'] = '';
            }

            $res = $waTransport
                ? $waTransport($waCfg, $phone, $messageText, $waTemplateVars, $ref)
                : oasisSendGhalaWhatsApp($waCfg, $phone, $messageText, $waTemplateVars, $ref);
            $ok = !empty($res['ok']);
            $result['wa_ok'] = $ok;
            if (!$ok) {
                $result['errors'][] = 'WhatsApp: ' . ($res['error'] ?? 'Failed');
            }
            $senderLabel = ($waCfg['message_mode'] === 'template' && $waCfg['template_name'] !== '') ? $waCfg['template_name'] : 'Ghala WA (Free 24h)';
            $pdo->prepare("
                INSERT INTO sms_followup_logs (
                    tenant_id, agent_id, call_log_id, channel, client_phone, msisdn, trigger_type,
                    message_text, sender_id, reference, status, http_status, response_snippet, created_at
                ) VALUES (?, NULL, NULL, 'WHATSAPP', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $tenantId, $phone, $msisdn, $triggerType, mb_substr($messageText, 0, 500), $senderLabel, $ref,
                $ok ? 'SENT' : 'FAILED', (int) ($res['http_status'] ?? 0),
                substr((string) ($res['error'] ?? $res['response'] ?? ''), 0, 400), $nowIso,
            ]);
        }
    }

    return $result;
}

/**
 * Trigger Welcome message (Bulk SMS &/or Ghala WhatsApp) when a customer signs up on Web or WhatsApp.
 */
function oasisSendCustomerWelcome(
    PDO $pdo,
    int $tenantId,
    string $ownerName,
    string $companyName,
    string $phone,
    string $pairingCode,
    ?callable $smsTransport = null,
    ?callable $waTransport = null
): array {
    $lc = oasisGetLifecycleSettings($pdo);
    $channel = match (true) {
        $lc['auto_welcome_sms'] && $lc['auto_welcome_wa'] => 'BOTH',
        $lc['auto_welcome_sms'] => 'SMS',
        $lc['auto_welcome_wa'] => 'WHATSAPP',
        default => 'NONE',
    };
    if ($channel === 'NONE' || oasisFormatTzMsisdn($phone) === '') {
        return ['sms_ok' => false, 'wa_ok' => false, 'sms_attempted' => false, 'wa_attempted' => false, 'errors' => []];
    }

    $msg = oasisRenderLifecycleMessage($lc['tpl_welcome'], [
        'name' => $ownerName,
        'company_name' => $companyName,
        'trial_days' => (string) $lc['trial_days'],
        'portal_url' => $lc['portal_url'],
        'pairing_code' => $pairingCode,
        'payment_details' => $lc['payment_details'],
        'wa_bot_link' => oasisBuildWaInitiationLink($pdo, 'CODE'),
    ]);

    return oasisDispatchCustomerLifecycleMessage(
        $pdo,
        $tenantId,
        $phone,
        $msg,
        'CUSTOMER_WELCOME',
        $channel,
        $lc['wa_tpl_welcome'],
        $lc['wa_tpl_lang'],
        ['client_name' => $ownerName, 'company_name' => $companyName],
        false,
        $smsTransport,
        $waTransport
    );
}

/**
 * Run Trial Ending Soon & Trial Expired reminders across all active TRIAL tenants.
 */
function oasisRunTrialReminders(
    PortalEngine $engine,
    ?callable $smsTransport = null,
    ?callable $waTransport = null
): array {
    $pdo = $engine->pdo;
    $lc = oasisGetLifecycleSettings($pdo);
    $plans = $engine->getActiveSubscriptionPlans();
    $nowTs = time();
    $nowIso = gmdate('Y-m-d H:i:s', $nowTs);
    $warnCutoffTs = $nowTs + ($lc['trial_warn_days'] * 86400);

    $tenants = $pdo->query("
        SELECT * FROM tenants
        WHERE COALESCE(is_active, 1) = 1
          AND UPPER(COALESCE(billing_status, 'TRIAL')) = 'TRIAL'
          AND trial_ends_at IS NOT NULL AND trial_ends_at != ''
    ")->fetchAll();

    $stats = ['checked' => count($tenants), 'ending_soon_sent' => 0, 'expired_sent' => 0, 'skipped' => 0];

    foreach ($tenants as $t) {
        $tid = (int) $t['id'];
        $endTs = strtotime((string) $t['trial_ends_at'] . ' UTC');
        if (!$endTs) {
            $stats['skipped']++;
            continue;
        }
        $lastRemTs = !empty($t['last_trial_reminder_at']) ? strtotime((string) $t['last_trial_reminder_at'] . ' UTC') : 0;
        $contact = oasisGetTenantPrimaryContact($pdo, $tid);
        if ($contact['msisdn'] === '') {
            $stats['skipped']++;
            continue;
        }

        $planCode = strtolower((string) ($t['plan_code'] ?? 'starter'));
        $plan = $plans[$planCode] ?? reset($plans) ?: ['name' => ucfirst($planCode), 'monthly_tzs' => 35000];
        $amountTzs = number_format((float) ($plan['monthly_tzs'] ?? 35000));

        if ($endTs <= $nowTs) {
            // Trial Expired — remind at most once every 48h
            if ($lastRemTs && ($nowTs - $lastRemTs) < 172800) {
                $stats['skipped']++;
                continue;
            }
            $msg = oasisRenderLifecycleMessage($lc['tpl_trial_expired'], [
                'name' => $contact['name'],
                'company_name' => (string) $t['name'],
                'plan_name' => (string) ($plan['name'] ?? ucfirst($planCode)),
                'amount_tzs' => $amountTzs,
                'trial_ends_date' => gmdate('Y-m-d', $endTs),
                'days_left' => '0',
                'payment_details' => $lc['payment_details'],
                'wa_bot_link' => oasisBuildWaInitiationLink($pdo, 'INVOICE'),
            ]);
            $res = oasisDispatchCustomerLifecycleMessage(
                $pdo, $tid, $contact['phone'], $msg, 'TRIAL_EXPIRED', 'BOTH',
                $lc['wa_tpl_trial'], $lc['wa_tpl_lang'], [], false, $smsTransport, $waTransport
            );
            if ($res['sms_ok'] || $res['wa_ok']) {
                $pdo->prepare("UPDATE tenants SET last_trial_reminder_at = ? WHERE id = ?")->execute([$nowIso, $tid]);
                $stats['expired_sent']++;
            }
        } elseif ($endTs <= $warnCutoffTs) {
            // Trial Ending Soon — remind at most once every 20h
            if ($lastRemTs && ($nowTs - $lastRemTs) < 72000) {
                $stats['skipped']++;
                continue;
            }
            $daysLeft = max(1, (int) ceil(($endTs - $nowTs) / 86400));
            $msg = oasisRenderLifecycleMessage($lc['tpl_trial_soon'], [
                'name' => $contact['name'],
                'company_name' => (string) $t['name'],
                'plan_name' => (string) ($plan['name'] ?? ucfirst($planCode)),
                'amount_tzs' => $amountTzs,
                'trial_ends_date' => gmdate('Y-m-d', $endTs),
                'days_left' => (string) $daysLeft,
                'payment_details' => $lc['payment_details'],
                'wa_bot_link' => oasisBuildWaInitiationLink($pdo, 'STATUS'),
            ]);
            $res = oasisDispatchCustomerLifecycleMessage(
                $pdo, $tid, $contact['phone'], $msg, 'TRIAL_ENDING_SOON', 'BOTH',
                $lc['wa_tpl_trial'], $lc['wa_tpl_lang'], [], false, $smsTransport, $waTransport
            );
            if ($res['sms_ok'] || $res['wa_ok']) {
                $pdo->prepare("UPDATE tenants SET last_trial_reminder_at = ? WHERE id = ?")->execute([$nowIso, $tid]);
                $stats['ending_soon_sent']++;
            }
        } else {
            $stats['skipped']++;
        }
    }

    return $stats;
}

/**
 * Create a subscription invoice and send it to a customer via Bulk SMS & WhatsApp.
 */
function oasisSendCustomerInvoiceOrReminder(
    PortalEngine $engine,
    int $tenantId,
    string $mode = 'INVOICE', // 'INVOICE' | 'PAYMENT_REMINDER'
    ?float $customAmountTzs = null,
    ?string $dueDate = null,
    ?callable $smsTransport = null,
    ?callable $waTransport = null
): array {
    $pdo = $engine->pdo;
    $lc = oasisGetLifecycleSettings($pdo);
    $plans = $engine->getActiveSubscriptionPlans();
    $contact = oasisGetTenantPrimaryContact($pdo, $tenantId);
    $tenant = $contact['tenant'];
    if (empty($tenant)) {
        return ['ok' => false, 'message' => 'Client organization not found.'];
    }
    if ($contact['msisdn'] === '') {
        return ['ok' => false, 'message' => "No phone/WhatsApp number saved for '{$tenant['name']}'. Ask them to add one in My Profile or update it first."];
    }

    $planCode = strtolower((string) ($tenant['plan_code'] ?? 'starter'));
    $plan = $plans[$planCode] ?? reset($plans) ?: ['name' => ucfirst($planCode), 'monthly_tzs' => 35000, 'monthly_usd' => 15];
    $amountLocal = ($customAmountTzs !== null && $customAmountTzs > 0) ? $customAmountTzs : (float) ($plan['monthly_tzs'] ?? 35000);
    $amountUsd = (float) ($plan['monthly_usd'] ?? round($amountLocal / 2600, 2));
    $due = trim((string) $dueDate) ?: gmdate('Y-m-d', time() + 86400 * 3);
    $nowIso = gmdate('Y-m-d H:i:s');
    $invoiceNumber = 'INV-' . gmdate('Ymd') . '-' . random_int(1000, 9999);

    if ($mode === 'INVOICE') {
        $pdo->prepare("
            INSERT INTO subscription_invoices (tenant_id, invoice_number, plan_code, billing_cycle, amount_usd, currency, amount_local, status, issued_at)
            VALUES (?, ?, ?, ?, ?, 'TZS', ?, 'UNPAID', ?)
        ")->execute([
            $tenantId,
            $invoiceNumber,
            $planCode,
            (string) ($tenant['billing_cycle'] ?? 'monthly'),
            $amountUsd,
            $amountLocal,
            $nowIso,
        ]);
        $msg = oasisRenderLifecycleMessage($lc['tpl_invoice'], [
            'name' => $contact['name'],
            'company_name' => (string) $tenant['name'],
            'invoice_number' => $invoiceNumber,
            'plan_name' => (string) ($plan['name'] ?? ucfirst($planCode)),
            'amount_tzs' => number_format($amountLocal),
            'due_date' => $due,
            'payment_details' => $lc['payment_details'],
            'wa_bot_link' => oasisBuildWaInitiationLink($pdo, 'INVOICE'),
        ]);
        $trigger = 'CUSTOMER_INVOICE';
    } else {
        $pdo->prepare("UPDATE tenants SET last_payment_reminder_at = ? WHERE id = ?")->execute([$nowIso, $tenantId]);
        $msg = oasisRenderLifecycleMessage($lc['tpl_payment_reminder'], [
            'name' => $contact['name'],
            'company_name' => (string) $tenant['name'],
            'invoice_number' => $invoiceNumber,
            'plan_name' => (string) ($plan['name'] ?? ucfirst($planCode)),
            'amount_tzs' => number_format($amountLocal),
            'due_date' => $due,
            'payment_details' => $lc['payment_details'],
            'wa_bot_link' => oasisBuildWaInitiationLink($pdo, 'INVOICE'),
        ]);
        $trigger = 'PAYMENT_REMINDER';
    }

    $res = oasisDispatchCustomerLifecycleMessage(
        $pdo, $tenantId, $contact['phone'], $msg, $trigger, 'BOTH',
        $lc['wa_tpl_invoice'], $lc['wa_tpl_lang'], [], false, $smsTransport, $waTransport
    );

    $ok = $res['sms_ok'] || $res['wa_ok'];
    $channels = [];
    if ($res['sms_ok']) {
        $channels[] = 'Bulk SMS';
    }
    if ($res['wa_ok']) {
        $channels[] = 'WhatsApp';
    }
    return [
        'ok' => $ok,
        'invoice_number' => $invoiceNumber,
        'message' => $ok
            ? (($mode === 'INVOICE' ? "Invoice #{$invoiceNumber}" : 'Payment reminder') . " sent to {$tenant['name']} ({$contact['msisdn']}) via " . implode(' + ', $channels) . '.')
            : ('Delivery failed: ' . implode(' | ', $res['errors'] ?: ['Enable OasisTech BulkSMS or Ghala WhatsApp in SMS & WhatsApp APIs first.'])),
    ];
}

/**
 * Send Holiday / Announcement broadcast to selected customer segment via Bulk SMS, WhatsApp, or Both.
 */
function oasisSendCustomerBroadcast(
    PDO $pdo,
    string $audience, // 'ALL' | 'TRIAL' | 'ACTIVE' | 'STARTER' | 'GROWTH' | 'ENTERPRISE'
    string $channel,  // 'BOTH' | 'SMS' | 'WHATSAPP'
    string $messageTemplate,
    string $waTemplateName = '',
    string $waTemplateLang = 'en_US',
    ?callable $smsTransport = null,
    ?callable $waTransport = null
): array {
    $sql = "SELECT id, name, plan_code, COALESCE(billing_status, 'TRIAL') AS billing_status FROM tenants WHERE COALESCE(is_active, 1) = 1";
    $params = [];
    $aud = strtoupper(trim($audience));
    if ($aud === 'TRIAL') {
        $sql .= " AND UPPER(COALESCE(billing_status, 'TRIAL')) = 'TRIAL'";
    } elseif ($aud === 'ACTIVE') {
        $sql .= " AND UPPER(COALESCE(billing_status, 'TRIAL')) = 'ACTIVE'";
    } elseif (in_array($aud, ['STARTER', 'GROWTH', 'ENTERPRISE'], true)) {
        $sql .= " AND LOWER(COALESCE(plan_code, 'starter')) = ?";
        $params[] = strtolower($aud);
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $targets = $stmt->fetchAll();

    $stats = ['targeted' => count($targets), 'sms_sent' => 0, 'wa_sent' => 0, 'skipped_no_phone' => 0, 'failed' => 0];
    foreach ($targets as $t) {
        $tid = (int) $t['id'];
        $contact = oasisGetTenantPrimaryContact($pdo, $tid);
        if ($contact['msisdn'] === '') {
            $stats['skipped_no_phone']++;
            continue;
        }
        $msg = oasisRenderLifecycleMessage($messageTemplate, [
            'name' => $contact['name'],
            'company_name' => (string) $t['name'],
        ]);
        $res = oasisDispatchCustomerLifecycleMessage(
            $pdo, $tid, $contact['phone'], $msg, 'HOLIDAY_BROADCAST', $channel,
            $waTemplateName, $waTemplateLang, ['client_name' => $contact['name'], 'company_name' => (string) $t['name']],
            false, $smsTransport, $waTransport
        );
        if ($res['sms_ok']) {
            $stats['sms_sent']++;
        }
        if ($res['wa_ok']) {
            $stats['wa_sent']++;
        }
        if (!$res['sms_ok'] && !$res['wa_ok']) {
            $stats['failed']++;
        }
    }
    return $stats;
}

/**
 * Verify Ghala webhook HMAC-SHA256 signature (`X-Ghala-Signature: sha256=<hex(HMAC(secret, "{timestamp}.{raw_body}"))>`).
 */
function oasisVerifyGhalaWebhookSignature(string $secret, string $timestamp, string $rawBody, string $signatureHeader): bool
{
    if ($secret === '') {
        return true; // Verification skipped only if Super Admin has not set a signing secret
    }
    $sig = trim($signatureHeader);
    if (str_starts_with(strtolower($sig), 'sha256=')) {
        $sig = substr($sig, 7);
    }
    if ($sig === '' || $timestamp === '') {
        return false;
    }
    $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    return hash_equals(strtolower($expected), strtolower($sig));
}

/**
 * Handle conversational WhatsApp Self-Registration webhook from Ghala (`POST /api/v1/webhooks/ghala`).
 * Because the customer initiates the chat, replies use Meta's FREE 24-hour customer service window (`type: "text"`).
 */
function handleOasisGhalaWebhook(
    PortalEngine $engine,
    string $rawBody,
    array $headers = [],
    ?callable $smsTransport = null,
    ?callable $waTransport = null
): array {
    $pdo = $engine->pdo;
    $lc = oasisGetLifecycleSettings($pdo);
    if (!$lc['wa_reg_enabled']) {
        return [200, ['status' => 'ignored', 'reason' => 'WhatsApp registration is disabled in Super Admin.']];
    }

    $sigHeader = (string) ($headers['x-ghala-signature'] ?? $_SERVER['HTTP_X_GHALA_SIGNATURE'] ?? '');
    $tsHeader = (string) ($headers['x-ghala-timestamp'] ?? $_SERVER['HTTP_X_GHALA_TIMESTAMP'] ?? '');
    if ($lc['ghala_webhook_secret'] !== '' && !oasisVerifyGhalaWebhookSignature($lc['ghala_webhook_secret'], $tsHeader, $rawBody, $sigHeader)) {
        return [401, ['status' => 'error', 'message' => 'Invalid Ghala webhook signature.']];
    }

    $data = json_decode($rawBody, true);
    if (!is_array($data)) {
        return [400, ['status' => 'error', 'message' => 'Invalid JSON payload.']];
    }

    // Extract inbound message fields flexibly across Ghala event payload shapes
    $msgObj = is_array($data['message'] ?? null)
        ? $data['message']
        : (is_array($data['data']['message'] ?? null)
            ? $data['data']['message']
            : (is_array($data['data'] ?? null) ? $data['data'] : $data));

    $direction = strtolower((string) ($msgObj['direction'] ?? $data['direction'] ?? 'inbound'));
    if ($direction === 'outbound') {
        return [200, ['status' => 'ignored', 'reason' => 'Outbound echo ignored.']];
    }

    $fromRaw = (string) (
        $msgObj['from']
        ?? $msgObj['phone']
        ?? $msgObj['msisdn']
        ?? $msgObj['sender']
        ?? $data['contact']['phone']
        ?? $data['data']['contact']['phone']
        ?? ''
    );
    $textRaw = trim((string) (
        $msgObj['content']
        ?? (is_string($msgObj['text'] ?? null) ? $msgObj['text'] : ($msgObj['text']['body'] ?? ''))
        ?? $msgObj['body']
        ?? ''
    ));

    $msisdn = oasisFormatTzMsisdn($fromRaw);
    if ($msisdn === '' || $textRaw === '') {
        return [200, ['status' => 'ignored', 'reason' => 'No inbound phone or text body.']];
    }

    $nowIso = gmdate('Y-m-d H:i:s');
    $upper = strtoupper(trim($textRaw));

    // Customer initiated WhatsApp -> record FREE 24-hour Meta service window immediately ($0 billing!)
    oasisRecordInboundWhatsAppWindow($pdo, $msisdn);

    $sStmt = $pdo->prepare("SELECT * FROM whatsapp_onboarding_sessions WHERE msisdn = ? LIMIT 1");
    $sStmt->execute([$msisdn]);
    $session = $sStmt->fetch() ?: null;

    $reply = null;
    $createdAccount = null;
    $replyTenantId = 1;

    if (in_array($upper, ['CANCEL', 'STOP', 'RESET'], true)) {
        $pdo->prepare("DELETE FROM whatsapp_onboarding_sessions WHERE msisdn = ?")->execute([$msisdn]);
        $reply = 'Cancelled. Reply JOIN (create account), CODE (pairing code), STATUS (trial/plan), or INVOICE (billing & payment details) anytime.';
    } elseif (!$session && preg_match('/^(CODE|PAIR|ACTIVATE|WELCOME)\b/i', $textRaw)) {
        $acct = oasisFindTenantByPhone($pdo, $msisdn);
        if ($acct) {
            $replyTenantId = (int) $acct['id'];
            $pStmt = $pdo->prepare("SELECT pairing_code FROM agents WHERE tenant_id = ? ORDER BY id ASC LIMIT 1");
            $pStmt->execute([$replyTenantId]);
            $pCode = (string) ($pStmt->fetchColumn() ?: 'See portal');
            $reply = "Karibu {$acct['owner_name']}! Here are your Oasis Calls details for *{$acct['name']}*:\n\n"
                . "Portal: {$lc['portal_url']}/login\n"
                . "Email: {$acct['owner_email']}\n"
                . "6-Digit Android Pairing Code: *{$pCode}*\n\n"
                . "Reply STATUS for trial/plan info or INVOICE for payment details.";
        } else {
            $reply = "We couldn't find an account linked to this WhatsApp number yet. Reply *JOIN* to create your {$lc['trial_days']}-day Free Trial account in 30 seconds!";
        }
    } elseif (!$session && preg_match('/^(STATUS|TRIAL|PLAN)\b/i', $textRaw)) {
        $acct = oasisFindTenantByPhone($pdo, $msisdn);
        if ($acct) {
            $replyTenantId = (int) $acct['id'];
            $plans = $engine->getActiveSubscriptionPlans();
            $pCode = strtolower((string) ($acct['plan_code'] ?? 'starter'));
            $pInfo = $plans[$pCode] ?? ['name' => ucfirst($pCode), 'monthly_tzs' => 35000];
            $bStatus = strtoupper((string) ($acct['billing_status'] ?: 'TRIAL'));
            $dateLine = $bStatus === 'ACTIVE'
                ? ('Next Billing: ' . (substr((string) ($acct['next_billing_at'] ?: '—'), 0, 10)))
                : ('Free Trial Ends: ' . (substr((string) ($acct['trial_ends_at'] ?: 'Not set'), 0, 10)));
            $phCnt = (int) ($pdo->query("SELECT COUNT(*) FROM agents WHERE tenant_id = {$replyTenantId} AND device_uuid IS NOT NULL AND device_uuid != ''")->fetchColumn() ?: 0);
            $reply = "*{$acct['name']} — Account Status*\n"
                . "Plan: {$pInfo['name']} (TZS " . number_format((float) ($pInfo['monthly_tzs'] ?? 0)) . "/mo)\n"
                . "Status: {$bStatus}\n"
                . "{$dateLine}\n"
                . "Connected Phones: {$phCnt}\n\n"
                . "Reply *INVOICE* for payment details or *CODE* for your pairing code.";
        } else {
            $reply = "No Oasis Calls workspace is linked to this WhatsApp number yet. Reply *JOIN* to register in 30 seconds!";
        }
    } elseif (!$session && preg_match('/^(INVOICE|PAY|LIPA|BILL|RENEW)\b/i', $textRaw)) {
        $acct = oasisFindTenantByPhone($pdo, $msisdn);
        if ($acct) {
            $replyTenantId = (int) $acct['id'];
            $plans = $engine->getActiveSubscriptionPlans();
            $pCode = strtolower((string) ($acct['plan_code'] ?? 'starter'));
            $pInfo = $plans[$pCode] ?? ['name' => ucfirst($pCode), 'monthly_tzs' => 35000];
            $invStmt = $pdo->prepare("SELECT invoice_number, amount_local, status, issued_at FROM subscription_invoices WHERE tenant_id = ? ORDER BY id DESC LIMIT 1");
            $invStmt->execute([$replyTenantId]);
            $lastInv = $invStmt->fetch();
            $amt = is_array($lastInv) && (float) $lastInv['amount_local'] > 0 ? (float) $lastInv['amount_local'] : (float) ($pInfo['monthly_tzs'] ?? 35000);
            $invLine = is_array($lastInv) ? ("Latest Invoice: #{$lastInv['invoice_number']} ({$lastInv['status']})\n") : '';
            $reply = "*{$acct['name']} — Billing & Payment*\n"
                . $invLine
                . "Plan: {$pInfo['name']} — TZS " . number_format($amt) . "/mo\n"
                . "Pay via: {$lc['payment_details']}\n\n"
                . "After paying, reply here with your payment confirmation SMS and we will activate your account immediately!";
        } else {
            $reply = "No account found for this WhatsApp number. Reply *JOIN* to start your {$lc['trial_days']}-day Free Trial!";
        }
    } elseif (!$session && preg_match('/^(MENU|HELP|MSAADA)\b/i', $textRaw)) {
        $reply = "*Oasis Calls WhatsApp Self-Service (Free)*\n"
            . "• Reply *JOIN* or *SAJILI* — Create a {$lc['trial_days']}-day Free Trial account\n"
            . "• Reply *CODE* — Get your 6-digit Android Pairing Code\n"
            . "• Reply *STATUS* — Check your trial / subscription status\n"
            . "• Reply *INVOICE* — View your TZS plan fee & Lipa Namba payment details";
    } elseif (!$session) {
        if (preg_match('/^(JOIN|START|REGISTER|SIGNUP|SAJILI|JIUNGE|DEMO|HI|HELLO|HABARI)\b/i', $textRaw)) {
            $pdo->prepare("
                INSERT INTO whatsapp_onboarding_sessions (msisdn, step, updated_at)
                VALUES (?, 'ASK_NAME', ?)
                ON CONFLICT(msisdn) DO UPDATE SET step = 'ASK_NAME', full_name = NULL, company_name = NULL, email = NULL, updated_at = excluded.updated_at
            ")->execute([$msisdn, $nowIso]);
            $reply = "Karibu Oasis Calls! Let's create your {$lc['trial_days']}-day Free Trial account in 30 seconds.\n\nStep 1 of 3: Please reply with your *Full Name* (or reply CANCEL anytime).";
        } else {
            return [200, ['status' => 'ignored', 'reason' => 'Message does not match onboarding trigger keyword.']];
        }
    } elseif ($session['step'] === 'ASK_NAME') {
        $cleanName = mb_substr($textRaw, 0, 100);
        $pdo->prepare("UPDATE whatsapp_onboarding_sessions SET full_name = ?, step = 'ASK_COMPANY', updated_at = ? WHERE msisdn = ?")
            ->execute([$cleanName, $nowIso, $msisdn]);
        $reply = "Thanks {$cleanName}!\n\nStep 2 of 3: What is your *Company / Business Name*?";
    } elseif ($session['step'] === 'ASK_COMPANY') {
        $cleanCompany = mb_substr($textRaw, 0, 120);
        $pdo->prepare("UPDATE whatsapp_onboarding_sessions SET company_name = ?, step = 'ASK_EMAIL', updated_at = ? WHERE msisdn = ?")
            ->execute([$cleanCompany, $nowIso, $msisdn]);
        $reply = "Great! Almost done.\n\nStep 3 of 3: Reply with your *Work Email* (for logging into your dashboard).";
    } elseif ($session['step'] === 'ASK_EMAIL') {
        $email = strtolower(trim($textRaw));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $reply = 'That does not look like a valid email address. Please reply with a valid email (e.g. you@company.co.tz).';
        } else {
            $dup = $pdo->prepare("SELECT 1 FROM portal_users WHERE LOWER(email) = ? LIMIT 1");
            $dup->execute([$email]);
            if ($dup->fetchColumn()) {
                $reply = "An account with {$email} already exists! Sign in at {$lc['portal_url']}/login or reply with a different work email.";
            } else {
                // Auto-provision Tenant + Owner + 6-digit Pairing Code + API Key!
                $ownerName = (string) ($session['full_name'] ?: 'Owner');
                $companyName = (string) ($session['company_name'] ?: ($ownerName . ' Business'));
                $e164Phone = '+' . $msisdn;
                $baseSlug = preg_replace('/[^a-z0-9]+/', '-', strtolower($companyName)) ?: 'workspace';
                $slug = trim($baseSlug, '-') . '-' . random_int(1000, 9999);
                $trialEndsAt = gmdate('Y-m-d H:i:s', time() + ($lc['trial_days'] * 86400));

                $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
                $tempPass = 'Oasis@';
                for ($i = 0; $i < 6; $i++) {
                    $tempPass .= $alphabet[random_int(0, strlen($alphabet) - 1)];
                }

                $pdo->prepare("
                    INSERT INTO tenants (name, slug, plan_code, billing_cycle, currency, business_phone, business_email, trial_ends_at, billing_status, created_at, updated_at)
                    VALUES (?, ?, 'starter', 'monthly', 'TZS', ?, ?, ?, 'TRIAL', ?, ?)
                ")->execute([$companyName, $slug, $e164Phone, $email, $trialEndsAt, $nowIso, $nowIso]);
                $newTenantId = (int) $pdo->lastInsertId();

                $pdo->prepare("
                    INSERT INTO portal_users (tenant_id, name, email, phone, password_hash, role, is_active, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, 'owner', 1, ?, ?)
                ")->execute([$newTenantId, $ownerName, $email, $e164Phone, password_hash($tempPass, PASSWORD_DEFAULT), $nowIso, $nowIso]);

                do {
                    $code = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
                    $chk = $pdo->prepare("SELECT 1 FROM agents WHERE pairing_code = ?");
                    $chk->execute([$code]);
                } while ($chk->fetchColumn());

                $pdo->prepare("
                    INSERT INTO agents (tenant_id, name, phone_number, pairing_code, tracked_sim_slot, created_at, updated_at)
                    VALUES (?, ?, ?, ?, 'BOTH', ?, ?)
                ")->execute([$newTenantId, $ownerName . ' (Primary)', $e164Phone, $code, $nowIso, $nowIso]);

                $apiKey = 'oas_live_' . bin2hex(random_bytes(16));
                $maskedKey = function_exists('oasisMaskApiKey') ? oasisMaskApiKey($apiKey) : (substr($apiKey, 0, 12) . '••••••••' . substr($apiKey, -4));
                $pdo->prepare("
                    INSERT INTO integration_api_keys (tenant_id, label, key_prefix, key_hash, plain_preview, scopes, is_active, created_at)
                    VALUES (?, 'Main Operational System Key', ?, ?, ?, 'calls:read,reports:read,leads:read,leads:write,agents:read', 1, ?)
                ")->execute([$newTenantId, substr($apiKey, 0, 14), hash('sha256', $apiKey), $maskedKey, $nowIso]);

                $pdo->prepare("DELETE FROM whatsapp_onboarding_sessions WHERE msisdn = ?")->execute([$msisdn]);

                $reply = "Welcome to Oasis Calls, {$ownerName}! Your {$lc['trial_days']}-day Free Trial workspace ({$companyName}) is live.\n\n"
                    . "Portal: {$lc['portal_url']}/login\n"
                    . "Email: {$email}\n"
                    . "Temporary Password: {$tempPass}\n"
                    . "6-Digit Android Pairing Code: {$code}\n\n"
                    . "Please change your password after signing in. Need help? Call/WhatsApp +255 659 699 101.";

                $createdAccount = [
                    'tenant_id' => $newTenantId,
                    'email' => $email,
                    'pairing_code' => $code,
                    'trial_ends_at' => $trialEndsAt,
                ];

                // Also send backup Welcome SMS via OasisTech BulkSMS if enabled
                if ($lc['auto_welcome_sms']) {
                    $smsCopy = "Karibu {$ownerName}! Oasis Calls ({$companyName}) ready. Login: {$lc['portal_url']}/login | Email: {$email} | Pass: {$tempPass} | Pairing Code: {$code}";
                    oasisDispatchCustomerLifecycleMessage($pdo, $newTenantId, $e164Phone, $smsCopy, 'WA_REG_WELCOME_SMS', 'SMS', '', 'en_US', [], false, $smsTransport, $waTransport);
                }
            }
        }
    }

    if ($reply !== null) {
        $finalTenantId = (int) ($createdAccount['tenant_id'] ?? $replyTenantId);
        oasisDispatchCustomerLifecycleMessage(
            $pdo,
            $finalTenantId,
            '+' . $msisdn,
            $reply,
            'WA_REGISTRATION_BOT',
            'WHATSAPP',
            '',
            'en_US',
            [],
            true, // Free 24h inbound service window text reply!
            $smsTransport,
            $waTransport
        );
    }

    return [200, [
        'status' => 'ok',
        'msisdn' => $msisdn,
        'replied' => $reply !== null,
        'created_account' => $createdAccount,
    ]];
}

/**
 * Super Admin POST actions for Customer Lifecycle settings, Trial/Billing edits, Invoices, Reminders & Broadcasts.
 */
function handleOasisSuperAdminLifecycleActions(PortalEngine $engine, array $currentUser, string $method, string $uri): void
{
    if ($method !== 'POST' || !str_starts_with($uri, '/superadmin/lifecycle/')) {
        return;
    }
    $pdo = $engine->pdo;
    $lc = oasisGetLifecycleSettings($pdo);

    if ($uri === '/superadmin/lifecycle/save-settings') {
        $trialDays = max(1, min(90, (int) ($_POST['trial_days'] ?? 7)));
        $warnDays = max(1, min(14, (int) ($_POST['trial_warn_days'] ?? 2)));
        $payDetails = trim((string) ($_POST['payment_details'] ?? '')) ?: $lc['payment_details'];
        $portalUrl = rtrim(trim((string) ($_POST['portal_url'] ?? '')) ?: $lc['portal_url'], '/');
        $autoSms = !empty($_POST['auto_welcome_sms']) ? '1' : '0';
        $autoWa = !empty($_POST['auto_welcome_wa']) ? '1' : '0';
        $waReg = !empty($_POST['wa_reg_enabled']) ? '1' : '0';
        $waFreeOnly = !empty($_POST['wa_free_window_only']) ? '1' : '0';
        $waBotNum = oasisFormatTzMsisdn((string) ($_POST['wa_bot_number'] ?? '')) ?: '255757929972';
        $newSecret = trim((string) ($_POST['ghala_webhook_secret'] ?? ''));
        $webhookSecret = $newSecret !== '' ? $newSecret : $lc['ghala_webhook_secret'];

        oasisSetSystemSetting($pdo, 'lifecycle_trial_days', (string) $trialDays);
        oasisSetSystemSetting($pdo, 'lifecycle_trial_warn_days', (string) $warnDays);
        oasisSetSystemSetting($pdo, 'lifecycle_payment_details', $payDetails);
        oasisSetSystemSetting($pdo, 'lifecycle_portal_url', $portalUrl);
        oasisSetSystemSetting($pdo, 'lifecycle_auto_welcome_sms', $autoSms);
        oasisSetSystemSetting($pdo, 'lifecycle_auto_welcome_wa', $autoWa);
        oasisSetSystemSetting($pdo, 'lifecycle_wa_reg_enabled', $waReg);
        oasisSetSystemSetting($pdo, 'lifecycle_wa_free_window_only', $waFreeOnly);
        oasisSetSystemSetting($pdo, 'lifecycle_wa_bot_number', $waBotNum);
        oasisSetSystemSetting($pdo, 'lifecycle_ghala_webhook_secret', $webhookSecret);

        foreach (['tpl_welcome', 'tpl_trial_soon', 'tpl_trial_expired', 'tpl_invoice', 'tpl_payment_reminder', 'wa_tpl_welcome', 'wa_tpl_trial', 'wa_tpl_invoice', 'wa_tpl_lang'] as $field) {
            if (isset($_POST[$field])) {
                oasisSetSystemSetting($pdo, 'lifecycle_' . $field, trim((string) $_POST[$field]));
            }
        }

        $_SESSION['flash_status'] = "Saved Customer Lifecycle settings (Default Trial: {$trialDays} days, Warning: {$warnDays} days before end, Payment Details updated).";
        header('Location: /?tab=sa_customers');
        exit;
    }

    if ($uri === '/superadmin/lifecycle/run-trial-reminders') {
        $stats = oasisRunTrialReminders($engine);
        $_SESSION['flash_status'] = "Trial reminders run complete — Checked {$stats['checked']} trial(s): {$stats['ending_soon_sent']} ending-soon sent, {$stats['expired_sent']} expired sent, {$stats['skipped']} skipped.";
        header('Location: /?tab=sa_customers');
        exit;
    }

    if ($uri === '/superadmin/lifecycle/update-tenant-billing') {
        $tid = (int) ($_POST['tenant_id'] ?? 0);
        $actionType = trim((string) ($_POST['billing_action'] ?? ''));
        $customTrialDate = trim((string) ($_POST['trial_ends_date'] ?? ''));
        $nowIso = gmdate('Y-m-d H:i:s');
        if ($tid > 0) {
            if ($actionType === 'extend_7') {
                $newEnd = gmdate('Y-m-d H:i:s', time() + 7 * 86400);
                $pdo->prepare("UPDATE tenants SET billing_status = 'TRIAL', trial_ends_at = ?, updated_at = ? WHERE id = ?")->execute([$newEnd, $nowIso, $tid]);
                $_SESSION['flash_status'] = "Extended trial by +7 days (until " . substr($newEnd, 0, 10) . ").";
            } elseif ($actionType === 'extend_14') {
                $newEnd = gmdate('Y-m-d H:i:s', time() + 14 * 86400);
                $pdo->prepare("UPDATE tenants SET billing_status = 'TRIAL', trial_ends_at = ?, updated_at = ? WHERE id = ?")->execute([$newEnd, $nowIso, $tid]);
                $_SESSION['flash_status'] = "Extended trial by +14 days (until " . substr($newEnd, 0, 10) . ").";
            } elseif ($actionType === 'mark_paid') {
                $nextBill = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
                $pdo->prepare("UPDATE tenants SET billing_status = 'ACTIVE', next_billing_at = ?, updated_at = ? WHERE id = ?")->execute([$nextBill, $nowIso, $tid]);
                $_SESSION['flash_status'] = "Marked account as PAID ACTIVE (next billing: " . substr($nextBill, 0, 10) . ").";
            } elseif ($actionType === 'set_custom_date' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customTrialDate)) {
                $pdo->prepare("UPDATE tenants SET billing_status = 'TRIAL', trial_ends_at = ?, updated_at = ? WHERE id = ?")->execute([$customTrialDate . ' 23:59:59', $nowIso, $tid]);
                $_SESSION['flash_status'] = "Updated trial end date to {$customTrialDate}.";
            }
        }
        header('Location: /?tab=sa_customers#customer-billing-table');
        exit;
    }

    if ($uri === '/superadmin/lifecycle/send-invoice' || $uri === '/superadmin/lifecycle/send-payment-reminder') {
        $tid = (int) ($_POST['tenant_id'] ?? 0);
        $customAmt = isset($_POST['amount_tzs']) && (float) $_POST['amount_tzs'] > 0 ? (float) $_POST['amount_tzs'] : null;
        $dueDate = trim((string) ($_POST['due_date'] ?? '')) ?: null;
        $mode = ($uri === '/superadmin/lifecycle/send-invoice') ? 'INVOICE' : 'PAYMENT_REMINDER';
        $res = oasisSendCustomerInvoiceOrReminder($engine, $tid, $mode, $customAmt, $dueDate);
        if (!empty($res['ok'])) {
            $_SESSION['flash_status'] = $res['message'];
        } else {
            $_SESSION['flash_error'] = $res['message'];
        }
        header('Location: /?tab=sa_customers#customer-billing-table');
        exit;
    }

    if ($uri === '/superadmin/lifecycle/broadcast') {
        $audience = (string) ($_POST['audience'] ?? 'ALL');
        $channel = (string) ($_POST['channel'] ?? 'BOTH');
        $msgTpl = trim((string) ($_POST['message_text'] ?? ''));
        $waTpl = trim((string) ($_POST['wa_template_name'] ?? ''));
        $waLang = trim((string) ($_POST['wa_template_lang'] ?? 'en_US')) ?: 'en_US';

        if ($msgTpl === '') {
            $_SESSION['flash_error'] = 'Enter a holiday or announcement message before sending.';
        } else {
            $stats = oasisSendCustomerBroadcast($pdo, $audience, $channel, $msgTpl, $waTpl, $waLang);
            $_SESSION['flash_status'] = "Broadcast finished ({$stats['targeted']} account(s)): {$stats['sms_sent']} SMS sent, {$stats['wa_sent']} WhatsApp sent, {$stats['skipped_no_phone']} skipped (no phone), {$stats['failed']} failed.";
        }
        header('Location: /?tab=sa_customers');
        exit;
    }
}

/**
 * Render Super Admin Customer Lifecycle, Invoices, Holiday Broadcasts & WhatsApp Registration Console (`/?tab=sa_customers`).
 */
function renderOasisSuperAdminCustomersLifecycleSection(PortalEngine $engine, array $plans, string $csrfToken): void
{
    $pdo = $engine->pdo;
    $lc = oasisGetLifecycleSettings($pdo);
    $hasWebhookSecret = trim($lc['ghala_webhook_secret']) !== '';
    $webhookUrl = $lc['portal_url'] . '/api/v1/webhooks/ghala';
    $cronUrl = $lc['portal_url'] . '/api/v1/cron/lifecycle?key=' . $lc['cron_key'];

    $tenants = $pdo->query("
        SELECT t.*,
               (SELECT u.name FROM portal_users u WHERE u.tenant_id = t.id ORDER BY CASE WHEN u.role='owner' THEN 0 ELSE 1 END, u.id ASC LIMIT 1) AS owner_name,
               (SELECT u.phone FROM portal_users u WHERE u.tenant_id = t.id ORDER BY CASE WHEN u.role='owner' THEN 0 ELSE 1 END, u.id ASC LIMIT 1) AS owner_phone,
               (SELECT u.email FROM portal_users u WHERE u.tenant_id = t.id ORDER BY CASE WHEN u.role='owner' THEN 0 ELSE 1 END, u.id ASC LIMIT 1) AS owner_email
        FROM tenants t
        ORDER BY t.id DESC
    ")->fetchAll();
    ?>
    <div class="space-y-6">

        <!-- Top Row: Editable Lifecycle & WhatsApp Registration Settings + Holiday Broadcast Composer -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <!-- Editable Lifecycle, Trial, Payment Details & WhatsApp Registration Settings -->
            <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-4">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="text-base font-semibold text-[#202124] dark:text-white">Editable Customer Trial, Payment &amp; WhatsApp Registration Settings</h2>
                        <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-0.5">Change default free trial length, payment instructions, message templates, and WhatsApp self-registration anytime.</p>
                    </div>
                    <form method="POST" action="/superadmin/lifecycle/run-trial-reminders">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                        <button type="submit" class="px-3 py-1.5 rounded-lg bg-amber-500 hover:bg-amber-600 text-white text-xs font-bold shrink-0 transition">
                            Run Trial Reminders
                        </button>
                    </form>
                </div>

                <form method="POST" action="/superadmin/lifecycle/save-settings" autocomplete="off" class="space-y-3.5">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">

                    <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-xs font-semibold mb-1">Default Free Trial (Days)</label>
                            <input type="number" min="1" max="90" name="trial_days" value="<?= (int) $lc['trial_days'] ?>"
                                   class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-bold">
                        </div>
                        <div>
                            <label class="block text-xs font-semibold mb-1">Warn Before End (Days)</label>
                            <input type="number" min="1" max="14" name="trial_warn_days" value="<?= (int) $lc['trial_warn_days'] ?>"
                                   class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-bold">
                        </div>
                        <div class="col-span-2 sm:col-span-1">
                            <label class="block text-xs font-semibold mb-1">Portal URL</label>
                            <input type="url" name="portal_url" value="<?= htmlspecialchars($lc['portal_url']) ?>"
                                   class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold mb-1">Payment Details (Shown on Invoices &amp; Payment Reminders)</label>
                        <textarea name="payment_details" rows="2" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs"
                                  placeholder="e.g. M-Pesa Lipa Namba: 5544332 (Oasis Technologies) or CRDB Acc: ..."><?= htmlspecialchars($lc['payment_details']) ?></textarea>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs">
                        <label class="flex items-start gap-2 p-2.5 rounded-lg bg-emerald-50 dark:bg-emerald-500/10 border border-emerald-300/70 dark:border-emerald-500/30 cursor-pointer sm:col-span-2">
                            <input type="checkbox" name="wa_free_window_only" value="1" <?= $lc['wa_free_window_only'] ? 'checked' : '' ?> class="mt-0.5 w-4 h-4 accent-[#25D366]">
                            <span>
                                <strong class="block text-emerald-800 dark:text-emerald-300">Free 24h Window Only (Zero Facebook/Meta Billing)</strong>
                                <span class="text-[11px] text-[#3C4043] dark:text-slate-300">Never send paid Meta outbound templates. Only send FREE WhatsApp replies after a customer messages you first (outside 24h, sends Oasis BulkSMS with a 1-tap WhatsApp link so the customer initiates!).</span>
                            </span>
                        </label>
                        <label class="flex items-center gap-2 p-2.5 rounded-lg bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] cursor-pointer">
                            <input type="checkbox" name="auto_welcome_sms" value="1" <?= $lc['auto_welcome_sms'] ? 'checked' : '' ?> class="w-4 h-4 accent-[#1A73E8]">
                            <span class="font-semibold">Auto Welcome SMS</span>
                        </label>
                        <label class="flex items-center gap-2 p-2.5 rounded-lg bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] cursor-pointer">
                            <input type="checkbox" name="auto_welcome_wa" value="1" <?= $lc['auto_welcome_wa'] ? 'checked' : '' ?> class="w-4 h-4 accent-[#25D366]">
                            <span class="font-semibold">Auto Welcome WA (Free 24h)</span>
                        </label>
                        <label class="flex items-center gap-2 p-2.5 rounded-lg bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E] cursor-pointer">
                            <input type="checkbox" name="wa_reg_enabled" value="1" <?= $lc['wa_reg_enabled'] ? 'checked' : '' ?> class="w-4 h-4 accent-[#25D366]">
                            <span class="font-semibold">WhatsApp Self-Service Bot</span>
                        </label>
                        <div>
                            <input type="text" name="wa_bot_number" value="<?= htmlspecialchars($lc['wa_bot_number']) ?>" placeholder="Ghala WA # (e.g. 255757929972)"
                                   class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-2 text-xs font-mono" title="Your Ghala WhatsApp Business Number">
                        </div>
                    </div>

                    <!-- Ghala Webhook & Daily Cron Info -->
                    <div class="rounded-lg bg-sky-50 dark:bg-sky-500/10 border border-sky-200 dark:border-sky-500/30 p-3 space-y-2 text-[11px]">
                        <div>
                            <span class="font-bold text-[#0288D1] dark:text-[#38BDF8]">Ghala Incoming Webhook URL (for WhatsApp Self-Registration):</span>
                            <code class="block font-mono mt-0.5 break-all text-[#202124] dark:text-slate-200"><?= htmlspecialchars($webhookUrl) ?></code>
                        </div>
                        <div>
                            <label class="block font-semibold text-[#3C4043] dark:text-slate-300 mb-1">
                                Ghala Webhook Signing Secret (Optional) <?php if ($hasWebhookSecret): ?><span class="text-emerald-600 ml-1">Saved ✓</span><?php endif; ?>
                            </label>
                            <input type="password" name="ghala_webhook_secret" value="" autocomplete="new-password" data-lpignore="true"
                                   placeholder="<?= $hasWebhookSecret ? 'Leave blank to keep saved secret' : 'Paste secret from Ghala → Developers → Webhooks' ?>"
                                   class="w-full rounded-lg border border-sky-300/70 dark:border-slate-700 bg-white dark:bg-[#13161B] px-2.5 py-1.5 text-xs font-mono">
                        </div>
                        <div>
                            <span class="font-bold text-[#0288D1] dark:text-[#38BDF8]">Daily Cron URL (Auto Trial Reminders):</span>
                            <code class="block font-mono mt-0.5 break-all text-[#202124] dark:text-slate-200"><?= htmlspecialchars($cronUrl) ?></code>
                        </div>
                    </div>

                    <details class="rounded-lg border border-[#E8EAED] dark:border-[#2D333E] p-3">
                        <summary class="text-xs font-semibold cursor-pointer text-[#1A73E8] dark:text-[#8AB4F8] select-none">Edit Message Templates &amp; Meta Template Names</summary>
                        <div class="mt-3 space-y-2.5 text-xs">
                            <div>
                                <label class="block font-semibold mb-1">Welcome Message (<code>{name}</code> <code>{company_name}</code> <code>{trial_days}</code> <code>{pairing_code}</code> <code>{portal_url}</code>)</label>
                                <textarea name="tpl_welcome" rows="2" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs"><?= htmlspecialchars($lc['tpl_welcome']) ?></textarea>
                            </div>
                            <div>
                                <label class="block font-semibold mb-1">Trial Ending Soon (<code>{days_left}</code> <code>{trial_ends_date}</code> <code>{plan_name}</code> <code>{amount_tzs}</code> <code>{payment_details}</code>)</label>
                                <textarea name="tpl_trial_soon" rows="2" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs"><?= htmlspecialchars($lc['tpl_trial_soon']) ?></textarea>
                            </div>
                            <div>
                                <label class="block font-semibold mb-1">Trial Expired</label>
                                <textarea name="tpl_trial_expired" rows="2" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs"><?= htmlspecialchars($lc['tpl_trial_expired']) ?></textarea>
                            </div>
                            <div>
                                <label class="block font-semibold mb-1">Invoice Message (<code>{invoice_number}</code> <code>{due_date}</code> <code>{amount_tzs}</code> <code>{payment_details}</code>)</label>
                                <textarea name="tpl_invoice" rows="2" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs"><?= htmlspecialchars($lc['tpl_invoice']) ?></textarea>
                            </div>
                            <div>
                                <label class="block font-semibold mb-1">Payment Reminder</label>
                                <textarea name="tpl_payment_reminder" rows="2" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs"><?= htmlspecialchars($lc['tpl_payment_reminder']) ?></textarea>
                            </div>
                            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-1">
                                <div>
                                    <label class="block text-[11px] font-semibold mb-1">WA Welcome Tpl</label>
                                    <input type="text" name="wa_tpl_welcome" value="<?= htmlspecialchars($lc['wa_tpl_welcome']) ?>" placeholder="Optional Meta name" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2 py-1.5 text-[11px] font-mono">
                                </div>
                                <div>
                                    <label class="block text-[11px] font-semibold mb-1">WA Trial Tpl</label>
                                    <input type="text" name="wa_tpl_trial" value="<?= htmlspecialchars($lc['wa_tpl_trial']) ?>" placeholder="Optional Meta name" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2 py-1.5 text-[11px] font-mono">
                                </div>
                                <div>
                                    <label class="block text-[11px] font-semibold mb-1">WA Invoice Tpl</label>
                                    <input type="text" name="wa_tpl_invoice" value="<?= htmlspecialchars($lc['wa_tpl_invoice']) ?>" placeholder="Optional Meta name" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2 py-1.5 text-[11px] font-mono">
                                </div>
                                <div>
                                    <label class="block text-[11px] font-semibold mb-1">WA Language</label>
                                    <input type="text" name="wa_tpl_lang" value="<?= htmlspecialchars($lc['wa_tpl_lang']) ?>" placeholder="en_US / sw" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2 py-1.5 text-[11px] font-mono">
                                </div>
                            </div>
                        </div>
                    </details>

                    <button type="submit" class="w-full py-2.5 rounded-lg bg-[#1A73E8] hover:bg-blue-700 text-white text-xs font-bold transition">
                        Save All Lifecycle &amp; Payment Settings
                    </button>
                </form>
            </div>

            <!-- Holiday & Announcement Broadcast Composer -->
            <div class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-4">
                <div>
                    <h2 class="text-base font-semibold text-[#202124] dark:text-white">Holiday &amp; Customer Broadcast (Bulk SMS &amp; WhatsApp)</h2>
                    <p class="text-xs text-[#5F6368] dark:text-slate-400 mt-0.5">Send Eid, Christmas, New Year, Independence Day greetings, or product announcements to all or filtered customers.</p>
                </div>

                <form method="POST" action="/superadmin/lifecycle/broadcast" class="space-y-3.5" onsubmit="return confirm('Send this broadcast to the selected customer audience?');">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-semibold mb-1">Target Audience</label>
                            <select name="audience" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-semibold">
                                <option value="ALL">All Active Customers</option>
                                <option value="TRIAL">Free Trial Customers Only</option>
                                <option value="ACTIVE">Paid Subscribers Only</option>
                                <option value="STARTER">Starter Plan Customers</option>
                                <option value="GROWTH">Growth Plan Customers</option>
                                <option value="ENTERPRISE">Enterprise Plan Customers</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold mb-1">Delivery Channel</label>
                            <select name="channel" class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-semibold">
                                <option value="BOTH">Both (Bulk SMS + WhatsApp)</option>
                                <option value="SMS">OasisTech BulkSMS Only</option>
                                <option value="WHATSAPP">Ghala WhatsApp Only</option>
                            </select>
                        </div>
                    </div>

                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label class="text-xs font-semibold">Broadcast Message</label>
                            <span class="text-[10px] text-[#5F6368]">Variables: <code>{name}</code> <code>{company_name}</code></span>
                        </div>
                        <textarea name="message_text" rows="4" required placeholder="e.g. Heri ya Sikukuu {name}! Timu ya Oasis Technologies inawatakia {company_name} sikukuu njema yenye baraka na mafanikio."
                                  class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs"></textarea>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div class="sm:col-span-2">
                            <label class="block text-xs font-semibold mb-1">Approved Ghala WhatsApp Template (Optional)</label>
                            <input type="text" name="wa_template_name" placeholder="e.g. holiday_greeting (recommended for WhatsApp)"
                                   class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-semibold mb-1">Language</label>
                            <input type="text" name="wa_template_lang" value="<?= htmlspecialchars($lc['wa_tpl_lang']) ?>"
                                   class="w-full rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-2 text-xs font-mono">
                        </div>
                    </div>

                    <button type="submit" class="w-full py-2.5 rounded-lg bg-[#061826] dark:bg-[#25D366] text-white dark:text-[#061826] text-xs font-extrabold hover:opacity-95 transition">
                        Send Holiday / Customer Broadcast
                    </button>
                </form>

                <div class="rounded-lg bg-emerald-50 dark:bg-emerald-500/10 border border-emerald-200 dark:border-emerald-500/30 p-3.5 text-xs space-y-1.5">
                    <p class="font-bold text-emerald-700 dark:text-emerald-300">Zero-Meta-Billing Customer-Initiated WhatsApp Links</p>
                    <p class="text-[11px] text-[#3C4043] dark:text-slate-300">
                        Share these links anywhere (Instagram, website, Bulk SMS) so the <strong>customer texts you first</strong> — opening a <strong>100% FREE 24-hour WhatsApp window</strong>:
                    </p>
                    <ul class="text-[11px] font-mono text-[#202124] dark:text-slate-200 space-y-0.5">
                        <li>• Register: <code>https://wa.me/<?= htmlspecialchars($lc['wa_bot_number']) ?>?text=JOIN</code></li>
                        <li>• Pairing Code: <code>https://wa.me/<?= htmlspecialchars($lc['wa_bot_number']) ?>?text=CODE</code></li>
                        <li>• Trial Status: <code>https://wa.me/<?= htmlspecialchars($lc['wa_bot_number']) ?>?text=STATUS</code></li>
                        <li>• Invoice &amp; Pay: <code>https://wa.me/<?= htmlspecialchars($lc['wa_bot_number']) ?>?text=INVOICE</code></li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Customer Trials, Invoices & Payment Reminders Table -->
        <div id="customer-billing-table" class="rounded-xl bg-white dark:bg-[#1B1F27] border border-[#E8EAED] dark:border-[#2D333E] p-6 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h3 class="text-sm font-semibold text-[#202124] dark:text-white">Customer Trials, Invoices &amp; Payment Reminders (<?= count($tenants) ?>)</h3>
                    <p class="text-[11px] text-[#5F6368] dark:text-slate-400">Extend trials, mark customers as Paid, or send instant Invoices &amp; Payment Reminders via WhatsApp + Bulk SMS.</p>
                </div>
                <a href="/?tab=sa_gateways#sa-message-history" class="text-xs font-semibold text-[#1A73E8] dark:text-[#8AB4F8] hover:underline">
                    View Full SMS &amp; WhatsApp Message History &rarr;
                </a>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-xs">
                    <thead>
                        <tr class="border-b border-[#E8EAED] dark:border-[#2D333E] text-[11px] uppercase text-[#5F6368] dark:text-slate-400">
                            <th class="py-2.5 px-2">Customer / Phone</th>
                            <th class="py-2.5 px-2">Plan &amp; Status</th>
                            <th class="py-2.5 px-2">Trial / Renewal Date</th>
                            <th class="py-2.5 px-2">Adjust Trial / Status</th>
                            <th class="py-2.5 px-2 text-right">Send Invoice / Reminder</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#F1F3F4] dark:divide-[#2D333E]">
                        <?php foreach ($tenants as $t):
                            $tid = (int) $t['id'];
                            $phone = trim((string) ($t['owner_phone'] ?: ($t['business_phone'] ?: '')));
                            $bStatus = strtoupper((string) ($t['billing_status'] ?: 'TRIAL'));
                            $trialDate = !empty($t['trial_ends_at']) ? substr((string) $t['trial_ends_at'], 0, 10) : '';
                            $planCode = strtolower((string) ($t['plan_code'] ?? 'starter'));
                            $planInfo = $plans[$planCode] ?? ['name' => ucfirst($planCode), 'monthly_tzs' => 35000];
                            $isExpired = ($bStatus === 'TRIAL' && !empty($t['trial_ends_at']) && strtotime((string) $t['trial_ends_at'] . ' UTC') <= time());
                        ?>
                            <tr class="hover:bg-[#F8F9FA] dark:hover:bg-white/[0.02] align-middle">
                                <td class="py-3 px-2">
                                    <p class="font-semibold text-[#202124] dark:text-white"><?= htmlspecialchars((string) $t['name']) ?></p>
                                    <p class="text-[11px] text-[#5F6368] dark:text-slate-400">
                                        <?= htmlspecialchars((string) ($t['owner_name'] ?: 'Owner')) ?> ·
                                        <span class="font-mono"><?= htmlspecialchars($phone !== '' ? $phone : 'No phone') ?></span>
                                    </p>
                                </td>
                                <td class="py-3 px-2 whitespace-nowrap">
                                    <p class="font-semibold"><?= htmlspecialchars((string) ($planInfo['name'] ?? ucfirst($planCode))) ?> (TZS <?= number_format((float) ($planInfo['monthly_tzs'] ?? 0)) ?>)</p>
                                    <span class="inline-block mt-0.5 px-2 py-0.5 rounded-full text-[10px] font-bold <?= $bStatus === 'ACTIVE'
                                        ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300'
                                        : ($isExpired ? 'bg-rose-500/15 text-rose-600 dark:text-rose-400' : 'bg-amber-500/15 text-amber-700 dark:text-amber-300') ?>">
                                        <?= $isExpired ? 'TRIAL EXPIRED' : htmlspecialchars($bStatus) ?>
                                    </span>
                                </td>
                                <td class="py-3 px-2 font-mono text-[11px] whitespace-nowrap">
                                    <?php if ($bStatus === 'ACTIVE'): ?>
                                        Next bill: <?= htmlspecialchars(substr((string) ($t['next_billing_at'] ?: '—'), 0, 10)) ?>
                                    <?php else: ?>
                                        Trial ends: <?= htmlspecialchars($trialDate ?: 'Not set') ?>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3 px-2">
                                    <div class="flex flex-wrap items-center gap-1">
                                        <form method="POST" action="/superadmin/lifecycle/update-tenant-billing" class="inline">
                                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="tenant_id" value="<?= $tid ?>">
                                            <input type="hidden" name="billing_action" value="extend_7">
                                            <button type="submit" class="px-2 py-1 rounded bg-slate-100 dark:bg-slate-800 hover:bg-sky-500 hover:text-white text-[11px] font-semibold transition">+7d Trial</button>
                                        </form>
                                        <form method="POST" action="/superadmin/lifecycle/update-tenant-billing" class="inline">
                                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="tenant_id" value="<?= $tid ?>">
                                            <input type="hidden" name="billing_action" value="mark_paid">
                                            <button type="submit" class="px-2 py-1 rounded bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 hover:bg-emerald-600 hover:text-white text-[11px] font-semibold transition">Mark Paid</button>
                                        </form>
                                        <form method="POST" action="/superadmin/lifecycle/update-tenant-billing" class="inline-flex items-center gap-1">
                                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="tenant_id" value="<?= $tid ?>">
                                            <input type="hidden" name="billing_action" value="set_custom_date">
                                            <input type="date" name="trial_ends_date" value="<?= htmlspecialchars($trialDate) ?>" class="rounded border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-1.5 py-0.5 text-[10px]">
                                            <button type="submit" class="px-1.5 py-0.5 rounded bg-[#1A73E8] text-white text-[10px] font-bold">Set</button>
                                        </form>
                                    </div>
                                </td>
                                <td class="py-3 px-2 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1.5">
                                        <form method="POST" action="/superadmin/lifecycle/send-invoice" class="inline">
                                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="tenant_id" value="<?= $tid ?>">
                                            <button type="submit" class="px-2.5 py-1 rounded-lg bg-[#1A73E8] hover:bg-blue-700 text-white text-[11px] font-semibold transition">Send Invoice</button>
                                        </form>
                                        <form method="POST" action="/superadmin/lifecycle/send-payment-reminder" class="inline">
                                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="tenant_id" value="<?= $tid ?>">
                                            <button type="submit" class="px-2.5 py-1 rounded-lg bg-amber-500/15 text-amber-700 dark:text-amber-300 hover:bg-amber-500 hover:text-white text-[11px] font-semibold transition">Remind</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
}
