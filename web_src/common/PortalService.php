<?php

require_once __DIR__ . '/XmlFileDecoder.php';
require_once __DIR__ . '/FileStorageService.php';

class PortalDataException extends RuntimeException
{
}

/**
 * Nghiệp vụ đẩy hồ sơ sang vùng dữ liệu cổng.
 */
class PortalService
{
    private $filePeer;
    private $storage;
    private $portalRoot;

    public function __construct(FilePeer $filePeer, FileStorageService $storage = null, $portalRoot = null)
    {
        $this->filePeer = $filePeer;
        $this->storage = $storage !== null ? $storage : new FileStorageService();
        $this->portalRoot = trim((string) $portalRoot);
    }

    public function push(array $ids, $confirmedWarning, $username, $idKhoa)
    {
        $connect = $this->filePeer->getPortalConnection();
        $done = 0;
        $failed = 0;
        $failedIds = array();
        $details = array();
        $uncertain = 0;
        $unprocessed = 0;
        $stop = false;
        $logFailures = 0;
        $rejected = array();
        $files = $this->filePeer->getPortalFilesByIds($ids, $confirmedWarning, $idKhoa, $rejected);
        $skipped = array_sum($rejected);
        foreach ($files as $candidate) {
            if ($stop) {
                $unprocessed++;
                continue;
            }
            $lock = null;
            $transaction = false;
            $commitAttempted = false;
            $archive = null;
            $status = 'failed';
            $reason = 'Không thể nhận khóa hoặc mở giao dịch.';
            try {
                $lock = $this->filePeer->acquireImportLock($candidate['ma_lk']);
                $this->filePeer->beginImportTransaction();
                $transaction = true;
                $reason = 'Không thể kiểm tra lại điều kiện đẩy cổng.';
                $currentRejected = array();
                $current = $this->filePeer->getPortalFilesByIds(array($candidate['id']), $confirmedWarning, $idKhoa, $currentRejected, true);
                if (!$current || $current[0]['ma_lk'] !== $candidate['ma_lk']) {
                    $reason = 'Hồ sơ đã thay đổi hoặc không còn đủ điều kiện đẩy cổng';
                    $status = 'skipped';
                } else {
                    $file = $current[0];
                    $reason = 'Không thể đọc file XML.';
                    $path = $this->storage->resolveStoredFilePath($file['file_path']);
                    $content = @file_get_contents($path);
                    if ($content === false) {
                        throw new RuntimeException($reason);
                    }
                    $contentHash = hash('sha256', $content);
                    $reason = 'Nội dung XML không hợp lệ.';
                    $decoded = XmlFileDecoder::decodeDanhSachHoSo($content);
                    XmlFileDecoder::assertMaLkMatches($decoded, $file['ma_lk']);
                    $decodedContent = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if ($decodedContent === false) {
                        throw new RuntimeException($reason);
                    }

                    $values = XmlFileDecoder::extractValuesFromFileType(
                        $decoded,
                        'XML1',
                        array('CCCD', 'MA_BN', 'HO_TEN', 'NGAY_SINH', 'MA_THE_BHYT')
                    );
                    $cccd = trim((string) (isset($values['MA_BN']) ? $values['MA_BN'] : ''));
                    if ($cccd === '') {
                        $reason = 'XML1 thiếu mã bệnh nhân (MA_BN).';
                        throw new RuntimeException($reason);
                    }

                    $reason = 'Không thể lưu dữ liệu bệnh nhân.';
                    $this->savePatient($connect, $cccd, $values);
                    $reason = 'Không thể lưu hồ sơ cổng.';
                    $inserted = $this->savePortalRecord(
                        $connect,
                        $cccd,
                        $file,
                        $decodedContent,
                        $username,
                        $file['id_khoa']
                    );

                    if ($inserted > 0) {
                        $reason = 'Không thể sao chép file lưu cổng.';
                        $archive = $this->storage->copyToPortal($path, $file['id'], null, $this->portalRoot, $content);
                        $reason = 'Không thể cập nhật trạng thái hoặc nhật ký hồ sơ.';
                        $this->filePeer->markPortalPushed($file['id']);
                        $department = $this->filePeer->getKhoaByCode($file['id_khoa']);
                        $this->filePeer->saveAuditLog(
                            $file['id'], $file['ma_lk'], $file['ten'], 'PUSH_PORTAL',
                            $file['file_path'], $archive['relative_path'],
                            $confirmedWarning ? 'Người dùng đã đồng ý đẩy hồ sơ có cảnh báo' : null,
                            $username, $department['ten'] ?? null
                        );
                        if (!$this->storage->matchesContentHash($path, $contentHash)
                            || !$this->storage->matchesContentHash($archive['absolute_path'], $contentHash)) {
                            throw new PortalDataException('Nội dung XML đã thay đổi trong lúc đẩy cổng. Vui lòng kiểm tra lại hồ sơ.');
                        }
                        $commitAttempted = true;
                        $this->filePeer->commitImportTransaction();
                        $transaction = false;
                        $status = 'done';
                        // The legacy log table is MyISAM; write only after the transaction commits.
                        try {
                            $this->writePortalLog($connect, $file, $archive['relative_path'], $confirmedWarning, $username);
                        } catch (Throwable $exception) {
                            $logFailures++;
                            error_log('Portal legacy log: ' . $exception->getMessage());
                        }
                    } else {
                        $status = 'skipped';
                        $reason = 'Hồ sơ đã tồn tại trên cổng.';
                    }
                }
            } catch (XmlImportBusyException $exception) {
                $reason = 'Hồ sơ đang được xử lý bởi tác vụ khác';
                $status = 'skipped';
            } catch (Throwable $exception) {
                error_log('Portal push file ' . (int) $candidate['id'] . ': ' . get_class($exception) . ' (' . $exception->getCode() . ')');
                if ($exception instanceof PortalDataException || $exception instanceof XmlIdentityException) {
                    $reason = $exception->getMessage();
                }
                if ($commitAttempted || !$transaction) {
                    $stop = true;
                    $status = 'uncertain';
                    $reason = 'Không xác định được kết quả giao dịch. Cần đối chiếu trạng thái trước khi thử lại.';
                }
            } finally {
                try {
                    if ($transaction) {
                        $this->filePeer->rollbackImportTransaction();
                        if (!$commitAttempted && $archive !== null && !@unlink($archive['absolute_path'])) {
                            throw new RuntimeException('Không thể dọn bản sao hồ sơ sau khi hoàn tác.');
                        }
                    }
                } catch (Throwable $exception) {
                    $stop = true;
                    $status = 'uncertain';
                    $reason = 'Không thể hoàn tác hoặc dọn file lưu cổng. Cần đối chiếu trước khi thử lại.';
                    error_log('Portal rollback/cleanup file ' . (int) $candidate['id'] . ': ' . get_class($exception));
                } finally {
                    try {
                        if ($lock !== null && !$this->filePeer->releaseImportLock($lock)) {
                            throw new RuntimeException('Cannot release import lock');
                        }
                    } catch (Throwable $exception) {
                        $stop = true;
                        if ($status !== 'done') {
                            $status = 'uncertain';
                            $reason = 'Không thể giải phóng khóa hồ sơ. Cần đối chiếu trước khi thử lại.';
                        }
                        error_log('Portal lock release file ' . (int) $candidate['id'] . ': ' . get_class($exception));
                    }
                }
            }
            if ($status === 'done') {
                $done++;
            } else {
                if ($status === 'skipped') $skipped++;
                elseif ($status === 'uncertain') $uncertain++;
                else {
                    $failed++;
                    $failedIds[] = (int) $candidate['id'];
                }
                $details[] = array('id' => (int) $candidate['id'], 'name' => $candidate['ten'], 'status' => $status, 'reason' => $reason);
            }
        }

        $reasons = array();
        foreach ($rejected as $reason => $count) {
            $reasons[] = $reason . ' (' . $count . ')';
        }
        if ($stop) {
            $reasons[] = 'Đã dừng lô đẩy cổng do sự cố giao dịch hoặc khóa. Vui lòng tải lại và đối chiếu hồ sơ trước khi tiếp tục.';
        }
        if ($logFailures > 0) {
            $reasons[] = 'Đã đẩy cổng nhưng không ghi được nhật ký hệ thống (' . $logFailures . '). Nhật ký truy vết hồ sơ đã được lưu.';
        }
        return array('done' => $done, 'skipped' => $skipped, 'failed' => $failed,
            'failed_ids' => $failedIds, 'details' => $details, 'uncertain' => $uncertain,
            'unprocessed' => $unprocessed, 'message' => implode("\n", $reasons));
    }

    private function savePatient(mysqli $connection, $cccd, array $values)
    {
        $name = (string) (isset($values['HO_TEN']) ? $values['HO_TEN'] : '');
        $birth = (string) (isset($values['NGAY_SINH']) ? $values['NGAY_SINH'] : '');
        $card = (string) (isset($values['MA_THE_BHYT']) ? $values['MA_THE_BHYT'] : '');
        $this->validateFieldLength($cccd, 'MA_BN', 20);
        $this->validateFieldLength($name, 'HO_TEN', 255);
        $this->validateFieldLength($birth, 'NGAY_SINH', 20);
        $this->validateFieldLength($card, 'MA_THE_BHYT', 50);
        $statement = $connection->prepare(
            'INSERT INTO cong_benhnhan (cccd, hoten, namsinh, ma_the_bhyt) VALUES (?, ?, ?, ?)'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị dữ liệu bệnh nhân.');
        }
        $statement->bind_param('ssss', $cccd, $name, $birth, $card);
        try {
            $inserted = $this->executePortalInsert($connection, $statement, 'bệnh nhân');
        } finally {
            $statement->close();
        }
        if (!$inserted && !$this->portalKeyExists($connection,
            'SELECT 1 FROM cong_benhnhan WHERE cccd = ? FOR UPDATE', $cccd)) {
            throw new PortalDataException('Dữ liệu bệnh nhân bị trùng khóa ngoài dự kiến.');
        }
    }

    private function savePortalRecord(
        mysqli $connection,
        $cccd,
        array $file,
        $decodedContent,
        $username,
        $idKhoa
    ) {
        $maLk = (string) $file['ma_lk'];
        $fileName = (string) $file['ten'];
        $username = (string) $username;
        $idKhoa = $idKhoa !== null ? (string) $idKhoa : null;
        $this->validateFieldLength($maLk, 'MA_LK', 255);
        $this->validateFieldLength($fileName, 'Tên file', 255);
        $this->validateFieldLength($username, 'Người đẩy', 255);
        $this->validateFieldLength($idKhoa, 'Mã khoa', 50);
        $statement = $connection->prepare(
            'INSERT INTO cong_hoso (cccd, malk, ten_file, noidung, nguoi_day, id_khoa) '
            . 'VALUES (?, ?, ?, ?, ?, ?)'
        );
        if (!$statement) {
            throw new RuntimeException('Không thể chuẩn bị dữ liệu hồ sơ cổng.');
        }
        $statement->bind_param('ssssss', $cccd, $maLk, $fileName, $decodedContent, $username, $idKhoa);
        try {
            $inserted = $this->executePortalInsert($connection, $statement, 'hồ sơ cổng');
        } finally {
            $statement->close();
        }
        if (!$inserted && !$this->portalKeyExists($connection,
            'SELECT 1 FROM cong_hoso WHERE malk = ? FOR UPDATE', $maLk)) {
            throw new PortalDataException('Dữ liệu hồ sơ cổng bị trùng khóa ngoài dự kiến.');
        }
        return $inserted ? 1 : 0;
    }

    private function validateFieldLength($value, $field, $max)
    {
        if ($value === null) return;
        if (preg_match('/\A.{0,' . $max . '}\z/us', $value) !== 1) {
            throw new PortalDataException($field . ' không hợp lệ hoặc vượt quá ' . $max . ' ký tự.');
        }
    }

    private function executePortalInsert(mysqli $connection, mysqli_stmt $statement, $label)
    {
        try {
            $executed = $statement->execute();
        } catch (mysqli_sql_exception $exception) {
            if ((int) $exception->getCode() === 1062) return false;
            throw $exception;
        }
        if (!$executed) {
            if ($statement->errno === 1062) return false;
            throw new RuntimeException('Không thể lưu ' . $label . '.');
        }
        if ($connection->warning_count > 0 || $statement->affected_rows !== 1) {
            throw new PortalDataException('Dữ liệu ' . $label . ' không được lưu nguyên vẹn. Vui lòng kiểm tra định dạng và độ dài.');
        }
        return true;
    }

    private function portalKeyExists(mysqli $connection, $sql, $key)
    {
        $statement = $connection->prepare($sql);
        if (!$statement) throw new RuntimeException('Không thể kiểm tra khóa dữ liệu cổng.');
        try {
            $statement->bind_param('s', $key);
            if (!$statement->execute() || !$statement->bind_result($exists)) {
                throw new RuntimeException('Không thể kiểm tra khóa dữ liệu cổng.');
            }
            return $statement->fetch() === true;
        } finally {
            $statement->close();
        }
    }

    private function writePortalLog(mysqli $connection, array $file, $relativePath, $confirmedWarning, $username)
    {
        $date = date('d/m/Y h:i:s A');
        $action = 'Đẩy cổng';
        $message = 'File: ' . $file['ten'] . ' | MALK: ' . $file['ma_lk']
            . ' | Đường dẫn mới: ' . $relativePath
            . ($confirmedWarning ? ' | Người dùng đã đồng ý đẩy hồ sơ có cảnh báo' : '');
        $oldMessage = 'Đường dẫn cũ: ' . $file['file_path'];
        $statement = $connection->prepare('INSERT INTO `log` (ngay, ten, chucnang, noidung, noidungcu) VALUES (?, ?, ?, ?, ?)');
        if (!$statement) throw new RuntimeException('Không thể chuẩn bị nhật ký đẩy cổng.');
        try {
            $statement->bind_param('sssss', $date, $username, $action, $message, $oldMessage);
            if (!$statement->execute()) throw new RuntimeException('Không thể ghi nhật ký đẩy cổng.');
        } finally {
            $statement->close();
        }
    }
}
