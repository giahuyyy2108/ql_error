(function ($) {
    'use strict';

    var baseUrl = $('#ULocal').val();
    var csrf = $('#hoso-csrf').val();
    var deletingAll = false;
    var currentTotal = 0;
    var currentStatistics = {};
    var latestDraw = 0;
    var searchTimer = null;
    var activeRequest = null;
    var loadingRows = false;
    var exporting = false;
    var layoutFrame = null;
    var lastTableWidth = null;

    function scheduleTableLayout() {
        if (layoutFrame !== null) return;
        layoutFrame = window.requestAnimationFrame(function () {
            layoutFrame = null;
            fitTableToViewport();
        });
    }

    function escapeHtml(value) {
        return $('<div>').text(value == null ? '' : String(value)).html();
    }

    function formatTreatmentDate(value) {
        var digits = String(value == null ? '' : value).replace(/\D/g, '');
        if (digits.length < 8) return value || '';
        var result = digits.substr(6, 2) + '/' + digits.substr(4, 2) + '/' + digits.substr(0, 4);
        if (digits.length >= 12) result += ' ' + digits.substr(8, 2) + ':' + digits.substr(10, 2);
        return result;
    }

    function numberValue(value) {
        var amount = Number(String(value == null ? '0' : value).replace(/[^0-9.-]/g, ''));
        return isFinite(amount) ? amount : 0;
    }

    function selectedDate() {
        var match = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec($('#hoso-date').val());
        return match ? match[3] + '-' + match[2] + '-' + match[1] : '';
    }

    function selectedMonth() {
        var match = /^(\d{2})\/(\d{4})$/.exec($('#hoso-month').val());
        if (!match || Number(match[1]) < 1 || Number(match[1]) > 12) return '';
        var month = match[2] + '-' + match[1];
        return month <= $('#hoso-date').attr('data-today').slice(0, 7) ? month : '';
    }

    function selectedPeriod() {
        return $('input[name="hoso-period"]:checked').val() === 'month' ? 'month' : 'day';
    }

    function selectedFilterDate() {
        return selectedPeriod() === 'month' ? selectedMonth() : selectedDate();
    }

    function displayDate(isoDate) {
        var match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(isoDate || ''));
        return match ? match[3] + '/' + match[2] + '/' + match[1] : '';
    }

    function searchText() {
        return $.trim($('#hoso-search').val());
    }

    function message(text, isError) {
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

    function selectableRows() {
        return $('#hoso-table tbody .hoso-select:not(.hoso-select-locked)');
    }

    function updateSelectionControls() {
        var rows = selectableRows();
        var count = rows.filter(':checked').length;
        var busy = deletingAll || loadingRows;
        rows.prop('disabled', busy);
        $('#hoso-table tbody .hoso-delete').prop('disabled', busy);
        $('#hoso-table-area .dataTables_scrollHead .hoso-select-all').prop('disabled', busy || !rows.length)
            .prop('checked', rows.length > 0 && count === rows.length)
            .prop('indeterminate', count > 0 && count < rows.length);
        $('#hoso-table thead .hoso-select-all').prop('disabled', true).attr('tabindex', '-1');
        $('#hoso-selected-count').text(count);
        $('#hoso-delete-selected').prop('disabled', busy || count === 0);
    }

    function updateCounts() {
        $('#hoso-total').text(currentTotal);
        $('#hoso-stat-title').text(searchText() ? 'Thống kê kết quả tìm kiếm' :
            (selectedPeriod() === 'month' ? 'Thống kê theo tháng' : 'Thống kê theo ngày'));
        $('#hoso-stat-success').text(Number(currentStatistics.success) || 0);
        $('#hoso-stat-failed').text(Number(currentStatistics.failed) || 0);
        $('#hoso-stat-warning').text(Number(currentStatistics.warnings) || 0);
        var processing = Number(currentStatistics.processing) || 0;
        $('#hoso-stat-processing').text(processing);
        $('.hoso-page .file-stat-processing > .fa').toggleClass('file-stat-spin', processing > 0);
        // Tháng được xuất bằng truy vấn riêng; ngày đang xem có thể chưa có hồ sơ.
        $('#hoso-export').prop('disabled', deletingAll || exporting);
        updateSelectionControls();
    }

    if ($.fn.datepicker) {
        $.fn.datepicker.dates.vi = {
            days: ['Chủ nhật', 'Thứ hai', 'Thứ ba', 'Thứ tư', 'Thứ năm', 'Thứ sáu', 'Thứ bảy'],
            daysShort: ['CN', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7'],
            daysMin: ['CN', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7'],
            months: ['Tháng 1', 'Tháng 2', 'Tháng 3', 'Tháng 4', 'Tháng 5', 'Tháng 6',
                'Tháng 7', 'Tháng 8', 'Tháng 9', 'Tháng 10', 'Tháng 11', 'Tháng 12'],
            monthsShort: ['T1', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'T8', 'T9', 'T10', 'T11', 'T12'],
            today: 'Hôm nay', clear: 'Xóa', titleFormat: 'MM yyyy'
        };
        $('#hoso-date').datepicker({
            language: 'vi', autoclose: true, todayHighlight: true,
            format: 'dd/mm/yyyy', weekStart: 1
        });
        $('#hoso-month').datepicker({
            language: 'vi', autoclose: true, minViewMode: 'months',
            format: 'mm/yyyy', endDate: displayDate($('#hoso-date').attr('data-today')).slice(3)
        });
    }

    var table = $('#hoso-table').DataTable({
        ajax: {
            url: baseUrl + 'hoso/getData/',
            type: 'POST',
            data: function (data) {
                latestDraw = Number(data.draw);
                loadingRows = true;
                selectableRows().prop('checked', false);
                updateCounts();
                data.period = selectedPeriod();
                data.date = selectedFilterDate();
                data.search = searchText();
            },
            beforeSend: function (xhr) {
                if (activeRequest && activeRequest.readyState !== 4) activeRequest.abort();
                activeRequest = xhr;
            },
            dataSrc: function (response) {
                var rows = response && $.isArray(response.data) ? response.data : [];
                if (!response || Number(response.draw) !== latestDraw) return rows;
                currentTotal = Number(response.recordsFiltered) || 0;
                currentStatistics = response.statistics || {};
                loadingRows = false;
                if (response && response.error) message(response.error, true);
                updateCounts();
                return rows;
            },
            error: function (xhr) {
                if (xhr.statusText === 'abort') return;
                currentTotal = 0;
                currentStatistics = {};
                loadingRows = false;
                updateCounts();
                message(xhr.status === 401 ? 'Phiên đăng nhập đã hết hạn.' : 'Không thể tải danh sách hồ sơ.', true);
            }
        },
        serverSide: true,
        processing: true,
        searching: false,
        paging: true,
        pageLength: 100,
        lengthMenu: [[50, 100, 250, 500], [50, 100, 250, 500]],
        autoWidth: true,
        scrollY: '60vh',
        scrollX: true,
        scrollCollapse: true,
        order: [],
        dom: 'lrt<"hoso-table-footer"ip>',
        columns: [
            { data: null, orderable: false, searchable: false, className: 'text-center',
                render: function (data, type, row) {
                    if (type !== 'display') return '';
                    var locked = row.da_day_cong || row.status === 'revalidating' || !row.update_date;
                    return '<input type="checkbox" class="hoso-select' + (locked ? ' hoso-select-locked' : '') + '"' +
                        ' aria-label="Chọn hồ sơ ' + Number(row.id) + '" data-id="' + Number(row.id) +
                        '" data-date="' + escapeHtml(row.update_date) + '"' +
                        (locked ? ' disabled title="Hồ sơ không thể xóa"' : '') + '>';
                } },
            { data: null, orderable: false, searchable: false, className: 'text-center',
                render: function (data, type, row, meta) { return meta.row + meta.settings._iDisplayStart + 1; } },
            { data: 'ma_bn', defaultContent: '', render: function (value, type) {
                return type === 'display' ? escapeHtml(value) : (value || '');
            } },
            { data: 'ma_the_bhyt', defaultContent: '', render: function (value, type) {
                return type === 'display' ? escapeHtml(value) : (value || '');
            } },
            { data: 'ngay_sinh', defaultContent: '', className: 'text-center', render: function (value, type) {
                return type === 'display' || type === 'export' ? escapeHtml(patientBirth(value)) : (value || '');
            } },
            { data: 'gioi_tinh', defaultContent: '', className: 'text-center', render: function (value, type) {
                return type === 'display' || type === 'export' ? escapeHtml(patientGender(value)) : (value || '');
            } },
            { data: 'ngay_vao', defaultContent: '', className: 'text-center', render: function (value, type) {
                return type === 'display' || type === 'export' ? escapeHtml(formatTreatmentDate(value)) : (value || '');
            } },
            { data: 'ngay_ra', defaultContent: '', className: 'text-center', render: function (value, type) {
                return type === 'display' || type === 'export' ? escapeHtml(formatTreatmentDate(value)) : (value || '');
            } },
            { data: 'error_count', className: 'text-center', render: function (value, type) {
                var count = Number(value) || 0;
                return type === 'display' && count ? '<span class="label label-danger">' + count + '</span>' : count;
            } },
            { data: 'error_fields', defaultContent: '', className: 'hoso-error-fields', render: function (value, type) {
                return type === 'display' ? escapeHtml(value) : (value || '');
            } },
            { data: 'total_amount', className: 'text-right', render: function (value, type) {
                var amount = numberValue(value);
                return type === 'display' ? amount.toLocaleString('vi-VN') + ' đ' : amount;
            } },
            { data: null, orderable: false, searchable: false, className: 'text-center', render: function (data, type, row) {
                if (type !== 'display') return '';
                var id = Number(row.id);
                var view = '<button type="button" class="btn btn-info btn-sm hoso-view" data-id="' + id + '" title="Xem lỗi và cảnh báo"><i class="fa fa-eye"></i></button>';
                if (row.da_day_cong) return view + ' <span class="label label-success">Đã đẩy cổng</span>';
                return view + ' <button type="button" class="btn btn-danger btn-sm hoso-delete" data-id="' + id + '" data-date="' + escapeHtml(row.update_date) + '" title="Xóa hồ sơ"><i class="fa fa-trash"></i></button>';
            } }
        ],
        createdRow: function (tr, row) {
            $(tr).toggleClass('file-row-has-error', Number(row.error_count) > 0)
                .toggleClass('file-row-has-warning', Number(row.error_count) === 0 && Number(row.warning_count) > 0);
        },
        drawCallback: function () {
            var api = this.api();
            updateSelectionControls();
            scheduleTableLayout();
            var info = api.page.info();
            if (info.start > 0 && info.start >= info.recordsDisplay) {
                window.setTimeout(function () { api.ajax.reload(); }, 0);
            }
        },
        language: {
            zeroRecords: 'Không có hồ sơ XML',
            emptyTable: 'Không có hồ sơ XML phù hợp',
            info: 'Hiển thị _START_ đến _END_ trong _TOTAL_ hồ sơ',
            infoEmpty: 'Không có dữ liệu',
            infoFiltered: '(lọc từ _MAX_ hồ sơ)',
            lengthMenu: 'Hiển thị _MENU_ dòng',
            paginate: { first: 'Đầu', last: 'Cuối', next: 'Sau', previous: 'Trước' }
        }
    });

    var page = $('.hoso-page');
    var main = page.closest('.right_col').addClass('hoso-main');
    var pageTitle = main.children('.page-title');
    pageTitle.toggleClass('hoso-empty-title', !$.trim(pageTitle.text()));
    var footer = main.siblings('footer');

    function fitTableToViewport() {
        var settings = table.settings()[0];
        var scrollBody = settings.nScrollBody;
        if (!scrollBody || !main.length) return;

        var height = '60vh';
        if (window.matchMedia('(min-width: 768px) and (min-height: 550px)').matches) {
            var viewportHeight = document.documentElement.clientHeight;
            var scrollOffset = window.pageYOffset || 0;
            var footerHeight = footer.is(':visible') ? footer.outerHeight(true) : 0;
            var mainTop = main[0].getBoundingClientRect().top + scrollOffset;
            var mainHeight = Math.max(0, viewportHeight - mainTop - footerHeight);
            main[0].style.setProperty('--hoso-main-height', mainHeight + 'px');

            var bodyRect = scrollBody.getBoundingClientRect();
            var panelBottom = page[0].getBoundingClientRect().bottom;
            var belowTable = panelBottom - bodyRect.bottom +
                (page.outerHeight(true) - page.outerHeight()) +
                (parseFloat(main.css('padding-bottom')) || 0) + footerHeight + 8;
            height = Math.max(120, Math.floor(viewportHeight - bodyRect.top - scrollOffset - belowTable)) + 'px';
        } else {
            main[0].style.removeProperty('--hoso-main-height');
        }

        var tableWidth = settings.nTableWrapper.clientWidth;
        if (settings.oScroll.sY !== height || lastTableWidth !== tableWidth) {
            var scrollTop = scrollBody.scrollTop;
            var scrollLeft = scrollBody.scrollLeft;
            lastTableWidth = tableWidth;
            settings.oScroll.sY = height;
            scrollBody.style.maxHeight = height;
            table.columns.adjust();
            scrollBody.scrollTop = scrollTop;
            scrollBody.scrollLeft = scrollLeft;
            $(scrollBody).trigger('scroll');
        }
    }

    $(window).on('resize.hosoLayout', scheduleTableLayout);
    if (window.ResizeObserver) {
        var layoutObserver = new window.ResizeObserver(scheduleTableLayout);
        layoutObserver.observe(page[0]);
        pageTitle.add(footer).each(function () { layoutObserver.observe(this); });
    }
    scheduleTableLayout();

    function reloadPeriod() {
        if (searchText()) return; // Khi đang tìm, không giới hạn ngày.
        clearTimeout(searchTimer);
        currentTotal = 0;
        currentStatistics = {};
        loadingRows = true;
        updateCounts();
        table.ajax.reload();
    }

    $('input[name="hoso-period"]').on('change', function () {
        var monthly = selectedPeriod() === 'month';
        $('#hoso-day-filter').toggle(!monthly);
        $('#hoso-date').prop('disabled', monthly);
        $('#hoso-month-filter').toggle(monthly);
        $('#hoso-month').prop('disabled', !monthly);
        updateCounts();
        reloadPeriod();
    });
    $('#hoso-date, #hoso-month').on('change', function () {
        if (this.id === 'hoso-month' && !selectedMonth()) {
            $(this).val(displayDate($('#hoso-date').attr('data-today')).slice(3));
        }
        reloadPeriod();
    });
    $('#hoso-search').on('input', function () {
        clearTimeout(searchTimer);
        loadingRows = true;
        selectableRows().prop('checked', false);
        updateCounts();
        searchTimer = setTimeout(function () {
            table.ajax.reload();
        }, 450);
    });
    $('#hoso-refresh').on('click', function () {
        clearTimeout(searchTimer);
        loadingRows = true;
        updateCounts();
        table.ajax.reload(null, false);
    });
    $('#hoso-export').on('click', function () {
        if (exporting || deletingAll) return;
        if (!window.hosoExcelExport || !window.JSZip) {
            message('Trình duyệt chưa tải được thư viện xuất Excel.', true);
            return;
        }
        var period = selectedPeriod();
        var date = selectedFilterDate();
        if ((period === 'day' && !/^\d{4}-\d{2}-\d{2}$/.test(date)) ||
            (period === 'month' && !/^\d{4}-\d{2}$/.test(date))) {
            message('Vui lòng chọn ngày hoặc tháng cần xuất Excel.', true);
            return;
        }
        exporting = true;
        updateCounts();
        var exported = null;
        $.ajax({
            url: baseUrl + 'hoso/getExportData/',
            type: 'POST',
            dataType: 'json',
            data: { csrf_token: csrf, period: period, date: date }
        }).done(function (response) {
            if (!response || !response.success || !$.isArray(response.data) || !$.isArray(response.errors)) {
                message(response && response.message ? response.message : 'Không thể lấy dữ liệu xuất Excel.', true);
                return;
            }
            if (period === 'day' && !response.data.length) {
                message('Không có hồ sơ cập nhật trong ngày ' + date + '.', true);
                return;
            }
            try {
                var sheets = period === 'month'
                    ? window.hosoExcelExport.buildMonthSheets(date, response.errors, response.data)
                    : window.hosoExcelExport.buildDaySheets(response.data, response.errors);
                var filename = (period === 'month' ? 'thongkethang' : 'Thongkengay-') + date + '.xlsx';
                exported = window.hosoExcelExport.download(sheets, filename);
            } catch (error) {
                message('Không thể tạo file Excel: ' + error.message, true);
            }
            if (exported) exported.then(function () {
                message('Đã tạo Excel ' + (period === 'month' ? 'tổng hợp lỗi tháng ' : '2 sheet hồ sơ và lỗi ngày ') + date +
                    (period === 'month' && !response.errors.length ? ' (không có lỗi).' : '.'), false);
            }, function () {
                message('Không thể tạo file Excel. Vui lòng thử lại.', true);
            }).then(function () {
                exporting = false;
                updateCounts();
            });
        }).fail(function (xhr) {
            message(xhr.status === 401 ? 'Phiên đăng nhập đã hết hạn.' : 'Không thể tải dữ liệu xuất Excel.', true);
        }).always(function () {
            if (!exported) {
                exporting = false;
                updateCounts();
            }
        });
    });

    function refreshUploadedRows() {
        // Hồ sơ mới có update_at theo ngày worker xử lý, không theo ngày đang lọc.
        if (!searchText()) {
            var today = $('#hoso-date').attr('data-today');
            if (selectedPeriod() === 'month') {
                $('#hoso-month').val(displayDate(today).slice(3));
            } else {
                $('#hoso-date').val(displayDate(today));
            }
        }
        table.ajax.reload(null, false);
    }

    window.FileProcessingPopup({
        idPrefix: 'hoso',
        trigger: '#hoso-open-upload',
        dropTarget: '#hoso-table-area',
        uploadUrl: baseUrl + 'hoso/upload/',
        progressUrl: baseUrl + 'hoso/uploadProgress/',
        csrfToken: csrf,
        fileField: 'xmlFile',
        beginUrl: baseUrl + 'hoso/beginUploadBatch/',
        validateFile: function (file) {
            if (!/\.xml$/i.test(file.name || '')) return 'Chỉ nhận file .xml.';
            if (!file.size || file.size > 5242880) return 'Dung lượng phải từ 1 byte đến 5 MB.';
            return '';
        },
        onProgress: function () {
            if (!loadingRows) table.ajax.reload(null, false);
        },
        onComplete: refreshUploadedRows
    });

    function postDelete(action, data) {
        return $.ajax({
            url: baseUrl + 'hoso/' + action + '/',
            type: 'POST',
            dataType: 'json',
            data: $.extend({ csrf_token: csrf, date: selectedDate() }, data || {})
        });
    }

    $('#hoso-table').on('click', '.hoso-delete', function () {
        if (deletingAll || loadingRows) return;
        var id = Number($(this).attr('data-id'));
        var rowDate = $(this).attr('data-date');
        if (!window.confirm('Xóa hồ sơ #' + id + '? File sẽ được chuyển vào thư mục deleted.')) return;
        deletingAll = true;
        updateCounts();
        postDelete('delete', { id: id, date: rowDate }).done(function (response) {
            message(response.message || 'Đã thực hiện thao tác.', !response.success);
        }).fail(function () { message('Không thể xóa hồ sơ.', true); }).always(function () {
            deletingAll = false;
            table.ajax.reload(null, false);
        });
    });

    $('#hoso-table').on('change', '.hoso-select', updateSelectionControls);
    $('#hoso-table-area').on('change', '.dataTables_scrollHead .hoso-select-all', function () {
        if (deletingAll || loadingRows) return;
        selectableRows().prop('checked', this.checked);
        updateSelectionControls();
    });

    $('#hoso-delete-selected').on('click', function () {
        if (deletingAll || loadingRows) return;
        var items = selectableRows().filter(':checked').map(function () {
            return { id: Number($(this).attr('data-id')), date: $(this).attr('data-date') };
        }).get();
        if (!items.length || !window.confirm('Xóa ' + items.length + ' hồ sơ đã chọn?\n\nFile sẽ được chuyển vào thư mục deleted.')) return;
        deletingAll = true;
        updateCounts();
        var deleted = 0;
        var failed = 0;
        var offset = 0;

        function finish(error) {
            deletingAll = false;
            var result = 'Đã xóa ' + deleted + '/' + items.length + ' hồ sơ đã chọn.';
            if (failed) result += ' Không thể xóa ' + failed + ' hồ sơ.';
            if (error) result += ' ' + error;
            message(result, !!error || failed > 0);
            table.ajax.reload(null, false);
        }

        function nextBatch() {
            var batch = items.slice(offset, offset + 100);
            postDelete('deleteMany', { items: JSON.stringify(batch) }).done(function (response) {
                deleted += Number(response.deleted) || 0;
                if (!response.success) {
                    finish(response.message || 'Xóa chưa hoàn tất.');
                    return;
                }
                failed += Array.isArray(response.failed) ? response.failed.length : 0;
                offset += batch.length;
                if (offset < items.length) nextBatch();
                else finish();
            }).fail(function () {
                finish('Kết nối gián đoạn, vui lòng tải lại để kiểm tra.');
            });
        }
        nextBatch();
    });

    // Chỉ hiển thị thông tin bệnh nhân và lỗi/cảnh báo đã lưu; không tải hay giải mã XML.
    var detailRequest = null;
    var detailGeneration = 0;

    function patientText(value) {
        if (value == null || typeof value === 'object') return '-';
        var text = String(value).trim();
        return text || '-';
    }

    function patientBirth(value) {
        var text = patientText(value);
        // Chuan hoa ngay sinh ve dd/MM/yyyy, chi thay doi hien thi.
        var match = /^(\d{4})[-\/]?(\d{2})[-\/]?(\d{2})(?:\d{4}(?:\d{2})?|[T\s].*)?$/.exec(text);
        if (match) return match[3] + '/' + match[2] + '/' + match[1];
        match = /^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/.exec(text);
        return match ? ('0' + match[1]).slice(-2) + '/' + ('0' + match[2]).slice(-2) + '/' + match[3] : text;
    }

    function patientGender(value) {
        var gender = patientText(value);
        return gender === '1' ? 'Nam' : (gender === '2' ? 'Nữ' : gender);
    }

    function renderPatientInfo(response, row) {
        var patient = response.thong_tin_bn && typeof response.thong_tin_bn === 'object' ? response.thong_tin_bn : {};
        var khoa = response.khoa_quan_ly && typeof response.khoa_quan_ly === 'object' ? response.khoa_quan_ly : {};
        $('#hoso-patient-name').text(patientText(patient.hoTen));
        $('#hoso-patient-code').text(patientText(patient.maBn || response.ma_bn));
        // Ưu tiên mã thẻ ở chi tiết; nếu hồ sơ cũ thiếu, lấy mã đã có ở danh sách.
        var card = patientText(patient.maThe);
        $('#hoso-patient-insurance').text(card !== '-' ? card : patientText(row && row.ma_the_bhyt));
        $('#hoso-patient-birth').text(patientBirth(patientText(patient.ngaySinh) !== '-'
            ? patient.ngaySinh : (row && row.ngay_sinh)));
        $('#hoso-patient-gender').text(patientGender(patient.gioiTinh));
        $('#hoso-patient-address').text(patientText(patient.diaChi));
        var code = patientText(khoa.ma);
        var name = patientText(khoa.ten);
        $('#hoso-patient-khoa').text(name !== '-' && code !== '-' ? name + ' (' + code + ')' : (name !== '-' ? name : code));
        var from = patientText(patient.ngayVao);
        var to = patientText(patient.ngayRa);
        $('#hoso-patient-treatment').text(from !== '-' || to !== '-'
            ? (from === '-' ? '-' : formatTreatmentDate(from)) + ' - ' + (to === '-' ? '-' : formatTreatmentDate(to))
            : '-');
    }

    function detailText(value) {
        if (value == null) return '';
        return typeof value === 'object' ? JSON.stringify(value) : String(value);
    }

    function collectDetailErrors(validation) {
        var result = [];
        ($.isArray(validation) ? validation : []).forEach(function (group) {
            if (!group || typeof group !== 'object') return;
            ($.isArray(group.errors) ? group.errors : []).forEach(function (error) {
                if (error && typeof error === 'object') result.push(error);
            });
        });
        return result;
    }

    function renderDetailErrors(validation) {
        var errors = collectDetailErrors(validation);
        var body = $('#hoso-errors').empty();
        if (!errors.length) {
            $('<tr>').append($('<td colspan="5" class="text-center text-success">')
                .text('Không có lỗi hoặc cảnh báo.')).appendTo(body);
            return;
        }
        errors.forEach(function (e, index) {
            var warning = String(e.severity || '').toLowerCase() === 'warning';
            var row = $('<tr>').addClass(warning ? 'hoso-warning-row' : 'hoso-error-row').appendTo(body);
            $('<td class="text-center hoso-detail-index">').text(index + 1).appendTo(row);
            $('<td>').text(e.display_name || e.field_name || '').appendTo(row);
            $('<td class="hoso-detail-value">').text(detailText(e.value)).appendTo(row);
            $('<td>').text((warning ? 'Cảnh báo: ' : '') + (e.message || '')).appendTo(row);
            $('<td>').text(e.huongxuly || 'Chưa có hướng xử lý').appendTo(row);
        });
    }

    $('#hoso-view-modal').on('hidden.bs.modal', function () {
        detailGeneration++;
        if (detailRequest && detailRequest.readyState !== 4) detailRequest.abort();
        detailRequest = null;
    });

    $('#hoso-table').on('click', '.hoso-view', function () {
        var id = Number($(this).attr('data-id'));
        if (!Number.isSafeInteger(id) || id <= 0) return;
        var selectedRow = table.row($(this).closest('tr')).data() || {};
        var generation = ++detailGeneration;
        if (detailRequest && detailRequest.readyState !== 4) detailRequest.abort();
        $('#hoso-view-error').hide().empty();
        $('#hoso-view-content').hide();
        $('#hoso-view-modal').modal('show');
        detailRequest = $.ajax({ url: baseUrl + 'hoso/getContent/', type: 'POST', dataType: 'json', data: { id: id } })
            .done(function (response) {
                if (generation !== detailGeneration) return;
                if (!response || !response.success) {
                    $('#hoso-view-error').text(response && response.message ? response.message : 'Không thể tải kết quả kiểm tra.').show();
                    return;
                }
                renderPatientInfo(response, selectedRow);
                renderDetailErrors(response.validation);
                $('#hoso-view-content').show();
            }).fail(function (xhr, status) {
                if (generation !== detailGeneration || status === 'abort') return;
                $('#hoso-view-error').text(xhr.status === 401 || /^\s*<!doctype|^\s*<html/i.test(xhr.responseText || '')
                    ? 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.'
                    : 'Không thể tải kết quả kiểm tra. Vui lòng thử lại.').show();
            });
    });
})(jQuery);
