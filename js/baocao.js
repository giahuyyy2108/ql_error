(function ($) {
    var reportChart, chartSignature, reportPageRequest, reportGeneration = 0;
    var reportDetailRequest, reportDetailGeneration = 0;
    var reportAuditRequest, reportAuditParams, reportAuditLoaded = false;
    var reportAuditPage = 1, reportAuditPages = 1, reportAuditPageSize = 20;
    var reportStatuses = {0: 'Không lỗi', 1: 'Chưa sửa', 2: 'Sửa chưa đạt', 3: 'Đã sửa'};
    var reportStatusClasses = {0: 'text-success', 1: 'text-danger', 2: 'text-warning', 3: 'text-success'};
    var reportDetailModal = $('#report-detail-modal').appendTo(document.body);
    var reportMoneyFormatter = new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 4 });
    function reportMoney(value) {
        if (value == null || String(value).trim() === '') return '-';
        var amount = Number(value);
        return Number.isFinite(amount) ? reportMoneyFormatter.format(amount) : '-';
    }
    function cancelReportDetail() {
        reportDetailGeneration++;
        if (reportDetailRequest) reportDetailRequest.abort();
        if (reportAuditRequest) reportAuditRequest.abort();
        reportDetailRequest = null;
        reportAuditRequest = null;
        reportAuditParams = null;
        reportAuditLoaded = false;
        reportAuditPage = reportAuditPages = 1;
        $('#report-detail-audit-pager, #report-detail-audit-retry').hide();
    }
    reportDetailModal.on('hide.bs.modal', cancelReportDetail);
    function showReportDetailTab(tab) {
        var audit = tab === 'audit';
        $('#report-detail-error-tab').toggleClass('active', !audit).attr('aria-selected', String(!audit));
        $('#report-detail-audit-tab').toggleClass('active', audit).attr('aria-selected', String(audit));
        $('#report-detail-error-pane').prop('hidden', audit);
        $('#report-detail-audit-pane').prop('hidden', !audit);
        if (audit && !reportAuditLoaded) loadReportAudit(reportAuditPage);
    }
    $('#report-detail-error-tab').on('click', function () { showReportDetailTab('error'); });
    $('#report-detail-audit-tab').on('click', function () { showReportDetailTab('audit'); });
    $('#report-detail-audit-prev').on('click', function () {
        if (reportAuditPage > 1) loadReportAudit(reportAuditPage - 1);
    });
    $('#report-detail-audit-next').on('click', function () {
        if (reportAuditPage < reportAuditPages) loadReportAudit(reportAuditPage + 1);
    });
    $('#report-detail-audit-retry').on('click', function () { loadReportAudit(reportAuditPage); });

    function reportDetailText(value) {
        return value == null || typeof value === 'object' || String(value).trim() === '' ? '-' : String(value).trim();
    }

    function reportDetailDate(value) {
        var valueText = reportDetailText(value);
        var match = /^(\d{4})[-\/]?(\d{2})[-\/]?(\d{2})(?:\d{4}(?:\d{2})?|[T\s].*)?$/.exec(valueText);
        if (match) return match[3] + '/' + match[2] + '/' + match[1];
        match = /^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/.exec(valueText);
        return match ? ('0' + match[1]).slice(-2) + '/' + ('0' + match[2]).slice(-2) + '/' + match[3] : valueText;
    }

    function auditTransition(before, after, labels) {
        function format(value) {
            return value == null ? '—' : (labels ? (labels[value] || '—') : String(value));
        }
        return before == null && after == null ? '—' : format(before) + ' → ' + format(after);
    }

    function loadReportAudit(page) {
        if (!reportAuditParams || reportAuditRequest) return;
        var generation = reportDetailGeneration;
        var body = $('#report-detail-audit');
        var pager = $('#report-detail-audit-pager');
        var prev = $('#report-detail-audit-prev'), next = $('#report-detail-audit-next');
        var retry = $('#report-detail-audit-retry');
        var info = $('#report-detail-audit-page-info');
        var actions = {CREATE: 'Import hồ sơ', UPDATE: 'Thay thế hồ sơ', REVALIDATE: 'Kiểm tra lại',
            REVALIDATE_BEFORE: 'Trước khi kiểm tra lại', DELETE: 'Xóa hồ sơ'};
        function showMessage(message) {
            body.empty().append($('<tr>').append($('<td colspan="9" class="text-center">').text(message)));
        }
        function showError(message) {
            reportAuditLoaded = false;
            reportAuditPage = page;
            showMessage(message);
            info.text('Không tải được trang ' + page);
            retry.show();
        }
        reportAuditLoaded = false;
        pager.show();
        prev.add(next).prop('disabled', true);
        retry.hide();
        info.text('Đang tải trang ' + page + '...');
        showMessage('Đang tải nhật ký sửa lỗi...');
        reportAuditRequest = $.getJSON('../baocao/getErrorReport/', $.extend({}, reportAuditParams, {page: page, page_size: reportAuditPageSize}))
            .done(function (response) {
                if (generation !== reportDetailGeneration) return;
                var data = response.data;
                if (!response.success || !data || !Array.isArray(data.rows)) {
                    showError(response.message || 'Không thể tải nhật ký sửa lỗi.');
                    return;
                }
                reportAuditLoaded = true;
                reportAuditPage = Number(data.page) || 1;
                reportAuditPages = Math.max(1, Math.ceil(Number(data.total) / Number(data.page_size)));
                info.text('Trang ' + reportAuditPage + '/' + reportAuditPages + ' · ' + Number(data.total).toLocaleString('vi-VN') + ' bản ghi');
                prev.prop('disabled', reportAuditPage <= 1);
                next.prop('disabled', reportAuditPage >= reportAuditPages);
                body.empty();
                if (!data.rows.length) {
                    showMessage('Chưa có nhật ký sửa lỗi.');
                    return;
                }
                data.rows.forEach(function (log) {
                    var row = $('<tr>').appendTo(body);
                    [log.created_at, actions[log.action] || log.action, log.username, log.khoa_name,
                        auditTransition(log.old_status, log.new_status, reportStatuses),
                        auditTransition(log.old_error_count, log.new_error_count),
                        auditTransition(log.old_warning_count, log.new_warning_count),
                        log.duration_ms == null ? '—' : Number(log.duration_ms).toLocaleString('vi-VN') + ' ms'
                    ].forEach(function (value) {
                        $('<td>').text(value == null || value === '' ? '—' : value).appendTo(row);
                    });
                    $('<td class="audit-detail-value">').addClass(log.error_detail ? 'is-error' : 'is-ok')
                        .text(log.error_detail || '—').appendTo(row);
                });
            }).fail(function (_, status) {
                if (generation !== reportDetailGeneration || status === 'abort') return;
                showError('Không thể tải nhật ký sửa lỗi. Vui lòng thử lại.');
            }).always(function () {
                if (generation === reportDetailGeneration) reportAuditRequest = null;
            });
    }

    function openReportDetail(id, params) {
        cancelReportDetail();
        var generation = reportDetailGeneration;
        var modal = reportDetailModal;
        var message = $('#report-detail-message').removeClass('alert-danger').addClass('alert-info').text('Đang tải chi tiết hồ sơ...').show();
        $('#report-detail-content').hide();
        $('#report-detail-errors').empty();
        $('#report-detail-audit').empty();
        showReportDetailTab('error');
        modal.modal('show');
        reportDetailRequest = $.getJSON('../baocao/getErrorReport/', $.extend({}, params, { mode: 'file_detail', id: id }))
            .done(function (response) {
                if (generation !== reportDetailGeneration) return;
                if (!response.success || !response.data) {
                    message.removeClass('alert-info').addClass('alert-danger').text(response.message || 'Không thể tải chi tiết hồ sơ.');
                    return;
                }
                var file = response.data;
                $('#report-detail-mabn').text(file.ma_bn || '-');
                $('#report-detail-khoa').text(file.khoa_name || file.id_khoa || '-');
                $('#report-detail-patient-name').text(reportDetailText(file.ho_ten));
                $('#report-detail-birth').text(reportDetailDate(file.ngay_sinh));
                var gender = reportDetailText(file.gioi_tinh);
                $('#report-detail-gender').text(gender === '1' ? 'Nam' : (gender === '2' ? 'Nữ' : gender));
                $('#report-detail-insurance').text(reportDetailText(file.ma_the_bhyt));
                $('#report-detail-social-insurance').text(reportDetailText(file.ma_so_bhxh));
                $('#report-detail-address').text(reportDetailText(file.dia_chi));
                $('#report-detail-admission').text(reportDetailDate(file.ngay_vao));
                $('#report-detail-discharge').text(reportDetailDate(file.ngay_ra));
                $('#report-detail-status').removeClass('text-success text-danger text-warning text-muted')
                    .addClass(reportStatusClasses[file.correction_status] || 'text-muted')
                    .text(reportStatuses[file.correction_status] || 'Không xác định');
                $('#report-detail-error-count').text(reportDetailText(file.error_count));
                $('#report-detail-warning-count').text(reportDetailText(file.warning_count));
                $('#report-detail-correction-count').text(reportDetailText(file.correction_count));
                $('#report-detail-corrected-at').text(reportDetailText(file.corrected_at));
                var body = $('#report-detail-errors').empty();
                var errors = Array.isArray(file.errors) ? file.errors : [];
                errors.forEach(function (error, index) {
                    var warning = String(error.severity || '').toLowerCase() === 'warning';
                    var row = $('<tr>').addClass(warning ? 'table-warning' : 'table-danger').appendTo(body);
                    [index + 1, error.xml, error.field, typeof error.value === 'object' ? JSON.stringify(error.value) : error.value,
                        (warning ? 'Cảnh báo: ' : '') + (error.message || ''), error.guidance || '-'].forEach(function (value) {
                        $('<td>').text(value == null || value === '' ? '—' : value).appendTo(row);
                    });
                });
                if (!errors.length) {
                    var emptyMessage = file.validation_available ? 'Không có lỗi hoặc cảnh báo hiện tại.' : 'Chưa có kết quả kiểm tra.';
                    if (Number(file.error_count) > 0 || Number(file.warning_count) > 0) emptyMessage = 'Hồ sơ có lỗi hoặc cảnh báo nhưng chưa có nội dung chi tiết được lưu.';
                    $('<tr>').append($('<td colspan="6" class="text-center">').text(emptyMessage)).appendTo(body);
                }
                message.hide();
                reportAuditParams = $.extend({}, params, { mode: 'file_audit', id: id });
                $('#report-detail-content').show();
                modal.modal('handleUpdate');
                if ($('#report-detail-audit-tab').hasClass('active')) loadReportAudit(1);
            }).fail(function (_, status) {
                if (generation !== reportDetailGeneration || status === 'abort') return;
                message.removeClass('alert-info').addClass('alert-danger').text('Không thể tải chi tiết hồ sơ. Vui lòng thử lại.');
            });
    }
    function renderReportChart(rules) {
        if (typeof Chart === 'undefined' || !document.getElementById('report-error-chart')) return;
        var signature = JSON.stringify(rules || {});
        if (signature === chartSignature) return;
        chartSignature = signature;
        var grouped = {}, ruleNames = {}, ruleSeverity = {}, ruleCosts = {};
        Object.keys(rules || {}).forEach(function (key) {
            var rule = rules[key];
            grouped[key] = Number(rule.count) || 0;
            ruleNames[key] = rule.name;
            ruleSeverity[key] = rule.severity;
            ruleCosts[key] = Number(rule.cost) || 0;
        });
        var items = Object.keys(grouped).sort(function (a, b) { return grouped[b] - grouped[a]; });
        var totalCount = Object.keys(grouped).reduce(function (sum, key) { return sum + grouped[key]; }, 0);
        if (reportChart) { reportChart.destroy(); reportChart = null; }
        $('#report-chart-empty').toggle(items.length === 0).text(items.length ? '' : 'Không có lỗi hoặc cảnh báo trong thời gian đã chọn.');
        if (!items.length) return;
        reportChart = new Chart(document.getElementById('report-error-chart').getContext('2d'), {
            type: 'bar',
            data: { labels: items.map(function (x) { return x === 'unknown' ? 'Rule: ?' : 'Rule: ' + x; }), datasets: [{ label: 'Tỷ lệ phát sinh', data: items.map(function (x) { return totalCount ? grouped[x] * 100 / totalCount : 0; }), backgroundColor: items.map(function (x) { return ruleSeverity[x] === 'warning' ? '#f0ad4e' : '#337ab7'; }) }] },
            options: { animation: { duration: 0 }, responsiveAnimationDuration: 0, responsive: true, maintainAspectRatio: false, legend: { display: false }, scales: { yAxes: [{ ticks: { beginAtZero: true, stepSize: 10, callback: function (value) { return value + '%'; } }, scaleLabel: { display: true, labelString: 'Tỷ lệ (%)' } }] },
                tooltips: { callbacks: { label: function (tooltipItem) {
                    var index = tooltipItem && tooltipItem.index != null ? tooltipItem.index : -1;
                    var id = index >= 0 && items[index] ? items[index] : 'unknown';
                    var percentage = totalCount ? (grouped[id] * 100 / totalCount) : 0;
                    var cost = Number(ruleCosts[id] || 0).toLocaleString('vi-VN');
                    return ' ' + (ruleNames[id] || 'Rule ' + id) + ': ' + grouped[id] + ' lượt (' + percentage.toFixed(1) + '%) | Chi phí ước tính: ' + cost + ' đồng';
                } } } }
        });
    }
    function renderReportFiles(statistics, params) {
        var box = $('#report-file-list');
        var generation = ++reportGeneration;
        if (reportPageRequest) reportPageRequest.abort();
        if ($.fn.DataTable && $.fn.DataTable.isDataTable('#report-file-table')) {
            $('#report-file-table').DataTable().destroy();
        }
        box.empty();
        var total = Number(statistics.total) || 0;
        $('#report-stat-total').text(total);
        $('#report-stat-unfixed').text(statistics.CHUA_SUA || 0);
        $('#report-stat-fixed').text(statistics.DA_SUA || 0);
        $('#report-stat-retry').text(statistics.SUA_CHUA_DAT || 0);
        $('#report-stat-valid').text(statistics.KHONG_LOI || 0);
        $('#report-stat-unknown').text(statistics.CHUA_XAC_DINH || 0);
        if (!total) { box.html('<div class="alert alert-warning">Không có file trong phạm vi đã chọn.</div>'); return; }
        function esc(value) { return String(value == null ? '' : value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
        function dateVi(value) {
            var text = String(value == null ? '' : value).replace(/\D/g, '');
            return text.length >= 8 ? text.substring(6, 8) + '/' + text.substring(4, 6) + '/' + text.substring(0, 4) : (value == null ? '' : value);
        }
        function rowData(file, index) {
            var rowClass = Number(file.error_count || 0) > 0 ? 'report-file-error' : (Number(file.warning_count || 0) > 0 ? 'report-file-warning' : '');
            var status = file.correction_status;
            var statusText = ({ CHUA_SUA: 'Chưa sửa', SUA_CHUA_DAT: 'Sửa chưa đạt', DA_SUA: 'Đã sửa', KHONG_LOI: 'Không lỗi' }[status] || 'Không xác định');
            var statusClass = ({ CHUA_SUA: 'label-danger', SUA_CHUA_DAT: 'label-warning', DA_SUA: 'label-success', KHONG_LOI: 'label-default' }[status] || 'label-default');
            return { cells: [index + 1, esc(file.ma_lk), esc(file.ma_bn), esc(dateVi(file.ngay_vao)),
                esc(dateVi(file.ngay_ra)), esc(file.error_fields || file.previous_error_detail || '-'),
                '<span class="label ' + statusClass + '">' + statusText + '</span>', reportMoney(file.total_amount),
                '<button type="button" class="btn btn-xs btn-info report-view-detail" data-id="' + Number(file.id) + '" title="Xem chi tiết hồ sơ"><i class="fa fa-eye" aria-hidden="true"></i> Chi tiết</button>'], rowClass: rowClass };
        }
        box.html('<h4>Danh sách file theo phạm vi thống kê (' + total + ')</h4><div class="alert alert-danger report-page-error" style="display:none"></div><div class="table-responsive"><table id="report-file-table" class="table table-bordered table-striped table-condensed" style="width:100%"><thead><tr><th>STT</th><th>Mã liên kết</th><th>Mã BN</th><th>Điều trị từ</th><th>Điều trị đến</th><th>Lỗi phát sinh</th><th>Trạng thái</th><th>Số tiền (đ)</th><th>Thao tác</th></tr></thead><tbody></tbody></table></div>');
        box.off('click.reportDetail').on('click.reportDetail', '.report-view-detail', function () {
            var id = Number($(this).attr('data-id'));
            if (Number.isInteger(id) && id > 0) openReportDetail(id, params);
        });
        function loadPage(request, callback) {
            if (reportPageRequest) reportPageRequest.abort();
            box.find('.report-page-error').hide();
            function failed(message) {
                box.find('.report-page-error').text(message || 'Không thể tải danh sách file.').show();
                callback({ draw: request.draw, recordsTotal: total, recordsFiltered: 0, data: [] });
            }
            reportPageRequest = $.getJSON('../baocao/getErrorReport/', $.extend({}, params, request, { mode: 'files_page' }))
                .done(function (response) {
                    if (generation !== reportGeneration) return;
                    if (!response.success) { failed(response.message); return; }
                    response.data = (response.data || []).map(function (file, index) { return rowData(file, request.start + index); });
                    callback(response);
                })
                .fail(function (_, status) {
                    if (status !== 'abort' && generation === reportGeneration) failed();
                });
        }
        if ($.fn.DataTable) {
            $('#report-file-table').DataTable({
                serverSide: true,
                processing: true,
                ajax: function (request, callback) {
                    loadPage({ draw: request.draw, start: request.start, length: request.length, search: request.search, order: request.order }, callback);
                },
                columns: Array.from({ length: 9 }, function (_, index) { return { data: 'cells.' + index }; }),
                columnDefs: [{ targets: [0, 8], orderable: false, searchable: false, className: 'text-center' },
                    { targets: [3, 4, 6], className: 'text-center' }, { targets: 7, className: 'text-right' }],
                order: [],
                pageLength: 25,
                lengthMenu: [25, 50, 100],
                searchDelay: 350,
                autoWidth: false,
                createdRow: function (row, data) {
                    $(row).addClass(data.rowClass).attr('data-file-status', data.rowClass || 'normal');
                },
                language: { processing: 'Đang tải danh sách...', search: 'Tìm kiếm:', lengthMenu: 'Hiển thị _MENU_ file', info: 'Hiển thị _START_ đến _END_ trong _TOTAL_ file', infoEmpty: 'Không có file', infoFiltered: '(lọc từ _MAX_ file)', zeroRecords: 'Không tìm thấy file', paginate: { first: 'Đầu', last: 'Cuối', previous: 'Trước', next: 'Sau' } }
            });
        } else {
            var controls = $('<div><button type="button" class="btn btn-default report-prev">Trang trước</button> <span class="report-page-info"></span> <button type="button" class="btn btn-default report-next">Trang sau</button></div>').appendTo(box);
            var start = 0;
            function showPage() {
                controls.find('button').prop('disabled', true);
                loadPage({ draw: 1, start: start, length: 25 }, function (response) {
                    var html = response.data.map(function (row) {
                        return '<tr class="' + row.rowClass + '">' + row.cells.map(function (cell) { return '<td>' + cell + '</td>'; }).join('') + '</tr>';
                    }).join('');
                    box.find('tbody').html(html);
                    controls.find('.report-page-info').text((response.data.length ? start + 1 : 0) + '–' + (start + response.data.length) + ' / ' + response.recordsTotal);
                    controls.find('.report-prev').prop('disabled', start === 0);
                    controls.find('.report-next').prop('disabled', start + 25 >= response.recordsTotal);
                });
            }
            controls.on('click', '.report-prev', function () { start = Math.max(0, start - 25); showPage(); });
            controls.on('click', '.report-next', function () { start += 25; showPage(); });
            showPage();
        }
    }
    function exportXlsx(html, filename) {
        if (typeof JSZip === 'undefined') {
            return Promise.reject(new Error('Thư viện tạo file Excel chưa được tải.'));
        }
        var doc = new DOMParser().parseFromString(html, 'text/html');
        function esc(v) { return String(v == null ? '' : v).replace(/[\x00-\x08\x0B\x0C\x0E-\x1F]/g, '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
        function rowsFromTable(table) {
            return Array.prototype.map.call(table.querySelectorAll('tr'), function (tr) {
                return Array.prototype.map.call(tr.children, function (cell) { return cell.textContent; });
            });
        }
        function excelDateSerial(value) {
            var text = String(value == null ? '' : value).trim();
            var digits = text.replace(/\D/g, '');
            var match = /^(19\d{2}|20\d{2})(\d{2})(\d{2})/.exec(digits);
            if (!match) {
                match = /^(\d{2})[.\/-](\d{2})[.\/-](\d{4})$/.exec(text);
                if (match) match = [match[0], match[3], match[2], match[1]];
            }
            if (!match) return null;
            var year = Number(match[1]), month = Number(match[2]), day = Number(match[3]);
            var date = new Date(Date.UTC(year, month - 1, day));
            if (date.getUTCFullYear() !== year || date.getUTCMonth() !== month - 1 || date.getUTCDate() !== day) return null;
            return Math.floor(date.getTime() / 86400000) + 25569;
        }
        function worksheetXml(rows) {
            var headers = rows.length ? rows[0].map(function (value) { return String(value || '').trim().toUpperCase(); }) : [];
            var sheet = rows.map(function (row, r) { var moneyRow = row.some(function (v) { return /TỔNG\s*(BHYT|BHTT)/i.test(String(v || '')); }); return '<row r="' + (r + 1) + '">' + row.map(function (v, c) { var col = '', n = c + 1; while (n) { var x = (n - 1) % 26; col = String.fromCharCode(65 + x) + col; n = Math.floor((n - 1) / 26); } var text = String(v == null ? '' : v).trim(); var header = headers[c] || ''; var forceText = /^(MÃ LIÊN KẾT|MÃ LK|MÃ BN|MÃ THẺ BHYT)$/.test(header); var isDateColumn = /^(NGÀY|ĐIỀU TRỊ TỪ|ĐIỀU TRỊ ĐẾN)$/.test(header); var isMoneyColumn = /^(SỐ TIỀN|BHTT|TỔNG BHTT|TỔNG BHYT|ƯỚC TÍNH GIÁ TIỀN)$/.test(header); var dateSerial = r > 0 && isDateColumn ? excelDateSerial(text) : null; if (dateSerial !== null) return '<c r="' + col + (r + 1) + '" s="2"><v>' + dateSerial + '</v></c>'; if (!forceText && /^-?\d+(\.\d+)?$/.test(text)) return '<c r="' + col + (r + 1) + '"' + ((isMoneyColumn || (moneyRow && c > 1)) ? ' s="1"' : '') + '><v>' + text + '</v></c>'; return '<c r="' + col + (r + 1) + '" t="inlineStr"><is><t>' + esc(v) + '</t></is></c>'; }).join('') + '</row>'; }).join('');
            return '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' + sheet + '</sheetData></worksheet>';
        }
        var tables = Array.prototype.slice.call(doc.querySelectorAll('table'));
        var hasNamedSheets = tables.some(function (table) { return table.getAttribute('data-sheet-name'); });
        var sheets = hasNamedSheets ? tables.map(function (table, index) {
            return { name: table.getAttribute('data-sheet-name') || ('Sheet ' + (index + 1)), rows: rowsFromTable(table) };
        }) : [{ name: 'Bao cao', rows: tables.reduce(function (all, table) { return all.concat(rowsFromTable(table)); }, []) }];
        var zip = new JSZip();
        var contentTypes = [], workbookSheets = [], relationships = [];
        sheets.forEach(function (sheet, index) {
            var number = index + 1;
            var safeName = String(sheet.name || ('Sheet ' + number)).replace(/[\\\/?*\[\]:]/g, ' ').substring(0, 31) || ('Sheet ' + number);
            contentTypes.push('<Override PartName="/xl/worksheets/sheet' + number + '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>');
            workbookSheets.push('<sheet name="' + esc(safeName) + '" sheetId="' + number + '" r:id="rId' + number + '"/>');
            relationships.push('<Relationship Id="rId' + number + '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' + number + '.xml"/>');
            zip.file('xl/worksheets/sheet' + number + '.xml', worksheetXml(sheet.rows));
        });
        relationships.push('<Relationship Id="rId' + (sheets.length + 1) + '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>');
        zip.file('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' + contentTypes.join('') + '</Types>');
        zip.file('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        zip.file('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' + workbookSheets.join('') + '</sheets></workbook>');
        zip.file('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' + relationships.join('') + '</Relationships>');
        zip.file('xl/styles.xml', '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="2"><numFmt numFmtId="164" formatCode="#,##0"/><numFmt numFmtId="165" formatCode="dd/mm/yyyy"/></numFmts><fonts count="1"><font><sz val="11"/><name val="Arial"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" applyNumberFormat="1"/><xf numFmtId="165" fontId="0" fillId="0" borderId="0" applyNumberFormat="1"/></cellXfs></styleSheet>');
        var save = function (blob) { var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = filename; a.click(); window.setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000); };
        if (typeof zip.generateAsync === 'function') {
            return zip.generateAsync({type: 'blob', mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'}).then(save);
        }
        return new Promise(function (resolve, reject) {
            try {
                save(zip.generate({type: 'blob', mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'}));
                resolve();
            } catch (error) {
                reject(error);
            }
        });
    }
    function showExportResult(promise, successMessage) {
        return Promise.resolve(promise).then(function () {
            $('#report-message').text(successMessage).removeClass('alert-danger alert-info').addClass('alert-success');
        }).catch(function (error) {
            var message = error && error.message ? error.message : String(error || 'Không thể tạo file Excel.');
            $('#report-message').text('Xuất Excel thất bại: ' + message).removeClass('alert-info alert-success').addClass('alert-danger');
        }).then(function () {
            setReportBusy(false);
        });
    }
    var reportBusy = false;
    function setReportBusy(busy, message) {
        reportBusy = !!busy;
        var overlay = $('#report-loading-overlay');
        $('#report-loading-text').text(message || 'Đang xử lý báo cáo...');
        overlay.toggleClass('is-active', reportBusy).attr('aria-hidden', reportBusy ? 'false' : 'true');
        $('.report-page').attr('aria-busy', reportBusy ? 'true' : 'false');
        $('.report-filter-row :input').not('[data-report-locked]').prop('disabled', reportBusy);
    }
    function reportFilename(value) {
        var filename = 'bao-cao-' + value;
        if ($('#report-scope').val() === 'khoa') {
            var khoaName = $('#report-khoa option:selected').text().trim();
            if (khoaName && selectedReportKhoa()) {
                khoaName = khoaName.replace(/[\\/:*?"<>|]/g, '').replace(/\s+/g, '-');
                filename += '-khoa-' + khoaName;
            }
        }
        return filename + '.xlsx';
    }
    function selectedReportKhoa() {
        var value = String($('#report-khoa').val() || '').trim();
        return value && value !== '0' ? value : '';
    }
    function reportIsoDate(raw) {
        var match = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(String(raw || '').trim());
        if (!match) return '';
        var date = new Date(Number(match[3]), Number(match[2]) - 1, Number(match[1]));
        if (date.getFullYear() !== Number(match[3]) || date.getMonth() !== Number(match[2]) - 1 || date.getDate() !== Number(match[1])) return '';
        return match[3] + '-' + match[2] + '-' + match[1];
    }
    function selectedReportPeriod() {
        var type = $('#report-type').val();
        if (type === 'range') {
            var from = reportIsoDate($('#report-from-date').val());
            var to = reportIsoDate($('#report-to-date').val());
            if (!from || !to) return { error: 'Vui lòng chọn đầy đủ từ ngày và đến ngày.' };
            if (from > to) return { error: 'Từ ngày không được lớn hơn đến ngày.' };
            return { type: type, value: from + '-den-' + to, params: { date: from, from_date: from, to_date: to, period: type } };
        }
        if (type === 'month') {
            var month = /^(\d{2})\/(\d{4})$/.exec(String($('#report-month').val() || '').trim());
            if (!month || Number(month[1]) < 1 || Number(month[1]) > 12) return { error: 'Tháng được chọn không hợp lệ.' };
            return { type: type, value: month[2] + '-' + month[1], params: { date: month[2] + '-' + month[1], period: type } };
        }
        var date = reportIsoDate($('#report-date').val());
        if (!date) return { error: 'Ngày được chọn không hợp lệ.' };
        return { type: 'day', value: date, params: { date: date, period: 'day' } };
    }
    var now = new Date();
    if ($.fn.datepicker && $.fn.datepicker.dates) {
        $.fn.datepicker.dates.vi = { days: ['Chủ nhật','Thứ hai','Thứ ba','Thứ tư','Thứ năm','Thứ sáu','Thứ bảy'], daysShort: ['CN','T2','T3','T4','T5','T6','T7'], daysMin: ['CN','T2','T3','T4','T5','T6','T7'], months: ['Tháng 1','Tháng 2','Tháng 3','Tháng 4','Tháng 5','Tháng 6','Tháng 7','Tháng 8','Tháng 9','Tháng 10','Tháng 11','Tháng 12'], monthsShort: ['T1','T2','T3','T4','T5','T6','T7','T8','T9','T10','T11','T12'], today: 'Hôm nay', clear: 'Xóa', titleFormat: 'MM yyyy' };
        $('#report-date, #report-from-date, #report-to-date').datepicker({ language: 'vi', autoclose: true, todayHighlight: true, format: 'dd/mm/yyyy' }).datepicker('setDate', now);
        $('#report-month').datepicker({ language: 'vi', autoclose: true, minViewMode: 'months', format: 'mm/yyyy' }).datepicker('setDate', now);
    } else {
        $('#report-date, #report-from-date, #report-to-date').val(String(now.getDate()).padStart(2, '0') + '/' + String(now.getMonth() + 1).padStart(2, '0') + '/' + now.getFullYear());
        $('#report-month').val(String(now.getMonth() + 1).padStart(2, '0') + '/' + now.getFullYear());
    }
    $('#report-type').on('change', function () {
        var month = this.value === 'month';
        var range = this.value === 'range';
        $('#report-single-time-wrap').toggle(!range);
        $('#report-range-wrap').toggle(range);
        $('#report-date').toggle(!month);
        $('#report-month').toggle(month);
    });
    $('#report-scope').on('change', function () {
        var byDepartment = this.value === 'khoa';
        $('#report-khoa-wrap').css('visibility', byDepartment ? 'visible' : 'hidden');
        if (!byDepartment) $('#report-khoa').val('0');
    }).trigger('change');
    $('#btn-show-chart').on('click', function () {
        if (reportBusy) return;
        if ($('#report-scope').val() === 'khoa' && !selectedReportKhoa()) {
            $('#report-message').text('Vui lòng chọn khoa cần thống kê.').removeClass('alert-info alert-success').addClass('alert-danger');
            return;
        }
        var selection = selectedReportPeriod();
        if (selection.error) {
            $('#report-message').text(selection.error).removeClass('alert-info alert-success').addClass('alert-danger');
            return;
        }
        var params = $.extend({}, selection.params, { report_scope: $('#report-scope').val(), report_khoa: selectedReportKhoa() });
        setReportBusy(true, 'Đang truy xuất dữ liệu biểu đồ...');
        $('#report-message').text('Đang truy xuất dữ liệu, vui lòng chờ...').removeClass('alert-danger alert-success').addClass('alert-info');
        $.getJSON('../baocao/getErrorReport/', $.extend({}, params, { mode: 'chart_only' }))
            .done(function (r) {
                if (!r.success) {
                    $('#report-message').text(r.message || 'Không thể tải dữ liệu biểu đồ.').removeClass('alert-info alert-success').addClass('alert-danger');
                    return;
                }
                renderReportChart(r.chart || {});
                renderReportFiles(r.statistics || {}, params);
                $('#report-message').text('Đã cập nhật biểu đồ.').removeClass('alert-danger alert-info').addClass('alert-success');
            })
            .fail(function () {
                $('#report-message').text('Không thể tải dữ liệu biểu đồ.').removeClass('alert-info alert-success').addClass('alert-danger');
            })
            .always(function () { setReportBusy(false); });
    });
    $('#btn-export-report').on('click', function () {
        if (reportBusy) return;
        if ($('#report-scope').val() === 'khoa' && !selectedReportKhoa()) {
            $('#report-message').text('Vui lòng chọn khoa cần xuất báo cáo.').removeClass('alert-info alert-success').addClass('alert-danger');
            return;
        }
        var selection = selectedReportPeriod();
        if (selection.error) { $('#report-message').text(selection.error).removeClass('alert-info alert-success').addClass('alert-danger'); return; }
        var type = selection.type, value = selection.value;
        var params = $.extend({}, selection.params, { report_scope: $('#report-scope').val(), report_khoa: selectedReportKhoa() });
        setReportBusy(true, 'Đang truy xuất dữ liệu để xuất Excel...');
        $('#report-message').text('Đang chuẩn bị dữ liệu và tạo file Excel...').removeClass('alert-danger alert-success').addClass('alert-info');
        $.getJSON('../baocao/getErrorReport/', params)
            .done(function (response) {
                if (!response.success) { $('#report-message').text(response.message).removeClass('alert-info alert-success').addClass('alert-danger'); setReportBusy(false); return; }
                setReportBusy(true, 'Đang tạo file Excel, vui lòng chờ...');
                function cell(value) { return '<td>' + String(value == null ? '' : value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;') + '</td>'; }
                function correctionStatusText(file) {
                    var status = String(file.correction_status || (Number(file.error_count || 0) > 0 ? 'CHUA_SUA' : 'KHONG_LOI'));
                    return ({ CHUA_SUA: 'Chưa sửa', SUA_CHUA_DAT: 'Sửa chưa đạt', DA_SUA: 'Đã sửa', KHONG_LOI: 'Không lỗi' }[status] || 'Không xác định');
                }
                function evaluationTable(files) {
                    var evaluation = { total: 0, valid: 0, fixed: 0, unfixed: 0, retry: 0, unknown: 0 };
                    (files || []).forEach(function (file) {
                        evaluation.total++;
                        var status = String(file.correction_status || (Number(file.error_count || 0) > 0 ? 'CHUA_SUA' : 'KHONG_LOI'));
                        if (status === 'KHONG_LOI' || status === 'DA_SUA') evaluation.valid++;
                        if (status === 'DA_SUA') evaluation.fixed++;
                        if (status === 'CHUA_SUA') evaluation.unfixed++;
                        if (status === 'SUA_CHUA_DAT') evaluation.retry++;
                        if (status === 'CHUA_XAC_DINH') evaluation.unknown++;
                    });
                    var evaluatedTotal = evaluation.fixed + evaluation.unfixed + evaluation.retry;
                    var completionRate = evaluation.unknown ? 'Chưa đủ dữ liệu' : (evaluatedTotal ? (evaluation.fixed * 100 / evaluatedTotal).toFixed(1) + '%' : '100%');
                    return '<table data-sheet-name="ĐÁNH GIÁ" border="1"><tr><th>CHỈ TIÊU</th><th>GIÁ TRỊ</th></tr>'
                        + '<tr>' + cell('KHOA') + cell($('#report-khoa option:selected').text().trim()) + '</tr>'
                        + '<tr>' + cell('TỔNG FILE') + cell(evaluation.total) + '</tr>'
                        + '<tr>' + cell('FILE HỢP LỆ') + cell(evaluation.valid) + '</tr>'
                        + '<tr>' + cell('ĐÃ SỬA') + cell(evaluation.fixed) + '</tr>'
                        + '<tr>' + cell('CHƯA SỬA') + cell(evaluation.unfixed) + '</tr>'
                        + '<tr>' + cell('SỬA CHƯA ĐẠT') + cell(evaluation.retry) + '</tr>'
                        + '<tr>' + cell('CHƯA XÁC ĐỊNH') + cell(evaluation.unknown) + '</tr>'
                        + '<tr>' + cell('TỶ LỆ HOÀN THÀNH') + cell(completionRate) + '</tr>'
                        + '<tr>' + cell('KẾT LUẬN') + cell((evaluation.unfixed + evaluation.retry) ? ('CÒN ' + (evaluation.unfixed + evaluation.retry) + ' FILE CẦN SỬA') : (evaluation.unknown ? 'CHƯA ĐỦ DỮ LIỆU' : 'ĐÃ HOÀN TẤT')) + '</tr></table>';
                }
                function departmentSummaryTable(files) {
                    var grouped = {};
                    (files || []).forEach(function (file) {
                        var code = String(file.id_khoa || '').trim();
                        var name = String(file.khoa_name || '').trim();
                        var key = code || name || 'KHONG_XAC_DINH';
                        if (!grouped[key]) grouped[key] = { code: code, name: name || 'Không xác định', total: 0, error: 0, valid: 0, fixed: 0, unfixed: 0, retry: 0, unknown: 0 };
                        var item = grouped[key];
                        var errorCount = Number(file.error_count || 0);
                        var status = String(file.correction_status || (errorCount > 0 ? 'CHUA_SUA' : 'KHONG_LOI'));
                        item.total++;
                        if (errorCount > 0) item.error++;
                        else if (status !== 'CHUA_XAC_DINH') item.valid++;
                        else item.unknown++;
                        if (status === 'DA_SUA') item.fixed++;
                        if (status === 'CHUA_SUA') item.unfixed++;
                        if (status === 'SUA_CHUA_DAT') item.retry++;
                    });
                    var rows = Object.keys(grouped).map(function (key) { return grouped[key]; }).sort(function (a, b) { return a.name.localeCompare(b.name, 'vi'); });
                    var table = '<table data-sheet-name="TỔNG HỢP KHOA" border="1"><tr><th>STT</th><th>Mã khoa</th><th>Tên khoa</th><th>Tổng file</th><th>Số file lỗi</th><th>Số file hợp lệ</th><th>Số file đã sửa</th><th>Số file chưa sửa</th><th>Số file sửa chưa đạt</th><th>Chưa xác định</th></tr>';
                    var totals = { total: 0, error: 0, valid: 0, fixed: 0, unfixed: 0, retry: 0, unknown: 0 };
                    rows.forEach(function (row, index) {
                        table += '<tr>' + [index + 1, row.code, row.name, row.total, row.error, row.valid, row.fixed, row.unfixed, row.retry, row.unknown].map(cell).join('') + '</tr>';
                        Object.keys(totals).forEach(function (key) { totals[key] += row[key]; });
                    });
                    table += '<tr>' + ['', '', 'TỔNG CỘNG', totals.total, totals.error, totals.valid, totals.fixed, totals.unfixed, totals.retry, totals.unknown].map(cell).join('') + '</tr>';
                    return table + '</table>';
                }
                function monthDailyErrorSummaryTable(files, errorRows, monthValue) {
                    var parts = String(monthValue || '').split('-');
                    var year = Number(parts[0]), month = Number(parts[1]);
                    var daysInMonth = new Date(Date.UTC(year, month, 0)).getUTCDate();
                    var daily = {};
                    for (var day = 1; day <= daysInMonth; day++) {
                        var label = String(day).padStart(2, '0') + '.' + String(month).padStart(2, '0') + '.' + year;
                        daily[label] = { files: 0, errors: 0, amount: 0 };
                    }
                    (errorRows || []).forEach(function (row) {
                        var label = String(row.date || '');
                        if (daily[label]) daily[label].errors++;
                    });
                    (files || []).forEach(function (file) {
                        var label = String(file.date || '');
                        if (!daily[label] || Number(file.error_count || 0) <= 0) return;
                        daily[label].files++;
                        daily[label].amount += Number(file.total_amount) || 0;
                    });
                    var table = '<table data-sheet-name="TỔNG HỢP THEO NGÀY" border="1"><tr><th>NGÀY</th><th>SỐ FILE LỖI</th><th>TỔNG LƯỢT LỖI</th><th>ƯỚC TÍNH GIÁ TIỀN</th></tr>';
                    var totals = { files: 0, errors: 0, amount: 0 };
                    Object.keys(daily).forEach(function (label) {
                        var item = daily[label];
                        table += '<tr>' + [label, item.files, item.errors, item.amount].map(cell).join('') + '</tr>';
                        totals.files += item.files;
                        totals.errors += item.errors;
                        totals.amount += item.amount;
                    });
                    table += '<tr>' + ['TỔNG CỘNG', totals.files, totals.errors, totals.amount].map(cell).join('') + '</tr>';
                    return table + '</table>';
                }
                var html = '<html><head><meta charset="utf-8"></head><body>';
                if (type === 'month') {
                    var evaluation = { total: 0, fixed: 0, unfixed: 0, retry: 0, unknown: 0 };
                    (response.files || []).forEach(function (file) {
                        evaluation.total++;
                        var status = String(file.correction_status || (Number(file.error_count || 0) > 0 ? 'CHUA_SUA' : 'KHONG_LOI'));
                        if (status === 'DA_SUA') evaluation.fixed++;
                        if (status === 'CHUA_SUA') evaluation.unfixed++;
                        if (status === 'SUA_CHUA_DAT') evaluation.retry++;
                        if (status === 'CHUA_XAC_DINH') evaluation.unknown++;
                    });
                    var evaluatedTotal = evaluation.fixed + evaluation.unfixed + evaluation.retry;
                    var completionRate = evaluation.unknown ? 'Chưa đủ dữ liệu' : (evaluatedTotal ? (evaluation.fixed * 100 / evaluatedTotal).toFixed(1) + '%' : '100%');
                    html += '<table data-sheet-name="ĐÁNH GIÁ" border="1"><tr><th>CHỈ TIÊU</th><th>GIÁ TRỊ</th></tr>';
                    if ($('#report-scope').val() === 'khoa') {
                        html += '<tr>' + cell('KHOA') + cell($('#report-khoa option:selected').text().trim()) + '</tr>';
                    }
                    html += '<tr>' + cell('TỔNG FILE') + cell(evaluation.total) + '</tr>'
                        + '<tr>' + cell('ĐÃ SỬA') + cell(evaluation.fixed) + '</tr>'
                        + '<tr>' + cell('CHƯA SỬA') + cell(evaluation.unfixed) + '</tr>'
                        + '<tr>' + cell('SỬA CHƯA ĐẠT') + cell(evaluation.retry) + '</tr>'
                        + '<tr>' + cell('CHƯA XÁC ĐỊNH') + cell(evaluation.unknown) + '</tr>'
                        + '<tr>' + cell('TỶ LỆ HOÀN THÀNH') + cell(completionRate) + '</tr>'
                        + '<tr>' + cell('KẾT LUẬN') + cell((evaluation.unfixed + evaluation.retry) ? ('CÒN ' + (evaluation.unfixed + evaluation.retry) + ' FILE CẦN SỬA') : (evaluation.unknown ? 'CHƯA ĐỦ DỮ LIỆU' : 'ĐÃ HOÀN TẤT')) + '</tr></table>';
                    var dates = [], grouped = {};
                    var monthParts = value.split('-');
                    var monthYear = Number(monthParts[0]), monthNumber = Number(monthParts[1]);
                    var monthDays = new Date(Date.UTC(monthYear, monthNumber, 0)).getUTCDate();
                    for (var monthDay = 1; monthDay <= monthDays; monthDay++) {
                        dates.push(String(monthDay).padStart(2, '0') + '.' + String(monthNumber).padStart(2, '0') + '.' + monthYear);
                    }
                    (response.data || []).forEach(function (r) {
                        var d = r.date || 'Không rõ ngày';
                        var e = r.error || 'Lỗi validation';
                        if (!grouped[e]) grouped[e] = {};
                        grouped[e][d] = (grouped[e][d] || 0) + 1;
                    });
                    html += '<h2>BÁO CÁO THEO THÁNG ' + value + '</h2><table data-sheet-name="TỔNG HỢP LỖI" border="1"><tr><th>STT</th><th>TÊN LỖI</th>' + dates.map(function (d) { return '<th>' + d + '</th>'; }).join('') + '<th>TỔNG CỘNG</th></tr>';
                    Object.keys(grouped).sort().forEach(function (e, i) {
                        var errorTotal = dates.reduce(function (sum, d) { return sum + (grouped[e][d] || 0); }, 0);
                        html += '<tr>' + cell(i + 1) + cell(e) + dates.map(function (d) { return cell(grouped[e][d] || 0); }).join('') + cell(errorTotal) + '</tr>';
                    });
                    var grandErrorTotal = (response.data || []).length;
                    html += '<tr>' + cell('') + cell('TỔNG LƯỢT LỖI THEO NGÀY') + dates.map(function (d) { return cell((response.data || []).filter(function (r) { return (r.date || 'Không rõ ngày') === d; }).length); }).join('') + cell(grandErrorTotal) + '</tr>';
                    var grandAmount = 0;
                    html += '<tr>' + cell('') + cell('TỔNG BHTT') + dates.map(function (d) { var total = 0; (response.files || []).forEach(function (f) { if (f.date === d) total += Number(f.total_amount) || 0; }); grandAmount += total; return cell(total); }).join('') + cell(grandAmount) + '</tr></table>';
                    html += monthDailyErrorSummaryTable(response.files || [], response.data || [], value);
                    html += '<table data-sheet-name="TỔNG HỢP FILE" border="1"><tr><th>STT</th><th>Mã liên kết</th><th>Mã BN</th><th>Mã thẻ BHYT</th><th>Điều trị từ</th><th>Điều trị đến</th><th>Số lượng lỗi</th><th>Trạng thái</th><th>Số tiền</th></tr>';
                    (response.files || []).forEach(function (r, i) { html += '<tr>' + [i + 1, r.ma_lk, r.ma_bn, r.ma_the_bhyt, r.ngay_vao, r.ngay_ra, r.error_count, correctionStatusText(r), r.total_amount].map(cell).join('') + '</tr>'; });
                    html += '</table>' + departmentSummaryTable(response.files || []) + '</body></html>';
                    showExportResult(exportXlsx(html, reportFilename(value)), 'Đã xuất báo cáo tháng thành công.');
                    return;
                }
                if (window.exportErrorReportSheets) {
                    showExportResult(window.exportErrorReportSheets(response.data || [], response.files || [], reportFilename(value)), 'Đã xuất báo cáo thành công.');
                    return;
                }
                if ($('#report-scope').val() === 'khoa') {
                    html += evaluationTable(response.files || []);
                }
                html += '<h2>BÁO CÁO LỖI</h2><table data-sheet-name="CHI TIẾT LỖI" border="1"><tr><th>STT</th><th>Mã liên kết</th><th>XML</th><th>Trường lỗi</th><th>Giá trị lỗi</th><th>Lỗi</th><th>Ngày</th></tr>';
                (response.data || []).forEach(function (r, i) { html += '<tr>' + [i + 1, r.ma_lk, r.xml, r.field, r.value, r.error, r.date].map(cell).join('') + '</tr>'; });
                html += '</table><br><h2>TỔNG HỢP FILE</h2><table data-sheet-name="TỔNG HỢP FILE" border="1"><tr><th>STT</th><th>Mã liên kết</th><th>Mã BN</th><th>Mã thẻ BHYT</th><th>Điều trị từ</th><th>Điều trị đến</th><th>Số lượng lỗi</th><th>Trạng thái</th><th>Số tiền</th></tr>';
                (response.files || []).forEach(function (r, i) { html += '<tr>' + [i + 1, r.ma_lk, r.ma_bn, r.ma_the_bhyt, r.ngay_vao, r.ngay_ra, r.error_count, correctionStatusText(r), r.total_amount].map(cell).join('') + '</tr>'; });
                html += '</table>' + departmentSummaryTable(response.files || []) + '</body></html>';
                showExportResult(exportXlsx(html, reportFilename(value)), 'Đã xuất báo cáo thành công.');
            }).fail(function () {
                $('#report-message').text('Không thể tải dữ liệu báo cáo.').removeClass('alert-info alert-success').addClass('alert-danger');
                setReportBusy(false);
            });
    });
})(jQuery);
