-- ============================================================
--  ShuttleSync - Admin Side Upgrade (run ONCE via phpMyAdmin)
--  Adds columns/tables required by the admin test cases
--  (TC-AS-013/016/017/021/022/023/034/036/039/049/052/054/055-060).
--
--  Safe to run more than once: the helper procedure below only
--  adds a column when it does not already exist.
--  Requires the DELIMITER directive (phpMyAdmin supports it).
-- ============================================================

-- ---------- Helper: add a column only if missing ----------
DROP PROCEDURE IF EXISTS __ss_add_column;
DELIMITER //
CREATE PROCEDURE __ss_add_column(IN tbl VARCHAR(64), IN col VARCHAR(64), IN ddl TEXT)
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl AND COLUMN_NAME = col
    ) THEN
        SET @__sql = CONCAT('ALTER TABLE `', tbl, '` ADD COLUMN ', ddl);
        PREPARE __stmt FROM @__sql;
        EXECUTE __stmt;
        DEALLOCATE PREPARE __stmt;
    END IF;
END //
DELIMITER ;

-- ---------- Orders: fulfillment date (TC-AS-036) ----------
CALL __ss_add_column('Orders', 'fulfilled_at', '`fulfilled_at` DATETIME NULL');

-- ---------- Courts: maintenance window (TC-AS-013/016/017) ----------
CALL __ss_add_column('Courts', 'maintenance_start', '`maintenance_start` DATETIME NULL');
CALL __ss_add_column('Courts', 'maintenance_end',   '`maintenance_end` DATETIME NULL');

-- ---------- Bookings: cancellation reason (TC-AS-022) ----------
CALL __ss_add_column('Bookings', 'cancel_reason', '`cancel_reason` VARCHAR(255) NULL');
CALL __ss_add_column('Bookings', 'cancelled_at',  '`cancelled_at` DATETIME NULL');

-- ---------- Bookings: optional confirmation email (book_and_pay.php) ----------
CALL __ss_add_column('Bookings', 'notification_email', '`notification_email` VARCHAR(255) NULL');

-- ---------- Announcements: title + validity period (TC-AS-049/052/054) ----------
CALL __ss_add_column('Announcements', 'title',      '`title` VARCHAR(200) NULL');
CALL __ss_add_column('Announcements', 'start_date', '`start_date` DATE NULL');
CALL __ss_add_column('Announcements', 'end_date',   '`end_date` DATE NULL');

DROP PROCEDURE IF EXISTS __ss_add_column;

-- ============================================================
--  Refund requests (TC-AS-023)
-- ============================================================
CREATE TABLE IF NOT EXISTS refunds (
    refund_id     INT AUTO_INCREMENT PRIMARY KEY,
    user_id       INT NOT NULL,
    payment_id    INT NULL,
    booking_id    INT NULL,
    order_id      INT NULL,
    amount        DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    reason        VARCHAR(255) NULL,
    proof_path    VARCHAR(255) NULL,
    status        VARCHAR(30) NOT NULL DEFAULT 'Pending',   -- Pending | Approved | Refunded | Rejected
    admin_notes   VARCHAR(255) NULL,
    requested_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at  DATETIME NULL,
    INDEX idx_refund_status (status),
    INDEX idx_refund_user (user_id)
);

-- ============================================================
--  AI Lab configuration (TC-AS-055 - 060) - single row (config_id = 1)
-- ============================================================
CREATE TABLE IF NOT EXISTS ai_config (
    config_id             INT PRIMARY KEY,
    confidence_threshold  DECIMAL(4,3) NOT NULL DEFAULT 0.450,  -- 0.000 - 1.000
    angle_tolerance       DECIMAL(5,2) NOT NULL DEFAULT 45.00,  -- 0 - 90 degrees
    updated_at            DATETIME NULL,
    updated_by            VARCHAR(120) NULL
);

INSERT INTO ai_config (config_id, confidence_threshold, angle_tolerance)
VALUES (1, 0.450, 45.00)
ON DUPLICATE KEY UPDATE config_id = config_id;
