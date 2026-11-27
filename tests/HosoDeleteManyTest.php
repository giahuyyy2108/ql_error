<?php

require_once dirname(__DIR__) . '/web_src/admin/hosoAction.php';

class HosoDeleteRequestStub
{
    public $params = array();
    public function getParameter($key, $unused = false) { return $this->params[$key] ?? null; }
    public function json_response($json) { return $json; }
}

class HosoDeletePeerStub
{
    public $reads = array();
    public $deleted = array();
    public $released = array();
    public function getCurrentUserKhoa($username) { return 'K01'; }
    public function getByIdForKhoa($id, $khoa)
    {
        $this->reads[] = array($id, $khoa);
        if ($id === 2) return false;
        return array('ma_lk' => 'test-' . $id, 'file_path' => 'test-' . $id . '.xml',
            'processing_status' => $id === 4 ? 'revalidating' : 'processed',
            'da_day_cong' => $id === 3 ? 1 : 0, 'update_at' => '2026-11-10 08:00:00', 'id_khoa' => 'K01');
    }
    public function acquireImportLock($key) { return $key; }
    public function releaseImportLock($key) { $this->released[] = $key; }
    public function getKhoaOutputPath($khoa) { return 'mock'; }
    public function deleteOneForKhoaDate($id, $date, $khoa, $username, $path)
    {
        $this->deleted[] = array($id, $date, $khoa, $username, $path);
        return true;
    }
}

class HosoDeleteStorageStub
{
    public function resolveStoredFilePath($path) { return $path; }
    public function moveToDeleted($source, $output) { return array('destination' => 'deleted/' . $source); }
    public function relativeToProject($path) { return $path; }
}

function checkHosoDelete($condition, $message)
{
    if (!$condition) throw new RuntimeException($message);
}

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION['sUserName'] = 'tester';
$_SESSION['hoso_csrf'] = 'test-token';
$request = new HosoDeleteRequestStub();
$peer = new HosoDeletePeerStub();
$action = (new ReflectionClass('hosoAction'))->newInstanceWithoutConstructor();
foreach (array('request' => $request, 'filePeer' => $peer, 'storage' => new HosoDeleteStorageStub()) as $name => $value) {
    $property = new ReflectionProperty('hosoAction', $name);
    $property->setAccessible(true);
    $property->setValue($action, $value);
}

$items = array();
for ($id = 1; $id <= 6; $id++) {
    $items[] = array('id' => $id, 'date' => $id === 5 ? '2026-11-11' : '2026-11-10');
}
$request->params = array('csrf_token' => 'wrong-token', 'items' => json_encode($items));
checkHosoDelete(!json_decode($action->deleteMany(), true)['success'] && !$peer->reads, 'CSRF rejected');
$request->params['csrf_token'] = 'test-token';
$_SERVER['REQUEST_METHOD'] = 'GET';
checkHosoDelete(!json_decode($action->deleteMany(), true)['success'] && !$peer->reads, 'GET rejected');
$_SERVER['REQUEST_METHOD'] = 'POST';
foreach (array(array_merge($items, array($items[0])), array_merge($items, array(array('id' => 7, 'date' => '2026-02-30'))), array_fill(0, 101, $items[0])) as $invalid) {
    $request->params['items'] = json_encode($invalid);
    checkHosoDelete(!json_decode($action->deleteMany(), true)['success'] && !$peer->reads, 'Invalid entire batch rejected before delete');
}
$request->params['items'] = json_encode($items);
$request->params['id_khoa'] = 'K02';
$result = json_decode($action->deleteMany(), true);
checkHosoDelete($result['success'] && $result['deleted'] === 2 && $result['failed'] === array(2, 3, 4, 5), 'Partial result: other department, pushed, busy, stale date');
checkHosoDelete($peer->deleted === array(
    array(1, '2026-11-10', 'K01', 'tester', 'deleted/test-1.xml'),
    array(6, '2026-11-10', 'K01', 'tester', 'deleted/test-6.xml')
), 'Only eligible explicit IDs deleted, with session scope and audit data');
checkHosoDelete(count($peer->released) === 5, 'Locks released on every acquired record');

$orderMethod = new ReflectionMethod('FilePeer', 'listPageOrder');
$orderMethod->setAccessible(true);
$filePeer = (new ReflectionClass('FilePeer'))->newInstanceWithoutConstructor();
$order = $orderMethod->invoke($filePeer, array(array('column' => 0, 'dir' => 'asc'), array('column' => 2, 'dir' => 'desc'), array('column' => 4, 'dir' => 'asc'), array('column' => 10, 'dir' => 'asc'), array('column' => 11, 'dir' => 'asc')), true);
checkHosoDelete($order === array('ma_bn' => 'desc', 'ngay_sinh' => 'asc', 'total_amount' => 'asc'), 'Hoso sorting matches visible columns without address');
echo "PASS HosoDeleteManyTest (POST, CSRF, batch validation, scope, partial success, sorting)\n";
