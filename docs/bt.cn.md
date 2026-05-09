# 在宝塔面板部署 AZPanel

下面的步骤适用于新站点。已有站点请先阅读[升级说明](../README.md#从旧版升级)，备份数据库、站点配置和云账户密钥。

## 网站与运行环境

1. 为站点域名设置 DNS 记录。在宝塔面板安装 Nginx、PHP、MySQL 和 Composer。建议使用 PHP 8.2 或更高版本，并为命令行及网站使用的 PHP 启用 PDO MySQL、OpenSSL、mbstring 和 cURL。使用图形验证码时还要启用支持 PNG 和 FreeType 的 GD 扩展。
2. 创建空站点和单独的数据库用户，只授予该用户访问站点数据库所需的权限。在站点目录中部署项目文件，将网站运行目录设为 `public/`，避免网站直接提供项目配置和备份文件。
3. 在 Nginx 的站点设置中，将未匹配静态文件的请求交给入口脚本。已有 `location /` 时合并规则，检查配置后再重载。

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

4. 为域名签发 TLS 证书并启用 HTTPS。确保 PHP 进程能写入 `runtime/` 和 `storage/`。

## 初始化应用

在项目根目录安装依赖并检查扩展。

```sh
composer install
composer check-platform-reqs
```

首次安装时复制 `.example.env` 为 `.env`，填写数据库参数，保持 `APP_DEBUG = false`。只允许需要的本机账户读取该文件。不要将实际密码写入教程、截图或工单。

在面板中选择新建的空数据库，先导入 `database/azure.sql`，再导入 `database/config.sql`。按[全新安装说明](../README.md#全新安装)运行迁移、初始化数据并创建管理员。通过站点的 `/login` 登录，确认注册策略和站点设置。

## 计划任务

在宝塔的计划任务中为下列命令设置执行周期。每个任务先切换到实际项目根目录，使用与站点匹配的 PHP CLI。检查任务日志时注意隐藏账户信息。

| 周期 | 命令 |
| --- | --- |
| 每天零点 | `php think tools --action statisticsTraffic` |
| 每小时 | `php think autoRefreshAccount` |
| 每小时 | `php think closeTimeoutTask` |
| 每小时 | `php think trafficControlStop` |
| 每五分钟 | `php think trafficControlStart` |

启用流控和自动刷新前，请核对账户权限和执行策略。迁移主机时，单独备份并恢复原有 `storage/cloud-token.key`，确保各节点使用一致的密钥。
