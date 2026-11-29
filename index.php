<?PHP
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('zend.exception_ignore_args', '1');
error_reporting(E_ALL);
require_once __DIR__ . '/web_src/common/InternalError.php';
$loginInProgress = false;
set_exception_handler(function (Throwable $error) use (&$loginInProgress) {
	if ($loginInProgress && session_status() === PHP_SESSION_ACTIVE) {
		(new Request())->resetLoginSession();
	}
	InternalError::respond($error);
});
ob_start();
date_default_timezone_set('Asia/Saigon');
//ini_set('max_execution_time', '300');
set_time_limit(300);
include("conf/config.php");

include("web_src/common/Request.php");
include("web_src/common/mysql.php");
include("web_src/common/Util.php");
include("web_src/bean/LogPeer.php");
require_once("web_src/bean/UserPeer.php");
require_once("web_src/bean/Message.php");
require_once("web_src/bean/ChucNangPeer.php");

// khoi tao bien luu thuoc tinh
$request = new Request;
$util = new Util;

// kiem tra login
session_name("sAdminID");
if (!session_start()) {
	throw new RuntimeException('Unable to start session');
}
/*
$now = time();
if (isset($_SESSION['discard_after']) && $now > $_SESSION['discard_after']) {
    // this session has worn out its welcome; kill it and start a brand new one
    session_unset();
    session_destroy();
    session_start();
}
/*
if($_SESSION["sUserLogin"]){
	$userPeer = new UserPeer;
	$token = $userPeer->getToken($_SESSION["sUserID"]);
	if($_SESSION["sToken"]!=$token){
		session_unset();
		session_destroy();
		session_start();
	}
}
*/
// either new or old, it should live at most for another hour
//$_SESSION['discard_after'] = $now + 30;
//echo session_id();
//echo 1;	

if ( !isset($_SESSION["sUserName"]) ){		
	$_SESSION["sUserName"] = "";	
	$_SESSION["sUserLogin"]	 = false;		
}

// Cập nhật quyền trước khi kiểm tra quyền truy cập chức năng.
$request->refreshUserRole();

// lay ma yeu cau
$handle_url = $_GET['handle_url'] ?? '';

//echo 3;	
// khoi tao lop xu ly
if($handle_url == ""){	
	$handle_url = _DEFAULT_HANDLE_;
}

$listHandle = array_pad(explode("/",$handle_url), 2, '');

// A verified weak password grants access only to password change and logout.
if (!empty($_SESSION['pendingPasswordChange'])) {
	$allowed = strtolower($listHandle[0]) === 'login'
		&& in_array(strtolower($listHandle[1]), array('changepass', 'savepass', 'logout'), true);
	if (!$allowed) {
		if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') {
			ob_end_clean();
			http_response_code(403);
			$request->json_response(json_encode(array(
				'success' => false,
				'message' => 'Bạn cần đổi mật khẩu trước khi sử dụng hệ thống.',
				'passwordChangeRequired' => true
			), JSON_UNESCAPED_UNICODE));
			return false;
		}
		header('Location: ' . _DEFAULT_URL_ . 'login/changePass/');
		return false;
	}
}

if($listHandle[0] == "refreshSession"){
	//echo("refreshSession");
	ob_end_clean();
	if(!$_SESSION["sUserLogin"]){		
		echo("Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.");
	}
	return false;
}

// kiem tra login
if(!$_SESSION["sUserLogin"] && empty($_SESSION['pendingPasswordChange'])){
	$isAjax = isset($_SERVER['HTTP_X_REQUESTED_WITH'])
		&& strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
	if ($isAjax && $listHandle[0] != _DEFAULT_LOGIN_) {
		ob_end_clean();
		http_response_code(401);
		header('Content-Type: application/json; charset=utf-8');
		echo json_encode(array(
			'success' => false,
			'message' => 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.'
		), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		return false;
	}
	if($listHandle[0]!=_DEFAULT_LOGIN_ || $listHandle[1]==""){
		//echo 5;	
		$listHandle[0] = _DEFAULT_LOGIN_;
		$listHandle[1] = "index";
		//include("www/admin/login.htm");	
		//return false;
	}
}

$class = _FILE_HANDLE_ . $listHandle[0]._CLASS_HANDLE_; 

// kiem tra yeu cau co khong
if(!file_exists($class.".php")){
	echo "khong co trang"; // xuat trang 404
	return false;
}

include($class.".php" );
// kiem tra class co ton tai khong
if(!class_exists($listHandle[0]._CLASS_HANDLE_)){	
	echo "khong co class";
	return false;
}
$classHander = $listHandle[0]._CLASS_HANDLE_;
// khoi tao class_alias
$class_handle = new $classHander();

// kiem tra method co ton tai khong
if($listHandle[1]!="" && !method_exists($class_handle, $listHandle[1])) {	
	echo "khong co method " . $listHandle[1];	
	return false;
}
// goi method khoi tao
$method = "";
if($listHandle[1]==""){
	$method = "index";	
}
else{
	$method = $listHandle[1];	
}
$strRole = "";

if(property_exists($classHander, 'listRole')==true){
	$strRole = $class_handle::$listRole;
}
// kiem tra ham private
$strRolePrivate = "";
if(property_exists($classHander, 'listRolePrivate')===true){
	$strRolePrivate = $class_handle::$listRolePrivate;
}

if($request->checkMethodPrivate($method,$strRolePrivate)&&$strRolePrivate!=""){	
	$chucNangPeer = new ChucNangPeer;
	$listChucNang = $chucNangPeer->getChucNang();
	
	header('Content-Type: text/html; charset=utf-8');
	$request->setAttribute("NoRight","Không có quyền thực hiện chức năng này, vui lòng liên hệ với quản trị.");
	$request->setModel("www/admin/noRight.htm");
	include("www/admin/admin.htm");
	
	return true;
}

// kiem tra quyen
if(!$request->checkRoles($listHandle[0],$method,$strRole)&&$strRole!=""){	
	$chucNangPeer = new ChucNangPeer;
	$listChucNang = $chucNangPeer->getChucNang();
	
	header('Content-Type: text/html; charset=utf-8');
	$request->setAttribute("NoRight","Không có quyền thực hiện chức năng này, vui lòng liên hệ với quản trị.");
	$request->setModel("www/admin/noRight.htm");
	include("www/admin/admin.htm");
	
	return true;
}
ob_end_clean();	
ob_start("ob_gzhandler");

// thuc hien method
// Return null khi xu ly ajax, print khong can giao dien admin
$loginInProgress = strcasecmp($listHandle[0], 'login') === 0 && strcasecmp($method, 'login') === 0;
$method_return = $class_handle->$method();

if($method_return!= null){	
	$chucNangPeer = new ChucNangPeer;
	$listChucNang = $chucNangPeer->getChucNang();	
	header('Content-Type: text/html; charset=utf-8');
	include("www/View/_sharedLayout/index.htm");
	// include("www/admin/admin.htm");
	$request->getHiddenRole($strRole);
	return true;
}
ob_end_flush();
?>
