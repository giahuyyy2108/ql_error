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
    const MAX_REVALIDATION_ATTEMPTS = 3;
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
        $lock = @fopen($dir . '/file-data-version.lock', 'c');
        try {
            if ($lock) flock($lock, LOCK_EX);
            foreach (glob($dir . '/file-list-*.json') ?: array() as $path) @unlink($path);
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    public function getFileDataVersion()
    {
        $dir = dirname(__DIR__, 2) . '/storage/runtime';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);

        // The existing cache invalidation also removes this marker, including
        // when a background worker has not yet been restarted after deployment.
        $path = $dir . '/file-list-generation.json';
        $lock = @fopen($dir . '/file-data-version.lock', 'c');
        if (!$lock) return null;
        try {
            if (!flock($lock, LOCK_EX)) return null;
            $version = @file_get_contents($path);
            if (is_string($version) && preg_match('/^[a-f0-9]{32}$/D', $version)) {
                return $version;
            }
            $version = bin2hex(random_bytes(16));
            return @file_put_contents($path, $version, LOCK_EX) === strlen($version) ? $version : null;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function findUserKhoa($username)
    {
        $statement = $this->connection->prepare(
            'SELECT adminType, id_khoa FROM `user` WHERE username = ? LIMIT 1'
        );
        if (!$statement) throw new RuntimeException('Không thể xác định khoa của người dùng.');
        $statement->bind_param('s', $username);
        $statement->execute();
        $row = $statement->get_result()->fetch_assoc();
        $statement->close();
        return array(
            'found' => (bool) $row,
            'adminType' => $row ? (int) $row['adminType'] : 0,
            'id_khoa' => ($row && $row['id_khoa'] !== null) ? (string) $row['id_khoa'] : null
        );
    }

    public function getCurrentUserKhoa($username)
    {
        $user = $this->findUserKhoa($username);
        if (!$user['found']) {
            throw new RuntimeException('Không tìm thấy tài khoản. Vui lòng đăng nhập lại.');
        }
        if ($user['adminType'] === 1 || trim((string) $user['id_khoa']) === '') return null;
        $root = $this->resolveRootKhoaCode($user['id_khoa']);
        if ($root === null) throw new RuntimeException('Khoa được gán cho tài khoản không hợp lệ.');
        return $root;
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
        if (count($fileNames) > 100) {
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

        $params = $idKhoa === null ? $names : array_merge(array($idKhoa), $names);
        $placeholders = implode(',', array_fill(0, count($names), '?'));
        $stmt = $this->connection->prepare(
            'SELECT COUNT(*) AS total FROM xml_upload_queue WHERE '
            . ($idKhoa === null ? '' : 'id_khoa = ? AND ') . 'file_name IN (' . $placeholders . ')'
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

    public function countActiveQueuedUploadFiles($date = null, $period = 'day')
    {
        $activeNames = $this->activeQueuedXmlNames();
        if (!$activeNames) return 0;

        $userKhoa = $this->listKhoaScope();
        $filterByKhoa = $userKhoa !== null;

        $sql = 'SELECT file_name FROM `xml_upload_queue`';
        $conditions = array();
        $dateFrom = null;
        $dateTo = null;
        if ($date !== null) {
            $conditions[] = 'created_at >= ? AND created_at < ?';
            list($dateFrom, $dateTo) = self::khoaPeriodBounds($date, $period);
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

    public function __construct(mysqli $connection = null)
    {
        if ($connection !== null) {
            $this->connection = $connection;
            return;
        }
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

    /** Only transfer the large validation JSON for records without a usable summary. */
    private function usableListSummary($includePatient = false)
    {
        $usable = "f.correction_status IS NOT NULL AND CASE WHEN JSON_VALID(f.report_summary)
            THEN JSON_CONTAINS_PATH(f.report_summary, 'all', '$.ma_the_bhyt', '$.ngay_vao',
                '$.ngay_ra', '$.error_fields', '$.total_amount') ELSE 0 END";
        if ($includePatient) {
            // Older summaries omit these fields. Use the original XML fallback if any
            // patient value is absent, blank or not a string/number.
            $patientChecks = array();
            foreach (array('ngaySinh', 'gioiTinh', 'maSoBHXH', 'diaChi') as $field) {
                $value = "JSON_EXTRACT(f.thongtin_bn, '$." . $field . "')";
                $patientChecks[] = "JSON_TYPE($value) IN ('STRING', 'INTEGER', 'DOUBLE')
                    AND JSON_UNQUOTE($value) REGEXP '[^[:space:][:cntrl:]]'";
            }
            $usable .= ' AND CASE WHEN JSON_VALID(f.thongtin_bn) THEN ('
                . implode(' AND ', $patientChecks) . ') ELSE 0 END';
        }
        return 'COALESCE((' . $usable . '), 0)';
    }

    private function listRowSummary(array $row)
    {
        if (empty($row['use_summary'])) {
            return $this->fileSummaryFromValidation($row['validation_result'], $row['thongtin_bn']);
        }
        $summary = json_decode($row['report_summary'], true);
        // Keep the current stored patient data authoritative, including backfilled data.
        $patient = $this->fileSummaryFromValidation(null, $row['thongtin_bn']);
        foreach (array('ma_the_bhyt', 'ngay_vao', 'ngay_ra', 'error_fields', 'total_amount') as $key) {
            if ($key !== 'ma_the_bhyt' || $patient[$key] === '') {
                $patient[$key] = $summary[$key];
            }
        }
        $patient['error_count'] = (int) $row['error_count'];
        $patient['warning_count'] = (int) $row['warning_count'];
        return $patient;
    }

    /** Stream prepared SELECT results so legacy large JSON rows do not accumulate in memory. */
    private function streamStatementRows(mysqli_stmt $statement)
    {
        $metadata = $statement->result_metadata();
        if (!$metadata) throw new RuntimeException('Không thể đọc cấu trúc dữ liệu.');
        $values = array();
        $bindings = array();
        foreach ($metadata->fetch_fields() as $field) {
            $values[$field->name] = null;
            $bindings[] = &$values[$field->name];
        }
        $metadata->free();
        if (!$statement->bind_result(...$bindings)) throw new RuntimeException('Không thể liên kết dữ liệu.');
        while ($statement->fetch()) {
            $row = array();
            foreach ($values as $key => $value) $row[$key] = $value;
            yield $row;
        }
        if ($statement->errno) throw new RuntimeException('Không thể đọc dữ liệu: ' . $statement->error);
    }


    private function listKhoaScope()
    {
        return $this->getCurrentUserKhoa($_SESSION['sUserName'] ?? '');
    }

    private function listFilter($date, $khoa, $search, $period = 'day')
    {
        $conditions = array();
        $params = array();
        if ($khoa !== null) {
            $conditions[] = 'f.id_khoa = ?';
            $params[] = $khoa;
        }
        if ($search !== '') {
            $term = '%' . str_replace(array('!', '%', '_'), array('!!', '!%', '!_'), $search) . '%';
            $conditions[] = "(f.ma_bn LIKE ? ESCAPE '!' OR f.ma_lk LIKE ? ESCAPE '!'
                OR f.ho_ten LIKE ? ESCAPE '!' OR f.ten LIKE ? ESCAPE '!'
                OR f.thongtin_bn COLLATE utf8mb4_unicode_ci LIKE ? ESCAPE '!'
                OR f.validation_result COLLATE utf8mb4_unicode_ci LIKE ? ESCAPE '!')";
            $params = array_merge($params, array_fill(0, 6, $term));
        } elseif ($date !== null) {
            list($from, $to) = self::khoaPeriodBounds($date, $period);
            $conditions[] = 'f.update_at >= ? AND f.update_at < ?';
            $params[] = $from;
            $params[] = $to;
        }
        return array($conditions ? implode(' AND ', $conditions) : '1=1', $params);
    }

    private function listStatement($sql, array $params)
    {
        $statement = $this->connection->prepare($sql);
        if (!$statement) throw new RuntimeException('Cannot prepare file list query.');
        try {
            if ($params) $statement->bind_param(str_repeat('s', count($params)), ...$params);
            if (!$statement->execute()) throw new RuntimeException('Cannot execute file list query.');
            return $statement;
        } catch (Throwable $e) {
            $statement->close();
            throw $e;
        }
    }

    private function listRows(array $filter, $hoso, $order = '', $length = null, $start = 0)
    {
        list($where, $params) = $filter;
        $usable = $this->usableListSummary($hoso);
        $sort = 'f.da_day_cong ASC, ' . $order . 'f.update_at DESC, f.id DESC';
        $from = '`file` f';
        if ($length !== null) {
            // Locate the page using only IDs before loading patient and validation JSON.
            $from = '(SELECT f.id FROM `file` f WHERE ' . $where . ' ORDER BY ' . $sort
                . ' LIMIT ' . (int) $length . ' OFFSET ' . (int) $start . ') page'
                . ' JOIN `file` f ON f.id = page.id';
            $where = '1=1';
        }
        $sql = 'SELECT f.id, f.ten, f.ma_lk AS ma_lk, f.ma_bn AS ma_bn, f.ho_ten, f.thongtin_bn,
                    f.kichthuoc, f.processing_status, f.da_day_cong, f.report_summary,
                    f.error_count, f.warning_count, ' . $usable . ' AS use_summary,
                    raw.validation_result, f.update_at
                FROM ' . $from . ' LEFT JOIN `file` raw ON raw.id = f.id AND NOT ' . $usable . '
                WHERE ' . $where . ' ORDER BY ' . $sort;
        $statement = $this->listStatement($sql, $params);
        $files = array();
        try {
            foreach ($this->streamStatementRows($statement) as $row) {
                $summary = $this->listRowSummary($row);
                $timestamp = strtotime($row['update_at']);
                $file = array(
                    'id' => (int) $row['id'], 'name' => $row['ten'],
                    'ma_lk' => $row['ma_lk'], 'ma_bn' => $row['ma_bn'] ?? '',
                    'ho_ten' => $row['ho_ten'] ?? '', 'ma_the_bhyt' => $summary['ma_the_bhyt']
                );
                if ($hoso) {
                    foreach (array('ngay_sinh', 'gioi_tinh', 'ma_so_bhxh', 'dia_chi') as $key) {
                        $file[$key] = $summary[$key];
                    }
                }
                foreach (array('ngay_vao', 'ngay_ra', 'error_count', 'warning_count', 'error_fields', 'total_amount') as $key) {
                    $file[$key] = $summary[$key];
                }
                if (!$hoso) $file['size'] = (int) $row['kichthuoc'];
                $file['status'] = $row['processing_status'];
                $file['da_day_cong'] = (bool) $row['da_day_cong'];
                $file['modified'] = $timestamp ? date('d/m/Y H:i:s', $timestamp) : '';
                if ($hoso) $file['update_date'] = substr((string) $row['update_at'], 0, 10);
                else $file['timestamp'] = $timestamp ?: 0;
                $files[] = $file;
            }
        } finally {
            $statement->close();
        }
        return $files;
    }

    public function getList($date, $search = '', $dataVersion = null, $period = 'day')
    {
        $search = trim((string) $search);
        $khoa = $this->listKhoaScope();
        $cachePath = $search === '' && $dataVersion !== null
            ? $this->fileListCachePath($date, $khoa ?? 'admin') : null;
        if ($cachePath !== null && is_file($cachePath) && (time() - (int) @filemtime($cachePath)) < 60) {
            $cached = json_decode((string) @file_get_contents($cachePath), true);
            if (is_array($cached) && ($cached['version'] ?? null) === $dataVersion
                && isset($cached['rows']) && is_array($cached['rows'])) return $cached['rows'];
        }
        $files = $this->listRows($this->listFilter($date, $khoa, $search, $period), false);
        if ($cachePath !== null) {
            @file_put_contents($cachePath, json_encode(array('version' => $dataVersion, 'rows' => $files),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        }
        return $files;
    }

    public function getListByKhoa($date, $idKhoa, $search = '', $period = 'day')
    {
        return $this->listRows($this->listFilter($date, $idKhoa, trim((string) $search), $period), true);
    }

    private function listAggregate(array $filter, $statistics = false)
    {
        list($where, $params) = $filter;
        $sql = 'SELECT COUNT(*) AS total, COALESCE(SUM(COALESCE(f.da_day_cong, 0) = 0), 0) AS deletable';
        if ($statistics) {
            $usable = $this->usableListSummary();
            $sql .= ", COALESCE(SUM(f.processing_status = 'failed'), 0) AS failed,
                COALESCE(SUM(f.processing_status IN ('pending_revalidation', 'revalidating', 'processing')), 0) AS processing,
                COALESCE(SUM(CASE WHEN $usable THEN f.warning_count ELSE 0 END), 0) AS warnings,
                COALESCE(SUM(NOT $usable), 0) AS legacy_count";
        }
        $statement = $this->listStatement($sql . ' FROM `file` f WHERE ' . $where, $params);
        try {
            $aggregate = array_map('intval', $statement->get_result()->fetch_assoc());
        } finally {
            $statement->close();
        }
        if ($statistics && $aggregate['legacy_count'] > 0) {
            // Only older/incomplete summaries require reading raw validation JSON.
            $statement = $this->listStatement('SELECT raw.validation_result, raw.thongtin_bn FROM '
                . '(SELECT f.id FROM `file` f WHERE ' . $where . ' AND NOT ' . $usable
                . ' LIMIT 18446744073709551615) legacy JOIN `file` raw ON raw.id = legacy.id', $params);
            try {
                foreach ($this->streamStatementRows($statement) as $row) {
                    $summary = $this->fileSummaryFromValidation($row['validation_result'], $row['thongtin_bn']);
                    $aggregate['warnings'] += $summary['warning_count'];
                }
            } finally {
                $statement->close();
            }
        }
        if ($statistics) {
            unset($aggregate['legacy_count']);
            $aggregate['success'] = $aggregate['total'] - $aggregate['failed'] - $aggregate['processing'];
        }
        return $aggregate;
    }

    private function periodListStatistics($date, $khoa, $dataVersion, $period = 'day')
    {
        $filter = $this->listFilter($date, $khoa, '', $period);
        if ($dataVersion === null) return $this->listAggregate($filter, true);
        $path = $this->fileListCachePath($date, 'statistics|' . ($khoa === null ? 'all' : 'khoa|' . $khoa));
        $lock = @fopen($path . '.lock', 'c');
        if (!$lock) return $this->listAggregate($filter, true);
        try {
            if (!flock($lock, LOCK_EX)) return $this->listAggregate($filter, true);
            if (is_file($path) && time() - (int) @filemtime($path) < 60) {
                $cached = json_decode((string) @file_get_contents($path), true);
                if (is_array($cached) && ($cached['version'] ?? null) === $dataVersion
                    && is_array($cached['statistics'] ?? null)) return $cached['statistics'];
            }
            $statistics = $this->listAggregate($filter, true);
            @file_put_contents($path, json_encode(array('version' => $dataVersion, 'statistics' => $statistics)), LOCK_EX);
            return $statistics;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function listPageOrder(array $requested, $hoso)
    {
        $columns = $hoso
            ? array(2 => 'ma_bn', 3 => 'ma_the_bhyt', 4 => 'ngay_sinh', 5 => 'gioi_tinh',
                6 => 'ngay_vao', 7 => 'ngay_ra', 8 => 'error_count', 9 => 'error_fields', 10 => 'total_amount')
            : array(2 => 'ma_bn', 3 => 'ma_the_bhyt', 4 => 'ngay_vao', 5 => 'ngay_ra',
                6 => 'error_count', 7 => 'error_fields', 8 => 'total_amount');
        $order = array();
        foreach (array_slice($requested, 0, count($columns)) as $item) {
            if (!is_array($item) || !isset($item['column'], $item['dir'])
                || !is_scalar($item['column']) || !ctype_digit((string) $item['column'])) continue;
            $column = (int) $item['column'];
            if (!isset($columns[$column]) || !in_array($item['dir'], array('asc', 'desc'), true)) continue;
            $order[$columns[$column]] = $item['dir'];
        }
        return $order;
    }

    private function listSqlOrder(array $order)
    {
        $patient = array('ma_the_bhyt' => 'maThe', 'dia_chi' => 'diaChi', 'ngay_sinh' => 'ngaySinh', 'gioi_tinh' => 'gioiTinh');
        $parts = array();
        foreach ($order as $key => $direction) {
            if ($key === 'ma_bn') $expr = "COALESCE(f.ma_bn, '')";
            elseif ($key === 'error_count') $expr = 'f.error_count';
            elseif (isset($patient[$key])) {
                $expr = "CASE WHEN JSON_VALID(f.thongtin_bn) THEN NULLIF(TRIM(JSON_UNQUOTE(JSON_EXTRACT(f.thongtin_bn, '$." . $patient[$key] . "'))), '') END";
                $expr = $key === 'ma_the_bhyt'
                    ? "COALESCE($expr, JSON_UNQUOTE(JSON_EXTRACT(f.report_summary, '$.ma_the_bhyt')), '')"
                    : "COALESCE($expr, '')";
            } else {
                $expr = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(f.report_summary, '$." . $key . "')), '')";
                if ($key === 'total_amount') $expr = "CAST($expr AS DECIMAL(24,4))";
            }
            $parts[] = $expr . ' ' . strtoupper($direction);
        }
        return $parts ? implode(', ', $parts) . ', ' : '';
    }

    // Reuse a bounded set of matching IDs for counts, legacy sorting and the page.
    // Keep the original SQL LIKE semantics, including searches inside raw JSON.
    private function boundedListSearch(array $filter, $khoa, $dataVersion = null)
    {
        $matched = null;
        if ($dataVersion !== null) {
            $key = hash('sha256', serialize($filter));
            // Fixed slots bound disk use, even with many distinct search terms.
            $path = dirname(__DIR__, 2) . '/storage/runtime/file-list-search-' . substr($key, 0, 2) . '.json';
            $lock = @fopen($path . '.lock', 'c');
            if ($lock) {
                try {
                    if (flock($lock, LOCK_EX)) {
                        $cached = json_decode((string) @file_get_contents($path), true);
                        if (is_array($cached) && ($cached['key'] ?? null) === $key
                            && ($cached['version'] ?? null) === $dataVersion
                            && ($cached['expires'] ?? 0) >= time()
                            && is_array($cached['matched']['ids'] ?? null)
                            && count($cached['matched']['ids']) <= 5000
                            && isset($cached['matched']['deletable'])) {
                            $matched = $cached['matched'];
                        } else {
                            $matched = $this->queryBoundedListSearch($filter);
                            if ($matched !== null && $this->getFileDataVersion() === $dataVersion) {
                                @file_put_contents($path, json_encode(array('key' => $key,
                                    'version' => $dataVersion, 'expires' => time() + 30,
                                    'matched' => $matched)), LOCK_EX);
                            }
                        }
                        return $this->boundedListSearchFilter($matched, $khoa);
                    }
                } finally {
                    fclose($lock);
                }
            }
        }
        return $this->boundedListSearchFilter($this->queryBoundedListSearch($filter), $khoa);
    }

    private function queryBoundedListSearch(array $filter)
    {
        list($where, $params) = $filter;
        $statement = $this->listStatement('SELECT f.id, COALESCE(f.da_day_cong, 0) AS locked'
            . ' FROM `file` f WHERE ' . $where . ' LIMIT 5001', $params);
        try {
            $result = $statement->get_result();
            if ($result->num_rows > 5000) return null;
            $ids = array();
            $deletable = 0;
            while ($row = $result->fetch_assoc()) {
                $ids[] = (int) $row['id'];
                if ((int) $row['locked'] === 0) $deletable++;
            }
        } finally {
            $statement->close();
        }
        return array('ids' => $ids, 'deletable' => $deletable);
    }

    private function boundedListSearchFilter($matched, $khoa)
    {
        if ($matched === null) return null;
        $ids = array_map('intval', $matched['ids']);
        list($scope, $scopeParams) = $this->listFilter(null, $khoa, '');
        $idCondition = $ids ? 'f.id IN (' . implode(',', $ids) . ')' : '1=0';
        return array('filter' => array($scope . ' AND ' . $idCondition, $scopeParams),
            'aggregate' => array('total' => count($ids), 'deletable' => (int) $matched['deletable']));
    }

    public function getListPage($date, $search, array $page, $idKhoa = null, $hoso = false, $dataVersion = null, $period = 'day')
    {
        $khoa = $hoso ? $idKhoa : $this->listKhoaScope();
        $search = trim((string) $search);
        $start = max(0, is_scalar($page['start'] ?? null) ? (int) $page['start'] : 0);
        $length = max(1, min(500, is_scalar($page['length'] ?? null) ? (int) $page['length'] : 100));
        $filter = $this->listFilter($date, $khoa, $search, $period);
        $matched = $search !== '' ? $this->boundedListSearch($filter, $khoa, $dataVersion) : null;
        if ($matched !== null) {
            $filter = $matched['filter'];
            $aggregate = $hoso ? $this->listAggregate($filter, true) : $matched['aggregate'];
        } else {
            $aggregate = !$hoso && $search === '' ? $this->periodListStatistics($date, $khoa, $dataVersion, $period)
                : $this->listAggregate($filter, $hoso);
        }
        $total = $search === '' ? $aggregate['total']
            : $this->listAggregate($this->listFilter(null, $khoa, ''))['total'];
        $statistics = $hoso ? $aggregate : ($search === '' ? $aggregate
            : $this->periodListStatistics($date, $khoa, $dataVersion, $period));
        $order = $this->listPageOrder(is_array($page['order'] ?? null) ? $page['order'] : array(), $hoso);
        $legacySort = false;
        if (array_diff(array_keys($order), array('ma_bn'))) {
            list($where, $params) = $filter;
            $statement = $this->listStatement('SELECT 1 FROM `file` f WHERE ' . $where
                . ' AND NOT ' . $this->usableListSummary($hoso) . ' LIMIT 1', $params);
            try {
                $legacySort = (bool) $statement->get_result()->fetch_row();
            } finally {
                $statement->close();
            }
        }
        if ($legacySort) {
            // Older rows may have values only in XML; keep sorting correct across pages.
            $rows = $this->listRows($filter, $hoso);
            usort($rows, function ($a, $b) use ($order) {
                $locked = $a['da_day_cong'] <=> $b['da_day_cong'];
                if ($locked) return $locked;
                foreach ($order as $key => $direction) {
                    $comparison = in_array($key, array('error_count', 'total_amount'), true)
                        ? ((float) $a[$key] <=> (float) $b[$key])
                        : strnatcasecmp((string) $a[$key], (string) $b[$key]);
                    if ($comparison) return $direction === 'desc' ? -$comparison : $comparison;
                }
                return 0; // PHP 8 stable sort preserves default update_at/id order.
            });
            $rows = array_slice($rows, $start, $length);
        } else {
            $rows = $this->listRows($filter, $hoso, $this->listSqlOrder($order), $length, $start);
        }
        return array('draw' => max(0, (int) ($page['draw'] ?? 0)), 'recordsTotal' => $total,
            'recordsFiltered' => $aggregate['total'], 'data' => $rows, 'statistics' => $statistics);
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
        list($from, $to) = self::khoaPeriodBounds($date, $period);
        $statement = $this->connection->prepare(
            'SELECT id, ma_lk AS ma_lk, ma_bn AS ma_bn, validation_result, update_at FROM `file`
             WHERE ' . ($idKhoa === null ? '' : 'id_khoa = ? AND ') . 'update_at >= ? AND update_at < ?
               AND validation_result IS NOT NULL AND validation_result <> \'\'
             ORDER BY update_at DESC, id DESC'
        );
        if (!$statement) throw new RuntimeException('Không thể chuẩn bị dữ liệu lỗi của khoa.');
        if ($idKhoa === null) $statement->bind_param('ss', $from, $to);
        else $statement->bind_param('sss', $idKhoa, $from, $to);
        try {
            if (!$statement->execute()) throw new RuntimeException('Không thể truy vấn dữ liệu lỗi của khoa.');
            return self::buildHosoExportErrors($this->streamStatementRows($statement), $period);
        } finally {
            $statement->close();
        }
    }

    /** Chỉ đếm lỗi thật (không đếm warning); nhóm theo XML + trường + nội dung + quy tắc. */
    public static function buildHosoExportErrors(iterable $files, $period)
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

    /** Giới hạn theo khoa đã xác thực; null là phạm vi toàn viện. */
    public function getByIdForKhoa($id, $idKhoa)
    {
        $statement = $this->connection->prepare(
            'SELECT id, ten, ma_lk AS ma_lk, ma_bn AS ma_bn, ho_ten, thongtin_bn, file_path, processing_status, validation_result,
                    id_khoa, da_day_cong, update_at
             FROM `file` WHERE id = ?' . ($idKhoa === null ? '' : ' AND id_khoa = ?') . ' LIMIT 1'
        );
        if (!$statement) throw new RuntimeException('Không thể đọc hồ sơ.');
        if ($idKhoa === null) $statement->bind_param('i', $id);
        else $statement->bind_param('is', $id, $idKhoa);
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
             WHERE ' . ($idKhoa === null ? '' : 'id_khoa = ? AND ') . 'update_at >= ? AND update_at < ? AND da_day_cong = 0
             ORDER BY id ASC LIMIT ' . $limit
        );
        if (!$statement) throw new RuntimeException('Không thể lấy danh sách hồ sơ cần xóa.');
        if ($idKhoa === null) $statement->bind_param('ss', $from, $to);
        else $statement->bind_param('sss', $idKhoa, $from, $to);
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
                 WHERE f.id = ?' . ($idKhoa === null ? '' : ' AND f.id_khoa = ?') . '
                   AND f.update_at >= ? AND f.update_at < ? AND f.da_day_cong = 0
                 LIMIT 1 FOR UPDATE'
            );
            if (!$select) throw new RuntimeException('Không thể đọc hồ sơ cần xóa.');
            if ($idKhoa === null) $select->bind_param('iss', $id, $from, $to);
            else $select->bind_param('isss', $id, $idKhoa, $from, $to);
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

                $fallbackErrors = 0;
                $fallbackWarnings = 0;
                if (!isset($item['error_count']) || !isset($item['warning_count'])) {
                    foreach (is_array($errors) ? $errors : array() as $error) {
                        if (!is_array($error)) continue;
                        if (strtolower((string) ($error['severity'] ?? '')) === 'warning') $fallbackWarnings++;
                        else $fallbackErrors++;
                    }
                }
                $summary['error_count'] += max(0, (int) ($item['error_count'] ?? $fallbackErrors));
                $summary['warning_count'] += max(0, (int) ($item['warning_count'] ?? $fallbackWarnings));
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



    // Current correction state. Legacy records are evaluated only until backfilled.
    public function correctionSnapshot(array $file)
    {
        if (isset($file['correction_status'])) {
            return array(
                'status' => (int) $file['correction_status'],
                'errors' => (int) $file['error_count'],
                'warnings' => (int) $file['warning_count'],
                'count' => (int) $file['correction_count'],
                'corrected_at' => $file['corrected_at'],
                'previous_error_detail' => $file['previous_error_detail'],
                'summary' => $file['report_summary'] ?: $this->nextCorrectionState(
                    json_decode((string) ($file['validation_result'] ?? ''), true),
                    $file['thongtin_bn'] ?? null
                )['summary']
            );
        }
        $validation = json_decode((string) ($file['validation_result'] ?? ''), true);
        $state = $this->nextCorrectionState($validation, $file['thongtin_bn'] ?? null);
        $id = (int) $file['id'];
        $maLk = $file['ma_lk'];
        $query = $this->connection->prepare(
            'SELECT old_validation_result FROM file_history
             WHERE file_id = ? AND ma_lk = ? ORDER BY replaced_at DESC, id DESC'
        );
        $query->bind_param('is', $id, $maLk);
        $query->execute();
        $history = $query->get_result();
        $previousFailed = false;
        $first = true;
        while ($row = $history->fetch_assoc()) {
            $old = $this->fileSummaryFromValidation($row['old_validation_result']);
            if ($first) {
                $previousFailed = $old['error_count'] > 0;
                $first = false;
            }
            if ($old['error_count'] > 0) {
                $state['count']++;
                if ($state['previous_error_detail'] === null) {
                    $state['previous_error_detail'] = $old['error_fields'] ?: null;
                }
            }
        }
        $query->close();
        $query = $this->connection->prepare(
            "SELECT action, error_detail, created_at FROM file_audit_logs
             WHERE file_id = ? AND ma_lk = ?
             AND action IN ('CREATE', 'UPDATE', 'REVALIDATE', 'REVALIDATE_BEFORE')
             ORDER BY created_at DESC, id DESC"
        );
        $query->bind_param('is', $id, $maLk);
        $query->execute();
        $audit = $query->get_result();
        $lastSuccess = null;
        $hadError = false;
        while ($row = $audit->fetch_assoc()) {
            if (trim((string) $row['error_detail']) !== '') {
                $state['previous_error_detail'] = $row['error_detail'];
                $hadError = true;
                break;
            }
            if ($row['action'] === 'UPDATE' || $row['action'] === 'REVALIDATE') {
                $lastSuccess = $row['created_at'];
            }
        }
        $query->close();
        if ($state['status'] !== null) {
            $state['status'] = $state['errors'] > 0
                ? ($previousFailed ? 2 : 1)
                : (($previousFailed || $hadError || $state['count'] > 0) ? 3 : 0);
            if ($state['status'] === 3 && $hadError) $state['corrected_at'] = $lastSuccess;
        }
        return $state;
    }

    private function nextCorrectionState($validation, $patientInfo, array $old = null, $replacement = false)
    {
        $summary = $this->fileSummaryFromValidation($validation, $patientInfo);
        $errors = $summary['error_count'];
        $warnings = $summary['warning_count'];
        $valid = is_array($validation) && count(array_filter($validation, 'is_array')) > 0;
        $status = null;
        $count = $old['count'] ?? 0;
        $correctedAt = $old['corrected_at'] ?? null;
        $detail = $old['previous_error_detail'] ?? null;
        if ($replacement && ($old['errors'] ?? 0) > 0) $count++;
        if ($valid) {
            if ($errors > 0) {
                $status = ($replacement ? ($old['errors'] ?? 0) > 0 : ($old['status'] ?? null) === 2) ? 2 : 1;
                require_once __DIR__ . '/../common/XmlFileRevalidationService.php';
                $detail = XmlFileRevalidationService::errorDetail($validation) ?: ($summary['error_fields'] ?: $detail);
            } else {
                $status = (($old['errors'] ?? 0) > 0 || ($old['status'] ?? null) === 3 || $count > 0 || $detail !== null) ? 3 : 0;
                if ($status === 3 && ($old['errors'] ?? 0) > 0) $correctedAt = date('Y-m-d H:i:s');
            }
        }
        return array(
            'status' => $status, 'errors' => $errors, 'warnings' => $warnings,
            'count' => $count, 'corrected_at' => $correctedAt,
            'previous_error_detail' => $detail,
            'summary' => json_encode(array_intersect_key($summary, array_flip(array(
                'ma_the_bhyt', 'ngay_vao', 'ngay_ra', 'error_fields', 'total_amount'
            ))), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    }

    public function correctionAuditChange($before, $fileId, $startedAt)
    {
        $after = $this->getById($fileId);
        return array(
            'old' => $before,
            'new' => $this->correctionSnapshot($after),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000)
        );
    }

    // Backfill in small transactions; a concurrent import/revalidation uses the same lock.
    public function backfillCorrectionStates($batchSize = 200, &$busyCount = 0)
    {
        $lastId = 0;
        $updated = 0;
        $busyCount = 0;
        $batchSize = max(1, min(1000, (int) $batchSize));
        do {
            $query = $this->connection->prepare(
                'SELECT id, ma_lk AS ma_lk FROM file WHERE id > ? AND correction_status IS NULL ORDER BY id LIMIT ?'
            );
            $query->bind_param('ii', $lastId, $batchSize);
            $query->execute();
            $rows = $query->get_result()->fetch_all(MYSQLI_ASSOC);
            $query->close();
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                try {
                    $lock = $this->acquireImportLock($row['ma_lk']);
                } catch (XmlImportBusyException $exception) {
                    $busyCount++;
                    continue;
                }
                try {
                    $this->beginImportTransaction();
                    $current = $this->getByMaLk($row['ma_lk'], true);
                    if ($current && (int) $current['id'] === $lastId && $current['correction_status'] === null) {
                        $state = $this->correctionSnapshot($current);
                        if ($state['status'] !== null) {
                            $statement = $this->connection->prepare(
                                'UPDATE file SET correction_status=?, error_count=?, warning_count=?, correction_count=?,
                                 corrected_at=?, previous_error_detail=?, report_summary=?, update_at=update_at WHERE id=?'
                            );
                            $statement->bind_param('iiiisssi', $state['status'], $state['errors'], $state['warnings'],
                                $state['count'], $state['corrected_at'], $state['previous_error_detail'], $state['summary'], $lastId);
                            if (!$statement->execute()) throw new RuntimeException('Cannot backfill correction state.');
                            $statement->close();
                            $updated++;
                        }
                    }
                    $this->commitImportTransaction();
                } catch (Throwable $exception) {
                    $this->rollbackImportTransaction();
                    throw $exception;
                } finally {
                    $this->releaseImportLock($lock);
                }
            }
        } while (count($rows) === $batchSize);
        return $updated;
    }

    // Persist only the fields consumed by error reports, with the per-file summary once.
    private function compactReportErrors($validation, $patientInfo)
    {
        $errors = array();
        foreach (is_array($validation) ? $validation : array() as $item) {
            if (!is_array($item) || !is_array($item['errors'] ?? null)) continue;
            foreach ($item['errors'] as $error) {
                if (!is_array($error)) continue;
                $value = $error['value'] ?? null;
                $errors[] = array(
                    'xml' => (string) ($item['file_type'] ?? ''),
                    'field' => (string) ($error['field_name'] ?? $error['display_name'] ?? ''),
                    'value' => is_scalar($value) ? (string) $value : '',
                    'error' => (string) ($error['message'] ?? 'Lỗi validation'),
                    'rule_id' => isset($error['rule_id']) ? (int) $error['rule_id'] : null,
                    'rule_name' => (string) ($error['display_name'] ?? ''),
                    'severity' => (string) ($error['severity'] ?? 'error')
                );
            }
        }
        if (!$errors) return array();
        $summary = $this->fileSummaryFromValidation($validation, $patientInfo, true);
        return array('summary' => array_intersect_key($summary, array_flip(array(
            'ma_the_bhyt', 'ngay_vao', 'ngay_ra', 'total_amount'
        ))), 'errors' => $errors);
    }

    private function encodeReportErrors($validation, $patientInfo)
    {
        return json_encode($this->compactReportErrors($validation, $patientInfo),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function backfillReportErrors($batchSize = 200, &$busyCount = 0)
    {
        $lastId = 0;
        $updated = 0;
        $busyCount = 0;
        $batchSize = max(1, min(1000, (int) $batchSize));
        $query = $this->connection->prepare('SELECT id, ma_lk FROM file WHERE id > ? AND report_errors IS NULL ORDER BY id LIMIT ?');
        $query->bind_param('ii', $lastId, $batchSize);
        $read = $this->connection->prepare('SELECT validation_result, thongtin_bn FROM file WHERE id=? AND report_errors IS NULL FOR UPDATE');
        $read->bind_param('i', $lastId);
        $write = $this->connection->prepare('UPDATE file SET report_errors=?, report_errors_revision=report_errors_revision+1, update_at=update_at WHERE id=?');
        $write->bind_param('si', $compact, $lastId);
        try {
            do {
                $query->execute();
                $rows = $query->get_result()->fetch_all(MYSQLI_ASSOC);
                foreach ($rows as $row) {
                    $lastId = (int) $row['id'];
                    try {
                        $lock = $this->acquireImportLock($row['ma_lk']);
                    } catch (XmlImportBusyException $exception) {
                        $busyCount++;
                        continue;
                    }
                    try {
                        $this->connection->begin_transaction();
                        $read->execute();
                        $current = $read->get_result()->fetch_assoc();
                        if ($current) {
                            $validation = json_decode((string) $current['validation_result'], true);
                            $compact = $this->encodeReportErrors($validation, $current['thongtin_bn']);
                            $write->execute();
                            $updated += $write->affected_rows;
                        }
                        $this->connection->commit();
                    } catch (Throwable $exception) {
                        $this->connection->rollback();
                        throw $exception;
                    } finally {
                        $this->releaseImportLock($lock);
                    }
                }
            } while (count($rows) === $batchSize);
        } finally {
            $query->close();
            $read->close();
            $write->close();
        }
        return $updated;
    }

    public function getErrorReportRows($date, $to = null, $idKhoa = null)
    {
        return iterator_to_array($this->streamErrorReportRows($date, $to, $idKhoa), false);
    }

    public function getCachedReportChart($date, $to = null, $idKhoa = null)
    {
        $to = $to ?: date('Y-m-d', strtotime($date . ' +1 day'));
        $path = $this->fileListCachePath($date . '|' . $to,
            'report-chart|' . ($idKhoa === null ? 'all' : 'khoa|' . $idKhoa));
        $lock = @fopen($path . '.lock', 'c');
        $locked = $lock && flock($lock, LOCK_EX);
        try {
            $version = $locked ? $this->getFileDataVersion() : null;
            if ($version !== null && is_file($path) && time() - (int) @filemtime($path) < 60) {
                $cached = json_decode((string) @file_get_contents($path));
                if (is_object($cached) && ($cached->version ?? null) === $version
                    && is_object($cached->chart ?? null) && is_object($cached->statistics ?? null)) {
                    return array('success' => true, 'chart' => $cached->chart,
                        'statistics' => (array) $cached->statistics);
                }
            }
            $response = array('success' => true,
                'chart' => $this->getErrorReportChart($date, $to, $idKhoa),
                'statistics' => $this->getReportStatistics($date, $to, $idKhoa));
            if ($version !== null && $version === $this->getFileDataVersion()) {
                $encoded = json_encode(array('version' => $version) + $response);
                if ($encoded !== false) @file_put_contents($path, $encoded, LOCK_EX);
            }
            return $response;
        } finally {
            if ($lock) {
                if ($locked) flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    public function getErrorReportChart($date, $to = null, $idKhoa = null)
    {
        $rules = array();
        $seen = array();
        foreach ($this->streamErrorReportRows($date, $to, $idKhoa) as $row) {
            $key = $row['rule_id'] === null ? 'unknown' : (string) $row['rule_id'];
            if (!isset($rules[$key])) {
                $rules[$key] = array('count' => 0, 'name' => '', 'severity' => 'error', 'cost' => 0);
            }
            $rule = &$rules[$key];
            $rule['count']++;
            $rule['name'] = $row['error'] !== '' ? $row['error']
                : ($row['rule_name'] !== '' ? $row['rule_name'] : 'Lỗi validation');
            if (strtolower($row['severity']) === 'warning') $rule['severity'] = 'warning';
            $fileKey = $row['ma_lk'] !== '' ? $row['ma_lk'] : $row['ma_bn'];
            if ($fileKey !== '' && !isset($seen[$key][$fileKey])) {
                $seen[$key][$fileKey] = true;
                $rule['cost'] += is_numeric($row['total_amount']) ? (float) $row['total_amount'] : 0;
            }
            unset($rule);
        }
        return (object) $rules;
    }

    private function streamErrorReportRows($date, $to = null, $idKhoa = null)
    {
        $to = $to ?: date('Y-m-d', strtotime($date . ' +1 day'));

        $usable = "CASE WHEN JSON_VALID(f.report_errors) THEN (
            (JSON_TYPE(f.report_errors) = 'ARRAY' AND JSON_LENGTH(f.report_errors) = 0)
            OR (JSON_TYPE(JSON_EXTRACT(f.report_errors, '$.errors')) = 'ARRAY'
                AND JSON_CONTAINS_PATH(f.report_errors, 'all', '$.summary.ma_the_bhyt',
                    '$.summary.ngay_vao', '$.summary.ngay_ra', '$.summary.total_amount'))
        ) ELSE 0 END";
        $sql = "
            SELECT f.ma_lk, f.ma_bn, f.ngay_lap, f.processing_status,
                CASE WHEN $usable THEN f.report_errors ELSE NULL END,
                raw.validation_result, raw.thongtin_bn
            FROM `file` f
            LEFT JOIN `file` raw ON raw.id = f.id AND NOT COALESCE(($usable), 0)
            WHERE f.update_at >= ? AND f.update_at < ?
            AND (f.correction_status IS NULL OR f.error_count > 0 OR f.warning_count > 0)
        ";

        if ($idKhoa !== null) {
            $sql .= " AND f.id_khoa = ?";
        }

        $sql .= " ORDER BY f.update_at DESC, f.id DESC";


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
                $reportErrorsJson,
                $validationJson,
                $thongtinBn
            )) {
                throw new RuntimeException(
                    'Không thể liên kết dữ liệu báo cáo.'
                );
            }

            while ($statement->fetch()) {
                $compact = $reportErrorsJson === null
                    ? $this->compactReportErrors(json_decode((string) $validationJson, true), $thongtinBn)
                    : json_decode($reportErrorsJson, true);
                if (empty($compact['errors'])) continue;
                $summary = $compact['summary'];
                $rowTemplate = array(
                    'ma_lk' => (string) $maLk,
                    'ma_bn' => (string) ($maBn ?? ''),
                    'ma_the_bhyt' => $summary['ma_the_bhyt'],
                    'ngay_vao' => $summary['ngay_vao'],
                    'ngay_ra' => $summary['ngay_ra'],
                    'total_amount' => $summary['total_amount'],
                    'xml' => '', 'field' => '', 'value' => '', 'error' => '',
                    'rule_id' => null, 'rule_name' => '', 'severity' => 'error', 'notes' => '',
                    'date' => $this->formatDocumentDate($ngayLap),
                    'status' => $processingStatus === 'failed' ? 'CHƯA FIX' : 'ĐÃ FIX'
                );
                foreach ($compact['errors'] as $error) {
                    yield array_replace($rowTemplate, $error);
                }
            }

            if ($statement->errno) {
                throw new RuntimeException(
                    'Lỗi đọc báo cáo: ' . $statement->error
                );
            }

        } finally {
            $statement->close();
        }
    }

    private function reportFileFilter($date, $to, $idKhoa)
    {
        $to = $to ?: date('Y-m-d', strtotime($date . ' +1 day'));
        $where = 'f.update_at >= ? AND f.update_at < ?';
        $params = array($date, $to);
        if ($idKhoa !== null) {
            $where .= ' AND f.id_khoa = ?';
            $params[] = $idKhoa;
        }
        return array($where, $params);
    }

    private function reportFileRows($where, array $params, $chartOnly, $order, $limit = '')
    {
        $usable = $this->usableListSummary();
        $sql = 'SELECT f.id, f.ma_lk AS ma_lk, f.ma_bn AS ma_bn, f.ngay_lap AS ngay_lap,
                    raw.validation_result, raw.thongtin_bn,
                    f.id_khoa, kp.ten AS khoa_name, f.correction_status, f.error_count, f.warning_count,
                    f.correction_count, f.corrected_at, f.previous_error_detail,
                    CASE WHEN ' . $usable . ' THEN f.report_summary ELSE NULL END AS report_summary
                FROM `file` f
                LEFT JOIN `file` raw ON raw.id = f.id AND NOT ' . $usable . '
                LEFT JOIN `khoa_phong` kp ON kp.ma = f.id_khoa
                WHERE ' . $where . ' ORDER BY ' . $order . $limit;
        $statement = $this->listStatement($sql, $params);
        $result = $statement->get_result();
        if (!$result) throw new RuntimeException('Không thể tải dữ liệu tổng hợp file.');

        $rows = array();
        while ($file = $result->fetch_assoc()) {
            $state = $this->correctionSnapshot($file);
            $summary = json_decode($state['summary'], true);
            $correctionStatus = $state['status'] === null ? 'CHUA_XAC_DINH'
                : array(0 => 'KHONG_LOI', 1 => 'CHUA_SUA', 2 => 'SUA_CHUA_DAT', 3 => 'DA_SUA')[$state['status']];
            $row = array(
                'id' => (int) $file['id'],
                'ma_lk' => (string) $file['ma_lk'], 'ma_bn' => (string) ($file['ma_bn'] ?: ''),
                'id_khoa' => (string) ($file['id_khoa'] ?: ''),
                'khoa_name' => (string) ($file['khoa_name'] ?: ''),
                'ma_the_bhyt' => $summary['ma_the_bhyt'], 'ngay_vao' => $summary['ngay_vao'],
                'ngay_ra' => $summary['ngay_ra'], 'error_count' => $state['errors'],
                'warning_count' => $state['warnings'],
                'error_fields' => $summary['error_fields'],
                'previous_error_detail' => (string) $state['previous_error_detail'],
                'correction_count' => $state['count'], 'corrected_at' => $state['corrected_at'],
                'correction_status' => $correctionStatus,
                'total_amount' => $summary['total_amount'], 'date' => $this->formatDocumentDate($file['ngay_lap'])
            );
            if ($chartOnly) {
                $row = array_intersect_key($row, array_flip(array('id', 'ma_lk', 'ma_bn', 'ngay_vao', 'ngay_ra',
                    'error_count', 'warning_count', 'error_fields', 'previous_error_detail', 'correction_status', 'total_amount')));
            }
            $rows[] = $row;
        }

        $result->free();
        $statement->close();
        return $rows;
    }

    public function getAllFileReportRows($date, $to = null, $idKhoa = null, $chartOnly = false)
    {
        list($where, $params) = $this->reportFileFilter($date, $to, $idKhoa);
        return $this->reportFileRows($where, $params, $chartOnly, 'f.update_at DESC, f.id DESC');
    }

    public function getReportFileDetail($date, $to, $idKhoa, $id)
    {
        list($where, $params) = $this->reportFileFilter($date, $to, $idKhoa);
        $params[] = $id;
        $statement = $this->listStatement('SELECT f.id, f.ten, f.ma_lk, f.ma_bn, f.ho_ten, f.thongtin_bn, f.id_khoa, kp.ten AS khoa_name,
            f.validation_result, f.correction_status, f.error_count, f.warning_count, f.correction_count,
            f.corrected_at, f.previous_error_detail, f.report_summary FROM `file` f
            LEFT JOIN `khoa_phong` kp ON kp.ma = f.id_khoa WHERE ' . $where . ' AND f.id = ? LIMIT 1', $params);
        try {
            $file = $statement->get_result()->fetch_assoc();
        } finally {
            $statement->close();
        }
        if (!$file) return null;

        $validation = json_decode((string) $file['validation_result'], true);
        $stored = json_decode((string) $file['thongtin_bn'], true);
        if (!is_array($stored)) $stored = array();
        if (empty($stored['maThe'])) {
            $stored['maThe'] = $stored['MA_THE_BHYT'] ?? $stored['ma_the_bhyt'] ?? '';
        }
        $summary = $this->fileSummaryFromValidation($validation, $stored);
        $state = $this->correctionSnapshot($file);
        foreach (array('ngayVao' => 'ngay_vao', 'ngayRa' => 'ngay_ra') as $key => $target) {
            if ($summary[$target] === '' && isset($stored[$key]) && is_scalar($stored[$key])) {
                $summary[$target] = trim((string) $stored[$key]);
            }
        }
        foreach (array('ho_ten' => 'hoTen', 'ma_bn' => 'maBn') as $column => $key) {
            if (trim((string) $file[$column]) === '' && isset($stored[$key]) && is_scalar($stored[$key])) {
                $file[$column] = trim((string) $stored[$key]);
            }
        }
        foreach (is_array($validation) ? $validation : array() as $group) {
            if (!is_array($group) || strtoupper((string) ($group['file_type'] ?? '')) !== 'XML1') continue;
            foreach (array('valid_fields', 'errors') as $collection) {
                foreach (is_array($group[$collection] ?? null) ? $group[$collection] : array() as $field) {
                    if (!is_array($field) || !is_scalar($field['value'] ?? null)) continue;
                    $column = array('HO_TEN' => 'ho_ten', 'MA_BN' => 'ma_bn')[$field['field_name'] ?? ''] ?? null;
                    if ($column !== null && trim((string) $file[$column]) === '') $file[$column] = trim((string) $field['value']);
                }
            }
        }
        foreach (array('ma_the_bhyt', 'ngay_sinh', 'gioi_tinh', 'ma_so_bhxh', 'dia_chi', 'ngay_vao', 'ngay_ra') as $key) {
            $file[$key] = $summary[$key];
        }
        $file['correction_status'] = $state['status'];
        $file['error_count'] = $state['errors'];
        $file['warning_count'] = $state['warnings'];
        $file['correction_count'] = $state['count'];
        $file['corrected_at'] = $state['corrected_at'];
        $file['previous_error_detail'] = $state['previous_error_detail'];
        unset($file['validation_result'], $file['thongtin_bn'], $file['report_summary']);
        $file['errors'] = array();
        foreach (is_array($validation) ? $validation : array() as $group) {
            if (!is_array($group) || !is_array($group['errors'] ?? null)) continue;
            foreach ($group['errors'] as $error) {
                if (!is_array($error)) continue;
                $file['errors'][] = array(
                    'xml' => $group['file_type'] ?? '',
                    'field' => $error['display_name'] ?? $error['field_name'] ?? '',
                    'value' => $error['value'] ?? '',
                    'message' => $error['message'] ?? '',
                    'severity' => $error['severity'] ?? 'error',
                    'guidance' => $error['huongxuly'] ?? ''
                );
            }
        }
        $file['validation_available'] = is_array($validation);
        return $file;
    }

    public function getReportStatistics($date, $to = null, $idKhoa = null)
    {
        list($where, $params) = $this->reportFileFilter($date, $to, $idKhoa);
        $statistics = array_fill_keys(array('KHONG_LOI', 'CHUA_SUA', 'SUA_CHUA_DAT', 'DA_SUA', 'CHUA_XAC_DINH'), 0);
        $statuses = array('KHONG_LOI', 'CHUA_SUA', 'SUA_CHUA_DAT', 'DA_SUA');
        $statement = $this->listStatement('SELECT f.correction_status, COUNT(*) AS total FROM `file` f WHERE '
            . $where . ' GROUP BY f.correction_status', $params);
        $legacy = false;
        foreach ($statement->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            if ($row['correction_status'] === null) {
                $legacy = true;
            } else {
                $statistics[$statuses[(int) $row['correction_status']] ?? 'CHUA_XAC_DINH'] += (int) $row['total'];
            }
        }
        $statement->close();
        if ($legacy) {
            foreach ($this->reportFileRows($where . ' AND f.correction_status IS NULL', $params, true, 'f.id DESC') as $row) {
                $statistics[$row['correction_status']]++;
            }
        }
        $statistics['total'] = array_sum($statistics);
        return $statistics;
    }

    private function reportPageColumns()
    {
        $summary = array();
        foreach (array('ngay_vao', 'ngay_ra', 'error_fields', 'total_amount') as $field) {
            $summary[$field] = "JSON_UNQUOTE(JSON_EXTRACT(f.report_summary, '$.$field'))";
        }
        return array(
            1 => 'f.ma_lk', 2 => 'f.ma_bn',
            3 => $summary['ngay_vao'], 4 => $summary['ngay_ra'],
            5 => "COALESCE(NULLIF(" . $summary['error_fields'] . ", ''), NULLIF(f.previous_error_detail, ''), '-')",
            6 => "CASE f.correction_status WHEN 0 THEN 'Không lỗi' WHEN 1 THEN 'Chưa sửa' WHEN 2 THEN 'Sửa chưa đạt' WHEN 3 THEN 'Đã sửa' ELSE 'Không xác định' END",
            7 => $summary['total_amount']
        );
    }

    public function getReportFilesPage($date, $to, $idKhoa, array $page)
    {
        $draw = max(0, is_scalar($page['draw'] ?? null) ? (int) $page['draw'] : 0);
        $start = max(0, is_scalar($page['start'] ?? null) ? (int) $page['start'] : 0);
        $length = max(1, min(200, is_scalar($page['length'] ?? null) ? (int) $page['length'] : 100));
        $search = $page['search']['value'] ?? '';
        $search = is_scalar($search) ? trim((string) $search) : '';
        $columns = $this->reportPageColumns();
        $order = array();
        foreach (is_array($page['order'] ?? null) ? $page['order'] : array() as $item) {
            if (!is_array($item) || !is_scalar($item['column'] ?? null)) continue;
            $column = (int) $item['column'];
            if (isset($columns[$column])) $order[$column] = ($item['dir'] ?? '') === 'desc' ? 'DESC' : 'ASC';
        }
        list($where, $params) = $this->reportFileFilter($date, $to, $idKhoa);
        $statement = $this->listStatement('SELECT COUNT(*) AS total, COALESCE(SUM(NOT '
            . $this->usableListSummary() . '), 0) AS legacy FROM `file` f WHERE ' . $where, $params);
        $counts = $statement->get_result()->fetch_assoc();
        $statement->close();
        $total = (int) $counts['total'];
        if ((int) $counts['legacy'] > 0) {
            // Legacy XML may contain display values unavailable in SQL. Preserve correct global ordering and search.
            $rows = $this->getAllFileReportRows($date, $to, $idKhoa, true);
            $labels = array('KHONG_LOI' => 'Không lỗi', 'CHUA_SUA' => 'Chưa sửa', 'SUA_CHUA_DAT' => 'Sửa chưa đạt', 'DA_SUA' => 'Đã sửa', 'CHUA_XAC_DINH' => 'Không xác định');
            $values = function ($row) use ($labels) {
                return array(1 => $row['ma_lk'], 2 => $row['ma_bn'], 3 => $row['ngay_vao'], 4 => $row['ngay_ra'],
                    5 => $row['error_fields'] ?: ($row['previous_error_detail'] ?: '-'),
                    6 => $labels[$row['correction_status']], 7 => $row['total_amount']);
            };
            if ($search !== '') {
                $rows = array_values(array_filter($rows, function ($row) use ($values, $search) {
                    $cells = $values($row);
                    foreach (array(3, 4) as $column) {
                        $digits = preg_replace('/\D/', '', (string) $cells[$column]);
                        if (strlen($digits) >= 8) $cells[$column] .= ' ' . substr($digits, 6, 2) . '/' . substr($digits, 4, 2) . '/' . substr($digits, 0, 4);
                    }
                    return mb_stripos(implode(' ', $cells), $search, 0, 'UTF-8') !== false;
                }));
            }
            usort($rows, function ($a, $b) use ($order, $values) {
                $left = $values($a);
                $right = $values($b);
                foreach ($order as $column => $direction) {
                    $comparison = $column === 7 ? (float) $left[$column] <=> (float) $right[$column]
                        : strnatcasecmp((string) $left[$column], (string) $right[$column]);
                    if ($comparison) return $direction === 'DESC' ? -$comparison : $comparison;
                }
                $level = function ($row) { return $row['error_count'] > 0 ? 2 : ($row['warning_count'] > 0 ? 1 : 0); };
                return $level($b) <=> $level($a);
            });
            $filtered = count($rows);
            $rows = array_slice($rows, $start, $length);
        } else {
            $filtered = $total;
            if ($search !== '') {
                $term = '%' . str_replace(array('!', '%', '_'), array('!!', '!%', '!_'), $search) . '%';
                $expressions = array_values($columns);
                foreach (array(3, 4) as $column) {
                    $digits = "REGEXP_REPLACE(" . $columns[$column] . ", '[^0-9]', '')";
                    $expressions[] = "CONCAT(SUBSTRING($digits,6+1,2),'/',SUBSTRING($digits,5,2),'/',LEFT($digits,4))";
                }
                $where .= ' AND (' . implode(' OR ', array_map(function ($expression) {
                    return "($expression) COLLATE utf8mb4_unicode_ci LIKE ? ESCAPE '!'";
                }, $expressions)) . ')';
                $params = array_merge($params, array_fill(0, count($expressions), $term));
                $statement = $this->listStatement('SELECT COUNT(*) AS total FROM `file` f WHERE ' . $where, $params);
                $filtered = (int) $statement->get_result()->fetch_assoc()['total'];
                $statement->close();
            }
            $sort = array();
            foreach ($order as $column => $direction) {
                $expression = $column === 7 ? 'CAST(' . $columns[$column] . ' AS DECIMAL(24,4))' : $columns[$column];
                $sort[] = $expression . ' ' . $direction;
            }
            $sort[] = 'CASE WHEN f.error_count > 0 THEN 2 WHEN f.warning_count > 0 THEN 1 ELSE 0 END DESC';
            $sort[] = 'f.update_at DESC, f.id DESC';
            $rows = $this->reportFileRows($where, $params, true, implode(', ', $sort), ' LIMIT ' . $length . ' OFFSET ' . $start);
        }
        return array('success' => true, 'draw' => $draw, 'recordsTotal' => $total, 'recordsFiltered' => $filtered, 'data' => $rows);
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
        try {
            return $statement->execute() && $statement->bind_result($released)
                && $statement->fetch() && (int) $released === 1;
        } finally {
            $statement->close();
        }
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
        if (trim((string) $username) === '') {
            $this->assertFileMutable($existing);
            return; // File từ thư mục watcher nội bộ.
        }
        try {
            $khoa = $this->getCurrentUserKhoa($username);
        } catch (RuntimeException $exception) {
            throw new XmlImportRejectedException($exception->getMessage(), 0, $exception);
        }
        if ($khoa !== null && (strcasecmp($khoa, (string) $newKhoa) !== 0
            || ($existing && strcasecmp($khoa, (string) $existing['id_khoa']) !== 0))) {
            throw new XmlImportRejectedException('Tài khoản không có quyền import hoặc thay thế hồ sơ của khoa này.');
        }
        $this->assertFileMutable($existing);
    }

    public function assertFileMutable($file)
    {
        if ($file && !empty($file['da_day_cong'])) {
            throw new XmlImportRejectedException('Hồ sơ đã đẩy cổng, không thể thay đổi.');
        }
    }

    public function getByMaLk($maLk, $forUpdate = false)
    {
        $statement = $this->connection->prepare(
            'SELECT id, ten, ma_lk AS ma_lk, kichthuoc, file_path, processing_status, validation_result, id_khoa, da_day_cong,
                    thongtin_bn, correction_status, error_count, warning_count, correction_count, corrected_at, previous_error_detail, report_summary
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

        $state = $this->nextCorrectionState($validationResult, $thongTinBn);
        $reportErrors = $this->encodeReportErrors($validationResult, $thongTinBn);
        $statement = $this->connection->prepare(
            'INSERT INTO `file`
             (ten, ma_lk, ma_bn, ho_ten, thongtin_bn, ngay_lap, kichthuoc, file_path, processing_status, validation_result, id_khoa,
              correction_status, error_count, warning_count, correction_count, corrected_at, previous_error_detail, report_summary, report_errors)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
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
        $statement->bind_param('sssssssssssiiiissss', $name, $maLk, $maBn, $hoTen, $jsonThongTinBn, $ngayLap, $size, $filePath, $status, $jsonValidation, $idKhoaValue,
            $state['status'], $state['errors'], $state['warnings'], $state['count'], $state['corrected_at'], $state['previous_error_detail'], $state['summary'], $reportErrors);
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

        $existing = $this->getById($id);
        $this->assertFileMutable($existing);
        $old = $this->correctionSnapshot($existing);
        $state = $this->nextCorrectionState($validationResult, $thongTinBn, $old, true);
        $reportErrors = $this->encodeReportErrors($validationResult, $thongTinBn);
        $queuedFileName = basename($filePath);
        $statement = $this->connection->prepare(
            'UPDATE `file`
             SET ten = ?, ma_bn = ?, ho_ten = ?, thongtin_bn = ?, ngay_lap = ?, kichthuoc = ?, file_path = ?, processing_status = ?, validation_result = ?, id_khoa = ?,
                 correction_status=?, error_count=?, warning_count=?, correction_count=?, corrected_at=?, previous_error_detail=?, report_summary=?, report_errors=?, report_errors_revision=report_errors_revision+1
             WHERE id = ? AND COALESCE(da_day_cong, 0) = 0'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị dữ liệu import lại.');
        }
        $size = (string) $size;
        $idKhoaValue = $idKhoa === null ? null : (string) $idKhoa;
        $statement->bind_param('ssssssssssiiiissssi', $name, $maBn, $hoTen, $jsonThongTinBn, $ngayLap, $size, $filePath, $status, $jsonValidation, $idKhoaValue,
            $state['status'], $state['errors'], $state['warnings'], $state['count'], $state['corrected_at'], $state['previous_error_detail'], $state['summary'], $reportErrors, $id);
        if (!$statement->execute()) {
            $statement->close();
            throw new RuntimeException('Không thể cập nhật file đã tồn tại.');
        }
        $updated = $statement->affected_rows;
        $statement->close();
        if ($updated !== 1) {
            $this->assertFileMutable($this->getById($id));
            throw new RuntimeException('Hồ sơ không còn khả dụng để import lại.');
        }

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
        $khoaName = null,
        array $change = null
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
            'INSERT INTO `file_audit_logs` (file_id, ma_lk, file_name, action, username, khoa_name, file_path_old, file_path_new, error_detail,
              old_status, new_status, old_error_count, new_error_count, old_warning_count, new_warning_count, duration_ms)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$query) throw new RuntimeException('Không thể chuẩn bị nhật ký truy vết.');
        $id = $fileId === null ? null : (int) $fileId;
        $oldStatus = $change['old']['status'] ?? null;
        $newStatus = $change['new']['status'] ?? null;
        $oldErrors = $change['old']['errors'] ?? null;
        $newErrors = $change['new']['errors'] ?? null;
        $oldWarnings = $change['old']['warnings'] ?? null;
        $newWarnings = $change['new']['warnings'] ?? null;
        $duration = $change['duration_ms'] ?? null;
        $query->bind_param('issssssssiiiiiii', $id, $maLk, $fileName, $action, $username, $khoaName, $oldPath, $newPath, $errorDetail,
            $oldStatus, $newStatus, $oldErrors, $newErrors, $oldWarnings, $newWarnings, $duration);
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

    public function getAuditLogs($fileId, $idKhoa = null)
    {
        $where = 'f.id = ?';
        $params = array($fileId);
        if ($idKhoa !== null) {
            $where .= ' AND f.id_khoa = ?';
            $params[] = $idKhoa;
        }
        return $this->auditLogRows($where, $params) ?? array();
    }

    public function getReportFileAuditLogs($date, $to, $idKhoa, $fileId, array $pagination = null)
    {
        list($where, $params) = $this->reportFileFilter($date, $to, $idKhoa);
        $params[] = $fileId;
        $where .= ' AND f.id = ?';
        if ($pagination === null) return $this->auditLogRows($where, $params);

        $page = max(1, is_scalar($pagination['page'] ?? null) ? (int) $pagination['page'] : 1);
        $pageSize = max(1, min(100, is_scalar($pagination['page_size'] ?? null) && $pagination['page_size'] !== '' ? (int) $pagination['page_size'] : 20));
        $statement = $this->listStatement('SELECT COUNT(a.id) AS total FROM file f
            LEFT JOIN file_audit_logs a ON f.id = a.file_id WHERE ' . $where . ' GROUP BY f.id', $params);
        try {
            $count = $statement->get_result()->fetch_assoc();
        } finally {
            $statement->close();
        }
        if (!$count) return null;
        $total = (int) $count['total'];
        $page = min($page, max(1, (int) ceil($total / $pageSize)));
        $offset = ($page - 1) * $pageSize;
        $rows = $this->auditLogRows($where, $params, ' LIMIT ' . $pageSize . ' OFFSET ' . $offset);
        return array('rows' => $rows ?? array(), 'total' => $total, 'page' => $page, 'page_size' => $pageSize);
    }

    private function auditLogRows($where, array $params, $limit = '')
    {
        $sql = 'SELECT a.id AS audit_id, a.created_at, a.action, a.username, a.khoa_name, a.file_name, a.error_detail,
            a.old_status, a.new_status, a.old_error_count, a.new_error_count, a.old_warning_count, a.new_warning_count, a.duration_ms
            FROM file f LEFT JOIN file_audit_logs a ON f.id = a.file_id WHERE ' . $where
            . ' ORDER BY a.created_at DESC, a.id DESC' . $limit;
        $query = $this->listStatement($sql, $params);
        try {
            $result = $query->get_result();
            $rows = null;
            while ($row = $result->fetch_assoc()) {
                if ($rows === null) $rows = array();
                if ($row['audit_id'] === null) continue;
                unset($row['audit_id']);
                $rows[] = $row;
            }
            return $rows;
        } finally {
            $query->close();
        }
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

    public function getPortalConnection(): mysqli
    {
        return $this->connection;
    }

    public function getPortalFilesByIds(array $ids, $allowWarnings = false, $idKhoa = null, array &$rejected = array(), $forUpdate = false)
    {
        $rejected = array();
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));
        if (!$ids) {
            return array();
        }
        $idList = implode(',', $ids);
        $q = $this->connection->prepare("SELECT f.id, f.ten, f.ma_lk, f.file_path, f.validation_result, f.id_khoa, f.processing_status
            FROM file f
            WHERE f.id IN ($idList) AND f.da_day_cong=0
              AND NOT EXISTS (SELECT 1 FROM cong_hoso c WHERE c.malk = f.ma_lk)"
            . ($idKhoa === null ? "" : " AND f.id_khoa = ?") . ($forUpdate ? " FOR UPDATE" : ""));
        if (!$q) throw new RuntimeException('Không thể đọc hồ sơ đẩy cổng.');
        if ($idKhoa !== null) $q->bind_param("s", $idKhoa);
        $q->execute();
        $result = $q->get_result();
        $rows = array();
        $found = 0;
        while ($row = $result->fetch_assoc()) {
            $found++;
            if ($row['processing_status'] !== 'processed') {
                $reason = 'Hồ sơ chưa kiểm tra thành công';
                $rejected[$reason] = ($rejected[$reason] ?? 0) + 1;
                continue;
            }
            $validation = json_decode((string) $row['validation_result']);
            $valid = is_array($validation) && count($validation) > 0;
            $hasErrors = false;
            $hasWarnings = false;
            foreach ($valid ? $validation : array() as $item) {
                if (!is_object($item) || !isset($item->error_count, $item->warning_count)
                    || !is_int($item->error_count) || !is_int($item->warning_count)
                    || $item->error_count < 0 || $item->warning_count < 0) {
                    $valid = false;
                    break;
                }
                $hasErrors = $hasErrors || $item->error_count > 0;
                $hasWarnings = $hasWarnings || $item->warning_count > 0;
            }
            if (!$valid) {
                $reason = 'Kết quả kiểm tra không hợp lệ';
            } elseif ($hasErrors) {
                $reason = 'Hồ sơ còn lỗi';
            } elseif ($hasWarnings && !$allowWarnings) {
                $reason = 'Hồ sơ có cảnh báo cần xác nhận';
            } else {
                unset($row['validation_result']);
                $rows[] = $row;
                continue;
            }
            $rejected[$reason] = ($rejected[$reason] ?? 0) + 1;
        }
        $q->close();
        if ($found < count($ids)) {
            $rejected['Hồ sơ không khả dụng hoặc đã đẩy cổng'] = count($ids) - $found;
        }
        return $rows;
    }

    public function getCongHosoData($date = null, $maLk = null, $limit = 1000, $idKhoa = null)
    {
        $limit = max(1, min(5000, (int) $limit));
        $where = array();
        $params = array();
        $types = '';
        if ($idKhoa !== null) {
            $where[] = 'id_khoa = ?';
            $params[] = $idKhoa;
            $types .= 's';
        }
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

    public function getPortalHistoryKhoaOptions()
    {
        $result = $this->connection->query('SELECT ma AS id, ten FROM khoa_phong ORDER BY ten, ma');
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();
        return $rows;
    }

    public function getPortalHistoryPage($date, $period, $search, $idKhoa, $page, $pageSize, $beforeId = null)
    {
        list($from, $to) = self::khoaPeriodBounds($date, $period);
        $pageSize = in_array((int) $pageSize, array(50, 100, 250), true) ? (int) $pageSize : 50;
        $where = array('c.ngay_day >= ? AND c.ngay_day < ?');
        $params = array($from, $to);
        if ($idKhoa !== null) {
            $where[] = 'c.id_khoa = ?';
            $params[] = $idKhoa;
        }
        if ($search !== '') {
            $pattern = '%' . strtr($search, array('!' => '!!', '%' => '!%', '_' => '!_')) . '%';
            $where[] = "(c.cccd LIKE ? ESCAPE '!' OR c.malk LIKE ? ESCAPE '!' OR c.nguoi_day LIKE ? ESCAPE '!')";
            array_push($params, $pattern, $pattern, $pattern);
        }
        $condition = ' WHERE ' . implode(' AND ', $where);
        $statement = $this->connection->prepare('SELECT COUNT(*) AS total FROM cong_hoso c' . $condition);
        try {
            $statement->bind_param(str_repeat('s', count($params)), ...$params);
            if (!$statement->execute()) throw new RuntimeException('Portal history count failed');
            $total = (int) $statement->get_result()->fetch_assoc()['total'];
        } finally {
            $statement->close();
        }
        $pages = max(1, (int) ceil($total / $pageSize));
        $page = max(1, min($pages, (int) $page));
        $offset = ($page - 1) * $pageSize;
        if ($beforeId !== null) {
            $condition .= ' AND c.id < ?';
            $params[] = $beforeId;
            $offset = 0;
        }
        $statement = $this->connection->prepare(
            'SELECT c.id, CAST(c.id AS CHAR) AS cursor_id, c.cccd, c.cccd AS ma_bn, c.malk, c.ten_file, c.nguoi_day, c.id_khoa, c.ngay_day,
                    (SELECT kp.ten FROM khoa_phong kp WHERE kp.ma = c.id_khoa LIMIT 1) AS khoa_name
             FROM cong_hoso c' . $condition . ' ORDER BY c.id DESC LIMIT ' . $pageSize . ' OFFSET ' . $offset
        );
        try {
            $statement->bind_param(str_repeat('s', count($params)), ...$params);
            if (!$statement->execute()) throw new RuntimeException('Portal history query failed');
            $result = $statement->get_result();
            $rows = $result->fetch_all(MYSQLI_ASSOC);
            $result->free();
        } finally {
            $statement->close();
        }
        return array('data' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'page_size' => $pageSize);
    }

    public function markPortalPushed($id)
    {
        $q = $this->connection->prepare("UPDATE file SET da_day_cong=1 WHERE id=? AND da_day_cong=0 AND processing_status='processed'");
        if (!$q) {
            throw new RuntimeException('Không thể cập nhật trạng thái đẩy cổng.');
        }
        $q->bind_param('i', $id);
        try {
            if (!$q->execute() || $q->affected_rows !== 1) {
                throw new RuntimeException('Hồ sơ đã thay đổi hoặc đã đẩy cổng.');
            }
        } finally {
            $q->close();
        }
        return true;
    }

    public function getById($id, $contentOnly = false, $idKhoa = null)
    {
        $fields = $contentOnly ? 'id, ten, file_path, thongtin_bn, validation_result' :
            'id, ten, ma_lk AS ma_lk, kichthuoc, file_path, processing_status,
                    thongtin_bn, validation_result, id_khoa, da_day_cong, update_at, create_at,
                    correction_status, error_count, warning_count, correction_count, corrected_at, previous_error_detail, report_summary';
        $statement = $this->connection->prepare(
            'SELECT ' . $fields . ' FROM `file` WHERE id = ?' . ($idKhoa === null ? '' : ' AND id_khoa = ?') . ' LIMIT 1'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể đọc dữ liệu file.');
        }

        if ($idKhoa === null) $statement->bind_param('i', $id);
        else $statement->bind_param('is', $id, $idKhoa);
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

        $file = $this->getById($id);
        $this->assertFileMutable($file);
        $state = $this->nextCorrectionState($validationResult, $file['thongtin_bn'], $this->correctionSnapshot($file));
        $reportErrors = $this->encodeReportErrors($validationResult, $file['thongtin_bn']);
        $statement = $this->connection->prepare(
            'UPDATE `file`
             SET validation_result = ?, correction_status=?, error_count=?, warning_count=?, correction_count=?,
                 corrected_at=?, previous_error_detail=?, report_summary=?, report_errors=?, report_errors_revision=report_errors_revision+1, update_at = update_at
             WHERE id = ? AND COALESCE(da_day_cong, 0) = 0'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị kết quả kiểm tra.');
        }

        $statement->bind_param('siiiissssi', $jsonValidation, $state['status'], $state['errors'], $state['warnings'], $state['count'],
            $state['corrected_at'], $state['previous_error_detail'], $state['summary'], $reportErrors, $id);
        if (!$statement->execute()) {
            $statement->close();
            throw new RuntimeException('Không thể cập nhật kết quả kiểm tra.');
        }
        $updated = $statement->affected_rows === 1;
        $statement->close();
        if (!$updated) {
            $this->assertFileMutable($this->getById($id));
            throw new RuntimeException('Hồ sơ không còn khả dụng để quét lại.');
        }
        $this->clearFileListCache();

        return $updated;
    }

    public function updateStorageLocation($id, $filePath, $status)
    {
        $this->assertFileMutable($this->getById($id));
        $statement = $this->connection->prepare(
            'UPDATE `file`
             SET file_path = ?, processing_status = ?, revalidation_claimed_at = NULL,
                 update_at = update_at
             WHERE id = ? AND COALESCE(da_day_cong, 0) = 0'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị đường dẫn lưu file.');
        }
        $statement->bind_param('ssi', $filePath, $status, $id);
        if (!$statement->execute()) {
            $statement->close();
            throw new RuntimeException('Không thể cập nhật đường dẫn lưu file.');
        }
        $updated = $statement->affected_rows;
        $statement->close();
        if ($updated === 0) {
            $current = $this->getById($id);
            $this->assertFileMutable($current);
            if (!$current || $current['file_path'] !== $filePath || $current['processing_status'] !== $status) {
                throw new RuntimeException('Hồ sơ không còn khả dụng để cập nhật đường dẫn.');
            }
        }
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
               AND COALESCE(da_day_cong, 0) = 0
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
                 revalidation_attempts = 0,
                 update_at = update_at
             WHERE update_at >= ? AND update_at < ?
               AND COALESCE(da_day_cong, 0) = 0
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
                 WHERE processing_status = 'revalidating' AND COALESCE(da_day_cong, 0) = 0
                   AND (
                       revalidation_claimed_at IS NULL
                       OR revalidation_claimed_at < DATE_SUB(NOW(), INTERVAL " . $leaseSeconds . " SECOND)
                   )"
            )) {
                throw new RuntimeException('Không thể phục hồi hàng đợi quét lại bị gián đoạn.');
            }
            $recovered = $this->connection->affected_rows > 0;

            $sql = "SELECT id, ten, ma_lk AS ma_lk, file_path, processing_status, validation_result, id_khoa, revalidation_attempts
                    FROM `file`
                    WHERE processing_status = 'pending_revalidation' AND COALESCE(da_day_cong, 0) = 0";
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
                $row['revalidation_attempts'] = (int) $row['revalidation_attempts'] + 1;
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
                         revalidation_attempts = revalidation_attempts + 1,
                         update_at = update_at
                     WHERE id IN (" . $idList . ") AND COALESCE(da_day_cong, 0) = 0"
                )) {
                    throw new RuntimeException('Không thể cập nhật hàng đợi quét lại.');
                }
            }
            $this->connection->commit();
            if ($recovered || !empty($ids)) $this->clearFileListCache();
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

    public function getRevalidationAttempts($id)
    {
        $result = $this->connection->query("SELECT revalidation_attempts FROM `file` WHERE id = " . (int) $id);
        if (!$result) throw new RuntimeException('Không thể kiểm tra số lần quét lại.');
        $row = $result->fetch_assoc();
        $result->free();
        return $row ? (int) $row['revalidation_attempts'] : null;
    }

    public function countPendingRevalidation()
    {
        $result = $this->connection->query(
            "SELECT COUNT(*) AS total FROM `file` WHERE processing_status = 'pending_revalidation' AND COALESCE(da_day_cong, 0) = 0"
        );
        if (!$result) {
            throw new RuntimeException('Không thể đếm hàng đợi quét lại.');
        }
        $row = $result->fetch_assoc();
        $result->free();
        return (int) $row['total'];
    }

    public function getRevalidationProgress($date = null, $includeWarningCount = true, $idKhoa = null, $period = 'day')
    {
        if ($date !== null) list($from, $to) = self::khoaPeriodBounds($date, $period);
        $sql = "SELECT
                    SUM(processing_status = 'pending_revalidation' AND COALESCE(da_day_cong, 0) = 0) AS pending,
                    SUM(processing_status = 'revalidating' AND COALESCE(da_day_cong, 0) = 0) AS revalidating,
                    SUM(processing_status = 'processed') AS success,
                    SUM(processing_status = 'failed') AS failed,
                    COUNT(*) AS total
                FROM `file`";
        $conditions = array();
        $params = array();
        if ($date !== null) {
            $conditions[] = 'update_at >= ? AND update_at < ?';
            $params = array($from, $to);
        }
        if ($idKhoa !== null) {
            $conditions[] = 'id_khoa = ?';
            $params[] = $idKhoa;
        }
        $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $sql .= $where;
        $statement = $this->connection->prepare($sql);
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị đọc tiến độ quét lại.');
        }
        if ($params) $statement->bind_param(str_repeat('s', count($params)), ...$params);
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
            $warningSql .= $where;
            $warningStatement = $this->connection->prepare($warningSql);
            if ($warningStatement) {
                if ($params) $warningStatement->bind_param(str_repeat('s', count($params)), ...$params);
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
             WHERE processing_status = 'pending_revalidation' AND COALESCE(da_day_cong, 0) = 0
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

        if ($deleted) $this->clearFileListCache();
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
            $username = trim((string) ($username ?? ($_SESSION['sUserName'] ?? '')));
            $khoa = $this->getCurrentUserKhoa($username);
            $params = $khoa === null ? array() : array($khoa);
            $statement = $this->listStatement(
                'SELECT f.id, f.ten, f.ma_lk AS ma_lk, f.file_path, kp.ten AS khoa_name
                 FROM `file` f
                 LEFT JOIN `khoa_phong` kp ON kp.ma = f.id_khoa
                 WHERE f.id IN (' . $idList . ') AND f.da_day_cong = 0'
                 . ($khoa === null ? '' : ' AND f.id_khoa = ?') . ' FOR UPDATE',
                $params
            );
            $files = array();
            try {
                $result = $statement->get_result();
                if ($result === false) throw new RuntimeException('Không thể đọc các file cần xóa.');
                while ($row = $result->fetch_assoc()) $files[] = $row;
                $result->free();
            } finally {
                $statement->close();
            }
            if (count($files) !== count($ids)) {
                throw new RuntimeException('Danh sách hồ sơ cần xóa đã thay đổi hoặc có hồ sơ không được phép xóa.');
            }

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

            $statement = $this->listStatement(
                'DELETE FROM `file` WHERE id IN (' . $idList . ') AND da_day_cong = 0'
                . ($khoa === null ? '' : ' AND id_khoa = ?'),
                $params
            );
            try {
                if ($statement->affected_rows !== count($files)) {
                    throw new RuntimeException('Số lượng file đã xóa không khớp.');
                }
            } finally {
                $statement->close();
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
