# Linode 接入与使用

AZPanel 通过 [Akamai Cloud 的 Linode API v4](https://techdocs.akamai.com/linode-api/reference/get-started) 操作当前账户有权管理的资源。已接入的 Linode 账户继续使用原有的 `linode` 表和代理绑定。

## 首次连接与升级

1. 备份数据库，在项目根目录执行 `php think migrate:run`。将站点根目录指向 `public`，确保 PHP 可读写项目内的 `storage` 目录。
2. 登录 [Cloud Manager](https://cloud.linode.com/profile/tokens)，在个人资料的 API Tokens 页面创建个人访问令牌。为令牌设置到期日，仅授予实际需要的访问权限。
3. 在 AZPanel 进入「Linode → 添加账户」，填写显示名称、令牌和可选的代理。保存时会通过该连接读取[用户资料](https://techdocs.akamai.com/linode-api/reference/get-profile)。若使用旧账户，请在「账户管理」点击「验证」，将原有的明文令牌升级为加密存储。
4. 进入「Linode → 实例列表」（`/user/server/linode`），核对右上角账户选择器和云端资源。编辑账户时，令牌留空会沿用原值。替换令牌时请使用同一 Linode 用户的令牌。若旧账户没有用户名，先用原令牌点击「验证」。原令牌已失效时，请单独添加账户。

首次加密时，服务器会在 `storage/cloud-token.key` 生成密钥。请将密钥与数据库分开备份，迁移时恢复原密钥，多台应用服务器共用同一份密钥。移除 AZPanel 中的本地账户会保留云端资源和云端授权。要彻底撤销授权，请在 Cloud Manager 删除对应令牌。

Linode 和 DigitalOcean 共用这份 32 字节密钥。首次写入时应用会锁定 `storage/cloud-token.key.lock` 并在同目录写好密钥后再更名。锁文件会保留，运行中请勿移除。遇到密钥为空或长度异常时，应用会停止加密和解密并保留原文件。请先核对挂载目录、文件权限和密钥备份，已有加密记录时应恢复原密钥。只有确认尚无加密记录的新站点才可以在停服后移走空文件并重试。多节点站点应在接入流量前分发同一份密钥。

## 授权和费用

- 只查看实例和监控时，按[实例列表](https://techdocs.akamai.com/linode-api/reference/get-linode-instances)和[监控接口](https://techdocs.akamai.com/linode-api/reference/get-linode-stats)要求授权 `linodes:read_only`。创建、调整规格等操作需要 `linodes:read_write`。查询[账户余额](https://techdocs.akamai.com/linode-api/reference/get-account)需要 `account:read_only`。
- 云硬盘、镜像、SSH 密钥、VPC、防火墙、DNS 等操作还需对应资源的权限。令牌绑定的用户也需要有权访问目标资源。验证通过仅说明能读取用户资料。遇到 HTTP 403，请在[接口列表](https://techdocs.akamai.com/linode-api/reference/api-summary)找到对应操作，核查 Permissions and scopes。
- [创建实例](https://techdocs.akamai.com/linode-api/reference/post-linode-instance)会产生云端费用，克隆、调配、增加存储或启用自动备份前也请核对价格。页面展示的月费估算仅供参考，最终以服务商账单为准。

## 资源管理

| 入口 | 支持的主要操作 |
| --- | --- |
| 实例 | 按账户查询和筛选，按区域、镜像、套餐创建，开机、关机、重启、批量操作 |
| 实例详情 | 查看配置、磁盘、网络和流量，改名、克隆、修改标签、调整规格、重装系统、重置密码、删除 |
| 监控 | 查看最近 1、6、24 小时的 CPU、磁盘和 IPv4 / IPv6 指标，可拖动或用左右键查看采样点 |
| 备份与快照 | 启用、设置每日窗口和每周保留日、创建手动快照、覆盖恢复、关闭备份 |
| 块存储与私有镜像 | 创建、挂载、卸载、扩容、克隆和删除云硬盘，从磁盘创建私有镜像及删除镜像 |
| 网络与安全 | 查询 IP、分配 IPv4、设置反向解析，管理 VPC、子网、防火墙规则、设备绑定和 SSH 公钥 |
| 域名解析 | 添加和删除域名，查询、添加、编辑和删除 DNS 记录 |
| 托管服务 | 只读查询托管数据库、LKE 集群与 NodeBalancer 负载均衡器 |
| 账单与事件 | 查看余额、发票、流量和最近 100 条事件 |

### 托管服务清单

按需授予[托管数据库](https://techdocs.akamai.com/linode-api/reference/get-databases-instances) `databases:read_only`、[Kubernetes 集群](https://techdocs.akamai.com/linode-api/reference/get-lke-clusters) `lke:read_only`、[负载均衡器](https://techdocs.akamai.com/linode-api/reference/get-node-balancers) `nodebalancers:read_only`。面板按账户显示名称、区域、创建时间和服务商提供的状态。数据库还可查看引擎版本和节点数，集群可查看 Kubernetes 版本及控制平面高可用设置，负载均衡器可查看类型和后端网络模式。

清单仅返回展示字段，不会返回数据库连接信息、密钥或 kubeconfig。创建、修改和删除这些托管服务请前往 Cloud Manager。

### 备份、镜像和恢复

[Linode 备份服务](https://techdocs.akamai.com/cloud-computing/docs/getting-started-with-the-linode-backup-service)包含自动备份和一个手动快照位置。**再次创建手动快照会替换旧快照，关闭备份会删除现有备份和手动快照。** 面板按 UTC 设置[每日两小时备份窗口及每周保留日](https://techdocs.akamai.com/cloud-computing/docs/schedule-backups)，备份记录和监控图表按浏览器本地时区显示。

恢复操作只针对当前实例。确认前请核对账户、实例 ID 和恢复点时间。**恢复将覆盖当前磁盘和配置，恢复点之后的写入会丢失。** 需要保留当前磁盘时，请先单独保存数据。私有镜像可在实例的「磁盘」中创建，随后在「私有镜像」管理。

### 实例配置和排错

- 创建时可选 SSH 公钥或 root 密码。若选择个人资料的默认密码，系统会在服务端读取。SSH 私钥应保留在自己的设备上。cloud-init 脚本经 Base64 编码后不能超过 65535 字节。
- 重置 root 密码前请关闭实例。在「管理 → 设置 → 重置密码」核对实例 ID，从该实例的非交换分区磁盘中选中系统盘。若有多块磁盘，先在「磁盘」中确认系统盘 ID。
- 创建向导读取[账户设置](https://techdocs.akamai.com/linode-api/reference/get-account-settings)选择默认网卡类型，需 `account:read_only` 和 `view_account_settings`。若无读取权限，单独指定公网防火墙时需手动选择关联方式。创建请求不会自动重试。
- 本向导的传统私有 IPv4 使用传统配置，VPC 子网使用新版网卡。如果账户只允许其中一种，向导将禁用不兼容的选项。传统配置把防火墙关联到整台实例，新版网卡的「公网防火墙」只为公网接口指定规则，VPC 接口可以在「防火墙 → 关联」中单独选择。
- [防火墙规则](https://techdocs.akamai.com/linode-api/reference/put-firewall-rules)入站和出站合计最多 25 条，每条最多 255 个 IPv4 和 IPv6 地址或网段。[DNS 记录](https://techdocs.akamai.com/linode-api/reference/get-domain-records)的 TTL 留空时，新建默认 300 秒，编辑保留原值。云端可能将自定义秒数取整到受支持的值。
- 已有实例的「网络 → 网络接口」按网卡类型显示[配置文件中的网卡](https://techdocs.akamai.com/linode-api/reference/get-linode-configs)或[新版网卡](https://techdocs.akamai.com/linode-api/reference/get-linode-interfaces)。修改防火墙前请核对管理端口和允许来源。额外公网地址的分配受账户权限与额度限制。
- 云端任务可能异步完成。遇到超时，先刷新列表并查看事件确认结果，再决定是否重试。批量任务可能仅部分成功，请仅重试尚未生效的项目。
- 服务端会逐页读取资源，每次最多 100 页。翻页期间资源总数可能变化，请刷新后核对新增资源。部分高级功能仍需在 Cloud Manager 使用，包括 Lish 控制台、对象存储、角色管理与支付。

## 离线验证

运行 `php tests/LinodeApiTest.php` 检查请求路径、参数、分页和异常处理。安装 Composer 依赖并启用 `pdo_sqlite` 后，运行 `php tests/CloudIntegrationTest.php` 检查账户隔离、令牌存储和请求验证。测试使用模拟响应，真实的区域容量、计费、授权和任务结果需在实际账户中确认。

使用支持 `proc_open` 的 PHP CLI 运行 `php tests/CloudTokenTest.php`，可在临时目录验证并发初始化和写入失败处理。安装 Playwright 和 Chromium 后，运行 `node tests/LinodeResetPasswordTest.cjs` 检查浏览器是否正确传递账户、实例和磁盘 ID。运行 `node tests/CloudNetworkBrowserTest.cjs` 检查网卡策略、权限不足时的手动选择及 DNS 和防火墙输入限制。测试拦截浏览器请求并仅使用虚构数据。
