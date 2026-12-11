<?php

namespace captcha\geetest_captcha;

use app\common\lib\Plugin;
use captcha\geetest_captcha\logic\GeetestCaptchaLogic;
use think\facade\Db;

/**
 * GeeTest CAPTCHA v4 integration for ZJMF-CBAP V10.
 */
class GeetestCaptcha extends Plugin
{
    public $info = [
        'name'        => 'GeetestCaptcha',
        'title'       => '极验行为验证第四代',
        'description' => '极验行为验证第四代，支持 V10 统一验证码场景、服务端二次校验、一次性 Token 与限流防爆破',
        'author'      => 'Open Source Community',
        'version'     => '1.3.3',
    ];

    public function install()
    {
        return true;
    }

    public function upgrade()
    {
        try {
            if (!class_exists(Db::class)) {
                return true;
            }
            $row = Db::name('plugin')
                ->where('module', 'captcha')
                ->where('name', 'GeetestCaptcha')
                ->field('id,config')
                ->find();
            if (!$row) {
                return true;
            }
            $config = json_decode((string) ($row['config'] ?? ''), true);
            if (!is_array($config)) {
                $config = [];
            }
            foreach ([
                'language',
                'client_timeout',
                'server_timeout',
                'issue_rate_limit',
                'verify_rate_limit',
                'security_policy',
            ] as $obsolete) {
                unset($config[$obsolete]);
            }
            $modes = ['smart', 'ai', 'slide', 'match', 'winlinze', 'nine', 'word', 'phrase', 'icon'];
            if (!in_array((string) ($config['verification_mode'] ?? ''), $modes, true)) {
                $config['verification_mode'] = 'smart';
            }
            $tokenTtls = ['120', '300', '600'];
            if (!in_array((string) ($config['token_ttl'] ?? ''), $tokenTtls, true)) {
                $config['token_ttl'] = '600';
            } else {
                $config['token_ttl'] = (string) $config['token_ttl'];
            }
            $normalizedConfig = json_encode(
                $config,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            if (!is_string($normalizedConfig)) {
                return false;
            }
            if ($normalizedConfig === (string) ($row['config'] ?? '')) {
                return true;
            }
            Db::name('plugin')->where('id', (int) $row['id'])->update([
                'config'      => $normalizedConfig,
                'update_time' => time(),
            ]);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function uninstall()
    {
        try {
            // Match Core's captcha selector and class resolver. A missing selector
            // uses the same native TpCaptcha default as get_captcha/check_captcha.
            $selected = configuration('captcha_plugin') ?? 'TpCaptcha';
            if (!is_string($selected) || trim($selected) === '') {
                throw new \UnexpectedValueException('Invalid native captcha selection');
            }
            $selectedClass = get_plugin_class($selected, 'captcha');
            if (!is_string($selectedClass) || trim($selectedClass) === '') {
                throw new \UnexpectedValueException('Invalid native captcha class');
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException('无法核对当前验证码选择，尚未卸载；请先在原生安全设置中切换到已启用的 TpCaptcha', 0, $e);
        }
        // Core/PHP class identity is case-insensitive. Also refuse case variants
        // of the registered name rather than leave an invalid selected identity.
        if (strcasecmp($selected, $this->info['name']) === 0
            || strcasecmp(ltrim($selectedClass, '\\'), self::class) === 0) {
            throw new \RuntimeException('当前系统验证码仍选择 GeetestCaptcha；请先在原生安全设置中切换到已启用的 TpCaptcha，重新获取并确认验证码可用后再卸载');
        }
        try {
            // get_plugin_class only constructs a name. Native TpCaptcha refresh
            // also requires the selector's exact spelling, so accept only the
            // canonical built-in replacement, not arbitrary non-empty names.
            if ($selected !== 'TpCaptcha' || $selectedClass !== 'captcha\\tp_captcha\\TpCaptcha'
                || !class_exists($selectedClass)) {
                throw new \UnexpectedValueException('Native replacement is unavailable');
            }
            $replacement = new \ReflectionClass($selectedClass);
            if (!$replacement->isSubclassOf(Plugin::class) || !$replacement->isInstantiable()) {
                throw new \UnexpectedValueException('Invalid native replacement class');
            }
            foreach (['TpCaptchaDescribe', 'TpCaptchaDescribeAdmin', 'TpCaptchaVerify'] as $method) {
                if (!$replacement->hasMethod($method)) {
                    throw new \UnexpectedValueException('Missing native replacement method');
                }
                $call = $replacement->getMethod($method);
                if (!$call->isPublic() || $call->isStatic()) {
                    throw new \UnexpectedValueException('Invalid native replacement method');
                }
            }
            // PluginModel already encloses uninstall() in its native transaction.
            // Keep the replacement registration stable through that commit.
            $rows = Db::name('plugin')->where('module', 'captcha')->where('name', 'TpCaptcha')
                ->field('id,module,name,status')->lock(true)->limit(2)->select()->toArray();
            if (count($rows) !== 1 || ($rows[0]['module'] ?? null) !== 'captcha'
                || ($rows[0]['name'] ?? null) !== 'TpCaptcha' || (string) ($rows[0]['status'] ?? '') !== '1'
                || filter_var($rows[0]['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw new \UnexpectedValueException('Native replacement is not uniquely enabled');
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException('尚未确认可用的原生验证码，未执行卸载；请先通过原生安全设置切换到已安装启用的 TpCaptcha，重新获取并确认验证码可用后再卸载', 0, $e);
        }
        return true;
    }

    public function GeetestCaptchaDescribe()
    {
        return $this->logic()->describe(false);
    }

    public function GeetestCaptchaDescribeAdmin()
    {
        return $this->logic()->describe(true);
    }

    public function GeetestCaptchaVerify($param)
    {
        return $this->logic()->verify(is_array($param) ? $param : []);
    }

    private function logic()
    {
        return new GeetestCaptchaLogic($this->getConfig());
    }
}
