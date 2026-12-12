# 极验GT4 1.3.4

## 首次配置与核对

从普通导入 ZIP 在 V10 原生「验证码管理」安装启用，填写同一极验应用的 Captcha ID/Key，再到原生安全设置选择 `GeetestCaptcha` 并开启需要保护的业务场景。保存后从该场景实际入口核对；没有有效应用配置时验证不可用。单 Web 宿主 File 缓存、代理来源和卸载前切换验证码提供者的步骤见[部署说明](../DEPLOYMENT.md)。本版未调用真实极验服务。

同步已验主线中的并发一次性消费、可信来源限流、显式代理、重试旧回调隔离、密钥不回显、固定SDK及卸载保护；不修改Core或其他插件。

使用普通导入ZIP，通过原生验证码管理安装/升级；同一应用ID/Key需部署者配置。限定指定10.7.5、PHP7.4.34、MySQL5.7.44、单Web宿主原生File缓存且worker共用本机runtime。反向代理须准确配置trusted_proxies，默认不信任转发头。卸载前请通过原生设置切换到其他已启用的验证码并确认可用，例如 TpCaptcha。

验证原生配置入口和切回 TpCaptcha 后的卸载。缓存异常与其他替代插件使用合成测试，未调用厂商真人挑战。卸载前先切换到已启用的其他验证码并实际验证可用。

安装包SHA256：`e34c97e4074cf85f6af916f026150c6b5a2a9ae96383fc64baea4eb1c8b866df`。厂商SDK保留对应权利，见NOTICE；官方文档提供本地下载集成方式。使用和支持条件见DEPLOYMENT与V10-COMPATIBILITY。

## 下载与升级

请下载下面列出的安装 ZIP。GitHub 自动生成的 Source code 包含项目源码，无法直接作为插件安装。

安装包：[geetest_captcha_v1.3.4_zjmf_v10_import.zip](https://github.com/006IDC/v10-geetest-gt4-public/releases/download/v1.3.4/geetest_captcha_v1.3.4_zjmf_v10_import.zip)。SHA256 `e34c97e4074cf85f6af916f026150c6b5a2a9ae96383fc64baea4eb1c8b866df`。

同一公开系列旧版使用原生本地升级并核旧业务，先备份，不用卸载重装代替升级；其他旧身份、整合版和不同账本不自动迁移，不能直接覆盖。
