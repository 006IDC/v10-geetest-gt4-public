<?php

namespace captcha\geetest_captcha\logic;

use captcha\geetest_captcha\service\GeetestValidator;
use think\facade\Cache;

class GeetestCaptchaLogic
{
    public const SDK_FILE = 'assets/gt4.449261e1.js';
    public const SDK_INTEGRITY = 'sha384-y8eoySWiKpS5tGPFaZr0uRUig3Qp3WwCIyfiEQnn5FC4ZprGhjVVifZ0JNZxedUy';

    private $config;

    private $validator;

    private $defaults = [
        'captcha_id'        => '',
        'captcha_key'       => '',
        'verification_mode' => 'smart',
        'language'          => 'zho',
        'client_timeout'    => 10000,
        'server_timeout'    => 5,
        'token_ttl'         => 600,
        'trusted_proxies'   => '',
        'issue_rate_limit'  => 20,
        'verify_rate_limit' => 30,
    ];

    public function __construct(array $config = [], ?GeetestValidator $validator = null)
    {
        $this->config = $this->defaults;
        foreach (['captcha_id', 'captcha_key', 'verification_mode', 'token_ttl', 'trusted_proxies'] as $name) {
            if (array_key_exists($name, $config)) {
                $this->config[$name] = $config[$name];
            }
        }
        $this->validator = $validator ?: new GeetestValidator();
    }

    public function describe($isAdmin = false)
    {
        $scope = $isAdmin ? 'admin' : 'front';
        if (!$this->isConfigured()) {
            return $this->renderUnavailable($isAdmin, $isAdmin
                ? '极验参数尚未配置，请检查验证码管理配置'
                : '安全验证暂时不可用，请稍后重试；仍失败请联系支持');
        }

        if ($this->rateLimitExceeded('issue', $scope, $this->intConfig('issue_rate_limit', 5, 120))) {
            return $this->renderUnavailable($isAdmin, '验证请求过于频繁，请稍后再试');
        }

        try {
            $token = bin2hex(random_bytes(32));
        } catch (\Throwable $e) {
            $this->safeLog('token_generation_failed', []);
            return $this->renderUnavailable($isAdmin, '验证服务暂时不可用，请稍后再试');
        }

        $ttl = $this->intConfig('token_ttl', 120, 600);
        $state = [
            'scope'            => $scope,
            'client_hash'      => $this->clientHash(),
            'issued_at'        => time(),
            'validated_digest' => '',
        ];
        try {
            $issued = Cache::set($this->challengeKey($token), $state, $ttl);
        } catch (\Throwable $e) {
            $issued = false;
        }
        if (!$issued) {
            return $this->renderUnavailable($isAdmin, '验证服务暂时不可用，请稍后再试');
        }

        return $this->renderCaptcha($isAdmin, $token);
    }

    public function verify(array $param)
    {
        if (!$this->isConfigured()) {
            return $this->failure('not_configured');
        }

        $scope = $this->requestScope();
        if ($this->rateLimitExceeded('verify', $scope, $this->intConfig('verify_rate_limit', 5, 180))) {
            return $this->failure('rate_limited');
        }

        $token = isset($param['token']) && is_string($param['token']) ? $param['token'] : '';
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return $this->failure('invalid_token');
        }

        $payload = GeetestValidator::decodePayload($param['captcha'] ?? null);
        if ($payload === null) {
            return $this->failure('invalid_payload');
        }
        $digest = GeetestValidator::payloadDigest($payload);
        $baseCheck = !empty($param['base']);
        $cacheKey = $this->challengeKey($token);

        $lock = $this->stateLock($token);
        if (!is_resource($lock)) {
            return $this->failure('challenge_lock_unavailable');
        }
        try {
            $state = Cache::get($cacheKey);
            if (!$baseCheck && is_array($state) && Cache::delete($cacheKey) !== true) {
                return $this->failure('challenge_consume_failed');
            }

            if (!is_array($state)
                || ($state['scope'] ?? '') !== $scope
                || ($state['client_hash'] ?? '') !== $this->clientHash()
            ) {
                return $this->failure('challenge_mismatch');
            }

            $issuedAt = (int) ($state['issued_at'] ?? 0);
            $ttl = $this->intConfig('token_ttl', 120, 600);
            if ($issuedAt < 1 || time() - $issuedAt > $ttl || $issuedAt - time() > 30) {
                if ($baseCheck) {
                    Cache::delete($cacheKey);
                }
                return $this->failure('challenge_expired');
            }

            $validatedDigest = (string) ($state['validated_digest'] ?? '');
            if ($validatedDigest !== '') {
                if (!hash_equals($validatedDigest, $digest)) {
                    if ($baseCheck) {
                        Cache::delete($cacheKey);
                    }
                    return $this->failure('payload_changed');
                }

                if ($baseCheck) {
                    if (!Cache::set($cacheKey, $state, max(1, $ttl - (time() - $issuedAt)))) {
                        return $this->failure('challenge_write_failed');
                    }
                }
                return ['status' => 200, 'msg' => '验证成功'];
            }

            $result = $this->validator->verify(
                $payload,
                $this->captchaId(),
                $this->captchaKey(),
                $this->intConfig('server_timeout', 2, 10)
            );
            if (empty($result['success'])) {
                $this->safeLog('provider_verify_failed', [
                    'code'      => (string) ($result['code'] ?? 'unknown'),
                    'http_code' => (int) ($result['http_code'] ?? 0),
                    'curl_code' => (int) ($result['curl_code'] ?? 0),
                    'lot_hash'  => substr(hash('sha256', $payload['lot_number']), 0, 16),
                ]);
                return $this->failure('provider_failed');
            }

            if ($baseCheck) {
                $state['validated_digest'] = $digest;
                $remainingTtl = max(1, $ttl - (time() - $issuedAt));
                if (!Cache::set($cacheKey, $state, $remainingTtl)) {
                    return $this->failure('challenge_write_failed');
                }
            }

            return ['status' => 200, 'msg' => '验证成功'];
        } catch (\Throwable $e) {
            return $this->failure('challenge_cache_failed');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function stateLock($key, $waitMilliseconds = 0)
    {
        // File cache is local to one Web host. A local flock MUST NOT protect
        // Redis/shared multi-host state. Unsupported stores fail closed.
        try {
            if (get_class(Cache::store()) !== 'think\\cache\\driver\\File') {
                return false;
            }
            // Fixed stripes bound disk use. Never unlink a lock file: waiters
            // must keep referring to the same inode, including after expiry.
            // Keep locks outside runtime/cache so Cache::clear() cannot replace
            // their inodes. All workers must share this local runtime directory.
            if (!function_exists('app')) {
                return false;
            }
            $runtime = app()->getRuntimePath();
            if (!is_string($runtime) || $runtime === '') {
                return false;
            }
            $directory = rtrim($runtime, '/\\') . DIRECTORY_SEPARATOR . 'geetest_captcha_locks';
            if (is_link($directory)
                || (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))
            ) {
                return false;
            }
            $path = $directory . '/' . substr(hash('sha256', $key), 0, 3) . '.lock';
            if (is_link($path)) {
                return false;
            }
            $lock = @fopen($path, 'c');
            if (!is_resource($lock)) {
                return false;
            }
            $deadline = microtime(true) + max(0, (int) $waitMilliseconds) / 1000;
            do {
                if (flock($lock, LOCK_EX | LOCK_NB)) {
                    return $lock;
                }
                if (microtime(true) >= $deadline) {
                    break;
                }
                usleep(1000);
            } while (true);
            fclose($lock);
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function renderCaptcha($isAdmin, $token)
    {
        $suffix = substr($token, 0, 12);
        $rootId = 'v10-geetest-' . $suffix;
        $mountId = 'v10-geetest-mount-' . $suffix;
        $statusId = 'v10-geetest-status-' . $suffix;
        $retryId = 'v10-geetest-retry-' . $suffix;
        $cancelId = 'v10-geetest-cancel-' . $suffix;
        $language = 'zho';
        $timeout = $this->intConfig('client_timeout', 3000, 30000);
        $mode = $this->verificationMode();
        $riskType = '';
        if ($mode !== 'smart') {
            $riskType = GeetestValidator::buildRiskType(
                $mode,
                number_format(microtime(true), 6, '.', ''),
                substr($token, 0, 32),
                $this->captchaKey()
            );
            if ($riskType === '') {
                return $this->renderUnavailable($isAdmin, $isAdmin
                    ? '验证形式签名失败，请检查验证码服务配置'
                    : '无法开始安全验证，请刷新页面后重试；仍失败请联系支持');
            }
        }

        $className = $isAdmin ? 'v10-geetest-admin' : 'v10-geetest-front';
        $title = $isAdmin ? '完成人机验证' : '安全验证';

        $html = <<<'HTML'
<style>
  #__ROOT_ID__ { box-sizing: border-box; font-family: -apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif; }
  #__ROOT_ID__ *, #__ROOT_ID__ *::before, #__ROOT_ID__ *::after { box-sizing: border-box; }
  #__ROOT_ID__.v10-geetest-front { display: none; }
  #__ROOT_ID__.v10-geetest-front.v10-geetest-fallback { position: fixed; inset: 0; z-index: 3000; display: flex; align-items: center; justify-content: center; padding: 20px; background: rgba(15,23,42,.48); }
  #__ROOT_ID__ .v10-geetest-card { width: min(420px, 100%); padding: 24px; border-radius: 12px; background: #fff; box-shadow: 0 20px 60px rgba(15,23,42,.24); }
  #__ROOT_ID__.v10-geetest-front .v10-geetest-card { display: none; }
  #__ROOT_ID__.v10-geetest-front.v10-geetest-fallback .v10-geetest-card { display: block; }
  #__ROOT_ID__.v10-geetest-admin .v10-geetest-card { width: 100%; padding: 0; border-radius: 0; background: transparent; box-shadow: none; }
  #__ROOT_ID__ .v10-geetest-title { margin: 0 0 14px; color: #1f2937; font-size: 18px; font-weight: 600; line-height: 1.4; }
  #__ROOT_ID__.v10-geetest-admin .v10-geetest-title { display: none; }
  #__ROOT_ID__ .v10-geetest-mount { min-height: 44px; }
  #__ROOT_ID__ .v10-geetest-status { min-height: 22px; margin-top: 10px; color: #64748b; font-size: 13px; line-height: 22px; }
  #__ROOT_ID__ .v10-geetest-status[data-state="error"] { color: #dc2626; }
  #__ROOT_ID__ .v10-geetest-status[data-state="success"] { color: #059669; }
  #__ROOT_ID__ .v10-geetest-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 14px; }
  #__ROOT_ID__.v10-geetest-admin .v10-geetest-actions { justify-content: flex-start; margin-top: 8px; }
  #__ROOT_ID__.v10-geetest-admin .v10-geetest-cancel { display: none; }
  #__ROOT_ID__ .v10-geetest-button { min-width: 84px; height: 36px; padding: 0 16px; border: 1px solid #d1d5db; border-radius: 6px; color: #374151; background: #fff; cursor: pointer; }
  #__ROOT_ID__ .v10-geetest-button:hover { border-color: #2563eb; color: #2563eb; }
  #__ROOT_ID__ .v10-geetest-button:disabled { cursor: not-allowed; opacity: .55; }
  #__ROOT_ID__ .v10-geetest-retry { color: #fff; border-color: #2563eb; background: #2563eb; }
  #__ROOT_ID__ .v10-geetest-retry:hover { color: #fff; background: #1d4ed8; }
  @media (max-width: 750px) {
    #__ROOT_ID__ .v10-geetest-card { padding: 20px; }
    #__ROOT_ID__ .v10-geetest-actions { flex-direction: column; }
    #__ROOT_ID__ .v10-geetest-button { width: 100%; height: 44px; }
  }
</style>
<div id="__ROOT_ID__" class="__ROOT_CLASS__">
  <div class="v10-geetest-card" role="dialog" aria-modal="__ARIA_MODAL__" aria-labelledby="__ROOT_ID__-title">
    <div id="__ROOT_ID__-title" class="v10-geetest-title">__TITLE__</div>
    <div id="__MOUNT_ID__" class="v10-geetest-mount"></div>
    <div id="__STATUS_ID__" class="v10-geetest-status" data-state="loading" aria-live="polite">正在加载人机验证…</div>
    <div class="v10-geetest-actions">
      <button id="__RETRY_ID__" class="v10-geetest-button v10-geetest-retry" type="button" hidden>重试</button>
      <button id="__CANCEL_ID__" class="v10-geetest-button v10-geetest-cancel" type="button">取消</button>
    </div>
  </div>
</div>
<script>
(function () {
  'use strict';
  var root = document.getElementById(__ROOT_JSON__);
  if (!root) return;
  var mount = document.getElementById(__MOUNT_JSON__);
  var status = document.getElementById(__STATUS_JSON__);
  var retry = document.getElementById(__RETRY_JSON__);
  var cancel = document.getElementById(__CANCEL_JSON__);
  var token = __TOKEN_JSON__;
  var captchaId = __CAPTCHA_ID_JSON__;
  var language = __LANGUAGE_JSON__;
  var riskType = __RISK_TYPE_JSON__;
  var sdkPath = __SDK_PATH_JSON__;
  var sdkIntegrity = __SDK_INTEGRITY_JSON__;
  var timeout = __TIMEOUT__;
  var isAdmin = __IS_ADMIN__;
  var instance = null;
  var attempt = 0;
  var finished = false;
  var attemptFailed = false;
  var destroying = false;
  var initializationTimer = null;

  function setStatus(message, state) {
    if (!status) return;
    status.textContent = message;
    status.setAttribute('data-state', state || 'loading');
  }

  function notifyFailure(message, expected) {
    if (expected !== attempt || finished || attemptFailed) return;
    attemptFailed = true;
    clearInitializationWatchdog();
    destroyInstance();
    setStatus(message || '验证加载失败，请重试', 'error');
    if (!isAdmin && root) root.classList.add('v10-geetest-fallback');
    if (retry) { retry.hidden = false; retry.disabled = false; }
  }

  function destroyInstance() {
    if (instance && typeof instance.destroy === 'function') {
      destroying = true;
      try { instance.destroy(); } catch (ignore) {}
      destroying = false;
    }
    instance = null;
  }

  function clearInitializationWatchdog() {
    if (initializationTimer !== null) {
      window.clearTimeout(initializationTimer);
      initializationTimer = null;
    }
  }

  function armInitializationWatchdog(expected) {
    // A window-level SDK error cannot be attributed to this attempt.
    // Loader errors and instance callbacks report directly. Time out otherwise.
    initializationTimer = window.setTimeout(function () {
      notifyFailure('人机验证初始化超时，请重试', expected);
    }, timeout);
  }

  function cancelCaptcha() {
    if (finished) return;
    finished = true;
    clearInitializationWatchdog();
    destroyInstance();
    if (typeof window.captchaCheckCancel === 'function') {
      window.captchaCheckCancel();
    } else if (root) {
      root.style.display = 'none';
    }
  }

  function loadSdk() {
    var promiseKey = '__v10Geetest4Loader:' + sdkIntegrity;
    if (window[promiseKey]) return window[promiseKey];
    window[promiseKey] = new Promise(function (resolve, reject) {
      var script = document.createElement('script');
      if (!('integrity' in script)) {
        reject(new Error('sdk_integrity_unsupported'));
        return;
      }
      var previousInitializer = window.initGeetest4;
      var settled = false;
      var timer = window.setTimeout(function () {
        if (settled) return;
        settled = true;
        script.remove();
        reject(new Error('sdk_timeout'));
      }, timeout);
      script.integrity = sdkIntegrity;
      script.crossOrigin = 'anonymous';
      script.src = sdkPath;
      script.async = true;
      script.setAttribute('data-v10-geetest4-sdk', '1');
      script.onload = function () {
        if (settled) return;
        settled = true;
        window.clearTimeout(timer);
        if (typeof window.initGeetest4 === 'function'
            && window.initGeetest4 !== previousInitializer) resolve(window.initGeetest4);
        else reject(new Error('sdk_invalid'));
      };
      script.onerror = function () {
        if (settled) return;
        settled = true;
        window.clearTimeout(timer);
        script.remove();
        reject(new Error('sdk_load_failed'));
      };
      document.head.appendChild(script);
    }).catch(function (error) {
      window[promiseKey] = null;
      throw error;
    });
    return window[promiseKey];
  }

  function startCaptcha() {
    // One generation per attempt: a late callback from an older SDK load may
    // only destroy its own captcha and must never touch the current attempt.
    var current = ++attempt;
    clearInitializationWatchdog();
    finished = false;
    attemptFailed = false;
    destroyInstance();
    if (!isAdmin && root) root.classList.remove('v10-geetest-fallback');
    if (mount) mount.innerHTML = '';
    if (retry) { retry.hidden = true; retry.disabled = true; }
    setStatus('正在加载人机验证…', 'loading');
    armInitializationWatchdog(current);
    loadSdk().then(function (initialize) {
      if (current !== attempt || finished || attemptFailed) return;
      var options = {
        captchaId: captchaId,
        product: isAdmin ? 'float' : 'bind',
        language: language,
        protocol: 'https://',
        timeout: timeout
      };
      if (riskType) options.riskType = riskType;
      initialize(options, function (captcha) {
        if (current !== attempt || finished || attemptFailed) {
          // A stale generation owns only its own instance.
          if (captcha && typeof captcha.destroy === 'function') {
            try { captcha.destroy(); } catch (ignore) {}
          }
          return;
        }
        if (!captcha
            || typeof captcha.onReady !== 'function'
            || typeof captcha.onSuccess !== 'function'
            || typeof captcha.onError !== 'function') {
          notifyFailure('人机验证初始化失败，请重试', current);
          return;
        }
        instance = captcha;
        if (isAdmin && mount && typeof captcha.appendTo === 'function') {
          captcha.appendTo(mount);
        }
        captcha.onReady(function () {
          if (current !== attempt || finished || attemptFailed) return;
          clearInitializationWatchdog();
          setStatus(isAdmin ? '请点击上方验证按钮' : '请完成人机验证', 'ready');
          if (!isAdmin) {
            if (typeof captcha.showCaptcha === 'function') captcha.showCaptcha();
            else notifyFailure(__SDK_FAILURE_JSON__, current);
          }
        });
        captcha.onSuccess(function () {
          if (current !== attempt || finished || attemptFailed) return;
          var result = captcha.getValidate();
          if (!result || !result.lot_number || !result.captcha_output || !result.pass_token || !result.gen_time) {
            notifyFailure('验证结果不完整，请重试', current);
            return;
          }
          var payload = JSON.stringify({
            provider: 'geetest4',
            lot_number: String(result.lot_number),
            captcha_output: String(result.captcha_output),
            pass_token: String(result.pass_token),
            gen_time: String(result.gen_time)
          });
          finished = true;
          clearInitializationWatchdog();
          setStatus('验证已通过', 'success');
          if (retry) retry.hidden = true;
          if (typeof window.captchaCheckSuccsss === 'function') {
            window.captchaCheckSuccsss(true, payload, token, false);
            window.setTimeout(function () {
              if (current === attempt && instance === captcha) destroyInstance();
            }, 0);
          } else {
            finished = false;
            notifyFailure(__CALLBACK_FAILURE_JSON__, current);
          }
        });
        captcha.onError(function () {
          notifyFailure(__SERVICE_FAILURE_JSON__, current);
        });
        if (typeof captcha.onClose === 'function') {
          captcha.onClose(function () {
            if (current === attempt && !destroying && !attemptFailed) cancelCaptcha();
          });
        }
        if (typeof captcha.onFail === 'function') {
          captcha.onFail(function () {
            if (current === attempt && !finished && !attemptFailed) {
              setStatus('未通过验证，请再试一次', 'error');
            }
          });
        }
      });
    }).catch(function () {
      notifyFailure('人机验证服务加载失败，请检查网络后重试', current);
    });
  }

  if (retry) retry.onclick = startCaptcha;
  if (cancel) cancel.onclick = cancelCaptcha;
  startCaptcha();
})();
</script>
HTML;

        return strtr($html, [
            '__ROOT_ID__'         => $rootId,
            '__ROOT_CLASS__'      => $className,
            '__ARIA_MODAL__'      => $isAdmin ? 'false' : 'true',
            '__TITLE__'           => $title,
            '__MOUNT_ID__'        => $mountId,
            '__STATUS_ID__'       => $statusId,
            '__RETRY_ID__'        => $retryId,
            '__CANCEL_ID__'       => $cancelId,
            '__ROOT_JSON__'       => $this->jsonForScript($rootId),
            '__MOUNT_JSON__'      => $this->jsonForScript($mountId),
            '__STATUS_JSON__'     => $this->jsonForScript($statusId),
            '__RETRY_JSON__'      => $this->jsonForScript($retryId),
            '__CANCEL_JSON__'     => $this->jsonForScript($cancelId),
            '__TOKEN_JSON__'      => $this->jsonForScript($token),
            '__CAPTCHA_ID_JSON__' => $this->jsonForScript($this->captchaId()),
            '__LANGUAGE_JSON__'   => $this->jsonForScript($language),
            '__RISK_TYPE_JSON__'  => $this->jsonForScript($riskType),
            '__SDK_PATH_JSON__'   => $this->jsonForScript('/plugins/captcha/geetest_captcha/' . self::SDK_FILE),
            '__SDK_INTEGRITY_JSON__' => $this->jsonForScript(self::SDK_INTEGRITY),
            '__TIMEOUT__'         => (string) $timeout,
            '__IS_ADMIN__'        => $isAdmin ? 'true' : 'false',
            '__SERVICE_FAILURE_JSON__' => $this->jsonForScript($isAdmin
                ? '极验参数无效或验证服务不可用，请检查配置后重试'
                : '安全验证暂时不可用，请刷新页面后重试；仍失败请联系支持'),
            '__SDK_FAILURE_JSON__' => $this->jsonForScript($isAdmin
                ? '当前极验第四代 SDK 不支持绑定式验证'
                : '当前验证方式暂不可用，请稍后重试或联系支持'),
            '__CALLBACK_FAILURE_JSON__' => $this->jsonForScript($isAdmin
                ? '系统验证回调不存在，请检查当前页面的验证码接入'
                : '安全验证未能完成，请刷新页面后重新验证'),
        ]);
    }

    private function renderUnavailable($isAdmin, $message)
    {
        $id = 'v10-geetest-unavailable-' . substr(hash('sha256', $message . microtime(true)), 0, 12);
        $messageHtml = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $wrapperStyle = $isAdmin
            ? 'padding:10px 12px;border:1px solid #fca5a5;border-radius:6px;background:#fef2f2;color:#b91c1c;font-size:13px;line-height:20px;'
            : 'position:fixed;inset:0;z-index:3000;display:flex;align-items:center;justify-content:center;padding:20px;background:rgba(15,23,42,.48);';
        $cardOpen = $isAdmin ? '' : '<div style="width:min(420px,100%);padding:24px;border-radius:12px;background:#fff;color:#b91c1c;box-shadow:0 20px 60px rgba(15,23,42,.24);">';
        $cardClose = $isAdmin ? '' : '</div>';

        return '<div id="' . $id . '" style="' . $wrapperStyle . '">'
            . $cardOpen . $messageHtml
            . '<div style="margin-top:12px;"><button type="button" style="height:36px;padding:0 16px;border:1px solid #d1d5db;border-radius:6px;background:#fff;cursor:pointer;" onclick="if(typeof captchaCheckCancel===\'function\'){captchaCheckCancel();}else{document.getElementById(\'' . $id . '\').style.display=\'none\';}">关闭</button></div>'
            . $cardClose . '</div>';
    }

    private function failure($code)
    {
        return [
            'status' => 400,
            'msg'    => '人机验证失败，请重新完成验证',
            'code'   => (string) $code,
        ];
    }

    private function isConfigured()
    {
        return (bool) preg_match('/^[A-Za-z0-9]{32}$/', $this->captchaId())
            && (bool) preg_match('/^[A-Za-z0-9]{32}$/', $this->captchaKey());
    }

    private function captchaId()
    {
        $environment = getenv('GEETEST_CAPTCHA_ID');
        return trim((string) ($environment !== false && $environment !== ''
            ? $environment
            : ($this->config['captcha_id'] ?? '')));
    }

    private function captchaKey()
    {
        $environment = getenv('GEETEST_CAPTCHA_KEY');
        return trim((string) ($environment !== false && $environment !== ''
            ? $environment
            : ($this->config['captcha_key'] ?? '')));
    }

    private function verificationMode()
    {
        $allowed = ['smart', 'ai', 'slide', 'match', 'winlinze', 'nine', 'word', 'phrase', 'icon'];
        $mode = (string) ($this->config['verification_mode'] ?? 'smart');
        return in_array($mode, $allowed, true) ? $mode : 'smart';
    }

    private function intConfig($name, $minimum, $maximum)
    {
        $value = (int) ($this->config[$name] ?? $this->defaults[$name] ?? $minimum);
        return max((int) $minimum, min((int) $maximum, $value));
    }

    private function challengeKey($token)
    {
        return 'v10_geetest_challenge_' . hash('sha256', (string) $token);
    }

    private function rateLimitExceeded($action, $scope, $limit)
    {
        $bucket = (int) floor(time() / 60);
        $key = 'v10_geetest_rate_' . preg_replace('/[^a-z_]/', '', (string) $action)
            . '_' . preg_replace('/[^a-z_]/', '', (string) $scope)
            . '_' . substr(hash('sha256', $this->clientIp()), 0, 32) . '_' . $bucket;
        // UA is client-controlled: rate budgets belong to the trusted source IP.
        // Challenge environment binding continues to use clientHash() separately.
        // Release this lock before verify() obtains its challenge lock. The
        // bounded wait admits normal concurrent requests without lost updates.
        $lock = $this->stateLock('rate_' . $key, 1000);
        if (!is_resource($lock)) {
            return true;
        }
        try {
            $count = (int) Cache::get($key, 0) + 1;
            if (!Cache::set($key, $count, 120)) {
                return true;
            }
            return $count > (int) $limit;
        } catch (\Throwable $e) {
            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function clientHash()
    {
        $agent = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
        return substr(hash('sha256', $this->clientIp() . '|' . substr($agent, 0, 256)), 0, 32);
    }

    private function clientIp()
    {
        $peer = isset($_SERVER['REMOTE_ADDR']) ? trim((string) $_SERVER['REMOTE_ADDR']) : '';
        if (!filter_var($peer, FILTER_VALIDATE_IP)) {
            $peer = '';
        }

        if ($peer === '') {
            return '0.0.0.0';
        }
        if (!$this->isTrustedProxy($peer)) {
            return $peer;
        }

        $forwarded = isset($_SERVER['HTTP_X_FORWARDED_FOR'])
            ? explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])
            : [];
        $client = $peer;
        // Only explicitly trusted hops may speak for the previous hop. Stop at
        // the nearest untrusted address, including private client addresses.
        foreach (array_reverse($forwarded) as $candidate) {
            if (!$this->isTrustedProxy($client)) {
                break;
            }
            $candidate = trim($candidate);
            if (!filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $peer;
            }
            $client = $candidate;
        }
        return $client;
    }

    private function isTrustedProxy($ip)
    {
        $address = @inet_pton($ip);
        if ($address === false) {
            return false;
        }
        $ranges = preg_split('/[\s,]+/', (string) $this->config['trusted_proxies'], -1, PREG_SPLIT_NO_EMPTY);
        foreach ($ranges as $range) {
            $parts = explode('/', $range);
            if (count($parts) > 2) {
                continue;
            }
            $network = @inet_pton($parts[0]);
            if ($network === false || strlen($network) !== strlen($address)) {
                continue;
            }
            $bits = strlen($network) * 8;
            if (isset($parts[1]) && (!ctype_digit($parts[1]) || (int) $parts[1] > $bits)) {
                continue;
            }
            $prefix = isset($parts[1]) ? (int) $parts[1] : $bits;
            $bytes = (int) floor($prefix / 8);
            $remaining = $prefix % 8;
            if (substr($address, 0, $bytes) === substr($network, 0, $bytes)
                && ($remaining === 0
                    || ((ord($address[$bytes]) ^ ord($network[$bytes])) & (255 << (8 - $remaining))) === 0)
            ) {
                return true;
            }
        }
        return false;
    }

    private function requestScope()
    {
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $path = '/' . ltrim((string) $path, '/');
        if (defined('DIR_ADMIN')) {
            $adminDirectory = trim((string) DIR_ADMIN, '/');
            if ($adminDirectory !== ''
                && preg_match('#^/' . preg_quote($adminDirectory, '#') . '(?:/|$)#i', $path)
            ) {
                return 'admin';
            }
        }
        return 'front';
    }

    private function jsonForScript($value)
    {
        return json_encode(
            (string) $value,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
        );
    }

    private function safeLog($event, array $context)
    {
        $parts = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value)) {
                $parts[] = preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) $key)
                    . '=' . substr(preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) $value), 0, 80);
            }
        }
        error_log('[GeetestCaptcha] ' . preg_replace('/[^a-z_]/', '', (string) $event)
            . ($parts ? ' ' . implode(' ', $parts) : ''));
    }
}
