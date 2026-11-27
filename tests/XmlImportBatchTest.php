<?php

require_once dirname(__DIR__) . '/web_src/common/XmlImportBatch.php';

function assertImportBatch($condition, $message)
{
    if (!$condition) throw new RuntimeException($message);
}

function assertImportRejected($scope, $token)
{
    try {
        XmlImportBatch::consume($scope, $token);
    } catch (RuntimeException $e) {
        return;
    }
    throw new RuntimeException('Invalid batch was accepted');
}

foreach (array(0, -1, 501, '2.5', true, array(1), '') as $invalid) {
    assertImportBatch(HeThongPeer::validateImportLimit($invalid) === false, 'Invalid limit accepted');
}
assertImportBatch(HeThongPeer::validateImportLimit('500') === 500, 'Maximum limit rejected');
$_SESSION = array('sUserName' => 'test_user');
assertImportBatch(!XmlImportBatch::begin('hoso', 3, 2)['success'], 'Oversized batch accepted');
assertImportBatch(!XmlImportBatch::begin('file', 501, 500)['success'], 'Configured maximum ignored');
$unlimited = XmlImportBatch::begin('file', 1001, null);
assertImportBatch($unlimited['success'] && $unlimited['limit'] === null, 'Unrestricted batch rejected');
for ($i = 0; $i < 1001; $i++) XmlImportBatch::consume('file', $unlimited['batch_token']);
assertImportRejected('file', $unlimited['batch_token']);
foreach (array(0, -1, '2.5', true, array(1), '') as $invalid) {
    assertImportBatch(!XmlImportBatch::begin('file', $invalid, null)['success'], 'Invalid unlimited count accepted');
}
$first = XmlImportBatch::begin('hoso', 2, 2)['batch_token'];
$second = XmlImportBatch::begin('hoso', 1, 2)['batch_token'];
assertImportRejected('file', $first);
assertImportRejected('hoso', array($first));
$_SESSION['sUserName'] = 'other_user';
assertImportRejected('hoso', $first);
$_SESSION['sUserName'] = 'test_user';
XmlImportBatch::consume('hoso', $first);
XmlImportBatch::consume('hoso', $second);
XmlImportBatch::consume('hoso', $first);
assertImportRejected('hoso', $first);
assertImportRejected('hoso', $second);
$expired = XmlImportBatch::begin('file', 1, 1)['batch_token'];
$_SESSION['xml_import_batch']['file'][$expired]['expires'] = time() - 1;
assertImportRejected('file', $expired);
echo "PASS XmlImportBatchTest\n";
