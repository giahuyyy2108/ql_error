<?PHP
	require_once("web_src/bean/UserPeer.php");

	$UserPeer = new UserPeer();	
	$maUser = $request->getParameter("id");	
	
	// kiem tra user xoa khong phai la user admin
	$user = $UserPeer->getUserID($maUser);
	$currentUser = $UserPeer->getUser($_SESSION['sUserName'] ?? '');
	if (!$currentUser || (int) $currentUser->get('nd_block') !== 0) {
		http_response_code(403);
		$request->setAttribute('msg', 'Bạn không có quyền xóa người dùng.');
		return;
	}
	if ((int) $currentUser->get('id') === (int) $maUser) {
		http_response_code(403);
		$request->setAttribute('msg', 'Bạn không thể xóa tài khoản đang đăng nhập.');
		return;
	}
	
	if($user!=null && $user->get("adminType")!=1){
		// xoa du lieu tren database	
		if ($UserPeer->deleteUser($maUser)) {
			$request->setAttribute("msg","Xóa người dùng thành công.");
		} else {
			$request->setAttribute("msg","Không thể xóa người dùng.");
		}
	}
	
	include("web_src/admin/nguoidung/manageNguoiDung.php");
?>
