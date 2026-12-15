# Azure 虚拟机

从「Microsoft Azure → 创建实例」或 `/user/server/azure/create` 进入。先在账户管理同步订阅，创建页只列出当前用户可用的 Enabled 订阅。所选服务主体需要在目标订阅中读取 SKU、注册相关资源提供程序，以及创建资源组、网络和虚拟机的权限。

## 创建前核对

1. 输入名称，批量创建时用英文逗号分隔多个名称。面板按 `名称_group` 确定每台虚拟机的资源组，可以复用同地区的资源组及兼容的网络、子网和安全组。若同名网卡或公网 IP 已存在，面板会停止创建，避免把已有资源设置为随虚拟机删除。批量名称不能重复，填备注时请与名称一一对应。
2. 先选镜像再选规格。可从常用规格切换到全部兼容 x64 规格。面板使用[资源 SKU 接口](https://learn.microsoft.com/en-us/rest/api/compute/resource-skus/list?view=rest-compute-2025-04-01)按区域、订阅限制与镜像代系筛选。当前按[区域部署](https://learn.microsoft.com/en-us/azure/reliability/reliability-virtual-machines)，不指定可用区。仅部分可用区受限时，规格列表标出受限区。区域受限时隐藏该规格。如果 Azure 列出的该区域所有可用区均受限，面板也会保守地排除该规格。部分区域可能缺少选定的镜像版本或容量，具体以 Azure 返回结果为准。
3. 系统盘支持 Azure 默认、标准 HDD、标准 SSD 和高级 SSD。高级 SSD 需要规格支持 Premium I/O。主机缓存可选择默认、只读、读写或关闭。可启用[托管启动诊断](https://learn.microsoft.com/en-us/azure/virtual-machines/boot-diagnostics)，在 Azure 查看启动输出和屏幕截图。
4. 选择个人默认密码、自定义密码或 Linux SSH 公钥。默认密码由服务端读取。选择 SSH 时会关闭密码认证。Windows 需要密码，不能使用 Linux 初始化脚本。脚本与第三方安装参数将经 customData 传送到主机，勿填写长期凭据。
5. [网络安全组](https://learn.microsoft.com/en-us/azure/templates/microsoft.network/2025-05-01/networksecuritygroups)默认只添加 Linux SSH 22 或 Windows RDP 3389 的入站规则。请填写自己的管理来源 IPv4 或网段，留空会阻止提交。显式输入 `*` 将允许所有来源。可额外向公网开放 HTTPS、HTTP 与 HTTPS，或最多 20 个自定义 TCP 端口。选择关闭公网入站时，仅保留 Azure 的默认规则，仍会创建公网 IP。请事先确认其他登录渠道。同名安全组的自定义规则不一致时会停止创建，避免覆盖原策略。
6. [虚拟机标签](https://learn.microsoft.com/en-us/azure/azure-resource-manager/management/tag-resources)每行一条 `名称=值`，不区分名称大小写，最多 50 条。当前标签仅作用于虚拟机，不会同步到资源组、网络与磁盘。

## 费用和重试

「查询单价」使用 [Azure 零售价格 API](https://learn.microsoft.com/en-us/rest/api/cost-management/retail-prices/azure-retail-prices) 的按需计算小时单价，按台数和 730 小时估算。面板按区域、规格、操作系统和生效时间核对美元主计量表，排除预留、Spot、低优先级与包含附加许可的报价。数据不完整或存在冲突时不显示估价。磁盘、公网 IP、流量、税费等另计。实际价格以订阅账单为准。

账户页的「预估费用」只汇总当前用户已同步到该账户的现有实例。计算费按系统盘存续时长和内置规格价格估算，出向流量按监控返回的 `Network Out Total` 和每 GB 0.08 美元估算。结果没有扣除停机时间和优惠，监控保留期及权限也可能影响数据覆盖。系统盘元数据使用[托管磁盘 API](https://learn.microsoft.com/en-us/rest/api/compute/disks/get?view=rest-compute-2025-11-01)。[配额查询](https://learn.microsoft.com/en-us/rest/api/reserved-vm-instances/quota/list?view=rest-reserved-vm-instances-2022-11-01)只接受面板地区列表中的区域和已同步的有效订阅 ID。

面板会检查每台虚拟机的运行状态。创建过程可能部分成功。出现超时、部署失败或网络中断时，**先在 Azure 核对各资源组和活动日志，再同步实例列表**。已创建的资源可能继续计费，不会自动回滚。运行中只表示实例已启动，不代表系统初始化脚本已经成功执行。

## 授权、监控与变更

- 订阅刷新按绑定的订阅 ID 查找状态。面板根据 [Microsoft Entra 令牌有效期](https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-client-creds-grant-flow)决定缓存策略，缓存最多 50 分钟，有效期不足 51 分钟的令牌只用一次。订阅读取收到 401 时，清除对应缓存并更新授权，最多重试一次。认证失败或未找到绑定订阅时，保留上次订阅状态。旧版本误标为 Invalid 的账户需要单独刷新。
- [Azure Monitor 指标](https://learn.microsoft.com/en-us/azure/azure-monitor/reference/supported-metrics/microsoft-compute-virtualmachines-metrics)按聚合方式分开读取。网络取合计，CPU 和可用内存取平均值，只为可突增的 B 系列读取 CPU 积分。流量控制缺少任一方向数据时跳过本轮，写入日志。历史记录使用原有字段，`u` 对应入向，`d` 对应出向。
- [调整规格](https://learn.microsoft.com/en-us/rest/api/compute/virtual-machines/update?view=rest-compute-2025-04-01)可能重启实例。[扩容托管系统盘](https://learn.microsoft.com/en-us/rest/api/compute/disks/update?view=rest-compute-2025-04-01)前，面板核对云端实例标识、系统盘挂载关系和实际大小，按需解除分配，扩容前再次校验。**扩容不可缩回，可能增加费用。** 扩容后仅尝试恢复原来正在运行的实例，已关机的实例保持解除分配。请自行核对系统内分区、文件系统容量、动态公网地址和账单。变配或扩容返回已接受后，面板回读资源，确认成功和目标值后才记录变更。超时或失败请先到 Azure 核实，再同步清单。

## 本地验证

执行 `node tests/AzurePollingTest.cjs` 可模拟换 IP、增 IP、扩容三条路径的完成、网络错误和页面退出，检查轮询和进行中的请求是否清理。安装 Composer 依赖并启用 pdo_sqlite 后执行 `php tests/AzureAccountTest.php` 和 `php tests/AzureVmOptionsTest.php`。测试使用 SQLite 内存数据库和 Guzzle 模拟响应，核对账户隔离、令牌失效恢复、异常区域拦截、可用区限制、监控与费用、扩容和变配的云端回读、[虚拟机创建请求](https://learn.microsoft.com/en-us/rest/api/compute/virtual-machines/create-or-update?view=rest-compute-2025-04-01)、双栈网卡与 IP 删除策略、资源冲突、安全组请求和 SKU 翻页，不使用真实订阅。创建请求需要当前会话的 `X-Cloud-Csrf` 请求头。

## 实例列表和删除范围

`/user/server/azure` 默认展示本地清单。选定账户后，「同步实例」会在云端和本地之间核对新增及移除记录。已有实例的电源状态需要单独刷新，可以批量操作。导出只包含筛选后的清单。管理详情提供原有磁盘和规格设置、流量控制及监控入口。

- 「关机」和「释放计算资源」分别请求 Power Off 和 Deallocate。关机后仍可能收取计算费。解除分配会停止计算计费，保留的其他资源可能继续计费，参见 [Azure 虚拟机状态和计费](https://learn.microsoft.com/en-us/azure/virtual-machines/states-billing)。
- 「移出列表」仅删除本地记录。「删除虚拟机」需要再次输入名称，服务端核对当前用户、订阅资源路径和云端 vmId，通过[单台虚拟机删除接口](https://learn.microsoft.com/en-us/rest/api/compute/virtual-machines/delete?view=rest-compute-2025-04-01)提交请求。关联资源按 Azure 删除策略处理，提交后请核对实际状态。
- **新建实例的系统盘、专用网卡和公网 IPv4、IPv6 默认一并删除。** 面板按[微软的关联资源删除说明](https://learn.microsoft.com/en-us/azure/virtual-machines/delete)在创建虚拟机时设置系统盘和网卡的 `deleteOption`，在网卡各 IP 配置的 `publicIPAddress.properties` 中设置公网 IP 的 `deleteOption`。新增或更换的公网 IP 随网卡删除，旧网卡若与虚拟机分离，公网 IP 仍可能保留。删除前请备份要保留的数据，并在 Azure 中核对当前策略。
- **升级不会追溯修改旧实例的删除策略。** 已有实例、外部创建的资源和后续修改过的资源，均以云端当前设置为准。删除虚拟机后请在 Azure 核对托管磁盘、网卡及公网 IP 清单，尤其是未挂载的磁盘和未绑定的 Standard IP。保留的资源可能继续计费。请先核实归属和用途，再处理单项资源。单台 VM 删除流程不会主动删除共享网络、安全组或整组资源。
- 资源组名称按[微软命名规则](https://learn.microsoft.com/en-us/azure/azure-resource-manager/management/resource-name-rules#microsoftresources)支持 1 至 90 个 Unicode 字母、十进制数字、下划线、连字符、句点和圆括号，不能以句点结尾。斜杠是路径分隔符，不允许出现在名称中。
- **删除资源组会删除该组内的所有资源。** 只能在单独的资源组页面操作，并再次输入完整组名。公有 IP 变更不会为既有网卡额外创建放行所有入站流量的规则。
- 「检查 IPv4」仅接受当前用户 Azure 清单中的公网 IPv4。确认后，面板将所选地址发往第三方检查服务。账户编辑页默认不返回密码。明确选择复制 API 参数并确认后，页面才会请求该账户的已保存凭据。请勿将凭据粘贴到审核材料中。
- 管理接口使用会话头 `X-Cloud-Csrf`。可运行 `php tests/VmManagementTest.php` 核对隔离、删除目标和 API 请求。
