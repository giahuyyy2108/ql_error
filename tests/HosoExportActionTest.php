<?php

// Chạy: C:\xampp\php\php.exe tests/HosoExportActionTest.php (không cần CSDL).
require_once dirname(__DIR__) . '/web_src/admin/hosoAction.php';

class ExportRequestStub
{
    public $params;
    public function __construct(array $params) { $this->params = $params; }
    public function getParameter($name, $unused = false) { return isset($this->params[$name]) ? $this->params[$name] : null; }
    public function json_response($json) { return $json; }
}

class ExportPeerStub
{
    public $calls = array();
    public function getCurrentUserKhoa($username) { return $username === 'nhanvien' ? 'K01' : null; }
    public function getListPage($date, $search, $page, $khoa, $hoso, $version, $period)
    {
        $this->calls[] = array('page', $date, $khoa, $search, $period);
        return array('draw' => $page['draw'], 'data' => array(), 'recordsFiltered' => 0);
    }
    public function getHosoExportErrorsByKhoa($date, $khoa, $period)
    {
        $this->calls[] = array('errors', $date, $khoa, $period);
        return array(array('error' => 'Sai mã', 'total' => 2));
    }
    public function getListByKhoa($date, $khoa, $search, $period)
    {
        $this->calls[] = array('files', $date, $khoa, $search, $period);
        return array(array('ma_bn' => '00012'));
    }
}

function checkExportAction($condition, $message)
{
    if (!$condition) throw new RuntimeException($message);
}

$_SESSION['sUserName'] = 'nhanvien';
$_SESSION['hoso_csrf'] = 'test-csrf-token';
$peer = new ExportPeerStub();
$request = new ExportRequestStub(array(
    'date' => '2026-11', 'period' => 'month', 'csrf_token' => 'test-csrf-token',
    'id_khoa' => 'KHOA_KHAC', 'search' => 'khong-ap-dung'
));
$action = (new ReflectionClass('hosoAction'))->newInstanceWithoutConstructor();
foreach (array('request' => $request, 'filePeer' => $peer) as $name => $value) {
    $property = new ReflectionProperty('hosoAction', $name);
    $property->setAccessible(true);
    $property->setValue($action, $value);
}

$result = json_decode($action->getExportData(), true);
checkExportAction($result['success'] === true && count($result['data']) === 1
    && count($result['errors']) === 1, 'Tháng phải trả về lỗi và hồ sơ để tính tổng theo ngày.');
checkExportAction($peer->calls === array(
    array('errors', '2026-11', 'K01', 'month'),
    array('files', '2026-11', 'K01', '', 'month')
), 'Xuất tháng phải lấy dữ liệu đúng khoa và tháng, bỏ qua từ khóa từ client.');

$request->params['period'] = 'day';
$request->params['date'] = '2026-11-02';
$result = json_decode($action->getExportData(), true);
checkExportAction(count($result['data']) === 1 && count($result['errors']) === 1,
    'Xuất ngày phải gồm hồ sơ và lỗi chi tiết.');
checkExportAction($peer->calls[2] === array('errors', '2026-11-02', 'K01', 'day')
    && $peer->calls[3] === array('files', '2026-11-02', 'K01', '', 'day'),
    'Xuất ngày phải truy vấn đúng khoa và ngày, bỏ qua tìm kiếm.');

$request->params['period'] = 'year';
$result = json_decode($action->getExportData(), true);
checkExportAction($result['success'] === false && count($peer->calls) === 4,
    'Phải từ chối period không hỗ trợ.');

$request->params['csrf_token'] = 'sai-token';
$result = json_decode($action->getExportData(), true);
checkExportAction($result['success'] === false && count($peer->calls) === 4,
    'Thiếu CSRF nhưng vẫn truy vấn xuất Excel.');

echo "PASS HosoExportActionTest (theo ngày/tháng, đúng khoa, CSRF)\n";

$request->params = array('draw' => '1', 'date' => '2024-02', 'period' => 'month', 'search' => '');
$result = json_decode($action->getData(), true);
checkExportAction($result['draw'] === 1 && $peer->calls[4] === array('page', '2024-02', 'K01', '', 'month'),
    'Danh sách tháng phải chuyển đúng phạm vi đến truy vấn phân trang.');
$request->params['date'] = '2024-13';
$result = json_decode($action->getData(), true);
checkExportAction(isset($result['error']) && count($peer->calls) === 5, 'Từ chối tháng không hợp lệ.');
$request->params['date'] = '2024-02-29';
unset($request->params['period']);
$result = json_decode($action->getData(), true);
checkExportAction($peer->calls[5] === array('page', '2024-02-29', 'K01', '', 'day'), 'Giữ mặc định theo ngày.');
echo "PASS HosoListPeriodAction (monthly, invalid month, default day)\n";

$request->params = array('draw' => '2', 'date' => date('Y-m'), 'period' => 'month', 'search' => '');
$result = json_decode($action->getData(), true);
checkExportAction(!isset($result['error']) && $peer->calls[6] === array('page', date('Y-m'), 'K01', '', 'month'),
    'Phải cho phép chọn tháng hiện tại.');
$request->params['date'] = date('Y-m', strtotime('first day of next month'));
$result = json_decode($action->getData(), true);
checkExportAction(isset($result['error']) && count($peer->calls) === 7, 'Phải từ chối lọc tháng tương lai.');
$request->params['csrf_token'] = 'test-csrf-token';
$result = json_decode($action->getExportData(), true);
checkExportAction($result['success'] === false && count($peer->calls) === 7, 'Phải từ chối xuất tháng tương lai.');
$request->params['date'] = date('Y-m');
$result = json_decode($action->getExportData(), true);
checkExportAction($result['success'] === true && count($peer->calls) === 9, 'Phải cho phép xuất tháng hiện tại.');
echo "PASS HosoMonthLimit (current and future month)\n";
