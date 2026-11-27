'use strict';
const fs = require('fs');
const vm = require('vm');
const assert = require('assert');
const source = fs.readFileSync('js/common.js', 'utf8');
const start = source.indexOf('window.XmlUploadProgress =');
const end = source.indexOf('jQuery(function($){', start);
assert(start >= 0 && end > start);

const requests = [];
const elements = new Map();
function $(selector) {
    if (!elements.has(selector)) elements.set(selector, {
        classes: new Set(), attrs: {}, visible: false,
        find(child) { return $(selector + ' ' + child); },
        removeClass(names) { names.split(' ').forEach(name => this.classes.delete(name)); return this; },
        addClass(names) { names.split(' ').forEach(name => this.classes.add(name)); return this; },
        toggleClass(names, enabled) { return enabled ? this.addClass(names) : this.removeClass(names); },
        show() { this.visible = true; return this; },
        text(value) { this.value = value; return this; },
        attr(name, value) { this.attrs[name] = value; return this; },
        removeAttr(name) { delete this.attrs[name]; return this; },
        css(name, value) { this[name] = value; return this; }
    });
    return elements.get(selector);
}
$.extend = Object.assign;
$.Deferred = function () {
    return {
        done(fn) { this.success = fn; return this; },
        fail(fn) { this.failure = fn; return this; },
        resolve(value) { if (this.success) this.success(value); },
        reject() { if (this.failure) this.failure(); },
        promise() { return this; }
    };
};
$.ajax = function (options) {
    const deferred = $.Deferred();
    requests.push({ options, deferred });
    return deferred;
};
const context = { window: {}, jQuery: $ };
vm.runInNewContext(source.slice(start, end), context);
const worker = context.window.XmlUploadProgress;
worker.render('#progress', 100, null);
assert.strictEqual($('#progress').visible, true);
assert.strictEqual($('#progress .progress').attrs['aria-valuenow'], undefined);
worker.render('#progress', 100, 40);
assert.strictEqual($('#progress .progress-bar').width, '60%');
assert.strictEqual($('#progress .progress-bar').value, '60%');
worker.retry('#progress');
assert($('#progress').classes.has('alert-warning'));
assert.strictEqual($('#progress .progress-bar').width, '60%');
worker.render('#progress', 100, 0);
assert($('#progress').classes.has('alert-success'));
assert.strictEqual($('#progress .progress').attrs['aria-valuenow'], 100);
assert(!$('#progress .progress-bar').classes.has('active'));

const names = Array.from({ length: 250 }, (_, i) => 'test-' + i + '.xml');
let response;
worker.request('/file/uploadProgress/', { date: '2026-11-26' }, names).done(value => { response = value; });
assert.strictEqual(requests.length, 1);
for (let i = 0; i < 3; i++) {
    assert.strictEqual(JSON.parse(requests[i].options.data.files).length, i === 2 ? 50 : 100);
    assert.strictEqual(requests[i].options.timeout, 15000);
    const remaining = 10 + i;
    requests[i].deferred.resolve({ success: true, remaining, statistics: { total: 300 + remaining, success: 200, failed: 100 } });
}
assert.strictEqual(response.remaining, 33);
assert.strictEqual(response.statistics.total, 333);
let rejected = false;
worker.request('/hoso/uploadProgress/', { csrf_token: 'test' }, names).fail(() => { rejected = true; });
requests[3].deferred.resolve({ success: true, remaining: 101 });
assert.strictEqual(rejected, true);
assert.strictEqual(requests.length, 4);
console.log('PASS XmlWorkerProgressTest');
