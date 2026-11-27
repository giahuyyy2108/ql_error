'use strict';
const fs = require('fs');
const vm = require('vm');
const assert = require('assert');
const source = fs.readFileSync('js/file-processing-popup.js', 'utf8');
const start = source.indexOf('    function watchUploadedFiles()');
const end = source.indexOf('    function uploadFiles(fileList)', start);
assert(start >= 0 && end > start);
let timer, request, completed = 0, reloads = 0;
const items = [{ receipt: 'a', status: 'queued' }, { status: 'uploading' }];
const context = {
    uploadGeneration: 1, uploadPollTimer: null, uploadSending: true, uploadResults: items,
    options: { progressUrl: '/test/progress/', csrfToken: 'test', onProgress() { reloads++; } },
    renderUploadResults() {},
    finishUploadBatch() { completed++; },
    $: { isArray: Array.isArray, ajax(options) {
        request = { options, done(fn) { this.resolve = fn; return this; }, fail(fn) { this.reject = fn; return this; } };
        return request;
    } },
    window: {
        setTimeout(callback, delay) { timer = { callback, delay }; return 1; }
    }
};
vm.runInNewContext(source.slice(start, end), context);
function tick(delay) { assert.strictEqual(timer.delay, delay); const fn = timer.callback; timer = null; fn(); }
function resolve(results) { request.resolve({ success: true, results }); }
context.watchUploadedFiles();
tick(1500);
assert.strictEqual(request.options.url, '/test/progress/');
assert.strictEqual(request.options.data.csrf_token, 'test');
assert.deepStrictEqual(JSON.parse(request.options.data.receipts), ['a']);
request.reject();
assert(items[0].message.includes('Đang tự kết nối lại'));
assert.strictEqual(items[1].message, undefined);
tick(10000);
resolve([{ id: 'a', status: 'processing' }]);
for (let i = 0; i < 125; i++) {
    tick(2500);
    resolve([{ id: 'a', status: 'processing' }]);
}
assert.strictEqual(reloads, 0, 'Unchanged progress must not reload rows');
tick(2500);
resolve([{ id: 'a', status: 'passed', message: 'OK' }]);
assert.strictEqual(items[0].status, 'passed');
assert.strictEqual(reloads, 1);
assert.strictEqual(completed, 0, 'Do not finish while another file is uploading');
tick(2500);
assert.strictEqual(timer.delay, 1500);
items[1].receipt = 'b';
items[1].status = 'queued';
items.push({ receipt: 'c', status: 'queued' });
context.uploadSending = false;
tick(1500);
assert.deepStrictEqual(JSON.parse(request.options.data.receipts), ['b', 'c']);
resolve([{ id: 'b', status: 'error', message: 'Validation error' }, { id: 'c', status: 'processing' }]);
assert.strictEqual(items[1].status, 'error');
assert.strictEqual(items[1].message, 'Validation error');
assert.strictEqual(completed, 0);
tick(2500);
assert.deepStrictEqual(JSON.parse(request.options.data.receipts), ['c']);
resolve([{ id: 'c', status: 'failed', message: 'Invalid XML' }]);
assert.strictEqual(items[2].status, 'failed');
assert.strictEqual(items[2].message, 'Invalid XML');
assert.strictEqual(completed, 1);
assert.strictEqual(timer, null);

// A batch with more than 500 files must poll every receipt without exceeding the API cap.
context.uploadResults = Array.from({ length: 1001 }, (_, index) => ({ receipt: 'large-' + index, status: 'queued' }));
context.watchUploadedFiles();
tick(1500);
for (let i = 0; i < 3; i++) {
    const receipts = JSON.parse(request.options.data.receipts);
    assert.strictEqual(receipts.length, i === 2 ? 1 : 500);
    assert.strictEqual(receipts[0], 'large-' + i * 500);
    resolve(receipts.map(id => ({ id, status: 'passed' })));
    if (i < 2) tick(2500);
}
assert.strictEqual(completed, 2);
assert(context.uploadResults.every(item => item.status === 'passed'));

const summaryStart = source.indexOf('    function showUploadSummary()');
const summaryEnd = source.indexOf('    function watchUploadedFiles()', summaryStart);
assert(summaryStart >= 0 && summaryEnd > summaryStart);
const summaryValues = {};
let summaryClass, summaryShown, unlocked, refreshed;
const summaryContext = {
    prefix: '#other',
    options: { onComplete(summary) { refreshed = JSON.parse(JSON.stringify(summary)); } },
    uploadResults: items.concat([{ status: 'failed' }]),
    $(selector) { return {
        text(value) { summaryValues[selector] = value; },
        removeClass() { return this; },
        addClass(value) { summaryClass = value; return this; },
        show() { summaryShown = true; },
        hide() {}
    }; },
    setUploadLocked(value) { unlocked = !value; },
    renderUploadResults() {}
};
vm.runInNewContext(source.slice(summaryStart, summaryEnd), summaryContext);
summaryContext.finishUploadBatch();
assert(summaryShown && unlocked && refreshed);
assert.deepStrictEqual(refreshed, { total: 4, passed: 1, error: 1, failed: 2, imported: 2 });
assert.deepStrictEqual(summaryValues, {
    '#other-upload-total': 4, '#other-upload-passed': 1, '#other-upload-error': 1,
    '#other-upload-failed': 2, '#other-upload-imported': 2
});
assert.strictEqual(summaryClass, 'alert-warning');
summaryContext.uploadResults = [{ status: 'passed' }];
summaryContext.showUploadSummary();
assert.strictEqual(summaryClass, 'alert-success');
assert.strictEqual(summaryValues['#other-upload-failed'], 0);
summaryContext.uploadResults = [{ status: 'failed' }];
summaryContext.showUploadSummary();
assert.strictEqual(summaryClass, 'alert-danger');
assert.strictEqual(summaryValues['#other-upload-imported'], 0);

const lockStart = source.indexOf('    var uploadModal =');
const lockEnd = source.indexOf('    function uploadMessage(', lockStart);
assert(lockStart >= 0 && lockEnd > lockStart);
let hideHandler, navigationHandler, modalShown = false, closeDisabled, inputDisabled, lockMessage;
const background = { inert: false, setAttribute(name) { assert.strictEqual(name, 'inert'); this.inert = true; },
    removeAttribute(name) { assert.strictEqual(name, 'inert'); this.inert = false; } };
const modal = {
    0: { focus() {} }, appendTo() { return this; },
    find() { return { prop(name, value) { closeDisabled = value; } }; },
    modal(action) { assert.strictEqual(action, 'show'); modalShown = true; },
    siblings() { return { not(selector) {
        assert.strictEqual(selector, '.modal-backdrop, [inert]');
        return { each(callback) { callback.call(background); } };
    } }; },
    on(name, handler) { assert.strictEqual(name, 'hide.bs.modal'); hideHandler = handler; }
};
const zone = { toggleClass() { return this; }, attr() { return this; } };
const lockContext = {
    prefix: '#hoso',
    uploading: false, document: { body: {} },
    $(selector) { return { '#hoso-upload-modal': modal, '#hoso-upload-zone': zone,
        '#hoso-upload-lock-message': { toggle(value) { lockMessage = value; } },
        '#hoso-files': { prop(name, value) { inputDisabled = value; } } }[selector]; },
    window: {
        addEventListener(name, handler) { assert.strictEqual(name, 'beforeunload'); navigationHandler = handler; },
        removeEventListener(name, handler) { assert.strictEqual(handler, navigationHandler); navigationHandler = null; }
    }
};
vm.runInNewContext(source.slice(lockStart, lockEnd), lockContext);
let prevented = false;
const event = { preventDefault() { prevented = true; } };
hideHandler(event);
assert.strictEqual(prevented, false);
lockContext.setUploadLocked(true);
assert(lockContext.uploading && modalShown && background.inert && closeDisabled && inputDisabled && lockMessage);
hideHandler(event);
assert(prevented, 'Closing the upload modal must be blocked during import');
prevented = false;
navigationHandler(event);
assert(prevented && event.returnValue === '');
lockContext.setUploadLocked(false);
assert(!lockContext.uploading && !background.inert && !closeDisabled && !inputDisabled && !lockMessage && !navigationHandler);
prevented = false;
hideHandler(event);
assert.strictEqual(prevented, false, 'Closing must work again after import');

const renderStart = source.indexOf('    function renderFileUploadProgress(item)');
const renderEnd = source.indexOf('    function renderUploadResults()', renderStart);
assert(renderStart >= 0 && renderEnd > renderStart);
vm.runInNewContext(source.slice(renderStart, renderEnd), context);
const classes = new Set();
const attrs = {};
let width, percentText;
const bar = {
    removeClass(value) { value.split(' ').forEach(name => classes.delete(name)); return this; },
    addClass(value) { if (value) classes.add(value); return this; },
    toggleClass(value, enabled) { value.split(' ').forEach(name => enabled ? classes.add(name) : classes.delete(name)); return this; },
    css(name, value) { assert.strictEqual(name, 'width'); width = value; return this; }
};
const progress = {
    find() { return bar; },
    attr(name, value) { attrs[name] = value; return this; },
    removeAttr(name) { delete attrs[name]; return this; }
};
const item = { row: { find(selector) {
    return selector === '.file-processing-progress' ? progress : { text(value) { percentText = value; } };
} }, uploadPercent: 37 };
function render(status) { item.status = status; context.renderFileUploadProgress(item); }
render('waiting');
assert.strictEqual(width, '0%');
render('uploading');
assert.strictEqual(width, '37%');
assert.strictEqual(percentText, '37%');
assert.strictEqual(attrs['aria-valuenow'], 37);
render('queued');
assert(classes.has('progress-bar-warning'));
render('processing');
assert(classes.has('active'));
assert.strictEqual(attrs['aria-valuenow'], undefined);
assert.strictEqual(percentText, '');
render('passed');
assert(classes.has('progress-bar-success') && !classes.has('active'));
assert.strictEqual(percentText, '100%');
render('error');
assert(classes.has('progress-bar-warning') && !classes.has('progress-bar-success'));
assert.strictEqual(percentText, '100%');
render('failed');
assert(classes.has('progress-bar-danger') && !classes.has('progress-bar-success'));
assert.strictEqual(percentText, '');
console.log('PASS HosoWorkerProgressTest');
