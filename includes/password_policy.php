<?php
// includes/password_policy.php
// Central password policy for HI-POWER.
//
// Policy summary
//   - Minimum 8 characters (12-16 recommended)
//   - Must contain lowercase, uppercase, number and symbol
//   - ASCII keyboard characters only (no emojis / non-English characters / spaces)
//   - Passwords expire every 180 days
//   - The last 5 passwords cannot be reused
//   - 5 failed logins within 15 minutes temporarily lock the account

if (!defined('HP_PASSWORD_MIN_LENGTH'))         define('HP_PASSWORD_MIN_LENGTH', 8);
if (!defined('HP_PASSWORD_RECOMMENDED_LENGTH')) define('HP_PASSWORD_RECOMMENDED_LENGTH', 12);
if (!defined('HP_PASSWORD_MAX_LENGTH'))         define('HP_PASSWORD_MAX_LENGTH', 128);
if (!defined('HP_PASSWORD_HISTORY_LIMIT'))      define('HP_PASSWORD_HISTORY_LIMIT', 5);
if (!defined('HP_PASSWORD_MAX_AGE_DAYS'))       define('HP_PASSWORD_MAX_AGE_DAYS', 180);
if (!defined('HP_PASSWORD_LOCKOUT_ATTEMPTS'))   define('HP_PASSWORD_LOCKOUT_ATTEMPTS', 5);
if (!defined('HP_PASSWORD_LOCKOUT_MINUTES'))    define('HP_PASSWORD_LOCKOUT_MINUTES', 15);

if (!function_exists('hp_password_validate')) {
    /**
     * Validate a plain-text password against the policy.
     *
     * @return array{ok: bool, errors: string[]}
     */
    function hp_password_validate(string $password): array
    {
        $errors = [];
        $length = strlen($password);

        if ($length < HP_PASSWORD_MIN_LENGTH) {
            $errors[] = 'Use at least ' . HP_PASSWORD_MIN_LENGTH . ' characters.';
        }
        if ($length > HP_PASSWORD_MAX_LENGTH) {
            $errors[] = 'Use no more than ' . HP_PASSWORD_MAX_LENGTH . ' characters.';
        }

        // Printable ASCII only: blocks emojis, accented/non-English letters and spaces.
        if ($password !== '' && !preg_match('/^[\x21-\x7E]+$/', $password)) {
            $errors[] = 'Use only letters, numbers and standard keyboard symbols. Emojis, spaces and non-English characters are not allowed.';
        }
        if (!preg_match('/[a-z]/', $password)) {
            $errors[] = 'Add at least one lowercase letter.';
        }
        if (!preg_match('/[A-Z]/', $password)) {
            $errors[] = 'Add at least one uppercase letter.';
        }
        if (!preg_match('/[0-9]/', $password)) {
            $errors[] = 'Add at least one number.';
        }
        if (!preg_match('/[^A-Za-z0-9]/', $password)) {
            $errors[] = 'Add at least one symbol (for example ! @ # $ %).';
        }

        return ['ok' => empty($errors), 'errors' => $errors];
    }
}

if (!function_exists('hp_password_ensure_schema')) {
    /**
     * Best-effort schema setup for history + expiry tracking. Never throws.
     */
    function hp_password_ensure_schema(PDO $pdo): void
    {
        static $ready = false;
        if ($ready) {
            return;
        }

        try {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS PasswordHistory (
                    history_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    user_id INT UNSIGNED NOT NULL,
                    password_hash VARCHAR(255) NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (history_id),
                    KEY idx_password_history_user (user_id, history_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );

            $hasColumn = false;
            try {
                $col = $pdo->query("SHOW COLUMNS FROM Users LIKE 'password_changed_at'");
                $hasColumn = (bool) $col->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {
                // If we cannot inspect the table, skip the ALTER to avoid loops.
                $hasColumn = true;
            }

            if (!$hasColumn) {
                $pdo->exec("ALTER TABLE Users ADD COLUMN password_changed_at DATETIME NULL");

                // Existing accounts get a full grace window on migration instead
                // of being forced to reset the moment the column is added.
                $pdo->exec("UPDATE Users SET password_changed_at = NOW() WHERE password_changed_at IS NULL");
            }

            $ready = true;
        } catch (Throwable $e) {
            @error_log('Password policy schema setup failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('hp_password_record')) {
    /**
     * Store a password hash in history and keep only the newest N entries.
     */
    function hp_password_record(PDO $pdo, int $userId, string $hash): void
    {
        if ($userId <= 0 || $hash === '') {
            return;
        }

        hp_password_ensure_schema($pdo);

        try {
            $stmt = $pdo->prepare(
                "INSERT INTO PasswordHistory (user_id, password_hash, created_at) VALUES (?, ?, NOW())"
            );
            $stmt->execute([$userId, $hash]);

            $limit = (int) HP_PASSWORD_HISTORY_LIMIT;
            $pdo->prepare(
                "DELETE FROM PasswordHistory
                 WHERE user_id = ?
                   AND history_id NOT IN (
                       SELECT history_id FROM (
                           SELECT history_id FROM PasswordHistory
                           WHERE user_id = ? ORDER BY history_id DESC LIMIT {$limit}
                       ) AS keep_rows
                   )"
            )->execute([$userId, $userId]);
        } catch (Throwable $e) {
            @error_log('Password history write failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('hp_password_history_count')) {
    /**
     * Number of stored password hashes for a user (used to seed legacy accounts).
     */
    function hp_password_history_count(PDO $pdo, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        hp_password_ensure_schema($pdo);

        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM PasswordHistory WHERE user_id = ?");
            $stmt->execute([$userId]);
            return (int) $stmt->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('hp_password_reused')) {
    /**
     * True when the candidate password matches one of the last N passwords.
     */
    function hp_password_reused(PDO $pdo, int $userId, string $plainPassword): bool
    {
        if ($userId <= 0 || $plainPassword === '') {
            return false;
        }

        hp_password_ensure_schema($pdo);

        try {
            $limit = (int) HP_PASSWORD_HISTORY_LIMIT;
            $stmt = $pdo->prepare(
                "SELECT password_hash FROM PasswordHistory
                 WHERE user_id = ? ORDER BY history_id DESC LIMIT {$limit}"
            );
            $stmt->execute([$userId]);

            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $hash = (string) ($row['password_hash'] ?? '');
                if ($hash !== '' && password_verify($plainPassword, $hash)) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            @error_log('Password history check failed: ' . $e->getMessage());
        }

        return false;
    }
}

if (!function_exists('hp_password_mark_changed')) {
    /**
     * Set the password change timestamp used by the expiry rule.
     */
    function hp_password_mark_changed(PDO $pdo, int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        hp_password_ensure_schema($pdo);

        try {
            $pdo->prepare("UPDATE Users SET password_changed_at = NOW() WHERE user_id = ?")
                ->execute([$userId]);
        } catch (Throwable $e) {
            @error_log('Password change timestamp update failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('hp_password_expiration')) {
    /**
     * Work out whether a password has expired.
     *
     * @return array{expired: bool, days: int, days_left: ?int, changed_at: ?string}
     */
    function hp_password_expiration(?string $changedAt, ?string $createdAt = null): array
    {
        $stamp = trim((string) ($changedAt ?: $createdAt));
        if ($stamp === '') {
            return ['expired' => false, 'days' => 0, 'days_left' => null, 'changed_at' => null];
        }

        $ts = strtotime($stamp);
        if ($ts === false) {
            return ['expired' => false, 'days' => 0, 'days_left' => null, 'changed_at' => null];
        }

        $days     = (int) floor((time() - $ts) / 86400);
        $daysLeft = (int) HP_PASSWORD_MAX_AGE_DAYS - $days;

        return [
            'expired'    => $days >= HP_PASSWORD_MAX_AGE_DAYS,
            'days'       => $days,
            'days_left'  => $daysLeft,
            'changed_at' => $stamp,
        ];
    }
}

if (!function_exists('hp_password_policy_lines')) {
    /**
     * Human-readable policy checklist for the UI.
     *
     * @return string[]
     */
    function hp_password_policy_lines(): array
    {
        return [
            'At least ' . HP_PASSWORD_MIN_LENGTH . ' characters (' . HP_PASSWORD_RECOMMENDED_LENGTH . '–16 recommended)',
            'Uppercase and lowercase letters',
            'At least one number',
            'At least one symbol (! @ # $ %)',
            'No emojis, spaces or non-English characters',
        ];
    }
}
