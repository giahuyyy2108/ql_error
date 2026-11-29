<?PHP
require_once __DIR__ . '/Csrf.php';
$attribute;
$title = "";
$responseJson = "";
class Request
{

	function setAttribute($key, $value)
	{
		$GLOBALS['attribute'][$key] = $value;
	}

	function getAttribute($key)
	{
		return isset($GLOBALS['attribute'][$key]) ? $GLOBALS['attribute'][$key] : "";
	}

	function setTitle($title)
	{
		$GLOBALS['title'] = $title;
	}

	function getParameter($key, $checkSQL = true, $postOnly = false)
	{
		global $connect;
		if (isset($_POST[$key])) {
			$value = $_POST[$key];
			if ($key === 'data') {
				$decodedValue = json_decode($value, true);
				if ($decodedValue !== null && json_last_error() === JSON_ERROR_NONE) {
					array_walk_recursive($decodedValue, function (&$item) use ($connect) {
						$item = str_ireplace("script", "blocked", $item);
						$item = htmlspecialchars(stripslashes($item));
						$item = mysqli_real_escape_string($connect, $item);
					});
					$value = json_encode($decodedValue);
				}
			}
			return $value;
		}

		if (!$postOnly && isset($_GET[$key])) {
			$value = $_GET[$key];
			if ($key === 'data') {
				$decodedValue = json_decode($value, true);
				if ($decodedValue !== null && json_last_error() === JSON_ERROR_NONE) {
					array_walk_recursive($decodedValue, function (&$item) use ($connect) {
						$item = str_ireplace("script", "blocked", $item);
						$item = htmlspecialchars(stripslashes($item));
						$item = mysqli_real_escape_string($connect, $item);
					});
					$value = json_encode($decodedValue);
				}
			}
			return $value;
		}

		return "";
	}

	function getPostParameter($key, $checkSQL = true)
	{
		return $this->getParameter($key, $checkSQL, true);
	}

	function requirePostMutation(array $requiredFields, bool $plainMessage = false): bool
	{
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			header('Allow: POST');
			http_response_code(405);
			$code = 'METHOD_NOT_ALLOWED';
			$message = 'Chức năng này chỉ chấp nhận phương thức POST.';
		} elseif (!Csrf::isValid()) {
			Csrf::reject($this, $plainMessage);
			return false;
		} else {
			foreach ($requiredFields as $field) {
				if (!isset($_POST[$field]) || !is_string($_POST[$field])) {
					http_response_code(400);
					$code = 'INVALID_POST_DATA';
					$message = 'Dữ liệu gửi lên không đầy đủ hoặc không hợp lệ.';
					break;
				}
			}
			if (!isset($code)) {
				return true;
			}
		}
		$this->json_response(json_encode([
			'success' => false,
			'code' => $code,
			'message' => $plainMessage ? $message : ['flag' => false, 'errorMessage' => $message]
		], JSON_UNESCAPED_UNICODE));
		return false;
	}


	function setModel($model)
	{
		$this->setAttribute("content", $model);
	}

	function getModel()
	{
		return $this->getAttribute("content");
	}

	function getRole()
	{
		return $_SESSION["quyen"];
	}
	function setRole($listRole)
	{
		$_SESSION["quyen"] = explode(",", $listRole);
	}

	function refreshUserRole()
	{
		$pending = $_SESSION['pendingPasswordChange'] ?? null;
		$loggedIn = !empty($_SESSION['sUserLogin']);
		if (!$loggedIn && !$pending) {
			return;
		}

		$userPeer = new UserPeer;
		$userId = $loggedIn ? ($_SESSION['sUserID'] ?? 0) : ($pending['id'] ?? 0);
		$version = $loggedIn ? ($_SESSION['sessionVersion'] ?? null) : ($pending['sessionVersion'] ?? null);
		$user = $userPeer->getUserID($userId);
		if (!$user || (int) $user->getUser('nd_block') !== 0
			|| !is_string($version) || $version === '' || $version !== $user->getUser('session_version')) {
			$this->resetLoginSession();
			return;
		}
		if (!$loggedIn) {
			return;
		}

		$_SESSION["AdminType"] = $user->getUser("adminType");
		$this->setRole((string) $user->getUser("quyen"));
	}

	function resetLoginSession()
	{
		$_SESSION = ['sUserLogin' => false, 'sUserName' => '', 'AdminType' => 0, 'quyen' => []];
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_regenerate_id(true);
		}
	}

	function checkRoleUser($role, $quyen)
	{
		if (!is_array($quyen))
			return false;
		return in_array(strtolower($role), array_map('strtolower', $quyen), true);
	}

	function checkRole($role)
	{
		if ($_SESSION["quyen"] == null)
			return false;
		if ($_SESSION["AdminType"] == 1)
			return true;
		return $this->checkRoleUser($role, $_SESSION["quyen"]);
	}

	function getVisibleMenu($functions)
	{
		$visible = array();
		$parents = array();
		foreach ($functions as $key => $function) {
			$level = (int) $function->get('level');
			foreach (array_keys($parents) as $parentLevel) {
				if ($parentLevel >= $level) {
					unset($parents[$parentLevel]);
				}
			}
			$url = (string) $function->get('url');
			if ($level === 0 || $url === '') {
				$parents[$level] = $key;
				continue;
			}
			if ($this->checkRole($url)) {
				$visible[$key] = true;
				foreach ($parents as $parentKey) {
					$visible[$parentKey] = true;
				}
			}
		}
		return array_intersect_key($functions, $visible);
	}

	function checkRoles($class, $method, $strRole)
	{
		if (!$_SESSION["sUserLogin"])
			return false;
		if ($_SESSION["AdminType"] == 1)
			return true;
		if ($_SESSION["quyen"] == null)
			return false;

		// PHP resolves class and method names without regard to case.
		$class = strtolower($class);
		$method = strtolower($method);
		$listRole = explode(",", strtolower($strRole));
		if (!in_array($class, $listRole, true) && !in_array($method, $listRole, true))
			return true;

		if (!$this->checkRole($class))
			return false;
		if (!in_array($method, $listRole, true))
			return true;

		$role = $class . "." . $method;
		if ($method == "index")
			$role = $class;

		return $this->checkRole($role);
	}

	function checkMethodPrivate($method, $strRole)
	{

		$listRole = explode(",", strtolower($strRole));
		return in_array(strtolower($method), $listRole, true);
	}

	function getHiddenRole($listRole)
	{
		if ($listRole != "") {
			$arrRole = explode(",", $listRole);
			$c = count($arrRole);
			for ($i = 1; $i < $c; $i++) {
				$name = "role-" . $arrRole[0] . "-" . $arrRole[$i];
				$value = $this->checkRole($arrRole[0] . "." . $arrRole[$i]) ? 'true' : 'false';
				echo ('<input type="hidden" id="' . $name . '" value="' . $value . '">');
			}
		}
	}

	function json_response($JSON)
	{
		header('Content-Type: application/json');
		//echo('{"data":'.$JSON.'}');
		$GLOBALS['responseJson'] = $JSON;
		echo ($JSON);
		return null;
	}
}
?>
