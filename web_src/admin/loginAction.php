<?PHP
require_once ("web_src/bean/UserPeer.php");
require_once ("web_src/common/PasswordPolicy.php");
require_once ("web_src/common/LoginThrottle.php");
require_once ("web_src/common/InternalError.php");

class loginAction
{
	public static $listRolePrivate = 'showPasswordForm';

	function index()
	{
		$request = new Request;
		$util = new Util;
		$_SESSION["sPassword"] = $util->createKey(9);
		//$_SESSION["sUser"] = $util->createKey(9);
		$request->setAttribute("pass", $_SESSION["sPassword"]);
		if (!empty($_SESSION['passwordChangeSuccess'])) {
			$request->setAttribute('msg', 'Đổi mật khẩu thành công. Vui lòng đăng nhập bằng mật khẩu mới.');
			unset($_SESSION['passwordChangeSuccess']);
		}
		//$request->setAttribute("sUser",$_SESSION["sUser"]);
		include ("www/admin/login.htm");
		return null;
	}
	function login()
	{
		$request = new Request;
		try {
			$util = new Util;
			$username = $request->getParameter('txtUserName');
			if (!isset($_SESSION['sPassword'])) {
				return $this->index();
			}
			$pass = $_SESSION['sPassword'] !== '' ? $request->getParameter($_SESSION['sPassword']) : '';
			$_SESSION['sPassword'] = $util->createKey(9);
			$_SESSION['sUserName'] = '';
			$_SESSION['sUserLogin'] = false;
			$_SESSION['sUserID'] = '';
			$_SESSION['AdminType'] = 0;
			$_SESSION['FullName'] = '';
			$_SESSION['sToken'] = '';
			$request->setRole('');
			unset($_SESSION['pendingPasswordChange'], $_SESSION['passwordChangeCsrf'], $_SESSION[Csrf::SESSION_KEY], $_SESSION['sessionVersion'], $_SESSION['discard_after']);
			$request->setAttribute('pass', $_SESSION['sPassword']);

			if (is_string($username) && is_string($pass) && $username !== '' && $pass !== ''
				&& preg_match('/\A.{1,255}\z/us', $username) === 1) {
				$userPeer = new UserPeer;
				global $connect;
				$throttle = new LoginThrottle($connect);
				$attempt = $throttle->authenticate($username, $_SERVER['REMOTE_ADDR'] ?? '', function () use ($userPeer, $username, $pass) {
					return $userPeer->getUserLogin($username, $pass);
				});
				if ($user = $attempt['user']) {
					$sessionVersion = $user->getUser('session_version');
					if (!is_string($sessionVersion) || $sessionVersion === '') {
						throw new RuntimeException('Missing user session version');
					}
					if (!session_regenerate_id(true)) {
						throw new RuntimeException('Unable to regenerate login session');
					}
					if (!PasswordPolicy::isValid($pass)) {
						$_SESSION['pendingPasswordChange'] = array(
							'id' => $user->getUser('id'),
							'username' => $user->getUser('username'),
							'sessionVersion' => $sessionVersion
						);
						header('Location: ' . _DEFAULT_URL_ . 'login/changePass/');
						return null;
					}
					$token = $util->createKey(9);
					$userPeer->setToken($user->getUser('id'), $token);
					$_SESSION['sUserID'] = $user->getUser('id');
					$_SESSION['sUserName'] = $user->getUser('username');
					$_SESSION['FullName'] = $user->getUser('hoTen');
					$_SESSION['AdminType'] = $user->getUser('adminType');
					$_SESSION['sessionVersion'] = $sessionVersion;
					$_SESSION['discard_after'] = time() + 10;
					$_SESSION['sToken'] = $token;
					$request->setRole($user->getUser('quyen'));
					$_SESSION['sUserLogin'] = true;

					$class = _FILE_HANDLE_ . _DEFAULT_HANDLE_ . _CLASS_HANDLE_;
					include ($class . '.php');
					$class = _DEFAULT_HANDLE_ . _CLASS_HANDLE_;
					$class_handle = new $class();
					return $class_handle->index();
				}
				if ($attempt['retry_after'] > 0) {
					$request->setAttribute('msg', 'Đã vượt quá số lần đăng nhập cho phép. Vui lòng thử lại sau.');
					$request->setAttribute('login-disabled', 'disabled');
					$request->setAttribute('login-retry-after', $attempt['retry_after']);
				} else {
					$request->setAttribute('msg', 'Đăng nhập không thành công. Bạn còn ' . $attempt['remaining'] . ' lần thử.');
				}
				$request->setAttribute('username', $username);
			}
			include 'www/admin/login.htm';
			return null;
		} catch (Throwable $error) {
			InternalError::log($error, 'Login failed');
			$request->resetLoginSession();
			if (ob_get_level() > 0) {
				ob_clean();
			}
			header_remove('Location');
			http_response_code(500);
			$request->setAttribute('msg', 'Không thể đăng nhập lúc này. Vui lòng thử lại sau.');
			$request->setAttribute('login-disabled', '');
			$request->setAttribute('login-retry-after', 0);
			return $this->index();
		}
	}
	function logout()
	{
		$request = new Request;
		$_SESSION["sUserID"] = "";
		$_SESSION["sUserName"] = "";
		$_SESSION["FullName"] = "";
		$_SESSION["AdminType"] = 0;
		$_SESSION["sUserLogin"] = false;
		$_SESSION["sToken"] = "";
		$_SESSION['discard_after'] = time() + 10;
		//echo(123);
		$request->setRole("");
		//$request->setAttribute("pass",$_SESSION["sPassword"]);
		//include("www/admin/login.htm");
		$_SESSION = array();
		$cookie = session_get_cookie_params();
		setcookie(session_name(), '', time() - 3600, $cookie['path'], $cookie['domain'], $cookie['secure'], $cookie['httponly']);
		setcookie("PHPSESSID", '', 0, '/');
		session_destroy();

		header('Location: ' . _DEFAULT_URL_ . 'login/');
		return null;
	}
	function changePass()
	{
		return $this->showPasswordForm();
	}

	private function showPasswordForm($message = '')
	{
		$forced = !empty($_SESSION['pendingPasswordChange']);
		if (!$forced && empty($_SESSION['sUserLogin'])) {
			header('Location: ' . _DEFAULT_URL_ . 'login/');
			return null;
		}
		$request = new Request;
		if (empty($_SESSION['passwordChangeCsrf'])) {
			$_SESSION['passwordChangeCsrf'] = bin2hex(random_bytes(32));
		}
		$request->setAttribute('forcedPasswordChange', $forced);
		$request->setAttribute('passwordChangeError', $message);
		$request->setAttribute('passwordChangeCsrf', $_SESSION['passwordChangeCsrf']);
		header('Cache-Control: no-store');
		if ($forced) {
			include 'www/admin/changePass.htm';
			return null;
		}
		$request->setModel('www/admin/changePass.htm');
		return true;
	}

	function savePass()
	{
		$pending = $_SESSION['pendingPasswordChange'] ?? null;
		if (!$pending && empty($_SESSION['sUserLogin'])) {
			header('Location: ' . _DEFAULT_URL_ . 'login/');
			return null;
		}
		$csrf = $_POST['csrf'] ?? null;
		if (!is_string($csrf) || empty($_SESSION['passwordChangeCsrf'])
			|| !hash_equals($_SESSION['passwordChangeCsrf'], $csrf)) {
			return $this->showPasswordForm('Phiên xác nhận không hợp lệ. Vui lòng thử lại.');
		}
		$oldPass = $_POST['oldpass'] ?? null;
		$newPass = $_POST['newpass'] ?? null;
		$verifyPass = $_POST['verifypass'] ?? null;
		if (!PasswordPolicy::isValid($newPass)) {
			return $this->showPasswordForm('Mật khẩu mới chưa đáp ứng đầy đủ các tiêu chí bên dưới.');
		}
		if ($newPass !== $verifyPass) {
			return $this->showPasswordForm('Mật khẩu xác nhận không khớp.');
		}
		$username = $pending ? $pending['username'] : $_SESSION['sUserName'];
		$userId = $pending ? $pending['id'] : $_SESSION['sUserID'];
		$sessionVersion = $pending ? ($pending['sessionVersion'] ?? null) : ($_SESSION['sessionVersion'] ?? null);
		$userPeer = new UserPeer;
		$user = $userPeer->getUser($username);
		if (!$user || (string) $user->getUser('id') !== (string) $userId || (int) $user->getUser('nd_block') !== 0
			|| !is_string($sessionVersion) || $sessionVersion === '' || $sessionVersion !== $user->getUser('session_version')) {
			return $this->logout();
		}
		if (!PasswordHash::verify($oldPass, (string) $user->getUser('password'))) {
			return $this->showPasswordForm('Mật khẩu cũ không chính xác.');
		}
		if ($oldPass === $newPass) {
			return $this->showPasswordForm('Mật khẩu mới phải khác mật khẩu cũ.');
		}
		try {
			if (!$userPeer->changePassword($user, $newPass)) {
				return $this->showPasswordForm('Không thể đổi mật khẩu. Vui lòng thử lại.');
			}
		} catch (Throwable $e) {
			InternalError::log($e, 'Password change failed');
			return $this->showPasswordForm('Không thể đổi mật khẩu. Vui lòng thử lại.');
		}
		$request = new Request;
		$request->resetLoginSession();
		$_SESSION['passwordChangeSuccess'] = true;
		header('Location: ' . _DEFAULT_URL_ . 'login/');
		return null;
	}
}
?>
