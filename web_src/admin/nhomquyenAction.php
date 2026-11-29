<?PHP
require_once ("web_src/bean/NhomQuyenPeer.php");
require_once ("web_src/bean/ChucNangPeer.php");
require_once ("web_src/common/PermissionSelection.php");

class nhomquyenAction
{
	var $request;
	var $nhomquyenPeer;
	public static $listRole = "nhomquyen,save,delete,phanquyen";

	public function __construct()
	{
		$this->request = new Request;
		$this->nhomquyenPeer = new NhomQuyenPeer();
		$this->request->setTitle("Danh sách Nhóm quyền");
	}
	// duong dan trang html
	function index()
	{
		$this->request->setAttribute('script', '<script src="' . _DEFAULT_URL_ . 'js/nhomquyen.js?' . _DEFAULT_VERSION_JS_CSS_ . '&amp;v=' . filemtime(__DIR__ . '/../../js/nhomquyen.js') . '"></script>');
		$this->request->setAttribute('css', '<link href="' . _DEFAULT_URL_ . 'css/style.css?' . _DEFAULT_VERSION_JS_CSS_ . '" rel="stylesheet">');

		$this->request->setModel("www/admin/nguoidung/nhomquyen.htm");
		return true;
	}
	// get date form tim kiem
	function getData()
	{
		$tenNQ = $this->request->getParameter("tenNQ");

		$arrNQ = $this->nhomquyenPeer->getListNQ($tenNQ);
		foreach ($arrNQ as $group) {
			$group->set('tenNQ', htmlspecialchars_decode((string) $group->get('tenNQ'), ENT_QUOTES));
		}

		$data["data"] = $arrNQ;
		$myJSON = json_encode($data);

		return $this->request->json_response($myJSON);
	}

	function save()
	{
		if (!$this->request->requirePostMutation(['id', 'data'])) {
			return null;
		}
		$message = new Message();
		$message->set('flag', false);
		$nqId = $_POST['id'];
		$nqId = filter_var($nqId === '' ? 0 : $nqId, FILTER_VALIDATE_INT, array('options' => array('min_range' => 0)));
		$data = $_POST['data'];
		$arrayData = is_string($data) ? json_decode($data, true) : null;
		$name = is_array($arrayData) && isset($arrayData[0]) && is_string($arrayData[0]) ? trim($arrayData[0]) : '';
		$invalidName = preg_match('/[\x00-\x1F\x7F]/', $name);
		$name = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		if (!$this->request->checkRole('nhomquyen.save')) {
			$message->set('errorMessage', 'Không có quyền lưu nhóm quyền.');
		} elseif ($nqId === false || $name === '' || $invalidName || mb_strlen($name, 'UTF-8') > 255) {
			$message->set('errorMessage', 'Tên nhóm quyền hoặc mã nhóm không hợp lệ.');
		} else {
			try {
				$nhomquyen = $nqId === 0 ? new NhomQuyen() : $this->nhomquyenPeer->getNQID($nqId);
				if (!$nhomquyen) {
					$message->set('errorMessage', 'Không tìm thấy nhóm quyền.');
				} else {
					$nhomquyen->set('tenNQ', $name);
					$id = $this->nhomquyenPeer->save($nhomquyen);
					$message->set('flag', true);
					$message->set('succesMessage', $nqId === 0 ? 'Thêm nhóm quyền thành công.' : 'Cập nhật nhóm quyền thành công.');
					return $this->request->json_response(json_encode(array('id' => $id, 'message' => $message), JSON_UNESCAPED_UNICODE));
				}
			} catch (Throwable $e) {
				error_log($e->getMessage());
				$message->set('errorMessage', 'Không thể lưu nhóm quyền. Vui lòng thử lại.');
			}
		}
		return $this->request->json_response(json_encode(array('message' => $message), JSON_UNESCAPED_UNICODE));
	}

	function delete()
	{
		if (!$this->request->requirePostMutation(['id'])) {
			return null;
		}
		$nqId = ($this->request->getPostParameter("id") != "") ? $this->request->getPostParameter("id") : 0;
		$this->nhomquyenPeer->delete($nqId);

		$myJSON = json_encode(true);

		return $this->request->json_response($myJSON);
	}

	function phanquyen()
	{
		$maNQ = $this->request->getParameter("maNQ");

		$chucNangPeer = new ChucNangPeer;

		$nhomquyen = new NhomQuyen;
		$nhomquyen = $this->nhomquyenPeer->getNQID($maNQ);

		if (!$nhomquyen) {
			http_response_code(404);
			return $this->request->json_response(json_encode(array('success' => false, 'message' => 'Không tìm thấy nhóm quyền.'), JSON_UNESCAPED_UNICODE));
		}
		$username = $nhomquyen->get('maNQ');
		$quyen = explode(",", $nhomquyen->get("quyen"));
		$listChucNang = $chucNangPeer->getChucNang();
		include ("www/admin/phanquyen/viewListPhanQuyen.htm");

		return "";
	}

	function savePhanquyen()
	{
		if (!$this->request->requirePostMutation(['username', 'numCheck'], true)) {
			return null;
		}
		$respond = function ($success, $message, $status = 200) {
			http_response_code($status);
			return $this->request->json_response(json_encode(array('success' => $success, 'message' => $message), JSON_UNESCAPED_UNICODE));
		};
		if (!$this->request->checkRole('nhomquyen.phanquyen')) {
			return $respond(false, 'Không có quyền phân quyền nhóm.', 403);
		}
		$maNQ = filter_var($_POST['username'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
		if (!$maNQ) {
			return $respond(false, 'Dữ liệu phân quyền không hợp lệ. Vui lòng mở lại nhóm quyền.', 400);
		}
		$chucNangPeer = new ChucNangPeer;
		try {
			$quyen = PermissionSelection::parse($_POST, PermissionSelection::catalog($chucNangPeer->getChucNang()));
		} catch (InvalidArgumentException $e) {
			return $respond(false, $e->getMessage(), 400);
		}
		$nhomquyen = $this->nhomquyenPeer->getNQID($maNQ);
		if (!$nhomquyen) {
			return $respond(false, 'Không tìm thấy nhóm quyền.', 404);
		}
		$nhomquyen->set('quyen', $quyen);
		try {
			$this->nhomquyenPeer->update($nhomquyen);
		} catch (Throwable $e) {
			error_log($e->getMessage());
			return $respond(false, 'Không thể lưu đầy đủ quyền nhóm. Vui lòng thử lại.', 500);
		}
		return $respond(true, 'Đã lưu và đồng bộ quyền cho người dùng thuộc nhóm.');
	}
}
?>
