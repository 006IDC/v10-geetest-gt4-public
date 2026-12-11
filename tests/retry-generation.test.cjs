const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../geetest_captcha/logic/GeetestCaptchaLogic.php'), 'utf8');
const script = source.split('<script>')[1].split('</script>')[0];

async function flushPromises() {
    for (let turn = 0; turn < 6; turn++) await Promise.resolve();
}

function runtime(admin) {
    const ids = ['root', 'mount', 'status', 'retry', 'cancel'];
    const nodes = Object.fromEntries(ids.map(id => [id, {
        classList: {add() {}, remove() {}},
        style: {},
        setAttribute(name, value) { this[name] = value; },
    }]));
    const values = {
        ROOT_JSON: 'root', MOUNT_JSON: 'mount', STATUS_JSON: 'status',
        RETRY_JSON: 'retry', CANCEL_JSON: 'cancel', TOKEN_JSON: 'test-token',
        CAPTCHA_ID_JSON: '0'.repeat(32), LANGUAGE_JSON: 'zho',
        RISK_TYPE_JSON: '', SDK_PATH_JSON: '/fake-sdk.js', SDK_INTEGRITY_JSON: 'sha384-test',
        SERVICE_FAILURE_JSON: 'service error', SDK_FAILURE_JSON: 'sdk error',
        CALLBACK_FAILURE_JSON: 'callback error', TIMEOUT: 1000, IS_ADMIN: admin,
    };
    const initializers = [];
    const scripts = [];
    const callbacks = [];
    const timers = new Map();
    const windowErrors = new Set();
    let nextTimer = 0;
    const window = {
        setTimeout(fn) { timers.set(++nextTimer, fn); return nextTimer; },
        clearTimeout(id) { timers.delete(id); },
        addEventListener(type, fn) { if (type === 'error') windowErrors.add(fn); },
        removeEventListener(type, fn) { if (type === 'error') windowErrors.delete(fn); },
        captchaCheckSuccsss(...args) { callbacks.push(args); },
        captchaCheckCancel() { callbacks.push('cancel'); },
    };
    const document = {
        getElementById(id) { return nodes[id]; },
        createElement() { return {integrity: '', setAttribute() {}, remove() {}}; },
        head: {appendChild(element) { scripts.push(element); }},
    };
    vm.runInNewContext(script.replace(/__([A-Z_]+)__/g, (_, key) => {
        assert.ok(Object.hasOwn(values, key), key);
        return JSON.stringify(values[key]);
    }), {window, document});
    return {
        window, nodes, timers, initializers, scripts, callbacks,
        sdkReady(element = scripts.at(-1)) {
            window.initGeetest4 = (options, callback) => initializers.push({options, callback});
            element.onload();
        },
        windowError() {
            for (const receive of windowErrors) receive({filename: 'https://static.geetest.com/gt4.js'});
        },
        state() { return nodes.status['data-state']; },
        nextTimeout() {
            const [id, fn] = timers.entries().next().value;
            timers.delete(id);
            fn();
        },
    };
}

const proof = {
    lot_number: 'fake-lot', captcha_output: 'fake-output', pass_token: 'fake-pass', gen_time: '123',
};

function instance() {
    return {
        events: {}, destroyed: 0, shown: 0, mounted: 0,
        destroy() { this.destroyed++; this.events.close?.(); },
        onReady(fn) { this.events.ready = fn; },
        onSuccess(fn) { this.events.success = fn; },
        onError(fn) { this.events.error = fn; },
        onClose(fn) { this.events.close = fn; },
        onFail(fn) { this.events.fail = fn; },
        showCaptcha() { this.shown++; },
        appendTo() { this.mounted++; },
        getValidate() { return proof; },
    };
}

for (const admin of [false, true]) {
    test(`${admin ? 'admin' : 'front'} challenge ignores late SDK callbacks and supports normal success`, async () => {
        const r = runtime(admin);
        r.sdkReady();
        await flushPromises();
        const old = instance();
        r.initializers[0].callback(old);
        const watchdog = r.timers.values().next().value;
        r.nextTimeout();
        assert.equal(r.state(), 'error');
        assert.equal(old.destroyed, 1);

        r.nodes.retry.onclick();
        await flushPromises();
        assert.equal(r.initializers[1].options.product, admin ? 'float' : 'bind');
        const current = instance();
        r.initializers[1].callback(current);
        r.windowError();
        watchdog();
        assert.equal(r.state(), 'loading');
        current.events.ready();
        assert.equal(current.mounted, admin ? 1 : 0);
        assert.equal(current.shown, admin ? 0 : 1);

        old.events.ready();
        old.events.error();
        old.events.close();
        old.events.fail();
        old.events.success();
        const late = instance();
        r.initializers[0].callback(late);
        assert.equal(late.destroyed, 1);
        assert.equal(current.destroyed, 0);
        assert.equal(r.state(), 'ready');
        assert.deepEqual(r.callbacks, []);

        current.events.fail();
        assert.equal(r.state(), 'error');
        current.events.success();
        assert.equal(r.state(), 'success');
        current.events.fail();
        assert.equal(r.state(), 'success');
        assert.deepEqual(r.callbacks, [[true, JSON.stringify({provider: 'geetest4', ...proof}), 'test-token', false]]);
        r.nextTimeout();
        assert.equal(current.destroyed, 1);
    });
}

test('delayed success cleanup cannot destroy a newer retry', async () => {
    const r = runtime(false);
    r.sdkReady();
    await flushPromises();
    const old = instance();
    r.initializers[0].callback(old);
    old.events.ready();
    old.events.success();
    r.nodes.retry.onclick();
    await flushPromises();
    const current = instance();
    r.initializers[1].callback(current);
    current.events.ready();
    r.nextTimeout();
    assert.equal(old.destroyed, 1);
    assert.equal(current.destroyed, 0);
    assert.equal(r.state(), 'ready');
    r.nodes.cancel.onclick();
    assert.equal(current.destroyed, 1);
    assert.equal(r.callbacks.at(-1), 'cancel');
});

test('SDK loader error permits retry and its old load callback is ignored', async () => {
    const r = runtime(false);
    const first = r.scripts[0];
    first.onerror();
    await flushPromises();
    assert.equal(r.state(), 'error');
    r.nodes.retry.onclick();
    r.sdkReady(first);
    r.sdkReady();
    await flushPromises();
    assert.equal(r.initializers.length, 1);
    const current = instance();
    r.initializers[0].callback(current);
    current.events.ready();
    assert.equal(r.state(), 'ready');
});
