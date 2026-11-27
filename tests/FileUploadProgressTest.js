// Run from the project root with Node.js.
'use strict';

const fs = require('fs');
const vm = require('vm');
const assert = require('assert');
const source = fs.readFileSync('js/file.js', 'utf8');
const start = source.indexOf('    function scheduleQueuedUploadProgress(delay)');
const end = source.indexOf('    if ($.fn.datepicker)', start);
assert(start >= 0 && end > start);

const requests = [];
const timers = new Map();
const values = {};
let timerId = 0;
let reloads = 0;
let date = '2026-11-26';
function $(selector) {
    return {
        text(value) {
            if (value === undefined) return values[selector];
            values[selector] = value;
            return this;
        },
        toggleClass() { return this; }
    };
}
$.ajax = function (options) {
    const request = { options, done(callback) { this.success = callback; return this; },
        always(callback) { this.complete = callback; return this; } };
    requests.push(request);
    return request;
};
const context = { $, baseUrl: '/', queuedUploadProgressTimer: null,
    queuedUploadProgressInFlight: false, queuedUploadFileNames: ['test.xml'],
    queuedUploadProcessing: 1, uploadGeneration: 0, uploadInProgress: false,
    revalidationInProgress: false, getDataInProgress: false, fileDataVersion: 'v1',
    selectedFileFilterDate: () => date, selectedFilePeriod: () => date.length === 7 ? 'month' : 'day',
    document: { hidden: false, getElementById: () => true },
    window: { clearTimeout(id) { timers.delete(id); }, setTimeout(callback, delay) {
        timers.set(++timerId, { callback, delay }); return timerId;
    } },
    updateFileStatistics() {}, requestFileData() { reloads++; } };
context.window.XmlUploadProgress = {
    request(url, data, names) {
        if (names.length) data.files = JSON.stringify(names);
        return $.ajax({ url, data, timeout: 15000 });
    }
};
vm.runInNewContext(source.slice(start, end), context);
function latest() { return requests[requests.length - 1]; }
function tick(delay) {
    assert.strictEqual(timers.size, 1);
    const [id, timer] = timers.entries().next().value;
    if (delay !== undefined) assert.strictEqual(timer.delay, delay);
    timers.delete(id);
    timer.callback();
}
function respond(response) { latest().success(response); latest().complete(); }

context.refreshQueuedUploadProgress();
assert.strictEqual(latest().options.timeout, 15000);
context.refreshQueuedUploadProgress();
assert.strictEqual(requests.length, 1, 'Concurrent polls are prevented');
latest().complete(); // Timeout or network failure.
assert.strictEqual(context.queuedUploadProgressInFlight, false);
assert.strictEqual(context.queuedUploadProcessing, 1);
assert.strictEqual(context.queuedUploadFileNames.length, 1);
tick(10000);
respond({ success: false });
tick(10000);
respond({ success: true, remaining: 'invalid' });
assert.strictEqual(context.queuedUploadProcessing, 1);
tick(10000);
respond({ success: true, remaining: 0, statistics: { total: 2 } });
assert.strictEqual(context.queuedUploadFileNames.length, 1, 'Incomplete response must not clear batch');
tick(10000);
date = '2026-11-25';
respond({ success: true, remaining: 0, statistics: { total: 2, success: 2, failed: 0 } });
assert.strictEqual(context.queuedUploadProcessing, 1, 'Stale response must not alter counts');
tick(0);
assert.strictEqual(latest().options.data.date, date);
respond({ success: true, remaining: 0, statistics: { total: 2, success: 2, failed: 0 }, data_version: 'v2' });
assert.strictEqual(context.queuedUploadProcessing, 0);
assert.strictEqual(context.queuedUploadFileNames.length, 0);
assert.strictEqual(values['#file-stat-success'], 2);
assert.strictEqual(reloads, 1);
assert.strictEqual(context.queuedUploadProgressInFlight, false);
assert.strictEqual(values['#file-stat-processing'], 0);
date = '2026-11';
context.refreshQueuedUploadProgress();
assert.strictEqual(latest().options.data.date, '2026-11');
assert.strictEqual(latest().options.data.period, 'month');
respond({ success: true, remaining: 3, data_version: 'v1' });
assert.strictEqual(context.queuedUploadProcessing, 3);
console.log('PASS FileUploadProgressTest');
