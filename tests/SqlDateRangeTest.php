<?php
// Integration test: temporary tables only; no application records are changed.
// Run: C:\xampp\php\php.exe tests/SqlDateRangeTest.php
require_once dirname(__DIR__) . '/web_src/bean/FilePeer.php';
require_once dirname(__DIR__) . '/conf/config.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(_DATABASE_HOST_, _DATABASE_USERNAME_, _DATABASE_PASSWORD_, _DATABASE_NAME_);
$db->set_charset('utf8mb4');
$db->query("CREATE TEMPORARY TABLE file (
    id INT PRIMARY KEY, ten VARCHAR(50), ma_lk VARCHAR(50), file_path VARCHAR(100),
    update_at DATETIME(6), processing_status VARCHAR(30), da_day_cong INT DEFAULT 0,
    validation_result TEXT, id_khoa VARCHAR(20), revalidation_claimed_at DATETIME NULL, revalidation_attempts INT UNSIGNED NOT NULL DEFAULT 0
)");
$db->query("CREATE TEMPORARY TABLE cong_hoso (
    id INT PRIMARY KEY, cccd VARCHAR(20), malk VARCHAR(50), ten_file VARCHAR(50),
    nguoi_day VARCHAR(50), id_khoa VARCHAR(20), ngay_day DATETIME(6)
)");
$times = array('2024-02-28 23:59:59.999999', '2024-02-29 00:00:00',
    '2024-02-29 23:59:59.999999', '2024-03-01 00:00:00');
foreach ($times as $index => $time) {
    $id = $index + 1;
    $db->query("INSERT INTO file (id, ma_lk, update_at, processing_status, validation_result, id_khoa)
        VALUES ($id, 'record$id', '$time', 'processed', '[{\"warning_count\":2}]', 'K1')");
    $db->query("INSERT INTO cong_hoso (id, malk, ngay_day) VALUES ($id, 'portal$id', '$time')");
}
$peer = (new ReflectionClass('FilePeer'))->newInstanceWithoutConstructor();
$connection = new ReflectionProperty('FilePeer', 'connection');
$connection->setAccessible(true);
$connection->setValue($peer, $db);
function checkSqlRange($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
checkSqlRange(array_column($peer->getPortalFiles('2024-02-29'), 'id') === array(2, 3), 'Portal date boundaries');
checkSqlRange(array_column($peer->getCongHosoData('2024-02-29'), 'id') === array(3, 2), 'Portal log date boundaries');
checkSqlRange(count($peer->getCongHosoData('2024-02-29', 'portal2')) === 1, 'Date and record parameter binding');
$db->query("CREATE TEMPORARY TABLE khoa_phong (ma VARCHAR(20) PRIMARY KEY, ten VARCHAR(100))");
$db->query("INSERT INTO khoa_phong VALUES ('K1', 'Department one'), ('K2', 'Department two')");
$db->query("UPDATE cong_hoso SET id_khoa='K1', cccd='0000123', nguoi_day='tester_one' WHERE id=2");
$db->query("UPDATE cong_hoso SET id_khoa='K2', cccd='0000456', nguoi_day='tester_two' WHERE id=3");
$history = $peer->getPortalHistoryPage('2024-02', 'month', '', null, 1, 50);
checkSqlRange($history['total'] === 3 && array_column($history['data'], 'id') === array(3, 2, 1), 'Portal month boundaries');
checkSqlRange($history['data'][0]['khoa_name'] === 'Department two' && $history['data'][1]['ma_bn'] === '0000123', 'Portal department name and patient identifier');
checkSqlRange($history['data'][2]['khoa_name'] === null, 'Missing department retains history');
checkSqlRange($peer->getPortalHistoryPage('2024-02-29', 'day', '0000123', 'K2', 1, 50)['total'] === 0, 'Portal search is scoped by department');
checkSqlRange($peer->getPortalHistoryPage('2024-02-29', 'day', 'tester_', 'K1', 1, 50)['total'] === 1, 'Portal search by uploader');
checkSqlRange($peer->getPortalHistoryPage('2024-02-29', 'day', '%', null, 1, 50)['total'] === 0, 'Portal search treats wildcard literally');
checkSqlRange($peer->getPortalHistoryPage('2024-02-29', 'day', 'portal3', null, 1, 50)['total'] === 1, 'Portal search by linkage code');
for ($id = 5; $id <= 55; $id++) {
    $db->query("INSERT INTO cong_hoso (id, malk, id_khoa, ngay_day) VALUES ($id, 'extra$id', 'K1', '2024-02-29 12:00:00')");
}
$history = $peer->getPortalHistoryPage('2024-02-29', 'day', '', null, 1, 50);
$nextHistory = $peer->getPortalHistoryPage('2024-02-29', 'day', '', null, 2, 50);
$cursorHistory = $peer->getPortalHistoryPage('2024-02-29', 'day', '', null, 1, 50, end($history['data'])['id']);
checkSqlRange($history['total'] === 53 && $history['pages'] === 2 && count($history['data']) === 50, 'Portal first page and total');
checkSqlRange(count($nextHistory['data']) === 3 && $nextHistory['data'] === $cursorHistory['data'], 'Portal next page and export cursor');
$progress = $peer->getRevalidationProgress('2024-02-29');
checkSqlRange($progress['total'] === 2 && $progress['warning_count'] === 4, 'Progress date boundaries');
checkSqlRange($peer->getRevalidationProgress()['total'] === 4, 'Unfiltered progress');
$db->query("UPDATE file SET processing_status = 'pending_revalidation'");
checkSqlRange(array_column($peer->claimPendingRevalidation(20, '2024-02-29', 'K1'), 'id') === array(2, 3), 'Queue date and department binding');
checkSqlRange(count($peer->claimPendingRevalidation(20, '2024-02-29')) === 0, 'Queue date-only binding');
checkSqlRange(count($peer->claimPendingRevalidation(20, null, 'K1')) === 2, 'Queue department-only binding');
$db->query("UPDATE file SET processing_status='processed', da_day_cong=1 WHERE id=2");
$db->query("UPDATE file SET processing_status='processed', da_day_cong=0 WHERE id=3");
checkSqlRange($peer->markAllForRevalidation('2024-02-29', 'K1') === 1, 'Queue only unpushed records');
checkSqlRange($db->query('SELECT processing_status FROM file WHERE id=2')->fetch_assoc()['processing_status'] === 'processed', 'Queue preserves pushed status');
$db->query("UPDATE file SET processing_status='pending_revalidation' WHERE id=2");
checkSqlRange($peer->countPendingRevalidation() === 1, 'Legacy pushed pending record excluded from queue count');
checkSqlRange(array_column($peer->getPendingRevalidation(20), 'id') === array(3), 'Legacy pushed pending record excluded from queue listing');
checkSqlRange($peer->getRevalidationProgress('2024-02-29')['remaining'] === 1, 'Progress excludes pushed pending record');
checkSqlRange(array_column($peer->claimPendingRevalidation(20, '2024-02-29', 'K1'), 'id') === array(3), 'Worker cannot claim pushed pending record');
$db->query("UPDATE file SET processing_status='revalidating', revalidation_claimed_at=NULL WHERE id=2");
checkSqlRange(count($peer->claimPendingRevalidation(20, '2024-02-29', 'K1')) === 0, 'Worker cannot recover pushed revalidation lease');
checkSqlRange($db->query('SELECT processing_status FROM file WHERE id=2')->fetch_assoc()['processing_status'] === 'revalidating', 'Lease recovery preserves pushed record');
checkSqlRange($peer->getRevalidationAttempts(3) === 1, 'Explicit requeue resets attempts');
for ($attempt = 2; $attempt <= 4; $attempt++) {
    $db->query("UPDATE file SET revalidation_claimed_at=DATE_SUB(NOW(), INTERVAL 901 SECOND) WHERE id=3");
    $claimed = $peer->claimPendingRevalidation(1, '2024-02-29', 'K1');
    checkSqlRange(count($claimed) === 1 && $claimed[0]['revalidation_attempts'] === $attempt
        && $peer->getRevalidationAttempts(3) === $attempt, 'Lease recovery retains durable attempt count');
}
$db->close();
echo "PASS SqlDateRangeTest (temporary tables, leap day, midnight boundaries, progress and queue filters)\n";
