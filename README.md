# AZPanel 多云控制台

AZPanel 是一个自托管的第三方云管理面板。控制台按用户汇总已接入的 Azure、AWS、Google Cloud、阿里云、Linode 和 DigitalOcean 账户。使用侧边栏或按 `Ctrl / ⌘ + K` 可快速切换功能。

| 平台 | 入口和功能 |
| --- | --- |
| [DigitalOcean](docs/digitalocean.md) | `/user/digitalocean` 接入团队，`/user/server/digitalocean` 管理 Droplets、保留 IP、快照、项目与标签 |
| [Linode](docs/linode.md) | `/user/linode` 接入账户，`/user/server/linode` 管理实例、磁盘、私有镜像、子网与反向解析 |
| [Google Cloud](docs/gcp.md) | 导入服务账户 JSON，使用个人资料中的默认密码一键创建 VPS，或自定义创建 Compute Engine 实例。支持查询、开关机、重启、删除、分配或更换公网 IPv4 |
| [AWS EC2](docs/aws.md) | `/user/server/aws` 按区域查询、筛选、导出清单，批量电源管理，配置 gp3、密钥对和网络，调整规格、监控与终止保护 |
| [Microsoft Azure](docs/azure.md) | `/user/server/azure` 同步订阅实例，管理磁盘、网络、流控和电源状态，创建时选择规格、启动诊断和安全规则 |
| 阿里云 | 从侧边栏进入原有账户与解析管理功能 |

DigitalOcean 和 Linode 均支持多账户切换、单台和批量创建、开关机、重启、调整规格、重装、监控、备份恢复、块存储、VPC、防火墙、DNS、SSH 公钥、账单与事件。数据库、Kubernetes 和负载均衡器目前提供**只读清单**。托管服务变更、网页终端、对象存储、团队管理和支付仍需使用官方控制台。

**费用提醒**　创建资源、扩容和启用备份可能产生费用。移除面板中的账户会保留云端资源和授权。对于超时的写操作，先刷新列表并核对云端任务，再决定是否重试。

## 从旧版升级

1. 备份数据库、`.env` 和已有的 `storage/cloud-token.key`。站点根目录应指向 `public/`，PHP 进程需要读写 `runtime/` 与 `storage/`。建议使用 PHP 8.2 或更高版本。
2. 本版使用 PHPMailer 7。没有 `composer.lock` 时执行 `composer install`。若本地锁定在旧版，执行 `composer update phpmailer/phpmailer --with-all-dependencies`，并在升级后测试邮件发送。
3. 部署新代码时在项目根目录执行下列命令。迁移会添加 `digital_ocean_account` 表，并为缺少 `proxy_id` 字段的 `aws`、`azure` 表补列。升级已有站点无需重新导入 SQL 或运行初始化种子。

```sh
php think migrate:run
php think clear
```

4. 在「Linode → 账户管理」逐个点击「验证」，将旧版明文令牌转为加密存储。首次加密时会生成 `storage/cloud-token.key`。**将这份密钥与数据库分开备份**，迁移主机时恢复原密钥。多节点部署请在接入流量前同步同一份密钥。密钥丢失时需要为已加密账户重新填写令牌。
5. 新用户的默认虚拟机密码改为独立随机生成。已有用户的设置保持原样，如仍在使用旧版默认密码，请在个人资料中更换，并单独轮换已部署实例上的密码。

### 兼容性变更

- 仅接受已注册路由。用户和管理后台页面的 POST、PUT、PATCH、DELETE 请求统一校验本次登录的 `X-Cloud-Csrf`，包括账户导入、配额与费用查询、批量刷新、代理测试和设置保存。GCP 仍使用 `X-Gcp-Csrf`。内部自动化 API 保持独立认证。部署时同步更新静态文件并刷新旧页面。
- SSH 密钥生成改用 `POST /user/profile/sshkey`，仅在生成时下载私钥。AWS 区域启用改用 `POST /user/aws/:id/region`。删除 Azure 单台 VM 必须提交 `confirm` 确认名称。新建 VM 的专用系统盘、网卡及公网 IP 设置了随实例删除策略，旧 VM 不自动变更。删除前检查备份，删除后核对保留资源。
- 代理节点必须解析到公网地址。代理 API 下载限公网 HTTPS 443，代理池的 HTTP 和 SOCKS5 节点仍支持自定义端口。代理 API 和 Azure 分享下载都校验所有解析出的 IP、固定连接地址、验证 TLS、不跟随跳转、不经用户代理下载。
- Azure 分享默认使用浏览器当前站点的 HTTPS 地址。在 `.env` 的 `[APP]` 段配置 `SHARE_ORIGIN = https://panel.example.com:8443` 可固定对外地址，建议反向代理部署时设置。接收端默认允许公网 HTTPS 443，自己的 `SHARE_ORIGIN` 和 `TRUSTED_SHARE_ORIGINS` 列出的站点也允许指定的非标准端口。多个来源用英文逗号分隔，每项仅含协议、主机和可选端口。
- **分享会移除发送方本地所选 Azure 账户和实例记录，云端资源继续计费。请先另存凭据。** 新旧链接自签发起 24 小时内仅可领取一次。请将链接直接交给接收面板导入，避免浏览器或聊天应用预览。领取后即清空该分享的内容，接收端导入失败时需使用备份。仅发送方能在「账户分享」重新签发已过期且未领取的链接。新签发内容由 `storage/cloud-token.key` 加密。反向代理和访问日志应隐藏查询参数。
- 停用或删除用户后，下一次受保护请求会使其会话失效。管理员删除用户同时清理云账户、代理、密钥、任务、分享及其他本地关联记录。数据库迁移不全时清理会回滚。删除本地用户不会终止云端实例或账单。
- 「个人资料 → 个人偏好」会明文显示当前用户的虚拟机默认登录密码，留空提交会保留原密码。截图或共享屏幕时请遮挡该字段。面板登录密码、代理和管理设置中的密码及密钥仍不回填。更改发信服务器、端口或账户时须重新输入 SMTP 密码。更改代理目标时请重新输入或显式清除旧凭据。

自定义脚本请检查 Linode 写入接口。实例列表仍可通过 `GET /user/server/linode/:id` 读取 `data`。两平台的资源查询统一为 `GET /user/server/{provider}/:id/:resource`，云端操作使用 `POST /user/server/{provider}/:id/:operation`。账户和云资源写请求均需当前会话的 `X-Cloud-Csrf` 请求头。可参考[前端请求封装](public/static/js/cloud/ui.js)和[路由定义](route/app.php)。

## 全新安装

1. 准备 MySQL、PHP 和 Composer，启用 PDO MySQL、OpenSSL、mbstring、cURL 等扩展。使用图形验证码须启用支持 FreeType 和 PNG 的 GD 扩展。在项目根目录执行 `composer install` 和 `composer check-platform-reqs`。
2. 复制 `.example.env` 为 `.env`，配置数据库连接，生产环境关闭 `APP_DEBUG`。设置站点根目录为 `public/`，将应用路由转发至 `public/index.php`，启用 HTTPS。
3. 在空数据库中依次导入 `database/azure.sql`、`database/config.sql`。确认 `runtime/` 和 `storage/` 权限后执行以下命令。管理员邮箱和密码请替换为自己的值。

```sh
php think migrate:run
php think seed:run
php think createAdmin --email="$ADMIN_EMAIL" --passwd="$ADMIN_PASSWORD"
```

4. 从 `/login` 登录，核对站点设置和注册策略，再按平台文档接入账户。服务器配置可参考 [LNMP](https://github.com/azpanel/azpanel/wiki/lnmp.org) 或 [宝塔](docs/bt.cn.md) 安装教程。

## 本机配置与提交检查

把真实数据库配置放在本机 `.env`，云账户密钥保留在 `storage/cloud-token.key`。私人笔记可放在 `.private/`。不要强制添加这些文件。发布源码包请从已检查的提交执行 `git archive`，避免把工作目录中的本机文件一起打包。

安装 Gitleaks 8.30 或更高版本后，可以在仓库根目录启用提交、提交说明和推送检查。已有自定义 Git 钩子时，请将检查合并到现有流程中。以下命令适用于使用默认钩子目录的新克隆。

```sh
hooks=$(git rev-parse --git-path hooks)
mkdir -p "$hooks"
for hook in pre-commit commit-msg pre-push; do
    if [ ! -e "$hooks/$hook" ]; then
        install -m 755 scripts/privacy-hook "$hooks/$hook"
    fi
done
```

## 本地验证

安装 Composer 依赖并启用 `pdo_sqlite` 后，在项目根目录运行以下命令。云接口测试使用模拟响应，不需要真实令牌。实际容量、计费和远端任务结果需要在目标账户中确认。

```sh
for test in tests/*.php; do php "$test" || exit 1; done
```

JavaScript 回归包括脚本测试和浏览器交互测试。浏览器测试需本机可用的 Playwright 和 Chromium，使用系统 Chrome 时设置 `CHROME_CHANNEL=chrome`。所有云响应都使用模拟数据。

```sh
for test in tests/*.cjs; do node "$test" || exit 1; done
```

模拟测试不覆盖真实云账户授权、资源生命周期和计费。上线前请在隔离账户中验证资源创建与回收、跨账户权限和备份恢复，并核对云端账单。

## 界面素材与社区

界面布局参考 [Tabler](https://github.com/tabler/tabler)。本地 SVG 图标来自 [Lucide](https://github.com/lucide-icons/lucide)，附有[许可文件](public/static/img/LUCIDE-LICENSE.txt)。部分平台标识取自 [SVG Logos](https://github.com/gilbarbara/logos)，商标归各自权利人所有。概览地球图形采用 [Natural Earth](https://github.com/nvkelso/natural-earth-vector) 陆地数据。

[演示站点](https://azpanel.net) · [Telegram 频道](https://t.me/azpanel) · [Telegram 群聊](https://t.me/+w_DuAFGop4kzOGYx)
