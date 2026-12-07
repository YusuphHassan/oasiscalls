<?php

declare(strict_types=1);

/**
 * Oasis Calls Core Security Module
 * - Strict HTTP Security Headers (HSTS, X-Frame-Options, nosniff, Referrer-Policy, Permissions-Policy)
 * - SQLite-backed Brute-Force Rate Limiting (/login, /register, /api/v1/agent/pair, /api/v1/external/*)
 * - Outbound Webhook SSRF Protection (blocks loopback, RFC1918 private, link-local & cloud metadata IPs)
 * - CSV Formula Injection Neutralization
 * - API Key Masking & Client IP Resolution
 */

function oasisIsHttpsRequest(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        return true;
    }
    if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    return false;
}

function oasisSendSecurityHeaders(): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header('X-XSS-Protection: 0');
    header('Cross-Origin-Opener-Policy: same-origin');
    if (oasisIsHttpsRequest()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

function oasisClientIp(): string
{
    $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    if ($forwarded !== '') {
        $parts = explode(',', $forwarded);
        $candidate = trim((string) ($parts[0] ?? ''));
        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            return $candidate;
        }
    }
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '127.0.0.1';
}

/**
 * Sliding-window SQLite rate limiter.
 * Returns ['allowed' => bool, 'remaining' => int, 'retry_after' => int].
 */
function oasisCheckRateLimit(PDO $pdo, string $bucket, int $maxAttempts, int $windowSeconds, bool $consume = true): array
{
    $now = time();
    $windowStart = $now - $windowSeconds;
    $key = hash('sha256', $bucket);

    try {
        // Periodic lightweight pruning (~5% of requests)
        if (random_int(1, 20) === 1) {
            $pdo->prepare("DELETE FROM security_rate_limits WHERE hit_at < ?")->execute([$now - 86400]);
        }

        $stmt = $pdo->prepare("
            SELECT COUNT(*) AS cnt, MIN(hit_at) AS oldest
            FROM security_rate_limits
            WHERE bucket_hash = ? AND hit_at >= ?
        ");
        $stmt->execute([$key, $windowStart]);
        $row = $stmt->fetch() ?: ['cnt' => 0, 'oldest' => $now];
        $count = (int) ($row['cnt'] ?? 0);

        if ($count >= $maxAttempts) {
            $oldest = (int) ($row['oldest'] ?? $now);
            $retryAfter = max(1, ($oldest + $windowSeconds) - $now);
            return [
                'allowed' => false,
                'remaining' => 0,
                'retry_after' => $retryAfter,
            ];
        }

        if ($consume) {
            $pdo->prepare("INSERT INTO security_rate_limits (bucket_hash, hit_at) VALUES (?, ?)")
                ->execute([$key, $now]);
            $count++;
        }

        return [
            'allowed' => true,
            'remaining' => max(0, $maxAttempts - $count),
            'retry_after' => 0,
        ];
    } catch (\Throwable $e) {
        // Never crash the app if rate-limit table is transiently locked
        return ['allowed' => true, 'remaining' => $maxAttempts, 'retry_after' => 0];
    }
}

function oasisClearRateLimit(PDO $pdo, string $bucket): void
{
    try {
        $pdo->prepare("DELETE FROM security_rate_limits WHERE bucket_hash = ?")
            ->execute([hash('sha256', $bucket)]);
    } catch (\Throwable $e) {
    }
}

/**
 * Validates that an outbound webhook URL is safe from SSRF (public HTTPS/HTTP host only;
 * blocks localhost, loopback, RFC1918 private IPs, link-local/cloud metadata 169.254.169.254, IPv6 private).
 * Returns ['ok' => bool, 'error' => ?string].
 */
function oasisValidatePublicWebhookUrl(string $url): array
{
    $url = trim($url);
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        return ['ok' => false, 'error' => 'Invalid webhook URL format.'];
    }

    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

    if (!in_array($scheme, ['https', 'http'], true)) {
        return ['ok' => false, 'error' => 'Webhook URL must use https:// (or http://).'];
    }
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
        return ['ok' => false, 'error' => 'Webhook URL cannot target localhost or internal hostnames.'];
    }

    // Collect IPv4 & IPv6 addresses to validate
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;
    } else {
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (!empty($rec['ipv6'])) {
                        $ips[] = (string) $rec['ipv6'];
                    }
                }
            }
        }
    }

    if (empty($ips)) {
        return ['ok' => false, 'error' => 'Could not resolve webhook hostname to a public IP address.'];
    }

    foreach ($ips as $ip) {
        $isPublic = filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );
        if ($isPublic === false) {
            return ['ok' => false, 'error' => 'Webhook URL resolves to a restricted/private IP address and was blocked for security.'];
        }
    }

    return ['ok' => true, 'error' => null];
}

/**
 * Neutralize Excel/Sheets CSV Formula Injection (=, +, -, @, tab, CR prefixes).
 */
function oasisCsvSafeCell(mixed $value): string
{
    $str = (string) ($value ?? '');
    if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $str;
    }
    return $str;
}

/**
 * Mask a secret API key so only prefix + last 4 characters are stored/shown after initial creation.
 */
function oasisMaskApiKey(string $rawKey): string
{
    $clean = trim($rawKey);
    $len = strlen($clean);
    if ($len <= 14) {
        return str_repeat('•', max(8, $len));
    }
    return substr($clean, 0, 12) . '••••••••' . substr($clean, -4);
}
