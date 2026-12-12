# 安装与部署

本说明对应 1.3.4，使用与目标版本匹配的普通导入包。当前验证目标是指定 V10 10.7.5、PHP7.4.34和MySQL5.7.44；其他版本需另验。

## 前置条件

- PHP需curl/json/hash，原生File缓存和runtime可写；单Web宿主，所有worker共用同一本机runtime。不支持Redis或多主机共享文件系统。
- 浏览器和服务器可访问极验后续挑战资源及HTTPS二次校验服务。初始化脚本随包固定，浏览器核SHA384后才加载；SDK保留厂商权利。
- 使用专属GT4应用的同一组ID/Key，指定挑战形式须在厂商控制台开通。示例占位值不能完成真实验证。

## 安装与配置

1. 备份当前插件文件和数据库，核安装包SHA256。从GitHub Release直接下载`geetest_captcha_v1.3.4_zjmf_v10_import.zip`并导入；若拿到外层交付合集，再取其中同名安装包。不要使用GitHub自动生成的源码ZIP。
2. 在原生验证码管理上传普通安装包并安装启用。手动放置文件时顶层`geetest_captcha/`对应`public/plugins/captcha/geetest_captcha/`，之后仍要通过原生入口登记安装。
3. 配置Captcha ID/Key和有效期。10.7.5原生write_only隐藏已存密钥；空值或省略保留，合法新值替换。首次空值可以保存，但验证保持不可用并显示配置提示。
4. 在原生安全设置选择GeetestCaptcha，启用目标业务开关，再从该业务实际入口验收。自动保存安全设置须提交完整原生配置快照，否则未提交的开关可能被重置。
5. 反向代理只填写实际可信IP/CIDR；默认不信任X-Forwarded-For，不能把所有地址配置为可信。代理应追加它观察到的来源。

安装包六件：入口`GeetestCaptcha.php`、`config.php`、`README.md`、`logic/GeetestCaptchaLogic.php`、`service/GeetestValidator.php`及`assets/gt4.449261e1.js`。锁目录`runtime/geetest_captcha_locks`独立于缓存，最多4096分片，运行期间勿删除。

## 升级和卸载

从1.3.0使用原生本地升级，保留原有应用配置。不要用卸载重装代替升级；卸载重装会重置配置。回退前核升级后的新业务与配置，不直接回滚数据库。

先在原生安全设置切到已安装启用的其他验证码（例如 TpCaptcha），获取验证码确认可用，再停用或卸载GeetestCaptcha。仍选中本插件或无法确认替代可用时会拒绝卸载。原生停用按钮不会自动切换选择。

## 验证入口

`php scripts/check.php`覆盖无外部服务的本地检查与可重复构包。`tests/native-settings.php <准确10.7.5原包>`覆盖原生配置合同；`tests/native_concurrency_contract.php --bootstrap=... --root=... --work=...`及`tests/rate_source_contract.php --vendor=... --source=... --work=... --expected=20`只在获准的独立环境运行，使用全新任务目录，不能指向生产。合成验证器的成功不算厂商真人挑战成功。

正常业务和错误、过期、重放、故障恢复分别检查。本轮不支持10.4.6及任意主题组合的外推；原生mobile主题未验不能用窄屏PC记录替代。真人挑战按用户决定免于重测，其已有生产记录与候选实测分列。
