# V10 极验 GT4 插件（开源版）

**发行版本：** [v1.3.4](https://github.com/006IDC/v10-geetest-gt4-public/releases/tag/v1.3.4)。[安装与升级](docs/INSTALLATION.md) · [兼容范围](docs/COMPATIBILITY.md) · [发行验证](docs/RELEASE-1.3.4.md)。

**[下载安装包 geetest_captcha_v1.3.4_zjmf_v10_import.zip](https://github.com/006IDC/v10-geetest-gt4-public/releases/download/v1.3.4/geetest_captcha_v1.3.4_zjmf_v10_import.zip)**　[本版改动与验证](docs/RELEASE-1.3.4.md)

请下载上方 ZIP，跳过 GitHub 自动生成的 Source code。解压后的插件目录为 `public/plugins/captcha/geetest_captcha/`。仅支持单 Web 宿主的原生 File 缓存。配置同一应用的 ID 和 Key，再在原生安全设置中选择极验。

支持指定10.7.5原包；官方默认 PC 主题同时提供响应式手机 H5。具体已验业务见兼容范围，10.4.6、独立 mobile 与第三方主题未验。同公开旧版走原生本地升级，不用卸载重装代替。


为 ZJMF-CBAP V10 原生登录、注册等已启用场景提供极验第四代验证。

本源码对应 **1.3.4**；已公开的版本与下载状态以 [Releases](https://github.com/006IDC/v10-geetest-gt4-public/releases) 为准。

## 使用

使用普通安装包 `geetest_captcha_v1.3.4_zjmf_v10_import.zip`，在 V10 原生验证码管理中安装、启用并配置同一应用的 Captcha ID 和 Captcha Key，再从原生安全设置选择需要保护的场景。GitHub 自动生成的源码 ZIP 不用于插件导入。

本轮目标环境为指定 V10 10.7.5、PHP 7.4.34、MySQL 5.7.44。一次性状态仅支持单 Web 宿主的原生 File 缓存，所有 PHP worker 共用同一本机 runtime；多主机和其他缓存驱动未支持。反向代理须显式配置 `trusted_proxies`，默认忽略转发头。

密钥只写不回显，留空保留；版本升级保留现有配置。停用或卸载前，先通过原生安全设置切换到其他已安装启用的验证码（例如 TpCaptcha），并确认验证码可用。

既有功能包括并发消费、来源限流、可信代理、旧回调隔离、固定 SDK 和卸载保护。不会修改 Core、其他插件或生产配置。

[安装部署](DEPLOYMENT.md) · [兼容范围](V10-COMPATIBILITY.md) · [详细说明](docs/repository-guide.md) · [更新记录](CHANGELOG.md)

## 验证与维护

运行 `php scripts/check.php` 验证语法、合同、进程并发、JS重试和构包一致性。原生驱动与原生配置测试需要指定隔离环境，详见部署说明。本版未重新验证厂商真人挑战。

插件源码采用 [MIT](LICENSE)，厂商 SDK 保留其相应权利，见 [NOTICE](NOTICE.md)。由[零零陆云计算（006IDC）](https://github.com/006IDC)维护；这是独立集成，非厂商官方插件。另见[安全策略](SECURITY.md)与[隐私说明](PRIVACY.md)。
