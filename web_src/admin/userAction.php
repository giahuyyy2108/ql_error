<?PHP
require_once ("web_src/bean/UserPeer.php");
require_once ("web_src/bean/ChucNangPeer.php");
require_once ("web_src/bean/NhomQuyenPeer.php");
require_once ("web_src/common/PermissionSelection.php");

class userAction
{
	var $request;
	var $userPeer;
	private $currentUser;
	public static $listRole = "user,saveUser,deleteUser,phanquyen,lock";
	public static $listRolePrivate = "getDepartmentScope,canManageUser,canManageNonAdminUser,denyDepartmentAccess,findDefaultUserGroup";
	//var $quyen = explode(",", $listRole);
	public function __construct()
	{
		$this->request = new Request;
		$this->userPeer = new UserPeer();
		$this->currentUser = $this->userPeer->getUser($_SESSION['sUserName'] ?? '');
		if ($this->currentUser && (int) $this->currentUser->get('nd_block') !== 0) {
			$this->currentUser = false;
		}
		$this->request->setTitle("Danh sách người dùng");
	}

	private function getDepartmentScope()
	{
		if (!$this->currentUser || (int) $this->currentUser->get('adminType') === 1) return null;
		$khoa = trim((string) $this->currentUser->get('id_khoa'));
		return $khoa === '' ? null : $khoa;
	}

	private function canManageUser($user, $defaultGroup = null)
	{
		if (!$this->currentUser || !$user) return false;
		if ((int) $user->get('adminType') !== 0) {
			return (int) $this->currentUser->get('adminType') === 1;
		}
		$khoa = $this->getDepartmentScope();
		if ($khoa === null) return true;
		if (strcasecmp($khoa, trim((string) $user->get('id_khoa'))) !== 0) return false;
		if ($defaultGroup === null) {
			$defaultGroup = $this->findDefaultUserGroup($this->userPeer->nhomquyenpeer->getListNQ('Người dùng'));
		}
		if (!$defaultGroup || (int) $defaultGroup->get('maNQ') <= 0
			|| (int) $user->get('maNQ') !== (int) $defaultGroup->get('maNQ')) return false;
		// Direct permissions can elevate an account even within the default group.
		$userRoles = explode(',', strtolower((string) $user->get('quyen')));
		$groupRoles = explode(',', strtolower((string) $defaultGroup->get('quyen')));
		return !array_diff($userRoles, array_merge($groupRoles, ['']));
	}

	private function canManageNonAdminUser($user)
	{
		return $user && (int) $user->get('adminType') === 0 && $this->canManageUser($user);
	}

	private function findDefaultUserGroup($groups)
	{
		$defaultGroup = false;
		foreach ($groups as $group) {
			if (trim($group->get('tenNQ')) === 'Người dùng') {
				if ($defaultGroup) return false;
				$defaultGroup = $group;
			}
		}
		return $defaultGroup;
	}

	private function denyDepartmentAccess($message = 'Bạn không có quyền thao tác với tài khoản này.')
	{
		http_response_code(403);
		return $this->request->json_response(json_encode(array('message' => array(
			'flag' => false, 'errorMessage' => $message
		)), JSON_UNESCAPED_UNICODE));
	}

	function index()
	{
		if (!$this->currentUser) return $this->denyDepartmentAccess();
		$this->request->setAttribute('script', '<script src="' . _DEFAULT_URL_ . 'js/user.js?' . _DEFAULT_VERSION_JS_CSS_ . '&amp;v=' . filemtime(__DIR__ . '/../../js/user.js') . '"></script>');
		$this->request->setAttribute('css', '<link href="' . _DEFAULT_URL_ . 'css/style.css?' . _DEFAULT_VERSION_JS_CSS_ . '" rel="stylesheet">');
		$nhomquyenPeer = new NhomQuyenPeer();
		$arrNQ = $nhomquyenPeer->getListNQ();

		$this->request->setAttribute("listNQ", $arrNQ);
		global $connect;
		$khoa = $this->getDepartmentScope();
		$defaultGroup = $khoa !== null ? $this->findDefaultUserGroup($arrNQ) : false;
		$this->request->setAttribute('defaultUserGroupId', $defaultGroup ? (int) $defaultGroup->get('maNQ') : 0);
		if ($khoa !== null) {
			$statement = $connect->prepare('SELECT ma AS id, ten FROM khoa_phong WHERE ma = ?');
			$statement->bind_param('s', $khoa);
		} else {
			$statement = $connect->prepare('SELECT ma AS id, ten FROM khoa_phong WHERE ma_khoa_goc IS NULL AND is_active = 1 ORDER BY ten ASC');
		}
		$statement->execute();
		$result = $statement->get_result();
		$listKhoa = array();
		while ($row = $result->fetch_assoc()) {
			$listKhoa[] = $row;
		}
		$statement->close();
		$this->request->setAttribute('departmentScope', $khoa ?? '');
		$this->request->setAttribute("listKhoa", $listKhoa);

		$this->request->setModel("www/admin/nguoidung/nguoiDung.htm");
		return true;
	}

	function getData()
	{
		if (!$this->currentUser) return $this->denyDepartmentAccess();
		$khoa = $this->getDepartmentScope();
		$arrUser = $this->userPeer->getListUser($khoa);
		$defaultGroup = $khoa !== null
			? $this->findDefaultUserGroup($this->userPeer->nhomquyenpeer->getListNQ('Người dùng')) : false;
		$rows = [];
		foreach ($arrUser as $user) {
			// Existing names were stored with HTML entities. Return plain text to the table.
			$user->set('hoTen', htmlspecialchars_decode((string) $user->get('hoTen'), ENT_QUOTES));
			$row = get_object_vars($user);
			$row['canManage'] = $this->canManageUser($user, $defaultGroup);
			$row['isSelf'] = (int) $user->get('id') === (int) $this->currentUser->get('id');
			$rows[] = $row;
		}
		$data["data"] = $rows;

		$myJSON = json_encode($data);
		return $this->request->json_response($myJSON);
	}

	function saveUser()
	{
		if (!$this->request->requirePostMutation(['id', 'data'])) {
			return null;
		}
		if (!$this->currentUser) return $this->denyDepartmentAccess();
		$userId = ($this->request->getPostParameter("id") != "") ? $this->request->getPostParameter("id") : 0;
		$rawData = json_decode($_POST['data'], true);
		if (!is_array($rawData) || !array_is_list($rawData) || count($rawData) < 4
			|| !is_string($rawData[0]) || !is_string($rawData[1]) || !is_string($rawData[2])
			|| !is_scalar($rawData[3])
			|| (isset($rawData[4]) && !is_scalar($rawData[4]))
			|| count($rawData) > 5
			|| preg_match('/[\x00-\x1F\x7F]/', $rawData[0] . $rawData[1])) {
			return $this->request->json_response(json_encode(array('message' => array(
				'flag' => false, 'errorMessage' => 'Dữ liệu người dùng không hợp lệ.'
			)), JSON_UNESCAPED_UNICODE));
		}
		$data = $this->request->getPostParameter("data", true);
		$arrayData = json_decode($data, true);
		// Preserve the legacy name storage format while avoiding lossy SQL escaping.
		$arrayData[0] = htmlspecialchars($rawData[0], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		// Username is an account identifier, so keep its exact value.
		$arrayData[1] = $rawData[1];
		$khoa = $this->getDepartmentScope();
		if ($khoa !== null && strcasecmp($khoa, (string) ($arrayData[4] ?? '')) !== 0) {
			return $this->denyDepartmentAccess();
		}
		$userOld = $userId != 0 ? $this->userPeer->getUserID($userId) : false;
		if ($userId != 0 && !$this->canManageUser($userOld)) {
			return $this->denyDepartmentAccess();
		}
		$protectedAdmin = $userOld && (int) $userOld->get('adminType') !== 0;
		if ($protectedAdmin && (string) $arrayData[3] !== (string) $userOld->get('maNQ')) {
			return $this->denyDepartmentAccess('Không được thay đổi nhóm quyền của Administrator.');
		}
		$nhomquyen = false;
		if ($khoa !== null) {
			if ($userOld) {
				$arrayData[3] = (int) $userOld->get('maNQ');
			} else {
				$nhomquyenPeer = new NhomQuyenPeer;
				$nhomquyen = $this->findDefaultUserGroup($nhomquyenPeer->getListNQ('Người dùng'));
				if (!$nhomquyen) {
					return $this->request->json_response(json_encode(array('message' => array(
						'flag' => false, 'errorMessage' => 'Không tìm thấy nhóm quyền Người dùng duy nhất. Vui lòng liên hệ quản trị viên.'
					)), JSON_UNESCAPED_UNICODE));
				}
				$arrayData[3] = (int) $nhomquyen->get('maNQ');
			}
			$arrayData[4] = $khoa;
		}
		$remainingData = array_slice($arrayData, 1);
		if (empty($remainingData)) {
			$message = new Message();
			$message->set("flag", false);
			$message->set("errorMessage", "Bạn chưa sửa dữ liệu gì trên dòng này. Vui lòng sửa trước khi lưu.");
			$response["message"] = $message;

			$myJSON = json_encode($response);
			return $this->request->json_response($myJSON);
		}

		if ($arrayData[0] == "" || $arrayData[1] == "" || $arrayData[2] == "" || $arrayData[3] == "") {
			$message = new Message();
			$message->set("flag", false);
			$message->set("errorMessage", "");

			$response["message"] = $message;

			$myJSON = json_encode($response);
			//echo $myJSON;
			return $this->request->json_response($myJSON);
		}
		// if (!preg_match('/^[a-zA-ZÀ-ỹĂăÂâĐđÊêÔôƠơƯư0-9\s]+$/u', $arrayData[0])) {
		// 	$message = new Message();
		// 	$message->set("flag", false);
		// 	$message->set("errorMessage", "Tên người dùng chỉ được nhập chữ và số. Vui lòng nhập lại.");
		// 	$response["message"] = $message;

		// 	$myJSON = json_encode($response);
		// 	return $this->request->json_response($myJSON);
		// }
		// if (!preg_match('/^[a-zA-ZÀ-ỹĂăÂâĐđÊêÔôƠơƯư0-9\s]+$/u', $arrayData[1])) {
		// 	$message = new Message();
		// 	$message->set("flag", false);
		// 	$message->set("errorMessage", "Username chỉ được nhập chữ và số. Vui lòng nhập lại.");
		// 	$response["message"] = $message;

		// 	$myJSON = json_encode($response);
		// 	return $this->request->json_response($myJSON);
		// }
		if (!preg_match('/^[0-9]+$/', $arrayData[3])) {
			$message = new Message();
			$message->set("flag", false);
			$message->set("errorMessage", "Nhóm quyền chỉ được nhập số. Vui lòng nhập lại.");
			$response["message"] = $message;

			$myJSON = json_encode($response);
			return $this->request->json_response($myJSON);
		}
		$User = new User;
		if ($khoa === null && !$protectedAdmin && (int) $arrayData[3] !== 0) {
			$nhomquyenPeer = new NhomQuyenPeer;
			$nhomquyen = $nhomquyenPeer->getNQID($arrayData[3]);
			if (!$nhomquyen) {
				return $this->request->json_response(json_encode(array('message' => array(
					'flag' => false, 'errorMessage' => 'Nhóm quyền không tồn tại.'
				)), JSON_UNESCAPED_UNICODE));
			}
		}
		$id = 0;
		if ($userId == 0) { // them moi		
			$arrUS = $this->userPeer->getListUser();
			foreach ($arrUS as $item) {
				if ($item->get('username') == $arrayData[1]) {
					$message = new Message();
					$message->set("flag", false);
					$message->set("errorMessage", "Tên đăng nhập đã tồn tại. Vui lòng nhập mã khác.");
					$response["message"] = $message;
					$myJSON = json_encode($response);
					return $this->request->json_response($myJSON);
				}
			}

			$User->set("id", $userId);
			$User->set("hoTen", $arrayData[0]);
			$User->set("username", $arrayData[1]);
			$User->set("password", $arrayData[2]);
			$User->set("maNQ", $arrayData[3]);
			$User->set("id_khoa", isset($arrayData[4]) && $arrayData[4] !== '' ? $arrayData[4] : null);

			$User->set("quyen", $nhomquyen ? $nhomquyen->get("quyen") : '');

			$id = $this->userPeer->save($User);
		} else { // sửa user				
			$User->set("id", $userId);
			$User->set("hoTen", $arrayData[0]);

			$User->set("password", "");
			if ($arrayData[2] != "***")
				$User->set("password", $arrayData[2]);

			$User->set("maNQ", $arrayData[3]);
			$User->set("id_khoa", isset($arrayData[4]) && $arrayData[4] !== '' ? $arrayData[4] : null);

			$User->set("quyen", $userOld->get("quyen"));

			if ($khoa === null && $arrayData[3] != $userOld->get("maNQ")) {
				$User->set("quyen", $nhomquyen ? $nhomquyen->get("quyen") : '');
			}
			$id = $this->userPeer->save($User);
		}

		$message = new Message();
		$message->set("flag", (int) $id > 0);
		if ((int) $id > 0) {
			$message->set("succesMessage", "Cập nhật người dùng thành công");
		} else {
			$message->set("errorMessage", "Không thể lưu người dùng.");
		}

		$response["id"] = $id;
		$response["message"] = $message;

		$myJSON = json_encode($response);
		//echo $myJSON;
		return $this->request->json_response($myJSON);
	}

	function deleteUser()
	{
		if (!$this->request->requirePostMutation(['id'])) {
			return null;
		}
		if ($this->getDepartmentScope() !== null || !$this->currentUser || !$this->request->checkRole('user.deleteUser')) {
			return $this->denyDepartmentAccess('Bạn không có quyền xóa người dùng.');
		}
		$userId = ($this->request->getPostParameter("id") != "") ? $this->request->getPostParameter("id") : 0;
		if ((int) $userId === (int) $this->currentUser->get('id')) {
			return $this->denyDepartmentAccess('Bạn không thể xóa tài khoản đang đăng nhập.');
		}
		if (!$this->canManageNonAdminUser($this->userPeer->getUserID($userId))) return $this->denyDepartmentAccess();
		if (!$this->userPeer->deleteUser($userId)) return $this->denyDepartmentAccess();

		$myJSON = json_encode(true);
		return $this->request->json_response($myJSON);
	}

	function lockUser()
	{
		if (!$this->request->requirePostMutation(['maUser', 'lock'])) {
			return null;
		}
		$userId = $this->request->getPostParameter("maUser");
		if ($this->currentUser && (int) $userId === (int) $this->currentUser->get('id')) {
			return $this->denyDepartmentAccess('Bạn không thể khóa hoặc mở khóa tài khoản đang đăng nhập.');
		}
		if (!$this->request->checkRole('user.lock') || !$this->canManageNonAdminUser($this->userPeer->getUserID($userId))) {
			return $this->denyDepartmentAccess();
		}
		$lock = $this->request->getPostParameter("lock");

		if ($lock == '0')
			$lock = '1';
		else
			$lock = '0';

		if (!$this->userPeer->updateLock($userId, $lock)) return $this->denyDepartmentAccess();

		$myJSON = json_encode($lock);
		return $this->request->json_response($myJSON);
	}

	function getUsers()
	{
		if (!$this->currentUser) return $this->denyDepartmentAccess();
		$searchString = $this->request->getParameter("searchString");
		$listUsers = $this->request->getParameter("listUsers", true);

		$arrUser = $this->userPeer->getUsers($searchString, $listUsers, $this->getDepartmentScope());

		$myJSON = json_encode($arrUser);

		return $this->request->json_response($myJSON);
	}

	function phanquyen()
	{
		if ($this->getDepartmentScope() !== null || !$this->currentUser || !$this->request->checkRole('user.phanquyen')) {
			return $this->denyDepartmentAccess('Bạn không có quyền phân quyền người dùng.');
		}
		$maUser = $this->request->getParameter("maUser");

		$user = $this->userPeer->getUserID($maUser);
		if (!$this->canManageNonAdminUser($user)) return $this->denyDepartmentAccess();

		$chucNangPeer = new ChucNangPeer;
		$quyen = explode(",", $user->get("quyen"));
		$listChucNang = $chucNangPeer->getChucNang();
		include ("www/admin/phanquyen/viewListPhanQuyen.htm");

		return "";
	}

	function savePhanquyen()
	{
		if (!$this->request->requirePostMutation(['username', 'numCheck'])) {
			return null;
		}
		if ($this->getDepartmentScope() !== null || !$this->currentUser || !$this->request->checkRole('user.phanquyen')) {
			return $this->denyDepartmentAccess('Bạn không có quyền phân quyền người dùng.');
		}
		$username = $this->request->getPostParameter("username");
		$user = $this->userPeer->getUser($username);
		if (!$this->canManageNonAdminUser($user)) {
			return $this->denyDepartmentAccess();
		}
		$chucNangPeer = new ChucNangPeer;
		try {
			$quyen = PermissionSelection::parse($_POST, PermissionSelection::catalog($chucNangPeer->getChucNang()));
		} catch (InvalidArgumentException $e) {
			http_response_code(400);
			return $this->request->json_response(json_encode(['message' => [
				'flag' => false, 'errorMessage' => $e->getMessage()
			]], JSON_UNESCAPED_UNICODE));
		}

		$change = 0;
		// kiem tra quyen vùa cập nhật
		$quyencu = $user->get("quyen");
		if (strlen($quyencu) != strlen($quyen))
			$change = 1;
		else {
			$listquyen = explode(",", $quyen);
			$listquyencu = explode(",", $quyencu);
			// for ($i = 0; $i < $numCheck; $i++) {
			// 	if (!in_array($listquyen[$i], $listquyencu)) {
			// 		$change = 1;
			// 		break;
			// 	}
			// }
			foreach ($listquyen as $quyenItem) {
				if (!in_array($quyenItem, $listquyencu)) {
					$change = 1;
					break;
				}
			}
		}

		$user->set("quyen", $quyen);
		$user->set("password", "");
		$user->set("changeQuyen", $change);

		$this->userPeer->updateQuyen($user);

		$myJSON = json_encode("Đã lưu");

		return $this->request->json_response($myJSON);
	}
}
?>
