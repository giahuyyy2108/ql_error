<?php

class XmlErrorArchiveOrganizer
{
    public static function organize($sourcePath, $failedDirectory, array $validation, $moveSource = false, $originalName = null)
    {
        if (!is_file($sourcePath)) {
            throw new RuntimeException('Không tìm thấy file XML lỗi để phân loại.');
        }

        $originalName = is_string($originalName) && $originalName !== ''
            ? basename($originalName) : basename($sourcePath);
        $groups = self::groupErrors($validation);

        $created = array();
        $canonicalSource = $sourcePath;
        $allDetails = array();
        foreach ($groups as $group) {
            $allDetails[] = 'Số lỗi: ' . $group['count'];
            $allDetails[] = 'File XML: ' . $group['file_type'];
            $allDetails[] = 'ID rule: ' . $group['rule_id'];
            $allDetails[] = 'Loại rule: ' . $group['rule_type'];
            $allDetails[] = 'Giá trị rule: ' . ($group['rule_value'] !== '' ? $group['rule_value'] : '(trống)');
            $allDetails[] = 'Tên lỗi: ' . $group['error_name'];
            $allDetails = array_merge($allDetails, $group['details']);
            $allDetails[] = '';
        }
        foreach ($groups as $group) {
            $archiveName = self::removeLegacyPrefix($originalName, $group['error_name']);
            $directory = $failedDirectory . DIRECTORY_SEPARATOR
                . self::slug($group['error_name'], 'LOI');
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new RuntimeException('Không thể tạo thư mục lỗi: ' . $directory);
            }

            // Keep the original filename. The error directory already identifies
            // the error type, so adding a PASS/rule prefix only makes the file
            // harder to find and changes the name supplied by the user.
            // A previous import may still be referenced by file_history or by
            // another worker. Never remove or overwrite it on a name collision.
            $destination = self::uniqueDestination($directory, $archiveName, $canonicalSource);
            $samePath = self::samePath($canonicalSource, $destination);
            if (!$samePath && !self::linkOrCopy($canonicalSource, $destination)) {
                throw new RuntimeException('Không thể tạo bản phân loại file trong thư mục lỗi: ' . $directory);
            }
            $details = array_merge(array('File gốc: ' . $archiveName, ''), $allDetails);
            $report = implode(PHP_EOL, $details) . PHP_EOL;
            $temporaryReport = $destination . '.error.' . uniqid() . '.tmp';
            $reportPath = $destination . '.error.txt';
            try {
                if (file_put_contents($temporaryReport, $report, LOCK_EX) !== strlen($report)
                    || !rename($temporaryReport, $reportPath)) {
                    throw new RuntimeException('Không thể lưu báo cáo lỗi XML.');
                }
                if ($moveSource && !$samePath) {
                    if (!unlink($sourcePath)) throw new RuntimeException('Không thể dọn XML nguồn sau phân loại.');
                    if (is_file($sourcePath . '.error.txt')) @unlink($sourcePath . '.error.txt');
                }
            } catch (Throwable $exception) {
                if (is_file($temporaryReport)) @unlink($temporaryReport);
                if (!$samePath) {
                    @unlink($destination);
                    if (is_file($reportPath)) @unlink($reportPath);
                }
                throw $exception;
            }
            $created[] = $destination;

            // A file is archived under the first matching error directory only.
            // This avoids duplicate copies and keeps the original filename.
            break;
        }
        return $created;
    }

    private static function linkOrCopy($source, $destination)
    {
        // Error groups reference identical XML content. A hard link avoids
        // repeatedly reading, writing and storing the same large XML file.
        if (function_exists('link') && @link($source, $destination)) {
            return true;
        }
        $input = fopen($source, 'rb');
        if (!$input) return false;
        $output = @fopen($destination, 'xb');
        if (!$output) {
            fclose($input);
            return false;
        }
        try {
            $ok = stream_copy_to_stream($input, $output) === filesize($source) && fflush($output);
        } finally {
            fclose($input);
            fclose($output);
        }
        if (!$ok) @unlink($destination);
        return $ok;
    }

    private static function samePath($first, $second)
    {
        return strcasecmp(str_replace('\\', '/', $first), str_replace('\\', '/', $second)) === 0;
    }

    private static function uniqueDestination($directory, $fileName, $sourcePath)
    {
        $destination = $directory . DIRECTORY_SEPARATOR . $fileName;
        if ((!file_exists($destination) && !file_exists($destination . '.error.txt')) || self::samePath($destination, $sourcePath)) {
            return $destination;
        }

        $base = pathinfo($fileName, PATHINFO_FILENAME);
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        do {
            $suffix = date('Ymd_His') . '_' . uniqid();
            $destination = $directory . DIRECTORY_SEPARATOR . $base . '_' . $suffix
                . ($extension !== '' ? '.' . $extension : '');
        } while (file_exists($destination) || file_exists($destination . '.error.txt'));
        return $destination;
    }

    private static function groupErrors(array $validation)
    {
        $groups = array();
        foreach ($validation as $item) {
            $hasError = false;
            $fileType = isset($item['file_type']) && trim((string) $item['file_type']) !== ''
                ? trim((string) $item['file_type']) : 'XML';
            foreach (isset($item['errors']) && is_array($item['errors']) ? $item['errors'] : array() as $error) {
                if (isset($error['severity']) && $error['severity'] === 'warning') continue;
                $hasError = true;
                $message = isset($error['message']) ? trim((string) $error['message']) : 'Lỗi kiểm tra dữ liệu';
                $errorName = $message;
                $ruleId = isset($error['rule_id']) ? (string) $error['rule_id'] : '-';
                $ruleType = isset($error['rule_type']) ? trim((string) $error['rule_type']) : 'UNKNOWN';
                $ruleValue = isset($error['rule_value']) ? trim((string) $error['rule_value']) : '';
                $key = $fileType . "\0" . $ruleId . "\0" . $ruleType . "\0" . $ruleValue . "\0" . $message;
                if (!isset($groups[$key])) {
                    $groups[$key] = array(
                        'count' => 0,
                        'file_type' => $fileType,
                        'rule_id' => $ruleId,
                        'rule_type' => $ruleType,
                        'rule_value' => $ruleValue,
                        'error_name' => $errorName,
                        'details' => array()
                    );
                }
                $groups[$key]['count']++;
                $path = isset($error['path']) ? trim((string) $error['path']) : '';
                $actualValue = array_key_exists('value', $error) && $error['value'] !== null
                    ? preg_replace('/\s+/', ' ', (string) $error['value']) : '(trống)';
                $groups[$key]['details'][] = ($path !== '' ? $path : '(không có đường dẫn)')
                    . ' | value=' . $actualValue . ' | ' . $message;
            }
            if (!$hasError && !empty($item['error_count'])) {
                $groups[] = array('count' => (int) $item['error_count'], 'file_type' => $fileType,
                    'rule_id' => '-', 'rule_type' => 'UNKNOWN', 'rule_value' => '',
                    'error_name' => 'Lỗi kiểm tra dữ liệu', 'details' => array());
            }
        }
        return array_values($groups);
    }

    private static function slug($value, $fallback)
    {
        $value = trim((string) $value);
        $value = strtr($value, array(
            'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
            'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
            'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i','ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
            'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u','ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','đ'=>'d',
            'À'=>'A','Á'=>'A','Ạ'=>'A','Ả'=>'A','Ã'=>'A','Â'=>'A','Ầ'=>'A','Ấ'=>'A','Ậ'=>'A','Ẩ'=>'A','Ẫ'=>'A','Ă'=>'A','Ằ'=>'A','Ắ'=>'A','Ặ'=>'A','Ẳ'=>'A','Ẵ'=>'A',
            'È'=>'E','É'=>'E','Ẹ'=>'E','Ẻ'=>'E','Ẽ'=>'E','Ê'=>'E','Ề'=>'E','Ế'=>'E','Ệ'=>'E','Ể'=>'E','Ễ'=>'E',
            'Ì'=>'I','Í'=>'I','Ị'=>'I','Ỉ'=>'I','Ĩ'=>'I','Ò'=>'O','Ó'=>'O','Ọ'=>'O','Ỏ'=>'O','Õ'=>'O','Ô'=>'O','Ồ'=>'O','Ố'=>'O','Ộ'=>'O','Ổ'=>'O','Ỗ'=>'O','Ơ'=>'O','Ờ'=>'O','Ớ'=>'O','Ợ'=>'O','Ở'=>'O','Ỡ'=>'O',
            'Ù'=>'U','Ú'=>'U','Ụ'=>'U','Ủ'=>'U','Ũ'=>'U','Ư'=>'U','Ừ'=>'U','Ứ'=>'U','Ự'=>'U','Ử'=>'U','Ữ'=>'U','Ỳ'=>'Y','Ý'=>'Y','Ỵ'=>'Y','Ỷ'=>'Y','Ỹ'=>'Y','Đ'=>'D'
        ));
        if (function_exists('iconv')) {
            $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if ($ascii !== false) $value = $ascii;
        }
        $value = preg_replace('/[^A-Za-z0-9]+/', '_', $value);
        $value = trim($value, '_');
        if ($value === '') $value = $fallback;
        return substr($value, 0, 32);
    }

    private static function removeLegacyPrefix($fileName, $errorName)
    {
        $fileName = basename((string) $fileName);
        $errorSlug = self::slug($errorName, 'LOI');
        $pattern = '/^PASS\d+_XML\d+_R[^_]+_[a-f0-9]{8}_' . preg_quote($errorSlug, '/') . '_/i';
        $cleanName = preg_replace($pattern, '', $fileName, 1);
        // Older archives may contain a truncated error slug. In that case,
        // retain the original hồ sơ name, which starts with its numeric ID.
        if ($cleanName === $fileName
            && preg_match('/^PASS\d+_XML\d+_R[^_]+_[a-f0-9]{8}_.+?_(\d[\w.-]*)$/i', $fileName, $matches)) {
            $cleanName = $matches[1];
        }
        return is_string($cleanName) && $cleanName !== '' ? $cleanName : $fileName;
    }

}
