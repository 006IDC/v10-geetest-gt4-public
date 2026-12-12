<?php

namespace think\cache\driver {
    class File {}
}

namespace think\facade {
    class Cache
    {
        private static $items = [];
        public static $failDelete = false;
        public static $throwChallengeSet = false;
        public static $failSet = false;
        public static $failChallengeSet = false;
        public static $unsupportedStore = false;

        public static function all()
        {
            return self::$items;
        }

        public static function set($key, $value, $ttl = null)
        {
            if (self::$throwChallengeSet && strpos($key, 'v10_geetest_challenge_') === 0) {
                throw new \RuntimeException('synthetic cache failure');
            }
            if (self::$failSet || (self::$failChallengeSet && strpos($key, 'v10_geetest_challenge_') === 0)) {
                return false;
            }
            self::$items[$key] = $value;
            return true;
        }

        public static function get($key, $default = null)
        {
            return array_key_exists($key, self::$items) ? self::$items[$key] : $default;
        }

        public static function delete($key)
        {
            if (self::$failDelete) {
                return false;
            }
            unset(self::$items[$key]);
            return true;
        }

        public static function store()
        {
            return self::$unsupportedStore ? new \stdClass() : new \think\cache\driver\File();
        }
    }
}

namespace {
    function app()
    {
        static $runtime;
        if ($runtime === null) {
            $runtime = getenv('GT4_TEST_RUNTIME');
            if (!$runtime) {
                $runtime = sys_get_temp_dir() . '/gt4-render-' . bin2hex(random_bytes(8));
                if (!mkdir($runtime, 0700, true)) throw new \RuntimeException('Cannot create test runtime');
            }
        }
        return new class($runtime) {
            private $runtime;
            public function __construct($runtime) { $this->runtime = $runtime; }
            public function getRuntimePath() { return $this->runtime . '/'; }
        };
    }
    require_once __DIR__ . '/../geetest_captcha/service/GeetestValidator.php';
    require_once __DIR__ . '/../geetest_captcha/logic/GeetestCaptchaLogic.php';

    use captcha\geetest_captcha\logic\GeetestCaptchaLogic;
    use captcha\geetest_captcha\service\GeetestValidator;
    use think\facade\Cache;

    class StubGeetestValidator extends GeetestValidator
    {
        public $verifyCalls = 0;
        public $verifySuccess = true;

        public function verify(array $payload, $captchaId, $captchaKey, $timeoutSeconds)
        {
            $this->verifyCalls++;
            return $this->verifySuccess
                ? ['success' => true, 'code' => 'success']
                : ['success' => false, 'code' => 'provider_rejected'];
        }
    }

    function renderAssert($condition, $message)
    {
        if (!$condition) {
            fwrite(STDERR, "FAIL: {$message}\n");
            exit(1);
        }
    }

    function extractToken($html)
    {
        preg_match('/var token = "([a-f0-9]{64})";/', $html, $match);
        return (string) ($match[1] ?? '');
    }

    function validPayload($suffix = '')
    {
        return json_encode([
            'provider'       => 'geetest4',
            'lot_number'     => str_repeat('a', 31) . ($suffix !== '' ? substr($suffix, 0, 1) : 'a'),
            'captcha_output' => str_repeat('x', 64),
            'pass_token'     => str_repeat('b', 32),
            'gen_time'       => '1786250000',
        ]);
    }

    $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
    $_SERVER['HTTP_USER_AGENT'] = 'V10 validation';
    $_SERVER['REQUEST_URI'] = '/login';

    $exampleId = 'examplecaptchaidexamplecaptchaid';
    $exampleKey = 'examplekeyexamplekeyexamplekeyex';
    $baseConfig = [
        'captcha_id'       => $exampleId,
        'captcha_key'      => $exampleKey,
        'verification_mode'=> 'smart',
        'token_ttl'        => '120',
    ];
    $validator = new StubGeetestValidator();
    $logic = new GeetestCaptchaLogic($baseConfig + [
        'language'          => 'eng',
        'client_timeout'    => 30000,
        'server_timeout'    => 10,
        'issue_rate_limit'  => 1,
    ], $validator);
    $frontHtml = $logic->describe(false);
    renderAssert(strpos($frontHtml, 'var language = "zho";') !== false, '语言必须使用固定简体中文默认值');
    renderAssert(strpos($frontHtml, 'var timeout = 10000;') !== false, '前端超时必须使用固定 10 秒默认值');
    renderAssert(strpos($frontHtml, 'var captchaId = "' . $exampleId . '";') !== false, 'GT4 ID 必须注入浏览器');
    renderAssert(strpos($frontHtml, $exampleKey) === false, 'Captcha Key 不得进入浏览器');
    renderAssert(strpos($frontHtml, "product: isAdmin ? 'float' : 'bind'") !== false, '前台和后台必须使用正确的 GT4 展示产品');
    renderAssert(strpos($frontHtml, 'var riskType = "";') !== false, '智能模式不得发送 riskType');
    renderAssert(strpos($frontHtml, 'gt4.449261e1.js') !== false, '页面必须加载 GT4 SDK');
    renderAssert(strpos($frontHtml, 'initGeetest4') !== false, '页面必须调用 GT4 API');
    renderAssert(strpos($frontHtml, 'gt.0.5.0.js') === false, '页面不得加载 GT3 SDK');
    renderAssert(strpos($frontHtml, '.v10-geetest-front { display: none; }') !== false, '前台加载宿主必须不可见，避免重复空白弹窗');
    renderAssert(strpos($frontHtml, '.v10-geetest-front.v10-geetest-fallback') !== false, '初始化失败必须保留可重试错误层');

    $ipMethod = new \ReflectionMethod(GeetestCaptchaLogic::class, 'clientIp');
    if (PHP_VERSION_ID < 80100) {
        $ipMethod->setAccessible(true);
    }
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.10, 203.0.113.20';
    renderAssert($ipMethod->invoke($logic) === '127.0.0.1', '未配置私网来源不得信任伪造转发头');
    $proxyLogic = new GeetestCaptchaLogic($baseConfig + ['trusted_proxies' => '127.0.0.1, 203.0.113.10/24, 2001:db8::/32']);
    renderAssert($ipMethod->invoke($proxyLogic) === '198.51.100.10', '已配置的多级可信代理必须解析到首个非可信来源');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.10, fd00::4';
    renderAssert($ipMethod->invoke($proxyLogic) === 'fd00::4', '不得跳过最近非可信私网节点而信任伪造左侧地址');
    $_SERVER['REMOTE_ADDR'] = '203.0.113.20';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.10';
    renderAssert($ipMethod->invoke($proxyLogic) === '198.51.100.10', '显式配置的公网代理必须生效');
    $_SERVER['REMOTE_ADDR'] = '2001:db8::1';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '2001:4860::1';
    renderAssert($ipMethod->invoke($proxyLogic) === '2001:4860::1', 'IPv6可信CIDR必须生效');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = 'bad, 2001:db8::2';
    renderAssert($ipMethod->invoke($proxyLogic) === '2001:db8::1', '畸形代理链必须回退直连来源');
    $_SERVER['REMOTE_ADDR'] = '';
    renderAssert($ipMethod->invoke($proxyLogic) === '0.0.0.0', '无直连来源不得使用转发头');
    unset($_SERVER['HTTP_X_FORWARDED_FOR']);
    $_SERVER['REMOTE_ADDR'] = '203.0.113.10';

    $token = extractToken($frontHtml);
    renderAssert($token !== '', '渲染结果必须包含本地一次性 Token');
    $payload = validPayload();
    $base = $logic->verify(['token' => $token, 'captcha' => $payload, 'base' => true]);
    renderAssert(($base['status'] ?? 0) === 200, 'V10 基础预检必须进入 GT4 服务端二次校验');
    renderAssert($validator->verifyCalls === 1, '基础预检必须调用极验 validate 一次');
    $final = $logic->verify(['token' => $token, 'captcha' => $payload]);
    renderAssert(($final['status'] ?? 0) === 200, '相同负载的最终校验必须成功');
    renderAssert($validator->verifyCalls === 1, '最终校验必须复用已验证摘要，禁止重复消费上游凭据');
    $replay = $logic->verify(['token' => $token, 'captcha' => $payload]);
    renderAssert(($replay['status'] ?? 0) === 400, '最终校验后 Token 重放必须拒绝');

    $changedHtml = $logic->describe(false);
    $changedToken = extractToken($changedHtml);
    renderAssert($changedToken !== '', '变更负载测试必须取得 Token');
    $changedBase = $logic->verify(['token' => $changedToken, 'captcha' => validPayload('c'), 'base' => true]);
    renderAssert(($changedBase['status'] ?? 0) === 200, '变更负载测试的基础预检应成功');
    $changedFinal = $logic->verify(['token' => $changedToken, 'captcha' => validPayload('d')]);
    renderAssert(($changedFinal['status'] ?? 0) === 400, '基础预检后替换 GT4 负载必须拒绝');

    $expiredHtml = $logic->describe(false);
    $expiredToken = extractToken($expiredHtml);
    $cacheKey = 'v10_geetest_challenge_' . hash('sha256', $expiredToken);
    $expiredState = Cache::get($cacheKey);
    $expiredState['issued_at'] = time() - 121;
    Cache::set($cacheKey, $expiredState, 120);
    $expired = $logic->verify(['token' => $expiredToken, 'captcha' => $payload]);
    renderAssert(($expired['status'] ?? 0) === 400, '配置为 2 分钟时过期 Token 必须拒绝');

    $slideLogic = new GeetestCaptchaLogic(
        array_merge($baseConfig, ['verification_mode' => 'slide']),
        new StubGeetestValidator()
    );
    $slideHtml = $slideLogic->describe(false);
    preg_match('/var riskType = "([^"]+)";/', $slideHtml, $riskMatch);
    $renderedRiskType = (string) ($riskMatch[1] ?? '');
    $riskParts = explode('|', $renderedRiskType);
    renderAssert(count($riskParts) === 4 && $riskParts[0] === 'slide', '滑动拼图必须生成签名 riskType');
    $riskMessage = implode('|', array_slice($riskParts, 0, 3));
    renderAssert(
        hash_equals(hash_hmac('sha256', $riskMessage, $baseConfig['captcha_key']), $riskParts[3]),
        '浏览器 riskType 签名必须可用服务端 Key 独立复算'
    );
    renderAssert(strpos($slideHtml, $baseConfig['captcha_key']) === false, '签名形态不得泄漏 Captcha Key');

    $failedValidator = new StubGeetestValidator();
    $failedValidator->verifySuccess = false;
    $failedLogic = new GeetestCaptchaLogic($baseConfig, $failedValidator);
    $failedHtml = $failedLogic->describe(false);
    $failed = $failedLogic->verify([
        'token' => extractToken($failedHtml),
        'captcha' => $payload,
    ]);
    renderAssert(($failed['status'] ?? 0) === 400, '极验拒绝时必须失败关闭');

    $deleteToken = extractToken($logic->describe(false));
    Cache::$failDelete = true;
    $notConsumed = $logic->verify(['token' => $deleteToken, 'captcha' => $payload]);
    renderAssert(($notConsumed['code'] ?? '') === 'challenge_consume_failed', '缓存删除失败必须拒绝消费成功');
    Cache::$failDelete = false;
    renderAssert($logic->verify(['token' => $deleteToken, 'captcha' => $payload])['status'] === 200, '删除能力恢复后合法验证可重试');

    $writeToken = extractToken($logic->describe(false));
    Cache::$failChallengeSet = true;
    $notSaved = $logic->verify(['token' => $writeToken, 'captcha' => $payload, 'base' => true]);
    renderAssert(($notSaved['code'] ?? '') === 'challenge_write_failed', '预检缓存写失败不得报告成功');
    Cache::$failChallengeSet = false;

    $storeToken = extractToken($logic->describe(false));
    Cache::$unsupportedStore = true;
    $unsupported = $logic->verify(['token' => $storeToken, 'captcha' => $payload]);
    renderAssert(($unsupported['code'] ?? '') === 'rate_limited', '未经支持的共享缓存驱动必须失败关闭');
    Cache::$unsupportedStore = false;
    renderAssert($logic->verify(['token' => $storeToken, 'captcha' => $payload])['status'] === 200, '受支持存储恢复后合法验证可用');

    $rateFailureToken = extractToken($logic->describe(false));
    Cache::$failSet = true;
    renderAssert($logic->verify(['token' => $rateFailureToken, 'captcha' => $payload])['status'] === 400, '限流写失败必须拒绝校验');
    renderAssert(extractToken($logic->describe(false)) === '', '限流写失败不得签发Token');
    Cache::$failSet = false;

    // Render actual failure branches with synthetic values, without vendor calls.
    $_SERVER['REMOTE_ADDR'] = '203.0.113.20';
    $unconfigured = new GeetestCaptchaLogic([], new StubGeetestValidator());
    $unavailableFront = $unconfigured->describe(false);
    $unavailableAdmin = $unconfigured->describe(true);
    renderAssert(strpos($unavailableFront, '请联系支持') !== false, '不可用时前台必须提供求助方式');
    renderAssert(strpos($unavailableFront, '参数尚未配置') === false, '配置诊断不得作为前台提示');
    renderAssert(strpos($unavailableAdmin, '请检查验证码管理配置') !== false, '后台保留准确配置诊断');
    renderAssert(extractToken($unavailableFront) === '', '不可用时不得签发挑战令牌');
    renderAssert($unconfigured->verify(['token' => str_repeat('a', 64), 'captcha' => $payload])['status'] === 400, '友好提示不能把不可用改为验证成功');

    $renderMethod = new \ReflectionMethod(GeetestCaptchaLogic::class, 'renderCaptcha');
    if (PHP_VERSION_ID < 80100) {
        $renderMethod->setAccessible(true);
    }
    $signingFront = $renderMethod->invoke($slideLogic, false, 'short');
    $signingAdmin = $renderMethod->invoke($slideLogic, true, 'short');
    renderAssert(strpos($signingFront, '刷新页面后重试') !== false && strpos($signingFront, '签名失败') === false, '前台签名失败提供恢复方式');
    renderAssert(strpos($signingAdmin, '验证形式签名失败') !== false, '后台保留签名诊断');
    renderAssert(extractToken($signingFront) === '', '签名失败不得输出可继续的挑战');

    Cache::$throwChallengeSet = true;
    $cacheFailure = $logic->describe(false);
    renderAssert(extractToken($cacheFailure) === '' && strpos($cacheFailure, '稍后') !== false, '缓存异常应返回可重试提示且不签发挑战');
    Cache::$throwChallengeSet = false;
    $audienceFront = $logic->describe(false);
    $audienceAdmin = $logic->describe(true);
    foreach (['极验参数无效', '不支持绑定式验证', '系统验证回调不存在'] as $diagnostic) {
        renderAssert(strpos($audienceFront, $diagnostic) === false, '普通用户渲染结果不得带内部诊断：' . $diagnostic);
        renderAssert(strpos($audienceAdmin, $diagnostic) !== false, '管理端保留对应诊断：' . $diagnostic);
    }
    renderAssert(strpos($audienceFront, '__SERVICE_FAILURE_JSON__') === false && strpos($audienceFront, '__CALLBACK_FAILURE_JSON__') === false, '消息必须通过原JSON编码完成替换');
    renderAssert(strpos($audienceFront, 'retry.onclick = startCaptcha') !== false, '失败后保留原重试入口');

    // Native front/admin tokens must remain separate, with a valid admin control.
    define('DIR_ADMIN', 'synthetic_admin');
    $_SERVER['REMOTE_ADDR'] = '198.51.100.10';
    $_SERVER['REQUEST_URI'] = '/synthetic_admin/v1/captcha';
    $adminLogic = new GeetestCaptchaLogic($baseConfig, new StubGeetestValidator());
    $adminToken = extractToken($adminLogic->describe(true));
    $_SERVER['REQUEST_URI'] = '/console/v1/login';
    renderAssert($adminLogic->verify(['token'=>$adminToken,'captcha'=>$payload])['status'] === 400, '后台Token不可用于前台');
    $_SERVER['REQUEST_URI'] = '/synthetic_admin/v1/captcha';
    $adminToken = extractToken($adminLogic->describe(true));
    renderAssert($adminLogic->verify(['token'=>$adminToken,'captcha'=>$payload])['status'] === 200, '同环境后台合法Token应通过');
    fwrite(STDOUT, "PASS: geetest_captcha render contract\n");
}
