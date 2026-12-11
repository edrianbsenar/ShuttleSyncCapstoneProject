<?php
/**
 * Pickup workflow helper for physical shop orders.
 * - Start 24h pickup window when an order becomes ready for pickup.
 * - Send reminder before deadline (best-effort, when cron runs).
 * - Auto-cancel uncollected orders after deadline and restore stock once.
 */

if (!defined('HP_PICKUP_WINDOW_HOURS')) {
    define('HP_PICKUP_WINDOW_HOURS', 24);
}
if (!defined('HP_PICKUP_REMINDER_HOURS_BEFORE')) {
    define('HP_PICKUP_REMINDER_HOURS_BEFORE', 2); // send reminder when <=2h remain
}

if (!function_exists('hp_pickup_ensure_schema')) {
    function hp_pickup_ensure_schema(PDO $pdo): void {
        static $done = false;
        if ($done) return;
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS order_pickup_events (
            event_id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NOT NULL,
            user_id INT NULL,
            event_type VARCHAR(40) NOT NULL,
            event_note VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pickup_event_order (order_id),
            INDEX idx_pickup_event_type (event_type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) { error_log('order_pickup_events ensure failed: ' . $e->getMessage()); }

        $cols = [
            'pickup_ready_at' => "ALTER TABLE Orders ADD COLUMN pickup_ready_at DATETIME NULL",
            'pickup_deadline_at' => "ALTER TABLE Orders ADD COLUMN pickup_deadline_at DATETIME NULL",
            'pickup_reminder_sent_at' => "ALTER TABLE Orders ADD COLUMN pickup_reminder_sent_at DATETIME NULL",
            'pickup_cancelled_at' => "ALTER TABLE Orders ADD COLUMN pickup_cancelled_at DATETIME NULL",
            'pickup_cancel_reason' => "ALTER TABLE Orders ADD COLUMN pickup_cancel_reason VARCHAR(255) NULL",
            'pickup_notified_at' => "ALTER TABLE Orders ADD COLUMN pickup_notified_at DATETIME NULL",
        ];
        foreach ($cols as $col => $sql) {
            try {
                if (!$pdo->query("SHOW COLUMNS FROM Orders LIKE " . $pdo->quote($col))->fetch()) {
                    $pdo->exec($sql);
                }
            } catch (Throwable $e) { /* ignore */ }
        }
        $done = true;
    }
}

if (!function_exists('hp_pickup_log_event')) {
    function hp_pickup_log_event(PDO $pdo, int $orderId, ?int $userId, string $type, ?string $note = null): void {
        try {
            $stmt = $pdo->prepare("INSERT INTO order_pickup_events (order_id, user_id, event_type, event_note, created_at) VALUES (?, ?, ?, ?, NOW())");
            $stmt->execute([$orderId, $userId, substr($type, 0, 40), $note !== null ? substr($note, 0, 255) : null]);
        } catch (Throwable $e) { /* non-fatal */ }
    }
}

if (!function_exists('hp_order_is_pickup_candidate')) {
    function hp_order_is_pickup_candidate(array $order): bool {
        // Physical shop orders only; exclude awaiting-payment/failed/cancelled/completed.
        $status = (string)($order['status'] ?? '');
        if (in_array($status, ['Pending Payment', 'Cancelled', 'Completed', 'Delivered', 'Failed', 'Refunded'], true)) return false;
        $method = strtolower((string)($order['payment_method'] ?? ''));
        // pay_at_counter/gcash_maya/bank transfer are pickup/payment-at-counter flows; paypal/paymongo are treated as non-pickup unless explicitly pickup.
        return in_array($method, ['pay_at_counter', 'gcash_maya', 'cash', 'walk_in', 'pickup', ''], true);
    }
}

if (!function_exists('hp_mark_order_ready_for_pickup')) {
    function hp_mark_order_ready_for_pickup(PDO $pdo, int $orderId): array {
        hp_pickup_ensure_schema($pdo);
        $stmt = $pdo->prepare("SELECT order_id, user_id, status, payment_method, pickup_ready_at, pickup_deadline_at, pickup_notified_at FROM Orders WHERE order_id = ? LIMIT 1");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) return ['ok' => false, 'changed' => false, 'reason' => 'Order not found.'];
        if (!hp_order_is_pickup_candidate($order)) return ['ok' => true, 'changed' => false, 'reason' => 'Not a pickup candidate.'];

        // If already ready, keep existing deadline.
        if (!empty($order['pickup_ready_at']) && !empty($order['pickup_deadline_at'])) {
            return ['ok' => true, 'changed' => false, 'deadline' => $order['pickup_deadline_at']];
        }

        $hours = (int)HP_PICKUP_WINDOW_HOURS;
        $pdo->prepare("UPDATE Orders SET pickup_ready_at = COALESCE(pickup_ready_at, NOW()), pickup_deadline_at = COALESCE(pickup_deadline_at, DATE_ADD(NOW(), INTERVAL {$hours} HOUR)) WHERE order_id = ?")
            ->execute([$orderId]);
        hp_pickup_log_event($pdo, $orderId, isset($order['user_id']) ? (int)$order['user_id'] : null, 'ready_for_pickup', 'Pickup window started (' . $hours . 'h).');

        $stmt->execute([$orderId]);
        $fresh = $stmt->fetch(PDO::FETCH_ASSOC) ?: $order;
        return ['ok' => true, 'changed' => true, 'deadline' => $fresh['pickup_deadline_at'] ?? null];
    }
}

if (!function_exists('hp_send_pickup_ready_email')) {
    function hp_send_pickup_ready_email(PDO $pdo, int $orderId): bool {
        if (!function_exists('hp_mail_send')) require_once __DIR__ . '/mail_helper.php';
        $stmt = $pdo->prepare("SELECT o.order_id, o.order_number, o.total_amount, o.status, o.pickup_deadline_at, o.pickup_notified_at, u.email, u.full_name
            FROM Orders o LEFT JOIN Users u ON u.user_id = o.user_id WHERE o.order_id = ? LIMIT 1");
        $stmt->execute([$orderId]);
        $o = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$o || !filter_var($o['email'] ?? '', FILTER_VALIDATE_EMAIL) || !empty($o['pickup_notified_at'])) return false;
        $ref = $o['order_number'] ?: ('#ORD-' . str_pad((string)$o['order_id'], 5, '0', STR_PAD_LEFT));
        $deadline = !empty($o['pickup_deadline_at']) ? date('M d, Y h:i A', strtotime($o['pickup_deadline_at'])) : 'within 24 hours';
        $subject = 'Your HI-POWER order is ready for pickup';
        $body = "<div style='font-family:Arial,Helvetica,sans-serif;color:#0b1c30;max-width:620px'>"
            . "<h2 style='color:#ff5722;margin-bottom:8px;'>Order Ready for Pickup</h2>"
            . "<p>Hello <b>" . htmlspecialchars($o['full_name'] ?: 'Customer', ENT_QUOTES, 'UTF-8') . "</b>,</p>"
            . "<p>Your order <b>" . htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') . "</b> is ready for pickup at HI-POWER Badminton Center.</p>"
            . "<p><b>Pickup deadline:</b> " . htmlspecialchars($deadline, ENT_QUOTES, 'UTF-8') . "</p>"
            . "<p style='color:#b45309;'><b>Important:</b> Uncollected pickup orders may be automatically cancelled after 24 hours and stock will be restored.</p>"
            . "<p>Please bring your order reference/receipt when claiming your order.</p>"
            . "<p>Thank you,<br>HI-POWER Badminton Center</p></div>";
        $alt = "Hello " . ($o['full_name'] ?: 'Customer') . ",\nYour order $ref is ready for pickup.\nPickup deadline: $deadline\nUncollected pickup orders may be automatically cancelled after 24 hours and stock will be restored.";
        $sent = hp_mail_send((string)$o['email'], (string)($o['full_name'] ?: 'Customer'), $subject, $body, $alt);
        if ($sent) {
            try { $pdo->prepare("UPDATE Orders SET pickup_notified_at = NOW() WHERE order_id = ? AND pickup_notified_at IS NULL")->execute([$orderId]); } catch (Throwable $e) {}
            hp_pickup_log_event($pdo, $orderId, isset($o['user_id']) ? (int)$o['user_id'] : null, 'ready_email_sent', 'Pickup-ready email sent.');
        }
        return $sent;
    }
}

if (!function_exists('hp_send_pickup_reminder_email')) {
    function hp_send_pickup_reminder_email(PDO $pdo, array $order): bool {
        if (!function_exists('hp_mail_send')) require_once __DIR__ . '/mail_helper.php';
        $email = $order['email'] ?? '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
        $ref = $order['order_number'] ?: ('#ORD-' . str_pad((string)$order['order_id'], 5, '0', STR_PAD_LEFT));
        $deadline = !empty($order['pickup_deadline_at']) ? date('M d, Y h:i A', strtotime($order['pickup_deadline_at'])) : '';
        $subject = 'Reminder: pick up your HI-POWER order before the deadline';
        $body = "<div style='font-family:Arial,Helvetica,sans-serif;color:#0b1c30;max-width:620px'>"
            . "<h2 style='color:#ff5722;margin-bottom:8px;'>Pickup Reminder</h2>"
            . "<p>Hello <b>" . htmlspecialchars($order['full_name'] ?: 'Customer', ENT_QUOTES, 'UTF-8') . "</b>,</p>"
            . "<p>This is a reminder to pick up your order <b>" . htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') . "</b>.</p>"
            . "<p><b>Pickup deadline:</b> " . htmlspecialchars($deadline, ENT_QUOTES, 'UTF-8') . "</p>"
            . "<p>If it is not collected before the deadline, it may be automatically cancelled and stock will be restored.</p>"
            . "<p>Thank you,<br>HI-POWER Badminton Center</p></div>";
        $alt = "Reminder: pick up order $ref before $deadline. Uncollected orders may be auto-cancelled after 24 hours.";
        $sent = hp_mail_send((string)$email, (string)($order['full_name'] ?: 'Customer'), $subject, $body, $alt);
        if ($sent) {
            try { $pdo->prepare("UPDATE Orders SET pickup_reminder_sent_at = NOW() WHERE order_id = ? AND pickup_reminder_sent_at IS NULL")->execute([(int)$order['order_id']]); } catch (Throwable $e) {}
            hp_pickup_log_event($pdo, (int)$order['order_id'], isset($order['user_id']) ? (int)$order['user_id'] : null, 'reminder_sent', 'Pickup reminder email sent.');
        }
        return $sent;
    }
}

if (!function_exists('hp_send_pickup_cancelled_email')) {
    function hp_send_pickup_cancelled_email(PDO $pdo, array $order): bool {
        if (!function_exists('hp_mail_send')) require_once __DIR__ . '/mail_helper.php';
        $email = $order['email'] ?? '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
        $ref = $order['order_number'] ?: ('#ORD-' . str_pad((string)$order['order_id'], 5, '0', STR_PAD_LEFT));
        $deadline = !empty($order['pickup_deadline_at']) ? date('M d, Y h:i A', strtotime($order['pickup_deadline_at'])) : 'the 24-hour pickup window';
        $subject = 'Your HI-POWER pickup order was automatically cancelled';
        $body = "<div style='font-family:Arial,Helvetica,sans-serif;color:#0b1c30;max-width:620px'>"
            . "<h2 style='color:#dc2626;margin-bottom:8px;'>Pickup Order Auto-Cancelled</h2>"
            . "<p>Hello <b>" . htmlspecialchars($order['full_name'] ?: 'Customer', ENT_QUOTES, 'UTF-8') . "</b>,</p>"
            . "<p>Your pickup order <b>" . htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') . "</b> was automatically cancelled because it was not collected within 24 hours.</p>"
            . "<p><b>Pickup deadline:</b> " . htmlspecialchars($deadline, ENT_QUOTES, 'UTF-8') . "</p>"
            . "<p>The reserved stock has been returned to inventory. If you still need the item, please place a new order (subject to availability).</p>"
            . "<p>Thank you,<br>HI-POWER Badminton Center</p></div>";
        $alt = "Your pickup order $ref was automatically cancelled after the 24-hour pickup window ($deadline). Stock was restored.";
        $sent = hp_mail_send((string)$email, (string)($order['full_name'] ?: 'Customer'), $subject, $body, $alt);
        if ($sent) {
            hp_pickup_log_event($pdo, (int)$order['order_id'], isset($order['user_id']) ? (int)$order['user_id'] : null, 'cancel_email_sent', 'Auto-cancel email sent.');
        }
        return $sent;
    }
}

if (!function_exists('hp_auto_cancel_expired_pickups')) {
    /**
     * Server-side scheduled entrypoint: cancel overdue pickup orders.
     * Idempotent: only orders still awaiting pickup past deadline are affected.
     */
    function hp_auto_cancel_expired_pickups(PDO $pdo, int $limit = 50): array {
        hp_pickup_ensure_schema($pdo);
        require_once __DIR__ . '/inventory_helper.php';
        inventory_ensure_schema($pdo);
        $limit = max(1, min(200, $limit));

        $summary = ['checked' => 0, 'cancelled' => 0, 'reminders' => 0, 'errors' => []];

        // 1) Mark ready orders that are missing deadline (legacy safety).
        try {
            $hours = (int)HP_PICKUP_WINDOW_HOURS;
            $pdo->exec("UPDATE Orders SET pickup_deadline_at = DATE_ADD(pickup_ready_at, INTERVAL {$hours} HOUR)
                WHERE pickup_ready_at IS NOT NULL AND pickup_deadline_at IS NULL AND status NOT IN ('Cancelled','Completed','Delivered','Failed')");
        } catch (Throwable $e) { /* ignore */ }

        // 2) Send reminders for due-soon orders.
        try {
            $reminderHours = (int)HP_PICKUP_REMINDER_HOURS_BEFORE;
            $stmt = $pdo->prepare("SELECT o.order_id, o.order_number, o.user_id, o.pickup_deadline_at, u.email, u.full_name
                FROM Orders o LEFT JOIN Users u ON u.user_id = o.user_id
                WHERE o.pickup_ready_at IS NOT NULL
                  AND o.pickup_deadline_at IS NOT NULL
                  AND o.pickup_reminder_sent_at IS NULL
                  AND o.pickup_cancelled_at IS NULL
                  AND o.status IN ('Pending','Processing','Confirmed','Ready for Pickup')
                  AND o.pickup_deadline_at > NOW()
                  AND o.pickup_deadline_at <= DATE_ADD(NOW(), INTERVAL {$reminderHours} HOUR)
                LIMIT {$limit}");
            $stmt->execute();
            $due = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($due as $o) {
                $summary['checked']++;
                if (hp_send_pickup_reminder_email($pdo, $o)) $summary['reminders']++;
            }
        } catch (Throwable $e) { $summary['errors'][] = 'reminder: ' . $e->getMessage(); }

        // 3) Auto-cancel expired pickups.
        try {
            $stmt = $pdo->query("SELECT o.order_id, o.order_number, o.user_id, o.status, o.payment_method, o.pickup_deadline_at, o.pickup_cancelled_at, u.email, u.full_name
                FROM Orders o LEFT JOIN Users u ON u.user_id = o.user_id
                WHERE o.pickup_ready_at IS NOT NULL
                  AND o.pickup_deadline_at IS NOT NULL
                  AND o.pickup_deadline_at < NOW()
                  AND o.pickup_cancelled_at IS NULL
                  AND o.status IN ('Pending','Processing','Confirmed','Ready for Pickup')
                ORDER BY o.pickup_deadline_at ASC
                LIMIT {$limit}");
            $rows = $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
            foreach ($rows as $o) {
                $summary['checked']++;
                $oid = (int)$o['order_id'];
                try {
                    $pdo->beginTransaction();
                    $lock = $pdo->prepare("SELECT order_id, user_id, status FROM Orders WHERE order_id = ? FOR UPDATE");
                    $lock->execute([$oid]);
                    $cur = $lock->fetch(PDO::FETCH_ASSOC);
                    if (!$cur || !in_array((string)$cur['status'], ['Pending','Processing','Confirmed','Ready for Pickup'], true)) {
                        $pdo->rollBack();
                        continue;
                    }
                    $reason = 'Automatically cancelled: not picked up within 24 hours of ready-for-pickup notice.';
                    $up = $pdo->prepare("UPDATE Orders SET status='Cancelled', pickup_cancelled_at=NOW(), pickup_cancel_reason=? WHERE order_id=? AND status IN ('Pending','Processing','Confirmed','Ready for Pickup')");
                    $up->execute([$reason, $oid]);
                    if ($up->rowCount() < 1) { $pdo->rollBack(); continue; }

                    // Restore stock once (idempotent helper uses stock_deducted flag).
                    restore_stock_for_order($pdo, $oid);
                    hp_pickup_log_event($pdo, $oid, isset($cur['user_id']) ? (int)$cur['user_id'] : null, 'auto_cancelled', $reason);
                    $pdo->commit();
                    $summary['cancelled']++;

                    try {
                        require_once __DIR__ . '/notification_helper.php';
                        notify_order_status_change($pdo, $oid, (string)$cur['status'], 'Cancelled');
                    } catch (Throwable $e) { /* non-fatal */ }
                    try { hp_send_pickup_cancelled_email($pdo, $o); } catch (Throwable $e) { /* non-fatal */ }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $summary['errors'][] = 'order #' . $oid . ': ' . $e->getMessage();
                }
            }
        } catch (Throwable $e) { $summary['errors'][] = 'cancel: ' . $e->getMessage(); }

        return $summary;
    }
}
