# 使用指南

本源码版本1.3.3。先读[安装部署](../DEPLOYMENT.md)和[准确兼容范围](../V10-COMPATIBILITY.md)。下载状态以[Releases](https://github.com/006IDC/v10-geetest-gt4-public/releases)为准，安装使用普通插件ZIP。

原生后台入口为验证码插件管理与安全设置；客户入口由系统已启用的人机验证场景调用，不另建登录系统。首次配置同一应用ID和Key；密钥不回显，留空保留。默认智能形式，指定形式需厂商侧开通。Token有效期不延长厂商凭据有效期，过期后重新发起验证。

缓存须原生File、单Web宿主、相同本机runtime。可信代理须显式配置；无代理保留空值。停用卸载前切换原生TpCaptcha并获取确认。SDK加载、配置或厂商校验失败会拒绝业务，用户可重试，不能通过关闭校验假装验收成功。

运行逻辑与六件文件说明见[包内说明](../geetest_captcha/README.md)。测试入口、升级与恢复见安装部署；[安全](../SECURITY.md)、[隐私](../PRIVACY.md)和[第三方声明](../NOTICE.md)分别保留。
