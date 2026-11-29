/* DATA TABLES */
var table;		
var savingUsers = false;
function userDepartmentScoped() {
	return $('#datatable-user').attr('data-department-scoped') === '1';
}

function userCan(action) {
	return $('#role-user-' + action).val() === 'true';
}

function userNotice(text, isError) {
	Swal.fire({
		toast: true,
		position: 'top-end',
		icon: isError ? 'error' : 'success',
		titleText: text,
		showConfirmButton: false,
		timer: isError ? 7000 : 3500,
		timerProgressBar: true
	});
}

function userRequestError(xhr) {
	var response = xhr.responseJSON;
	if (!response && xhr.responseText) {
		try {
			response = JSON.parse(xhr.responseText);
		} catch (error) {
			response = null;
		}
	}
	var message = response && response.message;
	userNotice(message && message.errorMessage ? message.errorMessage :
		(xhr.status === 403 ? 'Bạn không có quyền thực hiện thao tác này.' : 'Không thể thực hiện thao tác. Vui lòng thử lại.'), true);
}

function userConfirm(text, callback) {
	Swal.fire({
		titleText: text,
		icon: 'question',
		showCancelButton: true,
		confirmButtonText: 'Đồng ý',
		cancelButtonText: 'Hủy'
	}).then(function(result) {
		if (result.isConfirmed || result.value === true) callback();
	});
}

function saveUserRows(rows) {
	if (savingUsers || !userCan('saveUser') || !rows.length || rows.filter(function() {
		return checkErrorData($(this));
	}).length) return;

	savingUsers = true;
	var controls = $('#datatable-user').closest('.dataTables_wrapper').find('button:enabled');
	controls.prop('disabled', true);
	var requests = rows.map(function() {
		var row = $(this);
		return $.ajax({
			url: $('#ULocal').val() + 'user/saveUser/',
			type: 'POST',
			dataType: 'json',
			data: {id: getRowId(row), data: JSON.stringify(getDataRow(row))}
		}).then(function(response) {
			if (!response.message || !response.message.flag) {
				userNotice(response.message && response.message.errorMessage || 'Không thể lưu người dùng.', true);
				return false;
			}
			row.find('input[name="id"]').val(response.id);
			setDataRow(row);
			row.find('td:eq(3)').text('***');
			row.find('.add').remove();
			row.find('.edit, .polici, .lock, .delete').show();
			return true;
		}, function(xhr) {
			userRequestError(xhr);
			return false;
		});
	}).get();

	$.when.apply($, requests).then(function() {
		var results = Array.prototype.slice.call(arguments);
		if (results.every(function(result) { return result === true; })) {
			userNotice('Đã cập nhật người dùng.', false);
			table.ajax.reload(hiddenButton);
		}
		savingUsers = false;
		controls.prop('disabled', false);
	});
}
function init_DataTables() {	
	//var url = $("#ULocal").val()+'user/getData/';
	// console.log('run_datatables');	
	table = $('#datatable-user').DataTable({
		"ajax": 
		{
			url: $("#ULocal").val()+'user/getData/',
			type: 'POST',
			data: function ( d ) {
				return $.extend( {}, d, {
					"fullName": $("#fullName").val(),
					"userName": $("#userName").val()					
				} );
			},
			error: userRequestError,
		},	
		"pageLength": $('#pageLength').val(),	
		"searching": false,
		"order": [[ 0, "desc" ]],
		scrollY:        '50vh',
        scrollCollapse: true,
		dom: '<"dt-toolbar">frtlpi',
		destroy: true,
		buttons: [						
			{
			  extend: "excel",
			  className: "btn-sm"
			},
			{
			  extend: "pdfHtml5",
			  className: "btn-sm"
			},
			{
			  extend: "print",
			  className: "btn-sm"
			}            
		],			
		responsive: true,
		bAutoWidth: false,	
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
				"width": '25%', 								
				"data" : "hoTen",
				"render": renderTextCell
			},
			{
				"targets": 2,
				"width": '15%',
				"data" : "username",
				"render": function ( data, type, row ) {
					if (type !== 'display') return type === 'filter' ? escapeHtml(data) : data;
					var value = escapeHtml(data);
					return '<input type="hidden" data-field="Input" value="'+value+'">'+value;
				}
			},
			{
				"targets": 3,
				"width": '15%',
				"data" : "password",
				"render": function ( data, type, row ) {					
					return '***';
				},
				"createdCell": function (td, cellData, rowData, row, col) {
					$(td).html('***');
				}
			},
			{
				"targets": 4,
				"width": '15%',
				"data" : "maNQ",
				"render": function ( data, type, row ) {
					var groupId = Number(data) || 0;
					var valueSelect = $("#nhomquyen option[value='"+groupId+"']").text();
					var field = $('#datatable-user').attr('data-department-scoped') === '1' ? ' data-field="Input"' : '';
					if (type !== 'display') return type === 'filter' ? escapeHtml(valueSelect) : valueSelect;
					return '<input type="hidden" id="selectid"'+field+' value="'+groupId+'">'+escapeHtml(valueSelect);
				}
			},	
			
			{
				"targets": 5,
				"width": '15%',
				"data": "id_khoa",
				"defaultContent": "",
				"render": function (data, type) {
					var value = data == null ? '' : String(data);
					var name = $('#khoa option').filter(function() { return this.value === value; }).text();
					if (type !== 'display') return type === 'filter' ? escapeHtml(name) : name;
					return '<input type="hidden" id="selectid" value="' + escapeHtml(value) + '">' + escapeHtml(name);
				}
			},
			{
				"targets": 6,
				"width": '10%',
				"className": "text-center",
				"responsivePriority": 1,
				"data" : "id",
				"defaultContent": "",
				"sortable": false,
				"render": function ( data, type, row ) {
					var save = "",update = "", del = "", id = "", polyci = "", lock="";
					id = '<input type="hidden" name = "id" id = "id" value="'+escapeHtml(data)+'">';
					if (row.canManage !== true) return id;
					// save = '<a id="btn-update" class="add" title="Lưu" data-toggle="tooltip"><i class="glyphicon glyphicon-floppy-disk"></i></a>';
					update = '<a class="edit" title="Sửa" data-toggle="tooltip"><i class="glyphicon glyphicon-pencil" style="color: #bc7bff;"></i></a> &nbsp';
					if(row["adminType"] == '0'){
						del = '<a class="delete" title="Xóa" data-toggle="tooltip"><i class="glyphicon glyphicon-trash" style="color: red;"></i></a>';					
						polyci = '<a class="polici" title="Phân quyền" data-toggle="tooltip"><i class="glyphicon glyphicon-globe" style="color: blue;"></i></a> &nbsp';
						lock = '<a class="lock" title="Mở Khóa người dùng" data-toggle="tooltip" data-id="'+escapeHtml(row["nd_block"])+'"><i class="fa fa-lock" style="color: #dbb14e;"></i></a> &nbsp';
						if(row["nd_block"]=='0') {
							lock = '<a class="lock" title="Khóa người dùng" data-toggle="tooltip" data-id="'+escapeHtml(row["nd_block"])+'"><i class="fa fa-unlock" style="color: #dbb14e;"></i></a> &nbsp';
						}						
					}
					return [id, userCan('saveUser') ? update : '',
						!userDepartmentScoped() && userCan('phanquyen') ? polyci : '',
						row.isSelf === false && userCan('lock') ? lock : '',
						row.isSelf === false && !userDepartmentScoped() && userCan('deleteUser') ? del : ''].join('');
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
		initComplete: function(){
			$("div.dt-toolbar").html('<button type="button" class="btn btn-info add-new"><i class="fa fa-plus"></i> Thêm mới</button>' +
			 '<button type="button" class="btn btn-info save"><i class="fa fa-floppy-o"></i> Cập nhật</button>');   
			hiddenButton();	
			// Append table with add row form on add new button click
			$(".add-new").click(function(){				
				addRowInput($('#datatable-user'),1);				
				if ($('#datatable-user').attr('data-department-scoped') === '1') {
					var groupId = Number($('#datatable-user').attr('data-default-user-group')) || 0;
					var groupName = groupId ? $("#nhomquyen option[value='"+groupId+"']").text() : 'Không tìm thấy nhóm quyền Người dùng';
					$('#datatable-user tbody tr:first td:eq(4)').html('<input type="hidden" data-field="Input" value="'+groupId+'">'+escapeHtml(groupName));
				}
			});
			
			// save new row
			$(".save").click(function(){	
				saveUserRows($('#datatable-user tbody tr').filter(function() {
					return $(this).find('[data-field="Input"]').length && getRowId($(this)) === '';
				}));
			});
		}	
	});	
};

$(document).ready(function() {				
		
	init_DataTables();		
	
	$('[data-toggle="tooltip"]').tooltip();				
	// update data
	$(document).on("click", ".add", function(){			
		saveUserRows($(this).closest('tr'));
	});
	
	// Edit row on edit button click
	$(document).on("click", ".edit", function(){	
		if (savingUsers || !userCan('saveUser')) return;
		save = '<a id="btn-update" class="add" title="Lưu" data-toggle="tooltip"><i class="glyphicon glyphicon-floppy-disk" style="color: green;"></i></a>';
		var $row = $(this).closest('tr');
		var user = table.row($row).data();
		if (!user || user.canManage !== true) return;
		var groupId = $row.find('td:eq(4) input[type="hidden"]').val();
		var groupName = $row.find('td:eq(4)').text();
		addInput($('#datatable-user'), $row);
		if (Number(user.adminType) !== 0) {
			$row.find('td:eq(4)').html('<input type="hidden" data-field="Input" value="'+escapeHtml(groupId)+'">'+escapeHtml(groupName));
		} else if (groupId === '0') {
			$row.find('td:eq(4) select').val('0');
		}
		$(this).closest('tr').find(".edit, .polici, .lock, .delete").toggle();			
		$(this).closest('tr').find("td:eq(6)").append(save);
	});
	
	// Delete row on delete button click
	$(document).on("click", ".delete", function(){
		if (userDepartmentScoped() || !userCan('deleteUser')) return;
		var user = table.row($(this).closest('tr')).data();
		if (!user || user.isSelf !== false || user.canManage !== true || Number(user.adminType) !== 0) return;
		var id = getId($(this));
		userConfirm('Bạn có chắc muốn xóa người dùng này?', function() {
			$.ajax({
				url: $('#ULocal').val() + 'user/deleteUser/',
				type: 'POST',
				dataType: 'json',
				data: {id: id},
				error: userRequestError,
				success: function(response) {
					if (response === true) {
						userNotice('Đã xóa người dùng.', false);
						table.ajax.reload(hiddenButton);
					}
				}
			});
		});
	});
	
	// Lock user
	$(document).on("click", ".lock", function(){
		if (!userCan('lock')) return;
		var user = table.row($(this).closest('tr')).data();
		if (!user || user.isSelf !== false || user.canManage !== true || Number(user.adminType) !== 0) return;
		var maUser = getId($(this));
		var lock = $(this).attr("data-id");
		userConfirm('Bạn có chắc muốn khóa/mở khóa người dùng này?', function() {
			url = $("#ULocal").val()+'user/lockUser/';
				// Save data
			$.ajax({
				url: url,
				data: {						
						'maUser' : maUser,
						'lock' : lock
					  },
				type: 'POST',
				dataType : "json",
				cache: false,
				//async: false,
				error: userRequestError,
				success : function(json) {	
					table.ajax.reload(hiddenButton);
				}
			});			
		});
	});

	$(document).on("click", ".polici", function(){
		if (userDepartmentScoped() || !userCan('phanquyen')) return;
		var tr = $(this).closest('tr');
		var row = table.row( tr );
		
		$("#modal-phanquyen").modal({
			backdrop: "static"					
		});

		$("#modal-phanquyen .modal-title").text("Phân quyền người dùng : " + row.data().username);
		
		var maUser = getId($(this)); 
		
		url = $("#ULocal").val()+'user/phanquyen/';
			// Save data
		$.ajax({
			url: url,
			data: {						
					'maUser' : maUser
				  },
			type: 'POST',
			dataType : "text",
			cache: false,
			//async: false,
			error: function(xhr){
				$("#modal-phanquyen").modal('hide');
				userRequestError(xhr);
			},
			success : function(htmlText) {	
				$("#modal-phanquyen .modal-body").html(htmlText);
				$("#username").val(row.data().username);
			}
		});
	});		
	
	$(document).on("click", ".save-hang-modal", function(){
		if (userDepartmentScoped() || !userCan('phanquyen')) return;
		userConfirm('Bạn có chắc muốn phân quyền cho người dùng này?', function() {
			url = $("#ULocal").val()+'user/savePhanquyen/';
			$.ajax({
				type: 'post',
				url: url,
				data: $('#frmQuyen').serialize(),
				dataType : "JSON",
				cache: false,			
				error: userRequestError,
				success: function (json) {
					$("#modal-phanquyen").modal('hide');
					userNotice('Đã lưu quyền cho người dùng.', false);
				}
			});
		});
	});
	
	$("#btnSearch").click(function(){
		$('#datatable-user').DataTable().ajax.reload(hiddenButton);		
	});

	$("#btnReset").click(function(){		
		$("#fullName").val("");
		$("#userName").val("");
    });
});	
function hiddenButton(){
	if($("#role-user-saveUser").val() == "false"){
		$(".add-new").hide();
		$(".edit").hide();
		$(".save").hide();
	}
	if(userDepartmentScoped() || !userCan('deleteUser')){
		$(".delete").hide();				
	}
	if(userDepartmentScoped() || !userCan('phanquyen')){
		$(".polici").hide();
	}	
	if (!userCan('lock')) {
		$(".lock").hide();
	}
}	
