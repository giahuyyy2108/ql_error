<?php

require_once __DIR__ . '/XmlFileDecoder.php';
require_once __DIR__ . '/XmlErrorArchiveOrganizer.php';

class XmlFileRevalidationService
{
    public static function run(FilePeer $peer, FileStorageService $storage, array $file, callable $validate, $username = null)
    {
        $startedAt = microtime(true);
        $lock = $peer->acquireImportLock($file['ma_lk']);
        $transaction = false;
        $commitAttempted = false;
        $source = null;
        $destination = null;
        try {
            $peer->beginImportTransaction();
            $transaction = true;
            $current = $peer->getByMaLk($file['ma_lk'], true);
            $peer->assertFileMutable($current);
            if (!$current || (int) $current['id'] !== (int) $file['id']
                || $current['file_path'] !== $file['file_path']
                || $current['processing_status'] !== 'revalidating') {
                throw new XmlImportBusyException('Hồ sơ đã thay đổi trong lúc chờ quét lại.');
            }
            $attempt = $file['revalidation_attempts'] ?? null;
            if ($attempt !== null && $peer->getRevalidationAttempts($current['id']) !== (int) $attempt) {
                throw new XmlImportBusyException('Hồ sơ đã được nhận quét lại bởi tiến trình khác.');
            }
            $contentHash = null;
            $terminalError = null;
            $field = 'XML';
            $ruleType = 'XML_CONTENT';
            $guidance = 'Kiểm tra và import lại đúng file XML của hồ sơ.';
            if ($attempt !== null && $attempt > FilePeer::MAX_REVALIDATION_ATTEMPTS) {
                $terminalError = 'Quét lại thất bại sau 3 lần xử lý. Vui lòng kiểm tra hệ thống lưu trữ và quét lại hồ sơ.';
                $ruleType = 'REVALIDATION_RETRY_LIMIT';
                $guidance = 'Kiểm tra kết nối, quyền truy cập và nhật ký hệ thống trước khi quét lại.';
            } else {
                try {
                    $source = $storage->resolveStoredFilePath($current['file_path']);
                    $content = file_get_contents($source);
                    if ($content === false) throw new RuntimeException('Không thể đọc XML để quét lại.');
                    $contentHash = hash('sha256', $content);
                    $decoded = XmlFileDecoder::decodeDanhSachHoSo($content);
                    XmlFileDecoder::assertMaLkMatches($decoded, $current['ma_lk']);
                } catch (XmlStoredFileMissingException $exception) {
                    $terminalError = 'Không tìm thấy file XML hoặc đường dẫn lưu trữ không hợp lệ.';
                    $ruleType = 'XML_MISSING';
                } catch (XmlContentException $exception) {
                    $terminalError = 'Nội dung XML, cấu trúc hồ sơ hoặc dữ liệu Base64 không hợp lệ.';
                } catch (XmlIdentityException $exception) {
                    $terminalError = $exception->getMessage();
                    $field = 'MA_LK';
                    $ruleType = 'IDENTITY';
                }
            }
            $validation = $terminalError === null ? $validate($decoded) : array(array(
                'hoso_index' => 0,
                'file_index' => 0,
                'file_type' => 'XML1',
                'errors' => array(array(
                    'rule_id' => null,
                    'field_name' => $field,
                    'display_name' => $field === 'MA_LK' ? 'Mã liên kết' : 'File XML',
                    'rule_type' => $ruleType,
                    'rule_value' => '',
                    'huongxuly' => $guidance,
                    'path' => $field,
                    'value' => null,
                    'message' => $terminalError,
                    'severity' => 'error'
                )),
                'valid_fields' => array(),
                'valid_count' => 0,
                'error_count' => 1,
                'warning_count' => 0
            ));
            $errorCount = 0;
            foreach ($validation as $item) $errorCount += (int) ($item['error_count'] ?? 0);
            $status = $errorCount > 0 ? 'failed' : 'processed';
            $khoa = $current['id_khoa'] ?: 'KHONG_XAC_DINH';
            $finalPath = $source;
            // Keep the current XML and its report intact until the DB commit.
            if ($terminalError === null) {
                $directory = $storage->khoaStatusDateDirectory($khoa, $status, null, $peer->getKhoaOutputPath($khoa));
                $copy = $storage->uniqueDestination($directory, $current['ten']);
                $destination = $storage->writeVerifiedSnapshot($copy, $content);
                if ($status === 'failed') {
                    $organized = XmlErrorArchiveOrganizer::organize($destination, $directory, $validation, true, $current['ten']);
                    if ($organized) $destination = $organized[0];
                }
                $finalPath = $destination;
            }
            $storedPath = $terminalError === null ? $storage->relativeToProject($finalPath) : $current['file_path'];
            $beforeCorrection = $peer->correctionSnapshot($current);
            $peer->updateValidationResult($current['id'], $validation);
            $peer->updateStorageLocation($current['id'], $storedPath, $status);
            $department = $peer->getKhoaByCode($khoa);
            $oldValidation = json_decode((string) $current['validation_result'], true);
            $oldErrors = is_array($oldValidation) ? self::errorDetail($oldValidation) : null;
            if ($oldErrors !== null && $status === 'processed') {
                $peer->saveAuditLog($current['id'], $current['ma_lk'], $current['ten'], 'REVALIDATE_BEFORE',
                    $current['file_path'], $current['file_path'], $oldErrors, $username,
                    $department ? $department['ten'] : null);
            }
            $peer->saveAuditLog($current['id'], $current['ma_lk'], $current['ten'], 'REVALIDATE',
                $current['file_path'], $storedPath, self::errorDetail($validation), $username,
                $department ? $department['ten'] : null,
                $peer->correctionAuditChange($beforeCorrection, $current['id'], $startedAt));
            if ($contentHash !== null && (!$storage->matchesContentHash($source, $contentHash)
                || ($destination !== null && !$storage->matchesContentHash($destination, $contentHash)))) {
                throw new RuntimeException('Nội dung XML đã thay đổi trong lúc quét lại.');
            }
            $commitAttempted = true;
            $peer->commitImportTransaction();
            $transaction = false;
            if ($destination !== null) {
                // Preserve any externally changed source and its report after commit.
                if ($storage->matchesContentHash($source, $contentHash) && @unlink($source)) {
                    if (is_file($source . '.error.txt')) @unlink($source . '.error.txt');
                } else {
                    error_log('Revalidation source retained for file ' . (int) $current['id']);
                }
            }
            return array('status' => $status, 'validation' => $validation, 'error_count' => $errorCount);
        } catch (Throwable $exception) {
            if ($transaction) {
                try {
                    $peer->rollbackImportTransaction();
                } catch (Throwable $rollbackError) {
                    $commitAttempted = true;
                }
            }
            if (!$commitAttempted && $destination !== null) {
                @unlink($destination);
                @unlink($destination . '.error.txt');
            }
            // A failed or uncertain transaction leaves the claim recoverable by its lease.
            throw $exception;
        } finally {
            $peer->releaseImportLock($lock);
        }
    }

    public static function errorDetail(array $validation)
    {
        $details = array();
        foreach ($validation as $item) {
            $hasError = false;
            foreach (is_array($item['errors'] ?? null) ? $item['errors'] : array() as $error) {
                if (($error['severity'] ?? '') === 'warning') continue;
                $hasError = true;
                $field = trim((string) ($error['field_name'] ?? ''));
                $message = trim((string) ($error['message'] ?? 'Lỗi validation'));
                $detail = ($field !== '' ? $field . ': ' : '') . preg_replace('/\s+/', ' ', $message);
                $details[$detail] = true;
            }
            if (!$hasError && !empty($item['error_count'])) {
                $details[($item['file_type'] ?? 'XML') . ': ' . (int) $item['error_count'] . ' lỗi validation'] = true;
            }
        }
        return $details ? implode(PHP_EOL, array_keys($details)) : null;
    }
}
