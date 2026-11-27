<?php

// -----------------------------------------------------------------------------
// Khởi động worker, đọc cấu hình CLI và chuẩn bị thư mục runtime
// -----------------------------------------------------------------------------

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Script này chỉ được chạy từ dòng lệnh.\n");
    exit(1);
}

date_default_timezone_set('Asia/Saigon');

$projectRoot = dirname(__DIR__);
$_SERVER['HTTPS'] = 'off';
$_SERVER['SERVER_PORT'] = 80;
$_SERVER['HTTP_HOST'] = 'localhost';
require $projectRoot . '/conf/config.php';

$resolveProjectPath = function ($configuredPath, $fallbackPath) use ($projectRoot) {
    $configuredPath = trim((string) $configuredPath);
    if ($configuredPath === '') $configuredPath = $fallbackPath;
    if (substr($configuredPath, 0, 2) === '\\\\' || substr($configuredPath, 0, 2) === '//') {
        $configuredPath = str_replace('/', '\\', $configuredPath);
        return rtrim($configuredPath, "\\/");
    }
    if (preg_match('/^[A-Za-z]:[\\\\\/]*$/', $configuredPath) === 1) {
        return strtoupper(substr($configuredPath, 0, 1)) . ':\\';
    }
    if (preg_match('/^[A-Za-z]:[\\\\\/]/', $configuredPath) === 1 || substr($configuredPath, 0, 1) === '/') {
        return rtrim($configuredPath, "\\/");
    }
    return $projectRoot . DIRECTORY_SEPARATOR . trim(str_replace('/', DIRECTORY_SEPARATOR, $configuredPath), "\\/");
};
$configuredInboxPath = '';
if (class_exists('mysqli')) {
    try {
        $pathConnection = @mysqli_connect(
            _DATABASE_HOST_,
            _DATABASE_USERNAME_,
            _DATABASE_PASSWORD_,
            _DATABASE_NAME_
        );
        if ($pathConnection instanceof mysqli) {
            $pathResult = @$pathConnection->query('SELECT path FROM path WHERE id = 1 LIMIT 1');
            if ($pathResult && ($pathRow = $pathResult->fetch_assoc())) {
                $configuredInboxPath = trim((string) $pathRow['path']);
                $pathResult->free();
            }
            $pathConnection->close();
        }
    } catch (Throwable $ignored) {
        $configuredInboxPath = '';
    }
}
$defaultInboxDir = $resolveProjectPath(
    $configuredInboxPath !== ''
        ? $configuredInboxPath
        : (defined('_XML_WATCHER_STORAGE_PATH_') ? _XML_WATCHER_STORAGE_PATH_ : ''),
    'storage/xml'
);
$defaultRuntimeDir = $resolveProjectPath(
    defined('_XML_WATCHER_RUNTIME_PATH_') ? _XML_WATCHER_RUNTIME_PATH_ : '',
    'storage/watcher'
);

$options = array(
    'once' => false,
    'interval' => 1,
    'settle' => 2,
    'worker_id' => 1,
    'retention_days' => 30,
    'dir' => $defaultInboxDir
);

foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--once') {
        $options['once'] = true;
    } elseif ($argument === '--help' || $argument === '-h') {
        echo "Theo dõi thư mục và tự động nhập file XML.\n\n";
        echo "Cách dùng:\n";
        echo "  php scripts/watch_xml.php [--once] [--worker-id=1] [--interval=2] [--settle=3] [--retention-days=30] [--dir=PATH]\n\n";
        echo "  --once       Quét một lần rồi thoát.\n";
        echo "  --interval   Số giây nghỉ giữa hai lần quét.\n";
        echo "  --settle     File phải ổn định bao nhiêu giây trước khi xử lý.\n";
        echo "  --worker-id  Mã worker dương; mỗi worker dùng thư mục claim và file lock riêng.\n";
        echo "  --retention-days  Số ngày giữ file trong deleted.\n";
        echo "  --dir        Thư mục nhận file; mặc định lấy từ bảng path (ID 1).\n";
        exit(0);
    } elseif (strpos($argument, '--interval=') === 0) {
        $options['interval'] = max(1, (int) substr($argument, 11));
    } elseif (strpos($argument, '--settle=') === 0) {
        $options['settle'] = max(1, (int) substr($argument, 9));
    } elseif (strpos($argument, '--worker-id=') === 0) {
        $options['worker_id'] = max(1, (int) substr($argument, 12));
    } elseif (strpos($argument, '--retention-days=') === 0) {
        $options['retention_days'] = max(1, (int) substr($argument, 17));
    } elseif (strpos($argument, '--dir=') === 0) {
        $options['dir'] = substr($argument, 6);
    } else {
        fwrite(STDERR, "Tham số không hợp lệ: " . $argument . "\n");
        exit(1);
    }
}

$inboxDir = trim((string) $options['dir']);
if (preg_match('/^[A-Za-z]:[\\\\\/]*$/', $inboxDir) === 1) {
    $inboxDir = strtoupper(substr($inboxDir, 0, 1)) . ':\\';
} else {
    $inboxDir = rtrim($inboxDir, "\\/");
}
if ($inboxDir === '') {
    fwrite(STDERR, "Thư mục theo dõi không hợp lệ.\n");
    exit(1);
}

$processingRootDir = $inboxDir . DIRECTORY_SEPARATOR . 'processing';
$processingDir = $processingRootDir . DIRECTORY_SEPARATOR . 'worker-' . $options['worker_id'];
$processedDir = $inboxDir . DIRECTORY_SEPARATOR . 'processed';
$failedDir = $inboxDir . DIRECTORY_SEPARATOR . 'failed';
$deletedDir = $inboxDir . DIRECTORY_SEPARATOR . 'deleted';
$archiveDir = $inboxDir . DIRECTORY_SEPARATOR . 'archive';
$runtimeDir = $defaultRuntimeDir;
$turnPath = $runtimeDir . DIRECTORY_SEPARATOR . '.xml_worker_turn';
$runtimeLogsRoot = $runtimeDir . DIRECTORY_SEPARATOR . 'logs';
$runtimeLogDir = $runtimeLogsRoot . DIRECTORY_SEPARATOR . date('Ymd');
foreach (array($inboxDir, $processingRootDir, $processingDir, $processedDir, $failedDir, $deletedDir, $archiveDir, $runtimeDir, $runtimeLogsRoot, $runtimeLogDir) as $directory) {
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        fwrite(STDERR, "Không thể tạo thư mục: " . $directory . "\n");
        exit(1);
    }
}

$lockHandle = fopen(
    $runtimeDir . DIRECTORY_SEPARATOR . '.watch_xml_' . $options['worker_id'] . '.lock',
    'c'
);
if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Đã có một XML watcher khác đang chạy cho thư mục này.\n");
    exit(1);
}

$connect = '';
require $projectRoot . '/web_src/common/mysql.php';
require $projectRoot . '/web_src/bean/FilePeer.php';
require $projectRoot . '/web_src/common/XmlFileImportService.php';
require_once $projectRoot . '/web_src/common/UploadReceiptService.php';
require $projectRoot . '/web_src/common/XmlRulesValidator.php';
require $projectRoot . '/web_src/bean/XmlValidationRulePeer.php';
require $projectRoot . '/web_src/bean/ApiValidationConfigPeer.php';
require $projectRoot . '/web_src/common/ApiValidationService.php';
require $projectRoot . '/web_src/common/TableLookupService.php';
require $projectRoot . '/web_src/common/BhytLookupService.php';
require $projectRoot . '/web_src/common/XmlErrorArchiveOrganizer.php';
require $projectRoot . '/web_src/common/FileStorageService.php';
require $projectRoot . '/web_src/common/XmlFileRevalidationService.php';

$filePeer = null;
$validationCallback = null;
$fileStorage = null;

// Tạo lại toàn bộ service phụ thuộc database. Closure này cũng được dùng khi
// kết nối DB lỗi để worker có thể tự nối lại ở vòng xử lý kế tiếp.
$buildImportService = function () use (&$filePeer, &$validationCallback) {
    $filePeer = new FilePeer();
    $rulePeer = new XmlValidationRulePeer();
    $apiService = new ApiValidationService(new ApiValidationConfigPeer());
    $tableLookupService = new TableLookupService();
    $bhytService = new BhytLookupService();
    $rulesCache = null;
    $rulesLoadedAt = 0;
    $validationCallback = function (array $decodedContent) use (
        $rulePeer,
        $apiService,
        $tableLookupService,
        &$rulesCache,
        &$rulesLoadedAt
    ) {
        if ($rulesCache === null || (time() - $rulesLoadedAt) >= 30) {
            $tableLookupService->refreshSources();
            $rulesCache = $rulePeer->getRulesForValidation();
            $rulesLoadedAt = time();
        }
        return XmlRulesValidator::validate(
            $decodedContent,
            $rulesCache,
            $apiService,
            $tableLookupService
        );
    };
    return new XmlFileImportService(
        $filePeer,
        5242880,
        $validationCallback,
        function ($maThe, $hoTen, $ngaySinh) use ($bhytService) {
            return $bhytService->traCuuThongTin($maThe, $hoTen, $ngaySinh);
        }
    );
};
$importService = $buildImportService();
$fileStorage = new FileStorageService(
    $projectRoot,
    $inboxDir,
    $filePeer->getConfiguredKhoaOutputPaths()
);
$refreshStorageRoots = function () use (&$filePeer, $fileStorage) {
    $fileStorage->addStorageRoots($filePeer->getConfiguredKhoaOutputPaths());
};
$observed = array();

$workerLogPath = $runtimeLogDir . DIRECTORY_SEPARATOR . 'watcher.log';
$workerErrorLogPath = $runtimeLogDir . DIRECTORY_SEPARATOR . 'watcher.error.log';

// -----------------------------------------------------------------------------
// Ghi log và cập nhật tiến độ dùng chung giữa các worker
// -----------------------------------------------------------------------------

$log = function ($message, $level = 'INFO') use ($workerLogPath, $workerErrorLogPath, $options) {
    $level = strtoupper((string) $level);
    $line = '[' . date('Y-m-d H:i:s') . '] [' . $level . '] [WORKER:'
        . $options['worker_id'] . '] ' . $message . PHP_EOL;
    echo $line;
    file_put_contents($workerLogPath, $line, FILE_APPEND | LOCK_EX);
    if ($level === 'ERROR') {
        file_put_contents($workerErrorLogPath, $line, FILE_APPEND | LOCK_EX);
    }
};

// Keep one progress state for all workers. The state is locked while it is
// updated so the percentage represents the whole XML queue, not one worker.
$progressPath = $runtimeDir . DIRECTORY_SEPARATOR . '.xml_import_progress.json';
$updateProgress = function ($queuedPaths, $completedPaths, $currentPath = null) use ($progressPath, $options) {
    $handle = @fopen($progressPath, 'c+');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        if ($handle !== false) fclose($handle);
        return array('total' => 0, 'completed' => 0);
    }

    rewind($handle);
    $contents = stream_get_contents($handle);
    $state = json_decode($contents, true);
    if (!is_array($state) || !isset($state['items']) || !is_array($state['items'])) {
        $state = array('items' => array());
    }
    if (!isset($state['workers']) || !is_array($state['workers'])) {
        $state['workers'] = array();
    }

    $isComplete = !empty($state['items']);
    foreach ($state['items'] as $status) {
        if ($status !== 'completed') {
            $isComplete = false;
            break;
        }
    }
    // A new file after a completed queue starts a fresh progress batch.
    if ($isComplete && !empty($queuedPaths)) {
        $state['items'] = array();
    }

    foreach ($queuedPaths as $path) {
        if (!isset($state['items'][$path])) {
            $state['items'][$path] = 'pending';
        }
    }
    foreach ($completedPaths as $path) {
        if (isset($state['items'][$path])) {
            $state['items'][$path] = 'completed';
        }
    }
    if ($currentPath !== null) {
        $state['workers'][(string) $options['worker_id']] = basename($currentPath);
    }

    $total = count($state['items']);
    $completed = 0;
    foreach ($state['items'] as $status) {
        if ($status === 'completed') $completed++;
    }
    $state['updated_at'] = time();
    rewind($handle);
    ftruncate($handle, 0);
    fwrite($handle, json_encode($state));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    return array('total' => $total, 'completed' => $completed, 'workers' => $state['workers']);
};

// Progress is deliberately written only to the console. Keeping it out of the
// worker log avoids producing a log entry for every XML in a large batch.
$showProgress = function (array $progress, $path) use ($options) {
    if ($progress['total'] < 1) {
        return;
    }
    $percent = (int) floor(($progress['completed'] * 100) / $progress['total']);
    $barWidth = 30;
    $filled = (int) floor(($percent * $barWidth) / 100);
    $bar = str_repeat("\xE2\x94\x81", $filled) . str_repeat("\xE2\x94\x80", $barWidth - $filled);
    $line = function ($workerId) use ($progress, $bar, $percent) {
        $fileName = isset($progress['workers'][(string) $workerId])
            ? $progress['workers'][(string) $workerId] : 'Waiting for file...';
        $text = '[WORKER:' . $workerId . '] [' . $bar . '] ' . $percent . '% ('
            . $progress['completed'] . '/' . $progress['total'] . ') ' . $fileName;
        if (function_exists('mb_strimwidth')) {
            return mb_strimwidth($text, 0, 78, '', 'UTF-8');
        }
        return substr($text, 0, 78);
    };

    if (getenv('XML_WATCHER_ANSI') === '1') {
        $panelTop = (int) getenv('XML_WATCHER_PROGRESS_TOP');
        $panelLeft = 1;
        $layoutPath = getenv('XML_WATCHER_PROGRESS_LAYOUT_PATH');
        if ($layoutPath !== false && is_file($layoutPath)) {
            $configuredTop = @file_get_contents($layoutPath);
            $layout = explode(',', trim((string) $configuredTop));
            if (isset($layout[0]) && is_numeric($layout[0])) $panelTop = (int) $layout[0];
            if (isset($layout[1]) && is_numeric($layout[1])) $panelLeft = (int) $layout[1];
        }
        $panelTop = max(1, $panelTop);
        $panelLeft = max(1, $panelLeft);
        $clearPanel = '';
        for ($row = $panelTop; $row < ($panelTop + 4); $row++) {
            $clearPanel .= "\x1B[" . $row . ";1H\x1B[2K";
        }
        $panel = "\x1B[s" . $clearPanel
            . "\x1B[" . $panelTop . ";" . $panelLeft . "H" . '+' . str_repeat('-', 78) . '+'
            . "\x1B[" . ($panelTop + 1) . ";" . $panelLeft . "H" . '|' . str_pad($line(1), 78) . '|'
            . "\x1B[" . ($panelTop + 2) . ";" . $panelLeft . "H" . '|' . str_pad($line(2), 78) . '|'
            . "\x1B[" . ($panelTop + 3) . ";" . $panelLeft . "H" . '+' . str_repeat('-', 78) . '+'
            . "\x1B[u";
        fwrite(STDOUT, $panel);
        fflush(STDOUT);
        return;
    }
    fwrite(
        STDOUT,
        '[' . date('Y-m-d H:i:s') . '] [WORKER:' . $options['worker_id'] . '] '
        . basename($path) . '  ' . $bar . '  ' . $percent . '% '
        . $progress['completed'] . '/' . $progress['total'] . ' files' . PHP_EOL
    );
    fflush(STDOUT);
};

$claimTurn = function ($path) use ($processingDir, $inboxDir) {
    $name = basename($path);
    $destination = $processingDir . DIRECTORY_SEPARATOR . $name;
    $lockDir = dirname($inboxDir) . DIRECTORY_SEPARATOR . 'watcher';
    if (!is_dir($lockDir) && !@mkdir($lockDir, 0775, true) && !is_dir($lockDir)) return false;
    $lock = @fopen($lockDir . DIRECTORY_SEPARATOR . 'upload_' . sha1(strtolower($name)) . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        if ($lock) fclose($lock);
        return false;
    }
    try {
        if (file_exists($destination)) return false;
        foreach (array('.import.json', '.import.json.tmp') as $suffix) {
            if (is_file($destination . $suffix) && !@unlink($destination . $suffix)) return false;
        }
        return @rename($path, $destination);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
};

// -----------------------------------------------------------------------------
// Helper cho claim file, log validation, dọn dữ liệu cũ và lưu trữ file
// -----------------------------------------------------------------------------

$logValidationErrors = function ($fileName, array $validation) use ($log) {
    $groups = array();
    foreach ($validation as $validationItem) {
        $fileType = isset($validationItem['file_type']) ? (string) $validationItem['file_type'] : 'XML';
        $errors = isset($validationItem['errors']) && is_array($validationItem['errors'])
            ? $validationItem['errors'] : array();
        foreach ($errors as $error) {
            if (isset($error['severity']) && $error['severity'] === 'warning') continue;
            $ruleId = isset($error['rule_id']) ? (string) $error['rule_id'] : '-';
            $ruleType = isset($error['rule_type']) ? (string) $error['rule_type'] : 'UNKNOWN';
            $ruleValue = isset($error['rule_value']) ? (string) $error['rule_value'] : '';
            $fieldName = isset($error['field_name']) ? (string) $error['field_name'] : '';
            $message = isset($error['message']) ? (string) $error['message'] : 'Lỗi validation';
            $key = $fileType . "\0" . $ruleId . "\0" . $ruleType . "\0" . $ruleValue
                . "\0" . $fieldName . "\0" . $message;
            if (!isset($groups[$key])) {
                $groups[$key] = array(
                    'file_type' => $fileType,
                    'rule_id' => $ruleId,
                    'rule_type' => $ruleType,
                    'rule_value' => $ruleValue,
                    'field_name' => $fieldName,
                    'message' => $message,
                    'count' => 0,
                    'values' => array()
                );
            }
            $groups[$key]['count']++;
            if (array_key_exists('value', $error) && $error['value'] !== null
                && count($groups[$key]['values']) < 3) {
                $actualValue = preg_replace('/\s+/', ' ', (string) $error['value']);
                if (!in_array($actualValue, $groups[$key]['values'], true)) {
                    $groups[$key]['values'][] = $actualValue;
                }
            }
        }
    }
    foreach ($groups as $group) {
        $log(
            'VALIDATION file=' . $fileName
            . ' xml=' . $group['file_type']
            . ' rule_id=' . $group['rule_id']
            . ' ma_loi=' . $group['rule_type']
            . ' rule_value=' . ($group['rule_value'] !== '' ? $group['rule_value'] : '(trống)')
            . ' truong=' . ($group['field_name'] !== '' ? $group['field_name'] : '-')
            . ' so_lan=' . $group['count']
            . ' values=' . (!empty($group['values']) ? implode(' | ', $group['values']) : '(trống)')
            . ' noi_dung=' . preg_replace('/\s+/', ' ', $group['message']),
            'WARNING'
        );
    }
};

$lastCleanup = 0;
$cleanupDeleted = function () use ($deletedDir, $runtimeLogsRoot, $options, $log, &$lastCleanup) {
    $now = time();
    if ($lastCleanup > 0 && ($now - $lastCleanup) < 3600) {
        return;
    }
    $lastCleanup = $now;
    $cutoff = $now - ((int) $options['retention_days'] * 86400);
    $deleted = 0;
    $iterator = new DirectoryIterator($deletedDir);
    foreach ($iterator as $item) {
        if (!$item->isFile() || $item->getMTime() > $cutoff) {
            continue;
        }
        if (@unlink($item->getPathname())) {
            $deleted++;
        }
    }
    if ($deleted > 0) {
        $log('Đã xóa vĩnh viễn ' . $deleted . ' file lưu quá ' . $options['retention_days'] . ' ngày.');
    }
    foreach (new DirectoryIterator($runtimeLogsRoot) as $logDirectory) {
        if (!$logDirectory->isDir() || $logDirectory->isDot()
            || !preg_match('/^\d{8}$/', $logDirectory->getFilename())) continue;
        $date = DateTime::createFromFormat('!Ymd', $logDirectory->getFilename());
        if ($date === false || $date->getTimestamp() > $cutoff) continue;
        foreach (new DirectoryIterator($logDirectory->getPathname()) as $logFile) {
            if ($logFile->isFile()) @unlink($logFile->getPathname());
        }
        $remaining = array_diff(scandir($logDirectory->getPathname()), array('.', '..'));
        if (empty($remaining)) @rmdir($logDirectory->getPathname());
    }
};

$xmlFiles = function ($directory) {
    $files = array();
    $iterator = new DirectoryIterator($directory);
    foreach ($iterator as $item) {
        if ($item->isFile() && strtolower($item->getExtension()) === 'xml') {
            $files[] = $item->getPathname();
        }
    }
    sort($files, SORT_STRING);
    return $files;
};

$uniqueDestination = function ($directory, $fileName) use ($fileStorage) {
    return $fileStorage->uniqueDestination($directory, $fileName);
};

$archive = function ($source, $directory) use ($uniqueDestination) {
    $destination = $uniqueDestination($directory, basename($source));
    if (!rename($source, $destination)) {
        throw new RuntimeException('Không thể chuyển file sang ' . $directory . '.');
    }
    return $destination;
};

$datedDirectory = function ($baseDirectory) use ($fileStorage) {
    return $fileStorage->datedDirectory($baseDirectory);
};

$resetDatabase = function () use (&$importService, $buildImportService) {
    global $connect;
    if ($connect instanceof mysqli) {
        try {
            $connect->close();
        } catch (Throwable $ignored) {
        }
    }
    $connect = '';
    $importService = $buildImportService();
};

// -----------------------------------------------------------------------------
// Import file mới: decode -> validate -> lưu DB -> chuyển processed/failed
// -----------------------------------------------------------------------------

$process = function ($path) use (
    &$importService, &$filePeer, $inboxDir, $archiveDir, $uniqueDestination,
    $fileStorage, $log, $logValidationErrors, $resetDatabase
) {
    $startedAt = microtime(true);
    $lockDir = dirname($inboxDir) . DIRECTORY_SEPARATOR . 'watcher';
    if (!is_dir($lockDir) && !@mkdir($lockDir, 0775, true) && !is_dir($lockDir)) {
        $log('Không thể tạo thư mục khóa import.', 'ERROR');
        return;
    }
    $name = basename($path);
    $nameLock = fopen($lockDir . DIRECTORY_SEPARATOR . 'upload_' . sha1(strtolower($name)) . '.lock', 'c');
    if ($nameLock === false || !flock($nameLock, LOCK_EX | LOCK_NB)) {
        if ($nameLock !== false) fclose($nameLock);
        return;
    }

    $importLock = null;
    $transaction = false;
    $commitAttempted = false;
    $finalPath = null;
    $archivePath = null;
    $oldPath = null;
    $journalPath = $path . '.import.json';
    $reconnect = false;
    $receipts = new UploadReceiptService($inboxDir);
    $receiptId = null;
    $removeCopy = static function ($copyPath) {
        if ($copyPath === null) return;
        if (is_file($copyPath)) @unlink($copyPath);
        if (is_file($copyPath . '.error.txt')) @unlink($copyPath . '.error.txt');
    };
    // Create exclusively so a concurrent import cannot overwrite a copy.
    $copyFile = static function ($source, $destination) {
        $input = fopen($source, 'rb');
        if ($input === false) throw new RuntimeException('Không thể đọc file XML để lưu trữ.');
        $output = @fopen($destination, 'xb');
        if ($output === false) {
            fclose($input);
            throw new RuntimeException('Không thể tạo bản sao XML: ' . $destination);
        }
        try {
            $bytes = stream_copy_to_stream($input, $output);
            if ($bytes === false || $bytes !== filesize($source) || !fflush($output)) {
                throw new RuntimeException('Không thể sao chép đầy đủ file XML.');
            }
        } catch (Throwable $exception) {
            fclose($output);
            fclose($input);
            @unlink($destination);
            throw $exception;
        }
        fclose($output);
        fclose($input);
    };

    try {
        $receiptId = $receipts->current($name);
        $receipts->update($receiptId, 'processing', 'Đang kiểm tra và lưu hồ sơ XML.');
        $metadata = $filePeer->getUploadQueueMetadata($name);
        try {
            $size = filesize($path);
            if ($size === false || $size <= 0 || $size > 5242880) {
                throw new RuntimeException('File XML phải có dung lượng từ 1 byte đến 5 MB.');
            }
            $decoded = XmlFileDecoder::decodeDanhSachHoSoPathWithMetadata($path);
            $maLk = XmlFileDecoder::extractMaLk($decoded['content']);
        } catch (Throwable $exception) {
            throw new XmlImportRejectedException($exception->getMessage(), 0, $exception);
        }

        $importLock = $filePeer->acquireImportLock($maLk);
        // The input remains in processing until the database commit succeeds.
        // Recover an interrupted commit through the audit row in that transaction.
        if (is_file($journalPath)) {
            $journal = json_decode(file_get_contents($journalPath), true);
            if (!is_array($journal) || !isset($journal['audit_id'], $journal['new_path'])
                || ($journal['ma_lk'] ?? null) !== $maLk) {
                throw new RuntimeException('Nhật ký khôi phục import XML không hợp lệ.');
            }
            $inputHash = hash_file('sha256', $path);
            if ($inputHash === false) throw new RuntimeException('Không thể xác định mã hash XML.');
            if (($journal['input_hash'] ?? null) === $inputHash
                && $filePeer->hasImportAudit($journal['audit_id'], $maLk, $journal['new_path'])) {
                if (isset($journal['receipt_status'])) {
                    // Older committed journals used 'failed' for validation errors.
                    $receiptStatus = $journal['receipt_status'] === 'failed' ? 'error' : $journal['receipt_status'];
                    $receipts->update($receiptId, $receiptStatus, $journal['receipt_message']);
                    $receiptId = null;
                }
                if (!@unlink($path)) throw new RuntimeException('Không thể dọn file import đã hoàn tất.');
                @unlink($journalPath);
                return;
            }
            // Copies from an interrupted, rolled-back transaction can be
            // reviewed later. Never remove a potentially referenced XML.
            @unlink($journalPath);
        }

        $filePeer->beginImportTransaction();
        $transaction = true;
        $existing = $filePeer->getByMaLk($maLk, true);
        $xml1 = XmlFileDecoder::extractValuesFromFileType($decoded['content'], 'XML1', array('MA_KHOA'));
        $idKhoa = $filePeer->resolveRootKhoaCode($xml1['MA_KHOA']);
        $filePeer->assertImportKhoa($metadata['username'], $idKhoa, $existing);
        if ($existing && $existing['processing_status'] === 'revalidating') {
            throw new XmlImportBusyException('Hồ sơ đang được quét lại.');
        }

        // Keep the old XML and its error report in place until commit.
        if ($existing) {
            $oldPath = $fileStorage->resolveStoredFilePath($existing['file_path']);
            if (strcasecmp($oldPath, $path) === 0) {
                throw new RuntimeException('Hồ sơ cũ đang trỏ tới file xử lý tạm, cần kiểm tra lưu trữ.');
            }
            $archiveDirectory = $fileStorage->datedDirectory($archiveDir);
            $archiveName = pathinfo(basename($oldPath), PATHINFO_FILENAME) . '_' . date('Ymd_His') . '.xml';
            $destination = $uniqueDestination($archiveDirectory, $archiveName);
            $copyFile($oldPath, $destination);
            $archivePath = $destination;
            if (is_file($oldPath . '.error.txt')) {
                $copyFile($oldPath . '.error.txt', $archivePath . '.error.txt');
            }
        }

        $result = $importService->importContent(
            $name, null, $size, $fileStorage->relativeToProject($path), $decoded
        );
        unset($decoded);
        $validation = is_array($result['validation']) ? $result['validation'] : array();
        $status = $result['processing_status'];
        $idKhoa = !empty($result['id_khoa']) ? (string) $result['id_khoa'] : 'KHONG_XAC_DINH';
        $directory = $fileStorage->khoaStatusDateDirectory(
            $idKhoa, $status, null, $filePeer->getKhoaOutputPath($idKhoa)
        );
        $destination = $uniqueDestination($directory, $name);
        $copyFile($path, $destination);
        $finalPath = $destination;
        if ($status === 'failed') {
            $organized = XmlErrorArchiveOrganizer::organize($finalPath, $directory, $validation, true, $name);
            if (!empty($organized)) $finalPath = $organized[0];
        }
        $finalStoredPath = $fileStorage->relativeToProject($finalPath);
        $filePeer->updateStorageLocation($result['id'], $finalStoredPath, $status);
        if ($existing) {
            $filePeer->saveFileHistory($existing, $archivePath, $result['upload_username']);
        }
        $khoa = $filePeer->getKhoaByCode($idKhoa);
        $auditId = $filePeer->saveAuditLog(
            $result['id'], $maLk, $name, $existing ? 'UPDATE' : 'CREATE',
            $existing ? $existing['file_path'] : null, $finalStoredPath,
            $status === 'failed' ? XmlFileRevalidationService::errorDetail($validation) : null,
            $result['upload_username'], $khoa ? $khoa['ten'] : null
        );
        $inputHash = hash_file('sha256', $path);
        if ($inputHash === false) throw new RuntimeException('Không thể xác định mã hash XML.');
        $receiptStatus = $status === 'failed' ? 'error' : 'passed';
        $receiptMessage = $status === 'failed'
            ? (XmlFileRevalidationService::errorDetail($validation) ?: 'Hồ sơ không đạt kiểm tra XML.')
            : 'Hồ sơ đã được kiểm tra và lưu thành công.';
        $journal = json_encode(array(
            'audit_id' => $auditId, 'ma_lk' => $maLk, 'new_path' => $finalStoredPath,
            'input_hash' => $inputHash, 'receipt_status' => $receiptStatus, 'receipt_message' => $receiptMessage
        ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($journal === false || file_put_contents($journalPath . '.tmp', $journal, LOCK_EX) !== strlen($journal)
            || !rename($journalPath . '.tmp', $journalPath)) {
            throw new RuntimeException('Không thể lưu nhật ký khôi phục import.');
        }

        $commitAttempted = true;
        $filePeer->commitImportTransaction();
        $transaction = false;
        $receipts->update($receiptId, $receiptStatus, $receiptMessage);
        $receiptId = null;
        if ($oldPath !== null) {
            $removeCopy($oldPath);
            if (is_file($oldPath)) $log('Chưa thể dọn phiên bản XML cũ đã lưu lịch sử: ' . $oldPath, 'WARNING');
        }
        if (!@unlink($path)) throw new RuntimeException('Không thể dọn file import đã hoàn tất.');
        @unlink($journalPath);

        $elapsed = number_format(microtime(true) - $startedAt, 3);
        if ($status === 'failed') {
            $log('File không đạt validation: ' . $name . ' (' . $elapsed . 's)', 'WARNING');
            $logValidationErrors($name, $validation);
        } else {
            $log(($existing ? 'Đã import và quét lại MA_LK ' : 'Đã nhập MA_LK ')
                . $maLk . ': ' . $name . ' (' . $elapsed . 's).');
        }
    } catch (Throwable $exception) {
        if ($transaction) {
            try {
                $filePeer->rollbackImportTransaction();
            } catch (Throwable $rollbackError) {
                $commitAttempted = true;
                $log('Không thể rollback import: ' . $rollbackError->getMessage(), 'ERROR');
                $reconnect = true;
            }
        }
        if (!$commitAttempted) {
            $removeCopy($finalPath);
            $removeCopy($archivePath);
            if (is_file($journalPath . '.tmp')) @unlink($journalPath . '.tmp');
        }
        if ($exception instanceof XmlImportBusyException) return;
        if ($exception instanceof XmlImportRejectedException && !$commitAttempted) {
            try {
                $failureKhoa = !empty($metadata['id_khoa']) ? $metadata['id_khoa'] : 'KHONG_XAC_DINH';
                $failureDirectory = $fileStorage->khoaStatusDateDirectory(
                    $failureKhoa, 'failed', null, $filePeer->getKhoaOutputPath($failureKhoa)
                );
                $failedPath = $uniqueDestination($failureDirectory, $name);
                $errorReport = $exception->getMessage() . PHP_EOL;
                $reportPath = $failedPath . '.error.txt';
                if (file_put_contents($reportPath, $errorReport, LOCK_EX) !== strlen($errorReport)) {
                    @unlink($reportPath);
                    throw new RuntimeException('Không thể lưu lý do từ chối XML.');
                }
                $receipts->update($receiptId, 'failed', $exception->getMessage());
                $receiptId = null;
                if (!rename($path, $failedPath)) {
                    @unlink($reportPath);
                    throw new RuntimeException('Không thể chuyển file bị từ chối.');
                }
                $filePeer->removeUploadQueue($name);
            } catch (Throwable $failure) {
                $log('Không thể lưu file bị từ chối: ' . $failure->getMessage(), 'ERROR');
                $reconnect = true;
            }
        } else {
            $reconnect = true;
        }
        if ($receiptId !== null) {
            try {
                $receipts->update($receiptId, 'processing', 'Xử lý tạm thời gặp lỗi. Worker sẽ thử lại.');
            } catch (Throwable $ignored) {
                $log('Không thể cập nhật kết quả upload: ' . $name, 'WARNING');
            }
        }
        $log('Import XML ' . $name . ': ' . $exception->getMessage(), 'ERROR');
    } finally {
        if ($importLock !== null) {
            try {
                $filePeer->releaseImportLock($importLock);
            } catch (Throwable $exception) {
                $reconnect = true;
                $log('Không thể giải phóng khóa import: ' . $exception->getMessage(), 'ERROR');
            }
        }
        flock($nameLock, LOCK_UN);
        fclose($nameLock);
        if ($reconnect) {
            try {
                $resetDatabase();
            } catch (Throwable $exception) {
                $log('Không thể kết nối lại database: ' . $exception->getMessage(), 'ERROR');
            }
        }
    }
};

// -----------------------------------------------------------------------------
// Quét lại hồ sơ đã có trong DB khi người dùng tạo hàng đợi revalidation
// -----------------------------------------------------------------------------

$revalidatePending = function () use (
    &$filePeer, &$validationCallback, $fileStorage, $log, $logValidationErrors, $resetDatabase
) {
    try {
        $pendingFiles = $filePeer->claimPendingRevalidation(1, null, null, 0);
    } catch (RevalidationQueueBusyException $exception) {
        return;
    } catch (Throwable $exception) {
        $log('Không thể đọc hàng đợi quét lại: ' . $exception->getMessage(), 'ERROR');
        try {
            $resetDatabase();
        } catch (Throwable $ignored) {
        }
        return;
    }
    foreach ($pendingFiles as $file) {
        try {
            $result = XmlFileRevalidationService::run($filePeer, $fileStorage, $file, $validationCallback);
            $log('Đã quét lại ' . $file['ten'] . ': ' . $result['status'] . ' (' . $result['error_count'] . ' lỗi).');
            if ($result['error_count'] > 0) $logValidationErrors($file['ten'], $result['validation']);
        } catch (XmlImportBusyException $exception) {
            continue;
        } catch (Throwable $exception) {
            $log('Quét lại thất bại ' . $file['ten'] . ': ' . $exception->getMessage(), 'ERROR');
            try {
                $resetDatabase();
            } catch (Throwable $ignored) {
            }
        }
    }
};

// -----------------------------------------------------------------------------
// Vòng lặp chính của worker
// -----------------------------------------------------------------------------

$log('Worker ' . $options['worker_id'] . ' bắt đầu theo dõi ' . $inboxDir . '.');

do {
    try {
        // Khoa output paths can be changed from the web UI while this long-running
        // worker is active. Add newly configured roots without requiring a restart.
        $refreshStorageRoots();
    } catch (Throwable $exception) {
        $log('Khong the cap nhat cau hinh dau ra khoa: ' . $exception->getMessage(), 'ERROR');
    }
    $cleanupDeleted();
    // Recover files claimed before an earlier worker was interrupted.
    $recoveryPaths = $xmlFiles($processingDir);
    if (!empty($recoveryPaths)) {
        $updateProgress($recoveryPaths, array());
    }
    foreach ($recoveryPaths as $processingPath) {
        $showProgress($updateProgress(array(), array(), $processingPath), $processingPath);
        $process($processingPath);
        $completedPaths = is_file($processingPath) ? array() : array($processingPath);
        $showProgress($updateProgress(array(), $completedPaths, $processingPath), $processingPath);
    }

    $now = time();
    $currentPaths = array();
    $readyPaths = array();
    foreach ($xmlFiles($inboxDir) as $path) {
        $currentPaths[$path] = true;
        // Another worker (or an external process) may move the file after the
        // directory snapshot was built. Treat that as a normal claim race.
        $stat = @stat($path);
        if ($stat === false) {
            continue;
        }
        $size = $stat['size'];
        $modified = $stat['mtime'];

        if (!isset($observed[$path]) || $observed[$path]['size'] !== $size
            || $observed[$path]['modified'] !== $modified) {
            $observed[$path] = array('size' => $size, 'modified' => $modified, 'since' => $now);
        }

        $stableSince = $observed[$path]['since'];
        $oldEnough = ($now - $modified) >= $options['settle'];
        $observedLongEnough = ($now - $stableSince) >= $options['settle'];
        if (!$oldEnough || (!$options['once'] && !$observedLongEnough)) {
            continue;
        }

        $readyPaths[] = $path;
    }

    if (!empty($readyPaths)) {
        $updateProgress($readyPaths, array());
    }
    foreach ($readyPaths as $path) {

        $claimedPath = $processingDir . DIRECTORY_SEPARATOR . basename($path);
        if (file_exists($claimedPath) || !$claimTurn($path)) {
            $showProgress($updateProgress(array(), array(), $path), $path);
            continue;
        }
        unset($observed[$path]);
        $showProgress($updateProgress(array(), array(), $path), $path);
        $process($claimedPath);
        $completedPaths = is_file($claimedPath) ? array() : array($path);
        $showProgress($updateProgress(array(), $completedPaths, $path), $path);
    }

    foreach (array_keys($observed) as $path) {
        if (!isset($currentPaths[$path])) {
            unset($observed[$path]);
        }
    }

    $revalidatePending();

    if (!$options['once']) {
        sleep($options['interval']);
    }
} while (!$options['once']);

$log('Quét thư mục hoàn tất.');
flock($lockHandle, LOCK_UN);
fclose($lockHandle);
