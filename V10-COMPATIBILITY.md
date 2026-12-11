# V10 兼容范围

| 项目 | 本次范围 |
|---|---|
| 插件 | 1.3.3；稳定身份captcha / GeetestCaptcha / geetest_captcha |
| 原生系统 | 指定10.7.5原包；10.4.6未验 |
| 运行环境 | PHP7.4.34、MySQL5.7.44，curl/json/hash |
| 缓存 | 原生think\cache\driver\File，单Web宿主和相同本机runtime |
| 密钥配置 | 10.7.5原生write_only合同：读空、留空保留、合法新值更新 |
| 代理 | 显式配置trusted_proxies；默认不信任转发头 |
| 浏览器 | PC及记录中的窄屏PC；不外推原生mobile主题 |

不宣称多节点、Redis、共享文件系统、所有V10版本或任意第三方主题可用。升级、停用、卸载与回退沿[部署说明](DEPLOYMENT.md)。软件版本、公开发行和具体实例部署状态分别核对。
