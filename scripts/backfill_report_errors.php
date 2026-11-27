<?php
// Run after sql/add_file_report_errors.sql. Safe to rerun for missing/invalidated caches.
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/conf/config.php';
require_once dirname(__DIR__) . '/web_src/bean/FilePeer.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(_DATABASE_HOST_, _DATABASE_USERNAME_, _DATABASE_PASSWORD_, _DATABASE_NAME_);
$db->set_charset('utf8mb4');
$peer = new FilePeer($db);
try {
    $busyCount = 0;
    echo 'Updated records: ' . $peer->backfillReportErrors((int) ($argv[1] ?? 200), $busyCount) . PHP_EOL;
    if ($busyCount > 0) {
        echo 'Busy records skipped: ' . $busyCount . '. Run again to process them.' . PHP_EOL;
        exit(2);
    }
} finally {
    $db->close();
}
