# 极验GT4 1.3.3

## 首次配置与核对

从普通导入 ZIP 在 V10 原生「验证码管理」安装启用，填写同一极验应用的 Captcha ID/Key，再到原生安全设置选择 `GeetestCaptcha` 并开启需要保护的业务场景。保存后从该场景实际入口核对；没有有效应用配置时验证不可用。单 Web 宿主 File 缓存、代理来源和卸载前切换 TpCaptcha 的要求见[部署说明](../DEPLOYMENT.md)。本轮依据用户决定免于重复真人挑战，不将生产同代码记录写成此包新验收。

同步已验主线中的并发一次性消费、可信来源限流、显式代理、重试旧回调隔离、密钥不回显、固定SDK及卸载保护；不修改Core或其他插件。

使用普通导入ZIP，通过原生验证码管理安装/升级；同一应用ID/Key需部署者配置。限定指定10.7.5、PHP7.4.34、MySQL5.7.44、单Web宿主原生File缓存且worker共用本机runtime。反向代理须准确配置trusted_proxies，默认不信任转发头。卸载前原生切换到已启用TpCaptcha并确认可用。

本轮同包已验1.3.0原位升级、配置值保留、启停卸载重装、原生配置接口、实际File缓存并发和来源限流。用户明确决定不重复真人挑战；引用生产同运行代码已有真人登录记录，不称公开1.3.0或本候选新跑了厂商真人挑战。原生mobile主题、10.4.6及其他未验组合不外推。

安装包SHA256：`c75301c94d56776c1fe3aa754dd27a03511bbd4120d116a71c071e4f83d2e604`。厂商SDK保留对应权利，见NOTICE；官方文档提供本地下载集成方式。使用和支持条件见DEPLOYMENT与V10-COMPATIBILITY。

## 下载与升级

安装包：[geetest_captcha_v1.3.3_zjmf_v10_import.zip](https://github.com/006IDC/v10-geetest-gt4-public/releases/download/v1.3.3/geetest_captcha_v1.3.3_zjmf_v10_import.zip)。SHA256 `c75301c94d56776c1fe3aa754dd27a03511bbd4120d116a71c071e4f83d2e604`。

同一公开系列旧版使用原生本地升级并核旧业务，先备份，不用卸载重装代替升级；其他旧身份、整合版和不同账本不自动迁移，不能直接覆盖。
