<?php

namespace app\common\lib {
    class Plugin {}
}

namespace think\facade {
    class Db
    {
        public static $rows = [];
        public static $calls = [];
        public static $fail = false;
        public static function name($name)
        {
            self::$calls[] = ['name', $name];
            if (self::$fail) throw new \RuntimeException('synthetic registry read failure');
            return new \Gt4Fixture\RegistryQuery();
        }
    }
}

namespace Gt4Fixture {
    class RegistryQuery
    {
        private $where = [];
        private $fields = [];
        private $limit = 0;
        public function where($field, $value)
        {
            \think\facade\Db::$calls[] = ['where', $field, $value];
            $this->where[$field] = $value;
            return $this;
        }
        public function field($fields)
        {
            \think\facade\Db::$calls[] = ['field', $fields];
            $this->fields = explode(',', $fields);
            return $this;
        }
        public function lock($value)
        {
            \think\facade\Db::$calls[] = ['lock', $value];
            return $this;
        }
        public function limit($value) { $this->limit = $value; return $this; }
        public function select() { return $this; }
        public function toArray()
        {
            $rows = [];
            foreach (\think\facade\Db::$rows as $row) {
                // Native MySQL's usual case-insensitive collation may return
                // noncanonical text; the production guard must check it again.
                foreach ($this->where as $field => $value) {
                    if (strcasecmp((string) ($row[$field] ?? ''), $value) !== 0) continue 2;
                }
                $rows[] = array_intersect_key($row, array_flip($this->fields));
            }
            return array_slice($rows, 0, $this->limit);
        }
    }
    class GoodProvider extends \app\common\lib\Plugin
    {
        public function TpCaptchaDescribe() {}
        public function TpCaptchaDescribeAdmin() {}
        public function TpCaptchaVerify($param) {}
    }
    class Alternative extends \app\common\lib\Plugin
    {
        public function LocalCaptchaDescribe() {}
        public function LocalCaptchaDescribeAdmin() {}
        public function LocalCaptchaVerify($param) {}
    }
    class WrongBase
    {
        public function TpCaptchaDescribe() {}
        public function TpCaptchaDescribeAdmin() {}
        public function TpCaptchaVerify($param) {}
    }
    abstract class AbstractProvider extends GoodProvider {}
    class NoDescribe extends \app\common\lib\Plugin
    {
        public function TpCaptchaDescribeAdmin() {}
        public function TpCaptchaVerify($param) {}
    }
    class NoAdmin extends \app\common\lib\Plugin
    {
        public function TpCaptchaDescribe() {}
        public function TpCaptchaVerify($param) {}
    }
    class NoVerify extends \app\common\lib\Plugin
    {
        public function TpCaptchaDescribe() {}
        public function TpCaptchaDescribeAdmin() {}
    }
    class PrivateVerify extends \app\common\lib\Plugin
    {
        public function TpCaptchaDescribe() {}
        public function TpCaptchaDescribeAdmin() {}
        private function TpCaptchaVerify($param) {}
    }
    class StaticVerify extends \app\common\lib\Plugin
    {
        public function TpCaptchaDescribe() {}
        public function TpCaptchaDescribeAdmin() {}
        public static function TpCaptchaVerify($param) {}
    }
}

namespace {
    // Synthetic native boundary only: no configuration file, DB or network.
    $selection = null;
    $selectionError = false;
    $resolverError = false;
    $resolverOverride = null;
    $configurationReads = [];
    $resolverReads = [];
    function configuration($name)
    {
        global $selection, $selectionError, $configurationReads;
        $configurationReads[] = $name;
        if ($selectionError) throw new \RuntimeException('synthetic selection read failure');
        return $selection;
    }
    // Frozen native name resolution: common.php::get_plugin_class (captcha
    // branch) and ThinkPHP helper.php::parse_name, supplied official V10 10.7.4.
    function get_plugin_class($name, $module)
    {
        global $resolverError, $resolverOverride, $resolverReads;
        $resolverReads[] = [$name, $module];
        if ($resolverError) throw new \RuntimeException('synthetic resolver failure');
        if ($resolverOverride !== null) return $resolverOverride;
        $name = ucwords($name);
        $pluginDir = strtolower(trim(preg_replace('/[A-Z]/', '_\\0', $name), '_'));
        return "{$module}\\{$pluginDir}\\{$name}";
    }
    function plugin_method_exist($plugin, $module, $action)
    {
        $class = get_plugin_class($plugin, $module);
        $method = $plugin . str_replace(' ', '', ucwords(str_replace('_', ' ', $action)));
        return class_exists($class) && in_array($method, get_class_methods($class), true);
    }
    class_alias(\Gt4Fixture\Alternative::class, 'captcha\\local_captcha\\LocalCaptcha');
    $classCases = [
        'missing' => null, 'wrong-base' => \Gt4Fixture\WrongBase::class,
        'abstract' => \Gt4Fixture\AbstractProvider::class,
        'no-describe' => \Gt4Fixture\NoDescribe::class,
        'no-admin' => \Gt4Fixture\NoAdmin::class, 'no-verify' => \Gt4Fixture\NoVerify::class,
        'private-verify' => \Gt4Fixture\PrivateVerify::class,
        'static-verify' => \Gt4Fixture\StaticVerify::class,
    ];
    $mode = $argv[1] ?? 'main';
    if ($mode !== 'main' && !array_key_exists($mode, $classCases)) throw new \LogicException('invalid fixture mode');
    $fixture = $mode === 'main' ? \Gt4Fixture\GoodProvider::class : $classCases[$mode];
    if ($fixture !== null) class_alias($fixture, 'captcha\\tp_captcha\\TpCaptcha');
    require_once __DIR__ . '/../geetest_captcha/GeetestCaptcha.php';
    $plugin = new \captcha\geetest_captcha\GeetestCaptcha();
    $cases = 0;

    function uninstallCase($name, $selected, $refuse, array $options = [])
    {
        global $plugin, $selection, $selectionError, $resolverError,
            $resolverOverride, $configurationReads, $resolverReads, $cases;
        $selection = $selected;
        $selectionError = !empty($options['selection_error']);
        $resolverError = !empty($options['resolver_error']);
        $resolverOverride = $options['resolved_class'] ?? null;
        $configurationReads = [];
        $resolverReads = [];
        \think\facade\Db::$calls = [];
        \think\facade\Db::$fail = !empty($options['registry_error']);
        \think\facade\Db::$rows = $options['rows'] ?? [
            ['id' => 7, 'module' => 'captcha', 'name' => 'TpCaptcha', 'status' => 1],
        ];
        $before = serialize([$selection, \think\facade\Db::$rows]);
        $rejected = false;
        try {
            if ($plugin->uninstall() !== true) throw new \LogicException('uninstall must explicitly complete');
        } catch (\RuntimeException $e) {
            $rejected = true;
            if (strpos($e->getMessage(), 'TpCaptcha') === false) {
                throw new \LogicException($name . ': refusal must explain the native switch');
            }
        }
        if ($rejected !== $refuse || serialize([$selection, \think\facade\Db::$rows]) !== $before
            || $configurationReads !== ['captcha_plugin']) {
            throw new \LogicException($name . ': unexpected decision or state mutation');
        }
        foreach ($resolverReads as $read) {
            if ($read[1] !== 'captcha') throw new \LogicException($name . ': wrong native module');
        }
        if (!$refuse) {
            $expected = [['name', 'plugin'], ['where', 'module', 'captcha'], ['where', 'name', $selected ?? 'TpCaptcha'],
                ['field', 'id,module,name,status'], ['lock', true]];
            if (\think\facade\Db::$calls !== $expected) {
                throw new \LogicException($name . ': native replacement registration must be checked and locked');
            }
        }
        $cases++;
    }
    if ($mode !== 'main') {
        // Each process has an independent class table, so these exercise actual
        // missing/invalid classes rather than mocking class_exists/reflection.
        uninstallCase('replacement class ' . $mode, 'TpCaptcha', true);
        if (\think\facade\Db::$calls) throw new \LogicException('invalid class must refuse before registry lookup');
        exit(0);
    }
    uninstallCase('selected exact registered name', 'GeetestCaptcha', true);
    uninstallCase('selected remains selected after native status=0', 'GeetestCaptcha', true);
    uninstallCase('selected lower case', 'geetestcaptcha', true);
    uninstallCase('selected mixed case', 'gEeTeStCaPtChA', true);
    uninstallCase('resolved own class identity', 'SyntheticAlias', true, [
        'resolved_class' => '\\CAPTCHA\\GEETEST_CAPTCHA\\GEETESTCAPTCHA',
    ]);
    uninstallCase('native TpCaptcha selected', 'TpCaptcha', false);
    uninstallCase('alternate installed provider', 'LocalCaptcha', false, ['rows' => [
        ['id' => 8, 'module' => 'captcha', 'name' => 'LocalCaptcha', 'status' => 1],
    ]]);
    uninstallCase('alternate disabled', 'LocalCaptcha', true, ['rows' => [
        ['id' => 8, 'module' => 'captcha', 'name' => 'LocalCaptcha', 'status' => 0],
    ]]);
    uninstallCase('alternate missing registration', 'LocalCaptcha', true);
    uninstallCase('unverified selected provider', 'SyntheticCaptcha', true);
    uninstallCase('deleted selected provider', 'DeletedCaptcha', true);
    uninstallCase('native null selector default', null, false);
    if (array_unique(array_column($resolverReads, 0)) !== ['TpCaptcha']) throw new \LogicException('native null selector default');
    uninstallCase('TpCaptcha lower case breaks native refresh selector', 'tpcaptcha', true);
    uninstallCase('TpCaptcha initial case variation', 'tpCaptcha', true);
    uninstallCase('configuration read failure', 'TpCaptcha', true, ['selection_error' => true]);
    uninstallCase('non-string selector', ['GeetestCaptcha'], true);
    uninstallCase('empty selector', '', true);
    uninstallCase('resolver failure', 'TpCaptcha', true, ['resolver_error' => true]);
    uninstallCase('invalid resolved class', 'TpCaptcha', true, ['resolved_class' => false]);
    uninstallCase('empty resolved class', 'TpCaptcha', true, ['resolved_class' => '']);
    uninstallCase('inconsistent resolver', 'TpCaptcha', true, ['resolved_class' => 'captcha\\other\\Other']);
    uninstallCase('noncanonical resolver case', 'TpCaptcha', true, [
        'resolved_class' => 'CAPTCHA\\TP_CAPTCHA\\TPCAPTCHA',
    ]);
    uninstallCase('missing registration', 'TpCaptcha', true, ['rows' => []]);
    uninstallCase('disabled replacement', 'TpCaptcha', true, ['rows' => [
        ['id' => 7, 'module' => 'captcha', 'name' => 'TpCaptcha', 'status' => 0],
    ]]);
    uninstallCase('duplicate registration', 'TpCaptcha', true, ['rows' => [
        ['id' => 7, 'module' => 'captcha', 'name' => 'TpCaptcha', 'status' => 1],
        ['id' => 8, 'module' => 'captcha', 'name' => 'TpCaptcha', 'status' => 1],
    ]]);
    uninstallCase('wrong module registration', 'TpCaptcha', true, ['rows' => [
        ['id' => 7, 'module' => 'addon', 'name' => 'TpCaptcha', 'status' => 1],
    ]]);
    uninstallCase('noncanonical registry name', 'TpCaptcha', true, ['rows' => [
        ['id' => 7, 'module' => 'captcha', 'name' => 'tpcaptcha', 'status' => 1],
    ]]);
    uninstallCase('noncanonical registry module', 'TpCaptcha', true, ['rows' => [
        ['id' => 7, 'module' => 'CAPTCHA', 'name' => 'TpCaptcha', 'status' => 1],
    ]]);
    uninstallCase('invalid registration id', 'TpCaptcha', true, ['rows' => [
        ['id' => 0, 'module' => 'captcha', 'name' => 'TpCaptcha', 'status' => 1],
    ]]);
    uninstallCase('registry read failure', 'TpCaptcha', true, ['registry_error' => true]);
    uninstallCase('native PDO string scalars', 'TpCaptcha', false, ['rows' => [
        ['id' => '7', 'module' => 'captcha', 'name' => 'TpCaptcha', 'status' => '1'],
    ]]);
    foreach (array_keys($classCases) as $case) {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($case);
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) throw new \LogicException('cannot start class fixture');
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process) !== 0 || $output !== '' || $error !== '') {
            throw new \LogicException('class fixture failed: ' . $case);
        }
        $cases++;
    }
    fwrite(STDOUT, "PASS: {$cases} uninstall selector/replacement contract cases (synthetic native boundary)\n");
}
