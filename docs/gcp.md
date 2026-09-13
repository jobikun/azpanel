# GCP / Compute Engine

面板沿用 AWS 的「账户 → 虚拟机」入口，使用服务账号 JSON 密钥接入 GCP。每条账户记录管理该密钥 `project_id` 下的资源。

## 安装与接入

1. 更新项目代码，按现有方式安装 Composer 依赖；GCP 使用已有的 Guzzle，不需要额外安装 Google SDK。PHP 需启用 OpenSSL、mbstring，并保持服务器时间准确。
2. 在项目根目录执行 `php think migrate:run`，新增 `gcp_account` 表。升级前按现有部署流程备份数据库。
3. 在 GCP 项目启用计费及 Compute Engine API，创建服务账号并下载 JSON 密钥。
4. 在**项目级**向该服务账号授予 `roles/compute.instanceAdmin.v1`。该角色可管理实例、磁盘并读取网络配置；如已有更严格的自定义角色，可使用等价权限。新建虚拟机不附加服务账号。[官方 IAM 权限说明](https://docs.cloud.google.com/compute/docs/access/iam)
5. 打开「GCP 账户 → 添加账户」，填写名称，粘贴或选择 JSON，选择账户代理并保存。之后点击「验证 / 配额」检查认证和 Compute API 可用性。
6. 打开「GCP 虚拟机 → 创建虚拟机」，选择可用区、机型和已有子网，填写 SSH 公钥后创建。系统盘默认 20 GB，可调整。使用 `ssh 用户名@公网IPv4` 连接。

只有密钥格式在保存时验证，连接及实际操作权限由「验证 / 配额」和具体 API 请求验证；查询配额成功不保证创建权限、配额余量或区域容量。编辑时 JSON 留空保留原密钥，替换密钥必须属于同一项目。服务账号私钥按项目现有凭据存储方式保存在数据库中，不回填到页面；数据库备份和面板访问权限同样需要妥善管理。

## 已支持

- 账户添加、编辑、移除、代理绑定与项目/区域配额查询。
- 查询项目全部可用区的实例，处理分页并展示未能读取的区域提示。
- Linux x86 VPS 创建：Debian 12、Ubuntu 22.04/24.04，动态机型列表、Persistent Disk 类型与容量、已有子网、可选临时公网 IPv4、网络标记、备注、SSH 公钥和启动脚本。
- 开机、关机、强制重启和删除；跟踪云端操作任务，将异步失败显示在页面。
- 给已有网卡分配或更换临时公网 IPv4；显示实例已有 IPv6 地址。

## 常规 VPS 一键开机

在「GCP 虚拟机」列表或创建页面选择账户，点击「一键开机」，即可创建一台新 VPS。参数固定为 Debian 12、`e2-micro`、台湾 `asia-east1-b`、20 GB `pd-balanced` 系统盘、该区域的 `default` 子网和 Premium 临时公网 IPv4，实例名称自动生成。

登录用户名为 `root`，密码读取当前用户「个人资料 → 个性化设置 → 默认登录密码」（`vm_default_credentials`）。这不是面板登录密码，也不会采用浏览器提交的密码。未设置合规密码时会提示先设置，且不会提交云端创建请求。无需手动填写 SSH 公钥。

一键开机仍需要项目已有 `default` 子网、公网路由和允许 TCP 22 的防火墙规则。密码通过首次启动脚本设置，同时启用 root SSH 密码登录；操作任务完成只代表云端资源创建完成，SSH 还需等待首次启动脚本执行结束。脚本只传入随机盐的 SHA-512 crypt 散列，不传入明文密码；初始化成功后写入标记，后续重启不会覆盖你在系统内修改的密码。详情见 [GCP Linux 启动脚本](https://docs.cloud.google.com/compute/docs/instances/startup-scripts/linux)。

固定预设位于 `app/service/GcpInstanceConfig.php` 的 `quickPreset()`；个人资料中的镜像、区域、机型、默认脚本不参与一键开机。自定义创建仍采用原来的 SSH 公钥流程。

创建表单提供 E2、N1、N2、N2D、T2D、C2、C2D 系列，实际选项取决于所选可用区。ARM、GPU、Windows、Hyperdisk、Spot、批量创建、扩容、流量控制、Cloudflare DNS 自动化和 IPv6 分配/更换尚未接入。已有其他机型的实例仍可查询与执行基础生命周期操作。

## 网络与操作行为

- 使用当前项目所在区域的已有 VPC 子网，暂不创建网络、路由、防火墙或 Shared VPC。没有子网时先在 GCP 控制台创建；公网 SSH 需要默认公网路由，以及允许你的来源 IP 访问 TCP 22 的入站规则。网络标记只用于匹配已有规则，本身不会开放端口。
- SSH 使用实例 metadata 公钥，关闭实例 OS Login 并屏蔽项目级 SSH 密钥。如果组织策略强制 OS Login，此创建模式可能被拒绝，应在控制台按组织策略配置登录。启动脚本通过 `startup-script` metadata 传入，以 root 执行，每次启动都会运行。
- 云端任务提交后，页面每 3 秒查询一次，最多查询 40 次；超出等待窗口不会取消云端操作，应在实例列表刷新确认。网络超时后先确认实例状态再重试创建，避免重复资源。
- 更换 IPv4 会先解绑旧 access config，确认解绑完成后才分配新临时地址，保留原网络层级。它会中断公网连接，不保证一定拿到不同地址。解绑超时或后续分配失败时，刷新实例，待解绑完成后使用「分配 IPv4」恢复。[官方地址配置说明](https://docs.cloud.google.com/compute/docs/ip-addresses/configure-static-external-ip-address)
- 原静态 IP 只解绑、不释放。静态地址、保留磁盘等资源可能继续计费；实例删除按每个磁盘的 `autoDelete` 设置处理。移除面板账户不会删除云端资源。

## 开发验证

安装项目依赖后运行：

```sh
php tests/GcpTest.php
php tests/GcpIntegrationTest.php
php tests/AwsCredentialParserTest.php
node --check public/static/js/azpanel-gcp.js
```

GCP 测试使用运行时生成的虚构 RSA 密钥和 Guzzle 模拟响应，不连接云端。集成测试使用独立临时目录和 SQLite 内存数据库（需要 `pdo_sqlite`），验证迁移、账户保存、租户隔离、CSRF、HTTP 方法限制和真实模板渲染，不读取项目 `.env`。

真实项目还需验证 API 启用状态、IAM/组织策略、网络连通性及配额。接口基于 [Compute Engine REST API](https://docs.cloud.google.com/compute/docs/reference/rest/v1/instances) 和 [服务账号 OAuth 2.0](https://developers.google.com/identity/protocols/oauth2/service-account)。
