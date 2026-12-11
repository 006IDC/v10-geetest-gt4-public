<?php
// CLI: php tests/native-settings.php /path/to/the/official/10.7.5.zip
// Use the pinned native settings methods and validator with an in-memory model.
namespace think {
    class Lang
    {
        public function has($key) { return false; }
    }

    class Model
    {
        public static $config = '{}';
        public $id = 1;

        public function where(...$args) { return $this; }
        public function find() { return $this; }
        public function toArray() { return ['name' => 'GeetestCaptcha', 'config' => self::$config]; }
        public function startTrans() {}
        public function lock($lock) { return $this; }
        public function value($field) { return self::$config; }
        public function save($data) { self::$config = $data['config']; }
        public function commit() {}
        public function rollback() {}
    }
}

namespace app\common\lib {
    class Plugin
    {
        public function getConfigFilePath() { return GEETEST_PLUGIN_PATH . '/config.php'; }
        public function getConfig() { return json_decode(\think\Model::$config, true); }
    }
}

namespace {
    use app\admin\model\PluginModel;
    use captcha\geetest_captcha\GeetestCaptcha;
    use think\Model;
    use think\Validate;

    function get_plugin_class($name, $module) { return GeetestCaptcha::class; }
    function get_admin_id() { return 1; }
    function request() { return (object) ['admin_name' => 'synthetic']; }
    function lang($key, $params = []) { return $key; }
    function active_log(...$args) {}
    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    $archive = $argv[1] ?? '';
    $expected = 'c7deb65bdc3a9cc3f016d1841b565c5b86e322ce21a974ab9fa61175580059c4';
    check(is_file($archive) && hash_file('sha256', $archive) === $expected, 'Provide the pinned official V10 10.7.5 ZIP');
    $zip = new ZipArchive();
    check($zip->open($archive) === true, 'Cannot read the pinned official V10 ZIP');
    foreach ([
        'vendor/topthink/think-helper/src/helper/Str.php',
        'vendor/topthink/framework/src/think/Validate.php',
        'app/admin/model/PluginModel.php',
    ] as $member) {
        $bytes = $zip->getFromName('10.7.5/' . $member);
        check(is_string($bytes) && substr($bytes, 0, 5) === '<?php', 'Missing native source ' . $member);
        eval(substr($bytes, 5));
    }
    $zip->close();
    Validate::maker(function (Validate $validate) { $validate->setLang(new \think\Lang()); });

    putenv('GEETEST_CAPTCHA_ID');
    putenv('GEETEST_CAPTCHA_KEY');
    define('GEETEST_PLUGIN_PATH', __DIR__ . '/../geetest_captcha');
    require GEETEST_PLUGIN_PATH . '/service/GeetestValidator.php';
    require GEETEST_PLUGIN_PATH . '/logic/GeetestCaptchaLogic.php';
    require GEETEST_PLUGIN_PATH . '/GeetestCaptcha.php';

    $native = new PluginModel();
    $plugin = new GeetestCaptcha();
    $first = str_repeat('a', 32);
    $second = str_repeat('b', 32);
    $params = ['module' => 'captcha', 'name' => 'GeetestCaptcha'];
    $config = ['captcha_id' => str_repeat('1', 32), 'token_ttl' => '600', 'verification_mode' => 'smart'];
    $read = function () use ($native, $params) {
        return array_column($native->setting($params)['config'], null, 'field')['captcha_key'];
    };
    $write = function (array $data) use ($native, $params) {
        return $native->settingPost($params + ['config' => $data]);
    };
    $stored = function () { return json_decode(Model::$config, true)['captcha_key'] ?? null; };

    check($read()['value'] === '', 'First settings read unexpectedly showed a key');
    check($write($config + ['captcha_key' => ''])['status'] === 200, 'Native blank save failed');
    check($stored() === '' && $plugin->GeetestCaptchaVerify([])['code'] === 'not_configured', 'Blank first save enabled verification');
    check(strpos($plugin->GeetestCaptchaDescribeAdmin(), '极验参数尚未配置') !== false, 'Blank first save did not explain unavailable verification');
    check($write($config + ['captcha_key' => $first])['status'] === 200 && $stored() === $first, 'Initial key was not stored');
    check($read()['value'] === '', 'Native settings returned the initial key');
    check($write($config)['status'] === 200 && $stored() === $first, 'An omitted key changed the stored key');
    check($write($config + ['captcha_key' => ''])['status'] === 200 && $stored() === $first, 'A blank key changed the stored key');
    check($write($config + ['captcha_key' => 'bad/key'])['status'] === 400 && $stored() === $first, 'Malformed update replaced the stored key');
    check($write($config + ['captcha_key' => $second])['status'] === 200 && $stored() === $second, 'Replacement key was not stored');
    check($read()['value'] === '' && $plugin->GeetestCaptchaVerify([])['code'] !== 'not_configured', 'Rotation exposed the key or left verification unconfigured');
    echo "PASS native initial setup, blank/omitted retention, masked read, malformed update rejection and rotation\n";
}
