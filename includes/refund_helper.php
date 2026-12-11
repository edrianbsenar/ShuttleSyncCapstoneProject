<?php
/**
 * Refund calculation helper.
 * Reservation refunds are proportional to unused time and may include a configured fee.
 */

if (!defined('HP_REFUND_CANCELLATION_FEE_PERCENT')) {
    // Default deduction applied to the refundable (unused) amount. Set to 0 for no fee.
    define('HP_REFUND_CANCELLATION_FEE_PERCENT', 0.0);
}
if (!defined('HP_REFUND_CANCELLATION_FEE_FLAT')) {
    define('HP_REFUND_CANCELLATION_FEE_FLAT', 0.0);
}

if (!function_exists('hp_refunds_ensure_schema')) {
    function hp_refunds_ensure_schema(PDO $pdo): void {
        static $done = false;
        if ($done) return;
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS refund_calculations (
                calc_id INT AUTO_INCREMENT PRIMARY KEY,
                refund_id INT NULL,
                booking_id INT NULL,
                order_id INT NULL,
                user_id INT NOT NULL,
                original_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                used_hours DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                unused_hours DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                total_hours DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                hourly_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                gross_refund DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                cancellation_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                deduction_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                final_refund DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                policy_note VARCHAR(255) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_refund_calc_refund (refund_id),
                INDEX idx_refund_calc_booking (booking_id),
                INDEX idx_refund_calc_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) { error_log('refund_calculations ensure failed: ' . $e->getMessage()); }

        $cols = [
            'refund_type' => "ALTER TABLE refunds ADD COLUMN refund_type VARCHAR(30) NULL",
            'original_amount' => "ALTER TABLE refunds ADD COLUMN original_amount DECIMAL(10,2) NULL",
            'used_hours' => "ALTER TABLE refunds ADD COLUMN used_hours DECIMAL(10,2) NULL",
            'unused_hours' => "ALTER TABLE refunds ADD COLUMN unused_hours DECIMAL(10,2) NULL",
            'deduction_amount' => "ALTER TABLE refunds ADD COLUMN deduction_amount DECIMAL(10,2) NULL",
            'final_refund_amount' => "ALTER TABLE refunds ADD COLUMN final_refund_amount DECIMAL(10,2) NULL",
            'calculation_json' => "ALTER TABLE refunds ADD COLUMN calculation_json TEXT NULL",
        ];
        foreach ($cols as $col => $sql) {
            try {
                if (!$pdo->query("SHOW COLUMNS FROM refunds LIKE " . $pdo->quote($col))->fetch()) {
                    $pdo->exec($sql);
                }
            } catch (Throwable $e) { /* ignore */ }
        }
        $done = true;
    }
}

if (!function_exists('hp_booking_refund_calculation')) {
    /**
     * Calculate refundable amount for a booking reservation.
     * Returns array with breakdown; final_refund is 0 when nothing is refundable.
     */
    function hp_booking_refund_calculation(array $booking, ?int $nowTs = null): array {
        $nowTs = $nowTs ?? time();
        $start = strtotime(trim(($booking['booking_date'] ?? '') . ' ' . ($booking['start_time'] ?? '')));
        $end = strtotime(trim(($booking['booking_date'] ?? '') . ' ' . ($booking['end_time'] ?? '')));
        $original = round((float)($booking['total_price'] ?? 0), 2);
        $status = (string)($booking['status'] ?? '');

        $totalSeconds = ($start && $end && $end > $start) ? ($end - $start) : 0;
        $totalHours = $totalSeconds > 0 ? round($totalSeconds / 3600, 2) : 0.0;
        $hourlyRate = $totalHours > 0 ? round($original / $totalHours, 2) : 0.0;

        $usedSeconds = 0;
        $policyNote = 'Refund calculated based on unused reservation time.';
        $eligible = true;

        if (!$start || !$end || $end <= $start || $original <= 0) {
            $eligible = false;
            $policyNote = 'Booking time or amount is invalid; manual review required.';
        } elseif (in_array($status, ['Completed'], true) || $nowTs >= $end) {
            $usedSeconds = $totalSeconds;
            $policyNote = 'Reservation has already ended/completed. Used hours are not refundable.';
        } elseif ($nowTs <= $start) {
            $usedSeconds = 0;
            $policyNote = 'Reservation has not started. Unused hours may be refunded per policy.';
        } else {
            // Ongoing: only unused remaining time is refundable.
            $usedSeconds = min($totalSeconds, max(0, $nowTs - $start));
            $policyNote = 'Reservation already started. Only unused remaining hours are refundable.';
        }

        $unusedSeconds = max(0, $totalSeconds - $usedSeconds);
        $usedHours = round($usedSeconds / 3600, 2);
        $unusedHours = round($unusedSeconds / 3600, 2);
        $grossRefund = round(($totalSeconds > 0 ? ($original * ($unusedSeconds / $totalSeconds)) : 0), 2);

        // Fee applies only when there is something to refund.
        $feePercent = max(0.0, (float)HP_REFUND_CANCELLATION_FEE_PERCENT);
        $feeFlat = max(0.0, (float)HP_REFUND_CANCELLATION_FEE_FLAT);
        $cancellationFee = $grossRefund > 0 ? round(($grossRefund * ($feePercent / 100)) + $feeFlat, 2) : 0.0;
        // Never deduct more than gross refund.
        $deductionAmount = min($grossRefund, $cancellationFee);
        $finalRefund = $eligible ? round(max(0, $grossRefund - $deductionAmount), 2) : 0.0;

        // No full refund when any part has been used.
        if ($usedSeconds > 0 && $finalRefund >= $original && $original > 0) {
            $finalRefund = max(0, round($original - 0.01, 2));
            $deductionAmount = round($original - $finalRefund, 2);
        }
        if ($grossRefund <= 0) {
            $finalRefund = 0.0;
            $deductionAmount = 0.0;
            $cancellationFee = 0.0;
        }

        return [
            'eligible' => $eligible,
            'original_amount' => $original,
            'used_hours' => $usedHours,
            'unused_hours' => $unusedHours,
            'total_hours' => $totalHours,
            'hourly_rate' => $hourlyRate,
            'gross_refund' => $grossRefund,
            'cancellation_fee' => $cancellationFee,
            'deduction_amount' => $deductionAmount,
            'final_refund' => $finalRefund,
            'policy_note' => $policyNote,
            'booking_start' => $start ? date('Y-m-d H:i:s', $start) : null,
            'booking_end' => $end ? date('Y-m-d H:i:s', $end) : null,
            'has_started' => $start ? ($nowTs >= $start) : false,
            'has_ended' => $end ? ($nowTs >= $end) : false,
        ];
    }
}

if (!function_exists('hp_store_refund_calculation')) {
    function hp_store_refund_calculation(PDO $pdo, array $calc, int $userId, ?int $refundId = null, ?int $bookingId = null, ?int $orderId = null): void {
        hp_refunds_ensure_schema($pdo);
        $stmt = $pdo->prepare("INSERT INTO refund_calculations (refund_id, booking_id, order_id, user_id, original_amount, used_hours, unused_hours, total_hours, hourly_rate, gross_refund, cancellation_fee, deduction_amount, final_refund, policy_note, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([
            $refundId,
            $bookingId,
            $orderId,
            $userId,
            $calc['original_amount'], $calc['used_hours'], $calc['unused_hours'], $calc['total_hours'], $calc['hourly_rate'],
            $calc['gross_refund'], $calc['cancellation_fee'], $calc['deduction_amount'], $calc['final_refund'], $calc['policy_note']
        ]);
    }
}
