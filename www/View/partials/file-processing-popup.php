<?php
// Supply idPrefix, title, fileType, accept and help through $filePopup.
$filePopupEscape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$filePopupId = $filePopupEscape($filePopup['idPrefix']);
?>
<div class="modal fade file-processing-modal" id="<?=$filePopupId?>-upload-modal" tabindex="-1" role="dialog" aria-labelledby="<?=$filePopupId?>-upload-title">
    <div class="modal-dialog modal-lg" role="document"><div class="modal-content">
        <div class="modal-header">
            <h4 id="<?=$filePopupId?>-upload-title" class="modal-title"><?=$filePopupEscape($filePopup['title'])?></h4>
            <button type="button" class="close" data-dismiss="modal" aria-label="Đóng"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
            <?php if (!empty($filePopup['selectField'])): ?>
                <?php $field = $filePopup['selectField']; ?>
                <div class="form-group">
                    <label for="<?=$filePopupEscape($field['id'])?>"><?=$filePopupEscape($field['label'])?></label>
                    <select id="<?=$filePopupEscape($field['id'])?>" class="form-control" data-file-processing-field>
                        <option value=""><?=$filePopupEscape($field['placeholder'])?></option>
                        <?php foreach ($field['options'] as $option): ?>
                            <option value="<?=$filePopupEscape($option['id'])?>" <?=((string) $option['id'] === (string) $field['selected']) ? 'selected' : ''?>><?=$filePopupEscape($option['ten'])?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div id="<?=$filePopupId?>-upload-zone" class="file-processing-zone" role="button" tabindex="0"
                 aria-label="Kéo thả hoặc chọn file <?=$filePopupEscape($filePopup['fileType'])?>">
                <i class="fa fa-cloud-upload file-processing-icon" aria-hidden="true"></i>
                <strong>Kéo thả một hoặc nhiều file <?=$filePopupEscape($filePopup['fileType'])?> vào đây</strong>
                <span>hoặc bấm để chọn file</span>
                <input type="file" id="<?=$filePopupId?>-files" class="file-processing-input" accept="<?=$filePopupEscape($filePopup['accept'])?>" multiple
                       aria-label="Chọn các file <?=$filePopupEscape($filePopup['fileType'])?> để tải lên">
            </div>
            <p class="help-block"><?php if (array_key_exists('maxFiles', $filePopup)): ?>Tối đa 5 MB/file. <span data-import-limit><?=$filePopup['maxFiles'] === null ? 'Không giới hạn số file/lượt.' : 'Tối đa ' . $filePopupEscape($filePopup['maxFiles']) . ' file/lượt.'?></span> <?php endif; ?><?=$filePopupEscape($filePopup['help'])?></p>
            <div id="<?=$filePopupId?>-upload-message" class="alert file-processing-message" style="display:none" role="status" aria-live="polite"></div>
            <div id="<?=$filePopupId?>-upload-summary" class="alert file-processing-summary" style="display:none" role="status" aria-live="polite">
                <strong>Đã hoàn tất xử lý <span id="<?=$filePopupId?>-upload-total">0</span> file <?=$filePopupEscape($filePopup['fileType'])?>.</strong>
                <div class="file-processing-summary-counts">
                    <span class="text-success">Đạt: <strong id="<?=$filePopupId?>-upload-passed">0</strong></span>
                    <span class="text-warning">Lỗi: <strong id="<?=$filePopupId?>-upload-error">0</strong></span>
                    <span class="text-danger">Thất bại: <strong id="<?=$filePopupId?>-upload-failed">0</strong></span>
                </div>
                <div>Đã import <strong id="<?=$filePopupId?>-upload-imported">0</strong> file. Xem chi tiết từng file bên dưới.</div>
            </div>
            <div id="<?=$filePopupId?>-upload-results" class="file-processing-results" style="display:none">
                <table class="table table-bordered table-striped">
                    <thead><tr><th>File <?=$filePopupEscape($filePopup['fileType'])?></th><th>Trạng thái / tiến trình</th><th>Chi tiết / lý do</th></tr></thead>
                    <tbody id="<?=$filePopupId?>-upload-result-rows"></tbody>
                </table>
            </div>
        </div>
        <div class="modal-footer">
            <span id="<?=$filePopupId?>-upload-lock-message" class="text-muted" style="display:none" role="status">Đang import, vui lòng chờ xử lý tất cả file.</span>
            <button type="button" class="btn btn-default" data-dismiss="modal">Đóng</button>
        </div>
    </div></div>
</div>
