<div class="x_panel">
    <div class="x_title">
        <h2>Cấu hình hệ thống</h2>
        <div class="clearfix"></div>
    </div>
    <div class="x_content">
        <p class="text-muted">Bật hoặc tắt từng chức năng áp dụng khi xem nội dung file XML.</p>

        <div id="hethong-settings" class="hethong-settings">
            <div class="hethong-loading text-muted">Đang tải cấu hình...</div>
        </div>

        <div class="hethong-path-section">
            <div class="hethong-path-title">Cấu hình import XML</div>
            <div class="hethong-path-note">Áp dụng cho tài khoản được giới hạn theo khoa tại trang Hồ sơ và File XML. Tài khoản có quyền toàn khoa không bị giới hạn số file mỗi lượt.</div>
            <div class="hethong-path-card">
                <div class="hethong-path-field">
                    <label for="xml-import-limit">Số file tối đa mỗi lượt</label>
                    <input type="number" id="xml-import-limit" class="form-control" min="1" max="<?=HeThongPeer::MAX_IMPORT_LIMIT?>" step="1" required value="<?=(int) $request->getAttribute('importLimit')?>">
                </div>
                <button type="button" id="save-xml-import-limit" class="btn btn-success"><i class="fa fa-save"></i> Lưu cấu hình</button>
            </div>
            <div id="xml-import-limit-message" class="hethong-path-message" aria-live="polite"></div>
        </div>

        <div class="hethong-path-section">
            <div class="hethong-path-title">Đường dẫn đầu vào XML</div>
            <div class="hethong-path-note">
                Giá trị lưu tại bảng <code>path</code>, dòng <strong>Đầu vào</strong> (ID 1).
                XML watcher sẽ dùng đường dẫn này khi không truyền tham số <code>--dir</code>.
            </div>
            <div class="hethong-path-card">
                <div class="hethong-path-field">
                    <label for="xml-watcher-storage-path"><code>_XML_WATCHER_STORAGE_PATH_</code></label>
                    <input type="text"
                           id="xml-watcher-storage-path"
                           class="form-control"
                           maxlength="255"
                           autocomplete="off"
                           placeholder="Ví dụ: D:\xml hoặc storage/xml">
                </div>
                <button type="button" id="save-xml-watcher-path" class="btn btn-success">
                    <i class="fa fa-save"></i> Lưu đường dẫn
                </button>
            </div>
            <div id="xml-watcher-path-message" class="hethong-path-message" aria-live="polite"></div>
        </div>

        <div class="hethong-path-section">
            <div class="hethong-path-title">Đường dẫn Đẩy cổng</div>
            <div class="hethong-path-note">
                Thư mục gốc dùng để lưu bản sao XML khi Đẩy cổng. File được lưu theo dạng
                <code>&lt;đường dẫn Đẩy cổng&gt;\YYYYMMDD\file.xml</code>.
            </div>
            <div class="hethong-path-card">
                <div class="hethong-path-field">
                    <label for="portal-storage-path">Đường dẫn Đẩy cổng</label>
                    <input type="text"
                           id="portal-storage-path"
                           class="form-control"
                           maxlength="255"
                           autocomplete="off"
                           placeholder="Ví dụ: D:\Cong">
                </div>
                <button type="button" id="save-portal-storage-path" class="btn btn-success">
                    <i class="fa fa-save"></i> Lưu đường dẫn
                </button>
            </div>
            <div id="portal-storage-path-message" class="hethong-path-message" aria-live="polite"></div>
        </div>

        <div class="hethong-path-section">
            <div class="hethong-path-title">Đường dẫn đầu ra XML theo khoa</div>
            <div class="hethong-path-note">
                Cấu hình tập trung cho từng khoa gốc. Các mã khoa con dùng chung cấu hình của khoa gốc.
                Hệ thống tự thêm <code>&lt;mã khoa gốc&gt;</code> vào đường dẫn đã chọn, ví dụ
                <code>D:\Khoa\K22\processed|failed\YYYYMMDD</code>.
                Để trống sẽ dùng đường dẫn XML chung.
            </div>
            <div id="khoa-output-settings" class="khoa-output-settings">
                <div class="hethong-loading text-muted">Đang tải cấu hình đầu ra...</div>
            </div>
            <div class="khoa-output-actions">
                <button type="button" id="save-khoa-output-paths" class="btn btn-success">
                    <i class="fa fa-save"></i> Lưu cấu hình đầu ra
                </button>
            </div>
            <div id="khoa-output-message" class="hethong-path-message" aria-live="polite"></div>
        </div>
    </div>
</div>

<input type="hidden" id="hethong-csrf" value="<?=htmlspecialchars($request->getAttribute('hethongCsrf'), ENT_QUOTES, 'UTF-8')?>">

<style>
    .hethong-settings {
        max-width: 900px;
    }
    .hethong-setting-item {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 24px;
        padding: 18px 20px;
        margin-bottom: 12px;
        background: #fff;
        border: 1px solid #e6e9ed;
        border-radius: 6px;
        box-shadow: 0 1px 3px rgba(0, 0, 0, .04);
    }
    .hethong-setting-name {
        font-size: 15px;
        font-weight: 600;
        color: #34495e;
    }
    .hethong-setting-state {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-shrink: 0;
    }
    .hethong-state-label {
        min-width: 54px;
        text-align: right;
        font-size: 13px;
        font-weight: 600;
        color: #7f8c8d;
    }
    .hethong-state-label.is-enabled { color: #26b99a; }
    .system-switch {
        display: inline-block;
        position: relative;
        width: 46px;
        height: 24px;
        margin: 0;
        vertical-align: middle;
    }
    .system-switch input {
        position: absolute;
        width: 1px;
        height: 1px;
        opacity: 0;
    }
    .system-switch-slider {
        position: absolute;
        inset: 0;
        cursor: pointer;
        border-radius: 24px;
        background: #b7b7b7;
        transition: background-color .2s;
    }
    .system-switch-slider:before {
        content: '';
        position: absolute;
        width: 20px;
        height: 20px;
        left: 2px;
        top: 2px;
        border-radius: 50%;
        background: #fff;
        box-shadow: 0 1px 3px rgba(0, 0, 0, .3);
        transition: transform .2s;
    }
    .system-switch input:checked + .system-switch-slider { background: #26b99a; }
    .system-switch input:checked + .system-switch-slider:before { transform: translateX(22px); }
    .system-switch input:focus + .system-switch-slider { box-shadow: 0 0 0 2px rgba(38, 185, 154, .25); }
    .system-switch input:disabled + .system-switch-slider { cursor: wait; opacity: .6; }
    .hethong-loading,
    .hethong-empty,
    .hethong-error {
        padding: 20px;
        border: 1px dashed #d9d9d9;
        border-radius: 6px;
        text-align: center;
    }
    .hethong-error { color: #a94442; }
    .hethong-path-section {
        max-width: 900px;
        margin-top: 28px;
        padding-top: 22px;
        border-top: 1px solid #e6e9ed;
    }
    .hethong-path-title {
        margin-bottom: 5px;
        font-size: 16px;
        font-weight: 600;
        color: #34495e;
    }
    .hethong-path-note {
        margin-bottom: 12px;
        color: #7f8c8d;
    }
    .hethong-path-card {
        display: flex;
        align-items: flex-end;
        gap: 12px;
        padding: 18px 20px;
        background: #fff;
        border: 1px solid #e6e9ed;
        border-radius: 6px;
        box-shadow: 0 1px 3px rgba(0, 0, 0, .04);
    }
    .hethong-path-field {
        flex: 1;
        min-width: 0;
    }
    .hethong-path-field label {
        display: block;
        margin-bottom: 7px;
        color: #34495e;
        font-weight: 600;
    }
    .hethong-path-card .btn {
        margin-bottom: 0;
        white-space: nowrap;
    }
    .hethong-path-message {
        min-height: 20px;
        margin-top: 8px;
        font-size: 13px;
    }
    .hethong-path-message.is-success { color: #26b99a; }
    .hethong-path-message.is-error { color: #a94442; }
    .khoa-output-settings {
        border: 1px solid #e6e9ed;
        border-radius: 6px;
        background: #fff;
        max-height: 520px;
        overflow-y: auto;
        overflow-x: hidden;
    }
    .khoa-output-row {
        display: grid;
        grid-template-columns: minmax(220px, 1fr) minmax(320px, 2fr);
        gap: 12px;
        align-items: center;
        padding: 10px 12px;
        border-bottom: 1px solid #eef0f2;
    }
    .khoa-output-row:last-child { border-bottom: 0; }
    .khoa-output-name { min-width: 0; color: #34495e; }
    .khoa-output-name strong { display: inline-block; min-width: 44px; }
    .khoa-output-row .form-control { height: 32px; font-size: 12px; }
    .khoa-output-actions {
        margin-top: 12px;
        text-align: right;
    }
    .khoa-output-actions .btn { margin: 0; }
    @media (max-width: 767px) {
        .hethong-setting-item { padding: 15px; gap: 12px; }
        .hethong-setting-name { font-size: 14px; }
        .hethong-path-card {
            display: block;
            padding: 15px;
        }
        .hethong-path-card .btn {
            width: 100%;
            margin-top: 10px;
        }
        .khoa-output-row {
            grid-template-columns: 1fr;
        }
        .khoa-output-actions .btn { width: 100%; }
    }
</style>
