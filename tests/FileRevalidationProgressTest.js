// Run from the project root with Node.js.
'use strict';

const fs = require('fs');
const vm = require('vm');
const assert = require('assert');
const source = fs.readFileSync('js/file.js', 'utf8');
const start = source.indexOf("    $('#btn-revalidate-all').on('click', function () {");
const end = source.indexOf('\n    refreshQueuedUploadProgress();', start);
assert(start >= 0 && end > start);

const elements = {};
const requests = [];
const timers = [];
const messages = [];
let date = '2026-11-26';
let handler;
function $(selector) {
    if (typeof selector === 'object') return selector;
    if (!elements[selector]) elements[selector] = {
        disabled: false,
        value: '',
        prop(key, value) { this[key] = value; return this; },
        html(value) { if (value === undefined) return this.value; this.value = value; return this; },
        text(value) { this.value = value; return this; },
        toggleClass() { return this; },
        on(event, callback) { handler = callback; return this; }
    };
    return elements[selector];
}
$.ajax = function (options) {
    const request = { options, done(callback) { this.success = callback; return this; },
        fail(callback) { this.failure = callback; return this; } };
    requests.push(request);
    return request;
};
const button = $('#btn-revalidate-all');
const dateInput = $('#file-stat-date');
const context = { $, baseUrl: '/', csrfToken: 'test', revalidationInProgress: false,
    pausedRevalidations: Object.create(null), revalidateButtonHtml: 'Quét lại ngày đã chọn',
    selectedFileDate: () => date, selectedFilePeriod: () => 'day', refreshQueuedUploadProgress() {}, requestFileData() {},
    document: { hidden: false }, window: { setTimeout(callback) { timers.push(callback); } },
    alert(message) { messages.push(message); } };
vm.runInNewContext(source.slice(start, end), context);
function click() { handler.call(button); }
function latest() { return requests[requests.length - 1]; }
function tick() { assert(timers.length); timers.shift()(); }
function progress(remaining) { latest().success({ success: true, progress: { remaining } }); }

click();
assert.strictEqual(latest().options.type, 'POST');
assert.strictEqual(latest().options.timeout, 15000);
latest().success({ success: true, total: 10 });
for (let i = 1; i <= 5; i++) {
    latest().failure({});
    if (i < 5) {
        assert(button.disabled && dateInput.disabled);
        assert(button.value.includes(i + '/5'));
        tick();
    }
}
assert(!button.disabled && !dateInput.disabled && !context.revalidationInProgress);
assert.strictEqual(timers.length, 0);
assert(button.value.includes('Tiếp tục'));
assert.strictEqual(context.pausedRevalidations[date].total, 10);
click();
assert.strictEqual(latest().options.type, 'GET');
latest().failure({});
tick();
progress(2);
tick();
latest().failure({});
assert(button.value.includes('1/5'), 'Successful progress resets consecutive failures');
tick();
progress(0);
assert(!button.disabled && !dateInput.disabled && !context.pausedRevalidations[date]);
assert(messages[messages.length - 1].includes('10 file'));

click();
latest().failure({});
assert(!button.disabled && context.pausedRevalidations[date].total === null);
click();
assert.strictEqual(latest().options.type, 'GET');
progress(0);
assert(!context.pausedRevalidations[date]);
assert(messages[messages.length - 1].includes('Không còn hồ sơ'));

click();
latest().success({ success: true, total: 3 });
latest().success({ success: false, message: 'Không thể đọc tiến độ' });
assert(!button.disabled && context.pausedRevalidations[date].total === 3);
date = '2026-11-25';
click();
assert.strictEqual(latest().options.type, 'POST', 'Paused queue is scoped to selected date');
latest().success({ success: true, total: 0 });
assert(context.pausedRevalidations['2026-11-26']);
console.log('PASS FileRevalidationProgressTest');
