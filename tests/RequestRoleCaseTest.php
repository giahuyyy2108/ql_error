<?php

require_once dirname(__DIR__) . '/web_src/common/Request.php';

$request = new Request();
$listRole = 'user,saveUser,deleteUser,phanquyen,lock';

function assertRoleCase($actual, $expected, $message)
{
    if ($actual !== $expected) {
        throw new RuntimeException($message);
    }
}

$_SESSION = array('sUserLogin' => true, 'AdminType' => 0, 'quyen' => array('hoso'));
foreach (array('user', 'USER', 'UsEr') as $class) {
    assertRoleCase($request->checkRoles($class, 'index', $listRole), false, 'Module permission bypass: ' . $class);
    assertRoleCase($request->checkRoles($class, 'DELETEUSER', $listRole), false, 'Action permission bypass: ' . $class);
}

$_SESSION['quyen'] = array('user');
foreach (array('deleteUser', 'DELETEUSER', 'DeLeTeUsEr') as $method) {
    assertRoleCase($request->checkRoles('USER', $method, $listRole), false, 'Missing action permission: ' . $method);
}
assertRoleCase($request->checkRoles('USER', 'INDEX', $listRole), true, 'Authorized module');
assertRoleCase($request->checkRoles('USER', 'getList', $listRole), true, 'Existing unlisted method behavior');

$_SESSION['quyen'] = array('USER', 'user.deleteUser', 'apiValidation', 'DVKT_YCMM', 'DVKT_YCMM.toggleStatus');
assertRoleCase($request->checkRoles('UsEr', 'DELETEUSER', $listRole), true, 'Authorized action');
assertRoleCase($request->checkRoles('user', 'SAVEUSER', $listRole), false, 'Different action denied');
assertRoleCase($request->checkRoles('APIVALIDATION', 'index', 'apiValidation,save,update,delete,test'), true, 'Mixed-case module');
assertRoleCase($request->checkRoles('dvkt_ycmm', 'TOGGLESTATUS', 'DVKT_YCMM,save,update,delete,toggleStatus'), true, 'Mixed-case action');
assertRoleCase($request->checkRoleUser('user.DELETEUSER', $_SESSION['quyen']), true, 'Permission editor lookup');
assertRoleCase($request->checkRoleUser('user', ''), false, 'Empty permission list');
assertRoleCase($request->checkMethodPrivate('INTERNALMETHOD', 'internalMethod'), true, 'Private method case');
assertRoleCase($request->checkMethodPrivate('otherMethod', 'internalMethod'), false, 'Unlisted private method');

ob_start();
$request->getHiddenRole($listRole);
$hiddenRoles = ob_get_clean();
assertRoleCase(strpos($hiddenRoles, 'id="role-user-deleteUser" value="true"') !== false, true, 'Original hidden role ID');
assertRoleCase(strpos($hiddenRoles, 'id="role-user-saveUser" value="false"') !== false, true, 'Hidden denied role');

$_SESSION['quyen'] = array();
assertRoleCase($request->checkRoles('USER', 'INDEX', $listRole), false, 'Empty session permissions');
$_SESSION['AdminType'] = 1;
assertRoleCase($request->checkRoles('USER', 'DELETEUSER', $listRole), true, 'Administrator');
$_SESSION['sUserLogin'] = false;
assertRoleCase($request->checkRoles('USER', 'DELETEUSER', $listRole), false, 'Unauthenticated request');

echo "RequestRoleCaseTest passed\n";
