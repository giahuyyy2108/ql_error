/**
 * Bootstrap/jQuery file processing popup. Each instance uses a unique idPrefix.
 * uploadUrl returns {success, receipt, message}; progressUrl accepts csrf_token and
 * JSON receipts, returning {success, results: [{id, status, message}]}.
 * Statuses: queued, processing, passed, error, failed. Optional validateFile
 * returns a rejection message; appendFormData adds page-specific upload fields.
 * onStart receives the file count; onProgress runs when files finish;
 * onComplete receives the final counts.
 */
window.FileProcessingPopup = function (options) {
    'use strict';
    var $ = window.jQuery;
    var prefix = '#' + options.idPrefix;
    var uploading = false;
    var uploadSending = false;
    var uploadPollTimer = null;
    var uploadGeneration = 0;
    var uploadResults = [];
    var uploadModal = $(prefix + '-upload-modal').appendTo(document.body);
    var uploadLockedElements = [];

    function confirmUploadNavigation(event) {
        event.preventDefault();
        event.returnValue = '';
    }

    function setUploadLocked(locked) {
        uploading = locked;
        uploadModal.find('[data-dismiss="modal"]').prop('disabled', locked);
        $(prefix + '-upload-lock-message').toggle(locked);
        $(prefix + '-upload-zone').toggleClass('is-uploading', locked)
            .attr('aria-disabled', String(locked)).attr('tabindex', locked ? '-1' : '0');
        $(prefix + '-files').prop('disabled', locked);
        uploadModal.find('[data-file-processing-field]').prop('disabled', locked);

        if (locked) {
            uploadModal.modal('show');
            uploadModal[0].focus();
            // Inert keeps background links, buttons and keyboard navigation inaccessible.
            uploadModal.siblings().not('.modal-backdrop, [inert]').each(function () {
                this.setAttribute('inert', '');
                uploadLockedElements.push(this);
            });
            window.addEventListener('beforeunload', confirmUploadNavigation);
        } else {
            uploadLockedElements.forEach(function (element) { element.removeAttribute('inert'); });
            uploadLockedElements = [];
            window.removeEventListener('beforeunload', confirmUploadNavigation);
        }
    }

    uploadModal.on('hide.bs.modal', function (event) {
        if (uploading) event.preventDefault();
    });

    function uploadMessage(text, isError) {
        $(prefix + '-upload-message').toggleClass('alert-danger', !!isError)
            .toggleClass('alert-info', !isError).text(text).show();
    }

    function renderFileUploadProgress(item) {
        var progress = item.row.find('.file-processing-progress');
        var bar = progress.find('.progress-bar');
        var percent = item.status === 'waiting' ? 0 : (item.status === 'uploading' ? item.uploadPercent : 100);
        var isUpload = item.status === 'waiting' || item.status === 'uploading';
        var color = { waiting: '', uploading: 'info', queued: 'warning', processing: 'info', passed: 'success', error: 'warning', failed: 'danger' }[item.status];
        var label = { waiting: 'Chờ tải lên', uploading: 'Đang tải lên', queued: 'Đã tải lên, chờ xử lý', processing: 'Đang kiểm tra file', passed: 'Đạt', error: 'Lỗi', failed: 'Thất bại' }[item.status];
        bar.removeClass('progress-bar-info progress-bar-warning progress-bar-success progress-bar-danger')
            .addClass(color ? 'progress-bar-' + color : '')
            .toggleClass('progress-bar-striped active', item.status === 'processing')
            .css('width', percent + '%');
        progress.attr('aria-valuetext', isUpload ? label + ' ' + percent + '%' : label);
        var showPercent = isUpload || item.status === 'queued' || item.status === 'passed' || item.status === 'error';
        if (showPercent) progress.attr('aria-valuenow', percent);
        else progress.removeAttr('aria-valuenow');
        item.row.find('.file-processing-percent').text(showPercent ? percent + '%' : '');
    }

    function renderUploadResults() {
        var labels = {
            waiting: ['default', 'Chờ tải lên'], uploading: ['info', 'Đang tải lên'],
            queued: ['warning', 'Chờ xử lý'], processing: ['info', 'Đang xử lý'],
            passed: ['success', 'Đạt'], error: ['warning', 'Lỗi'], failed: ['danger', 'Thất bại']
        };
        uploadResults.forEach(function (item) {
            var label = labels[item.status];
            item.row.find('.file-processing-status').attr('class', 'file-processing-status label label-' + label[0]).text(label[1]);
            renderFileUploadProgress(item);
            item.row.find('.file-processing-detail').text(item.message || '');
        });
    }

    function showUploadSummary() {
        var counts = { passed: 0, error: 0, failed: 0 };
        uploadResults.forEach(function (item) { counts[item.status]++; });
        $(prefix + '-upload-total').text(uploadResults.length);
        $(prefix + '-upload-passed').text(counts.passed);
        $(prefix + '-upload-error').text(counts.error);
        $(prefix + '-upload-failed').text(counts.failed);
        $(prefix + '-upload-imported').text(counts.passed + counts.error);
        $(prefix + '-upload-summary').removeClass('alert-success alert-warning alert-danger')
            .addClass(counts.failed === uploadResults.length ? 'alert-danger' :
                (counts.error || counts.failed ? 'alert-warning' : 'alert-success')).show();
        return { total: uploadResults.length, passed: counts.passed, error: counts.error,
            failed: counts.failed, imported: counts.passed + counts.error };
    }

    function finishUploadBatch() {
        setUploadLocked(false);
        $(prefix + '-upload-message').hide();
        renderUploadResults();
        var summary = showUploadSummary();
        if (options.onComplete) options.onComplete(summary);
    }

    function watchUploadedFiles() {
        var generation = uploadGeneration;
        var pollOffset = 0;

        function isComplete(item) {
            return ['passed', 'error', 'failed'].indexOf(item.status) !== -1;
        }

        function poll() {
            if (generation !== uploadGeneration) return;
            // Poll up to 500 receipts at once and rotate through larger batches.
            var pending = uploadResults.slice(pollOffset).concat(uploadResults.slice(0, pollOffset))
                .filter(function (item) { return item.receipt && !isComplete(item); }).slice(0, 500);
            if (!pending.length) {
                if (uploadSending) uploadPollTimer = window.setTimeout(poll, 1500);
                else finishUploadBatch();
                return;
            }
            pollOffset = uploadResults.indexOf(pending[pending.length - 1]) + 1;
            function retry() {
                if (generation !== uploadGeneration) return;
                pending.forEach(function (item) {
                    item.message = 'Tạm thời chưa cập nhật được tiến độ. Đang tự kết nối lại...';
                });
                renderUploadResults();
                uploadPollTimer = window.setTimeout(poll, 10000);
            }
            $.ajax({ url: options.progressUrl, type: 'POST', dataType: 'json', timeout: 15000,
                data: { csrf_token: options.csrfToken, receipts: JSON.stringify(pending.map(function (item) { return item.receipt; })) }
            }).done(function (result) {
                if (generation !== uploadGeneration) return;
                if (!result || !result.success || !$.isArray(result.results) || result.results.length !== pending.length) {
                    retry();
                    return;
                }
                var updates = pending.map(function (item) {
                    return result.results.filter(function (entry) { return entry && entry.id === item.receipt; })[0];
                });
                if (updates.some(function (entry) { return !entry || ['queued', 'processing', 'passed', 'error', 'failed'].indexOf(entry.status) === -1; })) {
                    retry(); return;
                }
                var completed = false;
                pending.forEach(function (item, index) {
                    item.status = updates[index].status;
                    item.message = updates[index].message;
                    if (isComplete(item)) completed = true;
                });
                renderUploadResults();
                if (!uploadSending && uploadResults.every(isComplete)) {
                    finishUploadBatch(); return;
                }
                if (completed && options.onProgress) options.onProgress();
                uploadPollTimer = window.setTimeout(poll, 2500);
            }).fail(retry);
        }

        uploadPollTimer = window.setTimeout(poll, 1500);
    }

    function uploadFiles(fileList) {
        if (uploading) return;
        var files = Array.prototype.slice.call(fileList || []);
        if (!files.length) return;
        setUploadLocked(true);
        $(prefix + '-upload-summary').hide();
        uploadMessage('Đang kiểm tra giới hạn import...');
        $.ajax({
            url: options.beginUrl, type: 'POST', dataType: 'json',
            data: { csrf_token: options.csrfToken, count: files.length }
        }).done(function (response) {
            if (response && Object.prototype.hasOwnProperty.call(response, 'limit')) {
                uploadModal.find('[data-import-limit]').text(response.limit === null
                    ? 'Không giới hạn số file/lượt.' : 'Tối đa ' + response.limit + ' file/lượt.');
            }
            if (!response || !response.success || !response.batch_token) {
                setUploadLocked(false);
                uploadMessage(response && response.message ? response.message : 'Không thể bắt đầu import.', true);
                return;
            }
            startUpload(files, response.batch_token);
        }).fail(function () {
            setUploadLocked(false);
            uploadMessage('Không thể kết nối máy chủ để kiểm tra giới hạn import.', true);
        });
    }

    function startUpload(files, batchToken) {
        window.clearTimeout(uploadPollTimer);
        uploadGeneration++;
        uploadSending = true;
        $(prefix + '-upload-summary').hide();
        if (options.onStart) options.onStart(files.length);
        var rows = $(prefix + '-upload-result-rows').empty();
        uploadResults = files.map(function (file) {
            var progress = $('<div>').addClass('progress file-processing-progress').attr({
                role: 'progressbar', 'aria-label': 'Tiến trình ' + file.name, 'aria-valuemin': 0, 'aria-valuemax': 100
            }).append($('<div>').addClass('progress-bar'));
            var state = $('<td>').addClass('file-processing-state').append(
                $('<span>').addClass('file-processing-status label'),
                $('<div>').addClass('file-processing-progress-line').append(progress, $('<span>').addClass('file-processing-percent').attr('aria-hidden', 'true'))
            );
            var row = $('<tr>').append($('<td>').text(file.name), state, $('<td>').addClass('file-processing-detail'));
            rows.append(row);
            return { row: row, status: 'waiting', uploadPercent: 0, message: '' };
        });
        $(prefix + '-upload-results').show();
        renderUploadResults();

        function finish() {
            uploadSending = false;
            $(prefix + '-upload-message').hide();
        }

        function next(index) {
            if (index === files.length) { finish(); return; }
            var file = files[index];
            var item = uploadResults[index];
            function fail(reason) {
                item.status = 'failed';
                item.message = reason;
                renderUploadResults();
            }
            uploadMessage('Đang gửi file ' + (index + 1) + '/' + files.length + ': ' + file.name);
            var validationError = options.validateFile ? options.validateFile(file) : '';
            if (validationError) {
                fail(validationError);
                next(index + 1);
                return;
            }

            var form = new FormData();
            item.status = 'uploading';
            item.message = 'Đang gửi lên máy chủ...';
            renderUploadResults();
            form.append(options.fileField, file, file.name);
            form.append('csrf_token', options.csrfToken);
            form.append('batch_token', batchToken);
            if (options.appendFormData) options.appendFormData(form, file);
            $.ajax({
                url: options.uploadUrl, type: 'POST',
                data: form, processData: false, contentType: false, dataType: 'json',
                xhr: function () {
                    var xhr = $.ajaxSettings.xhr();
                    if (xhr.upload) xhr.upload.addEventListener('progress', function (event) {
                        if (event.lengthComputable && event.total > 0 && item.status === 'uploading') {
                            item.uploadPercent = Math.min(100, Math.floor(event.loaded * 100 / event.total));
                            item.message = 'Đã gửi ' + item.uploadPercent + '%';
                            renderFileUploadProgress(item);
                            item.row.find('.file-processing-detail').text(item.message);
                        }
                    });
                    return xhr;
                }
            }).done(function (response) {
                if (response && response.success && response.receipt) {
                    item.receipt = response.receipt;
                    item.status = 'queued';
                    item.message = 'Đã tiếp nhận, đang chờ worker.';
                    renderUploadResults();
                } else {
                    fail(response && response.success ? 'Máy chủ chưa trả mã theo dõi kết quả.' : (response && response.message ? response.message : 'Không thể tải lên.'));
                }
            }).fail(function (xhr) {
                fail(xhr.responseJSON && xhr.responseJSON.message
                    ? xhr.responseJSON.message : 'Kết nối tải file thất bại.');
            }).always(function () { next(index + 1); });
        }

        watchUploadedFiles();
        next(0);
    }

    $(options.trigger).on('click', function () {
        $(prefix + '-upload-modal').modal('show');
    });
    $(prefix + '-files').on('change', function () {
        uploadFiles(this.files);
        this.value = ''; // Cho phép chọn lại cùng tên file sau khi tải.
    });
    $(prefix + '-upload-zone')
        .on('click', function (event) {
            if (!uploading && event.target !== $(prefix + '-files')[0]) $(prefix + '-files').trigger('click');
        })
        .on('keydown', function (event) {
            if (!uploading && (event.key === 'Enter' || event.key === ' ')) {
                event.preventDefault();
                $(prefix + '-files').trigger('click');
            }
        })
        .on('dragenter dragover', function (event) {
            event.preventDefault(); event.stopPropagation();
            if (!uploading) $(this).addClass('is-dragging');
        })
        .on('dragleave dragend', function (event) {
            event.preventDefault(); event.stopPropagation();
            if (!event.relatedTarget || !$.contains(this, event.relatedTarget)) {
                $(this).removeClass('is-dragging');
            }
        })
        .on('drop', function (event) {
            event.preventDefault(); event.stopPropagation();
            $(this).removeClass('is-dragging');
            if (!uploading) uploadFiles(event.originalEvent.dataTransfer.files);
        });

    $(options.dropTarget)
        .on('dragenter dragover', function (event) {
            event.preventDefault(); event.stopPropagation();
            if (!uploading) $(this).addClass('is-dragging');
        })
        .on('dragleave dragend', function (event) {
            event.preventDefault(); event.stopPropagation();
            if (!event.relatedTarget || !$.contains(this, event.relatedTarget)) {
                $(this).removeClass('is-dragging');
            }
        })
        .on('drop', function (event) {
            event.preventDefault(); event.stopPropagation();
            $(this).removeClass('is-dragging');
            if (uploading || !event.originalEvent.dataTransfer.files.length) return;
            $(prefix + '-upload-modal').modal('show');
            uploadFiles(event.originalEvent.dataTransfer.files);
        });
    // Tránh trình duyệt mở file khi thả ngoài khu vực nhận file.
    $(document).on('dragover drop', function (event) {
        var transfer = event.originalEvent && event.originalEvent.dataTransfer;
        if (transfer && transfer.types && Array.prototype.indexOf.call(transfer.types, 'Files') !== -1) {
            event.preventDefault();
        }
    });

};
