<?php

class RevalidationQueueBusyException extends RuntimeException
{
}

class XmlImportBusyException extends RuntimeException
{
}

class XmlImportRejectedException extends RuntimeException
{
}

class FilePeer
{
    const MAX_DEADLOCK_RETRIES = 3;
    const REVALIDATION_LEASE_SECONDS = 900;
    private $dbsql;

    /** @var mysqli */
    private $connection;

    // ---------------------------------------------------------------------
    // Cache danh sách và trạng thái hàng đợi upload
    // ---------------------------------------------------------------------

    private function fileListCachePath($date, $userKhoa)
    {
        $dir = dirname(__DIR__, 2) . '/storage/runtime';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        return $dir . '/file-list-' . sha1($date . '|' . (string) $userKhoa) . '.json';
    }

    private function clearFileListCache()
    {
        $dir = dirname(__DIR__, 2) . '/storage/runtime';
        foreach (glob($dir . '/file-list-*.json') ?: array() as $path) @unlink($path);
    }

    public function findUserKhoa($username)
    {
        $statement = $this->connection->prepare(
            'SELECT id_khoa FROM `user` WHERE username = ? LIMIT 1'
        );
        if (!$statement) throw new RuntimeException('Không thể xác định khoa của người dùng.');
        $statement->bind_param('s', $username);
        $statement->execute();
        $row = $statement->get_result()->fetch_assoc();
        $statement->close();
        return array(
            'found' => (bool) $row,
            'id_khoa' => ($row && $row['id_khoa'] !== null) ? (string) $row['id_khoa'] : null
        );
    }

    public function getCurrentUserKhoa($username)
    {
        $user = $this->findUserKhoa($username);
        return $user['found'] ? $user['id_khoa'] : null;
    }

    public function getKhoaOptions()
    {
        $result = $this->connection->query("SELECT ma AS id, ten FROM `khoa_phong` WHERE ma_khoa_goc IS NULL AND is_active = 1 ORDER BY ten ASC");
        if (!$result) {
            throw new RuntimeException('Không thể tải danh sách khoa.');
        }
        $rows = array();
        while ($row = $result->fetch_assoc()) {
            $rows[] = array(
                'id' => (string) $row['id'],
                'ten' => (string) $row['ten']
            );
        }
        $result->free();
        return $rows;
    }

    public function getKhoaByCode($maKhoa)
    {
        $maKhoa = trim((string) $maKhoa);
        if ($maKhoa === '') {
            return null;
        }

        $statement = $this->connection->prepare(
            'SELECT ma, ten FROM `khoa_phong` WHERE ma = ? LIMIT 1'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể đọc thông tin khoa điều trị.');
        }
        $statement->bind_param('s', $maKhoa);
        
        $statement->execute();
        $row = $statement->get_result()->fetch_assoc();
        $statement->close();

        return $row ? array(
            'ma' => (string) $row['ma'],
            'ten' => (string) $row['ten']
        ) : null;
    }

    public function resolveRootKhoaCode($maKhoa)
    {
        $maKhoa = trim((string) $maKhoa);
        if ($maKhoa === '') {
            return null;
        }

        $statement = $this->connection->prepare(
            'SELECT COALESCE(NULLIF(ma_khoa_goc, \'\'), ma) AS ma_khoa_goc
             FROM `khoa_phong`
             WHERE ma = ? AND is_active = 1
             LIMIT 1'
        );
        if (!$statement) {
            throw new RuntimeException('Khong the xac dinh ma khoa goc tu MA_KHOA XML1.');
        }
        $statement->bind_param('s', $maKhoa);
        $statement->execute();
        $row = $statement->get_result()->fetch_assoc();
        $statement->close();

        return $row && !empty($row['ma_khoa_goc']) ? (string) $row['ma_khoa_goc'] : null;
    }

    public function getKhoaOutputPath($maKhoa)
    {
        $maKhoa = trim((string) $maKhoa);
        if ($maKhoa === '') {
            return null;
        }

        $statement = $this->connection->prepare(
            'SELECT root_khoa.output_path
             FROM khoa_phong AS khoa
             INNER JOIN khoa_phong AS root_khoa
                     ON root_khoa.ma = COALESCE(NULLIF(khoa.ma_khoa_goc, \'\'), khoa.ma)
             WHERE khoa.ma = ? AND khoa.is_active = 1 AND root_khoa.is_active = 1
             LIMIT 1'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể đọc cấu hình đầu ra của khoa.');
        }
        $statement->bind_param('s', $maKhoa);
        $statement->execute();
        $row = $statement->get_result()->fetch_assoc();
        $statement->close();

        if (!$row || !isset($row['output_path']) || trim((string) $row['output_path']) === '') {
            return null;
        }
        return trim((string) $row['output_path']);
    }

    public function getConfiguredKhoaOutputPaths()
    {
        $result = $this->connection->query(
            "SELECT DISTINCT output_path
             FROM khoa_phong
             WHERE ma_khoa_goc IS NULL
               AND is_active = 1
               AND output_path IS NOT NULL
               AND TRIM(output_path) <> ''"
        );
        if (!$result) {
            throw new RuntimeException('Không thể đọc danh sách thư mục đầu ra của khoa.');
        }
        $paths = array();
        while ($row = $result->fetch_assoc()) {
            $paths[] = trim((string) $row['output_path']);
        }
        $result->free();
        return $paths;
    }

    public function upsertUploadQueue($fileName, $idKhoa, $username)
    {
        $statement = $this->connection->prepare(
            'INSERT INTO `xml_upload_queue` (file_name, id_khoa, username) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE id_khoa = VALUES(id_khoa), username = VALUES(username)'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị thông tin hàng đợi upload.');
        }
        $fileName = basename((string) $fileName);
        $queueKhoa = $idKhoa === null ? null : (string) $idKhoa;
        $username = (string) $username;
        $statement->bind_param('sss', $fileName, $queueKhoa, $username);
        if (!$statement->execute()) {
            $statement->close();
            throw new RuntimeException('Không thể lưu thông tin hàng đợi upload.');
        }
        $statement->close();
        return true;
    }

    public function getUploadQueueMetadata($fileName)
    {
        $statement = $this->connection->prepare(
            'SELECT id_khoa, username FROM `xml_upload_queue` WHERE file_name = ? LIMIT 1'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể đọc thông tin người tải file.');
        }
        $fileName = basename((string) $fileName);
        $statement->bind_param('s', $fileName);
        $statement->execute();
        $row = $statement->get_result()->fetch_assoc();
        $statement->close();

        return $row ? array(
            'id_khoa' => $row['id_khoa'] !== null ? (string) $row['id_khoa'] : null,
            'username' => $row['username'] !== null ? (string) $row['username'] : null
        ) : array('id_khoa' => null, 'username' => null);
    }

    public function removeUploadQueue($fileName)
    {
        $statement = $this->connection->prepare(
            'DELETE FROM `xml_upload_queue` WHERE file_name = ?'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị xóa hàng đợi upload.');
        }
        $fileName = basename((string) $fileName);
        $statement->bind_param('s', $fileName);
        if (!$statement->execute()) {
            $statement->close();
            throw new RuntimeException('Không thể xóa thông tin hàng đợi upload.');
        }
        $statement->close();
        return true;
    }

    public function countQueuedUploadFiles(array $fileNames)
    {
        $names = array_values(array_unique(array_filter(array_map('basename', $fileNames))));
        $activeNames = $this->activeQueuedXmlNames();
        $names = array_values(array_filter($names, function ($name) use ($activeNames) {
            return isset($activeNames[$name]);
        }));
        if (!$names) return 0;
        $escaped = array_map(function ($name) {
            return "'" . $this->connection->real_escape_string($name) . "'";
        }, $names);
        $result = $this->connection->query(
            'SELECT COUNT(*) AS total FROM xml_upload_queue WHERE file_name IN (' . implode(',', $escaped) . ')'
        );
        if (!$result) throw new RuntimeException('Không thể đọc tiến độ import.');
        $row = $result->fetch_assoc();
        $result->free();
        return (int) $row['total'];
    }

    /** Tiến độ upload trang Hồ sơ: giới hạn hàng đợi theo đúng khoa người dùng. */
    public function countQueuedUploadFilesForKhoa(array $fileNames, $idKhoa)
    {
        if (trim((string) $idKhoa) === '' || count($fileNames) > 100) {
            throw new RuntimeException('Thông tin hàng đợi không hợp lệ.');
        }
        $names = array();
        foreach ($fileNames as $name) {
            if (!is_string($name) || $name === '' || strlen($name) > 180 || basename($name) !== $name) {
                throw new RuntimeException('Tên file trong hàng đợi không hợp lệ.');
            }
            $names[$name] = true;
        }
        $activeNames = $this->activeQueuedXmlNames();
        $names = array_values(array_filter(array_keys($names), function ($name) use ($activeNames) {
            return isset($activeNames[$name]);
        }));
        if (!$names) return 0;

        $params = array_merge(array((string) $idKhoa), $names);
        $placeholders = implode(',', array_fill(0, count($names), '?'));
        $stmt = $this->connection->prepare(
            'SELECT COUNT(*) AS total FROM xml_upload_queue WHERE id_khoa = ? AND file_name IN (' . $placeholders . ')'
        );
        if (!$stmt) throw new RuntimeException('Không thể đọc tiến độ tải file.');
        $stmt->bind_param(str_repeat('s', count($params)), ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $stmt->close();
        if (!$row) throw new RuntimeException('Không thể đọc tiến độ tải file.');
        return (int) $row['total'];
    }

    public function countActiveQueuedUploadFiles($date = null)
    {
        $activeNames = $this->activeQueuedXmlNames();
        if (!$activeNames) return 0;

        $isAdmin = isset($_SESSION['AdminType']) && (int) $_SESSION['AdminType'] === 1;
        $userKhoa = null;
        $filterByKhoa = false;
        if (!$isAdmin) {
            $username = isset($_SESSION['sUserName']) ? (string) $_SESSION['sUserName'] : '';
            $userStatement = $this->connection->prepare(
                'SELECT id_khoa FROM `user` WHERE username = ? LIMIT 1'
            );
            if (!$userStatement) throw new RuntimeException('Không thể xác định khoa của người dùng.');
            $userStatement->bind_param('s', $username);
            $userStatement->execute();
            $userRow = $userStatement->get_result()->fetch_assoc();
            if ($userRow && $userRow['id_khoa'] !== null) {
                $userKhoa = (string) $userRow['id_khoa'];
                $filterByKhoa = true;
            }
            $userStatement->close();
        }

        $sql = 'SELECT file_name FROM `xml_upload_queue`';
        $conditions = array();
        $dateFrom = null;
        $dateTo = null;
        if ($date !== null) {
            $conditions[] = 'created_at >= ? AND created_at < ?';
            $dateFrom = $date . ' 00:00:00';
            $dateTo = date('Y-m-d 00:00:00', strtotime($date . ' +1 day'));
        }
        if ($filterByKhoa) $conditions[] = 'id_khoa = ?';
        if ($conditions) $sql .= ' WHERE ' . implode(' AND ', $conditions);

        $statement = $this->connection->prepare($sql);
        if (!$statement) throw new RuntimeException('Không thể đọc hàng đợi import.');
        if ($date !== null && $filterByKhoa) {
            $statement->bind_param('sss', $dateFrom, $dateTo, $userKhoa);
        } elseif ($date !== null) {
            $statement->bind_param('ss', $dateFrom, $dateTo);
        } elseif ($filterByKhoa) {
            $statement->bind_param('s', $userKhoa);
        }
        $statement->execute();
        $result = $statement->get_result();
        if (!$result) {
            $statement->close();
            throw new RuntimeException('Không thể đọc hàng đợi import.');
        }

        $count = 0;
        while ($row = $result->fetch_assoc()) {
            if (isset($activeNames[basename((string) $row['file_name'])])) $count++;
        }
        $result->free();
        $statement->close();
        return $count;
    }

    private function activeQueuedXmlNames()
    {
        $queueDirectory = dirname(__DIR__, 2) . '/storage/xml';
        $names = array();
        $collect = function ($directory) use (&$names) {
            if (!is_dir($directory)) return;
            foreach (new DirectoryIterator($directory) as $entry) {
                if ($entry->isDot() || !$entry->isFile()) continue;
                if (strtolower($entry->getExtension()) !== 'xml') continue;
                $names[$entry->getFilename()] = true;
            }
        };

        $collect($queueDirectory);
        $processingRoot = $queueDirectory . DIRECTORY_SEPARATOR . 'processing';
        foreach (glob($processingRoot . DIRECTORY_SEPARATOR . 'worker-*', GLOB_ONLYDIR) ?: array() as $workerDirectory) {
            $collect($workerDirectory);
        }
        return $names;
    }

    public function __construct()
    {
        global $connect;

        $this->dbsql = new db_mysql();
        $this->dbsql->connect();
        $this->dbsql->selectdb();

        if (!($connect instanceof mysqli)) {
            throw new RuntimeException('Không thể kết nối cơ sở dữ liệu.');
        }

        $this->connection = $connect;
    }

    // ---------------------------------------------------------------------
    // Danh sách file và dữ liệu báo cáo
    // ---------------------------------------------------------------------

    public function getList($date, $search = '')
    {
        $search = trim((string) $search);
        $isAdmin = isset($_SESSION['AdminType']) && (int) $_SESSION['AdminType'] === 1;
        $userKhoa = null;
        $filterByKhoa = false;
        if (!$isAdmin) {
            $userStatement = $this->connection->prepare(
                'SELECT id_khoa FROM `user` WHERE username = ? LIMIT 1'
            );
            $username = isset($_SESSION['sUserName']) ? $_SESSION['sUserName'] : '';
            $userStatement->bind_param('s', $username);
            $userStatement->execute();
            $userRow = $userStatement->get_result()->fetch_assoc();
            if ($userRow && $userRow['id_khoa'] !== null) {
                $userKhoa = (string) $userRow['id_khoa'];
                $filterByKhoa = trim($userKhoa) !== '';
            }
            $userStatement->close();
        }

        $cachePath = $search === '' ? $this->fileListCachePath($date, $filterByKhoa ? $userKhoa : 'admin') : null;
        if ($cachePath !== null && is_file($cachePath) && (time() - (int) @filemtime($cachePath)) < 60) {
            $cached = json_decode((string) @file_get_contents($cachePath), true);
            if (is_array($cached)) return $cached;
        }

        $sql = 'SELECT id, ten, ma_lk, ma_bn, ho_ten, thongtin_bn, kichthuoc, processing_status, da_day_cong,
                       validation_result, update_at, create_at
                FROM `file` WHERE ';
        if ($search !== '') {
            // Có từ khóa: tìm trong mọi ngày; điều kiện khoa vẫn được áp dụng bên dưới.
            $sql .= "(ma_bn LIKE ? ESCAPE '!'
                     OR ma_lk LIKE ? ESCAPE '!'
                     OR ho_ten LIKE ? ESCAPE '!'
                     OR ten LIKE ? ESCAPE '!'
                     OR thongtin_bn COLLATE utf8mb4_unicode_ci LIKE ? ESCAPE '!'
                     OR validation_result COLLATE utf8mb4_unicode_ci LIKE ? ESCAPE '!')";
        } else {
            $sql .= 'update_at >= ? AND update_at < ?';
        }
        if ($filterByKhoa) $sql .= ' AND id_khoa = ?';
        $sql .= ' ORDER BY da_day_cong ASC, update_at DESC, id DESC';
        $statement = $this->connection->prepare($sql);
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị danh sách file.');
        }
        if ($search !== '') {
            $term = '%' . str_replace(array('!', '%', '_'), array('!!', '!%', '!_'), $search) . '%';
            if ($filterByKhoa) {
                $statement->bind_param('sssssss', $term, $term, $term, $term, $term, $term, $userKhoa);
            } else {
                $statement->bind_param('ssssss', $term, $term, $term, $term, $term, $term);
            }
        } else {
            $dateFrom = $date . ' 00:00:00';
            $dateTo = date('Y-m-d 00:00:00', strtotime($date . ' +1 day'));
            if ($filterByKhoa) {
                $statement->bind_param('sss', $dateFrom, $dateTo, $userKhoa);
            } else {
                $statement->bind_param('ss', $dateFrom, $dateTo);
            }
        }
        $statement->execute();
        $result = $statement->get_result();
        if (!$result) {
            $statement->close();
            throw new RuntimeException('Không thể tải danh sách file.');
        }

        $files = array();
        while ($row = $result->fetch_assoc()) {
            $timestamp = strtotime($row['update_at']);
            $summary = $this->fileSummaryFromValidation($row['validation_result'], $row['thongtin_bn']);
            $files[] = array(
                'id' => (int) $row['id'],
                'name' => $row['ten'],
                'ma_lk' => $row['ma_lk'],
                'ma_bn' => $row['ma_bn'] !== null ? $row['ma_bn'] : '',
                'ho_ten' => $row['ho_ten'] !== null ? $row['ho_ten'] : '',
                'ma_the_bhyt' => $summary['ma_the_bhyt'],
                'ngay_vao' => $summary['ngay_vao'],
                'ngay_ra' => $summary['ngay_ra'],
                'error_count' => $summary['error_count'],
                'warning_count' => $summary['warning_count'],
                'error_fields' => $summary['error_fields'],
                'total_amount' => $summary['total_amount'],
                'size' => (int) $row['kichthuoc'],
                'status' => $row['processing_status'],
                'da_day_cong' => (bool) $row['da_day_cong'],
                'modified' => $timestamp ? date('d/m/Y H:i:s', $timestamp) : '',
                'timestamp' => $timestamp ?: 0
            );
        }
        $result->free();
        $statement->close();

        if ($cachePath !== null) {
            @file_put_contents($cachePath, json_encode($files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        }
        return $files;
    }

    /**
     * Trang HoSo: luôn lọc chính xác theo khoa của người đang đăng nhập,
     * kể cả khi người dùng là quản trị viên. Không sử dụng cache của trang File.
     */
    public function getListByKhoa($date, $idKhoa, $search = '', $period = 'day')
    {
        if (trim((string) $idKhoa) === '') {
            throw new RuntimeException('Tài khoản chưa được gán khoa.');
        }
        $search = trim((string) $search);
        if ($search === '') {
            list($from, $to) = self::khoaPeriodBounds($date, $period);
        }
        $sql = 'SELECT id, ten, ma_lk, ma_bn, ho_ten, thongtin_bn, kichthuoc,
                       processing_status, da_day_cong, validation_result, update_at
                FROM `file` WHERE id_khoa = ?';
        if ($search !== '') {
            // Có từ khóa: tìm trên TOÀN BỘ hồ sơ của khoa, không giới hạn ngày.
            // Các dữ liệu BHYT, trường lỗi và số tiền nằm trong hai cột JSON.
            $sql .= " AND (ma_bn LIKE ? ESCAPE '!'
                       OR ma_lk LIKE ? ESCAPE '!'
                       OR ho_ten LIKE ? ESCAPE '!'
                       OR ten LIKE ? ESCAPE '!'
                       OR thongtin_bn COLLATE utf8mb4_unicode_ci LIKE ? ESCAPE '!'
                       OR validation_result COLLATE utf8mb4_unicode_ci LIKE ? ESCAPE '!')";
        } else {
            $sql .= ' AND update_at >= ? AND update_at < ?';
        }
        $sql .= ' ORDER BY da_day_cong ASC, update_at DESC, id DESC';
        $statement = $this->connection->prepare($sql);
        if (!$statement) throw new RuntimeException('Không thể tải danh sách hồ sơ.');
        if ($search !== '') {
            // ESCAPE '!' khiến % và _ trong từ khóa được xem là ký tự thường.
            $term = '%' . str_replace(array('!', '%', '_'), array('!!', '!%', '!_'), $search) . '%';
            $statement->bind_param('sssssss', $idKhoa, $term, $term, $term, $term, $term, $term);
        } else {
            $statement->bind_param('sss', $idKhoa, $from, $to);
        }
        $statement->execute();
        $result = $statement->get_result();
        $files = array();
        while ($result && ($row = $result->fetch_assoc())) {
            $summary = $this->fileSummaryFromValidation($row['validation_result'], $row['thongtin_bn']);
            $timestamp = strtotime($row['update_at']);
            $files[] = array(
                'id' => (int) $row['id'],
                'name' => $row['ten'],
                'ma_lk' => $row['ma_lk'],
                'ma_bn' => $row['ma_bn'] !== null ? $row['ma_bn'] : '',
                'ho_ten' => $row['ho_ten'] !== null ? $row['ho_ten'] : '',
                'ma_the_bhyt' => $summary['ma_the_bhyt'],
                'ngay_sinh' => $summary['ngay_sinh'],
                'gioi_tinh' => $summary['gioi_tinh'],
                'ma_so_bhxh' => $summary['ma_so_bhxh'],
                'dia_chi' => $summary['dia_chi'],
                'ngay_vao' => $summary['ngay_vao'],
                'ngay_ra' => $summary['ngay_ra'],
                'error_count' => $summary['error_count'],
                'warning_count' => $summary['warning_count'],
                'error_fields' => $summary['error_fields'],
                'total_amount' => $summary['total_amount'],
                'status' => $row['processing_status'],
                'da_day_cong' => (bool) $row['da_day_cong'],
                'modified' => $timestamp ? date('d/m/Y H:i:s', $timestamp) : '',
                'update_date' => substr((string) $row['update_at'], 0, 10)
            );
        }
        if ($result) $result->free();
        $statement->close();
        return $files;
    }

    /** Khoảng [bắt đầu, kết thúc) theo update_at; không đổi cách lọc/xóa theo ngày hiện có. */
    private static function khoaPeriodBounds($date, $period)
    {
        if ($period !== 'day' && $period !== 'month') {
            throw new RuntimeException('Hình thức xuất Excel không hợp lệ.');
        }
        $format = $period === 'month' ? 'Y-m' : 'Y-m-d';
        $value = is_string($date) ? trim($date) : '';
        $start = DateTimeImmutable::createFromFormat('!' . $format, $value);
        if (!$start || $start->format($format) !== $value) {
            throw new RuntimeException($period === 'month' ? 'Tháng được chọn không hợp lệ.' : 'Ngày được chọn không hợp lệ.');
        }
        return array(
            $start->format('Y-m-d 00:00:00'),
            $start->modify($period === 'month' ? '+1 month' : '+1 day')->format('Y-m-d 00:00:00')
        );
    }

    /** Lỗi validation theo ngày/tháng cập nhật, giới hạn trong khoa đăng nhập. */
    public function getHosoExportErrorsByKhoa($date, $idKhoa, $period)
    {
        if (trim((string) $idKhoa) === '') {
            throw new RuntimeException('Tài khoản chưa được gán khoa.');
        }
        list($from, $to) = self::khoaPeriodBounds($date, $period);
        $statement = $this->connection->prepare(
            'SELECT id, ma_lk, ma_bn, validation_result, update_at FROM `file`
             WHERE id_khoa = ? AND update_at >= ? AND update_at < ?
               AND validation_result IS NOT NULL AND validation_result <> \'\'
             ORDER BY update_at DESC, id DESC'
        );
        if (!$statement) throw new RuntimeException('Không thể chuẩn bị dữ liệu lỗi của khoa.');
        $statement->bind_param('sss', $idKhoa, $from, $to);
        try {
            if (!$statement->execute()) throw new RuntimeException('Không thể truy vấn dữ liệu lỗi của khoa.');
            $result = $statement->get_result();
            if (!$result) throw new RuntimeException('Không thể tải dữ liệu lỗi của khoa.');
            $files = array();
            while ($file = $result->fetch_assoc()) $files[] = $file;
            $result->free();
            return self::buildHosoExportErrors($files, $period);
        } finally {
            $statement->close();
        }
    }

    /** Chỉ đếm lỗi thật (không đếm warning); nhóm theo XML + trường + nội dung + quy tắc. */
    public static function buildHosoExportErrors(array $files, $period)
    {
        if ($period !== 'day' && $period !== 'month') {
            throw new RuntimeException('Hình thức xuất Excel không hợp lệ.');
        }
        $rows = array();
        $seen = array();
        foreach ($files as $file) {
            $validation = json_decode((string) ($file['validation_result'] ?? ''), true);
            if (!is_array($validation)) continue;
            $updateDate = substr((string) ($file['update_at'] ?? ''), 0, 10);
            foreach ($validation as $group) {
                if (!is_array($group)) continue;
                $xml = (string) ($group['file_type'] ?? '');
                $groupErrors = isset($group['errors']) && is_array($group['errors']) ? $group['errors'] : array();
                foreach ($groupErrors as $error) {
                    if (!is_array($error) || strtolower((string) ($error['severity'] ?? 'error')) === 'warning') continue;
                    $field = (string) ($error['field_name'] ?? '');
                    $label = (string) ($error['display_name'] ?? '');
                    $message = (string) ($error['message'] ?? 'Lỗi validation');
                    $rule = isset($error['rule_id']) && is_scalar($error['rule_id']) ? (string) $error['rule_id'] : '';
                    if ($period === 'day') {
                        $value = $error['value'] ?? '';
                        $rows[] = array(
                            'ma_lk' => (string) ($file['ma_lk'] ?? ''),
                            'ma_bn' => (string) ($file['ma_bn'] ?? ''),
                            'xml' => $xml, 'field' => $field, 'display_name' => $label,
                            'value' => is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            'error' => $message, 'huongxuly' => (string) ($error['huongxuly'] ?? ''),
                            'rule_id' => $rule, 'update_date' => $updateDate
                        );
                        continue;
                    }
                    $key = json_encode(array($xml, $field, $label, $message, $rule), JSON_UNESCAPED_UNICODE);
                    if (!isset($rows[$key])) {
                        $rows[$key] = array('xml' => $xml, 'field' => $field, 'display_name' => $label,
                            'error' => $message, 'rule_id' => $rule, 'total' => 0, 'file_count' => 0, 'days' => array());
                    }
                    $fileKey = (string) ($file['id'] ?? '') . ':' . $key;
                    if (!isset($seen[$fileKey])) {
                        // Một loại lỗi chỉ được tính một lần cho mỗi hồ sơ, tại ngày hồ sơ được cập nhật.
                        $rows[$key]['total']++;
                        $rows[$key]['days'][$updateDate] = ($rows[$key]['days'][$updateDate] ?? 0) + 1;
                        $rows[$key]['file_count']++;
                        $seen[$fileKey] = true;
                    }
                }
            }
        }
        if ($period === 'month') {
            $rows = array_values($rows);
            usort($rows, function ($a, $b) {
                return $b['total'] <=> $a['total'] ?: strcmp($a['xml'] . $a['field'] . $a['error'], $b['xml'] . $b['field'] . $b['error']);
            });
        }
        return $rows;
    }

    /** Trả về hồ sơ nếu ID thực sự thuộc khoa đã cho; không có quyền admin bỏ qua. */
    public function getByIdForKhoa($id, $idKhoa)
    {
        $statement = $this->connection->prepare(
            'SELECT id, ten, ma_lk AS ma_lk, ma_bn AS ma_bn, ho_ten, thongtin_bn, file_path, processing_status, validation_result,
                    id_khoa, da_day_cong, update_at
             FROM `file` WHERE id = ? AND id_khoa = ? LIMIT 1'
        );
        if (!$statement) throw new RuntimeException('Không thể đọc hồ sơ.');
        $statement->bind_param('is', $id, $idKhoa);
        $statement->execute();
        $result = $statement->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $statement->close();
        return $row ?: false;
    }

    /** Các hồ sơ chưa đẩy cổng trong ngày, phục vụ xóa tất cả theo khoa. */
    public function getDeletableByKhoaDate($date, $idKhoa, $limit = 100)
    {
        $limit = max(1, min(500, (int) $limit));
        $from = $date . ' 00:00:00';
        $to = date('Y-m-d 00:00:00', strtotime($date . ' +1 day'));
        $statement = $this->connection->prepare(
            'SELECT id FROM `file`
             WHERE id_khoa = ? AND update_at >= ? AND update_at < ? AND da_day_cong = 0
             ORDER BY id ASC LIMIT ' . $limit
        );
        if (!$statement) throw new RuntimeException('Không thể lấy danh sách hồ sơ cần xóa.');
        $statement->bind_param('sss', $idKhoa, $from, $to);
        $statement->execute();
        $result = $statement->get_result();
        $ids = array();
        while ($result && ($row = $result->fetch_assoc())) $ids[] = (int) $row['id'];
        if ($result) $result->free();
        $statement->close();
        return $ids;
    }

    /** Điều kiện khoa/ngày/đã đẩy cổng được kiểm tra lại ngay khi DELETE. */
    public function deleteOneForKhoaDate($id, $date, $idKhoa, $username = null, $deletedPath = null)
    {
        $from = $date . ' 00:00:00';
        $to = date('Y-m-d 00:00:00', strtotime($date . ' +1 day'));
        $this->connection->begin_transaction();
        try {
            $select = $this->connection->prepare(
                'SELECT f.id, f.ten, f.ma_lk AS ma_lk, f.file_path, kp.ten AS khoa_name
                 FROM `file` f
                 LEFT JOIN `khoa_phong` kp ON kp.ma = f.id_khoa
                 WHERE f.id = ? AND f.id_khoa = ?
                   AND f.update_at >= ? AND f.update_at < ? AND f.da_day_cong = 0
                 LIMIT 1 FOR UPDATE'
            );
            if (!$select) throw new RuntimeException('Không thể đọc hồ sơ cần xóa.');
            $select->bind_param('isss', $id, $idKhoa, $from, $to);
            $select->execute();
            $file = $select->get_result()->fetch_assoc();
            $select->close();
            if (!$file) {
                $this->connection->rollback();
                return false;
            }

            $this->saveAuditLog(
                (int) $file['id'],
                (string) $file['ma_lk'],
                (string) $file['ten'],
                'DELETE',
                (string) $file['file_path'],
                $deletedPath,
                null,
                $username,
                $file['khoa_name'] !== null ? (string) $file['khoa_name'] : null
            );
            $statement = $this->connection->prepare('DELETE FROM `file` WHERE id = ?');
            if (!$statement) throw new RuntimeException('Không thể xóa hồ sơ.');
            $statement->bind_param('i', $id);
            if (!$statement->execute() || $statement->affected_rows !== 1) {
                $statement->close();
                throw new RuntimeException('Không thể xóa hồ sơ.');
            }
            $statement->close();
            $this->connection->commit();
        } catch (Throwable $exception) {
            $this->connection->rollback();
            throw $exception;
        }
        $this->clearFileListCache();
        return true;
    }


    private function fileSummaryFromValidation(
        $json,
        $patientInfoJson = null,
        $reportOnly = false
    ) {
        $summary = [
            'ma_the_bhyt' => '',
            'ngay_sinh' => '',
            'gioi_tinh' => '',
            'ma_so_bhxh' => '',
            'dia_chi' => '',
            'ngay_vao' => '',
            'ngay_ra' => '',
            'error_count' => 0,
            'warning_count' => 0,
            'error_fields' => '',
            'total_amount' => 0
        ];

        // Chấp nhận JSON chuỗi hoặc mảng đã decode.
        $patientInfo = is_array($patientInfoJson)
            ? $patientInfoJson
            : json_decode((string) $patientInfoJson, true);

        if (is_array($patientInfo)) {

            $patientFields = $reportOnly
                ? ['maThe' => 'ma_the_bhyt']
                : [
                    'maThe' => 'ma_the_bhyt',
                    'ngaySinh' => 'ngay_sinh',
                    'gioiTinh' => 'gioi_tinh',
                    'maSoBHXH' => 'ma_so_bhxh',
                    'diaChi' => 'dia_chi'
                ];

            foreach ($patientFields as $source => $target) {
                if (
                    isset($patientInfo[$source]) &&
                    is_scalar($patientInfo[$source])
                ) {
                    $summary[$target] = trim(
                        (string) $patientInfo[$source]
                    );
                }
            }
        }

        // Tránh json_decode lần thứ hai.
        $validation = is_array($json)
            ? $json
            : json_decode((string) $json, true);

        if (!is_array($validation)) {
            return $summary;
        }

        // Chỉ ánh xạ trường cần dùng cho báo cáo.
        $fieldMap = $reportOnly
            ? [
                'MA_THE_BHYT' => 'ma_the_bhyt',
                'NGAY_VAO' => 'ngay_vao',
                'NGAY_RA' => 'ngay_ra',
                'T_TONGCHI_BV' => 'total_amount'
            ]
            : [
                'MA_THE_BHYT' => 'ma_the_bhyt',
                'NGAY_SINH' => 'ngay_sinh',
                'GIOI_TINH' => 'gioi_tinh',
                'MA_SO_BHXH' => 'ma_so_bhxh',
                'DIA_CHI' => 'dia_chi',
                'NGAY_VAO' => 'ngay_vao',
                'NGAY_RA' => 'ngay_ra',
                'T_TONGCHI_BV' => 'total_amount'
            ];

        $xml1Only = [
            'MA_THE_BHYT' => true,
            'NGAY_SINH' => true,
            'GIOI_TINH' => true,
            'MA_SO_BHXH' => true,
            'DIA_CHI' => true
        ];

        $errorFields = [];

        foreach ($validation as $item) {

            if (!is_array($item)) {
                continue;
            }

            $fileType = trim(
                (string) ($item['file_type'] ?? '')
            );

            $isXml1 = strtoupper($fileType) === 'XML1';
            $errors = $item['errors'] ?? null;

            // Bỏ qua thống kê khi chỉ lấy dữ liệu báo cáo.
            if (!$reportOnly) {

                $summary['error_count'] += isset($item['error_count'])
                    ? (int) $item['error_count']
                    : (is_array($errors) ? count($errors) : 0);

                $summary['warning_count'] += isset($item['warning_count'])
                    ? (int) $item['warning_count']
                    : 0;
            }

            foreach (['valid_fields', 'errors'] as $collectionName) {

                $fields = $item[$collectionName] ?? null;

                if (!is_array($fields)) {
                    continue;
                }

                foreach ($fields as $field) {

                    if (!is_array($field)) {
                        continue;
                    }

                    $fieldName = (string) (
                        $field['field_name'] ?? ''
                    );

                    // Gom lỗi vào mảng thay vì nối chuỗi liên tục.
                    if (
                        !$reportOnly &&
                        $collectionName === 'errors' &&
                        $fieldName !== ''
                    ) {
                        $isWarning = isset($field['severity'])
                            && strtolower(
                                (string) $field['severity']
                            ) === 'warning';

                        if (!$isWarning) {

                            $errorFieldName = $fieldName;

                            if (
                                $fileType !== '' &&
                                stripos(
                                    $fieldName,
                                    $fileType . '.'
                                ) !== 0
                            ) {
                                $errorFieldName =
                                    $fileType . '.' . $fieldName;
                            }

                            $errorFields[] = $errorFieldName;
                        }
                    }

                    // Không thuộc nhóm trường cần lấy.
                    if (!isset($fieldMap[$fieldName])) {
                        continue;
                    }

                    // Các trường này chỉ lấy từ XML1.
                    if (
                        isset($xml1Only[$fieldName]) &&
                        !$isXml1
                    ) {
                        continue;
                    }

                    $key = $fieldMap[$fieldName];

                    if (
                        $summary[$key] === '' ||
                        $summary[$key] === 0
                    ) {
                        $value = $field['value'] ?? null;

                        $summary[$key] = is_scalar($value)
                            ? (string) $value
                            : '';
                    }
                }
            }
        }

        // Chỉ nối chuỗi đúng một lần.
        if (!$reportOnly) {
            $summary['error_fields'] = implode(
                ', ',
                $errorFields
            );
        }

        return $summary;
    }



    public function getErrorReportRows($date, $to = null, $idKhoa = null)
    {
        $to = $to ?: date('Y-m-d', strtotime($date . ' +1 day'));

        $sql = "
            SELECT
                ma_lk,
                ma_bn,
                ngay_lap,
                processing_status,
                validation_result,
                thongtin_bn
            FROM `file`
            WHERE update_at >= ?
            AND update_at < ?
            AND validation_result IS NOT NULL
            AND validation_result <> ''
        ";

        if ($idKhoa !== null) {
            $sql .= " AND id_khoa = ?";
        }

        $sql .= " ORDER BY update_at DESC, id DESC";


        $statement = $this->connection->prepare($sql);

        if (!$statement) {
            throw new RuntimeException(
                'Không thể chuẩn bị báo cáo lỗi: '
                . $this->connection->error
            );
        }

        try {
            if ($idKhoa !== null) {
                $statement->bind_param('sss', $date, $to, $idKhoa);
            } else {
                $statement->bind_param('ss', $date, $to);
            }

            if (!$statement->execute()) {
                throw new RuntimeException(
                    'Không thể thực thi báo cáo lỗi: '
                    . $statement->error
                );
            }

            if (!$statement->bind_result(
                $maLk,
                $maBn,
                $ngayLap,
                $processingStatus,
                $validationJson,
                $thongtinBn
            )) {
                throw new RuntimeException(
                    'Không thể liên kết dữ liệu báo cáo.'
                );
            }

            $reportRows = [];

            while ($statement->fetch()) {

                // JSON chỉ decode một lần.
                $validation = json_decode(
                    (string) $validationJson,
                    true
                );

                if (!is_array($validation) || !$validation) {
                    continue;
                }

                $rowTemplate = null;

                foreach ($validation as $validationItem) {

                    if (!is_array($validationItem)) {
                        continue;
                    }

                    $errors = $validationItem['errors'] ?? null;

                    if (!is_array($errors) || !$errors) {
                        continue;
                    }

                    $xmlType = (string) (
                        $validationItem['file_type'] ?? ''
                    );

                    foreach ($errors as $error) {

                        if (!is_array($error)) {
                            continue;
                        }

                        // Chỉ xử lý dữ liệu chung một lần/hồ sơ.
                        if ($rowTemplate === null) {

                            $summary = $this->fileSummaryFromValidation(
                                $validation,
                                $thongtinBn,
                                true
                            );

                            $rowTemplate = [
                                'ma_lk' => (string) $maLk,
                                'ma_bn' => (string) ($maBn ?? ''),

                                'ma_the_bhyt' => $summary['ma_the_bhyt'],
                                'ngay_vao' => $summary['ngay_vao'],
                                'ngay_ra' => $summary['ngay_ra'],
                                'total_amount' => $summary['total_amount'],

                                'xml' => '',
                                'field' => '',
                                'value' => '',
                                'error' => '',
                                'rule_id' => null,
                                'rule_name' => '',
                                'severity' => 'error',
                                'notes' => '',

                                'date' => $this->formatDocumentDate(
                                    $ngayLap
                                ),

                                'status' => $processingStatus === 'failed'
                                    ? 'CHƯA FIX'
                                    : 'ĐÃ FIX'
                            ];
                        }

                        // Sao chép mẫu theo cơ chế copy-on-write.
                        $row = $rowTemplate;

                        $row['xml'] = $xmlType;

                        $row['field'] = (string) (
                            $error['field_name']
                            ?? $error['display_name']
                            ?? ''
                        );

                        $value = $error['value'] ?? null;

                        $row['value'] = is_scalar($value)
                            ? (string) $value
                            : '';

                        $row['error'] = (string) (
                            $error['message'] ?? 'Lỗi validation'
                        );

                        $row['rule_id'] = isset($error['rule_id'])
                            ? (int) $error['rule_id']
                            : null;

                        $row['rule_name'] = (string) (
                            $error['display_name'] ?? ''
                        );

                        $row['severity'] = (string) (
                            $error['severity'] ?? 'error'
                        );

                        $reportRows[] = $row;
                    }
                }
            }

            if ($statement->errno) {
                throw new RuntimeException(
                    'Lỗi đọc báo cáo: ' . $statement->error
                );
            }

            return $reportRows;

        } finally {
            $statement->close();
        }
    }

    public function getAllFileReportRows($date, $to = null, $idKhoa = null)
    {
        $to = $to ?: date('Y-m-d', strtotime($date . ' +1 day'));
        $sql = 'SELECT f.ma_lk AS ma_lk, f.ma_bn AS ma_bn, f.ngay_lap AS ngay_lap, f.processing_status, f.validation_result, f.thongtin_bn,
                    f.id_khoa, kp.ten AS khoa_name,
                    (SELECT h.old_validation_result FROM file_history h
                        WHERE h.file_id = f.id AND h.ma_lk = f.ma_lk COLLATE utf8mb4_unicode_ci
                        ORDER BY h.replaced_at DESC, h.id DESC LIMIT 1) AS previous_validation,
                    (SELECT l.error_detail
                        FROM file_audit_logs l
                        WHERE l.file_id = f.id AND l.ma_lk = f.ma_lk COLLATE utf8mb4_unicode_ci
                        AND l.action IN (\'CREATE\', \'UPDATE\', \'REVALIDATE\', \'REVALIDATE_BEFORE\')
                        AND l.error_detail IS NOT NULL
                        AND TRIM(l.error_detail) <> \'\'
                        ORDER BY l.created_at DESC, l.id DESC
                        LIMIT 1) AS previous_error_detail
                FROM `file` f
                LEFT JOIN `khoa_phong` kp ON kp.ma = f.id_khoa
                WHERE f.update_at >= ? AND f.update_at < ?';
        if ($idKhoa !== null) $sql .= ' AND f.id_khoa = ?';
        $sql .= ' ORDER BY f.update_at DESC, f.id DESC';

        $statement = $this->connection->prepare($sql);
        if (!$statement) throw new RuntimeException('Không thể chuẩn bị dữ liệu tổng hợp file.');
        if ($idKhoa !== null) $statement->bind_param('sss', $date, $to, $idKhoa);
        else $statement->bind_param('ss', $date, $to);
        $statement->execute();
        $result = $statement->get_result();
        if (!$result) throw new RuntimeException('Không thể tải dữ liệu tổng hợp file.');

        $rows = array();
        while ($file = $result->fetch_assoc()) {
            $summary = $this->fileSummaryFromValidation($file['validation_result'], $file['thongtin_bn']);
            $hasCurrentErrors = (int) $summary['error_count'] > 0;
            $previous = $this->fileSummaryFromValidation($file['previous_validation']);
            $previousVersionFailed = (int) $previous['error_count'] > 0;
            $hadPreviousErrors = $previousVersionFailed || trim((string) $file['previous_error_detail']) !== '';
            $correctionStatus = $hasCurrentErrors
                ? ($previousVersionFailed ? 'SUA_CHUA_DAT' : 'CHUA_SUA')
                : ($hadPreviousErrors ? 'DA_SUA' : 'KHONG_LOI');
            $rows[] = array(
                'ma_lk' => (string) $file['ma_lk'], 'ma_bn' => (string) ($file['ma_bn'] ?: ''),
                'id_khoa' => (string) ($file['id_khoa'] ?: ''),
                'khoa_name' => (string) ($file['khoa_name'] ?: ''),
                'ma_the_bhyt' => $summary['ma_the_bhyt'], 'ngay_vao' => $summary['ngay_vao'],
                'ngay_ra' => $summary['ngay_ra'], 'error_count' => $summary['error_count'],
                'warning_count' => $summary['warning_count'],
                'error_fields' => $summary['error_fields'],
                'previous_error_detail' => trim((string) $file['previous_error_detail']) !== ''
                    ? (string) $file['previous_error_detail'] : $previous['error_fields'],
                'correction_status' => $correctionStatus,
                'total_amount' => $summary['total_amount'], 'date' => $this->formatDocumentDate($file['ngay_lap'])
            );
        }

        $result->free();
        $statement->close();
        return $rows;
    }


    private function formatDocumentDate($value)
    {
        $digits = preg_replace(
            '/\D+/',
            '',
            (string) $value
        );

        if (strlen($digits) < 8) {
            return '';
        }

        $ymd = substr($digits, 0, 8);

        $date = DateTime::createFromFormat('!Ymd', $ymd);

        if (!$date || $date->format('Ymd') !== $ymd) {
            return '';
        }

        return $date->format('d.m.Y');
    }


    public function maLkExists($maLk)
    {
        $statement = $this->connection->prepare('SELECT id FROM `file` WHERE ma_lk = ? LIMIT 1');
        if (!$statement) {
            throw new RuntimeException('Không thể kiểm tra MA_LK của hồ sơ.');
        }
        $statement->bind_param('s', $maLk);
        $statement->execute();
        $statement->store_result();
        $exists = $statement->num_rows > 0;
        $statement->close();

        return $exists;
    }

    public function acquireImportLock($maLk)
    {
        // Use the same case, accent and trailing-space equivalence as file.MA_LK.
        $statement = $this->connection->prepare("SELECT CONCAT('ql_xml_', SHA1(WEIGHT_STRING(RTRIM(CONVERT(? USING utf8mb4)) COLLATE utf8mb4_general_ci)))");
        if (!$statement) throw new RuntimeException('Không thể chuẩn bị khóa import XML.');
        try {
            $maLk = (string) $maLk;
            $statement->bind_param('s', $maLk);
            if (!$statement->execute() || !$statement->bind_result($key) || !$statement->fetch() || !$key) {
                throw new RuntimeException('Không thể xác định khóa import XML.');
            }
        } finally {
            $statement->close();
        }
        $statement = $this->connection->prepare('SELECT GET_LOCK(?, 0)');
        if (!$statement) throw new RuntimeException('Không thể chuẩn bị nhận khóa import XML.');
        try {
            $statement->bind_param('s', $key);
            if (!$statement->execute() || !$statement->bind_result($locked) || !$statement->fetch() || $locked === null) {
                throw new RuntimeException('Không thể nhận khóa import XML.');
            }
            if ((int) $locked !== 1) throw new XmlImportBusyException('Hồ sơ đang được worker khác xử lý.');
            return $key;
        } finally {
            $statement->close();
        }
    }

    public function releaseImportLock($key)
    {
        $statement = $this->connection->prepare('SELECT RELEASE_LOCK(?)');
        $statement->bind_param('s', $key);
        $statement->execute();
        $statement->close();
    }

    public function beginImportTransaction()
    {
        if (!$this->connection->begin_transaction()) throw new RuntimeException('Không thể mở giao dịch import XML.');
    }

    public function commitImportTransaction()
    {
        if (!$this->connection->commit()) throw new RuntimeException('Không thể xác nhận giao dịch import XML.');
        $this->clearFileListCache();
    }

    public function rollbackImportTransaction()
    {
        if (!$this->connection->rollback()) throw new RuntimeException('Không thể hoàn tác giao dịch import XML.');
        $this->clearFileListCache();
    }

    public function assertImportKhoa($username, $newKhoa, $existing)
    {
        if (trim((string) $username) === '') return; // File từ thư mục watcher nội bộ.
        $statement = $this->connection->prepare('SELECT adminType, id_khoa FROM `user` WHERE username = ? LIMIT 1');
        $statement->bind_param('s', $username);
        $statement->execute();
        $actor = $statement->get_result()->fetch_assoc();
        $statement->close();
        if ($actor && (int) $actor['adminType'] === 1) return;
        $khoa = $actor ? trim((string) $actor['id_khoa']) : '';
        if ($khoa === '' || strcasecmp($khoa, (string) $newKhoa) !== 0
            || ($existing && strcasecmp($khoa, (string) $existing['id_khoa']) !== 0)) {
            throw new XmlImportRejectedException('Tài khoản không có quyền import hoặc thay thế hồ sơ của khoa này.');
        }
    }

    public function getByMaLk($maLk, $forUpdate = false)
    {
        $statement = $this->connection->prepare(
            'SELECT id, ten, ma_lk AS ma_lk, kichthuoc, file_path, processing_status, validation_result, id_khoa
             FROM `file` WHERE ma_lk = ? LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        if (!$statement) {
            throw new RuntimeException('Không thể đọc hồ sơ theo MA_LK.');
        }
        try {
            $statement->bind_param('s', $maLk);
            if (!$statement->execute() || !($result = $statement->get_result())) {
                throw new RuntimeException('Không thể truy vấn hồ sơ theo MA_LK.');
            }
            return $result->fetch_assoc() ?: false;
        } finally {
            $statement->close();
        }
    }

    public function insert(
        $name,
        $maLk,
        $size,
        $filePath,
        $validationResult = null,
        $status = 'processed',
        $ngayLap = null,
        $maBn = null,
        $hoTen = null,
        array $thongTinBn = null,
        $idKhoa = null
    )
    {
        $jsonValidation = $validationResult === null
            ? null
            : json_encode($validationResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($validationResult !== null && $jsonValidation === false) {
            throw new RuntimeException('Không thể chuyển kết quả kiểm tra sang JSON.');
        }
        $jsonThongTinBn = $thongTinBn === null ? null
            : json_encode($thongTinBn, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($thongTinBn !== null && $jsonThongTinBn === false) {
            throw new RuntimeException('Không thể chuyển thông tin bệnh nhân sang JSON.');
        }

        $statement = $this->connection->prepare(
            'INSERT INTO `file`
             (ten, ma_lk, ma_bn, ho_ten, thongtin_bn, ngay_lap, kichthuoc, file_path, processing_status, validation_result, id_khoa)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị dữ liệu file.');
        }

        $size = (string) $size;
        $queuedFileName = basename($filePath);

        $metaPath = $filePath . '.meta.json';
        if (!is_file($metaPath)) {
            $queueMetaPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage'
                . DIRECTORY_SEPARATOR . 'xml' . DIRECTORY_SEPARATOR
                . basename($filePath) . '.meta.json';
            if (is_file($queueMetaPath)) {
                $metaPath = $queueMetaPath;
            }
        }
        $idKhoaValue = $idKhoa === null ? null : (string) $idKhoa;
        $statement->bind_param('sssssssssss', $name, $maLk, $maBn, $hoTen, $jsonThongTinBn, $ngayLap, $size, $filePath, $status, $jsonValidation, $idKhoaValue);
        if (!$statement->execute()) {
            $statement->close();
            throw new RuntimeException('Không thể lưu file vào cơ sở dữ liệu.');
        }

        if (is_file($metaPath)) {
            @unlink($metaPath);
        }

        $id = $statement->insert_id;
        $statement->close();
        $this->removeUploadQueue($queuedFileName);
        $this->clearFileListCache();
        return $id;
    }

    public function replaceImportedFile(
        $id,
        $name,
        $size,
        $filePath,
        array $validationResult,
        $status,
        $ngayLap = null,
        $maBn = null,
        $hoTen = null,
        array $thongTinBn = null,
        $idKhoa = null
    )
    {
        $jsonValidation = json_encode($validationResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($jsonValidation === false) {
            throw new RuntimeException('Không thể chuyển kết quả kiểm tra sang JSON.');
        }
        $jsonThongTinBn = $thongTinBn === null ? null
            : json_encode($thongTinBn, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($thongTinBn !== null && $jsonThongTinBn === false) {
            throw new RuntimeException('Không thể chuyển thông tin bệnh nhân sang JSON.');
        }

        $queuedFileName = basename($filePath);
        $statement = $this->connection->prepare(
            'UPDATE `file`
             SET ten = ?, ma_bn = ?, ho_ten = ?, thongtin_bn = ?, ngay_lap = ?, kichthuoc = ?, file_path = ?, processing_status = ?, validation_result = ?, id_khoa = ?
             WHERE id = ?'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị dữ liệu import lại.');
        }
        $size = (string) $size;
        $idKhoaValue = $idKhoa === null ? null : (string) $idKhoa;
        $statement->bind_param('ssssssssssi', $name, $maBn, $hoTen, $jsonThongTinBn, $ngayLap, $size, $filePath, $status, $jsonValidation, $idKhoaValue, $id);
        if (!$statement->execute()) {
            $statement->close();
            throw new RuntimeException('Không thể cập nhật file đã tồn tại.');
        }
        $statement->close();

        $this->removeUploadQueue($queuedFileName);
        $this->clearFileListCache();
        return true;
    }

    // ---------------------------------------------------------------------
    // Lưu/cập nhật hồ sơ XML và lịch sử thay thế
    // ---------------------------------------------------------------------

    public function saveFileHistory($existing, $archivePath, $importUsername = null)
    {
        $username = $importUsername !== null ? trim((string) $importUsername)
            : (isset($_SESSION['sUserName']) ? (string) $_SESSION['sUserName'] : null);
        if ($username === null || $username === '') {
            $queue = $this->connection->prepare('SELECT username FROM `xml_upload_queue` WHERE file_name = ? LIMIT 1');
            if ($queue) {
                $queuedName = (string) $existing['ten'];
                $queue->bind_param('s', $queuedName);
                $queue->execute();
                $queueRow = $queue->get_result()->fetch_assoc();
                $username = $queueRow && $queueRow['username'] !== null ? (string) $queueRow['username'] : null;
                $queue->close();
            }
        }
        $khoaName = null;
        if (isset($existing['id_khoa']) && $existing['id_khoa'] !== null) {
            $query = $this->connection->prepare('SELECT ten FROM `khoa_phong` WHERE ma = ? LIMIT 1');
            if ($query) {
                $idKhoa = (string) $existing['id_khoa'];
                $query->bind_param('s', $idKhoa);
                $query->execute();
                $row = $query->get_result()->fetch_assoc();
                $khoaName = $row ? (string) $row['ten'] : null;
                $query->close();
            }
        }
        $hash = is_file($archivePath) ? hash_file('sha256', $archivePath) : null;
        $query = $this->connection->prepare(
            'INSERT INTO `file_history` (file_id, ma_lk, file_name, replaced_at, username, khoa_name, file_path, file_hash, old_validation_result)
             VALUES (?, ?, ?, NOW(), ?, ?, ?, ?, ?)'
        );
        if (!$query) throw new RuntimeException('Không thể chuẩn bị lịch sử file.');
        $id = (int) $existing['id'];
        $maLk = (string) $existing['ma_lk'];
        $name = (string) $existing['ten'];
        $validation = isset($existing['validation_result']) ? $existing['validation_result'] : null;
        $query->bind_param('isssssss', $id, $maLk, $name, $username, $khoaName, $archivePath, $hash, $validation);
        if (!$query->execute()) throw new RuntimeException('Không thể lưu lịch sử file.');
        $query->close();
    }

    // ---------------------------------------------------------------------
    // Nhật ký truy vết và dữ liệu đẩy cổng
    // ---------------------------------------------------------------------

    public function saveAuditLog(
        $fileId,
        $maLk,
        $fileName,
        $action,
        $oldPath,
        $newPath,
        $errorDetail = null,
        $importUsername = null,
        $khoaName = null
    )
    {
        $username = $importUsername !== null ? trim((string) $importUsername)
            : (isset($_SESSION['sUserName']) ? (string) $_SESSION['sUserName'] : null);
        if (($username === null || $username === '') && $fileName !== '') {
            $queue = $this->connection->prepare('SELECT username FROM `xml_upload_queue` WHERE file_name = ? LIMIT 1');
            if ($queue) {
                $queue->bind_param('s', $fileName);
                $queue->execute();
                $queueRow = $queue->get_result()->fetch_assoc();
                $username = $queueRow && $queueRow['username'] !== null ? (string) $queueRow['username'] : null;
                $queue->close();
            }
        }
        $query = $this->connection->prepare(
            'INSERT INTO `file_audit_logs` (file_id, ma_lk, file_name, action, username, khoa_name, file_path_old, file_path_new, error_detail)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$query) throw new RuntimeException('Không thể chuẩn bị nhật ký truy vết.');
        $id = $fileId === null ? null : (int) $fileId;
        $query->bind_param('issssssss', $id, $maLk, $fileName, $action, $username, $khoaName, $oldPath, $newPath, $errorDetail);
        if (!$query->execute()) throw new RuntimeException('Không thể lưu nhật ký truy vết.');
        $auditId = (int) $query->insert_id;
        $query->close();
        return $auditId;
    }

    public function hasImportAudit($auditId, $maLk, $filePath)
    {
        $query = $this->connection->prepare('SELECT id FROM file_audit_logs WHERE id = ? AND ma_lk = ? AND file_path_new = ? LIMIT 1');
        $query->bind_param('iss', $auditId, $maLk, $filePath);
        $query->execute();
        $found = (bool) $query->get_result()->fetch_assoc();
        $query->close();
        return $found;
    }

    public function getAuditLogs($maLk)
    {
        $query = $this->connection->prepare('SELECT created_at, action, username, khoa_name, file_name, file_path_old, file_path_new, error_detail FROM file_audit_logs WHERE ma_lk = ? ORDER BY created_at DESC, id DESC');
        if (!$query) {
            throw new RuntimeException('Không thể tải nhật ký truy vết.');
        }
        $query->bind_param('s', $maLk);
        $query->execute();
        $result = $query->get_result();
        $rows = array();
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $query->close();
        return $rows;
    }

    public function getPortalFiles($date)
    {
        list($from, $to) = self::khoaPeriodBounds($date, 'day');
        $q = $this->connection->prepare("SELECT f.id, f.ten, f.ma_lk, f.file_path
            FROM file f
            WHERE f.update_at >= ? AND f.update_at < ? AND f.processing_status='processed' AND f.da_day_cong=0
              AND NOT EXISTS (SELECT 1 FROM cong_hoso c WHERE c.malk = f.ma_lk)
            ORDER BY f.id");
        if (!$q) {
            throw new RuntimeException('Không thể tải file đẩy cổng.');
        }
        $q->bind_param('ss', $from, $to);
        $q->execute();
        $result = $q->get_result();
        $rows = array();
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $q->close();
        return $rows;
    }

    public function getPortalFilesByIds(array $ids, $allowWarnings = false)
    {
        $ids = array_values(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        }));
        if (!$ids) {
            return array();
        }
        $idList = implode(',', $ids);
        $q = $this->connection->prepare("SELECT f.id, f.ten, f.ma_lk, f.file_path, f.validation_result
            FROM file f
            WHERE f.id IN ($idList) AND f.da_day_cong=0
              AND NOT EXISTS (SELECT 1 FROM cong_hoso c WHERE c.malk = f.ma_lk)");
        $q->execute();
        $result = $q->get_result();
        $rows = array();
        while ($row = $result->fetch_assoc()) {
            $validation = json_decode((string) $row['validation_result'], true);
            $hasErrors = false;
            $hasWarnings = false;
            foreach (is_array($validation) ? $validation : array() as $item) {
                if ((int) ($item['error_count'] ?? 0) > 0) {
                    $hasErrors = true;
                    break;
                }
                $hasWarnings = $hasWarnings || (int) ($item['warning_count'] ?? 0) > 0;
            }
            if (!$hasErrors && ($allowWarnings || !$hasWarnings)) {
                unset($row['validation_result']);
                $rows[] = $row;
            }
        }
        $q->close();
        return $rows;
    }

    public function getCongHosoData($date = null, $maLk = null, $limit = 1000)
    {
        $limit = max(1, min(5000, (int) $limit));
        $where = array();
        $params = array();
        $types = '';
        if ($date !== null) {
            $where[] = 'ngay_day >= ? AND ngay_day < ?';
            list($from, $to) = self::khoaPeriodBounds($date, 'day');
            $params[] = $from;
            $params[] = $to;
            $types .= 'ss';
        }
        if ($maLk !== null && $maLk !== '') {
            $where[] = 'malk = ?';
            $params[] = $maLk;
            $types .= 's';
        }
        $sql = 'SELECT id, cccd, malk, ten_file, nguoi_day, id_khoa, ngay_day
                FROM cong_hoso';
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY id DESC LIMIT ' . $limit;
        $statement = $this->connection->prepare($sql);
        if (!$statement) throw new RuntimeException('Không thể tải dữ liệu cổng hồ sơ.');
        if ($params) $statement->bind_param($types, ...$params);
        if (!$statement->execute()) {
            $statement->close();
            throw new RuntimeException('Không thể tải dữ liệu cổng hồ sơ.');
        }
        $result = $statement->get_result();
        $rows = array();
        while ($row = $result->fetch_assoc()) $rows[] = $row;
        $result->free();
        $statement->close();
        return $rows;
    }

    public function markPortalPushed($id)
    {
        $q = $this->connection->prepare('UPDATE file SET da_day_cong=1 WHERE id=?');
        if (!$q) {
            throw new RuntimeException('Không thể cập nhật trạng thái đẩy cổng.');
        }
        $q->bind_param('i', $id);
        $ok = $q->execute();
        $q->close();
        if ($ok) {
            $this->clearFileListCache();
        }
        return $ok;
    }

    public function getById($id)
    {
        $statement = $this->connection->prepare(
            'SELECT id, ten, ma_lk AS ma_lk, kichthuoc, file_path, processing_status,
                    thongtin_bn, validation_result, id_khoa, da_day_cong, update_at, create_at
             FROM `file` WHERE id = ? LIMIT 1'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể đọc dữ liệu file.');
        }

        $statement->bind_param('i', $id);
        $statement->execute();
        $result = $statement->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $statement->close();

        return $row ?: false;
    }

    public function updateValidationResult($id, array $validationResult)
    {
        $jsonValidation = json_encode($validationResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($jsonValidation === false) {
            throw new RuntimeException('Không thể chuyển kết quả kiểm tra sang JSON.');
        }

        $statement = $this->connection->prepare(
            'UPDATE `file`
             SET validation_result = ?, update_at = update_at
             WHERE id = ?'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị kết quả kiểm tra.');
        }

        $statement->bind_param('si', $jsonValidation, $id);
        if (!$statement->execute()) {
            $statement->close();
            throw new RuntimeException('Không thể cập nhật kết quả kiểm tra.');
        }
        $updated = $statement->affected_rows >= 0;
        $statement->close();
        $this->clearFileListCache();

        return $updated;
    }

    public function updateStorageLocation($id, $filePath, $status)
    {
        $statement = $this->connection->prepare(
            'UPDATE `file`
             SET file_path = ?, processing_status = ?, revalidation_claimed_at = NULL,
                 update_at = update_at
             WHERE id = ?'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị đường dẫn lưu file.');
        }
        $statement->bind_param('ssi', $filePath, $status, $id);
        if (!$statement->execute()) {
            $statement->close();
            throw new RuntimeException('Không thể cập nhật đường dẫn lưu file.');
        }
        $statement->close();
        $this->clearFileListCache();
        return true;
    }

    // ---------------------------------------------------------------------
    // Hàng đợi quét lại: tạo queue, claim batch và đọc tiến độ
    // ---------------------------------------------------------------------

    public function markAllForRevalidation($date, $idKhoa = null)
    {
        list($from, $to) = self::khoaPeriodBounds($date, 'day');
        // Serialize queue creation and batch claiming on the same MySQL mutex.
        // This prevents the range UPDATE below from racing with FOR UPDATE.
        $mutex = $this->connection->query("SELECT GET_LOCK('ql_error_revalidation_queue', 10)");
        if (!$mutex || (int) $mutex->fetch_row()[0] !== 1) {
            throw new RevalidationQueueBusyException('Hàng đợi quét lại đang được xử lý, vui lòng thử lại.');
        }
        $mutex->free();
        try {
        $pendingStatement = $this->connection->prepare(
            "SELECT COUNT(*) AS total FROM `file`
             WHERE update_at >= ? AND update_at < ?
               AND processing_status IN ('pending_revalidation', 'revalidating')"
             . ($idKhoa !== null ? ' AND id_khoa = ?' : '')
        );
        if (!$pendingStatement) {
            throw new RuntimeException('Không thể chuẩn bị kiểm tra hàng đợi quét lại.');
        }
        if ($idKhoa !== null) $pendingStatement->bind_param('sss', $from, $to, $idKhoa);
        else $pendingStatement->bind_param('ss', $from, $to);
        $pendingStatement->execute();
        $pendingResult = $pendingStatement->get_result();
        if (!$pendingResult) {
            throw new RuntimeException('Không thể kiểm tra hàng đợi quét lại.');
        }
        $pendingRow = $pendingResult->fetch_assoc();
        $pendingResult->free();
        $pendingStatement->close();
        if ((int) $pendingRow['total'] > 0) {
            $this->clearFileListCache();
            return -1;
        }
        $statement = $this->connection->prepare(
            "UPDATE `file`
             SET processing_status = 'pending_revalidation',
                 revalidation_claimed_at = NULL,
                 update_at = update_at
             WHERE update_at >= ? AND update_at < ?
               AND processing_status NOT IN ('pending_revalidation', 'revalidating')"
             . ($idKhoa !== null ? ' AND id_khoa = ?' : '') . "
             LIMIT 100"
        );
        if (!$statement) {
            throw new RuntimeException('Không thể tạo hàng đợi quét lại.');
        }
        $affectedRows = 0;
        // Update small batches so the watcher never competes with one large
        // range lock covering all files for the selected day.
        do {
            if ($idKhoa !== null) $statement->bind_param('sss', $from, $to, $idKhoa);
            else $statement->bind_param('ss', $from, $to);
            if (!$statement->execute()) {
                $errorCode = (int) $statement->errno;
                throw new RuntimeException('Queue update failed.', $errorCode);
            }
            $batchRows = $statement->affected_rows;
            $affectedRows += $batchRows;
        } while ($batchRows > 0);
        $statement->close();
        $this->clearFileListCache();
        return $affectedRows;
        } catch (Throwable $exception) {
            $errorCode = (int) $exception->getCode();
            if ($errorCode === 0) {
                $errorCode = (int) $this->connection->errno;
            }
            static $queueRetryCount = 0;
            if (in_array($errorCode, array(1205, 1213), true) && $queueRetryCount < self::MAX_DEADLOCK_RETRIES) {
                $queueRetryCount++;
                usleep($queueRetryCount * 200000 + mt_rand(0, 100000));
                try {
                    return $this->markAllForRevalidation($date, $idKhoa);
                } finally {
                    $queueRetryCount--;
                }
            }
            throw $exception;
        } finally {
            $this->connection->query("SELECT RELEASE_LOCK('ql_error_revalidation_queue')");
        }
    }

    public function claimPendingRevalidation($limit = 2, $date = null, $idKhoa = null, $lockTimeoutSeconds = 10)
    {
        if ($date !== null) list($from, $to) = self::khoaPeriodBounds($date, 'day');
        $limit = max(1, min(20, (int) $limit));
        $lockTimeoutSeconds = max(0, (int) $lockTimeoutSeconds);
        $mutex = $this->connection->query(
            "SELECT GET_LOCK('ql_error_revalidation_queue', " . $lockTimeoutSeconds . ")"
        );
        if (!$mutex || (int) $mutex->fetch_row()[0] !== 1) {
            throw new RevalidationQueueBusyException('Hàng đợi quét lại đang được xử lý, vui lòng thử lại.');
        }
        $mutex->free();
        $this->connection->begin_transaction();
        try {
            $leaseSeconds = self::REVALIDATION_LEASE_SECONDS;
            if (!$this->connection->query(
                "UPDATE `file`
                 SET processing_status = 'pending_revalidation',
                     revalidation_claimed_at = NULL,
                     update_at = update_at
                 WHERE processing_status = 'revalidating'
                   AND (
                       revalidation_claimed_at IS NULL
                       OR revalidation_claimed_at < DATE_SUB(NOW(), INTERVAL " . $leaseSeconds . " SECOND)
                   )"
            )) {
                throw new RuntimeException('Không thể phục hồi hàng đợi quét lại bị gián đoạn.');
            }

            $sql = "SELECT id, ten, ma_lk AS ma_lk, file_path, processing_status, validation_result, id_khoa
                    FROM `file`
                    WHERE processing_status = 'pending_revalidation'";
            if ($date !== null) $sql .= " AND update_at >= ? AND update_at < ?";
            if ($idKhoa !== null) $sql .= " AND id_khoa = ?";
            // MariaDB does not support SKIP LOCKED. The GET_LOCK mutex above
            // serializes the watcher and web requests before this row lock.
            $sql .= " ORDER BY update_at ASC, id ASC LIMIT " . $limit . " FOR UPDATE";
            $statement = $this->connection->prepare($sql);
            if (!$statement) {
                throw new RuntimeException('Không thể chuẩn bị nhận hàng đợi quét lại.');
            }
            if ($date !== null && $idKhoa !== null) $statement->bind_param('sss', $from, $to, $idKhoa);
            elseif ($date !== null) $statement->bind_param('ss', $from, $to);
            elseif ($idKhoa !== null) $statement->bind_param('s', $idKhoa);
            if (!$statement->execute()) {
                $errorCode = (int) $statement->errno;
                $statement->close();
                throw new RuntimeException('Queue claim failed.', $errorCode);
            }
            $result = $statement->get_result();
            if (!$result) {
                throw new RuntimeException('Không thể nhận hàng đợi quét lại.');
            }

            $files = array();
            $ids = array();
            while ($row = $result->fetch_assoc()) {
                $row['id'] = (int) $row['id'];
                $files[] = $row;
                $ids[] = (int) $row['id'];
            }
            $result->free();
            $statement->close();

            if (!empty($ids)) {
                $idList = implode(',', $ids);
                if (!$this->connection->query(
                    "UPDATE `file`
                     SET processing_status = 'revalidating',
                         revalidation_claimed_at = NOW(),
                         update_at = update_at
                     WHERE id IN (" . $idList . ")"
                )) {
                    throw new RuntimeException('Không thể cập nhật hàng đợi quét lại.');
                }
            }
            $this->connection->commit();
            return $files;
        } catch (Throwable $exception) {
            $this->connection->rollback();
            static $retryCount = 0;
            $errorCode = (int) $exception->getCode();
            if ($errorCode === 0) {
                $errorCode = (int) $this->connection->errno;
            }
            if (in_array($errorCode, array(1205, 1213), true) && $retryCount < self::MAX_DEADLOCK_RETRIES) {
                $retryCount++;
                usleep($retryCount * 150000 + mt_rand(0, 100000));
                try {
                    return $this->claimPendingRevalidation($limit, $date, $idKhoa, $lockTimeoutSeconds);
                } finally {
                    $retryCount--;
                }
            }
            throw $exception;
        } finally {
            $this->connection->query("SELECT RELEASE_LOCK('ql_error_revalidation_queue')");
        }
    }

    public function countPendingRevalidation()
    {
        $result = $this->connection->query(
            "SELECT COUNT(*) AS total FROM `file` WHERE processing_status = 'pending_revalidation'"
        );
        if (!$result) {
            throw new RuntimeException('Không thể đếm hàng đợi quét lại.');
        }
        $row = $result->fetch_assoc();
        $result->free();
        return (int) $row['total'];
    }

    public function getRevalidationProgress($date = null, $includeWarningCount = true)
    {
        if ($date !== null) list($from, $to) = self::khoaPeriodBounds($date, 'day');
        $sql = "SELECT
                    SUM(processing_status = 'pending_revalidation') AS pending,
                    SUM(processing_status = 'revalidating') AS revalidating,
                    SUM(processing_status = 'processed') AS success,
                    SUM(processing_status = 'failed') AS failed,
                    COUNT(*) AS total
                FROM `file`";
        if ($date !== null) $sql .= " WHERE update_at >= ? AND update_at < ?";
        $statement = $this->connection->prepare($sql);
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị đọc tiến độ quét lại.');
        }
        if ($date !== null) $statement->bind_param('ss', $from, $to);
        $statement->execute();
        $result = $statement->get_result();
        if (!$result) {
            throw new RuntimeException('Không thể đọc tiến độ quét lại.');
        }
        $row = $result->fetch_assoc();
        $result->free();
        $statement->close();
        $pending = isset($row['pending']) ? (int) $row['pending'] : 0;
        $revalidating = isset($row['revalidating']) ? (int) $row['revalidating'] : 0;
        $warningCount = 0;
        if ($includeWarningCount) {
            // validation_result is an array of XML results; warning_count is stored per item.
            // This scan can be expensive, so realtime queue polling explicitly skips it.
            $warningSql = 'SELECT validation_result FROM `file`';
            if ($date !== null) $warningSql .= ' WHERE update_at >= ? AND update_at < ?';
            $warningStatement = $this->connection->prepare($warningSql);
            if ($warningStatement) {
                if ($date !== null) $warningStatement->bind_param('ss', $from, $to);
                if ($warningStatement->execute()) {
                    $warningResult = $warningStatement->get_result();
                    while ($warningRow = $warningResult->fetch_assoc()) {
                        $validation = json_decode((string) $warningRow['validation_result'], true);
                        if (!is_array($validation)) continue;
                        foreach ($validation as $item) {
                            if (is_array($item)) $warningCount += (int) ($item['warning_count'] ?? 0);
                        }
                    }
                    $warningResult->free();
                }
                $warningStatement->close();
            }
        }
        $progress = array(
            'pending' => $pending,
            'revalidating' => $revalidating,
            'remaining' => $pending + $revalidating,
            'processing' => $pending + $revalidating,
            'success' => isset($row['success']) ? (int) $row['success'] : 0,
            'failed' => isset($row['failed']) ? (int) $row['failed'] : 0,
            'total' => isset($row['total']) ? (int) $row['total'] : 0
        );
        if ($includeWarningCount) $progress['warning_count'] = $warningCount;
        return $progress;
    }

    public function getPendingRevalidation($limit = 2)
    {
        $limit = max(1, min(20, (int) $limit));
        $result = $this->connection->query(
            "SELECT id, ten, ma_lk, file_path, processing_status
             FROM `file`
             WHERE processing_status = 'pending_revalidation'
             ORDER BY update_at ASC, id ASC
             LIMIT " . $limit
        );
        if (!$result) {
            throw new RuntimeException('Không thể đọc hàng đợi quét lại.');
        }
        $files = array();
        while ($row = $result->fetch_assoc()) {
            $row['id'] = (int) $row['id'];
            $files[] = $row;
        }
        $result->free();
        return $files;
    }

    // ---------------------------------------------------------------------
    // Xóa dữ liệu file
    // ---------------------------------------------------------------------

    public function delete($id)
    {
        $statement = $this->connection->prepare('DELETE FROM `file` WHERE id = ? AND da_day_cong = 0');
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị thao tác xóa file.');
        }

        $statement->bind_param('i', $id);
        $statement->execute();
        $deleted = $statement->affected_rows > 0;
        $statement->close();

        return $deleted;
    }

    public function deleteMany(array $ids, $username = null, array $deletedPaths = array())
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));
        if (empty($ids)) {
            return 0;
        }

        $idList = implode(',', $ids);
        $this->connection->begin_transaction();
        try {
            $result = $this->connection->query(
                'SELECT f.id, f.ten, f.ma_lk AS ma_lk, f.file_path, kp.ten AS khoa_name
                 FROM `file` f
                 LEFT JOIN `khoa_phong` kp ON kp.ma = f.id_khoa
                 WHERE f.id IN (' . $idList . ') AND f.da_day_cong = 0
                 FOR UPDATE'
            );
            if ($result === false) throw new RuntimeException('Không thể đọc các file cần xóa.');
            $files = array();
            while ($row = $result->fetch_assoc()) $files[] = $row;
            $result->free();

            foreach ($files as $file) {
                $fileId = (int) $file['id'];
                $this->saveAuditLog(
                    $fileId,
                    (string) $file['ma_lk'],
                    (string) $file['ten'],
                    'DELETE',
                    (string) $file['file_path'],
                    isset($deletedPaths[$fileId]) ? $deletedPaths[$fileId] : null,
                    null,
                    $username,
                    $file['khoa_name'] !== null ? (string) $file['khoa_name'] : null
                );
            }

            if (!empty($files)) {
                $deleteIds = implode(',', array_map(function ($file) {
                    return (int) $file['id'];
                }, $files));
                if (!$this->connection->query('DELETE FROM `file` WHERE id IN (' . $deleteIds . ')')) {
                    throw new RuntimeException('Không thể xóa các file đã chọn.');
                }
                if ($this->connection->affected_rows !== count($files)) {
                    throw new RuntimeException('Số lượng file đã xóa không khớp.');
                }
            }
            $this->connection->commit();
        } catch (Throwable $exception) {
            $this->connection->rollback();
            throw $exception;
        }
        $deleted = count($files);
        $this->clearFileListCache();
        return $deleted;
    }

}
