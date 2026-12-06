<?php
/**
 * Shared email helper for HI-POWER / ShuttleSync.
 *
 * Configuration comes from .env (see MAIL_* keys). Sensible defaults are
 * provided so existing installations keep working before .env is updated.
 *
 * All send functions are deliberately non-fatal: a mail failure is logged and
 * returns false so it never rolls back a booking or blocks an admin action.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;

if (!function_exists('hp_mail_config')) {
    /** @return array<string,mixed> */
    function hp_mail_config(): array
    {
        $get = static function (string $key, string $default): string {
            try {
                $value = Config::get($key, $default);
                return ($value === null || $value === '') ? $default : (string)$value;
            } catch (Throwable $e) {
                return $default;
            }
        };

        return [
            'host'         => $get('MAIL_HOST', 'smtp.gmail.com'),
            'port'         => (int)$get('MAIL_PORT', '587'),
            'encryption'   => strtolower($get('MAIL_ENCRYPTION', 'tls')), // tls | ssl | none
            'username'     => $get('MAIL_USERNAME', 'yann.senar123@gmail.com'),
            'password'     => $get('MAIL_PASSWORD', 'reem dcsy qgvz aadl'),
            'from_address' => $get('MAIL_FROM_ADDRESS', 'hipowerbc@gmail.com'),
            'from_name'    => $get('MAIL_FROM_NAME', 'HI-POWER Badminton Center'),
            'reply_to'     => $get('MAIL_REPLY_TO', 'hipowerbc@gmail.com'),
        ];
    }
}

if (!function_exists('hp_mail_send')) {
    /**
     * Send an HTML email through the configured SMTP server.
     * Returns true on success, false on any failure (error is logged).
     */
    function hp_mail_send(string $to, string $to_name, string $subject, string $html, string $alt = ''): bool
    {
        $to = trim($to);
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            error_log('Mail helper: invalid recipient ' . $to);
            return false;
        }

        $cfg = hp_mail_config();
        $mail = null;

        try {
            $mail = new PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = $cfg['host'];
            $mail->Port       = $cfg['port'];
            $mail->SMTPAuth   = true;
            $mail->Username   = $cfg['username'];
            $mail->Password   = $cfg['password'];

            if ($cfg['encryption'] === 'ssl') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($cfg['encryption'] === 'none') {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            } else {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            }

            // Keep the envelope sender on the SMTP login so Gmail accepts the
            // message, while the visible From/Reply-To stay on the project Gmail.
            $mail->Sender = $cfg['username'];
            $mail->setFrom($cfg['from_address'], $cfg['from_name']);
            if ($cfg['reply_to'] !== '' && filter_var($cfg['reply_to'], FILTER_VALIDATE_EMAIL)) {
                $mail->addReplyTo($cfg['reply_to'], $cfg['from_name']);
            }
            $mail->addAddress($to, $to_name !== '' ? $to_name : 'Customer');
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $html;
            $mail->AltBody = $alt !== '' ? $alt : strip_tags($html);
            $mail->send();
            return true;
        } catch (Throwable $e) {
            $detail = ($mail && !empty($mail->ErrorInfo)) ? $mail->ErrorInfo : $e->getMessage();
            error_log('Mail helper: failed to send to ' . $to . ': ' . $detail);
            return false;
        }
    }
}

if (!function_exists('hp_ensure_booking_notification_email')) {
    /**
     * Make sure Bookings.notification_email exists. This is migration-safe so
     * existing installations do not break before the SQL upgrade is run.
     */
    function hp_ensure_booking_notification_email(PDO $pdo): void
    {
        static $checked = [];
        $key = spl_object_id($pdo);
        if (isset($checked[$key])) {
            return;
        }
        try {
            if (!$pdo->query("SHOW COLUMNS FROM Bookings LIKE 'notification_email'")->fetch()) {
                $pdo->exec("ALTER TABLE Bookings ADD COLUMN notification_email VARCHAR(255) NULL");
            }
            $checked[$key] = true;
        } catch (Throwable $e) {
            error_log('Mail helper: could not ensure Bookings.notification_email: ' . $e->getMessage());
        }
    }
}

if (!function_exists('hp_save_booking_notification_email')) {
    /**
     * Save the optional email from book_and_pay.php. Empty value clears it so
     * the account email is used instead.
     */
    function hp_save_booking_notification_email(PDO $pdo, int $booking_id, int $user_id, string $email): bool
    {
        if ($booking_id <= 0 || $user_id <= 0) {
            return false;
        }
        $email = trim($email);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        try {
            hp_ensure_booking_notification_email($pdo);
            $stmt = $pdo->prepare("UPDATE Bookings SET notification_email = ? WHERE booking_id = ? AND user_id = ?");
            $stmt->execute([$email !== '' ? $email : null, $booking_id, $user_id]);
            return true;
        } catch (Throwable $e) {
            error_log('Mail helper: could not save booking notification email: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('hp_ensure_support_ticket_contact_schema')) {
    /**
     * Migration-safe support ticket columns for reply-by-email. The site keeps
     * working before database_admin_upgrade.sql is run.
     */
    function hp_ensure_support_ticket_contact_schema(PDO $pdo): void
    {
        static $checked = [];
        $key = spl_object_id($pdo);
        if (isset($checked[$key])) {
            return;
        }

        try {
            $columns = [];
            foreach ($pdo->query("SHOW COLUMNS FROM Support_Tickets") as $row) {
                $columns[] = $row['Field'];
            }

            $add = [
                'contact_name'  => "ALTER TABLE Support_Tickets ADD COLUMN contact_name VARCHAR(120) NULL",
                'contact_email' => "ALTER TABLE Support_Tickets ADD COLUMN contact_email VARCHAR(255) NULL",
                'reply_text'    => "ALTER TABLE Support_Tickets ADD COLUMN reply_text TEXT NULL",
                'replied_at'    => "ALTER TABLE Support_Tickets ADD COLUMN replied_at DATETIME NULL",
            ];
            foreach ($add as $column => $sql) {
                if (!in_array($column, $columns, true)) {
                    $pdo->exec($sql);
                }
            }
            $checked[$key] = true;
        } catch (Throwable $e) {
            error_log('Mail helper: could not ensure Support_Tickets reply columns: ' . $e->getMessage());
        }
    }
}

if (!function_exists('hp_mail_support_ticket_received')) {
    /** Non-fatal acknowledgement so the buyer knows the reply email is valid. */
    function hp_mail_support_ticket_received(string $to, string $to_name, int $ticket_id, string $subject): bool
    {
        $reference = 'TKT-' . str_pad($ticket_id, 5, '0', STR_PAD_LEFT);
        $name = $to_name !== '' ? htmlspecialchars($to_name, ENT_QUOTES, 'UTF-8') : 'there';
        $html = '<p>Hi ' . $name . ',</p>'
            . '<p>We received your support message <strong>#' . $reference . '</strong> and will reply to <strong>' . htmlspecialchars($to, ENT_QUOTES, 'UTF-8') . '</strong>.</p>'
            . '<p style="color:#64748b;font-size:12px;">Subject: ' . htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p style="color:#64748b;font-size:12px;">— HI-POWER Badminton Center</p>';

        return hp_mail_send($to, $to_name, 'We received your support message #' . $reference, $html);
    }
}

if (!function_exists('hp_mail_support_ticket_reply')) {
    /**
     * Send an admin's reply to the email address the user supplied on the
     * support form. Falls back to the account email for older tickets.
     * The reply text/time are stored only when the email send succeeds.
     */
    function hp_mail_support_ticket_reply(PDO $pdo, int $ticket_id, string $reply_text): bool
    {
        $ticket_id = (int)$ticket_id;
        $reply_text = trim($reply_text);
        if ($ticket_id <= 0 || $reply_text === '') {
            return false;
        }

        try {
            hp_ensure_support_ticket_contact_schema($pdo);

            $stmt = $pdo->prepare("
                SELECT t.ticket_id, t.subject, t.message, t.status,
                       COALESCE(NULLIF(TRIM(t.contact_email), ''), u.email) AS reply_email,
                       COALESCE(NULLIF(TRIM(t.contact_name), ''), u.full_name) AS reply_name,
                       u.full_name AS account_name
                FROM Support_Tickets t
                LEFT JOIN Users u ON u.user_id = t.user_id
                WHERE t.ticket_id = ?
                LIMIT 1
            ");
            $stmt->execute([$ticket_id]);
            $ticket = $stmt->fetch();
            if (!$ticket) {
                error_log('Support reply skipped: ticket ' . $ticket_id . ' not found');
                return false;
            }

            $to = trim((string)($ticket['reply_email'] ?? ''));
            if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                error_log('Support reply skipped: no valid email for ticket ' . $ticket_id);
                return false;
            }
            $to_name = trim((string)($ticket['reply_name'] ?? ''));
            if ($to_name === '') {
                $to_name = trim((string)($ticket['account_name'] ?? '')) ?: 'Customer';
            }

            $reference = 'TKT-' . str_pad($ticket_id, 5, '0', STR_PAD_LEFT);
            $subject_text = trim((string)($ticket['subject'] ?? 'General Inquiry'));
            $body = nl2br(htmlspecialchars($reply_text, ENT_QUOTES, 'UTF-8'));
            $original = nl2br(htmlspecialchars((string)($ticket['message'] ?? ''), ENT_QUOTES, 'UTF-8'));

            $html = '<p>Hi ' . htmlspecialchars($to_name, ENT_QUOTES, 'UTF-8') . ',</p>'
                . '<p>Thank you for contacting HI-POWER Badminton Center. Here is our reply to your support ticket <strong>#' . $reference . '</strong>:</p>'
                . '<div style="background:#f5f8ff;border:1px solid #cbd7ff;border-radius:10px;padding:14px 16px;margin:14px 0;">' . $body . '</div>'
                . '<p style="font-size:12px;color:#475569;"><strong>Your original message:</strong><br>' . $original . '</p>'
                . '<p style="font-size:12px;color:#475569;">If you need to add more details, just reply to this email and include ticket #' . $reference . '.</p>'
                . '<p style="font-size:12px;color:#64748b;">— HI-POWER Badminton Center<br>hipowerbc@gmail.com</p>';

            $sent = hp_mail_send($to, $to_name, 'Re: Support Ticket #' . $reference . ' - ' . $subject_text, $html);
            if (!$sent) {
                return false;
            }

            $update = $pdo->prepare("UPDATE Support_Tickets SET reply_text = ?, replied_at = NOW(), updated_at = NOW() WHERE ticket_id = ?");
            $update->execute([$reply_text, $ticket_id]);
            return true;
        } catch (Throwable $e) {
            error_log('Support reply failed: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('hp_mail_booking_confirmed')) {
    /**
     * Email the player when their court booking has been accepted/confirmed.
     * Safe to call more than once; only confirmed bookings are mailed.
     */
    function hp_mail_booking_confirmed(PDO $pdo, int $booking_id): bool
    {
        if ($booking_id <= 0) {
            return false;
        }

        try {
            hp_ensure_booking_notification_email($pdo);

            $stmt = $pdo->prepare("
                SELECT b.booking_id, b.booking_reference, b.booking_date, b.start_time, b.end_time,
                       b.total_price, b.status, b.notification_email,
                       c.name AS court_name,
                       u.full_name, u.email,
                       p.payment_reference, p.status AS payment_status
                FROM Bookings b
                JOIN Courts c ON c.court_id = b.court_id
                LEFT JOIN Users u ON u.user_id = b.user_id
                LEFT JOIN payments p ON p.payment_id = b.payment_id
                WHERE b.booking_id = ?
                LIMIT 1
            ");
            $stmt->execute([$booking_id]);
            $b = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$b) {
                return false;
            }

            // Never email for a booking that is not actually accepted.
            if (!in_array((string)$b['status'], ['Confirmed', 'Paid', 'Completed'], true)) {
                return false;
            }

            // Prefer the email the buyer entered on book_and_pay.php; fall back
            // to the account email when the optional field was left blank.
            $email = trim((string)($b['notification_email'] ?? ''));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $email = trim((string)($b['email'] ?? ''));
            }
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                error_log('Booking confirmation email skipped: no valid email for booking ' . $booking_id);
                return false;
            }

            $name = (string)($b['full_name'] ?? '') !== '' ? (string)$b['full_name'] : 'Player';
            $ref  = (string)($b['booking_reference'] ?? '');
            if ($ref === '') {
                $ref = '#B-' . str_pad((string)$booking_id, 5, '0', STR_PAD_LEFT);
            }
            $court = (string)($b['court_name'] ?? 'Court');
            $date  = !empty($b['booking_date']) ? date('l, F j, Y', strtotime((string)$b['booking_date'])) : '—';
            $start = !empty($b['start_time']) ? date('g:i A', strtotime((string)$b['start_time'])) : '—';
            $end   = !empty($b['end_time']) ? date('g:i A', strtotime((string)$b['end_time'])) : '';
            $time  = $end !== '' ? $start . ' – ' . $end : $start;
            $amount = '₱' . number_format((float)($b['total_price'] ?? 0), 2);
            $paymentRef = (string)($b['payment_reference'] ?? '');

            try {
                $appUrl = rtrim((string)Config::get('APP_URL', ''), '/');
            } catch (Throwable $e) {
                $appUrl = '';
            }
            if ($appUrl === '') {
                $appUrl = 'https://hipowerbc.xyz';
            }
            $receiptUrl   = $appUrl . '/receipt.php?booking_id=' . $booking_id;
            $dashboardUrl = $appUrl . '/playerdashboard';

            $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

            $html = "
                <div style='font-family:Arial,Helvetica,sans-serif;background:#f4f6f8;padding:28px;color:#0b1c30;'>
                    <div style='max-width:600px;margin:auto;background:#fff;border-radius:16px;padding:32px;'>
                        <h2 style='color:#ff5722;margin:0 0 18px;'>Booking Confirmed ✅</h2>
                        <p>Hello <b>{$e($name)}</b>,</p>
                        <p>Great news! Your payment has been verified and your court booking is now <b>confirmed</b>.</p>
                        <table style='width:100%;border-collapse:collapse;margin:20px 0;font-size:14px;'>
                            <tr><td style='padding:9px 0;color:#6b7c93;'>Booking Reference</td><td style='padding:9px 0;text-align:right;font-weight:700;'>{$e($ref)}</td></tr>
                            <tr><td style='padding:9px 0;color:#6b7c93;'>Court</td><td style='padding:9px 0;text-align:right;font-weight:700;'>{$e($court)}</td></tr>
                            <tr><td style='padding:9px 0;color:#6b7c93;'>Date</td><td style='padding:9px 0;text-align:right;font-weight:700;'>{$e($date)}</td></tr>
                            <tr><td style='padding:9px 0;color:#6b7c93;'>Time</td><td style='padding:9px 0;text-align:right;font-weight:700;'>{$e($time)}</td></tr>
                            <tr><td style='padding:9px 0;color:#6b7c93;'>Amount Paid</td><td style='padding:9px 0;text-align:right;font-weight:700;'>{$e($amount)}</td></tr>
                            " . ($paymentRef !== '' ? "<tr><td style='padding:9px 0;color:#6b7c93;'>Payment Reference</td><td style='padding:9px 0;text-align:right;font-weight:700;'>{$e($paymentRef)}</td></tr>" : '') . "
                        </table>
                        <p style='margin:24px 0 12px;'>
                            <a href='{$e($receiptUrl)}' style='background:#ff5722;color:#fff;text-decoration:none;padding:12px 20px;border-radius:10px;font-weight:700;display:inline-block;'>View Your Receipt</a>
                        </p>
                        <p style='font-size:13px;color:#6b7c93;'>You can also view the booking anytime in your <a href='{$e($dashboardUrl)}' style='color:#ff5722;'>dashboard</a>.</p>
                        <p style='font-size:12px;color:#94a3b8;margin-top:24px;'>Please bring your receipt or a valid ID when you arrive. Thank you for choosing HI-POWER Badminton Center!</p>
                    </div>
                </div>
            ";

            $alt = "Hello {$name},\n\nYour booking {$ref} for {$court} on {$date} at {$time} is confirmed. Amount paid: {$amount}.\n"
                 . ($paymentRef !== '' ? "Payment reference: {$paymentRef}\n" : '')
                 . "View your receipt: {$receiptUrl}\n\nThank you,\nHI-POWER Badminton Center";

            return hp_mail_send($email, $name, "HI-POWER - Booking Confirmed ({$ref})", $html, $alt);
        } catch (Throwable $e) {
            error_log('Booking confirmation email failed for booking ' . $booking_id . ': ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('hp_mail_order_confirmed')) {
    /**
     * Email the buyer when a shop order's payment has been verified / the
     * order has been accepted. Non-fatal and safe against duplicate sends.
     */
    function hp_mail_order_confirmed(PDO $pdo, int $order_id): bool
    {
        if ($order_id <= 0) {
            return false;
        }

        try {
            $stmt = $pdo->prepare("
                SELECT o.order_id, o.order_number, o.order_date, o.total_amount,
                       o.status, o.payment_method, o.payment_reference,
                       p.status AS payment_status, p.payment_reference AS pay_ref,
                       u.full_name, u.email
                FROM Orders o
                LEFT JOIN payments p ON p.payment_id = o.payment_id
                LEFT JOIN Users u ON u.user_id = o.user_id
                WHERE o.order_id = ?
                LIMIT 1
            ");
            $stmt->execute([$order_id]);
            $o = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$o) {
                return false;
            }

            $paymentStatus = strtolower((string)($o['payment_status'] ?? ''));
            $orderStatus   = (string)($o['status'] ?? '');
            $acceptedOrder = in_array($orderStatus, ['Processing', 'Confirmed', 'Completed', 'Delivered', 'Paid'], true);
            if ($paymentStatus !== 'verified' && !$acceptedOrder) {
                return false;
            }

            $email = trim((string)($o['email'] ?? ''));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                error_log('Order confirmation email skipped: no valid email for order ' . $order_id);
                return false;
            }

            $name = (string)($o['full_name'] ?? '') !== '' ? (string)$o['full_name'] : 'Customer';
            $ref  = (string)($o['payment_reference'] ?? '');
            if ($ref === '') $ref = (string)($o['pay_ref'] ?? '');
            if ($ref === '') $ref = (string)($o['order_number'] ?? '');
            if ($ref === '') $ref = '#ORD-' . str_pad((string)$order_id, 5, '0', STR_PAD_LEFT);

            $date = !empty($o['order_date']) ? date('F j, Y', strtotime((string)$o['order_date'])) : '—';
            $amount = '₱' . number_format((float)($o['total_amount'] ?? 0), 2);
            $method = strtolower((string)($o['payment_method'] ?? ''));
            $methodLabel = match ($method) {
                'pay_at_counter' => 'Pay at Counter',
                'gcash_maya'     => 'GCash / Maya',
                'paypal'         => 'PayPal',
                default          => $method !== '' ? ucfirst($method) : 'Counter',
            };

            // Line items: prefer payment_items, fall back to legacy Order_Items.
            $items = [];
            try {
                $it = $pdo->prepare("SELECT description, quantity, amount FROM payment_items WHERE order_id = ? AND item_type = 'shop' ORDER BY payment_item_id ASC");
                $it->execute([$order_id]);
                foreach ($it->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $items[] = [
                        'description' => (string)($row['description'] ?? 'Item'),
                        'quantity'    => (int)($row['quantity'] ?? 1),
                        'amount'      => (float)($row['amount'] ?? 0),
                    ];
                }
            } catch (Throwable $e) { /* fallback below */ }

            if (empty($items)) {
                try {
                    $it = $pdo->prepare("SELECT product_name AS description, quantity, (price * quantity) AS amount FROM Order_Items WHERE order_id = ? ORDER BY order_item_id ASC");
                    $it->execute([$order_id]);
                    foreach ($it->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $items[] = [
                            'description' => (string)($row['description'] ?? 'Item'),
                            'quantity'    => (int)($row['quantity'] ?? 1),
                            'amount'      => (float)($row['amount'] ?? 0),
                        ];
                    }
                } catch (Throwable $e) { /* no item table available */ }
            }

            try {
                $appUrl = rtrim((string)Config::get('APP_URL', ''), '/');
            } catch (Throwable $e) {
                $appUrl = '';
            }
            if ($appUrl === '') {
                $appUrl = 'https://hipowerbc.xyz';
            }
            $receiptUrl   = $appUrl . '/receipt.php?order_id=' . $order_id;
            $dashboardUrl = $appUrl . '/playerdashboard';

            $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

            $rows = '';
            $shown = 0;
            foreach ($items as $item) {
                if ($shown >= 8) {
                    $rows .= "<tr><td colspan='3' style='padding:6px 0;color:#94a3b8;font-size:12px;'>and " . (count($items) - $shown) . " more item(s)</td></tr>";
                    break;
                }
                $rows .= "<tr>"
                    . "<td style='padding:7px 0;border-bottom:1px solid #eef2f7;'>{$e($item['description'])}</td>"
                    . "<td style='padding:7px 0;border-bottom:1px solid #eef2f7;text-align:center;'>×" . (int)$item['quantity'] . "</td>"
                    . "<td style='padding:7px 0;border-bottom:1px solid #eef2f7;text-align:right;'>₱" . number_format($item['amount'], 2) . "</td>"
                    . "</tr>";
                $shown++;
            }
            if ($rows === '') {
                $rows = "<tr><td colspan='3' style='padding:8px 0;color:#6b7c93;'>Order items</td></tr>";
            }

            $html = "
                <div style='font-family:Arial,Helvetica,sans-serif;background:#f4f6f8;padding:28px;color:#0b1c30;'>
                    <div style='max-width:600px;margin:auto;background:#fff;border-radius:16px;padding:32px;'>
                        <h2 style='color:#ff5722;margin:0 0 18px;'>Order Accepted ✅</h2>
                        <p>Hello <b>{$e($name)}</b>,</p>
                        <p>Your payment has been verified and your shop order is now <b>accepted</b> and being prepared.</p>
                        <table style='width:100%;border-collapse:collapse;margin:20px 0;font-size:14px;'>
                            <tr><td style='padding:9px 0;color:#6b7c93;'>Order Reference</td><td style='padding:9px 0;text-align:right;font-weight:700;'>{$e($ref)}</td></tr>
                            <tr><td style='padding:9px 0;color:#6b7c93;'>Order Date</td><td style='padding:9px 0;text-align:right;font-weight:700;'>{$e($date)}</td></tr>
                            <tr><td style='padding:9px 0;color:#6b7c93;'>Payment Method</td><td style='padding:9px 0;text-align:right;font-weight:700;'>{$e($methodLabel)}</td></tr>
                        </table>
                        <table style='width:100%;border-collapse:collapse;margin:16px 0;font-size:13px;'>
                            {$rows}
                            <tr><td style='padding:12px 0 0;font-weight:700;'>Total</td><td></td><td style='padding:12px 0 0;text-align:right;font-weight:700;color:#ff5722;'>{$e($amount)}</td></tr>
                        </table>
                        <p style='margin:24px 0 12px;'>
                            <a href='{$e($receiptUrl)}' style='background:#ff5722;color:#fff;text-decoration:none;padding:12px 20px;border-radius:10px;font-weight:700;display:inline-block;'>View Your Receipt</a>
                        </p>
                        <p style='font-size:13px;color:#6b7c93;'>You can also track the order in your <a href='{$e($dashboardUrl)}' style='color:#ff5722;'>dashboard</a>.</p>
                        <p style='font-size:12px;color:#94a3b8;margin-top:24px;'>Thank you for shopping at HI-POWER Badminton Center!</p>
                    </div>
                </div>
            ";

            $itemLines = '';
            foreach ($items as $item) {
                $itemLines .= '- ' . $item['description'] . ' ×' . (int)$item['quantity'] . "\n";
            }
            $alt = "Hello {$name},\n\nYour shop order {$ref} has been accepted. Payment method: {$methodLabel}.\n\n{$itemLines}\nTotal: {$amount}\n\nView your receipt: {$receiptUrl}\n\nThank you,\nHI-POWER Badminton Center";

            return hp_mail_send($email, $name, "HI-POWER - Order Accepted ({$ref})", $html, $alt);
        } catch (Throwable $e) {
            error_log('Order confirmation email failed for order ' . $order_id . ': ' . $e->getMessage());
            return false;
        }
    }
}
