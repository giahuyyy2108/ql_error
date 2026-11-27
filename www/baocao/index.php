<?php $assignedReportKhoa = (string) $request->getAttribute('assignedReportKhoa'); ?>
<div class="x_panel report-page">
    <div class="x_title">
        <h2><i class="fa fa-line-chart"></i> Báo cáo và thống kê</h2>
        <div class="clearfix"></div>
    </div>
    <div class="x_content">
        <div id="report-loading-overlay" class="report-loading-overlay" aria-hidden="true">
            <div class="report-loading-box" role="status" aria-live="polite">
                <i class="fa fa-spinner fa-spin" aria-hidden="true"></i>
                <strong id="report-loading-text">Đang xử lý báo cáo...</strong>
                <span>Vui lòng chờ và không đóng trang.</span>
            </div>
        </div>
        <section class="report-card">
            <div class="row report-filter-row">
                <div class="col-sm-3 col-md-2">
                    <label for="report-type">Loại báo cáo</label>
                    <select id="report-type" class="form-control">
                        <option value="day">Theo ngày</option>
                        <option value="month">Theo tháng</option>
                        <option value="range">Từ ngày - đến ngày</option>
                    </select>
                </div>
                <div id="report-single-time-wrap" class="col-sm-3 col-md-2">
                    <label for="report-date">Thời gian</label>
                    <input id="report-date" type="text" class="form-control" autocomplete="off">
                    <input id="report-month" type="text" class="form-control" style="display:none" autocomplete="off">
                </div>
                <div id="report-range-wrap" class="col-sm-6 col-md-4" style="display:none">
                    <div class="row">
                        <div class="col-xs-6">
                            <label for="report-from-date">Từ ngày</label>
                            <input id="report-from-date" type="text" class="form-control" autocomplete="off">
                        </div>
                        <div class="col-xs-6">
                            <label for="report-to-date">Đến ngày</label>
                            <input id="report-to-date" type="text" class="form-control" autocomplete="off">
                        </div>
                    </div>
                </div>
                <div class="col-sm-3 col-md-2">
                    <label for="report-scope">Phạm vi</label>
                    <select id="report-scope" class="form-control"<?= $assignedReportKhoa !== '' ? ' disabled data-report-locked="1"' : '' ?>>
                        <?php if ($assignedReportKhoa === '') { ?>
                        <option value="hospital">Toàn viện</option>
                        <?php } ?>
                        <option value="khoa"<?= $assignedReportKhoa !== '' ? ' selected' : '' ?>>Theo khoa</option>
                    </select>
                </div>
                <div id="report-khoa-wrap" class="col-sm-3 col-md-3 report-khoa-slot">
                    <label for="report-khoa">Khoa</label>
                    <select id="report-khoa" class="form-control"<?= $assignedReportKhoa !== '' ? ' disabled data-report-locked="1"' : '' ?>>
                        <?php if ($assignedReportKhoa === '') { ?>
                        <option value="0">-- Chọn khoa --</option>
                        <?php } ?>
                        <?php foreach (($request->getAttribute('reportKhoaList') ?: array()) as $khoa) { ?>
                            <option value="<?=htmlspecialchars((string) $khoa['id'], ENT_QUOTES, 'UTF-8')?>"<?= $assignedReportKhoa === (string) $khoa['id'] ? ' selected' : '' ?>><?=htmlspecialchars((string) $khoa['ten'], ENT_QUOTES, 'UTF-8')?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-sm-3 col-md-3 report-actions">
                    <label for="report"> </label>
                    <button id="btn-export-report" type="button" class="btn btn-success btn-block">
                        <i class="fa fa-download"></i> Xuất Excel
                    </button>
                    <button id="btn-show-chart" type="button" class="btn btn-primary btn-block">
                        <i class="fa fa-refresh"></i> Xem biểu đồ
                    </button>
                </div>
            </div>
        </section>

        <section class="file-statistics-section" aria-label="Thống kê trạng thái hồ sơ">
            <div class="file-statistics-header">
                <h3>Thống kê theo báo cáo</h3>
            </div>
            <div class="file-statistics report-file-statistics">
                <div class="file-stat-card file-stat-total">
                    <i class="fa fa-files-o" aria-hidden="true"></i>
                    <div><strong id="report-stat-total">0</strong><span>Tổng file</span></div>
                </div>
                <div class="file-stat-card file-stat-success">
                    <i class="fa fa-check-circle" aria-hidden="true"></i>
                    <div><strong id="report-stat-fixed">0</strong><span>Đã sửa</span></div>
                </div>
                <div class="file-stat-card file-stat-failed">
                    <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
                    <div><strong id="report-stat-unfixed">0</strong><span>Chưa sửa</span></div>
                </div>
                <div class="file-stat-card file-stat-warning">
                    <i class="fa fa-repeat" aria-hidden="true"></i>
                    <div><strong id="report-stat-retry">0</strong><span>Sửa chưa đạt</span></div>
                </div>
                <div class="file-stat-card file-stat-success">
                    <i class="fa fa-check" aria-hidden="true"></i>
                    <div><strong id="report-stat-valid">0</strong><span>Không lỗi</span></div>
                </div>
                <div class="file-stat-card">
                    <i class="fa fa-question-circle" aria-hidden="true"></i>
                    <div><strong id="report-stat-unknown">0</strong><span>Chưa xác định</span></div>
                </div>
            </div>
        </section>

        <section class="report-card report-chart-card">
            <div class="chart-container">
                <canvas id="report-error-chart"></canvas>
                <div id="report-chart-empty" class="report-chart-empty">Chọn phạm vi rồi bấm “Xem biểu đồ”.</div>
            </div>
            <div class="report-chart-legend"><span class="legend-error"></span> Lỗi <span class="legend-warning"></span> Cảnh báo</div>
            <div id="report-file-list" class="report-file-list"></div>
        </section>

        <div id="report-message" class="alert alert-info report-message">Chọn thời gian và chức năng cần thực hiện.</div>
    </div>
</div>

<div class="modal" id="report-detail-modal" tabindex="-1" role="dialog" aria-labelledby="report-detail-title">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h4 class="modal-title" id="report-detail-title">Chi tiết hồ sơ</h4>
                <button type="button" class="close" data-dismiss="modal" aria-label="Đóng"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div id="report-detail-message" class="alert alert-info" role="status"></div>
                <div id="report-detail-content" style="display:none">
                    <div class="report-detail-meta">
                        <div><span>Họ tên bệnh nhân</span><strong id="report-detail-patient-name"></strong></div>
                        <div><span>Mã bệnh nhân</span><strong id="report-detail-mabn"></strong></div>
                        <div><span>Khoa phòng</span><strong id="report-detail-khoa"></strong></div>
                        <div><span>Ngày sinh</span><strong id="report-detail-birth"></strong></div>
                        <div><span>Giới tính</span><strong id="report-detail-gender"></strong></div>
                        <div><span>Mã thẻ BHYT</span><strong id="report-detail-insurance"></strong></div>
                        <div><span>Mã số BHXH</span><strong id="report-detail-social-insurance"></strong></div>
                        <div><span>Ngày vào</span><strong id="report-detail-admission"></strong></div>
                        <div><span>Ngày ra</span><strong id="report-detail-discharge"></strong></div>
                        <div class="report-detail-address"><span>Địa chỉ</span><strong id="report-detail-address"></strong></div>
                    </div>
                    <div class="report-detail-summary" aria-label="Tình trạng hồ sơ">
                        <div><span>Trạng thái hồ sơ</span><strong id="report-detail-status"></strong></div>
                        <div><span>Tổng số lỗi</span><strong id="report-detail-error-count" class="text-danger"></strong></div>
                        <div><span>Tổng số cảnh báo</span><strong id="report-detail-warning-count" class="text-warning"></strong></div>
                        <div><span>Số lần sửa</span><strong id="report-detail-correction-count"></strong></div>
                        <div><span>Thời điểm sửa đạt</span><strong id="report-detail-corrected-at"></strong></div>
                    </div>
                    <ul class="nav nav-tabs report-detail-tabs" role="tablist">
                        <li class="nav-item" role="presentation"><button type="button" class="nav-link active" id="report-detail-error-tab" role="tab" aria-controls="report-detail-error-pane" aria-selected="true"><i class="fa fa-list-alt"></i> Chi tiết lỗi</button></li>
                        <li class="nav-item" role="presentation"><button type="button" class="nav-link" id="report-detail-audit-tab" role="tab" aria-controls="report-detail-audit-pane" aria-selected="false"><i class="fa fa-history"></i> Nhật ký sửa lỗi</button></li>
                    </ul>
                    <div class="report-detail-panels">
                        <div id="report-detail-error-pane" role="tabpanel" aria-labelledby="report-detail-error-tab">
                            <div class="table-responsive report-detail-scroll">
                                <table class="table table-bordered table-condensed">
                                    <thead><tr><th>STT</th><th>XML</th><th>Tên trường</th><th>Giá trị</th><th>Nội dung</th><th>Hướng xử lý</th></tr></thead>
                                    <tbody id="report-detail-errors"></tbody>
                                </table>
                            </div>
                        </div>
                        <div id="report-detail-audit-pane" role="tabpanel" aria-labelledby="report-detail-audit-tab" hidden>
                            <div class="report-detail-scroll audit-table-wrap">
                                <table class="table table-condensed audit-table">
                                    <thead><tr><th>Thời gian</th><th>Thao tác</th><th>Người dùng</th><th>Khoa</th><th>Trạng thái trước → sau</th><th>Lỗi trước → sau</th><th>Cảnh báo trước → sau</th><th>Thời gian xử lý</th><th>Chi tiết lỗi</th></tr></thead>
                                    <tbody id="report-detail-audit"></tbody>
                                </table>
                            </div>
                            <div id="report-detail-audit-pager" class="report-detail-audit-pager" style="display:none">
                                <span id="report-detail-audit-page-info" role="status" aria-live="polite"></span>
                                <div class="btn-group">
                                    <button type="button" id="report-detail-audit-prev" class="btn btn-sm btn-default">‹ Trước</button>
                                    <button type="button" id="report-detail-audit-next" class="btn btn-sm btn-default">Sau ›</button>
                                </div>
                                <button type="button" id="report-detail-audit-retry" class="btn btn-sm btn-default" style="display:none">Tải lại</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal">Đóng</button></div>
        </div>
    </div>
</div>
