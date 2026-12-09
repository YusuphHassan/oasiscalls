<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

/**
 * Super Admin Debug Mode, Error Capture & System Health Diagnostics.
 * Strictly restricted to Super Admin views and never records secrets, passwords, or raw tokens.
 */

function oasisDebugModeCache(?bool $override = null): ?bool
{
    static $cached = null;
    if ($override !== null) {
        $cached = $override;
    }
    return $cached;
}

function oasisIsDebugModeEnabled(PDO $pdo): bool
{
    $cached = oasisDebugModeCache();
    if ($cached !== null) {
        return $cached;
    }
    try {
        $stmt = $pdo->prepare("SELECT value FROM system_settings WHERE key = 'debug_mode' LIMIT 1");
        $stmt->execute();
        $val = (string) ($stmt->fetchColumn() ?: '0');
        $enabled = ($val === '1' || strtolower($val) === 'true');
        oasisDebugModeCache($enabled);
        return $enabled;
    } catch (\Throwable $e) {
        return false;
    }
}

function oasisSetDebugMode(PDO $pdo, bool $enabled, ?int $userId = null): void
{
    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare("
        INSERT INTO system_settings (key, value, updated_at)
        VALUES ('debug_mode', ?, ?)
        ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at
    ")->execute([$enabled ? '1' : '0', $now]);
    oasisDebugModeCache($enabled);
    oasisDebugLog(
        $pdo,
        'INFO',
        'system',
        $enabled ? 'Super Admin enabled Verbose Debug Mode.' : 'Super Admin disabled Verbose Debug Mode.',
        ['debug_mode' => $enabled],
        null,
        $userId,
        true
    );
}

function oasisSanitizeDebugContext(array $ctx, int $depth = 0): array
{
    if ($depth > 4) {
        return ['_truncated' => true];
    }
    $redactedKeys = ['password', 'pass', 'secret', 'token', 'authorization', 'api_key', 'apikey', 'cookie', 'validator', 'audio_base64', 'binary', 'csrf'];
    $clean = [];
    $count = 0;
    foreach ($ctx as $k => $v) {
        if (++$count > 40) {
            $clean['_more'] = 'truncated';
            break;
        }
        $keyStr = strtolower((string) $k);
        $isSensitive = false;
        foreach ($redactedKeys as $bad) {
            if (str_contains($keyStr, $bad)) {
                $isSensitive = true;
                break;
            }
        }
        if ($isSensitive) {
            $clean[$k] = '[REDACTED]';
        } elseif (is_array($v)) {
            $clean[$k] = oasisSanitizeDebugContext($v, $depth + 1);
        } elseif (is_string($v)) {
            $clean[$k] = strlen($v) > 500 ? (substr($v, 0, 500) . '…[truncated]') : $v;
        } elseif (is_scalar($v) || $v === null) {
            $clean[$k] = $v;
        } else {
            $clean[$k] = '[' . gettype($v) . ']';
        }
    }
    return $clean;
}

function oasisDebugLog(
    PDO $pdo,
    string $level,
    string $category,
    string $message,
    array $context = [],
    ?int $tenantId = null,
    ?int $userId = null,
    bool $force = false
): void {
    $lvl = strtoupper(trim($level));
    $alwaysLog = in_array($lvl, ['ERROR', 'WARN', 'CRITICAL'], true);
    if (!$alwaysLog && !$force && !oasisIsDebugModeEnabled($pdo)) {
        return;
    }

    try {
        $uri = substr((string) ($_SERVER['REQUEST_URI'] ?? ''), 0, 255);
        $method = substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'CLI'), 0, 16);
        $ip = function_exists('oasisClientIp') ? oasisClientIp() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $cleanCtx = !empty($context) ? json_encode(oasisSanitizeDebugContext($context), JSON_UNESCAPED_SLASHES) : null;
        $msg = substr(trim($message), 0, 1000);
        $cat = substr(strtolower(trim($category ?: 'system')), 0, 48);

        $pdo->prepare("
            INSERT INTO system_debug_logs (
                level, category, message, context_json, request_uri, request_method,
                tenant_id, user_id, ip_address, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $lvl,
            $cat,
            $msg,
            $cleanCtx,
            $uri !== '' ? $uri : null,
            $method !== '' ? $method : null,
            $tenantId,
            $userId,
            $ip !== '' ? $ip : null,
            gmdate('Y-m-d H:i:s'),
        ]);

        // Periodically trim logs to latest 2,000 rows so SQLite stays fast
        if (random_int(1, 25) === 1) {
            $pdo->exec("
                DELETE FROM system_debug_logs
                WHERE id NOT IN (SELECT id FROM system_debug_logs ORDER BY id DESC LIMIT 2000)
            ");
        }
    } catch (\Throwable $ignored) {
        // Never allow diagnostic logging to break application flow
    }
}

function oasisRegisterDebugHandlers(PDO $pdo): void
{
    static $registered = false;
    if ($registered) {
        return;
    }
    $registered = true;

    set_error_handler(function (int $severity, string $message, string $file, int $line) use ($pdo): bool {
        if (!(error_reporting() & $severity)) {
            return false; // Respect @-suppressed expressions
        }
        $level = in_array($severity, [E_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true) ? 'ERROR' : 'WARN';
        oasisDebugLog($pdo, $level, 'php_error', $message, [
            'severity' => $severity,
            'file' => basename($file),
            'line' => $line,
        ]);
        return false;
    });

    set_exception_handler(function (\Throwable $e) use ($pdo): void {
        oasisDebugLog($pdo, 'ERROR', 'exception', get_class($e) . ': ' . $e->getMessage(), [
            'file' => basename($e->getFile()),
            'line' => $e->getLine(),
            'trace_top' => array_slice(explode("\n", $e->getTraceAsString()), 0, 5),
        ], null, null, true);

        if (!headers_sent()) {
            http_response_code(500);
            $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
            if (str_starts_with($uri, '/api/')) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['status' => 'error', 'message' => 'Internal server error. Details logged for Super Admin.']);
            } else {
                header('Content-Type: text/html; charset=utf-8');
                echo '<!DOCTYPE html><html><body style="font-family:sans-serif;padding:40px;color:#1f2937"><h2>Something went wrong</h2><p>This error has been logged in Super Admin Debug &amp; Health Monitor.</p><p><a href="/">Return to portal</a></p></body></html>';
            }
        }
        exit(1);
    });

    register_shutdown_function(function () use ($pdo): void {
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            oasisDebugLog($pdo, 'ERROR', 'php_fatal', (string) ($err['message'] ?? 'Fatal shutdown error'), [
                'type' => $err['type'],
                'file' => basename((string) ($err['file'] ?? '')),
                'line' => (int) ($err['line'] ?? 0),
            ], null, null, true);
        }
    });
}

function oasisParseIniBytes(string $val): int
{
    $val = trim($val);
    if ($val === '' || $val === '-1') {
        return -1;
    }
    $unit = strtolower(substr($val, -1));
    $num = (int) $val;
    return match ($unit) {
        'g' => $num * 1024 * 1024 * 1024,
        'm' => $num * 1024 * 1024,
        'k' => $num * 1024,
        default => $num,
    };
}

function oasisCollectSystemHealth(PortalEngine $engine): array
{
    $pdo = $engine->pdo;
    $dbPath = $engine->dbPath;
    $dbDir = dirname($dbPath);
    $sessionsDir = $dbDir . DIRECTORY_SEPARATOR . 'sessions';
    $recordingsDir = $dbDir . DIRECTORY_SEPARATOR . 'recordings';

    // 1. SQLite Health
    $dbExists = is_file($dbPath);
    $dbWritable = is_writable($dbPath) || is_writable($dbDir);
    $dbSizeBytes = $dbExists ? (int) (@filesize($dbPath) ?: 0) : 0;
    $sqliteVersion = (string) ($pdo->query("SELECT sqlite_version()")->fetchColumn() ?: 'unknown');
    $quickCheck = (string) ($pdo->query("PRAGMA quick_check")->fetchColumn() ?: 'unknown');
    $journalMode = (string) ($pdo->query("PRAGMA journal_mode")->fetchColumn() ?: 'unknown');

    // Table row counts
    $expectedTables = [
        'tenants', 'portal_users', 'agents', 'call_logs', 'call_backups',
        'call_redirect_rules', 'leads', 'webhook_endpoints', 'integration_api_keys',
        'portal_remember_tokens', 'security_rate_limits', 'system_settings', 'system_debug_logs',
    ];
    $tableCounts = [];
    $missingTables = [];
    foreach ($expectedTables as $tbl) {
        try {
            $tableCounts[$tbl] = (int) $pdo->query("SELECT COUNT(*) FROM {$tbl}")->fetchColumn();
        } catch (\Throwable $e) {
            $tableCounts[$tbl] = -1;
            $missingTables[] = $tbl;
        }
    }

    // 2. Sessions & Remember Me Health
    $sessionsWritable = is_dir($sessionsDir) && is_writable($sessionsDir);
    $sessionFilesCount = 0;
    if (is_dir($sessionsDir)) {
        $sessGlob = @glob($sessionsDir . DIRECTORY_SEPARATOR . 'sess_*');
        $sessionFilesCount = is_array($sessGlob) ? count($sessGlob) : 0;
    }
    $gcMaxLifetime = (int) ini_get('session.gc_maxlifetime');
    $activeRememberTokens = (int) ($pdo->query("SELECT COUNT(*) FROM portal_remember_tokens WHERE expires_at >= " . time())->fetchColumn() ?: 0);

    // 3. Recordings Storage Health
    $recordingsWritable = is_dir($recordingsDir) ? is_writable($recordingsDir) : is_writable($dbDir);
    $recordingFilesCount = 0;
    $recordingBytesTotal = 0;
    if (is_dir($recordingsDir)) {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($recordingsDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $fileInfo) {
            if ($fileInfo->isFile()) {
                $recordingFilesCount++;
                $recordingBytesTotal += $fileInfo->getSize();
            }
        }
    }
    $dbCallsWithRecordings = (int) ($pdo->query("SELECT COUNT(*) FROM call_logs WHERE cloud_recording_url IS NOT NULL AND cloud_recording_url != ''")->fetchColumn() ?: 0);
    $recentRecordings7d = (int) ($pdo->query("SELECT COUNT(*) FROM call_logs WHERE cloud_recording_url IS NOT NULL AND cloud_recording_url != '' AND created_at >= datetime('now', '-7 days')")->fetchColumn() ?: 0);

    // 4. Disk Space
    $diskFree = @disk_free_space($dbDir);
    $diskTotal = @disk_total_space($dbDir);

    // 5. PHP Extensions & Upload Limits
    $requiredExt = ['pdo_sqlite', 'json', 'mbstring', 'openssl', 'curl'];
    $extStatus = [];
    $missingExt = [];
    foreach ($requiredExt as $ext) {
        $loaded = extension_loaded($ext);
        $extStatus[$ext] = $loaded;
        if (!$loaded) {
            $missingExt[] = $ext;
        }
    }
    $uploadMax = (string) ini_get('upload_max_filesize');
    $postMax = (string) ini_get('post_max_size');
    $uploadMaxBytes = oasisParseIniBytes($uploadMax);
    $postMaxBytes = oasisParseIniBytes($postMax);
    $recordingUploadReady = ($uploadMaxBytes < 0 || $uploadMaxBytes >= 10 * 1024 * 1024) && ($postMaxBytes < 0 || $postMaxBytes >= 10 * 1024 * 1024);

    // 6. Deployed Code Timestamps & Feature Flags (helps confirm Railway deployed latest GitHub commit!)
    $bootstrapFiles = [
        'standalone.php', 'portal_auth.php', 'standalone_http.php',
        'external_api.php', 'super_admin.php', 'analytics_reports.php',
        'report_export.php', 'debug_monitor.php',
    ];
    $deployedFiles = [];
    foreach ($bootstrapFiles as $bf) {
        $fp = __DIR__ . DIRECTORY_SEPARATOR . $bf;
        $deployedFiles[$bf] = is_file($fp) ? gmdate('Y-m-d H:i:s', (int) filemtime($fp)) . ' UTC' : 'MISSING';
    }
    $featureChecks = [
        'Remember Me Tokens' => function_exists('oasisIssueRememberToken'),
        'Call Recording Upload' => method_exists($engine, 'apiUploadRecording'),
        'Analytics & 2AM Backup' => function_exists('renderOasisAnalyticsSection'),
        'Targets & Auto-Redirect' => function_exists('handleOasisTargetsAndRedirectActions'),
        'Rate Limiting & SSRF Guard' => function_exists('oasisCheckRateLimit'),
        'Debug & Health Monitor' => function_exists('oasisCollectSystemHealth'),
    ];

    // 7. Operational Diagnostics (Stale phones, Failing webhooks, Errors 24h, Rate limits)
    $errors24h = (int) ($pdo->query("SELECT COUNT(*) FROM system_debug_logs WHERE level IN ('ERROR','CRITICAL') AND created_at >= datetime('now', '-24 hours')")->fetchColumn() ?: 0);
    $warns24h = (int) ($pdo->query("SELECT COUNT(*) FROM system_debug_logs WHERE level = 'WARN' AND created_at >= datetime('now', '-24 hours')")->fetchColumn() ?: 0);
    $rateLimitHits15m = (int) ($pdo->query("SELECT COUNT(*) FROM security_rate_limits WHERE hit_at >= " . (time() - 900))->fetchColumn() ?: 0);

    $agentStats = $pdo->query("
        SELECT a.id, a.name, a.tenant_id, t.name AS tenant_name, a.device_model, a.last_sync_at, a.last_nightly_backup_at,
               (SELECT COUNT(*) FROM call_logs c WHERE c.agent_id = a.id) AS total_calls,
               (SELECT COUNT(*) FROM call_logs c WHERE c.agent_id = a.id AND c.cloud_recording_url IS NOT NULL AND c.cloud_recording_url != '') AS total_recordings
        FROM agents a
        JOIN tenants t ON t.id = a.tenant_id
        WHERE a.device_model IS NOT NULL AND a.device_model != ''
        ORDER BY COALESCE(a.last_sync_at, '1970-01-01') ASC
    ")->fetchAll();

    $staleAgents = [];
    $activeAgents24h = 0;
    $cutoff24h = time() - 86400;
    foreach ($agentStats as $ag) {
        $ts = !empty($ag['last_sync_at']) ? strtotime((string) $ag['last_sync_at'] . ' UTC') : 0;
        if ($ts && $ts >= $cutoff24h) {
            $activeAgents24h++;
        } else {
            $staleAgents[] = $ag;
        }
    }

    $failingWebhooks = $pdo->query("
        SELECT w.id, w.name, w.target_url, w.last_status_code, w.last_triggered_at, w.last_response_snippet, t.name AS tenant_name
        FROM webhook_endpoints w
        JOIN tenants t ON t.id = w.tenant_id
        WHERE w.is_active = 1 AND w.last_status_code IS NOT NULL AND w.last_status_code >= 400
        ORDER BY w.last_triggered_at DESC
        LIMIT 15
    ")->fetchAll();

    // 8. Overall Health Verdict
    $issues = [];
    $overall = 'HEALTHY';
    if (!$dbWritable || strtolower($quickCheck) !== 'ok' || !empty($missingTables)) {
        $overall = 'CRITICAL';
        $issues[] = 'Database integrity or write check failed.';
    }
    if (!empty($missingExt)) {
        $overall = 'CRITICAL';
        $issues[] = 'Missing required PHP extension(s): ' . implode(', ', $missingExt);
    }
    if (!$recordingsWritable) {
        $overall = 'CRITICAL';
        $issues[] = 'Recordings storage directory is not writable.';
    }
    if ($overall === 'HEALTHY') {
        if ($errors24h > 0) {
            $overall = 'WARNING';
            $issues[] = "{$errors24h} error(s) recorded in the last 24 hours.";
        }
        if (!$sessionsWritable) {
            $overall = 'WARNING';
            $issues[] = 'Persistent sessions folder is not writable (falling back to default PHP session path).';
        }
        if (!$recordingUploadReady) {
            $overall = 'WARNING';
            $issues[] = "PHP upload limit ({$uploadMax} / {$postMax}) is under 10M — larger call recordings may fail.";
        }
        if (count($failingWebhooks) > 0) {
            $overall = 'WARNING';
            $issues[] = count($failingWebhooks) . ' webhook endpoint(s) recently returned HTTP 4xx/5xx.';
        }
    }

    return [
        'overall_status' => $overall,
        'issues' => $issues,
        'debug_mode' => oasisIsDebugModeEnabled($pdo),
        'server' => [
            'php_version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'os' => PHP_OS_FAMILY,
            'timezone' => date_default_timezone_get(),
            'server_time_local' => date('Y-m-d H:i:s'),
            'server_time_utc' => gmdate('Y-m-d H:i:s') . ' UTC',
            'memory_usage_mb' => round(memory_get_usage(true) / 1048576, 2),
            'memory_limit' => (string) ini_get('memory_limit'),
            'upload_max_filesize' => $uploadMax,
            'post_max_size' => $postMax,
            'max_execution_time' => (string) ini_get('max_execution_time'),
            'https_detected' => function_exists('oasisIsHttpsRequest') ? oasisIsHttpsRequest() : false,
            'admin_password_env_set' => trim((string) (getenv('OASIS_ADMIN_PASSWORD') ?: '')) !== '',
            'recording_upload_ready' => $recordingUploadReady,
        ],
        'database' => [
            'path' => $dbPath,
            'exists' => $dbExists,
            'writable' => $dbWritable,
            'size_mb' => round($dbSizeBytes / 1048576, 2),
            'sqlite_version' => $sqliteVersion,
            'quick_check' => $quickCheck,
            'journal_mode' => $journalMode,
            'table_counts' => $tableCounts,
            'missing_tables' => $missingTables,
        ],
        'storage' => [
            'sessions_dir' => $sessionsDir,
            'sessions_writable' => $sessionsWritable,
            'session_files' => $sessionFilesCount,
            'session_gc_days' => round($gcMaxLifetime / 86400, 1),
            'active_remember_tokens' => $activeRememberTokens,
            'recordings_dir' => $recordingsDir,
            'recordings_writable' => $recordingsWritable,
            'recording_files' => $recordingFilesCount,
            'recording_mb' => round($recordingBytesTotal / 1048576, 2),
            'db_calls_with_recordings' => $dbCallsWithRecordings,
            'recent_recordings_7d' => $recentRecordings7d,
            'disk_free_gb' => is_numeric($diskFree) ? round(((float) $diskFree) / 1073741824, 2) : null,
            'disk_total_gb' => is_numeric($diskTotal) ? round(((float) $diskTotal) / 1073741824, 2) : null,
        ],
        'extensions' => $extStatus,
        'features' => $featureChecks,
        'deployed_files' => $deployedFiles,
        'operations' => [
            'errors_24h' => $errors24h,
            'warns_24h' => $warns24h,
            'rate_limit_hits_15m' => $rateLimitHits15m,
            'paired_phones_total' => count($agentStats),
            'active_phones_24h' => $activeAgents24h,
            'stale_phones' => array_slice($staleAgents, 0, 15),
            'failing_webhooks' => $failingWebhooks,
        ],
    ];
}

function oasisRunHealthSelfTest(PortalEngine $engine, ?int $userId = null): array
{
    $pdo = $engine->pdo;
    $dbDir = dirname($engine->dbPath);
    $checks = [];

    // 1. SQLite Quick Check
    $qc = (string) ($pdo->query("PRAGMA quick_check")->fetchColumn() ?: 'error');
    $checks[] = [
        'name' => 'SQLite Integrity (PRAGMA quick_check)',
        'status' => strtolower($qc) === 'ok' ? 'PASS' : 'FAIL',
        'detail' => $qc,
    ];

    // 2. Database Write/Read Probe
    try {
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('last_self_test', ?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at")
            ->execute([$now, $now]);
        $readBack = (string) $pdo->query("SELECT value FROM system_settings WHERE key = 'last_self_test'")->fetchColumn();
        $checks[] = [
            'name' => 'SQLite Read/Write Persistence',
            'status' => $readBack === $now ? 'PASS' : 'FAIL',
            'detail' => $readBack === $now ? "Write/read verified at {$now} UTC" : 'Read-back mismatch',
        ];
    } catch (\Throwable $e) {
        $checks[] = ['name' => 'SQLite Read/Write Persistence', 'status' => 'FAIL', 'detail' => $e->getMessage()];
    }

    // 3. Persistent Sessions Directory Write Probe
    $sessDir = $dbDir . DIRECTORY_SEPARATOR . 'sessions';
    if (!is_dir($sessDir)) {
        @mkdir($sessDir, 0700, true);
    }
    $sessProbe = $sessDir . DIRECTORY_SEPARATOR . '.health_probe_' . bin2hex(random_bytes(4));
    $sessOk = is_dir($sessDir) && @file_put_contents($sessProbe, 'ok') !== false;
    if ($sessOk) {
        @unlink($sessProbe);
    }
    $checks[] = [
        'name' => 'Persistent Sessions Directory',
        'status' => $sessOk ? 'PASS' : 'WARN',
        'detail' => $sessOk ? 'Writable (' . basename($sessDir) . ')' : 'Not writable; using PHP default temp dir',
    ];

    // 4. Call Recordings Storage Write Probe
    $recDir = $dbDir . DIRECTORY_SEPARATOR . 'recordings';
    if (!is_dir($recDir)) {
        @mkdir($recDir, 0775, true);
    }
    $recProbe = $recDir . DIRECTORY_SEPARATOR . '.health_probe_' . bin2hex(random_bytes(4));
    $recOk = is_dir($recDir) && @file_put_contents($recProbe, 'ok') !== false;
    if ($recOk) {
        @unlink($recProbe);
    }
    $checks[] = [
        'name' => 'Call Recordings Audio Storage',
        'status' => $recOk ? 'PASS' : 'FAIL',
        'detail' => $recOk ? 'Writable (' . $recDir . ')' : 'Cannot write audio files to recordings directory',
    ];

    // 5. Upload Size Check for Call Recordings
    $up = (string) ini_get('upload_max_filesize');
    $post = (string) ini_get('post_max_size');
    $upBytes = oasisParseIniBytes($up);
    $postBytes = oasisParseIniBytes($post);
    $sizeOk = ($upBytes < 0 || $upBytes >= 10 * 1024 * 1024) && ($postBytes < 0 || $postBytes >= 10 * 1024 * 1024);
    $checks[] = [
        'name' => 'PHP Audio Upload Limits',
        'status' => $sizeOk ? 'PASS' : 'WARN',
        'detail' => "upload_max_filesize={$up}, post_max_size={$post}" . ($sizeOk ? '' : ' (recommend >= 25M for long call recordings)'),
    ];

    // 6. Required Extensions
    $missing = [];
    foreach (['pdo_sqlite', 'json', 'mbstring', 'openssl', 'curl'] as $ext) {
        if (!extension_loaded($ext)) {
            $missing[] = $ext;
        }
    }
    $checks[] = [
        'name' => 'Core PHP Extensions',
        'status' => empty($missing) ? 'PASS' : 'FAIL',
        'detail' => empty($missing) ? 'pdo_sqlite, json, mbstring, openssl, curl loaded' : 'Missing: ' . implode(', ', $missing),
    ];

    $hasFail = false;
    foreach ($checks as $c) {
        if ($c['status'] === 'FAIL') {
            $hasFail = true;
        }
    }

    oasisDebugLog(
        $pdo,
        $hasFail ? 'ERROR' : 'INFO',
        'self_test',
        'Super Admin executed System Health Self-Test (' . ($hasFail ? 'FAILURES FOUND' : 'ALL CORE CHECKS PASSED') . ').',
        ['checks' => $checks],
        null,
        $userId,
        true
    );

    return $checks;
}

function renderOasisSuperAdminDebugSection(PortalEngine $engine, array $currentUser, string $csrfToken): void
{
    $pdo = $engine->pdo;
    $health = oasisCollectSystemHealth($engine);
    $debugOn = (bool) $health['debug_mode'];
    $selfTestResult = $_SESSION['superadmin_self_test'] ?? null;
    unset($_SESSION['superadmin_self_test']);

    $filterLevel = strtoupper(trim((string) ($_GET['dbg_level'] ?? 'ALL')));
    $allowedLevels = ['ALL', 'ERROR', 'WARN', 'RECORDING', 'SYNC', 'API', 'AUTH', 'INFO'];
    if (!in_array($filterLevel, $allowedLevels, true)) {
        $filterLevel = 'ALL';
    }
    $filterSearch = trim((string) ($_GET['dbg_q'] ?? ''));

    $sql = "SELECT * FROM system_debug_logs WHERE 1=1";
    $params = [];
    if ($filterLevel !== 'ALL') {
        $sql .= " AND level = ?";
        $params[] = $filterLevel;
    }
    if ($filterSearch !== '') {
        $sql .= " AND (message LIKE ? OR category LIKE ? OR request_uri LIKE ? OR context_json LIKE ?)";
        $like = '%' . $filterSearch . '%';
        array_push($params, $like, $like, $like, $like);
    }
    $sql .= " ORDER BY id DESC LIMIT 120";
    $logStmt = $pdo->prepare($sql);
    $logStmt->execute($params);
    $logs = $logStmt->fetchAll();

    $overallBadge = match ($health['overall_status']) {
        'HEALTHY' => 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-500/30',
        'WARNING' => 'bg-amber-50 dark:bg-amber-500/15 text-amber-700 dark:text-amber-300 border-amber-200 dark:border-amber-500/30',
        default => 'bg-rose-50 dark:bg-rose-500/15 text-rose-700 dark:text-rose-300 border-rose-200 dark:border-rose-500/30',
    };
    ?>
    <div class="space-y-6">

        <!-- Top Control Banner: System Verdict + Debug Mode Toggle + Quick Tools -->
        <div class="bg-white dark:bg-[#1B1F27] rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-5 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
            <div class="space-y-1.5">
                <div class="flex flex-wrap items-center gap-2.5">
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold border <?= $overallBadge ?>">
                        <span class="w-2 h-2 rounded-full <?= $health['overall_status'] === 'HEALTHY' ? 'bg-emerald-500' : ($health['overall_status'] === 'WARNING' ? 'bg-amber-500' : 'bg-rose-500') ?>"></span>
                        System <?= htmlspecialchars($health['overall_status']) ?>
                    </span>
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold border <?= $debugOn ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300 border-amber-400/40' : 'bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700' ?>">
                        Verbose Debug Mode: <?= $debugOn ? 'ON' : 'OFF' ?>
                    </span>
                </div>
                <p class="text-xs text-[#5F6368] dark:text-slate-400">
                    Critical PHP errors, recording upload failures, and auth lockouts are always captured. Turn <strong>Verbose Debug Mode ON</strong> to also trace every Android sync, pairing, and recording upload request live.
                </p>
                <?php if (!empty($health['issues'])): ?>
                    <ul class="mt-2 space-y-1 text-xs text-amber-700 dark:text-amber-300 font-medium">
                        <?php foreach ($health['issues'] as $iss): ?>
                            <li>• <?= htmlspecialchars($iss) ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>

            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <form method="POST" action="/superadmin/debug/toggle-mode">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <button type="submit" class="px-3.5 py-2 rounded-lg text-xs font-semibold transition <?= $debugOn ? 'bg-amber-500 hover:bg-amber-600 text-white' : 'bg-[#1A73E8] hover:bg-blue-700 text-white' ?>">
                        <?= $debugOn ? 'Turn Debug Mode OFF' : 'Enable Debug Mode' ?>
                    </button>
                </form>

                <form method="POST" action="/superadmin/debug/self-test">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <button type="submit" class="px-3.5 py-2 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] hover:bg-[#F1F3F4] dark:hover:bg-white/5 text-xs font-semibold text-[#202124] dark:text-slate-200 transition">
                        Run Self-Test
                    </button>
                </form>

                <a href="/superadmin/debug/export" class="px-3.5 py-2 rounded-lg border border-[#DADCE0] dark:border-[#2D333E] hover:bg-[#F1F3F4] dark:hover:bg-white/5 text-xs font-semibold text-[#202124] dark:text-slate-200 transition">
                    Export JSON
                </a>
            </div>
        </div>

        <?php if (is_array($selfTestResult) && !empty($selfTestResult)): ?>
            <div class="bg-white dark:bg-[#1B1F27] rounded-xl border border-[#1A73E8]/40 p-5">
                <h3 class="text-sm font-semibold text-[#202124] dark:text-white mb-3">Latest System Self-Test Results</h3>
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                    <?php foreach ($selfTestResult as $chk): ?>
                        <?php
                        $cCls = match ($chk['status']) {
                            'PASS' => 'bg-emerald-50 dark:bg-emerald-500/10 border-emerald-200 dark:border-emerald-500/30 text-emerald-700 dark:text-emerald-300',
                            'WARN' => 'bg-amber-50 dark:bg-amber-500/10 border-amber-200 dark:border-amber-500/30 text-amber-700 dark:text-amber-300',
                            default => 'bg-rose-50 dark:bg-rose-500/10 border-rose-200 dark:border-rose-500/30 text-rose-700 dark:text-rose-300',
                        };
                        ?>
                        <div class="rounded-lg border p-3 <?= $cCls ?>">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-xs font-semibold"><?= htmlspecialchars($chk['name']) ?></span>
                                <span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-white/70 dark:bg-black/20"><?= htmlspecialchars($chk['status']) ?></span>
                            </div>
                            <p class="text-[11px] mt-1 opacity-90 break-words"><?= htmlspecialchars($chk['detail']) ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- Top KPI Summary Row -->
        <div class="grid grid-cols-2 lg:grid-cols-5 gap-4">
            <div class="bg-white dark:bg-[#1B1F27] rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-4">
                <p class="text-[11px] font-medium text-[#5F6368] dark:text-slate-400">Errors (24h)</p>
                <p class="text-2xl font-bold mt-1 <?= $health['operations']['errors_24h'] > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-600 dark:text-emerald-400' ?>">
                    <?= (int) $health['operations']['errors_24h'] ?>
                </p>
                <p class="text-[11px] text-[#5F6368] dark:text-slate-400 mt-0.5"><?= (int) $health['operations']['warns_24h'] ?> warning(s)</p>
            </div>

            <div class="bg-white dark:bg-[#1B1F27] rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-4">
                <p class="text-[11px] font-medium text-[#5F6368] dark:text-slate-400">SQLite Database</p>
                <p class="text-2xl font-bold mt-1 text-[#202124] dark:text-white"><?= number_format((float) $health['database']['size_mb'], 2) ?> MB</p>
                <p class="text-[11px] mt-0.5 <?= strtolower($health['database']['quick_check']) === 'ok' ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600' ?>">
                    Check: <?= htmlspecialchars($health['database']['quick_check']) ?> · v<?= htmlspecialchars($health['database']['sqlite_version']) ?>
                </p>
            </div>

            <div class="bg-white dark:bg-[#1B1F27] rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-4">
                <p class="text-[11px] font-medium text-[#5F6368] dark:text-slate-400">Call Recordings Stored</p>
                <p class="text-2xl font-bold mt-1 text-[#202124] dark:text-white"><?= (int) $health['storage']['recording_files'] ?></p>
                <p class="text-[11px] text-[#5F6368] dark:text-slate-400 mt-0.5">
                    <?= number_format((float) $health['storage']['recording_mb'], 2) ?> MB · <?= (int) $health['storage']['recent_recordings_7d'] ?> in 7d
                </p>
            </div>

            <div class="bg-white dark:bg-[#1B1F27] rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-4">
                <p class="text-[11px] font-medium text-[#5F6368] dark:text-slate-400">Phones Syncing (24h)</p>
                <p class="text-2xl font-bold mt-1 text-[#202124] dark:text-white">
                    <?= (int) $health['operations']['active_phones_24h'] ?> / <?= (int) $health['operations']['paired_phones_total'] ?>
                </p>
                <p class="text-[11px] text-[#5F6368] dark:text-slate-400 mt-0.5"><?= count($health['operations']['stale_phones']) ?> stale (&gt;24h)</p>
            </div>

            <div class="bg-white dark:bg-[#1B1F27] rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-4">
                <p class="text-[11px] font-medium text-[#5F6368] dark:text-slate-400">Active Sessions</p>
                <p class="text-2xl font-bold mt-1 text-[#202124] dark:text-white"><?= (int) $health['storage']['active_remember_tokens'] ?></p>
                <p class="text-[11px] text-[#5F6368] dark:text-slate-400 mt-0.5">
                    Remember tokens · GC <?= htmlspecialchars((string) $health['storage']['session_gc_days']) ?>d
                </p>
            </div>
        </div>

        <!-- Two-Column System Internals & Deployed Features -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <!-- Runtime, Storage & Limits -->
            <div class="bg-white dark:bg-[#1B1F27] rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-5">
                <h3 class="text-sm font-semibold text-[#202124] dark:text-white mb-3">Server Runtime &amp; Storage</h3>
                <dl class="divide-y divide-[#E8EAED] dark:divide-[#2D333E] text-xs">
                    <div class="py-2 flex justify-between gap-4">
                        <dt class="text-[#5F6368] dark:text-slate-400">PHP / OS / SAPI</dt>
                        <dd class="font-mono font-medium text-right">PHP <?= htmlspecialchars($health['server']['php_version']) ?> · <?= htmlspecialchars($health['server']['os']) ?> (<?= htmlspecialchars($health['server']['sapi']) ?>)</dd>
                    </div>
                    <div class="py-2 flex justify-between gap-4">
                        <dt class="text-[#5F6368] dark:text-slate-400">Server Clock</dt>
                        <dd class="font-mono text-right"><?= htmlspecialchars($health['server']['server_time_local']) ?> (<?= htmlspecialchars($health['server']['timezone']) ?>)</dd>
                    </div>
                    <div class="py-2 flex justify-between gap-4">
                        <dt class="text-[#5F6368] dark:text-slate-400">Memory / Upload Limits</dt>
                        <dd class="font-mono text-right"><?= $health['server']['memory_usage_mb'] ?>M / <?= htmlspecialchars($health['server']['memory_limit']) ?> · Upload <?= htmlspecialchars($health['server']['upload_max_filesize']) ?> / Post <?= htmlspecialchars($health['server']['post_max_size']) ?></dd>
                    </div>
                    <div class="py-2 flex justify-between gap-4">
                        <dt class="text-[#5F6368] dark:text-slate-400">HTTPS / Admin Env Password</dt>
                        <dd class="font-medium text-right">
                            <span class="<?= $health['server']['https_detected'] ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600' ?>"><?= $health['server']['https_detected'] ? 'HTTPS OK' : 'HTTP (Local/Proxy)' ?></span>
                            · Env Secret: <?= $health['server']['admin_password_env_set'] ? '<span class="text-emerald-600">Set</span>' : '<span class="text-slate-500">Not set</span>' ?>
                        </dd>
                    </div>
                    <div class="py-2 flex justify-between gap-4">
                        <dt class="text-[#5F6368] dark:text-slate-400">Volume Free Space</dt>
                        <dd class="font-mono text-right">
                            <?= $health['storage']['disk_free_gb'] !== null ? ($health['storage']['disk_free_gb'] . ' GB free / ' . $health['storage']['disk_total_gb'] . ' GB') : 'Unavailable' ?>
                        </dd>
                    </div>
                    <div class="py-2 flex justify-between gap-4">
                        <dt class="text-[#5F6368] dark:text-slate-400">Sessions / Recordings Writable</dt>
                        <dd class="font-medium text-right">
                            Sessions: <span class="<?= $health['storage']['sessions_writable'] ? 'text-emerald-600' : 'text-amber-600' ?>"><?= $health['storage']['sessions_writable'] ? 'Writable' : 'Fallback' ?></span>
                            · Recordings: <span class="<?= $health['storage']['recordings_writable'] ? 'text-emerald-600' : 'text-rose-600' ?>"><?= $health['storage']['recordings_writable'] ? 'Writable' : 'Read-only' ?></span>
                        </dd>
                    </div>
                    <div class="py-2 flex justify-between gap-4">
                        <dt class="text-[#5F6368] dark:text-slate-400">Rate Limit Hits (15m)</dt>
                        <dd class="flex items-center gap-2">
                            <span class="font-mono font-semibold"><?= (int) $health['operations']['rate_limit_hits_15m'] ?></span>
                            <?php if ($health['operations']['rate_limit_hits_15m'] > 0): ?>
                                <form method="POST" action="/superadmin/debug/clear-rate-limits" class="inline">
                                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                    <button type="submit" class="px-2 py-0.5 rounded bg-amber-100 dark:bg-amber-500/20 text-amber-700 dark:text-amber-300 text-[11px] font-semibold hover:bg-amber-200 transition">Reset</button>
                                </form>
                            <?php endif; ?>
                        </dd>
                    </div>
                </dl>
            </div>

            <!-- Deployed Code & Feature Verification -->
            <div class="bg-white dark:bg-[#1B1F27] rounded-xl border border-[#E8EAED] dark:border-[#2D333E] p-5 space-y-4">
                <div>
                    <h3 class="text-sm font-semibold text-[#202124] dark:text-white mb-2.5">Live Deployed Capabilities</h3>
                    <div class="flex flex-wrap gap-2">
                        <?php foreach ($health['features'] as $fName => $fOk): ?>
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold <?= $fOk ? 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300' : 'bg-rose-50 dark:bg-rose-500/15 text-rose-700 dark:text-rose-300' ?>">
                                <?= $fOk ? '✓' : '✕' ?> <?= htmlspecialchars($fName) ?>
                            </span>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div>
                    <h4 class="text-xs font-semibold text-[#5F6368] dark:text-slate-400 uppercase tracking-wider mb-2">Deployed File Timestamps (Verify Railway Sync)</h4>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-1.5 text-[11px] font-mono">
                        <?php foreach ($health['deployed_files'] as $fname => $mtime): ?>
                            <div class="flex items-center justify-between gap-2 px-2.5 py-1.5 rounded bg-[#F8F9FA] dark:bg-[#13161B] border border-[#E8EAED] dark:border-[#2D333E]">
                                <span class="text-[#202124] dark:text-slate-200 truncate"><?= htmlspecialchars($fname) ?></span>
                                <span class="text-[#5F6368] dark:text-slate-400 shrink-0"><?= htmlspecialchars($mtime) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div>
                    <h4 class="text-xs font-semibold text-[#5F6368] dark:text-slate-400 uppercase tracking-wider mb-2">Database Table Row Counts</h4>
                    <div class="flex flex-wrap gap-1.5 text-[11px] font-mono">
                        <?php foreach ($health['database']['table_counts'] as $tbl => $cnt): ?>
                            <span class="px-2 py-0.5 rounded border <?= $cnt >= 0 ? 'bg-[#F8F9FA] dark:bg-[#13161B] border-[#E8EAED] dark:border-[#2D333E] text-[#3C4043] dark:text-slate-300' : 'bg-rose-50 border-rose-300 text-rose-700' ?>">
                                <?= htmlspecialchars($tbl) ?>: <strong><?= $cnt >= 0 ? number_format($cnt) : 'MISSING' ?></strong>
                            </span>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Operational Troubleshooter: Stale Phones + Failing Webhooks -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="bg-white dark:bg-[#1B1F27] rounded-xl border border-[#E8EAED] dark:border-[#2D333E] overflow-hidden">
                <div class="px-5 py-3.5 border-b border-[#E8EAED] dark:border-[#2D333E] flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-[#202124] dark:text-white">Stale / Unsynced Phones (&gt;24h)</h3>
                    <span class="text-xs text-[#5F6368] dark:text-slate-400"><?= count($health['operations']['stale_phones']) ?> found</span>
                </div>
                <?php if (empty($health['operations']['stale_phones'])): ?>
                    <p class="p-5 text-xs text-emerald-600 dark:text-emerald-400 font-medium">All paired phones have synced within the last 24 hours.</p>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-[#F8F9FA] dark:bg-[#13161B] text-[11px] text-[#5F6368] dark:text-slate-400 border-b border-[#E8EAED] dark:border-[#2D333E]">
                                <tr>
                                    <th class="px-4 py-2">Phone / Account</th>
                                    <th class="px-4 py-2">Last Sync</th>
                                    <th class="px-4 py-2 text-right">Calls / Recs</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[#E8EAED] dark:divide-[#2D333E]">
                                <?php foreach ($health['operations']['stale_phones'] as $sp): ?>
                                    <tr>
                                        <td class="px-4 py-2.5">
                                            <div class="font-semibold text-[#202124] dark:text-white"><?= htmlspecialchars((string) $sp['name']) ?></div>
                                            <div class="text-[11px] text-[#5F6368] dark:text-slate-400"><?= htmlspecialchars((string) $sp['tenant_name']) ?> · <?= htmlspecialchars((string) ($sp['device_model'] ?: 'Android')) ?></div>
                                        </td>
                                        <td class="px-4 py-2.5 font-mono text-[11px] text-amber-700 dark:text-amber-300">
                                            <?= htmlspecialchars((string) ($sp['last_sync_at'] ?: 'Never')) ?>
                                        </td>
                                        <td class="px-4 py-2.5 text-right font-mono text-[11px]">
                                            <?= (int) $sp['total_calls'] ?> / <?= (int) $sp['total_recordings'] ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="bg-white dark:bg-[#1B1F27] rounded-xl border border-[#E8EAED] dark:border-[#2D333E] overflow-hidden">
                <div class="px-5 py-3.5 border-b border-[#E8EAED] dark:border-[#2D333E] flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-[#202124] dark:text-white">Failing Outbound Webhooks</h3>
                    <span class="text-xs text-[#5F6368] dark:text-slate-400"><?= count($health['operations']['failing_webhooks']) ?> found</span>
                </div>
                <?php if (empty($health['operations']['failing_webhooks'])): ?>
                    <p class="p-5 text-xs text-emerald-600 dark:text-emerald-400 font-medium">No active webhook endpoints are currently returning errors.</p>
                <?php else: ?>
                    <div class="divide-y divide-[#E8EAED] dark:divide-[#2D333E] text-xs">
                        <?php foreach ($health['operations']['failing_webhooks'] as $fw): ?>
                            <div class="px-4 py-3">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-semibold text-[#202124] dark:text-white"><?= htmlspecialchars((string) $fw['name']) ?> (<?= htmlspecialchars((string) $fw['tenant_name']) ?>)</span>
                                    <span class="px-2 py-0.5 rounded bg-rose-100 dark:bg-rose-500/20 text-rose-700 dark:text-rose-300 font-mono text-[11px] font-bold">HTTP <?= (int) $fw['last_status_code'] ?></span>
                                </div>
                                <p class="font-mono text-[11px] text-[#5F6368] dark:text-slate-400 truncate mt-0.5"><?= htmlspecialchars((string) $fw['target_url']) ?></p>
                                <?php if (!empty($fw['last_response_snippet'])): ?>
                                    <p class="font-mono text-[11px] text-rose-600 dark:text-rose-400 mt-1 truncate"><?= htmlspecialchars((string) $fw['last_response_snippet']) ?></p>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Live Debug & Error Log Viewer -->
        <div class="bg-white dark:bg-[#1B1F27] rounded-xl border border-[#E8EAED] dark:border-[#2D333E] overflow-hidden">
            <div class="px-5 py-4 border-b border-[#E8EAED] dark:border-[#2D333E] flex flex-col md:flex-row md:items-center md:justify-between gap-3">
                <div>
                    <h3 class="text-sm font-semibold text-[#202124] dark:text-white">System Error &amp; Debug Event Log</h3>
                    <p class="text-[11px] text-[#5F6368] dark:text-slate-400">Showing latest <?= count($logs) ?> matching events (secrets &amp; tokens automatically redacted).</p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <form method="GET" action="/" class="flex flex-wrap items-center gap-2">
                        <input type="hidden" name="tab" value="sa_debug">
                        <select name="dbg_level" onchange="this.form.submit()" class="rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-2.5 py-1.5 text-xs font-medium">
                            <?php foreach ($allowedLevels as $lv): ?>
                                <option value="<?= $lv ?>" <?= $filterLevel === $lv ? 'selected' : '' ?>><?= $lv ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" name="dbg_q" value="<?= htmlspecialchars($filterSearch) ?>" placeholder="Search errors, URIs, recordings…"
                               class="rounded-lg border border-[#DADCE0] dark:border-[#2D333E] bg-[#F8F9FA] dark:bg-[#13161B] px-3 py-1.5 text-xs w-48 focus:outline-none focus:border-[#1A73E8]">
                        <button type="submit" class="px-3 py-1.5 rounded-lg bg-[#1A73E8] text-white text-xs font-medium">Filter</button>
                    </form>

                    <form method="POST" action="/superadmin/debug/clear-logs" onsubmit="return confirm('Clear all stored debug logs?');">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                        <button type="submit" class="px-3 py-1.5 rounded-lg border border-rose-300 dark:border-rose-500/40 text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-500/10 text-xs font-medium transition">
                            Clear Logs
                        </button>
                    </form>
                </div>
            </div>

            <?php if (empty($logs)): ?>
                <div class="p-8 text-center text-xs text-[#5F6368] dark:text-slate-400">
                    No log entries match this filter yet. <?= $debugOn ? 'Debug Mode is ON — incoming API/sync/recording activity will appear here automatically.' : 'Turn Debug Mode ON above to trace live API/sync requests, or click Run Self-Test.' ?>
                </div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-[#F8F9FA] dark:bg-[#13161B] text-[11px] text-[#5F6368] dark:text-slate-400 border-b border-[#E8EAED] dark:border-[#2D333E]">
                            <tr>
                                <th class="px-4 py-2.5">Time (UTC)</th>
                                <th class="px-4 py-2.5">Level</th>
                                <th class="px-4 py-2.5">Category</th>
                                <th class="px-4 py-2.5">Message &amp; Context</th>
                                <th class="px-4 py-2.5">Request / IP</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#E8EAED] dark:divide-[#2D333E]">
                            <?php foreach ($logs as $lg): ?>
                                <?php
                                $lv = strtoupper((string) $lg['level']);
                                $lvCls = match ($lv) {
                                    'ERROR', 'CRITICAL' => 'bg-rose-100 dark:bg-rose-500/20 text-rose-700 dark:text-rose-300',
                                    'WARN' => 'bg-amber-100 dark:bg-amber-500/20 text-amber-700 dark:text-amber-300',
                                    'RECORDING' => 'bg-purple-100 dark:bg-purple-500/20 text-purple-700 dark:text-purple-300',
                                    'SYNC', 'API' => 'bg-sky-100 dark:bg-sky-500/20 text-sky-700 dark:text-sky-300',
                                    'AUTH' => 'bg-indigo-100 dark:bg-indigo-500/20 text-indigo-700 dark:text-indigo-300',
                                    default => 'bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300',
                                };
                                ?>
                                <tr class="hover:bg-[#F8F9FA] dark:hover:bg-white/[0.02] align-top">
                                    <td class="px-4 py-2.5 font-mono text-[11px] text-[#5F6368] dark:text-slate-400 whitespace-nowrap">
                                        <?= htmlspecialchars((string) $lg['created_at']) ?>
                                    </td>
                                    <td class="px-4 py-2.5 whitespace-nowrap">
                                        <span class="px-2 py-0.5 rounded font-mono text-[10px] font-bold <?= $lvCls ?>"><?= htmlspecialchars($lv) ?></span>
                                    </td>
                                    <td class="px-4 py-2.5 font-mono text-[11px] text-[#3C4043] dark:text-slate-300 whitespace-nowrap">
                                        <?= htmlspecialchars((string) $lg['category']) ?>
                                    </td>
                                    <td class="px-4 py-2.5 max-w-xl">
                                        <p class="font-medium text-[#202124] dark:text-slate-100 break-words"><?= htmlspecialchars((string) $lg['message']) ?></p>
                                        <?php if (!empty($lg['context_json'])): ?>
                                            <details class="mt-1">
                                                <summary class="cursor-pointer text-[11px] text-[#1A73E8] dark:text-[#8AB4F8] select-none">Inspect payload</summary>
                                                <pre class="mt-1 p-2 rounded bg-[#F8F9FA] dark:bg-[#0E1117] border border-[#E8EAED] dark:border-[#2D333E] text-[10px] font-mono overflow-x-auto max-w-lg whitespace-pre-wrap break-all"><?= htmlspecialchars((string) $lg['context_json']) ?></pre>
                                            </details>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-4 py-2.5 font-mono text-[11px] text-[#5F6368] dark:text-slate-400 whitespace-nowrap">
                                        <div><?= htmlspecialchars(trim(((string) ($lg['request_method'] ?? '')) . ' ' . ((string) ($lg['request_uri'] ?? '')))) ?></div>
                                        <?php if (!empty($lg['ip_address']) || !empty($lg['tenant_id'])): ?>
                                            <div class="text-[10px] opacity-80">
                                                <?= !empty($lg['tenant_id']) ? ('Tenant #' . (int) $lg['tenant_id'] . ' · ') : '' ?><?= htmlspecialchars((string) ($lg['ip_address'] ?? '')) ?>
                                            </div>
                                        <?php endif; ?>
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
