<?php

require_once __DIR__ . '/../common/Request.php';
require_once __DIR__ . '/../bean/FilePeer.php';
require_once __DIR__ . '/../common/XmlFileDecoder.php';
require_once __DIR__ . '/../common/XmlFileImportService.php';
require_once __DIR__ . '/../common/XmlRulesValidator.php';
require_once __DIR__ . '/../bean/XmlValidationRulePeer.php';
require_once __DIR__ . '/../bean/ApiValidationConfigPeer.php';
require_once __DIR__ . '/../common/ApiValidationService.php';
require_once __DIR__ . '/../common/TableLookupService.php';
require_once __DIR__ . '/../common/BhytLookupService.php';
require_once __DIR__ . '/../common/XmlErrorArchiveOrganizer.php';
require_once __DIR__ . '/../common/FileStorageService.php';
require_once __DIR__ . '/../common/XmlFileRevalidationService.php';
require_once __DIR__ . '/../common/UploadQueueService.php';
require_once __DIR__ . '/../common/PortalService.php';
require_once __DIR__ . '/../bean/HeThongPeer.php';
require_once __DIR__ . '/../common/XmlImportBatch.php';

class fileAction
{
    public static $listRole = 'file';
    protected $request;
    protected $filePeer;
    protected $systemPeer;
    private $fileStorage;
    private $uploadQueue;
    private $portalPath;
    private $maxFileSize = 5242880; // 5 MB

    // ---------------------------------------------------------------------
    // Khởi tạo trang và ngữ cảnh dùng chung
    // ---------------------------------------------------------------------

    public function __construct()
    {
        $this->request = new Request();
        $this->filePeer = new FilePeer();
        $storageRoot = null;
        $this->portalPath = null;
        $additionalStorageRoots = array();
        $heThongPeer = null;
        try {
            $heThongPeer = new HeThongPeer();
            $pathConfig = $heThongPeer->getInputPath();
            if (is_array($pathConfig) && isset($pathConfig['path'])
                && trim((string) $pathConfig['path']) !== ''
            ) {
                $storageRoot = $pathConfig['path'];
            }
        } catch (Throwable $ignored) {
            $storageRoot = null;
        }
        try {
            if ($heThongPeer === null) {
                $heThongPeer = new HeThongPeer();
            }
            $portalPathConfig = $heThongPeer->getPortalPath();
            if (is_array($portalPathConfig) && isset($portalPathConfig['path'])
                && trim((string) $portalPathConfig['path']) !== ''
            ) {
                $this->portalPath = $portalPathConfig['path'];
            }
        } catch (Throwable $ignored) {
            $this->portalPath = null;
        }
        try {
            $additionalStorageRoots = $this->filePeer->getConfiguredKhoaOutputPaths();
        } catch (Throwable $ignored) {
            $additionalStorageRoots = array();
        }
        $this->fileStorage = new FileStorageService(
            dirname(__DIR__, 2),
            $storageRoot,
            $additionalStorageRoots
        );
        $this->uploadQueue = new UploadQueueService($this->filePeer, $this->fileStorage);
        $this->systemPeer = $heThongPeer;
    }

    private function importLimit()
    {
        if ($this->systemPeer === null) $this->systemPeer = new HeThongPeer();
        return $this->systemPeer->getImportLimit();
    }

    public function index()
    {
        $currentUserKhoa = $this->currentUserKhoa();
        $isAdmin = $currentUserKhoa === null;
        $this->request->setAttribute('currentUserKhoa', $currentUserKhoa);
        $this->request->setAttribute('portalHistoryKhoaOptions', $isAdmin ? $this->filePeer->getPortalHistoryKhoaOptions() : array());
        $this->request->setAttribute('canChooseUploadKhoa', $isAdmin);
        $this->request->setAttribute('canUploadFile', $this->canFileOperation('save'));
        $this->request->setAttribute('canUpdateFile', $this->canFileOperation('update'));
        $this->request->setAttribute('canDeleteFile', $this->canFileOperation('delete'));
        $this->request->setAttribute(
            'uploadKhoaOptions',
            $isAdmin ? $this->filePeer->getKhoaOptions() : array()
        );
        if (empty($_SESSION['xml_file_csrf'])) {
            $_SESSION['xml_file_csrf'] = bin2hex(random_bytes(32));
        }

        $this->request->setAttribute('xmlFileCsrf', $_SESSION['xml_file_csrf']);
        $this->request->setAttribute('importLimit', $currentUserKhoa === null ? null : $this->importLimit());
        $this->request->setAttribute(
            'css',
            '<link href="' . _DEFAULT_URL_ . 'css/file.css?' . _DEFAULT_VERSION_JS_CSS_
            . '&amp;v=' . filemtime(dirname(__DIR__, 2) . '/css/file.css') . '" rel="stylesheet">'
            . '<link rel="stylesheet" href="' . _DEFAULT_URL_ . 'css/file-processing-popup.css?v=' . filemtime(dirname(__DIR__, 2) . '/css/file-processing-popup.css') . '">'
        );
        $this->request->setAttribute(
            'script',
            '<script src="' . _DEFAULT_URL_ . 'js/file-processing-popup.js?v=' . filemtime(dirname(__DIR__, 2) . '/js/file-processing-popup.js') . '"></script>'
            . '<script src="' . _DEFAULT_URL_ . 'js/file.js?' . _DEFAULT_VERSION_JS_CSS_
            . '&amp;v=' . filemtime(dirname(__DIR__, 2) . '/js/file.js') . '"></script>'
        );
        $this->request->setModel('www/file/index.php');
        return true;
    }

    // ---------------------------------------------------------------------
    // Danh sách file, tải lên và xem nội dung XML
    // ---------------------------------------------------------------------

    public function getData()
    {
        $draw = $this->request->getParameter('draw', false);
        $page = $draw === '' ? null : array(
            'draw' => is_scalar($draw) ? (int) $draw : 0,
            'start' => $this->request->getParameter('start', false),
            'length' => $this->request->getParameter('length', false),
            'order' => $this->request->getParameter('order', false)
        );
        $empty = $page === null ? array('data' => array()) : array(
            'draw' => $page['draw'], 'recordsTotal' => 0, 'recordsFiltered' => 0, 'data' => array()
        );
        $period = $this->selectedPeriod();
        $date = $this->selectedDate($period);
        if ($date === null) {
            return $this->json($empty + array('error' => 'Ngày được chọn không hợp lệ.'));
        }
        try {
            $search = $this->request->getParameter('search', false);
            if (!is_string($search) || strlen($search) > 1000) {
                throw new RuntimeException('Từ khóa tìm kiếm không hợp lệ hoặc quá dài.');
            }
            // Capture before reading the rows so a concurrent update cannot
            // label an older result with a newer version.
            $dataVersion = $this->filePeer->getFileDataVersion();
            if ($page !== null) {
                $result = $this->filePeer->getListPage($date, $search, $page, null, false, $dataVersion, $period);
                $result['data_version'] = $dataVersion;
                return $this->json($result);
            }
            return $this->json(array(
                'data' => $this->filePeer->getList($date, $search, $dataVersion, $period),
                'data_version' => $dataVersion
            ));
        } catch (RuntimeException $exception) {
            return $this->json($empty + array('error' => $exception->getMessage()));
        }
    }

    public function beginUploadBatch()
    {
        if (!$this->canFileOperation('save')) return $this->filePermissionDenied();
        if (!$this->validCsrf()) {
            return $this->json(array('success' => false, 'message' => 'Phiên làm việc không hợp lệ.'));
        }
        try {
            if ($this->currentUploadUsername() === '') throw new RuntimeException('Vui lòng đăng nhập lại.');
            $limit = $this->currentUserKhoa() === null ? null : $this->importLimit();
            return $this->json(XmlImportBatch::begin('file', $this->request->getParameter('count', false), $limit));
        } catch (Throwable $e) {
            return $this->json(array('success' => false, 'message' => $e->getMessage()));
        }
    }

    public function upload()
    {
        if (!$this->canFileOperation('save')) {
            return $this->filePermissionDenied();
        }
        if (!$this->validCsrf()) {
            return $this->json(array('success' => false, 'message' => 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang.'));
        }

        if (!isset($_FILES['xmlFile']) || !is_array($_FILES['xmlFile'])) {
            return $this->json(array('success' => false, 'message' => 'Vui lòng chọn file XML.'));
        }

        $upload = $_FILES['xmlFile'];
        if ($upload['error'] !== UPLOAD_ERR_OK) {
            return $this->json(array('success' => false, 'message' => $this->uploadErrorMessage($upload['error'])));
        }
        if ($upload['size'] <= 0 || $upload['size'] > $this->maxFileSize) {
            return $this->json(array('success' => false, 'message' => 'File XML phải có dung lượng từ 1 byte đến 5 MB.'));
        }

        $fileName = $this->safeFileName($upload['name']);
        if ($fileName === false) {
            return $this->json(array('success' => false, 'message' => 'Tên file không hợp lệ hoặc file không có đuôi .xml.'));
        }

        try {
            $username = $this->currentUploadUsername();
            if ($username === '') throw new RuntimeException('Vui lòng đăng nhập lại.');
            $decoded = XmlFileDecoder::decodeDanhSachHoSoPathWithMetadata($upload['tmp_name']);
            $xml1 = XmlFileDecoder::extractValuesFromFileType($decoded['content'], 'XML1', array('MA_KHOA'));
            $requestedKhoa = $this->filePeer->resolveRootKhoaCode($xml1['MA_KHOA']);
            if ($requestedKhoa === null) throw new RuntimeException('Mã khoa trong XML1 không hợp lệ.');
            $selectedKhoa = trim((string) $this->request->getParameter('id_khoa'));
            if ($selectedKhoa !== '' && strcasecmp($selectedKhoa, $requestedKhoa) !== 0) {
                throw new RuntimeException('Mã khoa trong XML1 không khớp với khoa đã chọn.');
            }
            $maLk = XmlFileDecoder::extractMaLk($decoded['content']);
            $this->filePeer->assertImportKhoa($username, $requestedKhoa, $this->filePeer->getByMaLk($maLk));
            unset($decoded);
            XmlImportBatch::consume('file', $this->request->getParameter('batch_token', false));
            $receiptId = null;
            $queuedName = $this->uploadQueue->enqueue(
                $upload['tmp_name'],
                $fileName,
                $requestedKhoa,
                $username,
                $receiptId
            );
        } catch (Throwable $exception) {
            return $this->json(array('success' => false, 'message' => $exception->getMessage()));
        }

        return $this->json(array(
            'success' => true,
            'queued' => true,
            'name' => $queuedName,
            'receipt' => $receiptId,
            'message' => 'Đã đưa file XML vào hàng đợi xử lý.'
        ));
    }

    public function getContent()
    {
        $id = (int) $this->request->getParameter('id', false);
        if ($id <= 0) {
            return $this->json(array('success' => false, 'message' => 'Mã file không hợp lệ.'));
        }

        try {
            $file = $this->filePeer->getById($id, true, $this->currentUserKhoa());
        } catch (Throwable $exception) {
            return $this->json(array('success' => false, 'message' => $exception->getMessage()));
        }
        if ($file === false) {
            return $this->json(array('success' => false, 'message' => 'File không tồn tại.'));
        }

        try {
            $storedPath = $this->resolveStoredFilePath($file['file_path']);
            $content = file_get_contents($storedPath);
            if ($content === false) {
                throw new RuntimeException('Không thể đọc file XML trên ổ đĩa.');
            }
            $decodedContent = XmlFileDecoder::decodeDanhSachHoSo($content);
            unset($content);
            $validation = json_decode((string) $file['validation_result'], true);
            unset($file['validation_result']);
            if (!is_array($validation)) $validation = array();

            $xml1Patient = XmlFileDecoder::extractValuesFromFileType(
                $decodedContent,
                'XML1',
                array('MA_KHOA', 'MA_BN', 'MA_THE_BHYT', 'HO_TEN', 'NGAY_SINH',
                    'GIOI_TINH', 'DIA_CHI', 'MA_DKBD', 'GT_THE_TU', 'GT_THE_DEN', 'MA_SO_BHXH')
            );
            // Cho phép xem thông tin bệnh nhân cả ở hồ sơ import cũ thiếu JSON BHYT.
            $fieldMap = array(
                'MA_BN' => 'maBn', 'MA_THE_BHYT' => 'maThe', 'HO_TEN' => 'hoTen',
                'NGAY_SINH' => 'ngaySinh', 'GIOI_TINH' => 'gioiTinh',
                'DIA_CHI' => 'diaChi', 'MA_DKBD' => 'maDKBD',
                'GT_THE_TU' => 'gtTheTu', 'GT_THE_DEN' => 'gtTheDen',
                'MA_SO_BHXH' => 'maSoBHXH'
            );
            $patientInfo = array();
            foreach ($fieldMap as $xmlKey => $infoKey) {
                if ($xml1Patient[$xmlKey] !== null && trim((string) $xml1Patient[$xmlKey]) !== '') {
                    $patientInfo[$infoKey] = trim((string) $xml1Patient[$xmlKey]);
                }
            }
            $storedPatient = json_decode((string) ($file['thongtin_bn'] ?? ''), true);
            if (is_array($storedPatient)) {
                foreach ($storedPatient as $key => $value) {
                    if (is_scalar($value) && trim((string) $value) !== '') {
                        $patientInfo[$key] = $value;
                    }
                }
            }
            // Mã BN, họ tên và mã thẻ trong XML1 là dữ liệu nguồn của hồ sơ này.
            foreach (array('MA_BN' => 'maBn', 'HO_TEN' => 'hoTen', 'MA_THE_BHYT' => 'maThe') as $xmlKey => $infoKey) {
                if ($xml1Patient[$xmlKey] !== null && trim((string) $xml1Patient[$xmlKey]) !== '') {
                    $patientInfo[$infoKey] = trim((string) $xml1Patient[$xmlKey]);
                }
            }
            $maKhoaDieuTri = isset($xml1Patient['MA_KHOA'])
                ? trim((string) $xml1Patient['MA_KHOA'])
                : '';
            $khoaDieuTri = $maKhoaDieuTri !== ''
                ? $this->filePeer->getKhoaByCode($maKhoaDieuTri)
                : null;
        } catch (RuntimeException $exception) {
            return $this->json(array('success' => false, 'message' => $exception->getMessage()));
        }

        return $this->json(array(
            'success' => true,
            'name' => $file['ten'],
            'decoded' => $decodedContent,
            'validation' => $validation,
            'thong_tin_bn' => $patientInfo,
            'khoa_dieu_tri' => array(
                'ma' => $maKhoaDieuTri,
                'ten' => $khoaDieuTri !== null ? $khoaDieuTri['ten'] : ''
            ),
            'display_settings' => (new HeThongPeer())->getXmlDisplaySettings()
        ));
    }

    public function getCongHosoData()
    {
        $period = $this->request->getParameter('period', false);
        if (!is_string($period)) {
            return $this->json(array('data' => array(), 'error' => 'Hình thức lọc không hợp lệ.'));
        }
        if ($period !== '') {
            $filters = array();
            foreach (array('date', 'search', 'khoa', 'before_id', 'page', 'page_size') as $key) {
                $value = $this->request->getParameter($key, false);
                if (!is_scalar($value)) {
                    return $this->json(array('data' => array(), 'error' => 'Bộ lọc không hợp lệ.'));
                }
                $filters[$key] = trim((string) $value);
            }
            $date = $filters['date'];
            $format = $period === 'month' ? 'Y-m' : 'Y-m-d';
            $pattern = $period === 'month' ? '/^\d{4}-\d{2}$/D' : '/^\d{4}-\d{2}-\d{2}$/D';
            $parsed = preg_match($pattern, $date) ? DateTimeImmutable::createFromFormat('!' . $format, $date) : false;
            if (!in_array($period, array('day', 'month'), true) || !$parsed || $parsed->format($format) !== $date) {
                return $this->json(array('data' => array(), 'error' => 'Ngày hoặc tháng không hợp lệ.'));
            }
            $search = $filters['search'];
            $requestedKhoa = $filters['khoa'];
            $beforeId = $filters['before_id'];
            if ($beforeId !== '' && !ctype_digit($beforeId)) {
                return $this->json(array('data' => array(), 'error' => 'Vị trí phân trang không hợp lệ.'));
            }
            try {
                $khoa = $this->currentUserKhoa();
                if ($khoa === null && $requestedKhoa !== '') $khoa = $requestedKhoa;
                return $this->json($this->filePeer->getPortalHistoryPage(
                    $date, $period, $search, $khoa,
                    (int) $filters['page'],
                    (int) $filters['page_size'],
                    $beforeId === '' ? null : $beforeId
                ));
            } catch (Throwable $exception) {
                $this->logRevalidationError('portal history', $exception);
                return $this->json(array('data' => array(), 'error' => 'Không thể tải lịch sử đẩy cổng.'));
            }
        }
        $date = trim((string) $this->request->getParameter('date', false));
        if ($date !== '') {
            $parsedDate = DateTime::createFromFormat('!Y-m-d', $date);
            if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
                return $this->json(array('data' => array(), 'error' => 'Ngày không hợp lệ.'));
            }
        } else {
            $date = null;
        }
        $maLk = trim((string) $this->request->getParameter('malk', false));
        $limit = (int) $this->request->getParameter('limit', false);
        try {
            return $this->json(array(
                'data' => $this->filePeer->getCongHosoData($date, $maLk !== '' ? $maLk : null, $limit ?: 1000, $this->currentUserKhoa())
            ));
        } catch (Throwable $exception) {
            $this->logRevalidationError('portal history', $exception);
            return $this->json(array('data' => array(), 'error' => 'Không thể tải lịch sử đẩy cổng.'));
        }
    }

    // ---------------------------------------------------------------------
    // Đẩy cổng và lịch sử đẩy hồ sơ
    // ---------------------------------------------------------------------

    public function pushPortal()
    {
        if (!$this->canFileOperation('update')) {
            return $this->filePermissionDenied();
        }
        if (!$this->validCsrf()) {
            http_response_code(403);
            return $this->json(array('success' => false, 'message' => 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang.'));
        }
        $ids = json_decode((string) $this->request->getParameter('ids', false), true);
        $confirmedWarning = $this->request->getParameter('confirm_warning', false) === '1';
        if (!is_array($ids) || !$ids) {
            return $this->json(array('success' => false, 'message' => 'Vui lòng chọn file cần đẩy cổng.'));
        }

        try {
            $result = (new PortalService($this->filePeer, $this->fileStorage, $this->portalPath))->push(
                $ids,
                $confirmedWarning,
                $this->currentUsername(),
                $this->currentUserKhoa()
            );
            return $this->json(array_merge(array('success' => true), $result));
        } catch (Throwable $e) {
            error_log('Portal push request: ' . get_class($e) . ' (' . $e->getCode() . ')');
            return $this->json(array('success' => false, 'message' => 'Không thể hoàn tất yêu cầu đẩy cổng. Vui lòng tải lại và kiểm tra trạng thái hồ sơ.'));
        }
    }

    public function getAuditLogs()
    {
        $id = (int) $this->request->getParameter('id', false);
        if ($id <= 0 || $this->currentUsername() === '') {
            return $this->json(array('success' => false, 'message' => 'Mã file hoặc phiên đăng nhập không hợp lệ.'));
        }
        try {
            $file = $this->filePeer->getById($id, false, $this->currentUserKhoa());
            $khoa = $this->currentUserKhoa();
            if (!$file || ($khoa !== null && strcasecmp($khoa, (string) $file['id_khoa']) !== 0)) {
                return $this->json(array('success' => false, 'message' => 'Không có quyền xem nhật ký hồ sơ.'));
            }
            return $this->json(array('success' => true, 'data' => $this->filePeer->getAuditLogs($id, $khoa)));
        } catch (Throwable $exception) {
            return $this->json(array('success' => false, 'message' => $exception->getMessage()));
        }
    }

    // ---------------------------------------------------------------------
    // Báo cáo, xóa file và hàng đợi quét lại
    // ---------------------------------------------------------------------

    public function download()
    {
        $id = (int) $this->request->getParameter('id', false);
        if ($id <= 0) {
            http_response_code(400);
            echo 'Mã file không hợp lệ.';
            return null;
        }

        try {
            $file = $this->filePeer->getById($id, false, $this->currentUserKhoa());
            if ($file === false) throw new RuntimeException('File không tồn tại.');
            $storedPath = $this->resolveStoredFilePath($file['file_path']);
        } catch (RuntimeException $exception) {
            http_response_code(404);
            echo $exception->getMessage();
            return null;
        }

        $downloadName = basename((string) $file['ten']);
        if ($downloadName === '' || strtolower(pathinfo($downloadName, PATHINFO_EXTENSION)) !== 'xml') {
            $downloadName = 'file-' . $id . '.xml';
        }
        $asciiName = preg_replace('/[^A-Za-z0-9_.()-]/', '_', $downloadName);
        if ($asciiName === '') $asciiName = 'file-' . $id . '.xml';

        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Length: ' . filesize($storedPath));
        header('Content-Disposition: attachment; filename="' . $asciiName
            . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store, max-age=0');
        readfile($storedPath);
        exit;
    }

    public function delete()
    {
        if (!$this->canFileOperation('delete')) {
            return $this->filePermissionDenied();
        }
        if (!$this->validCsrf()) {
            return $this->json(array('success' => false, 'message' => 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang.'));
        }

        $id = (int) $this->request->getParameter('id', false);
        if ($id <= 0) {
            return $this->json(array('success' => false, 'message' => 'Mã file không hợp lệ.'));
        }

        try {
            if ($this->deleteFiles(array($id)) === 0) {
                return $this->json(array('success' => false, 'message' => 'File không tồn tại.'));
            }
        } catch (RuntimeException $exception) {
            return $this->json(array('success' => false, 'message' => $exception->getMessage()));
        }

        return $this->json(array('success' => true, 'message' => 'Xóa file thành công.'));
    }

    public function deleteMany()
    {
        if (!$this->canFileOperation('delete')) {
            return $this->filePermissionDenied();
        }
        if (!$this->validCsrf()) {
            return $this->json(array('success' => false, 'message' => 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang.'));
        }

        $ids = $this->request->getParameter('ids', false);
        if (!is_array($ids)) {
            $ids = preg_split('/\s*,\s*/', (string) $ids, -1, PREG_SPLIT_NO_EMPTY);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));
        if (empty($ids) || count($ids) > 500) {
            return $this->json(array('success' => false, 'message' => 'Danh sách file cần xóa không hợp lệ.'));
        }

        try {
            $deleted = $this->deleteFiles($ids);
        } catch (Throwable $exception) {
            return $this->json(array('success' => false, 'message' => $exception->getMessage()));
        }
        return $this->json(array(
            'success' => true,
            'deleted' => $deleted,
            'message' => 'Đã xóa ' . $deleted . ' file.'
        ));
    }

    public function revalidateAll()
    {
        if (!$this->canFileOperation('update')) {
            return $this->filePermissionDenied();
        }
        if (!$this->validCsrf()) {
            return $this->json(array('success' => false, 'message' => 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang.'));
        }
        $date = $this->selectedDate();
        if ($date === null) {
            return $this->json(array('success' => false, 'message' => 'Ngày được chọn không hợp lệ.'));
        }
        try {
            $idKhoa = $this->currentUserKhoa();
            $queued = $this->filePeer->markAllForRevalidation($date, $idKhoa);
            $progress = $this->filePeer->getRevalidationProgress($date, false, $this->currentUserKhoa());
        } catch (RevalidationQueueBusyException $exception) {
            return $this->json(array('success' => false, 'message' => 'Hàng đợi quét lại đang được xử lý, vui lòng thử lại.'));
        } catch (Throwable $exception) {
            $this->logRevalidationError('revalidateAll', $exception);
            return $this->json(array('success' => false, 'message' => 'Không thể tạo hàng đợi quét lại. Vui lòng thử lại sau.'));
        }
        return $this->json(array(
            'success' => true,
            'queued' => max(0, $queued),
            'total' => $queued >= 0 ? (int) $queued : $progress['remaining'],
            'progress' => $progress,
            'message' => $queued === -1
                ? 'Hàng đợi quét lại đang được xử lý.'
                : ($queued > 0
                ? 'Đã đưa ' . $queued . ' file vào hàng đợi quét lại.'
                : 'Không có hồ sơ chưa đẩy cổng cần quét lại.')
        ));
    }

    public function processRevalidationBatch()
    {
        if (!$this->canFileOperation('update')) {
            return $this->filePermissionDenied();
        }
        if (!$this->validCsrf()) {
            return $this->json(array('success' => false, 'message' => 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang.'));
        }

        $date = $this->selectedDate();
        if ($date === null) {
            return $this->json(array('success' => false, 'message' => 'Ngày được chọn không hợp lệ.'));
        }
        try {
            $idKhoa = $this->currentUserKhoa();
            $files = $this->filePeer->claimPendingRevalidation(1, $date, $idKhoa);
            $errors = array();
            foreach ($files as $file) {
                try {
                    $this->revalidateQueuedFile($file);
                } catch (XmlImportBusyException $exception) {
                    continue;
                } catch (Throwable $exception) {
                    $this->logRevalidationError('processRevalidationBatch', $exception, $file['id']);
                    $errors[] = $file['ten'] . ': Không thể quét lại hồ sơ. Vui lòng kiểm tra tiến độ sau.';
                }
            }
            $progress = $this->filePeer->getRevalidationProgress($date, false, $this->currentUserKhoa());
            return $this->json(array(
                'success' => true,
                'processed' => count($files),
                'remaining' => $progress['remaining'],
                'progress' => $progress,
                'errors' => $errors
            ));
        } catch (RevalidationQueueBusyException $exception) {
            return $this->json(array('success' => false, 'message' => 'Hàng đợi quét lại đang được xử lý, vui lòng thử lại.'));
        } catch (Throwable $exception) {
            $this->logRevalidationError('processRevalidationBatch', $exception);
            return $this->json(array('success' => false, 'message' => 'Không thể xử lý hàng đợi quét lại. Vui lòng thử lại sau.'));
        }
    }

    public function revalidationProgress()
    {
        $date = $this->selectedDate();
        if ($date === null) return $this->json(array('success' => false, 'message' => 'Ngày được chọn không hợp lệ.'));
        try {
            return $this->json(array('success' => true, 'progress' => $this->filePeer->getRevalidationProgress($date, false, $this->currentUserKhoa())));
        } catch (Throwable $exception) {
            $this->logRevalidationError('revalidationProgress', $exception);
            return $this->json(array('success' => false, 'message' => 'Không thể đọc tiến độ quét lại. Vui lòng thử lại sau.'));
        }
    }

    public function uploadProgress()
    {
        $receiptParam = $this->request->getParameter('receipts', false);
        if ($receiptParam !== false && $receiptParam !== null && $receiptParam !== '') {
            if (!$this->canFileOperation('save')) {
                return $this->filePermissionDenied();
            }
            if (!$this->validCsrf()) {
                return $this->json(array('success' => false, 'message' => 'Phiên làm việc không hợp lệ.'));
            }
            try {
                $ids = is_string($receiptParam) ? json_decode($receiptParam, true) : null;
                if (!is_array($ids) || array_values($ids) !== $ids || count($ids) > HeThongPeer::MAX_IMPORT_LIMIT) {
                    throw new RuntimeException('Danh sách mã theo dõi không hợp lệ.');
                }
                $receipts = new UploadReceiptService($this->fileStorage->storageDirectory());
                $username = $this->currentUploadUsername();
                $khoa = $this->currentUserKhoa();
                $results = array();
                foreach (array_unique($ids, SORT_REGULAR) as $id) {
                    $results[] = $receipts->forUser($id, $username, $khoa);
                }
                return $this->json(array('success' => true, 'results' => $results));
            } catch (Throwable $exception) {
                return $this->json(array('success' => false, 'message' => $exception->getMessage()));
            }
        }
        $raw = $this->request->getParameter('files', false);
        $files = null;
        if ($raw !== false && $raw !== null && trim((string) $raw) !== '') {
            $files = json_decode((string) $raw, true);
            if (!is_array($files)) {
                return $this->json(array('success' => false, 'message' => 'Danh sách file không hợp lệ.'));
            }
        }
        try {
            $period = $this->selectedPeriod();
            $date = $this->selectedDate($period);
            if ($date === null) {
                return $this->json(array('success' => false, 'message' => 'Ngày được chọn không hợp lệ.'));
            }
            $remaining = $files !== null
                ? $this->filePeer->countQueuedUploadFilesForKhoa($files, $this->currentUserKhoa())
                : $this->filePeer->countActiveQueuedUploadFiles($date, $period);
            if ($files === null) {
                return $this->json(array(
                    'success' => true,
                    'remaining' => $remaining,
                    'data_version' => $this->filePeer->getFileDataVersion(),
                    'statistics' => array('processing' => $remaining)
                ));
            }
            $statistics = $this->filePeer->getRevalidationProgress($date, false, $this->currentUserKhoa(), $period);
            $statistics['processing'] = $remaining;
            $statistics['total'] = (isset($statistics['total']) ? (int) $statistics['total'] : 0) + $remaining;
            return $this->json(array(
                'success' => true, 'remaining' => $remaining,
                'data_version' => $this->filePeer->getFileDataVersion(),
                'statistics' => $statistics
            ));
        } catch (RuntimeException $exception) {
            return $this->json(array('success' => false, 'message' => $exception->getMessage()));
        }
    }

    public function revalidationStream()
    {
        $date = $this->selectedDate();
        if ($date === null) return $this->json(array('success' => false, 'message' => 'Ngày không hợp lệ.'));
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        @ini_set('zlib.output_compression', '0');
        if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-store');
        header('X-Accel-Buffering: no');
        // Older SSE clients receive a snapshot and can reconnect without occupying a PHP worker.
        echo "retry: 2500\n";
        try {
            $progress = $this->filePeer->getRevalidationProgress($date, false, $this->currentUserKhoa());
            echo "event: progress\n";
            echo 'data: ' . json_encode(array('success' => true, 'progress' => $progress), JSON_UNESCAPED_UNICODE) . "\n\n";
        } catch (Throwable $exception) {
            $this->logRevalidationError('revalidationStream', $exception);
            echo "event: error\n";
            echo 'data: ' . json_encode(array('success' => false, 'message' => 'Không thể đọc tiến độ quét lại. Vui lòng thử lại sau.'), JSON_UNESCAPED_UNICODE) . "\n\n";
        }
        exit;
    }

    private function logRevalidationError($operation, Throwable $exception, $fileId = null)
    {
        // Exception messages and trace arguments can contain patient data or SQL values.
        error_log('Revalidation ' . $operation
            . ($fileId !== null ? ' file_id=' . (int) $fileId : '')
            . ': ' . get_class($exception) . ' (' . $exception->getCode() . ')'
            . ' at ' . $exception->getFile() . ':' . $exception->getLine());
    }

    private function revalidateQueuedFile(array $file)
    {
        return XmlFileRevalidationService::run(
            $this->filePeer, $this->fileStorage, $file, $this->createValidationCallback(), $this->currentUsername()
        );
    }

    private function deleteFiles(array $ids)
    {
        $moves = array();
        $deletedPaths = array();
        $locks = array();
        try {
            $files = array();
            $khoa = $this->currentUserKhoa();
            foreach (array_unique(array_map('intval', $ids)) as $id) {
                $file = $this->filePeer->getById((int) $id, false, $khoa);
                if ($file === false) {
                    continue;
                }
                $locks[] = $this->filePeer->acquireImportLock($file['ma_lk']);
                $current = $this->filePeer->getById((int) $id, false, $khoa);
                if (!$current || $current['file_path'] !== $file['file_path']
                    || $current['processing_status'] === 'revalidating') {
                    throw new XmlImportBusyException('Hồ sơ đang xử lý hoặc vừa được cập nhật.');
                }
                $file = $current;
                if (!empty($file['da_day_cong'])) {
                    throw new RuntimeException('File đã đẩy cổng chỉ được xem, không thể xóa.');
                }
                $files[] = $file;
            }

            foreach ($files as $file) {
                try {
                    $source = $this->resolveStoredFilePath($file['file_path']);
                    $deleteOutputPath = !empty($file['id_khoa'])
                        ? $this->filePeer->getKhoaOutputPath($file['id_khoa'])
                        : null;
                    $move = $this->fileStorage->moveToDeleted($source, $deleteOutputPath);
                    $moves[] = $move;
                    $deletedPaths[(int) $file['id']] = $this->fileStorage->relativeToProject($move['destination']);
                } catch (RuntimeException $ignored) {
                    // A missing physical file must not prevent removal of a stale DB row.
                }
            }
            $deleted = $this->filePeer->deleteMany(
                array_column($files, 'id'),
                isset($_SESSION['sUserName']) ? (string) $_SESSION['sUserName'] : null,
                $deletedPaths
            );
            return $deleted;
        } catch (Throwable $exception) {
            foreach (array_reverse($moves) as $move) {
                if (is_file($move['destination']) && !file_exists($move['source'])) {
                    @rename($move['destination'], $move['source']);
                }
                if ($move['error_destination'] !== null && is_file($move['error_destination'])) {
                    @rename($move['error_destination'], $move['error_source']);
                }
            }
            throw $exception;
        } finally {
            foreach (array_reverse($locks) as $lock) $this->filePeer->releaseImportLock($lock);
        }
    }

    private function safeFileName($fileName)
    {
        $fileName = trim((string) $fileName);
        if ($fileName === '' || $fileName !== basename($fileName) || strlen($fileName) > 180) {
            return false;
        }
        if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N} _.()-]*\.xml$/iu', $fileName)) {
            return false;
        }
        return $fileName;
    }

    private function createValidationCallback()
    {
        $rulePeer = new XmlValidationRulePeer();
        $apiService = new ApiValidationService(new ApiValidationConfigPeer());
        $tableLookupService = new TableLookupService();
        return function (array $decodedContent) use ($rulePeer, $apiService, $tableLookupService) {
            return XmlRulesValidator::validate(
                $decodedContent,
                $rulePeer->getRulesForValidation(),
                $apiService,
                $tableLookupService
            );
        };
    }

    private function resolveStoredFilePath($filePath)
    {
        return $this->fileStorage->resolveStoredFilePath($filePath);
    }

    // ---------------------------------------------------------------------
    // Helper dùng chung cho session, request và response
    // ---------------------------------------------------------------------

    private function currentUsername()
    {
        return !empty($_SESSION['sUserName']) ? (string) $_SESSION['sUserName'] : '';
    }

    private function currentUploadUsername()
    {
        $username = $this->currentUsername();
        return $username !== ''
            ? $username
            : (isset($_SESSION['username']) ? (string) $_SESSION['username'] : '');
    }

    private function currentUserKhoa()
    {
        return $this->filePeer->getCurrentUserKhoa($this->currentUsername());
    }

    private function canFileOperation($operation)
    {
        return !empty($_SESSION['sUserLogin'])
            && $this->request->checkRoles('file', $operation, 'file,save,update,delete');
    }

    private function filePermissionDenied()
    {
        http_response_code(403);
        return $this->json(array('success' => false, 'message' => 'Bạn không có quyền thực hiện chức năng này.'));
    }

    private function validCsrf()
    {
        $token = $this->request->getParameter('csrf_token', false);
        return !empty($_SESSION['xml_file_csrf']) && is_string($token)
            && hash_equals($_SESSION['xml_file_csrf'], $token);
    }

    private function selectedPeriod()
    {
        $period = $this->request->getParameter('period', false);
        return $period === '' ? 'day' : $period;
    }

    private function selectedDate($period = 'day')
    {
        if (!in_array($period, array('day', 'month'), true)) return null;
        $value = $this->request->getParameter('date', false);
        if (!is_string($value)) return null;
        $value = trim($value);
        $format = $period === 'month' ? 'Y-m' : 'Y-m-d';
        $date = DateTime::createFromFormat('!' . $format, $value);
        if (!$date || $date->format($format) !== $value) return null;
        if ($period === 'month' && $value > date('Y-m')) return null;
        return $value;
    }

    private function uploadErrorMessage($code)
    {
        if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
            return 'File vượt quá dung lượng cho phép.';
        }
        if ($code === UPLOAD_ERR_NO_FILE) {
            return 'Vui lòng chọn file XML.';
        }
        return 'Tải file thất bại (mã lỗi ' . (int) $code . ').';
    }

    private function json($data)
    {
        return $this->request->json_response(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
