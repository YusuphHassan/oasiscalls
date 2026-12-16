<?php

declare(strict_types=1);

namespace CallsCloudStandalone;

use PDO;

class PortalEngine
{
    public PDO $pdo;
    public string $dbPath;

    public function __construct(?string $customDbPath = null)
    {
        $this->dbPath = $customDbPath ?: dirname(__DIR__) . '/database/database.sqlite';
        $dir = dirname($this->dbPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        if ($this->dbPath !== ':memory:' && !file_exists($this->dbPath)) {
            touch($this->dbPath);
        }

        $dsn = $this->dbPath === ':memory:' ? 'sqlite::memory:' : 'sqlite:' . $this->dbPath;
        $this->pdo = new PDO($dsn);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->migrate();
    }

    public function migrate(bool $seedDefault = true): void
    {
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS tenants (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                slug TEXT NOT NULL UNIQUE,
                plan_code TEXT DEFAULT 'growth',
                billing_cycle TEXT DEFAULT 'monthly',
                currency TEXT DEFAULT 'TZS',
                created_at TEXT,
                updated_at TEXT
            );

            CREATE TABLE IF NOT EXISTS portal_users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role TEXT DEFAULT 'owner',
                is_active INTEGER DEFAULT 1,
                last_login_at TEXT,
                created_at TEXT,
                updated_at TEXT
            );

            CREATE TABLE IF NOT EXISTS agents (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                phone_number TEXT,
                pairing_code TEXT NOT NULL UNIQUE,
                device_uuid TEXT,
                device_model TEXT,
                tracked_sim_slot TEXT DEFAULT 'BOTH',
                api_token TEXT UNIQUE,
                last_sync_at TEXT,
                created_at TEXT,
                updated_at TEXT
            );

            CREATE TABLE IF NOT EXISTS leads (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                agent_id INTEGER,
                external_ref TEXT,
                name TEXT NOT NULL,
                phone_number TEXT NOT NULL,
                normalized_phone TEXT NOT NULL,
                stage TEXT DEFAULT 'NEW',
                notes TEXT,
                assigned_campaign TEXT,
                next_followup_at INTEGER,
                created_at TEXT,
                updated_at TEXT
            );

            CREATE TABLE IF NOT EXISTS call_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                agent_id INTEGER,
                sync_hash TEXT NOT NULL UNIQUE,
                client_phone TEXT NOT NULL,
                normalized_phone TEXT NOT NULL,
                contact_name TEXT,
                call_type TEXT NOT NULL,
                duration_seconds INTEGER DEFAULT 0,
                call_timestamp INTEGER NOT NULL,
                sim_slot_index INTEGER DEFAULT 0,
                sim_slot_label TEXT DEFAULT 'SIM 1',
                is_resolved INTEGER DEFAULT 0,
                disposition_tag TEXT,
                note TEXT,
                follow_up_timestamp INTEGER,
                local_recording_uri TEXT,
                cloud_recording_url TEXT,
                created_at TEXT,
                updated_at TEXT
            );

            CREATE TABLE IF NOT EXISTS call_notes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                call_log_id INTEGER NOT NULL,
                sync_hash TEXT NOT NULL,
                note_text TEXT,
                disposition_tag TEXT,
                follow_up_timestamp INTEGER,
                created_at TEXT,
                updated_at TEXT
            );

            CREATE TABLE IF NOT EXISTS personal_access_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tokenable_type TEXT NOT NULL,
                tokenable_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                token TEXT NOT NULL UNIQUE,
                abilities TEXT,
                last_used_at TEXT,
                created_at TEXT,
                updated_at TEXT
            );

            CREATE TABLE IF NOT EXISTS integration_api_keys (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                label TEXT NOT NULL,
                key_prefix TEXT NOT NULL,
                key_hash TEXT NOT NULL UNIQUE,
                plain_preview TEXT NOT NULL,
                scopes TEXT DEFAULT 'calls:read,reports:read,leads:read,leads:write,agents:read',
                last_used_at TEXT,
                is_active INTEGER DEFAULT 1,
                created_at TEXT
            );

            CREATE TABLE IF NOT EXISTS webhook_endpoints (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                target_url TEXT NOT NULL,
                signing_secret TEXT NOT NULL,
                events TEXT DEFAULT 'call.synced,call.missed,lead.updated',
                is_active INTEGER DEFAULT 1,
                last_status_code INTEGER,
                last_triggered_at TEXT,
                last_response_snippet TEXT,
                created_at TEXT
            );

            CREATE TABLE IF NOT EXISTS subscription_invoices (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                invoice_number TEXT NOT NULL UNIQUE,
                plan_code TEXT NOT NULL,
                billing_cycle TEXT NOT NULL,
                amount_usd REAL NOT NULL,
                currency TEXT DEFAULT 'TZS',
                amount_local REAL DEFAULT 0,
                status TEXT DEFAULT 'PAID',
                issued_at TEXT NOT NULL
            );
        ");

        // Ensure new columns exist on already-created SQLite databases
        $this->ensureColumn('tenants', 'plan_code', "TEXT DEFAULT 'growth'");
        $this->ensureColumn('tenants', 'billing_cycle', "TEXT DEFAULT 'monthly'");
        $this->ensureColumn('tenants', 'currency', "TEXT DEFAULT 'TZS'");
        $this->ensureColumn('tenants', 'is_active', 'INTEGER NOT NULL DEFAULT 1');
        $this->ensureColumn('tenants', 'business_phone', 'TEXT');
        $this->ensureColumn('tenants', 'business_email', 'TEXT');
        $this->ensureColumn('tenants', 'industry', 'TEXT');
        $this->ensureColumn('tenants', 'country', "TEXT DEFAULT 'Tanzania'");
        $this->ensureColumn('tenants', 'trial_ends_at', 'TEXT');
        $this->ensureColumn('tenants', 'next_billing_at', 'TEXT');
        $this->ensureColumn('tenants', 'billing_status', "TEXT DEFAULT 'TRIAL'");
        $this->ensureColumn('tenants', 'last_trial_reminder_at', 'TEXT');
        $this->ensureColumn('tenants', 'last_payment_reminder_at', 'TEXT');
        $this->ensureColumn('portal_users', 'is_super_admin', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('portal_users', 'phone', 'TEXT');
        $this->ensureColumn('portal_users', 'job_title', 'TEXT');
        $this->ensureColumn('leads', 'external_ref', 'TEXT');
        $this->ensureColumn('subscription_invoices', 'currency', "TEXT DEFAULT 'TZS'");
        $this->ensureColumn('subscription_invoices', 'amount_local', 'REAL DEFAULT 0');

        // Daily, Weekly & Monthly Call Targets (Organization default + Per-Phone / Agent overrides)
        $this->ensureColumn('tenants', 'daily_calls_target', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('tenants', 'daily_duration_target_mins', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('tenants', 'weekly_calls_target', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('tenants', 'weekly_duration_target_mins', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('tenants', 'monthly_calls_target', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('tenants', 'monthly_duration_target_mins', 'INTEGER NOT NULL DEFAULT 0');

        $this->ensureColumn('agents', 'daily_calls_target', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('agents', 'daily_duration_target_mins', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('agents', 'weekly_calls_target', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('agents', 'weekly_duration_target_mins', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('agents', 'monthly_calls_target', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('agents', 'monthly_duration_target_mins', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('agents', 'last_nightly_backup_at', 'TEXT');

        // Nightly 2:00 AM Permanent Call Log Backup Audit Table (Anti-Deletion Archive)
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS call_backups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                agent_id INTEGER NOT NULL,
                backup_type TEXT NOT NULL DEFAULT 'NIGHTLY_2AM',
                calls_uploaded INTEGER NOT NULL DEFAULT 0,
                total_archived_calls INTEGER NOT NULL DEFAULT 0,
                backed_up_at TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_backups_tenant ON call_backups(tenant_id, backed_up_at DESC);
        ");

        // Scheduled Auto Call Redirect / Call Forwarding Rules
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS call_redirect_rules (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                agent_id INTEGER,
                label TEXT NOT NULL DEFAULT 'After-Hours Redirect',
                forward_to_number TEXT NOT NULL,
                redirect_mode TEXT NOT NULL DEFAULT 'ALL',
                start_time TEXT NOT NULL DEFAULT '17:00',
                end_time TEXT NOT NULL DEFAULT '08:00',
                days_of_week TEXT NOT NULL DEFAULT '1,2,3,4,5',
                is_enabled INTEGER NOT NULL DEFAULT 1,
                last_applied_state TEXT,
                last_applied_at TEXT,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE INDEX IF NOT EXISTS idx_redirect_tenant ON call_redirect_rules(tenant_id, is_enabled);

            CREATE TABLE IF NOT EXISTS security_rate_limits (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bucket_hash TEXT NOT NULL,
                hit_at INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_rate_limit_bucket ON security_rate_limits(bucket_hash, hit_at);

            CREATE TABLE IF NOT EXISTS portal_remember_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                selector TEXT NOT NULL UNIQUE,
                validator_hash TEXT NOT NULL,
                expires_at INTEGER NOT NULL,
                last_used_at TEXT,
                created_at TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_remember_user ON portal_remember_tokens(user_id);

            CREATE TABLE IF NOT EXISTS system_settings (
                key TEXT PRIMARY KEY,
                value TEXT,
                updated_at TEXT NOT NULL
            );

            CREATE TABLE IF NOT EXISTS system_debug_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                level TEXT NOT NULL DEFAULT 'ERROR',
                category TEXT NOT NULL DEFAULT 'system',
                message TEXT NOT NULL,
                context_json TEXT,
                request_uri TEXT,
                request_method TEXT,
                tenant_id INTEGER,
                user_id INTEGER,
                ip_address TEXT,
                created_at TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_debug_logs_created ON system_debug_logs(created_at DESC);
            CREATE INDEX IF NOT EXISTS idx_debug_logs_level ON system_debug_logs(level, created_at DESC);

            CREATE TABLE IF NOT EXISTS sms_automation_settings (
                tenant_id INTEGER PRIMARY KEY,
                is_enabled INTEGER NOT NULL DEFAULT 0,
                whatsapp_enabled INTEGER NOT NULL DEFAULT 0,
                trigger_unanswered_outbound INTEGER NOT NULL DEFAULT 1,
                trigger_missed_inbound INTEGER NOT NULL DEFAULT 0,
                auto_queue_leads INTEGER NOT NULL DEFAULT 1,
                cooldown_hours INTEGER NOT NULL DEFAULT 4,
                sms_cooldown_hours INTEGER NOT NULL DEFAULT 24,
                outbound_template TEXT NOT NULL DEFAULT 'Hi {client_name}, we tried reaching you from {company_name}. Please call us back or WhatsApp {company_phone} when free.',
                inbound_template TEXT NOT NULL DEFAULT 'Hi {client_name}, sorry we missed your call at {company_name}. Our team will call you back shortly, or WhatsApp {company_phone}.',
                updated_at TEXT NOT NULL
            );

            CREATE TABLE IF NOT EXISTS sms_followup_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                agent_id INTEGER,
                call_log_id INTEGER,
                channel TEXT NOT NULL DEFAULT 'SMS',
                client_phone TEXT NOT NULL,
                msisdn TEXT NOT NULL,
                trigger_type TEXT NOT NULL DEFAULT 'UNANSWERED_OUTBOUND',
                message_text TEXT NOT NULL,
                sender_id TEXT,
                reference TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'SENT',
                http_status INTEGER,
                response_snippet TEXT,
                created_at TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_sms_logs_tenant_msisdn ON sms_followup_logs(tenant_id, msisdn, created_at DESC);
            CREATE INDEX IF NOT EXISTS idx_sms_logs_tenant_created ON sms_followup_logs(tenant_id, created_at DESC);

            CREATE TABLE IF NOT EXISTS whatsapp_onboarding_sessions (
                msisdn TEXT PRIMARY KEY,
                step TEXT NOT NULL DEFAULT 'ASK_NAME',
                full_name TEXT,
                company_name TEXT,
                email TEXT,
                updated_at TEXT NOT NULL
            );

            CREATE TABLE IF NOT EXISTS whatsapp_free_windows (
                msisdn TEXT PRIMARY KEY,
                last_inbound_at TEXT NOT NULL
            );
        ");
        $this->ensureColumn('sms_automation_settings', 'whatsapp_enabled', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('sms_automation_settings', 'sender_id', 'TEXT');
        $this->ensureColumn('sms_automation_settings', 'whatsapp_access_token', 'TEXT');
        $this->ensureColumn('sms_automation_settings', 'whatsapp_phone_number_id', 'TEXT');
        $this->ensureColumn('sms_automation_settings', 'whatsapp_message_mode', "TEXT DEFAULT 'template'");
        $this->ensureColumn('sms_automation_settings', 'whatsapp_template_name', 'TEXT');
        $this->ensureColumn('sms_automation_settings', 'whatsapp_template_language', "TEXT DEFAULT 'en_US'");
        $this->ensureColumn('sms_automation_settings', 'whatsapp_template_params', 'TEXT');
        $this->ensureColumn('sms_followup_logs', 'channel', "TEXT NOT NULL DEFAULT 'SMS'");

        // Dynamic Subscription Plans table (editable from Super Admin)
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS subscription_plans (
                code TEXT PRIMARY KEY,
                name TEXT NOT NULL,
                tagline TEXT,
                monthly_tzs REAL NOT NULL DEFAULT 0,
                annual_tzs REAL NOT NULL DEFAULT 0,
                monthly_usd REAL NOT NULL DEFAULT 0,
                annual_usd REAL NOT NULL DEFAULT 0,
                monthly_kes REAL NOT NULL DEFAULT 0,
                annual_kes REAL NOT NULL DEFAULT 0,
                max_agents INTEGER NOT NULL DEFAULT 2,
                max_api_keys INTEGER NOT NULL DEFAULT 1,
                retention_days INTEGER NOT NULL DEFAULT 30,
                badge TEXT,
                updated_at TEXT
            );
        ");

        $planRowsCount = (int) $this->pdo->query("SELECT COUNT(*) FROM subscription_plans")->fetchColumn();
        if ($planRowsCount === 0) {
            $nowPlan = gmdate('Y-m-d H:i:s');
            $stmtPlan = $this->pdo->prepare("
                INSERT OR IGNORE INTO subscription_plans (
                    code, name, tagline, monthly_tzs, annual_tzs, monthly_usd, annual_usd,
                    monthly_kes, annual_kes, max_agents, max_api_keys, retention_days, badge, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach (self::getSubscriptionPlans() as $code => $p) {
                $stmtPlan->execute([
                    $code, $p['name'], $p['tagline'],
                    $p['monthly_tzs'], $p['annual_tzs'],
                    $p['monthly_usd'], $p['annual_usd'],
                    $p['monthly_kes'], $p['annual_kes'],
                    $p['max_agents'], $p['max_api_keys'], $p['retention_days'],
                    $p['badge'], $nowPlan,
                ]);
            }
        } else {
            // One-time safe migration from legacy DIY SaaS defaults to Hybrid Managed Agency retainers
            try {
                $migStmt = $this->pdo->prepare("SELECT value FROM system_settings WHERE key = 'aaas_plans_migrated_v1' LIMIT 1");
                $migStmt->execute();
                if ((string) ($migStmt->fetchColumn() ?: '') !== '1') {
                    $nowPlan = gmdate('Y-m-d H:i:s');
                    $updPlan = $this->pdo->prepare("
                        UPDATE subscription_plans
                        SET name = ?, tagline = ?, monthly_tzs = ?, annual_tzs = ?,
                            monthly_usd = ?, annual_usd = ?, monthly_kes = ?, annual_kes = ?,
                            max_agents = ?, max_api_keys = ?, retention_days = ?, badge = ?, updated_at = ?
                        WHERE code = ? AND name IN ('Starter', 'Growth', 'Enterprise')
                    ");
                    foreach (self::getSubscriptionPlans() as $code => $p) {
                        $updPlan->execute([
                            $p['name'], $p['tagline'],
                            $p['monthly_tzs'], $p['annual_tzs'],
                            $p['monthly_usd'], $p['annual_usd'],
                            $p['monthly_kes'], $p['annual_kes'],
                            $p['max_agents'], $p['max_api_keys'], $p['retention_days'],
                            $p['badge'], $nowPlan, $code,
                        ]);
                    }
                    $this->pdo->prepare("
                        INSERT INTO system_settings (key, value, updated_at)
                        VALUES ('aaas_plans_migrated_v1', '1', ?)
                        ON CONFLICT(key) DO UPDATE SET value = '1', updated_at = excluded.updated_at
                    ")->execute([$nowPlan]);
                }
            } catch (\Throwable $ignored) {
            }
        }

        if ($seedDefault) {
            $now = gmdate('Y-m-d H:i:s');
            $count = (int) $this->pdo->query("SELECT COUNT(*) FROM tenants")->fetchColumn();
            if ($count === 0) {
                $this->pdo->prepare("INSERT INTO tenants (name, slug, plan_code, billing_cycle, currency, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)")
                    ->execute(['Oasis Technologies', 'oasis-technologies', 'enterprise', 'monthly', 'TZS', $now, $now]);
                $tenantId = (int) $this->pdo->lastInsertId();

                $this->pdo->prepare("INSERT INTO agents (tenant_id, name, phone_number, pairing_code, tracked_sim_slot, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$tenantId, 'Primary Device', null, '123456', 'BOTH', $now, $now]);
            }

            $tenantId = (int) $this->pdo->query("SELECT id FROM tenants LIMIT 1")->fetchColumn();

            // Seed initial Oasis Technologies Admin user on fresh database (never hardcode passwords in source!)
            $userCount = (int) $this->pdo->query("SELECT COUNT(*) FROM portal_users")->fetchColumn();
            if ($userCount === 0 && $tenantId > 0) {
                $envAdminPass = trim((string) (getenv('OASIS_ADMIN_PASSWORD') ?: ''));
                $initialPass = $envAdminPass !== '' ? $envAdminPass : ('Oasis!' . bin2hex(random_bytes(8)));
                if ($envAdminPass === '') {
                    error_log('[Oasis Calls Security] Generated one-time bootstrap admin password for admin@oasistech.co.tz. Set OASIS_ADMIN_PASSWORD env var or reset via DB.');
                }
                $this->pdo->prepare("
                    INSERT INTO portal_users (tenant_id, name, email, password_hash, role, is_active, is_super_admin, created_at, updated_at)
                    VALUES (?, ?, ?, ?, 'owner', 1, 1, ?, ?)
                ")->execute([
                    $tenantId,
                    'Oasis Admin',
                    'admin@oasistech.co.tz',
                    password_hash($initialPass, PASSWORD_DEFAULT),
                    $now,
                    $now,
                ]);
            }

            // Guarantee platform Super Admin flags are always intact
            $this->pdo->exec("UPDATE portal_users SET is_super_admin = 1 WHERE LOWER(email) = 'admin@oasistech.co.tz'");
            $envSuperAdmins = trim((string) (getenv('SUPER_ADMIN_EMAILS') ?: ''));
            if ($envSuperAdmins !== '') {
                $stmtSa = $this->pdo->prepare("UPDATE portal_users SET is_super_admin = 1 WHERE LOWER(email) = ?");
                foreach (explode(',', $envSuperAdmins) as $saEmail) {
                    $cleanEmail = strtolower(trim($saEmail));
                    if ($cleanEmail !== '') {
                        $stmtSa->execute([$cleanEmail]);
                    }
                }
            }
            $saCount = (int) $this->pdo->query("SELECT COUNT(*) FROM portal_users WHERE is_super_admin = 1")->fetchColumn();
            if ($saCount === 0) {
                $this->pdo->exec("UPDATE portal_users SET is_super_admin = 1 WHERE id = (SELECT MIN(id) FROM portal_users)");
            }

            // Revoke any legacy hardcoded default key if present in older DBs & mask stored previews
            $legacyLeakedHash = '8c50339cf7310324f796e905cc4b0290e53d87d4fb9d2063e76a6140110bb6d8';
            $this->pdo->prepare("UPDATE integration_api_keys SET is_active = 0 WHERE key_hash = ?")
                ->execute([$legacyLeakedHash]);

            // Mask any unmasked plaintext API key previews stored in earlier versions
            $unmaskedKeys = $this->pdo->query("SELECT id, plain_preview FROM integration_api_keys WHERE plain_preview LIKE 'oas_live_%' AND plain_preview NOT LIKE '%••••%'")->fetchAll();
            if (!empty($unmaskedKeys)) {
                $updMask = $this->pdo->prepare("UPDATE integration_api_keys SET plain_preview = ? WHERE id = ?");
                foreach ($unmaskedKeys as $uk) {
                    $rawPrev = (string) ($uk['plain_preview'] ?? '');
                    $masked = strlen($rawPrev) > 14
                        ? (substr($rawPrev, 0, 12) . '••••••••' . substr($rawPrev, -4))
                        : 'oas_live_••••••••';
                    $updMask->execute([$masked, (int) $uk['id']]);
                }
            }

            // Seed a cryptographically random Operational System API Key on fresh database
            $keyCount = (int) $this->pdo->query("SELECT COUNT(*) FROM integration_api_keys")->fetchColumn();
            if ($keyCount === 0 && $tenantId > 0) {
                $randomKey = 'oas_live_' . bin2hex(random_bytes(16));
                $maskedPreview = substr($randomKey, 0, 12) . '••••••••' . substr($randomKey, -4);
                $this->pdo->prepare("
                    INSERT INTO integration_api_keys (tenant_id, label, key_prefix, key_hash, plain_preview, scopes, is_active, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, 1, ?)
                ")->execute([
                    $tenantId,
                    'Main Operational System (ERP / CRM)',
                    substr($randomKey, 0, 14),
                    hash('sha256', $randomKey),
                    $maskedPreview,
                    'calls:read,reports:read,leads:read,leads:write,agents:read',
                    $now,
                ]);
            }

            // Surgical cleanup: remove ONLY hardcoded seeded demo rows without ever touching live client data
            $this->purgeDemoDataOnly();
        }
    }

    /**
     * Safely deletes ONLY known hardcoded demo leads, simulated test-sync calls, and the seeded demo invoice.
     * Never modifies or disturbs real client organizations, real users, paired phones, or real synced calls.
     */
    private function purgeDemoDataOnly(): void
    {
        // 1. Remove seeded demo leads (Grace Mwangi / David Ochieng in Q4 Enterprise SaaS)
        $this->pdo->exec("
            DELETE FROM leads
            WHERE assigned_campaign = 'Q4 Enterprise SaaS'
              AND name IN ('Grace Mwangi', 'David Ochieng')
        ");

        // 2. Remove simulated test-sync call logs created by the old Test Live Sync button
        $this->pdo->exec("
            DELETE FROM call_notes
            WHERE call_log_id IN (
                SELECT id FROM call_logs
                WHERE note IN ('Verified live cloud sync & ERP webhook', 'Missed inbound inquiry — needs callback')
            )
        ");
        $this->pdo->exec("
            DELETE FROM call_logs
            WHERE note IN ('Verified live cloud sync & ERP webhook', 'Missed inbound inquiry — needs callback')
        ");

        // 3. Remove the seeded demo invoice on the default internal Oasis Technologies tenant
        $this->pdo->exec("
            DELETE FROM subscription_invoices
            WHERE invoice_number LIKE 'INV-%-001'
              AND amount_usd = 29.0
              AND amount_local = 75000.0
              AND tenant_id IN (SELECT id FROM tenants WHERE slug = 'oasis-technologies')
        ");
    }

    private function ensureColumn(string $table, string $column, string $definition): void
    {
        $cols = $this->pdo->query("PRAGMA table_info({$table})")->fetchAll();
        foreach ($cols as $col) {
            if (($col['name'] ?? '') === $column) {
                return;
            }
        }
        $this->pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }

    public function getActiveSubscriptionPlans(): array
    {
        $defaults = self::getSubscriptionPlans();
        try {
            $rows = $this->pdo->query("SELECT * FROM subscription_plans")->fetchAll();
            foreach ($rows as $r) {
                $code = (string) ($r['code'] ?? '');
                if ($code === '' || !isset($defaults[$code])) {
                    continue;
                }
                $defaults[$code]['name'] = (string) ($r['name'] ?: $defaults[$code]['name']);
                $defaults[$code]['tagline'] = (string) ($r['tagline'] !== null && $r['tagline'] !== '' ? $r['tagline'] : $defaults[$code]['tagline']);
                $defaults[$code]['monthly_tzs'] = (float) $r['monthly_tzs'];
                $defaults[$code]['annual_tzs'] = (float) $r['annual_tzs'];
                $defaults[$code]['monthly_usd'] = (float) $r['monthly_usd'];
                $defaults[$code]['annual_usd'] = (float) $r['annual_usd'];
                $defaults[$code]['monthly_kes'] = (float) $r['monthly_kes'];
                $defaults[$code]['annual_kes'] = (float) $r['annual_kes'];
                $defaults[$code]['max_agents'] = max(1, (int) $r['max_agents']);
                $defaults[$code]['max_api_keys'] = max(1, (int) $r['max_api_keys']);
                $defaults[$code]['retention_days'] = max(7, (int) $r['retention_days']);
                if (!empty($r['badge'])) {
                    $defaults[$code]['badge'] = (string) $r['badge'];
                }
            }
        } catch (\Throwable $e) {
            // Fallback gracefully to static defaults
        }
        return $defaults;
    }

    public static function getSubscriptionPlans(): array
    {
        return [
            'starter' => [
                'code' => 'starter',
                'name' => 'Recovery Agent',
                'tagline' => 'Hybrid AI + Human missed-call recovery & daily call auditing for small offices.',
                'monthly_tzs' => 150000,
                'annual_tzs' => 125000,
                'monthly_usd' => 59,
                'annual_usd' => 49,
                'monthly_kes' => 7500,
                'annual_kes' => 6250,
                'max_agents' => 3,
                'max_api_keys' => 1,
                'retention_days' => 90,
                'badge' => 'Done-For-You',
                'features' => [
                    'Up to 3 monitored Android business SIM phones',
                    'Instant missed-call WhatsApp & BulkSMS customer recovery',
                    'Daily executive call briefing delivered by OasisTech',
                    'Permanent 2:00 AM cloud backup (90-day archive & PDFs)',
                    'Full client portal access & staff app settings lock',
                ],
            ],
            'growth' => [
                'code' => 'growth',
                'name' => 'Managed Call Desk',
                'tagline' => 'Dedicated OasisTech Call Operations Agent + AI auditing, recordings & target enforcement.',
                'monthly_tzs' => 350000,
                'annual_tzs' => 290000,
                'monthly_usd' => 139,
                'annual_usd' => 115,
                'monthly_kes' => 17500,
                'annual_kes' => 14500,
                'max_agents' => 10,
                'max_api_keys' => 5,
                'retention_days' => 365,
                'badge' => 'Most Popular',
                'features' => [
                    'Up to 10 monitored Android business SIM phones',
                    'Dedicated OasisTech human auditor + 24/7 AI recovery',
                    'Call recording archive & weekly call-quality coaching notes',
                    'Daily, weekly & monthly staff Target vs Actual enforcement',
                    'After-hours Auto Call Redirect, 1-year archive & webhooks',
                ],
            ],
            'enterprise' => [
                'code' => 'enterprise',
                'name' => 'Dedicated Agency Desk',
                'tagline' => 'Multi-branch managed call operations team, custom SLAs, ERP sync & board reporting.',
                'monthly_tzs' => 850000,
                'annual_tzs' => 700000,
                'monthly_usd' => 339,
                'annual_usd' => 279,
                'monthly_kes' => 42500,
                'annual_kes' => 35000,
                'max_agents' => 999,
                'max_api_keys' => 50,
                'retention_days' => 3650,
                'badge' => 'Full Managed Desk',
                'features' => [
                    'Unlimited monitored Android phones across all branches',
                    'Priority OasisTech Human + AI operations desk & SLAs',
                    'Custom ERP / Hospital / Real Estate / CRM REST integrations',
                    '10-year compliance call & recording archive + BI exports',
                    'Dedicated staff onboarding & 99.9% managed uptime SLA',
                ],
            ],
        ];
    }

    public static function formatPrice(array $plan, string $currency, string $cycle = 'monthly'): string
    {
        $cur = strtoupper($currency);
        $isAnnual = $cycle === 'annual';
        return match ($cur) {
            'USD' => '$' . number_format((float) ($isAnnual ? $plan['annual_usd'] : $plan['monthly_usd'])),
            'KES' => 'KES ' . number_format((float) ($isAnnual ? $plan['annual_kes'] : $plan['monthly_kes'])),
            default => 'TZS ' . number_format((float) ($isAnnual ? $plan['annual_tzs'] : $plan['monthly_tzs'])),
        };
    }

    public static function planNumericAmount(array $plan, string $currency, string $cycle = 'monthly'): float
    {
        $cur = strtoupper($currency);
        $isAnnual = $cycle === 'annual';
        $monthlyUnit = match ($cur) {
            'USD' => (float) ($isAnnual ? $plan['annual_usd'] : $plan['monthly_usd']),
            'KES' => (float) ($isAnnual ? $plan['annual_kes'] : $plan['monthly_kes']),
            default => (float) ($isAnnual ? $plan['annual_tzs'] : $plan['monthly_tzs']),
        };
        return $isAnnual ? ($monthlyUnit * 12) : $monthlyUnit;
    }

    public static function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return trim($raw);
        }
        return strlen($digits) > 9 ? substr($digits, -9) : $digits;
    }

    public static function formatDuration(int $totalSeconds): string
    {
        $h = intdiv($totalSeconds, 3600);
        $m = intdiv($totalSeconds % 3600, 60);
        $s = $totalSeconds % 60;
        return "{$h}h {$m}m {$s}s";
    }

    public static function extractAuthorizationHeader(): ?string
    {
        if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
            return $_SERVER['HTTP_AUTHORIZATION'];
        }
        if (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            return $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        if (function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                if (strcasecmp((string) $k, 'Authorization') === 0 && !empty($v)) {
                    return (string) $v;
                }
            }
        }
        return null;
    }

    public static function extractApiKeyHeader(): ?string
    {
        if (!empty($_SERVER['HTTP_X_API_KEY'])) {
            return trim((string) $_SERVER['HTTP_X_API_KEY']);
        }
        if (!empty($_GET['api_key'])) {
            return trim((string) $_GET['api_key']);
        }
        if (function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                if (strcasecmp((string) $k, 'X-API-Key') === 0 && !empty($v)) {
                    return trim((string) $v);
                }
            }
        }
        $auth = self::extractAuthorizationHeader();
        if ($auth && stripos($auth, 'Bearer oas_') === 0) {
            return trim(substr($auth, 7));
        }
        return null;
    }

    public function authenticateExternalApiKey(?string $apiKey): ?array
    {
        if (!$apiKey) {
            return null;
        }
        $hash = hash('sha256', trim($apiKey));
        $stmt = $this->pdo->prepare("
            SELECT k.*, t.name AS tenant_name, t.plan_code
            FROM integration_api_keys k
            JOIN tenants t ON t.id = k.tenant_id
            WHERE k.key_hash = ? AND k.is_active = 1
            LIMIT 1
        ");
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        if ($row) {
            $this->pdo->prepare("UPDATE integration_api_keys SET last_used_at = ? WHERE id = ?")
                ->execute([gmdate('Y-m-d H:i:s'), $row['id']]);
            return $row;
        }
        return null;
    }

    public function computePeriodMetrics(array $calls): array
    {
        $totalCalls = count($calls);
        $totalDuration = 0;
        $incoming = 0;
        $incomingDuration = 0;
        $outgoing = 0;
        $outgoingDuration = 0;
        $missed = 0;
        $rejected = 0;
        $neverAttended = 0;
        $notPickupByClient = 0;
        $connectedCalls = 0;
        $uniquePhones = [];
        $dailyBounds = [];

        foreach ($calls as $c) {
            $type = strtoupper((string) $c['call_type']);
            $dur = max(0, (int) $c['duration_seconds']);
            $resolved = (int) $c['is_resolved'] === 1;
            $normPhone = trim((string) ($c['normalized_phone'] ?: $c['client_phone']));
            if ($normPhone !== '') {
                $uniquePhones[$normPhone] = true;
            }

            $totalDuration += $dur;
            if ($dur > 0) {
                $connectedCalls++;
            }

            if ($type === 'INCOMING') {
                $incoming++;
                $incomingDuration += $dur;
            } elseif ($type === 'OUTGOING') {
                $outgoing++;
                $outgoingDuration += $dur;
                if ($dur === 0 && ($c['disposition_tag'] ?? '') !== 'Cancelled') {
                    $notPickupByClient++;
                }
            } elseif ($type === 'MISSED') {
                $missed++;
                if (!$resolved) {
                    $neverAttended++;
                }
            } elseif ($type === 'REJECTED') {
                $rejected++;
                if (!$resolved) {
                    $neverAttended++;
                }
            }

            $ts = (int) $c['call_timestamp'];
            $tsSec = $ts > 20000000000 ? (int) floor($ts / 1000) : $ts;
            $dayKey = date('Y-m-d', $tsSec);
            if (!isset($dailyBounds[$dayKey])) {
                $dailyBounds[$dayKey] = ['min' => $tsSec, 'max' => $tsSec + $dur];
            } else {
                $dailyBounds[$dayKey]['min'] = min($dailyBounds[$dayKey]['min'], $tsSec);
                $dailyBounds[$dayKey]['max'] = max($dailyBounds[$dayKey]['max'], $tsSec + $dur);
            }
        }

        $workingSeconds = 0;
        foreach ($dailyBounds as $b) {
            $workingSeconds += max(0, $b['max'] - $b['min']);
        }
        if ($workingSeconds === 0 && $totalDuration > 0) {
            $workingSeconds = (int) round($totalDuration * 2.5);
        }

        return [
            'total_calls' => $totalCalls,
            'call_duration_seconds' => $totalDuration,
            'call_duration' => self::formatDuration($totalDuration),
            'incoming' => $incoming,
            'incoming_duration_seconds' => $incomingDuration,
            'incoming_duration' => $incomingDuration > 0 ? self::formatDuration($incomingDuration) : '-',
            'outgoing' => $outgoing,
            'outgoing_duration_seconds' => $outgoingDuration,
            'outgoing_duration' => $outgoingDuration > 0 ? self::formatDuration($outgoingDuration) : '-',
            'missed' => $missed,
            'rejected' => $rejected,
            'never_attended' => $neverAttended,
            'not_pickup_by_client' => $notPickupByClient,
            'unique_clients' => count($uniquePhones),
            'working_hours_seconds' => $workingSeconds,
            'working_hours' => self::formatDuration($workingSeconds),
            'connected_calls' => $connectedCalls,
            'connect_rate_percent' => $totalCalls > 0 ? round(($connectedCalls / $totalCalls) * 100, 1) : 0.0,
        ];
    }

    public function dispatchWebhooks(int $tenantId, string $eventName, array $data): int
    {
        $stmt = $this->pdo->prepare("SELECT * FROM webhook_endpoints WHERE tenant_id = ? AND is_active = 1");
        $stmt->execute([$tenantId]);
        $hooks = $stmt->fetchAll();
        $sent = 0;

        foreach ($hooks as $hook) {
            $subscribed = array_map('trim', explode(',', (string) $hook['events']));
            if (!in_array($eventName, $subscribed, true) && !in_array('*', $subscribed, true)) {
                continue;
            }

            $bodyJson = json_encode([
                'event' => $eventName,
                'tenant_id' => $tenantId,
                'timestamp' => gmdate('c'),
                'data' => $data,
            ], JSON_UNESCAPED_SLASHES);

            $signature = hash_hmac('sha256', (string) $bodyJson, (string) $hook['signing_secret']);
            $statusCode = 0;
            $snippet = '';

            if (function_exists('oasisValidatePublicWebhookUrl')) {
                $urlCheck = oasisValidatePublicWebhookUrl((string) $hook['target_url']);
                if (!$urlCheck['ok']) {
                    $this->pdo->prepare("
                        UPDATE webhook_endpoints
                        SET last_status_code = 0, last_triggered_at = ?, last_response_snippet = ?
                        WHERE id = ?
                    ")->execute([gmdate('Y-m-d H:i:s'), 'BLOCKED: ' . ($urlCheck['error'] ?? 'Unsafe URL'), $hook['id']]);
                    continue;
                }
            }

            if (function_exists('curl_init')) {
                $ch = curl_init($hook['target_url']);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $bodyJson,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 4,
                    CURLOPT_CONNECTTIMEOUT => 3,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_MAXREDIRS => 0,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_HTTPHEADER => [
                        'Content-Type: application/json',
                        'X-Oasis-Event: ' . $eventName,
                        'X-Oasis-Signature: sha256=' . $signature,
                    ],
                ]);
                $resp = curl_exec($ch);
                $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err = curl_error($ch);
                curl_close($ch);
                $snippet = $err !== '' ? ('ERR: ' . $err) : substr((string) $resp, 0, 180);
            }

            $this->pdo->prepare("
                UPDATE webhook_endpoints
                SET last_status_code = ?, last_triggered_at = ?, last_response_snippet = ?
                WHERE id = ?
            ")->execute([$statusCode, gmdate('Y-m-d H:i:s'), $snippet ?: 'OK', $hook['id']]);
            $sent++;
        }

        return $sent;
    }

    public function apiPair(array $payload): array
    {
        $rawCode = trim((string) ($payload['pairing_code'] ?? ''));
        $digitsOnly = preg_replace('/\D+/', '', $rawCode) ?? '';
        $deviceUuid = trim((string) ($payload['device_uuid'] ?? ''));
        $deviceModel = trim((string) ($payload['device_model'] ?? 'Android Device'));
        $trackedSimSlot = trim((string) ($payload['tracked_sim_slot'] ?? 'BOTH'));

        if ($rawCode === '' || $deviceUuid === '') {
            return [422, ['message' => 'A valid 6-digit pairing_code and device_uuid are required.']];
        }

        // Require an exact registered pairing code (no hardcoded fallback aliases)
        $stmt = $this->pdo->prepare("
            SELECT a.*, t.name AS tenant_name, t.plan_code AS tenant_plan_code, COALESCE(t.is_active, 1) AS tenant_is_active
            FROM agents a
            JOIN tenants t ON t.id = a.tenant_id
            WHERE a.pairing_code = ? OR (LENGTH(?) >= 6 AND a.pairing_code = ?)
            LIMIT 1
        ");
        $stmt->execute([$rawCode, $digitsOnly, $digitsOnly]);
        $agent = $stmt->fetch();

        if (!$agent) {
            return [422, ['message' => 'Invalid pairing code. Use a 6-digit code from Connected Phones.']];
        }

        if ((int) ($agent['tenant_is_active'] ?? 1) !== 1) {
            return [403, ['message' => 'This organization account has been deactivated. Please contact Oasis Technologies support.']];
        }

        $tenantId = (int) $agent['tenant_id'];
        $now = gmdate('Y-m-d H:i:s');

        // Multi-Phone Support on the Same Account:
        // 1. If this exact physical device_uuid is already paired under this tenant, reuse its agent slot cleanly.
        $existingDeviceStmt = $this->pdo->prepare("
            SELECT a.*, t.name AS tenant_name
            FROM agents a
            JOIN tenants t ON t.id = a.tenant_id
            WHERE a.tenant_id = ? AND a.device_uuid = ?
            LIMIT 1
        ");
        $existingDeviceStmt->execute([$tenantId, $deviceUuid]);
        $existingDevice = $existingDeviceStmt->fetch();

        if ($existingDevice) {
            $agent = $existingDevice;
        } elseif (!empty($agent['device_uuid']) && $agent['device_uuid'] !== $deviceUuid) {
            // 2. The entered pairing code is already used by another phone — automatically add a new phone slot
            //    under the same account (up to the tenant's active plan max_agents limit)!
            $plans = $this->getActiveSubscriptionPlans();
            $planCode = (string) ($agent['tenant_plan_code'] ?? 'growth');
            $maxAgents = (int) ($plans[$planCode]['max_agents'] ?? 15);
            $currentCount = (int) $this->pdo->query("SELECT COUNT(*) FROM agents WHERE tenant_id = {$tenantId}")->fetchColumn();

            if ($currentCount >= $maxAgents) {
                return [403, [
                    'message' => "Phone limit reached ({$currentCount}/{$maxAgents} phones on your current plan). Upgrade your plan or remove an old phone in Agents & SIM Devices.",
                ]];
            }

            do {
                $newCode = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
                $chk = $this->pdo->prepare("SELECT 1 FROM agents WHERE pairing_code = ?");
                $chk->execute([$newCode]);
            } while ($chk->fetchColumn());

            $phoneLabel = ($deviceModel !== '' ? $deviceModel : 'Android Phone') . ' #' . ($currentCount + 1);
            $this->pdo->prepare("
                INSERT INTO agents (tenant_id, name, phone_number, pairing_code, device_uuid, device_model, tracked_sim_slot, created_at, updated_at)
                VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?)
            ")->execute([$tenantId, $phoneLabel, $newCode, $deviceUuid, $deviceModel ?: 'Android Device', $trackedSimSlot ?: 'BOTH', $now, $now]);
            $newAgentId = (int) $this->pdo->lastInsertId();

            $agent['id'] = $newAgentId;
            $agent['name'] = $phoneLabel;
            $agent['pairing_code'] = $newCode;
        }

        $rawToken = bin2hex(random_bytes(24));
        $plainTextToken = $agent['id'] . '|' . $rawToken;
        $hashedToken = hash('sha256', $rawToken);

        $this->pdo->prepare("
            UPDATE agents
            SET device_uuid = ?, device_model = ?, tracked_sim_slot = ?, api_token = ?, last_sync_at = ?, updated_at = ?
            WHERE id = ?
        ")->execute([$deviceUuid, $deviceModel ?: 'Android Device', $trackedSimSlot ?: 'BOTH', $hashedToken, $now, $now, $agent['id']]);

        $this->pdo->prepare("
            INSERT INTO personal_access_tokens (tokenable_type, tokenable_id, name, token, abilities, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ")->execute(['App\\Models\\Agent', $agent['id'], $deviceUuid, $hashedToken, '["*"]', $now, $now]);

        return [200, [
            'status' => 'paired',
            'token' => $plainTextToken,
            'access_token' => $plainTextToken,
            'tenant_id' => $tenantId,
            'tenant_name' => $agent['tenant_name'],
            'agent_id' => (int) $agent['id'],
            'agent_name' => $agent['name'],
        ]];
    }

    public function authenticateBearer(?string $authHeader): ?array
    {
        if (!$authHeader || stripos($authHeader, 'Bearer ') !== 0) {
            return null;
        }
        $bearer = trim(substr($authHeader, 7));
        if ($bearer === '') {
            return null;
        }
        $parts = explode('|', $bearer, 2);
        $rawToken = count($parts) === 2 ? $parts[1] : $bearer;
        $hashed = hash('sha256', $rawToken);

        $stmt = $this->pdo->prepare("
            SELECT a.*, COALESCE(t.is_active, 1) AS tenant_is_active
            FROM personal_access_tokens pat
            JOIN agents a ON a.id = pat.tokenable_id
            JOIN tenants t ON t.id = a.tenant_id
            WHERE pat.token = ?
            LIMIT 1
        ");
        $stmt->execute([$hashed]);
        $agent = $stmt->fetch();
        if ($agent) {
            return ((int) ($agent['tenant_is_active'] ?? 1) === 1) ? $agent : null;
        }

        $stmtFallback = $this->pdo->prepare("
            SELECT a.*, COALESCE(t.is_active, 1) AS tenant_is_active
            FROM agents a
            JOIN tenants t ON t.id = a.tenant_id
            WHERE a.api_token = ?
            LIMIT 1
        ");
        $stmtFallback->execute([$hashed]);
        $fallback = $stmtFallback->fetch();
        return ($fallback && (int) ($fallback['tenant_is_active'] ?? 1) === 1) ? $fallback : null;
    }

    public function apiBatchSync(array $agent, array $payload): array
    {
        $calls = $payload['calls'] ?? null;
        if (!is_array($calls)) {
            return [422, ['message' => 'calls array is required']];
        }

        $tenantId = (int) $agent['tenant_id'];
        $agentId = (int) $agent['id'];
        $now = gmdate('Y-m-d H:i:s');
        $syncedHashes = [];
        $syncedItemsForWebhook = [];
        $newlyInsertedCalls = [];

        foreach ($calls as $item) {
            $syncHash = trim((string) ($item['sync_hash'] ?? ''));
            $clientPhone = trim((string) ($item['phone_number'] ?? ''));
            if ($syncHash === '' || $clientPhone === '') {
                continue;
            }
            $normalizedPhone = !empty($item['normalized_number'])
                ? trim((string) $item['normalized_number'])
                : self::normalizePhone($clientPhone);
            $callType = strtoupper(trim((string) ($item['call_type'] ?? 'INCOMING')));
            $durationSeconds = max(0, (int) ($item['duration_seconds'] ?? 0));
            $callTimestamp = (int) ($item['call_timestamp'] ?? (time() * 1000));
            $simSlotIndex = (int) ($item['sim_slot_index'] ?? 0);
            $simSlotLabel = trim((string) ($item['sim_slot_label'] ?? 'SIM 1'));

            $isConnected = ($durationSeconds > 0) || ($callType === 'OUTGOING');
            $isResolved = $isConnected ? 1 : (!empty($item['is_resolved']) ? 1 : 0);

            if ($isResolved === 0 && in_array($callType, ['MISSED', 'REJECTED'], true)) {
                $checkLater = $this->pdo->prepare("
                    SELECT 1 FROM call_logs
                    WHERE tenant_id = ?
                      AND (client_phone = ? OR normalized_phone = ?)
                      AND call_timestamp >= ?
                      AND (duration_seconds > 0 OR call_type = 'OUTGOING')
                    LIMIT 1
                ");
                $checkLater->execute([$tenantId, $clientPhone, $normalizedPhone, $callTimestamp]);
                if ($checkLater->fetchColumn()) {
                    $isResolved = 1;
                }
            }

            // Strict multi-tenant isolation: never allow one tenant to overwrite another tenant's sync_hash!
            $existingStmt = $this->pdo->prepare("SELECT id, tenant_id FROM call_logs WHERE sync_hash = ? LIMIT 1");
            $existingStmt->execute([$syncHash]);
            $existingRow = $existingStmt->fetch();
            $existingId = false;

            if ($existingRow) {
                if ((int) $existingRow['tenant_id'] === $tenantId) {
                    $existingId = (int) $existingRow['id'];
                } else {
                    // Collision across different tenants: namespace hash for this tenant safely
                    $syncHash = 't' . $tenantId . '_' . $syncHash;
                    $existingStmt->execute([$syncHash]);
                    $scopedRow = $existingStmt->fetch();
                    if ($scopedRow && (int) $scopedRow['tenant_id'] === $tenantId) {
                        $existingId = (int) $scopedRow['id'];
                    }
                }
            }

            if ($existingId) {
                $this->pdo->prepare("
                    UPDATE call_logs
                    SET agent_id = ?, client_phone = ?, normalized_phone = ?, contact_name = ?,
                        call_type = ?, duration_seconds = ?, call_timestamp = ?, sim_slot_index = ?, sim_slot_label = ?,
                        is_resolved = ?, disposition_tag = ?, note = ?, follow_up_timestamp = ?,
                        local_recording_uri = COALESCE(NULLIF(?, ''), local_recording_uri),
                        cloud_recording_url = COALESCE(NULLIF(?, ''), cloud_recording_url),
                        updated_at = ?
                    WHERE id = ? AND tenant_id = ?
                ")->execute([
                    $agentId,
                    $clientPhone,
                    $normalizedPhone,
                    $item['contact_name'] ?? null,
                    $callType,
                    $durationSeconds,
                    $callTimestamp,
                    $simSlotIndex,
                    $simSlotLabel,
                    $isResolved,
                    $item['disposition_tag'] ?? null,
                    $item['note'] ?? null,
                    $item['follow_up_timestamp'] ?? null,
                    $item['local_recording_uri'] ?? null,
                    $item['cloud_recording_url'] ?? null,
                    $now,
                    $existingId,
                    $tenantId,
                ]);
                $callLogId = (int) $existingId;
            } else {
                $this->pdo->prepare("
                    INSERT INTO call_logs (
                        tenant_id, agent_id, sync_hash, client_phone, normalized_phone, contact_name,
                        call_type, duration_seconds, call_timestamp, sim_slot_index, sim_slot_label,
                        is_resolved, disposition_tag, note, follow_up_timestamp,
                        local_recording_uri, cloud_recording_url, created_at, updated_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $tenantId,
                    $agentId,
                    $syncHash,
                    $clientPhone,
                    $normalizedPhone,
                    $item['contact_name'] ?? null,
                    $callType,
                    $durationSeconds,
                    $callTimestamp,
                    $simSlotIndex,
                    $simSlotLabel,
                    $isResolved,
                    $item['disposition_tag'] ?? null,
                    $item['note'] ?? null,
                    $item['follow_up_timestamp'] ?? null,
                    $item['local_recording_uri'] ?? null,
                    $item['cloud_recording_url'] ?? null,
                    $now,
                    $now,
                ]);
                $callLogId = (int) $this->pdo->lastInsertId();
                $newlyInsertedCalls[] = [
                    'call_log_id' => $callLogId,
                    'sync_hash' => $syncHash,
                    'client_phone' => $clientPhone,
                    'normalized_phone' => $normalizedPhone,
                    'contact_name' => $item['contact_name'] ?? null,
                    'call_type' => $callType,
                    'duration_seconds' => $durationSeconds,
                    'call_timestamp' => $callTimestamp,
                ];
            }

            if (!empty($item['note']) || !empty($item['disposition_tag']) || !empty($item['follow_up_timestamp'])) {
                $this->pdo->prepare("DELETE FROM call_notes WHERE call_log_id = ?")->execute([$callLogId]);
                $this->pdo->prepare("
                    INSERT INTO call_notes (tenant_id, call_log_id, sync_hash, note_text, disposition_tag, follow_up_timestamp, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $tenantId,
                    $callLogId,
                    $syncHash,
                    $item['note'] ?? null,
                    $item['disposition_tag'] ?? null,
                    $item['follow_up_timestamp'] ?? null,
                    $now,
                    $now,
                ]);
            }

            if ($isConnected) {
                $this->pdo->prepare("
                    UPDATE call_logs
                    SET is_resolved = 1, updated_at = ?
                    WHERE tenant_id = ?
                      AND call_type IN ('MISSED', 'REJECTED')
                      AND is_resolved = 0
                      AND call_timestamp <= ?
                      AND (client_phone = ? OR normalized_phone = ?)
                ")->execute([$now, $tenantId, $callTimestamp, $clientPhone, $normalizedPhone]);
            }

            $syncedHashes[] = $syncHash;
            $syncedItemsForWebhook[] = [
                'sync_hash' => $syncHash,
                'phone_number' => $clientPhone,
                'contact_name' => $item['contact_name'] ?? null,
                'call_type' => $callType,
                'duration_seconds' => $durationSeconds,
                'call_timestamp' => $callTimestamp,
                'disposition_tag' => $item['disposition_tag'] ?? null,
                'note' => $item['note'] ?? null,
                'agent_name' => $agent['name'] ?? 'Agent',
            ];
        }

        $backupType = strtoupper(trim((string) ($payload['backup_type'] ?? 'LIVE')));
        if ($backupType === 'NIGHTLY_2AM') {
            $this->pdo->prepare("UPDATE agents SET last_sync_at = ?, last_nightly_backup_at = ?, updated_at = ? WHERE id = ?")
                ->execute([$now, $now, $now, $agentId]);
            $cntStmt = $this->pdo->prepare("SELECT COUNT(*) FROM call_logs WHERE tenant_id = ? AND agent_id = ?");
            $cntStmt->execute([$tenantId, $agentId]);
            $totalArchived = (int) $cntStmt->fetchColumn();
            $this->pdo->prepare("
                INSERT INTO call_backups (tenant_id, agent_id, backup_type, calls_uploaded, total_archived_calls, backed_up_at)
                VALUES (?, ?, 'NIGHTLY_2AM', ?, ?, ?)
            ")->execute([$tenantId, $agentId, count($syncedHashes), $totalArchived, $now]);
        } else {
            $this->pdo->prepare("UPDATE agents SET last_sync_at = ?, updated_at = ? WHERE id = ?")
                ->execute([$now, $now, $agentId]);
        }

        $autoFollowupSummary = ['queued_leads' => 0, 'sms_sent' => 0, 'sms_failed' => 0, 'sms_skipped_cooldown' => 0];
        if ($backupType !== 'NIGHTLY_2AM' && !empty($newlyInsertedCalls) && function_exists('oasisProcessCallAutoFollowUps')) {
            $autoFollowupSummary = oasisProcessCallAutoFollowUps($this->pdo, $agent, $newlyInsertedCalls);
        }

        if (!empty($syncedItemsForWebhook)) {
            $this->dispatchWebhooks($tenantId, 'call.synced', [
                'agent_id' => $agentId,
                'synced_count' => count($syncedItemsForWebhook),
                'calls' => array_slice($syncedItemsForWebhook, 0, 25),
            ]);
        }

        return [200, [
            'status' => 'ok',
            'synced_count' => count($syncedHashes),
            'synced_hashes' => $syncedHashes,
            'auto_followups' => $autoFollowupSummary,
        ]];
    }

    public function apiAssignedLeads(array $agent): array
    {
        $stmt = $this->pdo->prepare("
            SELECT id, external_ref, name, phone_number, normalized_phone, stage, notes, assigned_campaign, next_followup_at
            FROM leads
            WHERE tenant_id = ? AND (agent_id = ? OR agent_id IS NULL)
            ORDER BY id DESC
        ");
        $stmt->execute([(int) $agent['tenant_id'], (int) $agent['id']]);
        $rows = $stmt->fetchAll();

        $leads = array_map(fn (array $r) => [
            'id' => (int) $r['id'],
            'external_ref' => $r['external_ref'],
            'name' => $r['name'],
            'phone_number' => $r['phone_number'],
            'normalized_phone' => $r['normalized_phone'],
            'stage' => $r['stage'],
            'notes' => $r['notes'],
            'assigned_campaign' => $r['assigned_campaign'],
            'next_followup_at' => $r['next_followup_at'] !== null ? (int) $r['next_followup_at'] : null,
        ], $rows);

        return [200, [
            'status' => 'ok',
            'leads' => $leads,
        ]];
    }

    /**
     * Permanently archives a matched call recording audio file uploaded by a paired Android phone.
     * Validates extension whitelist & 25MB limit and attaches tenant-scoped playback URL to call_logs.
     */
    public function apiUploadRecording(array $agent, string $syncHash, string $originalName, string $binaryBytes): array
    {
        $tenantId = (int) $agent['tenant_id'];
        $cleanHash = trim($syncHash);
        if ($cleanHash === '' || $binaryBytes === '') {
            return [422, ['status' => 'error', 'message' => 'sync_hash and audio payload are required.']];
        }
        if (strlen($binaryBytes) > 25 * 1024 * 1024) {
            return [413, ['status' => 'error', 'message' => 'Recording file exceeds 25 MB limit.']];
        }

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowedExt = ['m4a', 'mp3', 'amr', 'aac', 'wav', 'ogg', '3gp'];
        if (!in_array($ext, $allowedExt, true)) {
            $ext = 'm4a';
        }

        $stmt = $this->pdo->prepare("SELECT id, sync_hash FROM call_logs WHERE tenant_id = ? AND (sync_hash = ? OR sync_hash = ?) LIMIT 1");
        $stmt->execute([$tenantId, $cleanHash, 't' . $tenantId . '_' . $cleanHash]);
        $callRow = $stmt->fetch();
        if (!$callRow) {
            return [404, ['status' => 'error', 'message' => 'Matching call record not found for this tenant.']];
        }

        $storageRoot = dirname($this->dbPath) . DIRECTORY_SEPARATOR . 'recordings' . DIRECTORY_SEPARATOR . 'tenant_' . $tenantId;
        if (!is_dir($storageRoot)) {
            mkdir($storageRoot, 0775, true);
        }

        $safeBase = 'rec_' . (int) $callRow['id'] . '_' . substr(hash('sha256', $cleanHash . $tenantId), 0, 12);
        $safeFileName = $safeBase . '.' . $ext;
        $fullPath = $storageRoot . DIRECTORY_SEPARATOR . $safeFileName;
        if (file_put_contents($fullPath, $binaryBytes) === false) {
            return [500, ['status' => 'error', 'message' => 'Failed to store recording file on server.']];
        }

        // If uploaded audio is AMR / 3GP (e.g. Cube ACR default), transcode to browser-universal MP3 when ffmpeg is available
        if (in_array($ext, ['amr', '3gp'], true) && function_exists('exec')) {
            $mp3Path = $storageRoot . DIRECTORY_SEPARATOR . $safeBase . '.mp3';
            $cmd = 'ffmpeg -y -loglevel error -i ' . escapeshellarg($fullPath) . ' -acodec libmp3lame -b:a 64k ' . escapeshellarg($mp3Path) . ' 2>&1';
            $out = [];
            $code = 1;
            @exec($cmd, $out, $code);
            if ($code === 0 && is_file($mp3Path) && filesize($mp3Path) > 0) {
                @unlink($fullPath);
                $fullPath = $mp3Path;
                $ext = 'mp3';
            }
        }

        $playbackUrl = '/recordings/' . (int) $callRow['id'];
        $this->pdo->prepare("UPDATE call_logs SET cloud_recording_url = ?, updated_at = ? WHERE id = ? AND tenant_id = ?")
            ->execute([$playbackUrl, gmdate('Y-m-d H:i:s'), (int) $callRow['id'], $tenantId]);

        return [200, [
            'status' => 'ok',
            'call_id' => (int) $callRow['id'],
            'cloud_recording_url' => $playbackUrl,
            'format' => $ext,
            'bytes' => (int) (@filesize($fullPath) ?: strlen($binaryBytes)),
        ]];
    }
}
