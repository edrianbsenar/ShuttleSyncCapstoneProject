<?php
/**
 * Cron/CLI entrypoint: auto-cancel uncollected pickup orders after 24 hours.
 *
 * Example (Windows Task Scheduler action):
 *   php "C:\path\to\site\cron\pickup_expiry.php"
 * Example (Linux cron, every 10 minutes):
 *   (run every 10 minutes) /usr/bin/php /path/to/site/cron/pickup_expiry.php >> /path/to/logs/pickup_expiry.log 2>&1
 */
if (php_sapi_name() !== 'cli' && !defined('HP_ALLOW_WEB_CRON')) {
    http_response_code(403);
    echo "Forbidden";
    exit;
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database_connect.php';
require_once __DIR__ . '/../includes/pickup_helper.php';

Config::load();

$result = hp_auto_cancel_expired_pickups($pdo, 100);
if (PHP_SAPI !== 'cli') header('Content-Type: application/json');
echo json_encode(['ok' => true, 'ran_at' => date('c'), 'result' => $result], JSON_PRETTY_PRINT);
