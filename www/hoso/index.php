<?php $hosoScopeAll = $request->getAttribute('hosoScopeAll') === true; ?>
<div class="x_panel hoso-page" data-scope-all="<?=$hosoScopeAll ? '1' : '0'?>">
    <div class="x_title">
        <h2>Hồ sơ XML <?=$hosoScopeAll ? 'toàn viện' : 'theo khoa'?></h2>
        <div class="pull-right">
            <button type="button" id="hoso-open-upload" class="btn btn-primary"><i class="fa fa-plus"></i> Thêm file XML</button>
            <button type="button" id="hoso-export" class="btn btn-success"><i class="fa fa-file-excel-o"></i> Xuất Excel</button>
            <button type="button" id="hoso-delete-selected" class="btn btn-danger" disabled><i class="fa fa-trash"></i> Xóa đã chọn (<span id="hoso-selected-count" aria-live="polite">0</span>)</button>
        </div>
        <div class="clearfix"></div>
    </div>
    <div class="x_content">
        <div class="row hoso-filters">
            <div class="col-sm-2">
                <label id="hoso-period-label">Xem theo</label>
                <div id="hoso-period" role="group" aria-labelledby="hoso-period-label">
                    <div class="radio">
                        <label><input type="radio" name="hoso-period" value="month"> Tháng</label>
                    </div>
                    <div class="radio">
                        <label><input type="radio" name="hoso-period" value="day" checked> Ngày</label>
                    </div>
                </div>
            </div>
            <div class="col-sm-3" id="hoso-day-filter">
                <label for="hoso-date">Ngày cập nhật hồ sơ</label>
                <input type="text" class="form-control" id="hoso-date" lang="vi-VN" autocomplete="off"
                       data-today="<?=htmlspecialchars($request->getAttribute('hosoDate'), ENT_QUOTES, 'UTF-8')?>"
                       value="<?=htmlspecialchars(date('d/m/Y', strtotime($request->getAttribute('hosoDate'))), ENT_QUOTES, 'UTF-8')?>">
            </div>
            <div class="col-sm-3" id="hoso-month-filter" style="display:none">
                <label for="hoso-month">Tháng cập nhật hồ sơ</label>
                <input type="text" class="form-control" id="hoso-month" lang="vi-VN" autocomplete="off" disabled
                       value="<?=htmlspecialchars(date('m/Y', strtotime($request->getAttribute('hosoDate'))), ENT_QUOTES, 'UTF-8')?>">
            </div>
        </div>
        <section class="file-statistics-section" aria-labelledby="hoso-stat-title">
            <div class="file-statistics-header">
                <h3 id="hoso-stat-title">Thống kê theo ngày</h3>
            </div>
            <div class="file-statistics" aria-live="polite">
                <div class="file-stat-card file-stat-total">
                    <i class="fa fa-files-o" aria-hidden="true"></i>
                    <div><strong id="hoso-total">0</strong><span>Tổng hồ sơ</span></div>
                </div>
                <div class="file-stat-card file-stat-success">
                    <i class="fa fa-check-circle" aria-hidden="true"></i>
                    <div><strong id="hoso-stat-success">0</strong><span>Thành công</span></div>
                </div>
                <div class="file-stat-card file-stat-failed">
                    <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
                    <div><strong id="hoso-stat-failed">0</strong><span>Có lỗi</span></div>
                </div>
                <div class="file-stat-card file-stat-warning">
                    <i class="fa fa-warning" aria-hidden="true"></i>
                    <div><strong id="hoso-stat-warning">0</strong><span>Cảnh báo</span></div>
                </div>
                <div class="file-stat-card file-stat-processing">
                    <i class="fa fa-refresh" aria-hidden="true"></i>
                    <div><strong id="hoso-stat-processing">0</strong><span>Đang xử lý</span></div>
                </div>
            </div>
        </section>
        <div class="row file-search-row">
            <div class="col-md-8 col-sm-9 col-xs-12">
                <label for="hoso-search" class="sr-only">Tìm kiếm</label>
                <div class="input-group">
                    <input type="search" class="form-control" id="hoso-search" placeholder="Mã BN, mã BHYT, địa chỉ, tên trường... (<?=$hosoScopeAll ? 'toàn viện' : 'trong khoa'?>)" maxlength="200" autocomplete="off">
                    <span class="input-group-btn">
                        <button type="button" id="hoso-refresh" class="btn btn-primary"><i class="fa fa-refresh"></i> Làm mới danh sách</button>
                    </span>
                </div>
            </div>
        </div>
        <div class="hoso-drop-target" id="hoso-table-area">
            <table id="hoso-table" class="table table-striped table-bordered" width="100%">
                <thead><tr>
                    <th class="text-center"><input type="checkbox" class="hoso-select-all" aria-label="Chọn tất cả hồ sơ có thể xóa trên trang này" title="Chọn tất cả trên trang này" disabled></th>
                    <th class="text-center">STT</th>
                    <th>Mã BN</th>
                    <th>Mã thẻ BHYT</th>
                    <th>Ngày sinh</th>
                    <th>Giới tính</th>
                    <th>Điều trị từ</th>
                    <th>Đến</th>
                    <th>Số lượng lỗi</th>
                    <th>Tên trường</th>
                    <th class="text-right">Số tiền</th>
                    <th class="text-center">Thao tác</th>
                </tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>

<input type="hidden" id="hoso-csrf" value="<?=htmlspecialchars($request->getAttribute('hosoCsrf'), ENT_QUOTES, 'UTF-8')?>">

<?php
$filePopup = array(
    'idPrefix' => 'hoso',
    'title' => 'Thêm hồ sơ XML' . ($hosoScopeAll ? '' : ' vào khoa của bạn'),
    'fileType' => 'XML',
    'accept' => '.xml,text/xml,application/xml',
    'maxFiles' => $request->getAttribute('importLimit') ?: null,
    'help' => ($hosoScopeAll
        ? 'Khoa của hồ sơ được xác định theo MA_KHOA trong XML1.'
        : 'Các file phải thuộc khoa của tài khoản (theo MA_KHOA trong XML1).')
        . ' File được đưa vào hàng đợi và xử lý tự động.'
);
require __DIR__ . '/../View/partials/file-processing-popup.php';
?>

<div class="modal fade" id="hoso-view-modal" tabindex="-1" role="dialog" aria-labelledby="hoso-view-title">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h4 id="hoso-view-title" class="modal-title">Lỗi và cảnh báo hồ sơ</h4>
                <button type="button" class="close" data-dismiss="modal" aria-label="Đóng"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div id="hoso-view-error" class="alert alert-danger" role="alert" style="display:none"></div>
                <div id="hoso-view-content" style="display:none">
                    <section class="hoso-patient-panel" aria-label="Thông tin bệnh nhân">
                        <h4><i class="fa fa-user" aria-hidden="true"></i> Thông tin bệnh nhân</h4>
                        <div class="hoso-patient-grid">
                            <div><span>Họ tên</span><strong id="hoso-patient-name">-</strong></div>
                            <div><span>Mã bệnh nhân</span><strong id="hoso-patient-code">-</strong></div>
                            <div><span>Mã thẻ BHYT</span><strong id="hoso-patient-insurance">-</strong></div>
                            <div><span>Ngày sinh</span><strong id="hoso-patient-birth">-</strong></div>
                            <div><span>Giới tính</span><strong id="hoso-patient-gender">-</strong></div>
                            <div><span>Địa chỉ</span><strong id="hoso-patient-address">-</strong></div>
                            <div><span>Khoa quản lý</span><strong id="hoso-patient-khoa">-</strong></div>
                            <div class="hoso-patient-treatment"><span>Thời gian điều trị</span><strong id="hoso-patient-treatment">-</strong></div>
                        </div>
                    </section>
                    <div class="table-responsive hoso-view-table-scroll">
                        <table class="table table-striped table-bordered table-condensed">
                            <thead><tr><th class="text-center">STT</th><th>Tên trường</th><th>Giá trị</th><th>Nội dung lỗi/cảnh báo</th><th>Hướng xử lý</th></tr></thead>
                            <tbody id="hoso-errors"></tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Đóng</button>
            </div>
        </div>
    </div>
</div>
