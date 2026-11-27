<?php
// Integration test: temporary tables and connection-scoped locks only.
require_once dirname(__DIR__) . '/web_src/bean/FilePeer.php';
require_once dirname(__DIR__) . '/conf/config.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function correctionCheck($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function correctionPeer(mysqli $db, $class = 'FilePeer') {
    $peer = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    $property = new ReflectionProperty('FilePeer', 'connection');
    $property->setAccessible(true);
    $property->setValue($peer, $db);
    return $peer;
}
class UncertainPortalCommitPeer extends FilePeer {
    public function commitImportTransaction() {
        parent::commitImportTransaction();
        throw new RuntimeException('Simulated lost commit response');
    }
}
class ChangedXmlPortalPeer extends FilePeer {
    public $source;
    public function markPortalPushed($id) {
        $result = parent::markPortalPushed($id);
        file_put_contents($this->source, "\n", FILE_APPEND);
        return $result;
    }
}
class ChangedXmlAfterCommitPeer extends FilePeer {
    public $source;
    public function commitImportTransaction() {
        parent::commitImportTransaction();
        file_put_contents($this->source, "\n", FILE_APPEND);
    }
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

    $db->query("CREATE TEMPORARY TABLE file (id INT AUTO_INCREMENT PRIMARY KEY, ten VARCHAR(50), MA_LK VARCHAR(50), MA_BN VARCHAR(50), NGAY_LAP VARCHAR(20), kichthuoc INT, file_path VARCHAR(100), processing_status VARCHAR(30), validation_result TEXT, thongtin_bn TEXT, id_khoa VARCHAR(20), update_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, create_at DATETIME DEFAULT CURRENT_TIMESTAMP, ho_ten VARCHAR(50), da_day_cong INT DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $db->query("CREATE TEMPORARY TABLE khoa_phong (ma VARCHAR(20), ten VARCHAR(50), ma_khoa_goc VARCHAR(20) DEFAULT NULL, is_active INT DEFAULT 1) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $db->query("CREATE TEMPORARY TABLE file_history (id INT PRIMARY KEY, file_id INT, ma_lk VARCHAR(50), replaced_at DATETIME, old_validation_result TEXT) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->query("CREATE TEMPORARY TABLE file_audit_logs (id INT AUTO_INCREMENT PRIMARY KEY, file_id INT, ma_lk VARCHAR(50), action VARCHAR(50), error_detail TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, username VARCHAR(50), khoa_name VARCHAR(50), file_name VARCHAR(100), file_path_old VARCHAR(100), file_path_new VARCHAR(100)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->query("CREATE TEMPORARY TABLE xml_upload_queue (file_name VARCHAR(100), username VARCHAR(50))");
    $migration = file_get_contents(dirname(__DIR__) . '/sql/add_file_correction_status.sql');
    foreach (explode(';', $migration) as $sql) {
        if (trim($sql) !== '') $db->query($sql);
    }
    $db->query(explode(';', file_get_contents(dirname(__DIR__) . '/sql/add_file_report_errors.sql'))[0]);
    $error = '[{"file_type":"XML1","error_count":1,"errors":[{"field_name":"MA_TEST","severity":"error"}]}]';
    $warning = '[{"error_count":0,"warning_count":1}]';
    $db->query("INSERT INTO khoa_phong (ma,ten) VALUES ('K1','Test 1'),('K2','Test 2')");
    $db->query("INSERT INTO khoa_phong (ma,ten,ma_khoa_goc) VALUES ('K1-child','Test child','K1')");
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
    $db->query("INSERT INTO file_audit_logs (id,file_id,ma_lk,action,error_detail,created_at) VALUES (1,99,'record1','UPDATE','Old deleted record','2024-11-25'),(2,1,'record1','DELETE','Deleted','2024-11-25'),(3,5,'record5','REVALIDATE_BEFORE','Previous error','2024-11-25')");
    $db->query("CREATE TEMPORARY TABLE `user` (username VARCHAR(50), adminType INT, id_khoa VARCHAR(20))");
    $db->query("INSERT INTO `user` VALUES ('test-admin', 1, 'K2'),('test-all-null', 0, NULL),('test-all-empty', 0, ''),('test-root', 0, 'K1'),('test-child', 0, 'K1-child'),('test-invalid', 0, 'UNKNOWN')");
    foreach (array('test-admin', 'test-all-null', 'test-all-empty') as $username) {
        correctionCheck($peer->getCurrentUserKhoa($username) === null, 'Hospital-wide scope: ' . $username);
        $peer->assertImportKhoa($username, 'K1', array('id_khoa' => 'K2'));
        correctionCheck($peer->getByIdForKhoa(6, $peer->getCurrentUserKhoa($username)) !== false, 'Hospital-wide detail');
        correctionCheck(in_array(6, $peer->getDeletableByKhoaDate('2024-11-25', $peer->getCurrentUserKhoa($username)), true), 'Hospital-wide delete candidates');
    }
    foreach (array('test-root', 'test-child') as $username) {
        $scope = $peer->getCurrentUserKhoa($username);
        correctionCheck($scope === 'K1', 'Assigned root scope');
        $peer->assertImportKhoa($username, 'K1', array('id_khoa' => 'K1'));
        correctionCheck($peer->getByIdForKhoa(6, $scope) === false, 'Cross-department detail denied');
        correctionCheck(!in_array(6, $peer->getDeletableByKhoaDate('2024-11-25', $scope), true), 'Cross-department delete candidates excluded');
        foreach (array(array('K2', null), array('K1', array('id_khoa' => 'K2'))) as $attempt) {
            $rejected = false;
            try {
                $peer->assertImportKhoa($username, $attempt[0], $attempt[1]);
            } catch (XmlImportRejectedException $exception) {
                $rejected = true;
            }
            correctionCheck($rejected, 'Cross-department import or replacement denied');
        }
    }
    foreach (array('test-missing', 'test-invalid') as $username) {
        $rejected = false;
        try {
            $peer->assertImportKhoa($username, 'K1', null);
        } catch (XmlImportRejectedException $exception) {
            $rejected = true;
        }
        correctionCheck($rejected, 'Unknown user or department denied');
    }
    $_SESSION = array('AdminType' => 1, 'sUserName' => 'test-admin');
    $db->query("UPDATE file SET ten='test_100%.xml', thongtin_bn='{" . '"maThe":"TEST","ngaySinh":"19900101","gioiTinh":"1","maSoBHXH":"001","diaChi":"Test"' . "}', update_at=update_at WHERE id=1");
    $legacyList = $peer->getList('2024-11-25');
    $legacyHoso = $peer->getListByKhoa('2024-11-25', 'K1');
    correctionCheck(array_column($legacyList, 'id') === array(6, 5, 4, 3, 2, 1), 'File list date and ordering');
    correctionCheck(array_column($legacyHoso, 'id') === array(5, 4, 3, 2, 1), 'Hoso department scope');
    correctionCheck(array_column($peer->getList('2024-11-26', '_100%'), 'id') === array(1), 'Literal wildcard search across dates');
    correctionCheck(!$peer->getListByKhoa('2024-11-26', 'K2', '_100%'), 'Search department scope');
    $page = $peer->getListPage('2024-11-25', '', array('draw' => 3, 'start' => 2, 'length' => 2));
    correctionCheck($page['draw'] === 3 && $page['recordsTotal'] === 6 && $page['recordsFiltered'] === 6
        && $page['data'] === array_slice($legacyList, 2, 2), 'File pagination and total');
    correctionCheck($page['statistics']['warnings'] === array_sum(array_column($legacyList, 'warning_count')),
        'Legacy warning aggregate covers all pages');
    $fileMonthRows = $peer->getList('2024-11', '', null, 'month');
    $fileMonthPage = $peer->getListPage('2024-11', '', array('length' => 2), null, false, null, 'month');
    correctionCheck(count($fileMonthRows) === 7 && in_array(7, array_column($fileMonthRows, 'id'))
        && $fileMonthPage['recordsTotal'] === 7 && $fileMonthPage['recordsFiltered'] === 7
        && $fileMonthPage['data'] === array_slice($fileMonthRows, 0, 2), 'File monthly pagination across days');
    correctionCheck($fileMonthPage['statistics']['total'] === 7 && $fileMonthPage['statistics']['success'] === 4
        && $fileMonthPage['statistics']['failed'] === 3
        && $fileMonthPage['statistics']['warnings'] === array_sum(array_column($fileMonthRows, 'warning_count')),
        'File monthly statistics cover all pages');
    $emptyFileMonth = $peer->getListPage('2024-12', '', array('length' => 2), null, false, null, 'month');
    correctionCheck($emptyFileMonth['recordsFiltered'] === 0 && !$emptyFileMonth['data']
        && array_sum($emptyFileMonth['statistics']) === 0, 'File empty month');
    $monthSearch = $peer->getListPage('2024-12', '_100%', array('length' => 2), null, false, null, 'month');
    correctionCheck(array_column($monthSearch['data'], 'id') === array(1)
        && $monthSearch['statistics']['total'] === 0, 'File global search and selected-month statistics');
    $page = $peer->getListPage('2024-11-26', '_100%', array('start' => 0, 'length' => 1), 'K1', true);
    correctionCheck($page['recordsTotal'] === 6 && $page['recordsFiltered'] === 1
        && array_column($page['data'], 'id') === array(1), 'Hoso scoped literal search across dates');
    correctionCheck($page['statistics']['total'] === 1 && $page['statistics']['success'] === 1
        && $page['statistics']['failed'] === 0 && $page['statistics']['warnings'] === $legacyHoso[4]['warning_count'],
        'Hoso search statistics match the filtered result');
    $monthRows = $peer->getListByKhoa('2024-11', 'K1', '', 'month');
    $page = $peer->getListPage('2024-11', '', array('start' => 0, 'length' => 2), 'K1', true, null, 'month');
    correctionCheck(count($monthRows) === 6 && in_array(7, array_column($monthRows, 'id'))
        && !in_array(6, array_column($monthRows, 'id')) && $page['recordsTotal'] === 6
        && $page['recordsFiltered'] === 6 && $page['data'] === array_slice($monthRows, 0, 2),
        'Hoso monthly pagination includes multiple days and preserves department scope');
    correctionCheck($page['statistics']['total'] === 6 && $page['statistics']['success'] === 4
        && $page['statistics']['failed'] === 2 && $page['statistics']['processing'] === 0
        && $page['statistics']['warnings'] === array_sum(array_column($monthRows, 'warning_count')),
        'Hoso monthly statistics cover all pages and respect department scope');
    $page = $peer->getListPage('2024-12', '', array('length' => 2), 'K1', true, null, 'month');
    correctionCheck($page['recordsFiltered'] === 0 && !$page['data'], 'Hoso excludes other months');
    correctionCheck(array_sum($page['statistics']) === 0, 'Hoso empty month statistics are zero');
    $page = $peer->getListPage('2024-11-25', '', array('length' => 2, 'order' => array(array('column' => 6, 'dir' => 'desc'))));
    $expected = $legacyList;
    usort($expected, function ($a, $b) { return $b['error_count'] <=> $a['error_count']; });
    correctionCheck($page['data'] === array_slice($expected, 0, 2), 'Legacy sort before pagination');
    $rows = $peer->getAllFileReportRows('2024-11-25', null, 'K1');
    correctionCheck(array_column($rows, 'correction_status', 'ma_lk') === array(
        'record5' => 'DA_SUA', 'record4' => 'DA_SUA', 'record3' => 'SUA_CHUA_DAT',
        'record2' => 'CHUA_SUA', 'record1' => 'KHONG_LOI'), 'Four correction states and audit isolation');
    correctionCheck($rows[4]['warning_count'] === 1 && $rows[4]['date'] === '25.11.2024', 'Warning and uppercase column aliases');
    correctionCheck($peer->getByMaLk('RECORD1')['ma_lk'] === 'record1', 'Lookup uppercase MA_LK column');
    correctionCheck(count($peer->getAllFileReportRows('2024-11-25')) === 6, 'Date boundary and department filter');
    $reportErrors = $peer->getErrorReportRows('2024-11-25', null, 'K1');
    $chart = (array) $peer->getErrorReportChart('2024-11-25', null, 'K1');
    correctionCheck(count($reportErrors) === 2 && $chart['unknown']['count'] === 2
        && $chart['unknown']['severity'] === 'error', 'Chart includes only scoped errors');
    $reportDates = $db->query('SELECT id, update_at FROM file ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    correctionCheck($peer->backfillReportErrors(2) === 7 && $peer->backfillReportErrors(2) === 0, 'Compact report backfill and idempotence');
    correctionCheck($reportDates === $db->query('SELECT id, update_at FROM file ORDER BY id')->fetch_all(MYSQLI_ASSOC), 'Compact report preserves dates');
    correctionCheck($reportErrors === $peer->getErrorReportRows('2024-11-25', null, 'K1')
        && $chart === (array) $peer->getErrorReportChart('2024-11-25', null, 'K1'), 'Compact errors and chart equal raw report');
    correctionCheck($db->query('SELECT report_errors FROM file WHERE id=1')->fetch_assoc()['report_errors'] === '[]', 'Empty report cached');
    $db->query("UPDATE file SET report_errors='{}', update_at=update_at WHERE id=2");
    correctionCheck($reportErrors === $peer->getErrorReportRows('2024-11-25', null, 'K1'), 'Incomplete compact report falls back to raw');
    $chartFiles = $peer->getAllFileReportRows('2024-11-25', null, 'K1', true);
    correctionCheck(count($chartFiles) === count($rows) && $chartFiles[0] === array_intersect_key($rows[0], $chartFiles[0])
        && !isset($chartFiles[0]['ma_the_bhyt']), 'Chart projection preserves display values');
    $reportPageChecks = function () use ($peer) {
        $stats = $peer->getReportStatistics('2024-11-25', null, 'K1');
        correctionCheck($stats === array('KHONG_LOI' => 1, 'CHUA_SUA' => 1, 'SUA_CHUA_DAT' => 1,
            'DA_SUA' => 2, 'CHUA_XAC_DINH' => 0, 'total' => 5), 'Report status totals');
        $page = $peer->getReportFilesPage('2024-11-25', null, 'K1', array('draw' => 4, 'length' => 2));
        correctionCheck($page['draw'] === 4 && $page['recordsTotal'] === 5 && $page['recordsFiltered'] === 5
            && array_column($page['data'], 'ma_lk') === array('record3', 'record2')
            && array_column($page['data'], 'id') === array(3, 2), 'Report severity and first page');
        $detail = $peer->getReportFileDetail('2024-11-25', null, 'K1', 2);
        correctionCheck($detail['ma_lk'] === 'record2' && $detail['khoa_name'] === 'Test 1'
            && $detail['errors'][0]['field'] === 'MA_TEST' && $detail['validation_available'], 'Report file detail and validation');
        correctionCheck($detail['correction_status'] === 1 && $detail['error_count'] === 1
            && $detail['warning_count'] === 0 && !isset($detail['validation_result'], $detail['thongtin_bn']), 'Report detail correction totals and projection');
        $patient = $peer->getReportFileDetail('2024-11-25', null, 'K1', 1);
        correctionCheck($patient['ma_bn'] === 'BN_TEST' && $patient['ma_the_bhyt'] === 'TEST'
            && $patient['ngay_sinh'] === '19900101' && $patient['gioi_tinh'] === '1'
            && $patient['ma_so_bhxh'] === '001' && $patient['dia_chi'] === 'Test', 'Report detail stored patient fields');
        $fixedDetail = $peer->getReportFileDetail('2024-11-25', null, 'K1', 5);
        correctionCheck($fixedDetail['correction_status'] === 3 && $fixedDetail['warning_count'] === 1
            && $fixedDetail['previous_error_detail'] === 'Previous error', 'Report detail fixed status and prior error');
        correctionCheck($peer->getReportFileDetail('2024-11-25', null, 'K1', 6) === null
            && $peer->getReportFileDetail('2024-11-25', null, 'K1', 7) === null, 'Report detail denies other department and date');
        $page = $peer->getReportFilesPage('2024-11-25', null, 'K1', array('start' => 2, 'length' => 2));
        correctionCheck(array_column($page['data'], 'ma_lk') === array('record5', 'record4'), 'Report second page');
        $page = $peer->getReportFilesPage('2024-11-25', null, 'K1', array('length' => 1,
            'order' => array(array('column' => 1, 'dir' => 'asc'))));
        correctionCheck(array_column($page['data'], 'ma_lk') === array('record1'), 'Report global sorting');
        $page = $peer->getReportFilesPage('2024-11-25', null, 'K1', array('search' => array('value' => 'record2')));
        correctionCheck($page['recordsTotal'] === 5 && $page['recordsFiltered'] === 1
            && array_column($page['data'], 'ma_lk') === array('record2'), 'Report search within scope');
        $page = $peer->getReportFilesPage('2024-11-25', null, 'K1', array('search' => array('value' => '%')));
        correctionCheck($page['recordsFiltered'] === 0, 'Report literal wildcard search');
        $page = $peer->getReportFilesPage('2024-11-26', null, 'K2', array());
        correctionCheck($page['recordsTotal'] === 0 && $page['data'] === array(), 'Report empty scope');
    };
    $reportPageChecks();
    correctionCheck((array) $peer->getErrorReportChart('2024-11-26', null, 'K2') === array(), 'Empty chart scope');
    $beforeDates = $db->query('SELECT id, update_at FROM file ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $busyCount = 0;
    $busyLock = $otherPeer->acquireImportLock('record2');
    try {
        correctionCheck($peer->backfillCorrectionStates(2, $busyCount) === 6 && $busyCount === 1, 'Backfill skips a busy record');
    } finally {
        $otherPeer->releaseImportLock($busyLock);
    }
    correctionCheck($peer->backfillCorrectionStates(2, $busyCount) === 1 && $busyCount === 0, 'Backfill retries remaining legacy record');
    correctionCheck($peer->backfillCorrectionStates(2) === 0, 'Backfill is idempotent');
    correctionCheck($beforeDates === $db->query('SELECT id, update_at FROM file ORDER BY id')->fetch_all(MYSQLI_ASSOC), 'Backfill preserves report date');
    correctionCheck($rows === $peer->getAllFileReportRows('2024-11-25', null, 'K1'), 'Cached report equals legacy report');
    $reportPageChecks();
    correctionCheck($reportErrors === $peer->getErrorReportRows('2024-11-25', null, 'K1')
        && $chart === (array) $peer->getErrorReportChart('2024-11-25', null, 'K1'), 'Report and chart unchanged after backfill');
    correctionCheck($legacyList === $peer->getList('2024-11-25'), 'File list persisted summary equals legacy JSON');
    correctionCheck($legacyHoso === $peer->getListByKhoa('2024-11-25', 'K1'), 'Hoso persisted summary and incomplete patient fallback equal legacy JSON');
    $page = $peer->getListPage('2024-11-25', '', array('length' => 2, 'order' => array(array('column' => 6, 'dir' => 'desc'))));
    correctionCheck($page['data'] === array_slice($expected, 0, 2), 'Persisted SQL sort before pagination');
    $page = $peer->getListPage('2024-11-25', '', array('start' => 2, 'length' => 2), 'K1', true);
    correctionCheck($page['recordsFiltered'] === 5 && $page['statistics']['deletable'] === 5
        && $page['data'] === array_slice($legacyHoso, 2, 2), 'Hoso pagination and deletable count');
    $db->query("UPDATE file SET report_summary='{}', update_at=update_at WHERE id=1");
    $reportPageChecks();
    correctionCheck($legacyList === $peer->getList('2024-11-25'), 'Incomplete summary falls back to validation JSON');
    correctionCheck($legacyHoso === $peer->getListByKhoa('2024-11-25', 'K1'), 'Hoso incomplete summary fallback');
    correctionCheck(count($peer->getAuditLogs(1, 'K1')) === 1 && !$peer->getAuditLogs(1, 'K2'), 'Audit ID and department isolation');
    $reportAudit = $peer->getReportFileAuditLogs('2024-11-25', null, 'K1', 5);
    correctionCheck($reportAudit === $peer->getAuditLogs(5, 'K1') && count($reportAudit) === 1
        && $reportAudit[0]['action'] === 'REVALIDATE_BEFORE', 'Report audit shows the scoped file history');
    correctionCheck($peer->getReportFileAuditLogs('2024-11-25', null, 'K1', 2) === array()
        && $peer->getReportFileAuditLogs('2024-11-25', null, 'K2', 5) === null
        && $peer->getReportFileAuditLogs('2024-11-26', null, 'K1', 5) === null
        && $peer->getReportFileAuditLogs('2024-11-25', null, null, 99) === null,
        'Report audit distinguishes empty history and out-of-scope files');

    for ($i = 1; $i <= 42; $i++) {
        $db->query("INSERT INTO file_audit_logs (file_id,ma_lk,action,error_detail,created_at)
            VALUES (5,'record5','UPDATE','Log $i','2024-11-25 12:00:00')");
    }
    $auditPage1 = $peer->getReportFileAuditLogs('2024-11-25', null, 'K1', 5, array());
    $auditPage2 = $peer->getReportFileAuditLogs('2024-11-25', null, 'K1', 5, array('page' => 2));
    $auditPage3 = $peer->getReportFileAuditLogs('2024-11-25', null, 'K1', 5, array('page' => 999));
    correctionCheck($auditPage1['total'] === 43 && $auditPage1['page_size'] === 20
        && count($auditPage1['rows']) === 20 && $auditPage1['rows'][0]['error_detail'] === 'Log 42'
        && count($auditPage2['rows']) === 20 && $auditPage2['rows'][0]['error_detail'] === 'Log 22'
        && $auditPage3['page'] === 3 && count($auditPage3['rows']) === 3
        && $auditPage3['rows'][2]['error_detail'] === 'Previous error', 'Report audit paginates in stable newest-first order');
    $auditEmpty = $peer->getReportFileAuditLogs('2024-11-25', null, 'K1', 2, array('page' => -1));
    correctionCheck($auditEmpty === array('rows' => array(), 'total' => 0, 'page' => 1, 'page_size' => 20)
        && $peer->getReportFileAuditLogs('2024-11-25', null, 'K2', 5, array()) === null
        && $peer->getReportFileAuditLogs('2024-11-26', null, 'K1', 5, array()) === null
        && $peer->getReportFileAuditLogs('2024-11-25', null, 'K1', 99, array()) === null,
        'Report audit pagination preserves date and department scope');

    $legacyPatientJson = json_encode(array(array('file_type' => 'XML1', 'valid_fields' => array(
        array('field_name' => 'HO_TEN', 'value' => 'Legacy Patient'),
        array('field_name' => 'MA_THE_BHYT', 'value' => 'LEGACY_CARD'),
        array('field_name' => 'NGAY_VAO', 'value' => '202411250800'),
        array('field_name' => 'NGAY_RA', 'value' => '202411251200')
    ))));
    $legacyPatientUpdate = $db->prepare('UPDATE file SET validation_result=?, thongtin_bn=NULL, ho_ten=NULL, update_at=update_at WHERE id=4');
    $legacyPatientUpdate->bind_param('s', $legacyPatientJson);
    $legacyPatientUpdate->execute();
    $legacyPatientUpdate->close();
    $legacyPatient = $peer->getReportFileDetail('2024-11-25', null, 'K1', 4);
    correctionCheck($legacyPatient['ho_ten'] === 'Legacy Patient' && $legacyPatient['ma_the_bhyt'] === 'LEGACY_CARD'
        && $legacyPatient['ngay_vao'] === '202411250800' && $legacyPatient['ngay_ra'] === '202411251200',
        'Report detail falls back to XML1 validation fields');

    $failed = json_decode($error, true);
    $clean = json_decode($warning, true);
    $peer->beginImportTransaction();
    $id = $peer->insert('test.xml', 'new-record', 1, 'test.xml', $failed, 'failed', null, null, null, null, 'K1');
    $state = $peer->correctionSnapshot($peer->getById($id));
    correctionCheck($state['status'] === 1 && $state['errors'] === 1 && $state['count'] === 0, 'Failed import');
    $peer->saveAuditLog($id, 'new-record', 'test.xml', 'CREATE', null, 'test.xml', 'test error', 'test', 'Test 1',
        $peer->correctionAuditChange(null, $id, microtime(true)));
    $peer->replaceImportedFile($id, 'test.xml', 1, 'test.xml', $failed, 'failed', null, null, null, null, 'K1');
    correctionCheck(count(json_decode($db->query("SELECT report_errors FROM file WHERE id=$id")->fetch_assoc()['report_errors'], true)['errors']) === 1, 'Replacement persists compact errors');
    $retry = $peer->correctionSnapshot($peer->getById($id));
    correctionCheck($retry['status'] === 2 && $retry['count'] === 1, 'Failed replacement');
    $peer->replaceImportedFile($id, 'test.xml', 1, 'test.xml', $clean, 'processed', null, null, null, null, 'K1');
    correctionCheck($db->query("SELECT report_errors FROM file WHERE id=$id")->fetch_assoc()['report_errors'] === '[]', 'Fixed replacement clears report errors');
    $fixed = $peer->correctionSnapshot($peer->getById($id));
    correctionCheck($fixed['status'] === 3 && $fixed['count'] === 2 && $fixed['warnings'] === 1 && $fixed['corrected_at'], 'Successful replacement');
    $peer->saveAuditLog($id, 'new-record', 'test.xml', 'UPDATE', 'test.xml', 'test.xml', null, 'test', 'Test 1',
        $peer->correctionAuditChange($retry, $id, microtime(true)));
    $peer->updateValidationResult($id, $clean);
    correctionCheck($peer->correctionSnapshot($peer->getById($id)) === $fixed, 'Revalidation retains correction state');
    correctionCheck($db->query("SELECT report_errors FROM file WHERE id=$id")->fetch_assoc()['report_errors'] === '[]', 'Revalidation refreshes compact report');
    $logs = $peer->getAuditLogs($id, 'K1');
    correctionCheck(count($logs) === 2 && (int) $logs[0]['old_status'] === 2 && (int) $logs[0]['new_status'] === 3
        && (int) $logs[0]['new_warning_count'] === 1 && $logs[1]['old_status'] === null, 'Audit before and after values');
    $peer->rollbackImportTransaction();
    correctionCheck(!$peer->getById($id) && !$peer->getAuditLogs($id), 'Rollback removes state and audit together');
    $warningOnly = array(array('errors' => array(array('severity' => 'warning', 'field_name' => 'TEST'))));
    $id = $peer->insert('test-warning.xml', 'warning-record', 1, 'test-warning.xml', $warningOnly, 'processed', null, null, null, null, 'K1');
    $state = $peer->correctionSnapshot($peer->getById($id));
    correctionCheck($state['status'] === 0 && $state['warnings'] === 1 && $state['errors'] === 0, 'Warning-only fallback');
    correctionCheck(!$peer->deleteOneForKhoaDate(6, '2024-11-25', $peer->getCurrentUserKhoa('test-child')), 'Cross-department delete denied');
    correctionCheck($peer->deleteOneForKhoaDate(6, '2024-11-25', $peer->getCurrentUserKhoa('test-all-null')), 'Hospital-wide delete permitted');
    correctionCheck(!$peer->getByIdForKhoa(6, null), 'Deleted temporary record is absent');
    $db->query("INSERT INTO file (id, ten, MA_LK, id_khoa, da_day_cong) VALUES (101,'test-a.xml','bulk-a','K1',0),(102,'test-b.xml','bulk-b','K2',0),(103,'test-c.xml','bulk-c','K1',1),(104,'test-d.xml','bulk-d','K2',0),(105,'test-e.xml','bulk-e','K1',0)");
    foreach (array(
        array(array(101, 102), 'test-child'),
        array(array(101, 103), 'test-admin'),
        array(array(101, 999), 'test-all-null'),
        array(array(101), 'test-missing'),
        array(array(101), 'test-invalid')
    ) as $attempt) {
        $rejected = false;
        try {
            $peer->deleteMany($attempt[0], $attempt[1]);
        } catch (RuntimeException $exception) {
            $rejected = true;
        }
        correctionCheck($rejected, 'Invalid bulk delete rejected: ' . $attempt[1]);
        correctionCheck((int) $db->query('SELECT COUNT(*) AS total FROM file WHERE id BETWEEN 101 AND 105')->fetch_assoc()['total'] === 5, 'Rejected bulk delete preserves all rows');
        correctionCheck((int) $db->query('SELECT COUNT(*) AS total FROM file_audit_logs WHERE file_id BETWEEN 101 AND 105')->fetch_assoc()['total'] === 0, 'Rejected bulk delete creates no audit entries');
    }
    correctionCheck($peer->deleteMany(array(101, 101), 'test-child') === 1, 'Assigned user can delete own department');
    correctionCheck($peer->deleteMany(array(102, 105), 'test-all-empty') === 2, 'Unassigned user can delete across departments');
    correctionCheck($peer->deleteMany(array(104), 'test-admin') === 1, 'Administrator can delete across departments');
    correctionCheck((int) $db->query('SELECT COUNT(*) AS total FROM file WHERE id BETWEEN 101 AND 105')->fetch_assoc()['total'] === 1 && $peer->getById(103), 'Pushed record remains');
    correctionCheck((int) $db->query("SELECT COUNT(*) AS total FROM file_audit_logs WHERE file_id BETWEEN 101 AND 105 AND action='DELETE'")->fetch_assoc()['total'] === 4, 'Successful bulk delete logs each deleted record');

    $db->query("CREATE TEMPORARY TABLE cong_hoso (malk VARCHAR(50)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $portalClean = '[{"error_count":0,"warning_count":0}]';
    $portalCases = array(
        201 => array('processed', $portalClean, 'K1'),
        202 => array('processed', $warning, 'K1'),
        203 => array('processed', '[{"error_count":1,"warning_count":0}]', 'K1'),
        204 => array('processing', $portalClean, 'K1'),
        205 => array('pending_revalidation', $portalClean, 'K1'),
        206 => array('revalidating', $portalClean, 'K1'),
        207 => array('failed', $portalClean, 'K1'),
        208 => array('processed', '{broken', 'K1'),
        209 => array('processed', '[]', 'K1'),
        210 => array('processed', '[{}]', 'K1'),
        211 => array('processed', $portalClean, 'K2'),
        212 => array('processed', $portalClean, 'K1'),
        213 => array('processed', $portalClean, 'K1'),
        214 => array('processed', '{"0":{"error_count":0,"warning_count":0}}', 'K1'),
        215 => array('processed', '[{"error_count":-1,"warning_count":0}]', 'K1'),
        216 => array('processed', null, 'K1')
    );
    $portalInsert = $db->prepare('INSERT INTO file (id, ma_lk, processing_status, validation_result, id_khoa) VALUES (?, ?, ?, ?, ?)');
    foreach ($portalCases as $portalId => $portalCase) {
        $maLk = 'portal-test-' . $portalId;
        list($status, $validation, $khoa) = $portalCase;
        $portalInsert->bind_param('issss', $portalId, $maLk, $status, $validation, $khoa);
        $portalInsert->execute();
    }
    $portalInsert->close();
    $db->query('UPDATE file SET da_day_cong=1 WHERE id=212');
    $db->query("INSERT INTO cong_hoso VALUES ('portal-test-213')");
    $portalIds = array_merge(array_keys($portalCases), array(201, 999));
    $rejected = array();
    $eligible = $peer->getPortalFilesByIds($portalIds, false, 'K1', $rejected);
    correctionCheck(array_map('intval', array_column($eligible, 'id')) === array(201), 'Portal accepts only processed clean records in scope');
    correctionCheck(array_sum($rejected) === 16 && count($rejected) === 5, 'Portal counts distinct rejected IDs and reasons');
    $eligible = $peer->getPortalFilesByIds($portalIds, true, 'K1', $rejected);
    correctionCheck(array_map('intval', array_column($eligible, 'id')) === array(201, 202), 'Warning confirmation cannot bypass errors or unfinished checks');
    correctionCheck(array_sum($rejected) === 15, 'Portal warning confirmation rejection count');
    $eligible = $peer->getPortalFilesByIds($portalIds, false, null, $rejected);
    correctionCheck(array_map('intval', array_column($eligible, 'id')) === array(201, 211), 'Whole-hospital scope can push clean records across departments');

    require_once dirname(__DIR__) . '/web_src/common/PortalService.php';
    $db->query('DROP TEMPORARY TABLE cong_hoso');
    $db->query('CREATE TEMPORARY TABLE cong_hoso (cccd VARCHAR(50), malk VARCHAR(50) PRIMARY KEY, ten_file VARCHAR(100), noidung LONGTEXT, nguoi_day VARCHAR(50), id_khoa VARCHAR(20)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
    $db->query('CREATE TEMPORARY TABLE cong_benhnhan (cccd VARCHAR(50) PRIMARY KEY, hoten VARCHAR(100), namsinh VARCHAR(20), ma_the_bhyt VARCHAR(50)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $db->query('CREATE TEMPORARY TABLE `log` (ngay VARCHAR(50), ten VARCHAR(50), chucnang VARCHAR(50), noidung TEXT, noidungcu TEXT) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4');
    $testRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'portal-' . uniqid();
    mkdir($testRoot);
    try {
        $storage = new FileStorageService($testRoot, $testRoot);
        $portal = new PortalService($peer, $storage);
        foreach (array(217, 218, 219, 220, 221, 222, 223, 224) as $testId) {
            $db->query("INSERT INTO file (id, ma_lk, processing_status, validation_result, id_khoa) SELECT $testId, 'portal-test-$testId', processing_status, validation_result, id_khoa FROM file WHERE id=201");
        }
        foreach (array(201, 202, 211, 217, 218, 219, 220, 221, 222, 223, 224) as $testId) {
            $name = 'portal-' . $testId . '.xml';
            $patientCode = in_array($testId, array(219, 223), true) ? 'TEST-BN-201' : 'TEST-BN-' . $testId;
            if ($testId === 220) $patientCode = str_repeat('A', 21);
            $patientName = $testId === 221 ? str_repeat('Á', 101) : 'Sample Patient';
            if ($testId === 219) $patientName = 'Different Patient Name';
            if ($testId === 222) $patientName = str_repeat('Á', 100);
            $inner = '<TONG_HOP><MA_LK>portal-test-' . $testId . '</MA_LK><MA_BN>' . $patientCode . '</MA_BN><HO_TEN>' . $patientName . '</HO_TEN><NGAY_SINH>19900101</NGAY_SINH></TONG_HOP>';
            $xml = '<GIAMDINHHS><DANHSACHHOSO><HOSO><FILEHOSO><LOAIHOSO>XML1</LOAIHOSO><NOIDUNGFILE>' . base64_encode($inner) . '</NOIDUNGFILE></FILEHOSO></HOSO></DANHSACHHOSO></GIAMDINHHS>';
            file_put_contents($testRoot . DIRECTORY_SEPARATOR . $name, $xml);
            $db->query("UPDATE file SET ten='$name', file_path='$name' WHERE id=$testId");
        }
        $archiveDir = $storage->datedDirectory($testRoot . DIRECTORY_SEPARATOR . 'portal');
        $existingArchive = $archiveDir . DIRECTORY_SEPARATOR . 'portal-201.xml';
        file_put_contents($existingArchive, 'existing archive');
        $held = $otherPeer->acquireImportLock('portal-test-201');
        try {
            $result = $portal->push(array(201), false, 'test', 'K1');
            correctionCheck($result['done'] === 0 && $result['skipped'] === 1, 'Portal skips an occupied import lock');
        } finally {
            $otherPeer->releaseImportLock($held);
        }
        $result = $portal->push(array(201), false, 'test', 'K1');
        correctionCheck($result['done'] === 1 && $result['skipped'] === 0, 'Portal succeeds after releasing the import lock');
        correctionCheck((int) $db->query('SELECT da_day_cong FROM file WHERE id=201')->fetch_assoc()['da_day_cong'] === 1, 'Portal marks the record pushed');
        $lockedFile = $peer->getByMaLk('portal-test-201');
        correctionCheck((int) $lockedFile['da_day_cong'] === 1, 'Lookup includes portal status');
        $lockedOperations = array(
            function () use ($peer, $lockedFile) { $peer->assertImportKhoa('test-admin', 'K1', $lockedFile); },
            function () use ($peer, $lockedFile) { $peer->assertImportKhoa('test-root', 'K1', $lockedFile); },
            function () use ($peer, $lockedFile) { $peer->assertImportKhoa('', 'K1', $lockedFile); },
            function () use ($peer, $clean) { $peer->replaceImportedFile(201, 'changed.xml', 1, 'changed.xml', $clean, 'processed'); },
            function () use ($peer, $clean) { $peer->updateValidationResult(201, $clean); },
            function () use ($peer) { $peer->updateStorageLocation(201, 'changed.xml', 'failed'); }
        );
        foreach ($lockedOperations as $operation) {
            $rejectedLocked = false;
            try { $operation(); } catch (XmlImportRejectedException $exception) { $rejectedLocked = true; }
            correctionCheck($rejectedLocked, 'Pushed record rejects modifications');
        }
        correctionCheck($peer->getByMaLk('portal-test-201') === $lockedFile, 'Pushed record remains unchanged');
        correctionCheck((int) $db->query('SELECT COUNT(*) AS total FROM cong_hoso')->fetch_assoc()['total'] === 1, 'Portal inserts exactly one record');
        correctionCheck((int) $db->query("SELECT COUNT(*) AS total FROM file_audit_logs WHERE file_id=201 AND action='PUSH_PORTAL'")->fetch_assoc()['total'] === 1, 'Portal records transactional audit');
        correctionCheck((int) $db->query('SELECT COUNT(*) AS total FROM `log`')->fetch_assoc()['total'] === 1, 'Portal records legacy log after commit');
        correctionCheck(file_get_contents($existingArchive) === 'existing archive' && count(glob($archiveDir . DIRECTORY_SEPARATOR . '*.xml')) === 2, 'Portal preserves an existing archive');
        $result = $portal->push(array(201), false, 'test', 'K1');
        correctionCheck($result['done'] === 0 && $result['skipped'] === 1, 'Portal rejects repeated push');

        $db->query('ALTER TABLE file_audit_logs ADD CONSTRAINT reject_portal_202 CHECK (file_id <> 202)');
        $result = $portal->push(array(202), true, 'test', 'K1');
        correctionCheck($result['failed'] === 1 && $result['failed_ids'] === array(202)
            && $result['done'] === 0 && $result['uncertain'] === 0, 'Portal audit failure is reported');
        correctionCheck((int) $db->query('SELECT da_day_cong FROM file WHERE id=202')->fetch_assoc()['da_day_cong'] === 0, 'Portal rollback restores the file status');
        correctionCheck((int) $db->query('SELECT COUNT(*) AS total FROM cong_hoso')->fetch_assoc()['total'] === 1, 'Portal rollback removes the portal row');
        correctionCheck((int) $db->query('SELECT COUNT(*) AS total FROM cong_benhnhan')->fetch_assoc()['total'] === 1, 'Portal rollback removes the patient row');
        correctionCheck((int) $db->query('SELECT COUNT(*) AS total FROM `log`')->fetch_assoc()['total'] === 1, 'Portal rollback does not leave a legacy success log');
        correctionCheck(count(glob($archiveDir . DIRECTORY_SEPARATOR . '*.xml')) === 2, 'Portal rollback removes only the newly created archive');
        $held = $otherPeer->acquireImportLock('portal-test-202');
        $otherPeer->releaseImportLock($held);
        $result = $portal->push(array(201, 202, 211, 217), true, 'test', null);
        correctionCheck($result['done'] === 2 && $result['skipped'] === 1 && $result['failed'] === 1
            && $result['failed_ids'] === array(202) && $result['uncertain'] === 0 && $result['unprocessed'] === 0,
            'Portal batch continues after audit failure and reports all outcomes');
        correctionCheck((int) $db->query('SELECT COUNT(*) AS total FROM cong_hoso')->fetch_assoc()['total'] === 3,
            'Successful records remain committed after partial batch failure');
        correctionCheck(count(glob($archiveDir . DIRECTORY_SEPARATOR . '*.xml')) === 4,
            'Partial batch leaves only successful archives and the existing archive');
        $db->query("UPDATE file SET file_path='missing.xml' WHERE id=202");
        $result = $portal->push(array(202), true, 'test', 'K1');
        correctionCheck($result['failed_ids'] === array(202) && $result['skipped'] === 0,
            'Missing XML is reported as a retryable failure');
        $db->query("UPDATE file SET file_path='portal-202.xml' WHERE id=202");
        $db->query('ALTER TABLE file_audit_logs DROP CONSTRAINT reject_portal_202');
        $result = $portal->push($result['failed_ids'], true, 'test', 'K1');
        correctionCheck($result['done'] === 1 && $result['failed'] === 0,
            'A rolled-back record can be retried successfully');
        $uncertainPortal = new PortalService(correctionPeer($db, 'UncertainPortalCommitPeer'), $storage);
        $result = $uncertainPortal->push(array(218, 219), false, 'test', 'K1');
        correctionCheck($result['uncertain'] === 1 && $result['unprocessed'] === 1
            && $result['done'] === 0 && $result['failed_ids'] === array(),
            'Lost commit response stops the batch and is excluded from retry IDs');
        correctionCheck((int) $db->query('SELECT COUNT(*) AS total FROM cong_hoso')->fetch_assoc()['total'] === 5
            && count(glob($archiveDir . DIRECTORY_SEPARATOR . '*.xml')) === 6,
            'Uncertain commit preserves the committed row and its archive');

        $result = $portal->push(array(220), false, 'test', 'K1');
        correctionCheck($result['failed_ids'] === array(220) && strpos($result['details'][0]['reason'], 'MA_BN') !== false,
            'Patient identifier exceeding schema limit is rejected before insert');
        $db->query('ALTER TABLE cong_hoso ADD UNIQUE KEY test_other_key (cccd)');
        $result = $portal->push(array(219), false, 'test', 'K1');
        correctionCheck($result['failed_ids'] === array(219) && $result['skipped'] === 0,
            'Unexpected portal unique-key conflict is a failure');
        $db->query('ALTER TABLE cong_hoso DROP KEY test_other_key');
        $result = $portal->push(array(219), false, 'test', 'K1');
        correctionCheck($result['done'] === 1 && $db->query("SELECT hoten FROM cong_benhnhan WHERE cccd='TEST-BN-201'")->fetch_assoc()['hoten'] === 'Sample Patient',
            'Existing patient can be reused without changing stored information');

        $originalMode = $db->query('SELECT @@SESSION.sql_mode AS mode')->fetch_assoc()['mode'];
        try {
            $db->query("SET SESSION sql_mode=''");
            mysqli_report(MYSQLI_REPORT_OFF);
            $result = $portal->push(array(221, 222, 223), false, 'test', 'K1');
            correctionCheck($result['failed_ids'] === array(221) && $result['done'] === 2,
                'SQL truncation warning rolls back only the invalid record even without strict mode');
            $result = $portal->push(array(224), false, str_repeat('U', 51), 'K1');
            correctionCheck($result['failed_ids'] === array(224) && $result['done'] === 0,
                'Portal record truncation warning rolls back the new patient as well');
        } finally {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $db->query("SET SESSION sql_mode='" . $db->real_escape_string($originalMode) . "'");
        }
        correctionCheck((int) $db->query("SELECT COUNT(*) AS total FROM cong_benhnhan WHERE cccd IN ('AAAAAAAAAAAAAAAAAAAAA','TEST-BN-221','TEST-BN-224')")->fetch_assoc()['total'] === 0,
            'Invalid patient rows are absent after rollback');
        correctionCheck((int) $db->query("SELECT CHAR_LENGTH(hoten) AS n FROM cong_benhnhan WHERE cccd='TEST-BN-222'")->fetch_assoc()['n'] === 100,
            'Unicode patient name is stored at the character boundary');
        correctionCheck((int) $db->query('SELECT COUNT(*) AS total FROM file WHERE id IN (220,221,224) AND da_day_cong=0')->fetch_assoc()['total'] === 3
            && (int) $db->query("SELECT COUNT(*) AS total FROM cong_hoso WHERE malk IN ('portal-test-220','portal-test-221','portal-test-224')")->fetch_assoc()['total'] === 0
            && count(glob($archiveDir . DIRECTORY_SEPARATOR . '*.xml')) === 9,
            'Rejected portal records do not leave portal rows, status changes or archives');
        require_once dirname(__DIR__) . '/web_src/common/XmlFileRevalidationService.php';
        $db->query('ALTER TABLE file ADD COLUMN revalidation_claimed_at DATETIME NULL');
        $db->query('ALTER TABLE file ADD COLUMN revalidation_attempts INT UNSIGNED NOT NULL DEFAULT 0');
        $identityCases = array(
            225 => array('<MA_LK>other-record</MA_LK>', '', 'không khớp'),
            226 => array('<MA_LK>portal-test-226</MA_LK>', '<MA_LK>other-record</MA_LK>', 'không đồng nhất'),
            227 => array('', '', 'Không tìm thấy MA_LK')
        );
        foreach ($identityCases as $testId => $case) {
            $name = 'portal-' . $testId . '.xml';
            $db->query("INSERT INTO file (id, ma_lk, ten, file_path, processing_status, validation_result, id_khoa) SELECT $testId, 'portal-test-$testId', '$name', '$name', 'processed', validation_result, id_khoa FROM file WHERE id=201");
            $inner = '<TONG_HOP>' . $case[0] . '<MA_BN>TEST-BN-' . $testId . '</MA_BN></TONG_HOP>';
            $component = '<FILEHOSO><LOAIHOSO>XML1</LOAIHOSO><NOIDUNGFILE>' . base64_encode($inner) . '</NOIDUNGFILE></FILEHOSO>';
            if ($case[1] !== '') {
                $component .= '<FILEHOSO><LOAIHOSO>XML2</LOAIHOSO><NOIDUNGFILE>' . base64_encode('<CHI_TIET_THUOC>' . $case[1] . '</CHI_TIET_THUOC>') . '</NOIDUNGFILE></FILEHOSO>';
            }
            $xml = '<GIAMDINHHS><DANHSACHHOSO><HOSO>' . $component . '</HOSO></DANHSACHHOSO></GIAMDINHHS>';
            $source = $testRoot . DIRECTORY_SEPARATOR . $name;
            file_put_contents($source, $xml);
            $result = $portal->push(array($testId), false, 'test', 'K1');
            correctionCheck($result['failed_ids'] === array($testId) && strpos($result['details'][0]['reason'], $case[2]) !== false,
                'Portal rejects invalid XML identity with specific reason');
            correctionCheck((int) $db->query("SELECT COUNT(*) AS total FROM cong_benhnhan WHERE cccd='TEST-BN-$testId'")->fetch_assoc()['total'] === 0
                && (int) $db->query("SELECT COUNT(*) AS total FROM cong_hoso WHERE malk='portal-test-$testId'")->fetch_assoc()['total'] === 0
                && (int) $db->query("SELECT da_day_cong FROM file WHERE id=$testId")->fetch_assoc()['da_day_cong'] === 0
                && count(glob($archiveDir . DIRECTORY_SEPARATOR . '*.xml')) === 9,
                'Identity rejection does not write patient, portal, status or archive');
            $db->query("UPDATE file SET processing_status='revalidating', revalidation_claimed_at=NOW() WHERE id=$testId");
            $file = $peer->getByMaLk('portal-test-' . $testId);
            $result = XmlFileRevalidationService::run($peer, $storage, $file, function () {
                throw new RuntimeException('Invalid identity must never reach validator');
            }, 'test');
            $current = $peer->getByMaLk('portal-test-' . $testId);
            correctionCheck($result['status'] === 'failed' && $result['error_count'] === 1
                && $current['processing_status'] === 'failed' && (int) $current['error_count'] === 1
                && strpos($current['validation_result'], $case[2]) !== false
                && $current['file_path'] === $name && file_get_contents($source) === $xml,
                'Revalidation stores identity error and preserves source');
            correctionCheck((int) $db->query("SELECT COUNT(*) AS total FROM file WHERE id=$testId AND revalidation_claimed_at IS NULL")->fetch_assoc()['total'] === 1
                && (int) $db->query("SELECT COUNT(*) AS total FROM file_audit_logs WHERE file_id=$testId AND action='REVALIDATE'")->fetch_assoc()['total'] === 1,
                'Revalidation records the failure and clears the claim');
            $released = $otherPeer->acquireImportLock('portal-test-' . $testId);
            $otherPeer->releaseImportLock($released);
        }
        $source = $testRoot . DIRECTORY_SEPARATOR . 'portal-224.xml';
        $originalXml = file_get_contents($source);
        $changingPeer = correctionPeer($db, 'ChangedXmlPortalPeer');
        $changingPeer->source = $source;
        $changingPortal = new PortalService($changingPeer, $storage);
        $result = $changingPortal->push(array(224), false, 'test', 'K1');
        correctionCheck($result['failed_ids'] === array(224) && strpos($result['details'][0]['reason'], 'đã thay đổi') !== false,
            'Portal rejects content changed after archive creation');
        correctionCheck(file_get_contents($source) === $originalXml . "\n"
            && (int) $db->query('SELECT da_day_cong FROM file WHERE id=224')->fetch_assoc()['da_day_cong'] === 0
            && (int) $db->query("SELECT COUNT(*) AS total FROM cong_hoso WHERE malk='portal-test-224'")->fetch_assoc()['total'] === 0
            && (int) $db->query("SELECT COUNT(*) AS total FROM cong_benhnhan WHERE cccd='TEST-BN-224'")->fetch_assoc()['total'] === 0
            && (int) $db->query('SELECT COUNT(*) AS total FROM file_audit_logs WHERE file_id=224')->fetch_assoc()['total'] === 0
            && count(glob($archiveDir . DIRECTORY_SEPARATOR . '*.xml')) === 9,
            'Portal rolls back all writes and preserves changed source');
        file_put_contents($source, $originalXml);
        $result = $portal->push(array(224), false, 'test', 'K1');
        correctionCheck($result['done'] === 1 && file_get_contents($archiveDir . DIRECTORY_SEPARATOR . 'portal-224.xml') === $originalXml,
            'Portal retry stores exactly the decoded XML bytes');

        $db->query('ALTER TABLE khoa_phong ADD COLUMN output_path VARCHAR(255) NULL');
        $db->query("INSERT INTO file (id, ma_lk, ten, file_path, processing_status, validation_result, id_khoa) SELECT 228, 'portal-test-228', 'portal-228.xml', 'portal-228.xml', 'revalidating', validation_result, id_khoa FROM file WHERE id=201");
        $source = $testRoot . DIRECTORY_SEPARATOR . 'portal-228.xml';
        $inner = '<TONG_HOP><MA_LK>portal-test-228</MA_LK><MA_BN>TEST-BN-228</MA_BN></TONG_HOP>';
        $originalXml = '<GIAMDINHHS><DANHSACHHOSO><HOSO><FILEHOSO><LOAIHOSO>XML1</LOAIHOSO><NOIDUNGFILE>' . base64_encode($inner) . '</NOIDUNGFILE></FILEHOSO></HOSO></DANHSACHHOSO></GIAMDINHHS>';
        file_put_contents($source, $originalXml);
        $file = $peer->getByMaLk('portal-test-228');
        $cleanResult = json_decode($portalClean, true);
        $rejectedChange = false;
        try {
            XmlFileRevalidationService::run($peer, $storage, $file, function () use ($source, $cleanResult) {
                file_put_contents($source, "\n", FILE_APPEND);
                return $cleanResult;
            }, 'test');
        } catch (RuntimeException $exception) {
            $rejectedChange = strpos($exception->getMessage(), 'đã thay đổi') !== false;
        }
        $directory = $storage->khoaStatusDateDirectory('K1', 'processed');
        correctionCheck($rejectedChange && $peer->getByMaLk('portal-test-228') === $file
            && file_get_contents($source) === $originalXml . "\n"
            && count(glob($directory . DIRECTORY_SEPARATOR . '*.xml')) === 0
            && (int) $db->query('SELECT COUNT(*) AS total FROM file_audit_logs WHERE file_id=228')->fetch_assoc()['total'] === 0,
            'Revalidation rolls back when source changes during validation');
        file_put_contents($source, $originalXml);
        $changingPeer = correctionPeer($db, 'ChangedXmlAfterCommitPeer');
        $changingPeer->source = $source;
        $result = XmlFileRevalidationService::run($changingPeer, $storage, $file, function () use ($cleanResult) {
            return $cleanResult;
        }, 'test');
        $current = $peer->getByMaLk('portal-test-228');
        $savedPath = $storage->resolveStoredFilePath($current['file_path']);
        correctionCheck($result['status'] === 'processed' && file_get_contents($savedPath) === $originalXml
            && file_get_contents($source) === $originalXml . "\n",
            'Revalidation retains a source changed after commit and keeps the validated snapshot');
        $db->query("UPDATE file SET processing_status='revalidating' WHERE id=228");
        $result = XmlFileRevalidationService::run($peer, $storage, $peer->getByMaLk('portal-test-228'), function () use ($cleanResult) {
            return $cleanResult;
        }, 'test');
        $newPath = $storage->resolveStoredFilePath($peer->getByMaLk('portal-test-228')['file_path']);
        correctionCheck($result['status'] === 'processed' && $newPath !== $savedPath && !is_file($savedPath)
            && file_get_contents($newPath) === $originalXml,
            'Revalidation creates a verified snapshot even in the same directory and removes the unchanged old copy');
        $failureCases = array(
            229 => array(null, 'XML_MISSING'),
            230 => array('<broken>', 'XML_CONTENT'),
            231 => array('<DANHSACHHOSO><HOSO><FILEHOSO><LOAIHOSO>XML1</LOAIHOSO><NOIDUNGFILE>!!!</NOIDUNGFILE></FILEHOSO></HOSO></DANHSACHHOSO>', 'XML_CONTENT'),
            232 => array($originalXml, 'REVALIDATION_RETRY_LIMIT')
        );
        foreach ($failureCases as $testId => $case) {
            $name = 'portal-' . $testId . '.xml';
            $path = $testRoot . DIRECTORY_SEPARATOR . $name;
            if ($case[0] !== null) file_put_contents($path, $case[0]);
            $attempt = $testId === 232 ? 4 : 1;
            $db->query("INSERT INTO file (id, ma_lk, ten, file_path, processing_status, validation_result, id_khoa, revalidation_attempts, revalidation_claimed_at) SELECT $testId, 'portal-test-$testId', '$name', '$name', 'revalidating', validation_result, id_khoa, $attempt, NOW() FROM file WHERE id=201");
            $file = $peer->getByMaLk('portal-test-' . $testId);
            $file['revalidation_attempts'] = $attempt;
            $result = XmlFileRevalidationService::run($peer, $storage, $file, function () {
                throw new RuntimeException('Terminal revalidation must never reach validator');
            }, 'test');
            $current = $peer->getByMaLk('portal-test-' . $testId);
            $validation = json_decode($current['validation_result'], true);
            correctionCheck($result['status'] === 'failed' && $current['processing_status'] === 'failed'
                && (int) $current['error_count'] === 1 && $validation[0]['errors'][0]['rule_type'] === $case[1]
                && $current['file_path'] === $name
                && ($case[0] === null ? !is_file($path) : file_get_contents($path) === $case[0]),
                'Terminal revalidation records failure and preserves storage');
            correctionCheck((int) $db->query("SELECT COUNT(*) AS total FROM file WHERE id=$testId AND revalidation_claimed_at IS NULL")->fetch_assoc()['total'] === 1
                && (int) $db->query("SELECT COUNT(*) AS total FROM file_audit_logs WHERE file_id=$testId AND action='REVALIDATE'")->fetch_assoc()['total'] === 1,
                'Terminal revalidation clears lease and records audit');
        }
    } finally {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $entry) {
            if ($entry->isDir()) rmdir($entry->getPathname());
            else unlink($entry->getPathname());
        }
        rmdir($testRoot);
    }
} finally {
    $other->close();
    $db->close();
}
echo "PASS XmlCorrectionFlowTest (two connections, four correction states, history and audit isolation)\n";
