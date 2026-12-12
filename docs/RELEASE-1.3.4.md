# 极验 GT4 v1.3.4

[下载 geetest_captcha_v1.3.4_zjmf_v10_import.zip](https://github.com/006IDC/v10-geetest-gt4-public/releases/download/v1.3.4/geetest_captcha_v1.3.4_zjmf_v10_import.zip) · [安装说明](https://github.com/006IDC/v10-geetest-gt4-public/blob/v1.3.4/docs/INSTALLATION.md) · [兼容范围](https://github.com/006IDC/v10-geetest-gt4-public/blob/v1.3.4/docs/COMPATIBILITY.md)

缓存写入失败时显示重试提示。卸载时核对 V10 当前选中的替代验证码插件及其启用状态和接口。

## 安装与升级

下载上面的插件 ZIP，跳过 GitHub 自动生成的 Source code。将插件目录放在 `public/plugins/captcha/geetest_captcha/`，在原生管理页安装并启用，按需分配权限。仅支持单 Web 宿主的原生 File 缓存。配置同一应用的 ID 和 Key，再在原生安全设置中选择极验。

从 1.3.3 升级时，先备份原目录和数据库，再替换文件并执行原生本地升级。升级无需卸载。历史数据不会自动补发或重算。

## 本版验证

在 V10 10.7.5、PHP 7.4.34、MySQL 5.7.44 隔离环境完成安装、升级、启停、卸载重装和入口检查。验证原生配置入口和切回 TpCaptcha 后的卸载。缓存异常与其他替代插件使用合成测试，未调用厂商真人挑战。卸载前先切换到已启用的其他验证码并实际验证可用。 其他宿主构建及第三方主题需单独验证。

SHA-256 `e34c97e4074cf85f6af916f026150c6b5a2a9ae96383fc64baea4eb1c8b866df`
