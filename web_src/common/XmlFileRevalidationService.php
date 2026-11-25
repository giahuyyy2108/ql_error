<?php

require_once __DIR__ . '/XmlFileDecoder.php';
require_once __DIR__ . '/XmlErrorArchiveOrganizer.php';

class XmlFileRevalidationService
{
    public static function run(FilePeer $peer, FileStorageService $storage, array $file, callable $validate, $username = null)
    {
        $lock = $peer->acquireImportLock($file['ma_lk']);
        $transaction = false;
        $commitAttempted = false;
        $source = null;
        $destination = null;
        try {
            $peer->beginImportTransaction();
            $transaction = true;
            $current = $peer->getByMaLk($file['ma_lk'], true);
            if (!$current || (int) $current['id'] !== (int) $file['id']
                || $current['file_path'] !== $file['file_path']
                || $current['processing_status'] !== 'revalidating') {
                throw new XmlImportBusyException('Hồ sơ đã thay đổi trong lúc chờ quét lại.');
            }
            $source = $storage->resolveStoredFilePath($current['file_path']);
            $content = file_get_contents($source);
            if ($content === false) throw new RuntimeException('Không thể đọc XML để quét lại.');
            $validation = $validate(XmlFileDecoder::decodeDanhSachHoSo($content));
            $errorCount = 0;
            foreach ($validation as $item) $errorCount += (int) ($item['error_count'] ?? 0);
            $status = $errorCount > 0 ? 'failed' : 'processed';
            $khoa = $current['id_khoa'] ?: 'KHONG_XAC_DINH';
            $directory = $storage->khoaStatusDateDirectory($khoa, $status, null, $peer->getKhoaOutputPath($khoa));
            $finalPath = $source;
            // Keep the current XML and its report intact until the DB commit.
            if ($status === 'failed' || strcasecmp(dirname($source), $directory) !== 0) {
                $copy = $storage->uniqueDestination($directory, $current['ten']);
                $input = fopen($source, 'rb');
                if (!$input) throw new RuntimeException('Không thể đọc XML để lưu kết quả quét lại.');
                $output = @fopen($copy, 'xb');
                if (!$output) {
                    fclose($input);
                    throw new RuntimeException('Không thể tạo bản sao XML quét lại.');
                }
                $destination = $copy;
                try {
                    if (stream_copy_to_stream($input, $output) !== filesize($source) || !fflush($output)) {
                        throw new RuntimeException('Không thể sao chép đầy đủ XML quét lại.');
                    }
                } finally {
                    fclose($input);
                    fclose($output);
                }
                if ($status === 'failed') {
                    $organized = XmlErrorArchiveOrganizer::organize($destination, $directory, $validation, true, $current['ten']);
                    if ($organized) $destination = $organized[0];
                }
                $finalPath = $destination;
            }
            $storedPath = $storage->relativeToProject($finalPath);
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
                $department ? $department['ten'] : null);
            $commitAttempted = true;
            $peer->commitImportTransaction();
            $transaction = false;
            if ($destination !== null) @unlink($source);
            if (($destination !== null || $status === 'processed') && is_file($source . '.error.txt')) {
                @unlink($source . '.error.txt');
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
