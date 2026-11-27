<?php

require_once dirname(__DIR__) . '/web_src/admin/fileAction.php';

class FilePermissionParameterReached extends RuntimeException {}

class FilePermissionRequestStub extends Request
{
    public $parameters = array();

    public function getParameter($key, $checkSQL = true)
    {
        if (array_key_exists($key, $this->parameters)) {
            return $this->parameters[$key];
        }
        throw new FilePermissionParameterReached($key);
    }

    public function json_response($json)
    {
        return json_decode($json, true);
    }
}

class FilePermissionPeerStub
{
    public $khoa = 'K01';
    public function getCurrentUserKhoa($username) { return $this->khoa; }
    public function getKhoaOptions() { return array(); }
    public function getPortalHistoryKhoaOptions() { return array(); }
    public function getPortalHistoryPage($date, $period, $search, $idKhoa, $page, $pageSize, $beforeId) {
        return array('data' => array(), 'scope' => $idKhoa, 'period' => $period);
    }
}

class FilePermissionSystemPeerStub
{
    public function getImportLimit() { return 50; }
}

class RevalidationErrorPeerStub extends FilePermissionPeerStub
{
    public $exception;
    public $files = array();

    public function markAllForRevalidation($date, $idKhoa) { throw $this->exception; }
    public function claimPendingRevalidation($limit, $date, $idKhoa)
    {
        if ($this->exception !== null) throw $this->exception;
        return $this->files;
    }
    public function getRevalidationProgress($date, $warnings, $idKhoa)
    {
        if ($this->exception !== null) throw $this->exception;
        return array('remaining' => 1);
    }
}

function assertFilePermission($condition, $message)
{
    if (!$condition) throw new RuntimeException($message);
}

define('_DEFAULT_URL_', '/ql_error/');
define('_DEFAULT_VERSION_JS_CSS_', 'test');
$request = new FilePermissionRequestStub();
$reflection = new ReflectionClass('fileAction');
$action = $reflection->newInstanceWithoutConstructor();
foreach (array('request' => $request, 'filePeer' => new FilePermissionPeerStub(), 'systemPeer' => new FilePermissionSystemPeerStub()) as $name => $value) {
    $property = $reflection->getProperty($name);
    $property->setAccessible(true);
    $property->setValue($action, $value);
}

$writes = array('upload' => 'save', 'beginUploadBatch' => 'save', 'pushPortal' => 'update', 'revalidateAll' => 'update',
    'processRevalidationBatch' => 'update', 'delete' => 'delete', 'deleteMany' => 'delete');
$scenarios = array(
    array(true, 0, array('hoso'), false, array()),
    array(true, 0, array('file.save', 'file.update', 'file.delete'), false, array()),
    array(true, 0, array('file'), true, array()),
    array(true, 0, array('file', 'file.save'), true, array('save')),
    array(true, 0, array('FILE', 'FILE.UPDATE'), true, array('update')),
    array(true, 0, array('file', 'file.delete'), true, array('delete')),
    array(true, 0, array('file', 'file.save', 'file.update', 'file.delete'), true, array('save', 'update', 'delete')),
    array(true, 1, array(), true, array('save', 'update', 'delete')),
    array(false, 1, array('file'), false, array())
);

foreach ($scenarios as $i => $scenario) {
    list($login, $admin, $roles, $module, $operations) = $scenario;
    $_SESSION = array('sUserLogin' => $login, 'AdminType' => $admin, 'quyen' => $roles,
        'sUserName' => 'file-test');

    foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->isConstructor()) continue;
        foreach (array($method->name, strtoupper($method->name)) as $methodName) {
            assertFilePermission($request->checkRoles('FILE', $methodName, fileAction::$listRole) === $module,
                'Router module permission, scenario ' . $i . ': ' . $methodName);
        }
    }

    foreach ($writes as $method => $operation) {
        $allowed = in_array($operation, $operations, true);
        http_response_code(200);
        try {
            $result = $action->{strtoupper($method)}();
            assertFilePermission(!$allowed && http_response_code() === 403 && $result['success'] === false,
                'Write should be denied before reading parameters: ' . $method . ', scenario ' . $i);
        } catch (FilePermissionParameterReached $exception) {
            assertFilePermission($allowed, 'Unauthorized write reached parameters: ' . $method . ', scenario ' . $i);
        }
    }

    if (!$module) continue;
    $action->index();
    ob_start();
    require dirname(__DIR__) . '/www/file/index.php';
    $html = ob_get_clean();
    $controls = array('btn-open-upload' => 'save', 'file-upload-modal' => 'save',
        'btn-push-portal' => 'update', 'btn-revalidate-all' => 'update', 'modal-push-warning' => 'update',
        'btn-delete-selected' => 'delete', 'modal-delete-xml' => 'delete');
    foreach ($controls as $id => $operation) {
        assertFilePermission((strpos($html, 'id="' . $id . '"') !== false) === in_array($operation, $operations, true),
            'Incorrect control visibility: ' . $id . ', scenario ' . $i);
    }
    assertFilePermission(strpos($html, 'id="btn-download-view-file"') !== false, 'Read-only download control missing');
    assertFilePermission((strpos($html, 'id="select-all-files"') !== false)
        === (in_array('update', $operations, true) || in_array('delete', $operations, true)), 'Selection control visibility');
}

// Receipt polling for the shared file processing popup must be scoped to the uploader.
$_SESSION = array('sUserLogin' => true, 'AdminType' => 0, 'quyen' => array('file', 'file.save'),
    'sUserName' => 'file-test', 'xml_file_csrf' => str_repeat('a', 64));
$receiptRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'file_receipt_' . bin2hex(random_bytes(8));
$storageProperty = $reflection->getProperty('fileStorage');
$storageProperty->setAccessible(true);
$storageProperty->setValue($action, new FileStorageService(null, $receiptRoot));
$receipts = new UploadReceiptService($receiptRoot);
try {
    $ids = array();
    foreach (array('passed', 'error', 'failed') as $status) {
        $id = $receipts->begin($status . '.xml', 'K01', 'file-test');
        $receipts->update($id, $status, 'Result ' . $status);
        $ids[] = $id;
    }
    $request->parameters = array('receipts' => json_encode($ids), 'csrf_token' => $_SESSION['xml_file_csrf']);
    $result = $action->uploadProgress();
    assertFilePermission($result['success'] && array_column($result['results'], 'status') === array('passed', 'error', 'failed')
        && $result['results'][2]['message'] === 'Result failed', 'Incorrect upload receipt results');
    foreach (array(array('K01', 'other-user'), array('K02', 'file-test')) as $scope) {
        $foreign = $receipts->begin('foreign-' . $scope[0] . '.xml', $scope[0], $scope[1]);
        $request->parameters['receipts'] = json_encode(array($foreign));
        assertFilePermission(!$action->uploadProgress()['success'], 'Receipt scope must be enforced');
    }
    $request->parameters['receipts'] = json_encode($ids);
    $request->parameters['csrf_token'] = 'invalid';
    assertFilePermission(!$action->uploadProgress()['success'], 'Receipt polling must enforce CSRF');
    $_SESSION['quyen'] = array('file');
    $request->parameters['csrf_token'] = $_SESSION['xml_file_csrf'];
    assertFilePermission(!$action->uploadProgress()['success'] && http_response_code() === 403, 'Receipt polling must require save permission');
} finally {
    foreach (glob($receiptRoot . '/.upload-results/*') ?: array() as $path) @unlink($path);
    @rmdir($receiptRoot . '/.upload-results');
    @rmdir($receiptRoot);
}

$_SESSION = array('sUserLogin' => true, 'AdminType' => 0,
    'quyen' => array('file', 'file.update'), 'sUserName' => 'file-test',
    'xml_file_csrf' => str_repeat('a', 64));
foreach (array(null, '', str_repeat('b', 64), array('invalid')) as $token) {
    $request->parameters = array('csrf_token' => $token);
    http_response_code(200);
    $result = $action->pushPortal();
    assertFilePermission(http_response_code() === 403 && $result['success'] === false,
        'Portal push must reject missing or invalid CSRF before reading IDs');
}
$request->parameters = array('csrf_token' => $_SESSION['xml_file_csrf'], 'ids' => '[]');
foreach (array('', '1') as $confirmation) {
    $request->parameters['confirm_warning'] = $confirmation;
    http_response_code(200);
    $result = $action->pushPortal();
    assertFilePermission(http_response_code() === 200 && $result['success'] === false,
        'Valid CSRF should reach empty-selection validation without pushing files');
}
$_SESSION['quyen'] = array('file');
http_response_code(200);
$result = $action->pushPortal();
assertFilePermission(http_response_code() === 403 && $result['success'] === false,
    'Valid CSRF must not grant portal push permission');
$_SESSION['quyen'] = array('file', 'file.update');
unset($_SESSION['xml_file_csrf']);
http_response_code(200);
$result = $action->pushPortal();
assertFilePermission(http_response_code() === 403 && $result['success'] === false,
    'Portal push must reject expired CSRF session');

$_SESSION['xml_file_csrf'] = str_repeat('a', 64);
$historyPeer = new FilePermissionPeerStub();
$peerProperty = $reflection->getProperty('filePeer');
$peerProperty->setAccessible(true);
$peerProperty->setValue($action, $historyPeer);
$request->parameters = array('period' => 'month', 'date' => '2026-11', 'search' => '', 'khoa' => 'K02', 'before_id' => '', 'page' => '1', 'page_size' => '50');
$result = $action->getCongHosoData();
assertFilePermission($result['scope'] === 'K01', 'History request cannot override assigned department');
$historyPeer->khoa = null;
$result = $action->getCongHosoData();
assertFilePermission($result['scope'] === 'K02' && $result['period'] === 'month', 'Global account can choose a department');
$request->parameters['khoa'] = '';
assertFilePermission($action->getCongHosoData()['scope'] === null, 'Global account can view all departments');
$request->parameters['date'] = '2026-13';
assertFilePermission(isset($action->getCongHosoData()['error']), 'Invalid month rejected');
$request->parameters['date'] = '2026-11';
$request->parameters['search'] = array('invalid');
assertFilePermission(isset($action->getCongHosoData()['error']), 'Non-scalar history filter rejected');
$request->parameters = array('csrf_token' => $_SESSION['xml_file_csrf'], 'date' => '2026-11-26');
$errorPeer = new RevalidationErrorPeerStub();
$peerProperty = $reflection->getProperty('filePeer');
$peerProperty->setAccessible(true);
$peerProperty->setValue($action, $errorPeer);
$log = tempnam(sys_get_temp_dir(), 'revalidation-test-');
$previousLog = ini_get('error_log');
ini_set('error_log', $log);
try {
    $marker = 'PRIVATE_SQL_PATH_TEST';
    $errorPeer->exception = new RuntimeException($marker, 1234);
    foreach (array('revalidateAll', 'processRevalidationBatch', 'revalidationProgress') as $method) {
        $result = $action->$method();
        assertFilePermission($result['success'] === false && strpos($result['message'], $marker) === false,
            'Revalidation endpoint must hide internal exception: ' . $method);
    }
    $errorPeer->exception = new RevalidationQueueBusyException($marker);
    foreach (array('revalidateAll', 'processRevalidationBatch') as $method) {
        $result = $action->$method();
        assertFilePermission($result['success'] === false && $result['message'] === 'Hàng đợi quét lại đang được xử lý, vui lòng thử lại.',
            'Queue contention keeps a useful public message');
    }
    $errorPeer->exception = null;
    $errorPeer->files = array(new ArrayObject(array('id' => 999, 'ten' => 'test.xml')));
    $result = $action->processRevalidationBatch();
    assertFilePermission($result['success'] === true && count($result['errors']) === 1
        && $result['errors'][0] === 'test.xml: Không thể quét lại hồ sơ. Vui lòng kiểm tra tiến độ sau.',
        'Batch item failure uses a safe public message');
    $logged = file_get_contents($log);
    assertFilePermission(strpos($logged, 'Revalidation revalidateAll: RuntimeException (1234)') !== false
        && strpos($logged, 'Revalidation processRevalidationBatch file_id=999: TypeError') !== false
        && strpos($logged, $marker) === false, 'Technical log records context without sensitive exception text');
} finally {
    ini_set('error_log', $previousLog);
    unlink($log);
}

echo "PASS FilePermissionTest (router, write permissions, rendered controls, portal CSRF)\n";
