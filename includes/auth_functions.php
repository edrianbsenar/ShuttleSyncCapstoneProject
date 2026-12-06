<?php
// includes/auth_functions.php
// Small shared helpers for the public authentication screens.

require_once __DIR__ . '/session_boot.php';

if (!function_exists('hp_auth_base_url')) {
    function hp_auth_base_url(): string
    {
        try {
            $configured = trim((string) Config::get('APP_URL', ''));
        } catch (Throwable $e) {
            $configured = '';
        }

        if ($configured !== '') {
            $configured = rtrim($configured, '/');

            // Google (and most OAuth providers) require https for real hosts.
            $host = (string) (parse_url($configured, PHP_URL_HOST) ?? '');
            $is_local = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
            if (!$is_local && stripos($configured, 'http://') === 0) {
                $configured = 'https://' . substr($configured, 7);
            }

            return $configured;
        }

        // Behind Cloudflare / a reverse proxy the origin may see plain HTTP.
        // Trust the proxy headers so the OAuth redirect uses https.
        $forwarded_proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        $cf_visitor      = (string) ($_SERVER['HTTP_CF_VISITOR'] ?? '');
        $cf_https        = str_contains(strtolower($cf_visitor), '"scheme":"https"');

        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || $forwarded_proto === 'https'
            || $cf_https
            || (($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '') === 'on');

        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

        return ($https ? 'https' : 'http') . '://' . $host;
    }
}

if (!function_exists('hp_auth_dashboard_url')) {
    function hp_auth_dashboard_url(): string
    {
        $role = $_SESSION['role'] ?? '';
        return in_array($role, ['Admin', 'Head Manager', 'SuperAdmin'], true)
            ? '/admin/dashboard'
            : '/playerdashboard';
    }
}

if (!function_exists('hp_auth_redirect')) {
    function hp_auth_redirect(string $url): void
    {
        header('Location: ' . $url);
        exit;
    }
}

if (!function_exists('hp_auth_require_guest')) {
    function hp_auth_require_guest(): void
    {
        if (!empty($_SESSION['logged_in'])) {
            hp_auth_redirect(hp_auth_dashboard_url());
        }
    }
}

if (!function_exists('hp_auth_client_ip')) {
    function hp_auth_client_ip(): string
    {
        // When the site is behind Cloudflare, CF-Connecting-IP is the real client.
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
        return substr((string) $ip, 0, 45);
    }
}

if (!function_exists('hp_auth_log')) {
    /**
     * Record a login/registration event. Creates the AuthLogs table on first use
     * and never lets a logging failure break the auth flow.
     */
    function hp_auth_log(PDO $pdo, string $event, bool $success, ?int $userId = null, string $email = ''): void
    {
        static $tableReady = false;

        try {
            if (!$tableReady) {
                $pdo->exec(
                    "CREATE TABLE IF NOT EXISTS AuthLogs (
                        log_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        user_id INT UNSIGNED NULL,
                        email VARCHAR(190) NOT NULL DEFAULT '',
                        event VARCHAR(32) NOT NULL,
                        success TINYINT(1) NOT NULL DEFAULT 0,
                        ip_address VARCHAR(45) NOT NULL DEFAULT '',
                        user_agent VARCHAR(255) NOT NULL DEFAULT '',
                        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (log_id),
                        KEY idx_authlogs_email (email),
                        KEY idx_authlogs_ip (ip_address),
                        KEY idx_authlogs_created (created_at)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
                );
                $tableReady = true;
            }

            $stmt = $pdo->prepare(
                "INSERT INTO AuthLogs (user_id, email, event, success, ip_address, user_agent, created_at)
                 VALUES (:user_id, :email, :event, :success, :ip, :ua, NOW())"
            );
            $stmt->execute([
                ':user_id' => $userId,
                ':email'   => substr($email, 0, 190),
                ':event'   => substr($event, 0, 32),
                ':success' => $success ? 1 : 0,
                ':ip'      => hp_auth_client_ip(),
                ':ua'      => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            ]);
        } catch (Throwable $e) {
            @error_log('AuthLog write failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('hp_auth_recent_failures')) {
    /**
     * Count failed auth events for this email/IP inside the throttle window.
     */
    function hp_auth_recent_failures(PDO $pdo, string $email, int $windowSeconds = 900): int
    {
        try {
            $windowSeconds = max(1, $windowSeconds);
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM AuthLogs
                 WHERE success = 0
                   AND event IN ('login_failed', 'register_failed')
                   AND (email = :email OR ip_address = :ip)
                   AND created_at >= (NOW() - INTERVAL {$windowSeconds} SECOND)"
            );
            $stmt->execute([
                ':email' => $email,
                ':ip'    => hp_auth_client_ip(),
            ]);
            return (int) $stmt->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('hp_auth_start_session')) {
    /**
     * Establish the app session for a verified user.
     *
     * @param array<string, mixed> $user Row from Users.
     */
    function hp_auth_start_session(array $user, bool $remember = false): void
    {
        session_regenerate_id(true);

        $_SESSION['user_id']     = (int) $user['user_id'];
        $_SESSION['full_name']   = (string) ($user['full_name'] ?? '');
        $_SESSION['email']       = (string) ($user['email'] ?? '');
        $_SESSION['role']        = (string) ($user['role'] ?? 'Player');
        $_SESSION['skill_level'] = (string) ($user['skill_level'] ?? 'Beginner');
        $_SESSION['logged_in']   = true;
        $_SESSION['last_activity'] = time();
        $_SESSION['login_time']    = time();

        // Rotate the CSRF token on privilege escalation.
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        if ($remember) {
            $_SESSION['remember_me'] = true;
            $params = session_get_cookie_params();
            setcookie(session_name(), session_id(), [
                'expires'  => time() + SESSION_REMEMBER_SECONDS,
                'path'     => $params['path'] ?: '/',
                'domain'   => $params['domain'] ?: '',
                'secure'   => (bool) ($params['secure'] ?? false),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }
}
