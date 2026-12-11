<?php

ini_set('display_errors', 'stderr');
ini_set('log_errors', '0');

// Run only against an authorized isolated ThinkPHP bootstrap. No framework
// source is patched and no existing cache is cleared. All business data is synthetic.
use captcha\geetest_captcha\logic\GeetestCaptchaLogic;
use captcha\geetest_captcha\service\GeetestValidator;
use think\facade\Cache;

function nativeAssert($condition, $message)
{
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
}
function nativeAwait($path)
{
    $deadline = microtime(true) + 20;
    while (!is_file($path) && microtime(true) < $deadline) {
        usleep(1000);
        clearstatcache(true, $path);
    }
    nativeAssert(is_file($path), 'barrier timeout: ' . basename($path));
}
function nativeChild(array $arguments)
{
    $command = array_merge([PHP_BINARY, __FILE__], $arguments);
    $process = proc_open(implode(' ', array_map('escapeshellarg', $command)),
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    nativeAssert(is_resource($process), 'cannot start worker');
    return [$process, $pipes];
}
function nativeJoin(array $child)
{
    $out = stream_get_contents($child[1][1]);
    $err = stream_get_contents($child[1][2]);
    fclose($child[1][1]);
    fclose($child[1][2]);
    nativeAssert(proc_close($child[0]) === 0, 'worker failed: ' . $err . $out);
    $result = json_decode($out, true);
    nativeAssert(is_array($result), 'invalid worker output: ' . $out);
    if ($err !== '') {
        $result['stderr'] = $err;
    }
    return $result;
}
function nativeUseRuntime($app, $directory)
{
    $runtime = $directory . '/runtime/';
    nativeAssert(is_dir($runtime) || mkdir($runtime, 0700, true), 'cannot create isolated runtime');
    $app->setRuntimePath($runtime);
    $app->config->set(['default' => 'gt4_native_audit', 'stores' => [
        'gt4_native_audit' => ['type' => 'File', 'path' => $runtime . 'cache/',
            'prefix' => '', 'expire' => 600, 'cache_subdir' => true, 'data_compress' => false],
    ]], 'cache');
    $app->instance('cache', new \think\Cache($app));
    $store = Cache::store();
    nativeAssert(get_class($store) === 'think\\cache\\driver\\File', 'actual driver must be native File');
    nativeAssert(strpos($store->getCacheKey('gt4_audit_anchor'), $runtime . 'cache/') === 0,
        'facade still references an existing cache: no writes performed');
    nativeAssert(app()->getRuntimePath() === $runtime, 'logic app() must use isolated runtime');
}

$options = getopt('', ['bootstrap:', 'root:', 'logic:', 'work:', 'expected:', 'worker:', 'case:', 'token:', 'rate-only']);
nativeAssert(isset($options['bootstrap'], $options['root'], $options['work']), 'required: --bootstrap --root --work');
$work = rtrim($options['work'], '/');
nativeAssert($work !== '' && $work[0] === '/' && strpos($work, '..') === false, 'work must be an absolute dedicated path');
if (!isset($options['worker'])) {
    nativeAssert(!file_exists($work), 'work must be a new directory; existing directories are never cleared');
    nativeAssert(mkdir($work, 0700, true), 'cannot create work directory');
}
require_once $options['bootstrap'];
list($app, $root) = native_http_boot($options['root']);
$source = $options['logic'] ?? __DIR__ . '/../geetest_captcha/logic/GeetestCaptchaLogic.php';
require_once __DIR__ . '/../geetest_captcha/service/GeetestValidator.php';
require_once $source;
class NativeConcurrentValidator extends GeetestValidator
{
    public $directory;
    public $pauseBase = false;
    public function verify(array $payload, $captchaId, $captchaKey, $timeoutSeconds)
    {
        if ($this->pauseBase) {
            touch($this->directory . '/base-entered-provider');
            nativeAwait($this->directory . '/release-base-provider');
        }
        return ['success' => true, 'code' => 'synthetic_success'];
    }
}
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
$_SERVER['HTTP_USER_AGENT'] = 'GT4 native File concurrency';
$_SERVER['REQUEST_URI'] = '/login';
$config = ['captcha_id' => 'examplecaptchaidexamplecaptchaid', 'captcha_key' => 'examplekeyexamplekeyexamplekeyex'];
$payload = json_encode(['provider' => 'geetest4', 'lot_number' => str_repeat('a', 32),
    'captcha_output' => str_repeat('x', 64), 'pass_token' => str_repeat('b', 32), 'gen_time' => '1786250000']);
$validator = new NativeConcurrentValidator();
$logic = new GeetestCaptchaLogic($config, $validator);

if (isset($options['worker'])) {
    nativeUseRuntime($app, $work);
    $base = $options['case'] === 'base-final' && $options['worker'] === 'base';
    $validator->directory = $work;
    $validator->pauseBase = $base;
    touch($work . '/ready-' . $options['worker']);
    if ($options['case'] === 'final-final' || substr($options['case'], -5) === '-rate') {
        nativeAwait($work . '/release-workers');
        $start = (float) file_get_contents($work . '/release-workers');
        while (microtime(true) < $start) {
            usleep(100);
        }
    }
    if ($options['case'] === 'issue-rate') {
        $html = $logic->describe(false);
        preg_match('/var token = "([a-f0-9]{64})";/', $html, $match);
        $result = ['status' => empty($match[1]) ? 400 : 200];
    } else {
        $result = $logic->verify(['token' => $options['token'], 'captcha' => $payload, 'base' => $base]);
    }
    echo json_encode(['base' => $base, 'result' => $result]);
    exit;
}
$expected = (int) ($options['expected'] ?? 1);
nativeAssert(in_array($expected, [1, 2], true), 'expected must be 1 (safe) or 2 (old vulnerability witness)');
$commonArguments = ['--bootstrap=' . $options['bootstrap'], '--root=' . $options['root'], '--logic=' . $source];
$driverReported = false;
$seed = function ($directory, $padding = 0) use ($app, $source, &$driverReported) {
    nativeUseRuntime($app, $directory);
    if (!$driverReported) {
        $reflection = new ReflectionClass(Cache::store());
        echo json_encode(['runtime' => PHP_VERSION, 'driver' => $reflection->getName(),
            'driver_source' => $reflection->getFileName(), 'driver_sha256' => hash_file('sha256', $reflection->getFileName()),
            'logic_source' => realpath($source), 'logic_sha256' => hash_file('sha256', $source)]) . "\n";
        $driverReported = true;
    }
    $token = bin2hex(random_bytes(32));
    $state = ['scope' => 'front', 'client_hash' => substr(hash('sha256', $_SERVER['REMOTE_ADDR'] . '|' . $_SERVER['HTTP_USER_AGENT']), 0, 32),
        'issued_at' => time(), 'validated_digest' => ''];
    if ($padding) {
        // Synthetic scheduler amplification only: keeps the real File::get()
        // read/unserialize window open. Driver, facade and logic stay unmodified.
        $state['synthetic_padding'] = str_repeat('x', $padding);
    }
    // Pre-create native rate bucket files before workers start. This avoids a
    // separate native File mkdir race polluting stdout during this lock test.
    $clientHash = $state['client_hash'];
    $bucket = (int) floor(time() / 60);
    for ($offset = 0; $offset < 2; $offset++) {
        nativeAssert(Cache::set('v10_geetest_rate_verify_front_' . $clientHash . '_' . ($bucket + $offset), 0, 120), 'rate seed failed');
    }
    nativeAssert(Cache::set('v10_geetest_challenge_' . hash('sha256', $token), $state, 600), 'state seed failed');
    return $token;
};

if (isset($options['rate-only'])) {
    $makeToken = function () {
        $token = bin2hex(random_bytes(32));
        nativeAssert(Cache::set('v10_geetest_challenge_' . hash('sha256', $token), [
            'scope' => 'front', 'client_hash' => substr(hash('sha256', $_SERVER['REMOTE_ADDR'] . '|' . $_SERVER['HTTP_USER_AGENT']), 0, 32),
            'issued_at' => time(), 'validated_digest' => '',
        ], 600), 'rate test challenge seed failed');
        return $token;
    };
    foreach (['issue' => 20, 'verify' => 30] as $action => $limit) {
        $directory = $work . '/' . $action . '-normal';
        $seed($directory);
        // Legitimate requests stay usable up to the actual public default limit.
        for ($index = 0; $index < $limit + 1; $index++) {
            if ($action === 'issue') {
                preg_match('/var token = "([a-f0-9]{64})";/', $logic->describe(false), $match);
                $accepted = !empty($match[1]);
            } else {
                $token = $makeToken();
                $accepted = $logic->verify(['token' => $token, 'captcha' => $payload])['status'] === 200;
            }
            nativeAssert($accepted === ($index < $limit), $action . ' sequential admission mismatch at ' . $index);
        }
        echo json_encode(['case' => $action . '-sequential-rate', 'allowed' => $limit, 'overflow_rejected' => true]) . "\n";

        $witness = false;
        for ($round = 0; $round < ($expected === 1 ? 2 : 6); $round++) {
            $directory = $work . '/' . $action . '-concurrent-' . $round;
            $seed($directory);
            $clientHash = substr(hash('sha256', $_SERVER['REMOTE_ADDR'] . '|' . $_SERVER['HTTP_USER_AGENT']), 0, 32);
            $bucket = (int) floor(time() / 60);
            for ($offset = 0; $offset < 2; $offset++) {
                // Synthetic expansion amplifies only native File read/deserialize
                // timing. Its numeric value remains precisely limit - 1.
                nativeAssert(Cache::set('v10_geetest_rate_' . $action . '_front_' . $clientHash . '_' . ($bucket + $offset),
                    str_repeat('0', 4 * 1024 * 1024) . ($limit - 1), 120), 'expanded rate seed failed');
            }
            $children = [];
            for ($index = 0; $index < 4; $index++) {
                $children[] = nativeChild(array_merge($commonArguments, ['--work=' . $directory,
                    '--worker=' . $index, '--case=' . $action . '-rate', '--token=' . $makeToken()]));
            }
            for ($index = 0; $index < 4; $index++) {
                nativeAwait($directory . '/ready-' . $index);
            }
            file_put_contents($directory . '/release-workers', (string) (microtime(true) + 0.1));
            $results = array_map('nativeJoin', $children);
            $allowed = count(array_filter($results, function ($value) { return ($value['result']['status'] ?? 0) === 200; }));
            echo json_encode(['case' => $action . '-concurrent-rate', 'round' => $round, 'initial_count' => $limit - 1,
                'remaining_capacity' => 1, 'expanded_counter_bytes' => 4 * 1024 * 1024,
                'allowed' => $allowed, 'workers' => $results], JSON_UNESCAPED_UNICODE) . "\n";
            if ($expected === 1) {
                nativeAssert($allowed === 1, $action . ': exactly one remaining admission required, got ' . $allowed);
            } elseif ($allowed > 1) {
                $witness = true;
                break;
            }
        }
        if ($expected === 2) {
            nativeAssert($witness, $action . ' old lost-update race not reproduced; inconclusive');
        }
    }
    foreach (['issue', 'verify'] as $action) {
        $directory = $work . '/' . $action . '-write-failure';
        nativeUseRuntime($app, $directory);
        $token = $makeToken();
        $clientHash = substr(hash('sha256', $_SERVER['REMOTE_ADDR'] . '|' . $_SERVER['HTTP_USER_AGENT']), 0, 32);
        $bucket = (int) floor(time() / 60);
        for ($offset = 0; $offset < 2; $offset++) {
            // An owned directory at the cache file's exact path makes the real
            // native File::set fail, regardless of the worker's OS privileges.
            $blocked = Cache::store()->getCacheKey('v10_geetest_rate_' . $action . '_front_' . $clientHash . '_' . ($bucket + $offset));
            nativeAssert(mkdir($blocked, 0700, true), 'cannot prepare isolated cache-write failure');
        }
        if ($action === 'issue') {
            preg_match('/var token = "([a-f0-9]{64})";/', $logic->describe(false), $match);
            $rejected = empty($match[1]);
        } else {
            $rejected = $logic->verify(['token' => $token, 'captcha' => $payload])['status'] === 400;
        }
        echo json_encode(['case' => $action . '-native-rate-write-failure', 'write_failure_rejected' => $rejected]) . "\n";
        nativeAssert($rejected === ($expected === 1), $action . ' unexpected native write-failure behavior');
    }
    echo 'PASS: native File rate contract; expected=' . $expected . "\n";
    exit;
}

// Four processes use the unmodified native File driver. Before-image mode must
// actually observe a double success; an inconclusive race never counts as a pass.
$witness = false;
for ($round = 0; $round < ($expected === 1 ? 3 : 6); $round++) {
    $directory = $work . '/final-final-' . $round;
    $token = $seed($directory, 4 * 1024 * 1024);
    $children = [];
    for ($index = 0; $index < 4; $index++) {
        $children[] = nativeChild(array_merge($commonArguments,
            ['--work=' . $directory, '--worker=' . $index, '--case=final-final', '--token=' . $token]));
    }
    for ($index = 0; $index < 4; $index++) {
        nativeAwait($directory . '/ready-' . $index);
    }
    file_put_contents($directory . '/release-workers', (string) (microtime(true) + 0.1));
    $results = array_map('nativeJoin', $children);
    $successes = count(array_filter($results, function ($value) { return ($value['result']['status'] ?? 0) === 200; }));
    $replay = $logic->verify(['token' => $token, 'captcha' => $payload]);
    nativeAssert(($replay['status'] ?? 0) === 400, 'final-final sequential replay must fail');
    echo json_encode(['case' => 'final-final', 'round' => $round, 'padding_bytes' => 4 * 1024 * 1024,
        'final_successes' => $successes, 'workers' => $results, 'replay' => $replay], JSON_UNESCAPED_UNICODE) . "\n";
    if ($expected === 1) {
        nativeAssert($successes === 1, 'candidate final-final must succeed exactly once');
    } elseif ($successes >= 2) {
        $witness = true;
        break;
    }
}
if ($expected === 2) {
    nativeAssert($witness, 'old final-final race not reproduced; result is inconclusive');
}

// Deterministic resurrection interleaving with an injected, synthetic validator:
// base reads -> provider waits -> final completes -> base resumes -> replay.
$directory = $work . '/base-final';
$token = $seed($directory);
$baseChild = nativeChild(array_merge($commonArguments,
    ['--work=' . $directory, '--worker=base', '--case=base-final', '--token=' . $token]));
nativeAwait($directory . '/base-entered-provider');
$finalChild = nativeChild(array_merge($commonArguments,
    ['--work=' . $directory, '--worker=final', '--case=base-final', '--token=' . $token]));
$final = nativeJoin($finalChild);
touch($directory . '/release-base-provider');
$base = nativeJoin($baseChild);
$followup = $logic->verify(['token' => $token, 'captcha' => $payload]);
$replay = $logic->verify(['token' => $token, 'captcha' => $payload]);
$successes = (($final['result']['status'] ?? 0) === 200 ? 1 : 0) + (($followup['status'] ?? 0) === 200 ? 1 : 0);
echo json_encode(['case' => 'base-final', 'final_successes' => $successes, 'base' => $base,
    'final' => $final, 'followup' => $followup, 'replay' => $replay], JSON_UNESCAPED_UNICODE) . "\n";
nativeAssert(($base['result']['status'] ?? 0) === 200, 'base positive flow must succeed');
nativeAssert(($replay['status'] ?? 0) === 400, 'base-final sequential replay must fail');
nativeAssert($successes === $expected, 'base-final expected final successes ' . $expected . ', got ' . $successes);

// Normal describe -> base -> final stays usable using the native facade/cache.
$directory = $work . '/positive';
nativeUseRuntime($app, $directory);
$html = $logic->describe(false);
preg_match('/var token = "([a-f0-9]{64})";/', $html, $match);
nativeAssert(!empty($match[1]), 'native describe must issue a token');
$token = $match[1];
nativeAssert($logic->verify(['token' => $token, 'captcha' => $payload, 'base' => true])['status'] === 200, 'normal base failed');
nativeAssert($logic->verify(['token' => $token, 'captcha' => $payload])['status'] === 200, 'normal final failed');
nativeAssert($logic->verify(['token' => $token, 'captcha' => $payload])['status'] === 400, 'normal replay accepted');
echo 'PASS: native File concurrency; expected final successes=' . $expected . "\n";
