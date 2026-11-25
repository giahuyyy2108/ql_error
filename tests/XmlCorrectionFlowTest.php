<?php
// Integration test: temporary tables and connection-scoped locks only.
require_once dirname(__DIR__) . '/web_src/bean/FilePeer.php';
require_once dirname(__DIR__) . '/conf/config.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function correctionCheck($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function correctionPeer(mysqli $db) {
    $peer = (new ReflectionClass('FilePeer'))->newInstanceWithoutConstructor();
    $property = new ReflectionProperty('FilePeer', 'connection');
    $property->setAccessible(true);
    $property->setValue($peer, $db);
    return $peer;
}
function correctionConnection() {
    $db = new mysqli(_DATABASE_HOST_, _DATABASE_USERNAME_, _DATABASE_PASSWORD_, _DATABASE_NAME_);
    $db->set_charset('utf8mb4');
    return $db;
}

$db = correctionConnection();
$other = correctionConnection();
$peer = correctionPeer($db);
$otherPeer = correctionPeer($other);
try {
    $column = $db->query("SHOW FULL COLUMNS FROM `file` LIKE 'MA_LK'")->fetch_assoc();
    correctionCheck($column && $column['Collation'] === 'utf8mb4_general_ci', 'Actual MA_LK collation differs from lock normalization');
    $prefix = 'test_' . uniqid();
    $lock = $peer->acquireImportLock($prefix . 'A');
    try {
        $busy = false;
        try {
            $unexpected = $otherPeer->acquireImportLock($prefix . 'á ');
            $otherPeer->releaseImportLock($unexpected);
        } catch (XmlImportBusyException $exception) {
            $busy = true;
        }
        correctionCheck($busy, 'Case/accent/trailing-space variants must share the same lock');
        $different = $otherPeer->acquireImportLock($prefix . 'B');
        $otherPeer->releaseImportLock($different);
    } finally {
        $peer->releaseImportLock($lock);
    }
    $again = $otherPeer->acquireImportLock($prefix . 'á');
    correctionCheck($again === $lock, 'Lock is reusable after release');
    $otherPeer->releaseImportLock($again);

    $db->query("CREATE TEMPORARY TABLE file (id INT PRIMARY KEY, ten VARCHAR(50), MA_LK VARCHAR(50), MA_BN VARCHAR(50), NGAY_LAP VARCHAR(20), kichthuoc INT, file_path VARCHAR(100), processing_status VARCHAR(30), validation_result TEXT, thongtin_bn TEXT, id_khoa VARCHAR(20), update_at DATETIME) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $db->query("CREATE TEMPORARY TABLE khoa_phong (ma VARCHAR(20), ten VARCHAR(50)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $db->query("CREATE TEMPORARY TABLE file_history (id INT PRIMARY KEY, file_id INT, ma_lk VARCHAR(50), replaced_at DATETIME, old_validation_result TEXT) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->query("CREATE TEMPORARY TABLE file_audit_logs (id INT PRIMARY KEY, file_id INT, ma_lk VARCHAR(50), action VARCHAR(50), error_detail TEXT, created_at DATETIME) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $error = '[{"file_type":"XML1","error_count":1,"errors":[{"field_name":"MA_TEST","severity":"error"}]}]';
    $warning = '[{"error_count":0,"warning_count":1}]';
    $db->query("INSERT INTO khoa_phong VALUES ('K1','Test 1'),('K2','Test 2')");
    $insert = $db->prepare("INSERT INTO file (id, MA_LK, MA_BN, NGAY_LAP, processing_status, validation_result, id_khoa, update_at) VALUES (?, ?, 'BN_TEST', '20241125', ?, ?, ?, ?)");
    foreach (array(1 => $warning, 2 => $error, 3 => $error, 4 => $warning, 5 => $warning, 6 => $error, 7 => $warning) as $id => $validation) {
        $maLk = 'record' . $id;
        $status = $validation === $error ? 'failed' : 'processed';
        $khoa = $id === 6 ? 'K2' : 'K1';
        $date = $id === 7 ? '2024-11-26 00:00:00' : '2024-11-25 12:00:00';
        $insert->bind_param('isssss', $id, $maLk, $status, $validation, $khoa, $date);
        $insert->execute();
    }
    $insert->close();
    $history = $db->prepare("INSERT INTO file_history VALUES (?, ?, ?, '2024-11-25 11:00:00', ?)");
    foreach (array(3, 4) as $id) {
        $maLk = 'record' . $id;
        $history->bind_param('iiss', $id, $id, $maLk, $error);
        $history->execute();
    }
    $history->close();
    $db->query("INSERT INTO file_audit_logs VALUES (1,99,'record1','UPDATE','Old deleted record','2024-11-25'),(2,1,'record1','DELETE','Deleted','2024-11-25'),(3,5,'record5','REVALIDATE_BEFORE','Previous error','2024-11-25')");
    $rows = $peer->getAllFileReportRows('2024-11-25', null, 'K1');
    correctionCheck(array_column($rows, 'correction_status', 'ma_lk') === array(
        'record5' => 'DA_SUA', 'record4' => 'DA_SUA', 'record3' => 'SUA_CHUA_DAT',
        'record2' => 'CHUA_SUA', 'record1' => 'KHONG_LOI'), 'Four correction states and audit isolation');
    correctionCheck($rows[4]['warning_count'] === 1 && $rows[4]['date'] === '25.11.2024', 'Warning and uppercase column aliases');
    correctionCheck($peer->getByMaLk('RECORD1')['ma_lk'] === 'record1', 'Lookup uppercase MA_LK column');
    correctionCheck(count($peer->getAllFileReportRows('2024-11-25')) === 6, 'Date boundary and department filter');
} finally {
    $other->close();
    $db->close();
}
echo "PASS XmlCorrectionFlowTest (two connections, four correction states, history and audit isolation)\n";
