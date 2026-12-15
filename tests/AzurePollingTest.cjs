'use strict';
// Run the actual template script with deterministic timers and a mock jqXHR transport.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const html = fs.readFileSync(path.join(__dirname, '../app/view/user/azure/server/read.html'), 'utf8');
const resourcePage = fs.readFileSync(path.join(__dirname, '../app/view/user/azure/resources.html'), 'utf8');
for (const page of [html, resourcePage]) assert.match(page, /src="\/static\/js\/azure-task\.js/);
const shared = fs.readFileSync(path.join(__dirname, '../public/static/js/azure-task.js'), 'utf8');
const script = html.match(/<script>([\s\S]*?)<\/script>/)[1].replaceAll("{:session('cloud_csrf')}", 'offline');
const timers = new Set(), listeners = new Set(), requests = [];
const window = {
    addEventListener(event, fn) { assert.equal(event, 'pagehide'); listeners.add(fn); },
    removeEventListener(event, fn) { listeners.delete(fn); }
};
let hint;
function $(selector) {
    return {
        prop() {}, css() {}, val: () => '128', data: () => 'demo',
        text(value) { if (selector === '#hint') hint = value; return this; },
        html: () => ''
    };
}
$.ajax = options => {
    const xhr = {options, abort() { this.aborted = true; options.complete(); }};
    requests.push(xhr);
    return xhr;
};
const context = vm.createContext({
    $, window, document: {querySelector: () => ({content: "offline"})},
    mdui: {confirm: (text, title, fn) => fn(), alert: () => ({close() {}})},
    setTimeout: fn => { timers.add(fn); return fn; },
    clearTimeout: fn => timers.delete(fn)
});
vm.runInContext(shared, context);
vm.runInContext(script, context);
function tick() {
    assert.equal(timers.size, 1);
    const [next] = timers;
    timers.delete(next);
    next();
}
for (const action of ['addIpv4', 'changeIpv4', 'redisk']) {
    for (const outcome of ['success', 'error', 'pagehide']) {
        context[action]({});
        context[action]({});
        assert.equal(requests.length, 1);
        const request = requests.shift().options;
        assert.equal(request.headers['X-Cloud-Csrf'], 'offline');
        assert.match(request.data.task_uuid, /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/);
        tick();
        const first = requests.shift().options;
        assert.equal(first.url, '/user/progress/' + request.data.task_uuid);
        assert.equal(timers.size, 0, 'No overlapping requests');
        first.success({current: '<span>offline</span>', schedule: 27});
        assert.equal(hint, '<span>offline</span>');
        first.complete();
        tick();
        const second = requests.shift();
        if (outcome === 'pagehide') [...listeners].forEach(fn => fn());
        else if (outcome === 'success') request.success({status: '0', content: 'rejected'});
        else request.error();
        assert.ok(second.aborted);
        assert.equal(timers.size + listeners.size, 0, action + ' leaked after ' + outcome);
    }
}
console.log('Azure VM polling: 9 scenarios passed');
