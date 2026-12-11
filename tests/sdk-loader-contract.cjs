const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { createHash } = require('node:crypto');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const plugin = join(__dirname, '../geetest_captcha');
const assetPath = 'assets/gt4.449261e1.js';
const source = readFileSync(join(plugin, assetPath));
const url = '/plugins/captcha/geetest_captcha/' + assetPath;
const php = String.raw`
require $argv[1].'/service/GeetestValidator.php';
require $argv[1].'/logic/GeetestCaptchaLogic.php';
$logic = new \captcha\geetest_captcha\logic\GeetestCaptchaLogic(['captcha_id' => 'examplecaptchaidexamplecaptchaid']);
$render = new ReflectionMethod($logic, 'renderCaptcha');
if (PHP_VERSION_ID < 80100) $render->setAccessible(true);
echo $render->invoke($logic, false, str_repeat('a', 64));
`;
const html = execFileSync('php', ['-r', php, plugin], { encoding: 'utf8' });
const executable = html.match(/<script>([\s\S]+?)<\/script>/)[1];

function sdkDigest(bytes) {
  return 'sha384-' + createHash('sha384').update(bytes).digest('base64');
}

function fixture(resource, supportsIntegrity = true, installsInitializer = true) {
  let requests = 0;
  let initialized = 0;
  let staleInitializer = 0;
  let completed = 0;
  let bytes = resource;
  const nodes = new Map();
  const nodeFor = (id) => {
    if (!nodes.has(id)) {
      nodes.set(id, {
        classList: { add() {}, remove() {} },
        attributes: {},
        setAttribute(name, value) { this.attributes[name] = value; },
      });
    }
    return nodes.get(id);
  };
  const window = {
    setTimeout() { return 1; },
    clearTimeout() {},
    addEventListener() {},
    removeEventListener() {},
    initGeetest4() { staleInitializer++; },
    captchaCheckSuccsss() { completed++; },
  };
  const document = {
    getElementById: nodeFor,
    createElement() {
      const script = { setAttribute() {}, remove() {} };
      if (supportsIntegrity) script.integrity = '';
      return script;
    },
    head: {
      appendChild(script) {
        requests++;
        const valid = script.src === url && script.crossOrigin === 'anonymous'
          && bytes && script.integrity === sdkDigest(bytes);
        queueMicrotask(() => {
          if (!valid) return script.onerror();
          if (installsInitializer) window.initGeetest4 = () => { initialized++; };
          script.onload();
        });
      },
    },
  };
  runInNewContext(executable, { window, document });
  return {
    get counts() { return { requests, initialized, staleInitializer, completed }; },
    get status() { return [...nodes.values()].find((node) => node.attributes['data-state']); },
    retryWith(resource) {
      bytes = resource;
      [...nodes.values()].find((node) => node.hidden === false && node.onclick).onclick();
    },
  };
}

const flush = () => new Promise(setImmediate);

test('only the pinned same-origin script can start verification', async () => {
  const run = fixture(source);
  await flush();
  assert.deepEqual(run.counts, { requests: 1, initialized: 1, staleInitializer: 0, completed: 0 });
});

test('modified bytes show failure and the retry checks the pinned bytes again', async () => {
  const run = fixture(Buffer.concat([source, Buffer.from('\n/* changed */')]));
  await flush();
  assert.equal(run.status.attributes['data-state'], 'error');
  assert.deepEqual(run.counts, { requests: 1, initialized: 0, staleInitializer: 0, completed: 0 });
  run.retryWith(source);
  await flush();
  assert.deepEqual(run.counts, { requests: 2, initialized: 1, staleInitializer: 0, completed: 0 });
});

test('script unavailable or SRI unsupported never reuses another initializer', async () => {
  for (const [bytes, supportsIntegrity, requests] of [[null, true, 1], [null, false, 0], [source, true, 1]]) {
    const run = fixture(bytes, supportsIntegrity, false);
    await flush();
    assert.equal(run.status.attributes['data-state'], 'error');
    assert.deepEqual(run.counts, { requests, initialized: 0, staleInitializer: 0, completed: 0 });
  }
});
