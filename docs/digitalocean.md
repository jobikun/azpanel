# DigitalOcean 接入与使用

AZPanel 通过 [DigitalOcean API v2](https://docs.digitalocean.com/reference/api/digitalocean/) 管理当前令牌所属团队的资源。每个团队建议单独添加一条账户记录，名称中注明用途，如「生产环境 · 新加坡」。

## 首次连接

1. 备份数据库，在项目根目录执行 `php think migrate:run`，确认已创建 `digital_ocean_account` 表。站点根目录指向 `public`，PHP 进程需要读写 `storage` 目录。
2. 在 DigitalOcean 切换到目标团队，按[个人访问令牌指南](https://docs.digitalocean.com/reference/api/create-personal-access-token/)创建令牌。建议使用自定义权限和明确的过期时间，先授权 `account:read` 与 `droplet:read` 验证接入。
3. 在 AZPanel 打开 `/user/digitalocean`，添加账户，填写显示名称与令牌，按需选择代理。保存时通过 `/v2/account` 验证身份。账户验证通过后，部分功能仍可能因单项权限不足而不可用。
4. 打开 `/user/server/digitalocean`，核对账户、区域和 Droplet 列表。若要更换令牌，请使用同一团队的令牌。面板按[团队或账户 UUID](https://github.com/digitalocean/openapi/blob/main/specification/resources/account/models/account.yml)核对归属。旧记录缺失身份信息时，请先用原令牌点击「验证」，或单独添加账户。编辑时令牌留空会保留旧令牌。

新令牌经加密后存入数据库。首次添加云账户时会自动生成 `storage/cloud-token.key`。请在数据库备份之外单独保管密钥，迁移主机时一并恢复。多台应用服务器需要使用同一份密钥。移除本地账户后云端资源仍然保留，令牌须在 DigitalOcean 单独撤销。

此密钥与 Linode 共用。多节点部署应在接入流量前同步密钥。遇到空文件或密钥长度异常时，面板会保留原文件并报错。请核对备份和权限，具体步骤见[密钥恢复说明](linode.md#首次连接与升级)。

## 权限怎么选

下表列出常用操作所需的主要权限。应按实际使用的功能增减授权，关联资源也可能需要相应读取权限。完整权限名称与定义见 [DigitalOcean 权限表](https://docs.digitalocean.com/reference/api/scopes/)，各接口的额外条件见[官方 OpenAPI 规范](https://github.com/digitalocean/openapi)。

| 用途 | 主要权限 |
| --- | --- |
| 账户、Droplet 列表和详情 | `account:read`、`droplet:read` |
| 创建所需区域、套餐、镜像与密钥 | `regions:read`、`sizes:read`、`image:read`、`ssh_key:read`，选择 VPC 时加 `vpc:read` |
| 创建、开关机、删除 | 按需授予 `droplet:create`、`droplet:update`、`droplet:delete` |
| 调整套餐 | `droplet:update`、`droplet:create` |
| 重装、恢复备份或重置密码 | `droplet:update`、`droplet:admin` |
| 创建实例快照 | `droplet:update`、`image:create` |
| 查询事件、监控和账单 | `actions:read`、`monitoring:read`、`billing:read` |
| 存储与快照 | `block_storage:read`、`block_storage_snapshot:read`、`snapshot:read`，挂载或卸载需 `block_storage_action:create` |
| 网络、域名与防火墙 | `vpc:read`、`reserved_ip:read`、`domain:read`、`firewall:read`，按操作增加对应写权限 |
| 项目与标签 | `project:read`、`tag:read`，移动实例需 `project:assign_resource`，创建或绑定标签需 `tag:create` |
| 托管服务清单（只读） | [数据库](https://docs.digitalocean.com/reference/api/reference/databases/)使用 `database:read`，[Kubernetes](https://docs.digitalocean.com/reference/api/reference/kubernetes/) 使用 `kubernetes:read`，[负载均衡](https://docs.digitalocean.com/reference/api/reference/load-balancers/)使用 `load_balancer:read` |

## 创建和日常管理

- **登录方式**　建议先添加 [OpenSSH 公钥](https://docs.digitalocean.com/products/droplets/how-to/add-ssh-keys/)，创建时选择对应密钥。私钥始终留在本机。DigitalOcean 的创建接口不接收本面板的个人默认密码。未选择密钥时，请根据镜像登录说明和账户邮件完成首次登录。
- **创建和监控**　按区域选择可用套餐与镜像。初始化脚本通过 `user_data` 发送，最大 64 KiB，避免写入长期密钥。部分指标依赖来宾系统的监控代理。新实例启动、采集和出现在监控图表中可能需要一些时间。
- **操作进度**　创建、开关机、挂载等请求可异步执行。提交成功后再检查资源状态与事件记录。请求超时也可能已生效，请先刷新再决定是否重试。
- **调配与重装**　[调整套餐](https://docs.digitalocean.com/products/droplets/how-to/resize/)前先备份并关机。选择同时扩大系统盘后无法缩小。恢复使用当前实例自己的备份。[重装](https://docs.digitalocean.com/products/droplets/how-to/rebuild/)会覆盖系统盘，镜像需要符合系统系列限制。强制断电可能导致未写入的数据丢失。
- **网络**　保留 IPv4 可以绑定、解绑、重新分配和释放。在已有实例[启用 IPv6](https://docs.digitalocean.com/products/networking/ipv6/how-to/enable/#on-existing-droplets)前须关机，之后可能需要手动配置系统网络。保存防火墙前请确认 SSH 端口和来源地址，保留可用的管理连接。
- **防火墙与 DNS**　按[官方名称格式](https://github.com/digitalocean/openapi/blob/main/specification/resources/firewalls/models/firewall.yml)，防火墙名称至少 2 个字符，以字母或数字开头，其余可使用字母、数字、点和短横线。[单个防火墙](https://docs.digitalocean.com/products/networking/firewalls/details/limits/)的出入站规则合计最多 50 条，可直接指定至多 10 台 Droplet 和 5 个标签。[DNS 记录](https://docs.digitalocean.com/products/networking/dns/details/limits/)的 TTL 至少 30 秒。
- **DNS**　添加域名后先补齐现有记录，再到注册商完成[域名委派](https://docs.digitalocean.com/products/networking/dns/getting-started/quickstart/)。根记录使用 `@`。国际化域名使用 Punycode。
- **计费**　[关机后 Droplet 仍计费](https://docs.digitalocean.com/products/droplets/details/pricing/)。面板删除实例仅调用单台 Droplet 删除接口，另行保留的云硬盘、快照和[未绑定的保留 IPv4](https://docs.digitalocean.com/products/networking/reserved-ips/details/pricing/)可能继续计费。删除前请核对团队、实例 ID 和备份。

## 服务端覆盖范围

`app/service/DigitalOceanApi.php` 提供以下接口能力。高级选项由服务层支持，页面仅展示其中的常用操作。

| 资源 | 支持的操作 |
| --- | --- |
| 计算 | 查询单台或列表，单台或批量创建（每次最多 10 个名称），开关机、重启、强制断电与重启、改名、调配、重装、删除、重置密码、启用 IPv6 |
| 镜像、备份与快照 | 查询发行版、应用和私有镜像，查询和切换备份、修改每日或每周备份策略、恢复备份，创建和删除快照 |
| 存储与密钥 | 云硬盘创建、挂载、卸载、扩容、快照和删除，SSH 公钥查询、添加和移除 |
| 网络和防火墙 | VPC 查询、创建、成员查询和删除，保留 IPv4 管理，防火墙规则及实例绑定管理 |
| DNS | 域名增删、记录查询与增改删，支持 A、AAAA、CNAME、TXT、MX、NS、SRV、CAA |
| 团队和资源 | 团队信息、余额、账单历史、事件、指标，项目与标签查询、创建、实例分配及删除 |
| 托管服务 | 只读查看数据库引擎、版本和规格，Kubernetes 版本、节点池和节点数，负载均衡类型、IP 和关联 Droplet 数量 |

托管服务清单由服务器筛选展示字段。数据库连接串、用户、密码、密钥和 kubeconfig 均不会随列表返回浏览器。节点数按 Kubernetes 节点池的配置汇总。托管服务变更、Spaces、在线终端、团队成员管理和付款操作仍需前往官方控制台。

列表字段明确返回 `null` 时，面板按空列表展示。若响应缺少所需字段、资源分页不完整或单个资源详情为 `null`，面板会报告读取异常。翻页期间总数可能变化，云端仍提供下一页时会继续读取。请刷新后核对新增资源。

实例清单默认显示 CPU Droplet，可点击「GPU 实例」切换到 `type=gpus` 的查询结果。为防火墙、项目、标签等选择关联目标时会合并这两份清单。具体支持的关联操作仍受实例类型和区域限制。资源查询按页汇总，超过 100 页会返回错误，事件每次返回一页、每页最多 100 项。监控支持最近 1 至 168 小时的 CPU、网络、内存、负载与文件系统指标。

## 离线验证

运行 `php tests/DigitalOceanApiTest.php` 检查参数、请求路径、响应解包、分页及异常处理。安装 Composer 依赖并启用 `pdo_sqlite` 后，运行 `php tests/CloudIntegrationTest.php` 检查账户存储与访问控制。两项测试均使用模拟云端响应，无法验证实际团队配额、代理可达性、远端任务完成情况或真实账单。

安装 Playwright 和 Chromium 后，运行 `node tests/CloudNetworkBrowserTest.cjs` 检查防火墙和 DNS 表单的输入限制。浏览器请求均在本地拦截。
