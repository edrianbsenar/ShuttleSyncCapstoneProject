<?php
/**
 * Terms & conditions acceptance helper.
 * Store explicit acceptance only when the user submits a payment with agreement checked.
 */

if (!defined('HP_TERMS_VERSION')) {
    define('HP_TERMS_VERSION', '2026-05-28');
}

if (!function_exists('hp_terms_ensure_schema')) {
    function hp_terms_ensure_schema(PDO $pdo): void {
        static $done = false;
        if ($done) return;
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS terms_acceptances (
                acceptance_id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                context_type VARCHAR(30) NOT NULL,
                context_ref VARCHAR(64) NULL,
                terms_version VARCHAR(30) NOT NULL,
                accepted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                ip_address VARCHAR(64) NULL,
                user_agent VARCHAR(255) NULL,
                payment_id INT NULL,
                booking_id INT NULL,
                order_id INT NULL,
                INDEX idx_terms_user (user_id),
                INDEX idx_terms_context (context_type, context_ref)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) { error_log('terms_acceptances ensure failed: ' . $e->getMessage()); }

        $cols = [
            'Bookings' => ['terms_acceptance_id' => "ALTER TABLE Bookings ADD COLUMN terms_acceptance_id INT NULL"],
            'payments' => ['terms_acceptance_id' => "ALTER TABLE payments ADD COLUMN terms_acceptance_id INT NULL"],
            'Orders'   => ['terms_acceptance_id' => "ALTER TABLE Orders ADD COLUMN terms_acceptance_id INT NULL"],
        ];
        foreach ($cols as $table => $defs) {
            foreach ($defs as $col => $sql) {
                try {
                    if (!$pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($col))->fetch()) {
                        $pdo->exec($sql);
                    }
                } catch (Throwable $e) { /* ignore missing table/column permission */ }
            }
        }
        $done = true;
    }
}

if (!function_exists('hp_terms_current_version')) {
    function hp_terms_current_version(): string {
        return HP_TERMS_VERSION;
    }
}

if (!function_exists('hp_terms_items')) {
    function hp_terms_items(): array {
        return [
            'Reservation cancellations/refunds: if you cancel after a reservation has started, only the unused remaining time may be refunded. Used time is not refundable. Any applicable cancellation fee/deduction will be shown before confirmation.',
            'Refunds are reviewed by admin and processed manually after approval. Approved eligible refunds are calculated from the original payment minus used time and any policy deductions.',
            'Shop pickup orders: when your order is marked Ready for Pickup, you have 24 hours to collect it. Uncollected pickup orders may be automatically cancelled after 24 hours and stock will be restored.',
            'No-show/late pickup does not guarantee product availability after automatic cancellation. Please contact HI-POWER before the deadline if you need help.',
            'By continuing with payment, you confirm the booking/order details are correct and you agree to these HI-POWER Terms & Conditions.',
        ];
    }
}

if (!function_exists('hp_terms_acceptance_text')) {
    function hp_terms_acceptance_text(): string {
        return 'I have read and agree to the HI-POWER Terms & Conditions, including the cancellation/refund and pickup policy.';
    }
}

if (!function_exists('hp_record_terms_acceptance')) {
    function hp_record_terms_acceptance(PDO $pdo, array $data): int {
        hp_terms_ensure_schema($pdo);
        $stmt = $pdo->prepare("INSERT INTO terms_acceptances
            (user_id, context_type, context_ref, terms_version, accepted_at, ip_address, user_agent, payment_id, booking_id, order_id)
            VALUES (?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?)");
        $stmt->execute([
            (int)$data['user_id'],
            substr((string)($data['context_type'] ?? 'payment'), 0, 30),
            isset($data['context_ref']) ? substr((string)$data['context_ref'], 0, 64) : null,
            substr((string)($data['terms_version'] ?? hp_terms_current_version()), 0, 30),
            substr((string)($data['ip_address'] ?? ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 64),
            substr((string)($data['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255),
            !empty($data['payment_id']) ? (int)$data['payment_id'] : null,
            !empty($data['booking_id']) ? (int)$data['booking_id'] : null,
            !empty($data['order_id']) ? (int)$data['order_id'] : null,
        ]);
        $id = (int)$pdo->lastInsertId();

        // Attach to known records when available.
        if (!empty($data['payment_id'])) {
            try { $pdo->prepare("UPDATE payments SET terms_acceptance_id=? WHERE payment_id=? AND (terms_acceptance_id IS NULL OR terms_acceptance_id=0)")->execute([$id, (int)$data['payment_id']]); } catch (Throwable $e) {}
        }
        if (!empty($data['booking_id'])) {
            try { $pdo->prepare("UPDATE Bookings SET terms_acceptance_id=? WHERE booking_id=? AND (terms_acceptance_id IS NULL OR terms_acceptance_id=0)")->execute([$id, (int)$data['booking_id']]); } catch (Throwable $e) {}
        }
        if (!empty($data['order_id'])) {
            try { $pdo->prepare("UPDATE Orders SET terms_acceptance_id=? WHERE order_id=? AND (terms_acceptance_id IS NULL OR terms_acceptance_id=0)")->execute([$id, (int)$data['order_id']]); } catch (Throwable $e) {}
        }
        return $id;
    }
}

if (!function_exists('hp_require_terms_acceptance')) {
    function hp_require_terms_acceptance($postedValue, string $postedVersion = ''): void {
        $accepted = ($postedValue === '1' || $postedValue === 'on' || $postedValue === 'yes' || $postedValue === true);
        if (!$accepted) {
            throw new Exception('You must read and agree to the Terms & Conditions before confirming payment.');
        }
        $postedVersion = trim($postedVersion);
        if ($postedVersion !== '' && $postedVersion !== hp_terms_current_version()) {
            throw new Exception('The Terms & Conditions were updated. Please review and agree to the latest version before continuing.');
        }
    }
}
