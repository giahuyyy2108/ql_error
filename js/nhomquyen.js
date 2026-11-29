/* DATA TABLES */
var table;		
function init_DataTables() {	
	console.log('run_datatables');	
	table = $('#datatable-nhomquyen').DataTable({
		"ajax": 
		{
			url: $("#ULocal").val()+'nhomquyen/getData/',
			type: 'POST',
			data: function ( d ) {
				return $.extend( {}, d, {					
					"tenNQ": $("#tenNQ").val()					
				} );
			},
			error: function (response) {
				  alert(JSON.stringify(response))
			}
		},	
		"pageLength": $('#pageLength').val(),	
		"searching": false,
		"order": [[ 0, "desc" ]],
		//scrollY:        '50vh',
        scrollCollapse: true,
		dom: '<"dt-toolbar">frtlpi',				
		responsive: true,
		bAutoWidth: false,	
		destroy: true,
		"columnDefs": [				
			{
				"targets": 0,
				"width": '5%', 
				"className": "text-center",
				"sortable": false,
				"render": function ( data, type, row, meta ) {						
					return (meta.row + 1);//[row].join('');
				}								
			},
			{
				"targets": 1,
				"width": '50%', 								
				"data" : "tenNQ",
				"render": renderTextCell
			},										
			{                
				"targets": 2,
				"width": '5%',
				"data" : "maNQ",
				"sortable": false,
				"render": function ( data, type, row ) {
					var save = "",update = "", del = "", id = "", polyci = "";
					id = '<input type="hidden" name = "id" id = "id" value="'+escapeHtml(data)+'">';
					update = '<a class="edit" title="Sửa" data-toggle="tooltip"><i class="glyphicon glyphicon-pencil" style="color: #bc7bff;"></i></a> &nbsp';
					del = '<a class="delete" title="Xóa" data-toggle="tooltip"><i class="glyphicon glyphicon-trash" style="color: red;"></i></a>';
					polyci = '<a class="polici" title="Phân quyền" data-toggle="tooltip"><i class="glyphicon glyphicon-globe" style="color: blue;"></i></a> &nbsp';
					return [id, polyci, save, update, del].join('');
				}										
			}				
		],
		"language": {
			"lengthMenu": "Hiển thị _MENU_ dòng trên một trang",
			"zeroRecords": "Xin lỗi không tím thấy dữ liệu",
			"info": "Hiển thị trang _PAGE_ of _PAGES_ trang",
			"infoEmpty": "Không có dữ liệu",
			"infoFiltered": "(filtered from _MAX_ total records)",
			"paginate": {
				"first":      "First",
				"last":       "Last",
				"next":       "Sau",
				"previous":   "Trước"
			}
		},
		drawCallback: function(){ hiddenButton(); },
		initComplete: function(){
			hiddenButton();
		}	
	});	
};

$(document).ready(function() {				
		
	init_DataTables();		
	
	$('[data-toggle="tooltip"]').tooltip();				
	// Delete row on delete button click
	$(document).on("click", ".delete", function(){
		if(confirm("Bạn có chắc muốn xóa dữ liệu này không !")){
			deleteData(table,$(this),$("#ULocal").val()+'nhomquyen/delete/','Nhóm quyền đã được xóa thành công.')
			//table.ajax.reload();				
		}		
	});

	var $permissionModal = $("#modal-phanquyen");
	var $permissionSave = $permissionModal.find(".save-hang-modal");
	var permissionLoad = null;
	var permissionSaving = false;

	$("#datatable-nhomquyen").on("click", ".polici", function(){
		var group = table.row($(this).closest("tr")).data();
		if (!group || permissionSaving) return;
		if (permissionLoad) permissionLoad.abort();
		$permissionSave.prop("disabled", true);
		$permissionModal.find(".modal-title").text("Phân quyền nhóm: " + group.tenNQ);
		$permissionModal.find(".modal-body").text("Đang tải quyền...");
		$permissionModal.modal({backdrop: "static"});
		permissionLoad = $.ajax({
			url: $("#ULocal").val() + "nhomquyen/phanquyen/",
			type: "POST",
			data: {maNQ: group.maNQ},
			dataType: "html",
			success: function(html){
				$permissionModal.find(".modal-body").html(html);
				var $form = $permissionModal.find("#frmQuyen");
				if ($form.length !== 1 || String($form.find('[name="username"]').val()) !== String(group.maNQ)) {
					$permissionModal.find(".modal-body").text("Không thể tải nhóm quyền. Vui lòng thử lại.");
					return;
				}
				$permissionSave.prop("disabled", false);
			},
			error: function(xhr, status){
				if (status !== "abort") $permissionModal.find(".modal-body").text("Không thể tải quyền nhóm. Vui lòng thử lại.");
			}
		});
	});

	$permissionModal.on("hide.bs.modal", function(event){
		if (permissionSaving) event.preventDefault();
		else if (permissionLoad) permissionLoad.abort();
	});

	$permissionSave.on("click", function(){
		var $form = $permissionModal.find("#frmQuyen");
		if (permissionSaving || $form.length !== 1 || !$form.find('[name="username"]').val()) return;
		if (!confirm("Lưu quyền nhóm và cập nhật quyền của tất cả người dùng thuộc nhóm? Quyền đã phân riêng sẽ được thay thế bằng quyền mới của nhóm.")) return;
		var data = $form.serialize();
		permissionSaving = true;
		$permissionSave.prop("disabled", true);
		$form.find("input[type=checkbox]").prop("disabled", true);
		$.ajax({
			type: "POST",
			url: $("#ULocal").val() + "nhomquyen/savePhanquyen/",
			data: data,
			dataType: "json",
			success: function(result){
				if (result && result.success === true) {
					permissionSaving = false;
					$permissionModal.modal("hide");
					table.ajax.reload(hiddenButton, false);
					modalAlert("Đã lưu và đồng bộ quyền cho người dùng thuộc nhóm.");
				} else {
					alert("Không thể lưu đầy đủ quyền nhóm. Vui lòng thử lại.");
				}
			},
			error: function(xhr){
				var result = xhr.responseJSON;
				var message = result && typeof result.message === "string" ? result.message : "Không thể lưu quyền nhóm. Vui lòng thử lại.";
				alert(message);
			},
			complete: function(){
				permissionSaving = false;
				$permissionSave.prop("disabled", false);
				$form.find("input[type=checkbox]").prop("disabled", false);
			}
		});
	});

	var $addModal = $("#modal-add-nhomquyen");
	var $addForm = $("#form-add-nhomquyen");
	var $addError = $("#new-nhomquyen-error");
	var adding = false;
	var editingId = 0;
	$("#datatable-nhomquyen").on("click", ".edit", function(){
		var $row = $(this).closest("tr");
		var group = table.row($row).data();
		if (!group || adding) return;
		editingId = group.maNQ;
		$addModal.find(".modal-title").text("Sửa nhóm quyền");
		$("#new-nhomquyen-name").val(group.tenNQ);
		$addError.hide();
		$addModal.modal({backdrop: "static"});
	});
	$("#btn-add-nhomquyen").on("click", function(){
		editingId = 0;
		$addModal.find(".modal-title").text("Thêm nhóm quyền");
		$addForm[0].reset();
		$addError.hide();
		$addModal.modal({backdrop: "static"});
	});
	$addModal.on("shown.bs.modal", function(){
		$("#new-nhomquyen-name").focus();
	}).on("hide.bs.modal", function(event){
		if (adding) event.preventDefault();
	});
	$addForm.on("submit", function(event){
		event.preventDefault();
		if (adding) return;
		var name = $.trim($("#new-nhomquyen-name").val());
		if (!name) {
			$addError.text("Vui lòng nhập tên nhóm quyền.").show();
			return;
		}
		adding = true;
		$addError.hide();
		$addForm.find("button[type=submit]").prop("disabled", true);
		$.ajax({
			url: $("#ULocal").val() + "nhomquyen/save/",
			type: "POST",
			dataType: "json",
			data: {id: editingId, data: JSON.stringify([name])},
			success: function(result){
				if (result && result.message && result.message.flag === true) {
					adding = false;
					$addModal.modal("hide");
					table.ajax.reload(hiddenButton);
					modalAlert(editingId ? "Cập nhật nhóm quyền thành công." : "Thêm nhóm quyền thành công.");
				} else {
					$addError.text(result && result.message && result.message.errorMessage || "Không thể lưu nhóm quyền.").show();
				}
			},
			error: function(){
				$addError.text("Không thể lưu nhóm quyền. Vui lòng thử lại.").show();
			},
			complete: function(){
				adding = false;
				$addForm.find("button[type=submit]").prop("disabled", false);
			}
		});
	});

	$("#btnSearch").click(function(){
		$('#datatable-nhomquyen').DataTable().ajax.reload(hiddenButton);		
	});

	$("#btnReset").click(function(){		
		$("#maNQ").val("");
		$("#tenNQ").val("");
    });
});	
function hiddenButton(){
	$("#btn-add-nhomquyen").toggle($("#role-nhomquyen-save").val() === "true");
	if($("#role-nhomquyen-save").val() == "false"){
		$(".add-new").hide();
		$(".edit").hide();
		$(".save").hide();
	}
	if($("#role-nhomquyen-delete").val() == "false"){
		$(".delete").hide();				
	}
	if($("#role-nhomquyen-phanquyen").val() == "false"){
		$(".polici").hide();
	}		
}
