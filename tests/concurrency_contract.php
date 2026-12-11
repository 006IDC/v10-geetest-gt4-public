<?php

// File-backed process harness, not a substitute for the target ThinkPHP File
// driver check. Use --logic=/path/to/exact/old.php --expected=2 for the before image.
namespace think\cache\driver {
    class File
    {
        public function pull($key)
        {
            $value = \think\facade\Cache::get($key);
            \think\facade\Cache::delete($key);
            return $value;
        }
    }
}
namespace think\facade {
    class Cache
    {
        public static $directory;
        public static $delay = 0;
        private static function path($key)
        {
            return self::$directory . '/' . hash('sha256', $key) . '.cache';
        }
        public static function get($key, $default = null)
        {
            $path = self::path($key);
            $value = is_file($path) ? unserialize(file_get_contents($path)) : $default;
            // Pause AFTER reading, exposing the old get/delete interleaving.
            if (strpos($key, 'v10_geetest_challenge_') === 0 && self::$delay) {
                usleep(self::$delay);
            }
            return $value;
        }
        public static function set($key, $value, $ttl = null)
        {
            return file_put_contents(self::path($key), serialize($value), LOCK_EX) !== false;
        }
        public static function delete($key)
        {
            $path = self::path($key);
            return !is_file($path) || unlink($path);
        }
        public static function store()
        {
            return new \think\cache\driver\File();
        }
    }
}
namespace {
    function app()
    {
        return new class {
            public function getRuntimePath()
            {
                return \think\facade\Cache::$directory . '/';
            }
        };
    }
    use captcha\geetest_captcha\logic\GeetestCaptchaLogic;
    use captcha\geetest_captcha\service\GeetestValidator;
    use think\facade\Cache;

    $options = getopt('', ['logic:', 'expected:', 'work:', 'worker:', 'case:', 'token:']);
    $source = $options['logic'] ?? __DIR__ . '/../geetest_captcha/logic/GeetestCaptchaLogic.php';
    require_once __DIR__ . '/../geetest_captcha/service/GeetestValidator.php';
    require_once $source;
    class ConcurrentValidator extends GeetestValidator
    {
        public function verify(array $payload, $captchaId, $captchaKey, $timeoutSeconds)
        {
            return ['success' => true, 'code' => 'success'];
        }
    }
    function assertion($condition, $message)
    {
        if (!$condition) {
            fwrite(STDERR, 'FAIL: ' . $message . "\n");
            exit(1);
        }
    }
    function awaitFile($path)
    {
        $deadline = microtime(true) + 10;
        while (!is_file($path) && microtime(true) < $deadline) {
            usleep(1000);
        }
        assertion(is_file($path), 'process barrier timed out');
    }
    $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
    $_SERVER['HTTP_USER_AGENT'] = 'GT4 synthetic concurrency';
    $_SERVER['REQUEST_URI'] = '/login';
    $config = ['captcha_id' => 'examplecaptchaidexamplecaptchaid', 'captcha_key' => 'examplekeyexamplekeyexamplekeyex'];
    $payload = json_encode(['provider' => 'geetest4', 'lot_number' => str_repeat('a', 32),
        'captcha_output' => str_repeat('x', 64), 'pass_token' => str_repeat('b', 32), 'gen_time' => '1786250000']);
    $logic = new GeetestCaptchaLogic($config, new ConcurrentValidator());

    if (isset($options['worker'])) {
        Cache::$directory = $options['work'];
        $base = $options['case'] === 'base-final' && $options['worker'] === '0';
        Cache::$delay = $options['case'] === 'base-final' ? ($base ? 600000 : 100000) : 300000;
        touch(Cache::$directory . '/ready-' . $options['worker']);
        awaitFile(Cache::$directory . '/release');
        $result = $logic->verify(['token' => $options['token'], 'captcha' => $payload, 'base' => $base]);
        echo json_encode(['base' => $base, 'result' => $result]);
        exit;
    }

    $root = $options['work'] ?? sys_get_temp_dir() . '/gt4-concurrency-' . bin2hex(random_bytes(6));
    assertion(!is_dir($root) || count(scandir($root)) === 2, 'work directory must be empty');
    assertion(is_dir($root) || mkdir($root, 0700, true), 'cannot create work directory');
    $expected = (int) ($options['expected'] ?? 1);
    foreach (['final-final', 'base-final'] as $case) {
        Cache::$directory = $root . '/' . $case;
        mkdir(Cache::$directory, 0700);
        $token = bin2hex(random_bytes(32));
        $state = ['scope' => 'front', 'client_hash' => substr(hash('sha256', $_SERVER['REMOTE_ADDR'] . '|' . $_SERVER['HTTP_USER_AGENT']), 0, 32),
            'issued_at' => time(), 'validated_digest' => $case === 'base-final'
                ? GeetestValidator::payloadDigest(GeetestValidator::decodePayload($payload)) : ''];
        Cache::set('v10_geetest_challenge_' . hash('sha256', $token), $state, 600);
        $processes = [];
        for ($index = 0; $index < 2; $index++) {
            $command = [PHP_BINARY, __FILE__, '--worker=' . $index, '--logic=' . $source,
                '--work=' . Cache::$directory, '--case=' . $case, '--token=' . $token];
            $process = proc_open(implode(' ', array_map('escapeshellarg', $command)),
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            assertion(is_resource($process), 'cannot start worker');
            $processes[] = [$process, $pipes];
        }
        awaitFile(Cache::$directory . '/ready-0');
        awaitFile(Cache::$directory . '/ready-1');
        touch(Cache::$directory . '/release');
        $successes = 0;
        $results = [];
        foreach ($processes as $entry) {
            $out = stream_get_contents($entry[1][1]);
            $err = stream_get_contents($entry[1][2]);
            fclose($entry[1][1]);
            fclose($entry[1][2]);
            assertion(proc_close($entry[0]) === 0, 'worker failed: ' . $err);
            $result = json_decode($out, true);
            assertion(is_array($result), 'invalid worker output: ' . $out);
            $results[] = $result;
            if (!$result['base'] && ($result['result']['status'] ?? 0) === 200) {
                $successes++;
            }
        }
        Cache::$delay = 0;
        $followup = $logic->verify(['token' => $token, 'captcha' => $payload]);
        $successes += ($followup['status'] ?? 0) === 200 ? 1 : 0;
        $replay = $logic->verify(['token' => $token, 'captcha' => $payload]);
        assertion(($replay['status'] ?? 0) === 400, 'sequential replay must fail');
        echo json_encode(['case' => $case, 'final_successes' => $successes, 'workers' => $results,
            'followup' => $followup, 'replay' => $replay], JSON_UNESCAPED_UNICODE) . "\n";
        assertion($successes === $expected, $case . ': expected final successes ' . $expected . ', got ' . $successes);
    }
    echo 'PASS: concurrency contract, expected final successes=' . $expected . "\n";
}
