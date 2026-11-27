'use strict';

const fs = require('fs');
const vm = require('vm');
const assert = require('assert');
const JSZip = require('../scripts/jszip.min.js');
const source = fs.readFileSync('js/file.js', 'utf8');
const start = source.indexOf('    var portalHistoryRequest =');
const end = source.indexOf("    $('#datatable-file').on('click', '.btn-push-warning'", start);
assert(start >= 0 && end > start);

const values = {}, handlers = {}, requests = [], exportedWorkbooks = [];
function $(selector) {
    return {
        val(value) { if (value === undefined) return values[selector]; values[selector] = value; return this; },
        text(value) { values[selector] = value; return this; },
        prop() { return this; }, attr() { return this; }, addClass() { return this; },
        removeClass() { return this; }, toggleClass() { return this; },
        empty() { return this; }, append() { return this; }, modal() { return this; },
        on(event, callback) { handlers[selector + ' ' + event] = callback; return this; }
    };
}
$.trim = value => String(value || '').trim();
$.extend = Object.assign;
$.ajax = function (options) {
    const request = {
        options: Object.assign({}, options, { data: Object.assign({}, options.data) }),
        done(callback) { this.success = callback; return this; },
        fail(callback) { this.failure = callback; return this; },
        always(callback) { this.complete = callback; return this; },
        abort() { this.aborted = true; this.failure({}, 'abort'); if (this.complete) this.complete(); },
        respond(data) { this.success(data); if (this.complete) this.complete(); }
    };
    requests.push(request);
    return request;
};
const context = { $, baseUrl: '/', selectedFileDate: () => '2026-11-26',
    exportWorkbookSheets(sheets, filename) {
        sheets.forEach(sheet => context.buildWorksheetXml(sheet.rows));
        exportedWorkbooks.push({ sheets, filename });
        return { done(callback) { callback(); return this; }, fail() { return this; } };
    }
};
vm.runInNewContext(source.slice(source.indexOf('    function excelColumnName('), source.indexOf('    function collectExcelRecords(')), context);
vm.runInNewContext(source.slice(source.indexOf('    function buildWorksheetXml('), source.indexOf('    function exportDecodedToExcel(')), context);
vm.runInNewContext(source.slice(start, end), context);
const latest = () => requests[requests.length - 1];
const row = (id) => ({ id, cursor_id: String(id), ma_bn: '0000123', malk: '0000456', khoa_name: 'Khoa 1' });
const response = (data, total = data.length, page = 1, pages = 1) => ({ data, total, page, pages });

handlers['#btn-portal-history click']();
assert.strictEqual(latest().options.data.date, '2026-11-26');
assert.strictEqual(latest().options.data.period, 'day');
assert.strictEqual(latest().options.timeout, 15000);
const oldRequest = latest();
values['#portal-history-period'] = 'month';
values['#portal-history-khoa'] = 'K1';
handlers['#portal-history-period change'].call('#portal-history-period');
assert(oldRequest.aborted);
assert.strictEqual(latest().options.data.date, '2026-11');
assert.strictEqual(latest().options.data.khoa, 'K1');
latest().respond(response([row(300)], 251, 1, 6));
oldRequest.respond(response([], 0));
assert.strictEqual(context.portalHistoryTotal, 251, 'Stale response cannot overwrite current filter');
handlers['#portal-history-next click']();
assert.strictEqual(latest().options.data.page, 2);
latest().respond(response([row(250)], 251, 2, 6));
handlers['#btn-export-portal-history click']();
assert.strictEqual(latest().options.data.page, 1, 'Export begins at first page');
assert.strictEqual(latest().options.data.page_size, 250);
assert.strictEqual(latest().options.data.khoa, 'K1');
const batch = Array.from({ length: 250 }, (_, index) => row(300 - index));
latest().respond(response(batch, 251));
assert.strictEqual(latest().options.data.before_id, '51');
assert.strictEqual(latest().options.data.date, '2026-11');
assert.strictEqual(latest().options.data.khoa, 'K1');
latest().respond(response([row(50)], 251));
assert.strictEqual(exportedWorkbooks.length, 1);
assert.strictEqual(exportedWorkbooks[0].sheets[0].rows.length, 251);
assert.strictEqual(exportedWorkbooks[0].sheets[0].rows[0].data.MA_BN, '0000123');
assert.strictEqual(exportedWorkbooks[0].sheets[0].rows[250].data.MA_LK, '0000456');
assert.strictEqual(exportedWorkbooks[0].filename, 'lich_su_day_cong_2026-11.xlsx');
assert.strictEqual(context.portalHistoryExporting, false);
handlers['#btn-search-portal-history click']();
latest().failure({}, 'timeout');
latest().complete();
assert.strictEqual(context.portalHistoryQuery, null, 'Failed query cannot export stale results');

// Exercise the real workbook writer and ZIP library, not just the export callback.
async function verifyWorkbook() {
    let saved;
    $.fn = { dataTable: { fileSave(blob, filename) { saved = { blob, filename }; } } };
    $.Deferred = function () {
        let resolve, reject;
        const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
        return { resolve, reject, promise: () => promise };
    };
    context.JSZip = JSZip;
    vm.runInNewContext(source.slice(source.indexOf('    function exportWorkbookSheets('), source.indexOf('    function renderSelectedDecodedFile(')), context);
    const workbook = exportedWorkbooks[0];
    await context.exportWorkbookSheets(workbook.sheets, workbook.filename);
    assert.strictEqual(saved.filename, workbook.filename);
    const zip = await JSZip.loadAsync(await saved.blob.arrayBuffer());
    const xml = await zip.file('xl/worksheets/sheet1.xml').async('string');
    assert(xml.includes('<row r="252">'), 'All 251 records are written');
    assert(xml.includes('<autoFilter ref="A1:H252"/>'));
    assert(/<c r="D2" t="inlineStr"[^>]*><is><t[^>]*>0000456<\/t>/.test(xml));
    assert(/<c r="F2" t="inlineStr"[^>]*><is><t[^>]*>0000123<\/t>/.test(xml));
    assert(context.buildWorksheetXml([{ data: { STT: 1, MA_BN: '00001' } }]).includes('00001'), 'Missing styles are supported');
    console.log('PASS PortalHistoryTest (day/month, department, pagination, actual XLSX, text identifiers, timeout)');
}
verifyWorkbook().catch(error => { console.error(error); process.exitCode = 1; });
