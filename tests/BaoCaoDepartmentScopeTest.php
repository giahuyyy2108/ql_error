<?php

require_once dirname(__DIR__) . '/web_src/admin/baocaoAction.php';

class ReportScopeRequestStub extends Request
{
    public function json_response($json) { return $json; }
}

class ReportScopePeerStub
{
    public $assignedKhoa = 'K01';
    public $calls = array();

    public function getCurrentUserKhoa($username) { return $this->assignedKhoa; }
    public function getKhoaByCode($code) { return array('ma' => $code, 'ten' => 'Khoa ' . $code); }
    public function getKhoaOptions() { return array(array('id' => 'K02', 'ten' => 'Khoa K02')); }

    public function __call($name, $args)
    {
        $this->calls[] = array($name, $args[2]);
        return array('success' => true);
    }
}

function checkReportScope($condition, $message)
{
    if (!$condition) throw new RuntimeException($message);
}

define('_DEFAULT_URL_', '/ql_error/');
define('_DEFAULT_VERSION_JS_CSS_', 'test');
$request = new ReportScopeRequestStub();
$peer = new ReportScopePeerStub();
$action = (new ReflectionClass('baocaoAction'))->newInstanceWithoutConstructor();
foreach (array('request' => $request, 'filePeer' => $peer) as $name => $value) {
    (new ReflectionProperty('baocaoAction', $name))->setValue($action, $value);
}

$_SESSION = array('sUserName' => 'test-user', 'AdminType' => 0);
$periods = array(
    array('period' => 'day', 'date' => '2026-11-26'),
    array('period' => 'month', 'date' => '2026-11'),
    array('period' => 'range', 'from_date' => '2026-11-01', 'to_date' => '2026-11-26')
);
$count = 0;
foreach (array(0, 1) as $adminType) {
    $_SESSION['AdminType'] = $adminType;
    foreach ($periods as $period) {
        foreach (array('', 'chart_only', 'files_page', 'chart', 'file_detail', 'file_audit') as $mode) {
            foreach (array('hospital', 'khoa', '') as $scope) {
                $_GET = $period + array('mode' => $mode, 'report_scope' => $scope, 'report_khoa' => 'K02', 'id' => '5');
                $peer->calls = array();
                $result = json_decode($action->getErrorReport(), true);
                checkReportScope($result['success'] && count($peer->calls) > 0, 'Report failed');
                foreach ($peer->calls as $call) {
                    checkReportScope($call[1] === 'K01', 'Report query escaped assigned department');
                }
                if ($mode === 'file_audit') {
                    checkReportScope($peer->calls[0][0] === 'getReportFileAuditLogs', 'Report audit must use scoped audit query');
                }
                $count++;
            }
        }
    }
}

$action->index();
ob_start();
include dirname(__DIR__) . '/www/baocao/index.php';
$html = ob_get_clean();
checkReportScope(substr_count($html, 'disabled data-report-locked="1"') === 2, 'Both selectors must be locked');
checkReportScope(strpos($html, 'value="K01" selected') !== false, 'Assigned department must be selected');
checkReportScope(strpos($html, 'value="hospital"') === false && strpos($html, 'value="K02"') === false, 'Other scopes must be hidden');

$peer->assignedKhoa = null;
foreach (array('hospital' => null, 'khoa' => 'K02') as $scope => $expected) {
    $_GET = $periods[0] + array('report_scope' => $scope, 'report_khoa' => 'K02');
    $peer->calls = array();
    $result = json_decode($action->getErrorReport(), true);
    checkReportScope($result['success'] && count($peer->calls) > 0, 'Unassigned report failed');
    foreach ($peer->calls as $call) {
        checkReportScope($call[1] === $expected, 'Unassigned report scope changed');
    }
    $count++;
}
$action->index();
ob_start();
include dirname(__DIR__) . '/www/baocao/index.php';
$html = ob_get_clean();
checkReportScope(strpos($html, 'value="hospital"') !== false && strpos($html, 'value="K02"') !== false, 'Unassigned account must retain scope choices');
checkReportScope(strpos($html, 'data-report-locked') === false, 'Unassigned selectors must remain editable');

echo "PASS BaoCaoDepartmentScopeTest ($count API scenarios, assigned/unassigned views)\n";
