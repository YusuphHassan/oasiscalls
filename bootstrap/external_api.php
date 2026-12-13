<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

function handleOasisApiRequest(PortalEngine $engine, string $method, string $uri): void
{
    if (function_exists('oasisSendSecurityHeaders')) {
        oasisSendSecurityHeaders();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, X-API-Key, Accept');
    header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');

    if ($method === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    $rawBody = file_get_contents('php://input') ?: '{}';
    $payload = json_decode($rawBody, true);
    if (!is_array($payload)) {
        $payload = $_POST;
    }

    $clientIp = function_exists('oasisClientIp') ? oasisClientIp() : '127.0.0.1';

    // 1. Minimal Public Health Check Endpoint (no internal tenant/volume disclosure)
    if ($method === 'GET' && ($uri === '/api/v1/health' || $uri === '/api/v1/ping')) {
        http_response_code(200);
        echo json_encode([
            'status' => 'ok',
            'service' => 'Oasis Calls Cloud Sync API',
            'server_time_utc' => gmdate('c'),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // 1b. Ghala Incoming WhatsApp Webhook (Self-Registration Bot, HMAC-SHA256 verified)
    if ($method === 'POST' && $uri === '/api/v1/webhooks/ghala') {
        if (function_exists('handleOasisGhalaWebhook')) {
            [$status, $body] = handleOasisGhalaWebhook($engine, $rawBody);
            http_response_code($status);
            echo json_encode($body, JSON_UNESCAPED_SLASHES);
            exit;
        }
        http_response_code(501);
        echo json_encode(['status' => 'error', 'message' => 'Webhook handler unavailable.']);
        exit;
    }

    // 1c. Secured Daily Lifecycle Cron Endpoint (Trial Ending / Expired Reminders)
    if (($method === 'GET' || $method === 'POST') && $uri === '/api/v1/cron/lifecycle') {
        if (!function_exists('oasisGetLifecycleSettings') || !function_exists('oasisRunTrialReminders')) {
            http_response_code(501);
            echo json_encode(['status' => 'error', 'message' => 'Lifecycle module unavailable.']);
            exit;
        }
        $lc = oasisGetLifecycleSettings($engine->pdo);
        $sentKey = trim((string) ($_GET['key'] ?? $_SERVER['HTTP_X_CRON_KEY'] ?? ''));
        if ($sentKey === '' || !hash_equals((string) $lc['cron_key'], $sentKey)) {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => 'Invalid cron key.']);
            exit;
        }
        $stats = oasisRunTrialReminders($engine);
        http_response_code(200);
        echo json_encode(['status' => 'ok', 'ran_at_utc' => gmdate('c'), 'trial_reminders' => $stats], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // 2. Android Agent Pairing Endpoint (Rate-Limited to prevent 6-digit code brute-forcing)
    if ($method === 'POST' && $uri === '/api/v1/agent/pair') {
        if (function_exists('oasisCheckRateLimit')) {
            $rl = oasisCheckRateLimit($engine->pdo, 'api_pair:' . $clientIp, 10, 900, true);
            if (!$rl['allowed']) {
                header('Retry-After: ' . $rl['retry_after']);
                http_response_code(429);
                echo json_encode([
                    'status' => 'error',
                    'message' => 'Too many pairing attempts. Please wait before trying again.',
                    'retry_after_seconds' => $rl['retry_after'],
                ], JSON_UNESCAPED_SLASHES);
                exit;
            }
        }
        [$status, $body] = $engine->apiPair($payload);
        if (function_exists('oasisDebugLog')) {
            oasisDebugLog(
                $engine->pdo,
                $status >= 400 ? 'WARN' : 'API',
                'agent_pair',
                $status >= 400 ? ('Android pairing failed (HTTP ' . $status . '): ' . ($body['message'] ?? 'Unknown')) : ('Android device paired: ' . ($body['agent']['name'] ?? 'Agent')),
                ['status' => $status, 'device_model' => $payload['device_model'] ?? null]
            );
        }
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
        exit;
    }

    // 3. External Operational System API (X-API-Key or Bearer oas_... + Rate-Limited)
    if (strpos($uri, '/api/v1/external/') === 0) {
        if (function_exists('oasisCheckRateLimit')) {
            $rl = oasisCheckRateLimit($engine->pdo, 'api_ext:' . $clientIp, 120, 60, true);
            if (!$rl['allowed']) {
                header('Retry-After: ' . $rl['retry_after']);
                http_response_code(429);
                echo json_encode([
                    'status' => 'error',
                    'message' => 'Rate limit exceeded. Max 120 requests per minute.',
                ], JSON_UNESCAPED_SLASHES);
                exit;
            }
        }
        $apiKey = PortalEngine::extractApiKeyHeader();
        $keyRecord = $engine->authenticateExternalApiKey($apiKey);
        if (!$keyRecord) {
            http_response_code(401);
            echo json_encode([
                'status' => 'error',
                'message' => 'Invalid or missing API Key. Pass X-API-Key header or Authorization: Bearer <api_key>.',
            ], JSON_UNESCAPED_SLASHES);
            exit;
        }

        $tenantId = (int) $keyRecord['tenant_id'];
        $pdo = $engine->pdo;

        // GET /api/v1/external/calls
        if ($method === 'GET' && $uri === '/api/v1/external/calls') {
            $where = ['c.tenant_id = ?'];
            $params = [$tenantId];

            if (!empty($_GET['call_type'])) {
                $where[] = 'UPPER(c.call_type) = ?';
                $params[] = strtoupper(trim((string) $_GET['call_type']));
            }
            if (!empty($_GET['agent_id'])) {
                $where[] = 'c.agent_id = ?';
                $params[] = (int) $_GET['agent_id'];
            }
            if (!empty($_GET['phone'])) {
                $norm = PortalEngine::normalizePhone((string) $_GET['phone']);
                $where[] = '(c.client_phone LIKE ? OR c.normalized_phone LIKE ?)';
                $params[] = '%' . trim((string) $_GET['phone']) . '%';
                $params[] = '%' . $norm . '%';
            }
            if (!empty($_GET['unresolved_only']) && $_GET['unresolved_only'] !== '0') {
                $where[] = "c.is_resolved = 0 AND c.call_type IN ('MISSED', 'REJECTED')";
            }
            if (!empty($_GET['from'])) {
                $fromTs = is_numeric($_GET['from']) ? (int) $_GET['from'] : (strtotime((string) $_GET['from']) * 1000);
                if ($fromTs > 0) {
                    $where[] = 'c.call_timestamp >= ?';
                    $params[] = $fromTs;
                }
            }
            if (!empty($_GET['to'])) {
                $toTs = is_numeric($_GET['to']) ? (int) $_GET['to'] : (strtotime((string) $_GET['to']) * 1000);
                if ($toTs > 0) {
                    $where[] = 'c.call_timestamp <= ?';
                    $params[] = $toTs;
                }
            }

            $limit = min(500, max(1, (int) ($_GET['limit'] ?? 100)));
            $offset = max(0, (int) ($_GET['offset'] ?? 0));

            $sqlWhere = implode(' AND ', $where);
            $countStmt = $pdo->prepare("SELECT COUNT(*) FROM call_logs c WHERE {$sqlWhere}");
            $countStmt->execute($params);
            $total = (int) $countStmt->fetchColumn();

            $stmt = $pdo->prepare("
                SELECT c.*, a.name AS agent_name, a.pairing_code AS agent_code
                FROM call_logs c
                LEFT JOIN agents a ON a.id = c.agent_id
                WHERE {$sqlWhere}
                ORDER BY c.call_timestamp DESC
                LIMIT {$limit} OFFSET {$offset}
            ");
            $stmt->execute($params);
            $rows = $stmt->fetchAll();

            echo json_encode([
                'status' => 'ok',
                'tenant_id' => $tenantId,
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
                'calls' => array_map(fn (array $r) => [
                    'id' => (int) $r['id'],
                    'sync_hash' => $r['sync_hash'],
                    'agent_id' => $r['agent_id'] !== null ? (int) $r['agent_id'] : null,
                    'agent_name' => $r['agent_name'],
                    'client_phone' => $r['client_phone'],
                    'normalized_phone' => $r['normalized_phone'],
                    'contact_name' => $r['contact_name'],
                    'call_type' => $r['call_type'],
                    'duration_seconds' => (int) $r['duration_seconds'],
                    'call_timestamp' => (int) $r['call_timestamp'],
                    'call_iso_time' => gmdate('c', (int) ($r['call_timestamp'] > 20000000000 ? floor($r['call_timestamp'] / 1000) : $r['call_timestamp'])),
                    'sim_slot_label' => $r['sim_slot_label'],
                    'is_resolved' => (int) $r['is_resolved'] === 1,
                    'disposition_tag' => $r['disposition_tag'],
                    'note' => $r['note'],
                    'follow_up_timestamp' => $r['follow_up_timestamp'] !== null ? (int) $r['follow_up_timestamp'] : null,
                ], $rows),
            ], JSON_UNESCAPED_SLASHES);
            exit;
        }

        // GET /api/v1/external/reports/summary
        if ($method === 'GET' && $uri === '/api/v1/external/reports/summary') {
            $stmt = $pdo->prepare("SELECT * FROM call_logs WHERE tenant_id = ? ORDER BY call_timestamp DESC");
            $stmt->execute([$tenantId]);
            $all = $stmt->fetchAll();

            $todayStart = strtotime('today 00:00:00');
            $todayEnd = strtotime('today 23:59:59');
            $yesterdayStart = strtotime('yesterday 00:00:00');
            $yesterdayEnd = strtotime('yesterday 23:59:59');
            $lastWeekStart = strtotime('-7 days 00:00:00', $yesterdayStart);
            $lastWeekEnd = strtotime('-1 day 23:59:59', $yesterdayStart);

            $todayCalls = [];
            $yesterdayCalls = [];
            $lastWeekCalls = [];
            foreach ($all as $call) {
                $ts = (int) $call['call_timestamp'];
                $sec = $ts > 20000000000 ? (int) floor($ts / 1000) : $ts;
                if ($sec >= $todayStart && $sec <= $todayEnd) {
                    $todayCalls[] = $call;
                } elseif ($sec >= $yesterdayStart && $sec <= $yesterdayEnd) {
                    $yesterdayCalls[] = $call;
                } elseif ($sec >= $lastWeekStart && $sec <= $lastWeekEnd) {
                    $lastWeekCalls[] = $call;
                }
            }

            echo json_encode([
                'status' => 'ok',
                'tenant_name' => $keyRecord['tenant_name'],
                'generated_at' => gmdate('c'),
                'periods' => [
                    'today' => $engine->computePeriodMetrics($todayCalls),
                    'yesterday' => $engine->computePeriodMetrics($yesterdayCalls),
                    'last_week' => $engine->computePeriodMetrics($lastWeekCalls),
                    'all_time' => $engine->computePeriodMetrics($all),
                ],
            ], JSON_UNESCAPED_SLASHES);
            exit;
        }

        // GET /api/v1/external/agents
        if ($method === 'GET' && $uri === '/api/v1/external/agents') {
            $stmt = $pdo->prepare("
                SELECT a.id, a.name, a.phone_number, a.pairing_code, a.device_uuid, a.device_model, a.tracked_sim_slot, a.last_sync_at,
                       (SELECT COUNT(*) FROM call_logs c WHERE c.agent_id = a.id) AS total_calls,
                       (SELECT COALESCE(SUM(c.duration_seconds), 0) FROM call_logs c WHERE c.agent_id = a.id) AS total_talk_seconds
                FROM agents a
                WHERE a.tenant_id = ?
                ORDER BY a.id ASC
            ");
            $stmt->execute([$tenantId]);
            echo json_encode(['status' => 'ok', 'agents' => $stmt->fetchAll()], JSON_UNESCAPED_SLASHES);
            exit;
        }

        // GET /api/v1/external/leads
        if ($method === 'GET' && $uri === '/api/v1/external/leads') {
            $stmt = $pdo->prepare("SELECT * FROM leads WHERE tenant_id = ? ORDER BY id DESC LIMIT 500");
            $stmt->execute([$tenantId]);
            echo json_encode(['status' => 'ok', 'leads' => $stmt->fetchAll()], JSON_UNESCAPED_SLASHES);
            exit;
        }

        // POST /api/v1/external/leads (Push single or batch leads from Main Operational System -> Android Auto-Dialer)
        if ($method === 'POST' && $uri === '/api/v1/external/leads') {
            $items = isset($payload['leads']) && is_array($payload['leads']) ? $payload['leads'] : [$payload];
            $createdIds = [];
            $now = gmdate('Y-m-d H:i:s');

            foreach ($items as $item) {
                $phone = trim((string) ($item['phone_number'] ?? ''));
                if ($phone === '') {
                    continue;
                }
                $name = trim((string) ($item['name'] ?? $phone)) ?: $phone;
                $stage = strtoupper(trim((string) ($item['stage'] ?? 'NEW'))) ?: 'NEW';
                $campaign = trim((string) ($item['assigned_campaign'] ?? 'Operational System Sync')) ?: 'Operational System Sync';
                $notes = isset($item['notes']) ? trim((string) $item['notes']) : null;
                $agentId = !empty($item['agent_id']) ? (int) $item['agent_id'] : null;
                $extRef = isset($item['external_ref']) ? trim((string) $item['external_ref']) : null;

                $pdo->prepare("
                    INSERT INTO leads (tenant_id, agent_id, external_ref, name, phone_number, normalized_phone, stage, notes, assigned_campaign, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $tenantId, $agentId, $extRef, $name, $phone, PortalEngine::normalizePhone($phone),
                    $stage, $notes, $campaign, $now, $now,
                ]);
                $createdIds[] = (int) $pdo->lastInsertId();
            }

            http_response_code(201);
            echo json_encode([
                'status' => 'ok',
                'created_count' => count($createdIds),
                'lead_ids' => $createdIds,
            ], JSON_UNESCAPED_SLASHES);
            exit;
        }

        // PATCH /api/v1/external/leads/{id}
        if (($method === 'PATCH' || $method === 'PUT') && preg_match('#^/api/v1/external/leads/(\d+)$#', $uri, $m)) {
            $leadId = (int) $m[1];
            $stage = isset($payload['stage']) ? strtoupper(trim((string) $payload['stage'])) : null;
            $notes = array_key_exists('notes', $payload) ? trim((string) $payload['notes']) : null;

            $stmt = $pdo->prepare("SELECT * FROM leads WHERE id = ? AND tenant_id = ? LIMIT 1");
            $stmt->execute([$leadId, $tenantId]);
            $lead = $stmt->fetch();
            if (!$lead) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Lead not found']);
                exit;
            }

            $pdo->prepare("UPDATE leads SET stage = ?, notes = ?, updated_at = ? WHERE id = ?")
                ->execute([$stage ?: $lead['stage'], $notes !== null ? $notes : $lead['notes'], gmdate('Y-m-d H:i:s'), $leadId]);

            echo json_encode(['status' => 'ok', 'lead_id' => $leadId, 'stage' => $stage ?: $lead['stage']]);
            exit;
        }

        // GET /api/v1/external/export/csv
        if ($method === 'GET' && $uri === '/api/v1/external/export/csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="oasis_calls_export_' . date('Ymd_His') . '.csv"');
            $out = fopen('php://output', 'w');
            fputcsv($out, ['ID', 'SyncHash', 'ClientPhone', 'ContactName', 'CallType', 'DurationSec', 'Timestamp', 'SimSlot', 'IsResolved', 'Disposition', 'Note']);
            $stmt = $pdo->prepare("SELECT * FROM call_logs WHERE tenant_id = ? ORDER BY call_timestamp DESC");
            $stmt->execute([$tenantId]);
            while ($r = $stmt->fetch()) {
                $safe = fn ($v) => function_exists('oasisCsvSafeCell') ? oasisCsvSafeCell($v) : (string) ($v ?? '');
                fputcsv($out, [
                    $r['id'], $safe($r['sync_hash']), $safe($r['client_phone']), $safe($r['contact_name']),
                    $safe($r['call_type']), $r['duration_seconds'], $r['call_timestamp'],
                    $safe($r['sim_slot_label']), $r['is_resolved'], $safe($r['disposition_tag']), $safe($r['note']),
                ]);
            }
            fclose($out);
            exit;
        }

        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'External API endpoint not found.']);
        exit;
    }

    // 4. Android Authenticated Endpoints (Bearer token from /api/v1/agent/pair)
    $authHeader = PortalEngine::extractAuthorizationHeader();
    $agent = $engine->authenticateBearer($authHeader);
    if (!$agent) {
        if (function_exists('oasisDebugLog')) {
            oasisDebugLog($engine->pdo, 'AUTH', 'api_auth', 'Unauthenticated Android API request (HTTP 401).', ['uri' => $uri]);
        }
        http_response_code(401);
        echo json_encode(['message' => 'Unauthenticated. Please re-pair your Android device.'], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($method === 'POST' && $uri === '/api/v1/calls/batch-sync') {
        [$status, $body] = $engine->apiBatchSync($agent, $payload);
        if ($status === 200 && function_exists('oasisBuildAgentConfigPayload')) {
            $body['agent_config'] = oasisBuildAgentConfigPayload($engine->pdo, $agent);
        }
        if (function_exists('oasisDebugLog')) {
            oasisDebugLog(
                $engine->pdo,
                $status >= 400 ? 'ERROR' : 'SYNC',
                'batch_sync',
                $status >= 400
                    ? ('Batch sync failed for ' . ($agent['name'] ?? 'Agent') . ' (HTTP ' . $status . ')')
                    : ('Synced ' . (int) ($body['synced'] ?? 0) . ' call(s) from ' . ($agent['name'] ?? 'Agent')),
                ['status' => $status, 'agent_id' => (int) $agent['id'], 'synced' => $body['synced'] ?? null, 'backup_type' => $payload['backup_type'] ?? null],
                (int) $agent['tenant_id']
            );
        }
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($method === 'POST' && $uri === '/api/v1/calls/upload-recording') {
        $syncHash = trim((string) ($_POST['sync_hash'] ?? $payload['sync_hash'] ?? ''));
        $fileName = trim((string) ($_POST['filename'] ?? $payload['filename'] ?? 'recording.m4a'));
        $binary = '';
        if (!empty($_FILES['audio']['tmp_name']) && is_uploaded_file($_FILES['audio']['tmp_name'])) {
            $binary = (string) file_get_contents($_FILES['audio']['tmp_name']);
            if (!empty($_FILES['audio']['name'])) {
                $fileName = (string) $_FILES['audio']['name'];
            }
        } elseif (!empty($payload['audio_base64'])) {
            $decoded = base64_decode((string) $payload['audio_base64'], true);
            $binary = is_string($decoded) ? $decoded : '';
        }
        [$status, $body] = $engine->apiUploadRecording($agent, $syncHash, $fileName, $binary);
        if (function_exists('oasisDebugLog')) {
            oasisDebugLog(
                $engine->pdo,
                $status >= 400 ? 'ERROR' : 'RECORDING',
                'recording_upload',
                $status >= 400
                    ? ('Recording upload failed (HTTP ' . $status . '): ' . ($body['message'] ?? 'Unknown'))
                    : ('Uploaded recording for call #' . ($body['call_id'] ?? '?') . ' (' . strlen($binary) . ' bytes)'),
                ['status' => $status, 'agent_id' => (int) $agent['id'], 'filename' => $fileName, 'bytes' => strlen($binary), 'sync_hash' => $syncHash],
                (int) $agent['tenant_id']
            );
        }
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($method === 'GET' && $uri === '/api/v1/agent/config') {
        $cfg = function_exists('oasisBuildAgentConfigPayload')
            ? oasisBuildAgentConfigPayload($engine->pdo, $agent)
            : ['targets' => [], 'redirect' => ['should_redirect_now' => false, 'rules' => []]];
        http_response_code(200);
        echo json_encode(array_merge(['status' => 'ok', 'agent_id' => (int) $agent['id']], $cfg), JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($method === 'GET' && $uri === '/api/v1/leads/assigned') {
        [$status, $body] = $engine->apiAssignedLeads($agent);
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
        exit;
    }

    http_response_code(404);
    echo json_encode(['message' => 'API endpoint not found.']);
    exit;
}
