<?php
$filePopup = array(
    'idPrefix' => 'file',
    'title' => 'Thêm file XML',
    'fileType' => 'XML',
    'accept' => '.xml,text/xml,application/xml',
    'maxFiles' => $request->getAttribute('importLimit') ?: null,
    'help' => 'File được đưa vào hàng đợi và xử lý tự động.'
);
if ($request->getAttribute('canChooseUploadKhoa')) {
    $uploadKhoaOptions = $request->getAttribute('uploadKhoaOptions');
    $filePopup['selectField'] = array(
        'id' => 'upload-id-khoa',
        'label' => 'Khoa nhập hồ sơ',
        'placeholder' => '-- Tự xác định từ XML1 --',
        'options' => is_array($uploadKhoaOptions) ? $uploadKhoaOptions : array(),
        'selected' => (string) $request->getAttribute('currentUserKhoa')
    );
}
require __DIR__ . '/../../View/partials/file-processing-popup.php';
?>
