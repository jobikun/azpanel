# AWS EC2 创建实例

进入 `/user/server/aws/create`，或从 AWS 账户列表选择「创建实例」。请在计费确认框中核对账户、区域、数量和访问来源。首次使用建议先部署一台并检查登录和网络。

## 选择配置

- 每次可提交 1 至 10 台，名称用逗号分隔。实例的 `Name` 标签直接使用所填名称。备注仅保存在面板，标签每行填写一组 `键=值`，例如 `Environment=production`。
- 可选预设规格或手动输入 EC2 规格。服务端按发行方、区域、架构查找可用 EBS 镜像，在创建任何资源前检查根设备名和系统盘最小容量。可用区容量、账户开通情况和服务配额以 AWS 实际返回为准。
- 系统盘使用 [EBS gp3](https://docs.aws.amazon.com/ebs/latest/userguide/general-purpose.html)，面板支持 8 至 65,536 GiB。超出默认 3,000 IOPS、125 MiB/s 的性能会额外计费。默认请求加密，取消勾选时沿用账户和镜像的加密策略。若选择保留系统盘，实例终止后仍需单独管理和付费。
- 推荐填写该区域已存在的 [EC2 密钥对](https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/ec2-key-pairs.html)名称。私钥保留在本地，Windows 需使用 RSA 密钥对并在 AWS 控制台解密管理员密码。Linux 可选个人资料默认密码或另设密码，这两种模式会请求开启 root 密码登录。登录依赖镜像中的 SSH 和初始化服务配置。Ubuntu 24.04 若启用了 [ssh.socket](https://discourse.ubuntu.com/t/sshd-now-uses-socket-based-activation-ubuntu-22-10-and-later/30189)，初始化脚本先检查 SSH 配置，重载 systemd 并重启套接字，随后重载活动中的 SSH 服务。常规 SSH 服务沿用服务重载方式。
- 登录来源填写固定的 IPv4 地址或网段。例如 `192.0.2.10/32` 是示例，需换成自己的实际出口地址。新建安全组只向该来源开放 SSH 或 RDP。勾选 HTTP 或 HTTPS 会额外向公网开放对应端口。
- 单栈使用默认 VPC，公网 IPv4 分配遵循默认子网设置。每批双栈实例共用一个新建的 VPC、子网、互联网网关、路由和安全组，位于同一可用区，修改安全组会影响同批实例。需要网络隔离时请分批创建。启动时请求公网 IPv4 和 IPv6，自动分配的公网 IPv4 可能在停机后变化。每个新批次都需要可用 VPC 配额。
- 可选终止保护、详细监控和强制使用 IMDSv2。请确认应用兼容 IMDSv2。详细监控可能额外计费。启用保护后，先解除保护再终止实例。
- Linux Bash 脚本由 root 执行，连同面板生成的初始化配置共用 [16 KiB 用户数据限制](https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/user-data.html)。拥有相应权限的主体可以读取用户数据，请勿写入长期密钥或密码。

## 授权和结果核对

基础操作包含 `DescribeImages`、`CreateSecurityGroup`、`AuthorizeSecurityGroupIngress`、[`RunInstances`](https://docs.aws.amazon.com/AWSEC2/latest/APIReference/API_RunInstances.html)、`CreateTags` 和 `DescribeInstances`。使用密钥对时还需要 `DescribeKeyPairs`。双栈网络、加密磁盘等可能需要额外的 VPC 或 KMS 权限。

提交成功表示 AWS 已返回实例 ID。请检查实例状态、系统检查、磁盘加密及实际登录结果。批量任务遇错会中止，云端可能已经存在部分实例和网络资源。超时或失败后请先核对 EC2、EBS、VPC、网关和安全组，再决定是否重试。首次启动请求发出前失败或 AWS 明确拒绝首次启动时，面板尝试按[资源依赖顺序](https://docs.aws.amazon.com/vpc/latest/userguide/delete-vpc.html)回收本次创建的未使用网络。执行身份需按实际资源拥有 `DeleteSecurityGroup`、`DeleteSubnet`、`DetachInternetGateway`、`DeleteInternetGateway` 和 `DeleteVpc` 权限。

一旦已有实例提交成功或启动结果不确定，面板保留该批次网络。网络创建超时且尚未返回 ID 时，仍可能留下未记录的资源。终止最后一台实例后，也需在 AWS 核实并清理不再需要的网络和磁盘。

自定义脚本向 `POST /user/server/aws` 提交表单时，需附带当前登录会话的 `X-Cloud-Csrf` 请求头、管理来源、登录方式和带连字符的小写 UUID（`task_uuid`）。使用同一个 UUID 轮询 `GET /user/progress/:uuid`。进度查询失败时请等待创建请求返回，勿重复提交。页面不会将已保存的默认密码和代理密码回填给浏览器。

## 离线测试

执行 `php tests/AwsLaunchOptionsTest.php` 和 `php tests/AwsNetworkTest.php`。测试使用 AWS SDK MockHandler 验证请求，不会连接真实云账户，无法验证实际账单、网络可用性或镜像启动。

如本地已安装 Node.js、Playwright 和 Chromium，可运行 `node tests/AwsCreateBrowserTest.cjs`。使用已安装的 Google Chrome 时，执行 `CHROME_CHANNEL=chrome node tests/AwsCreateBrowserTest.cjs`。测试拦截页面请求，以本地模板及模拟响应检查代理字段、会话请求头、原生和备用 UUID 生成、进度轮询、架构筛选、双栈提示、手动复制地址与主网卡 IPv6 选择。

## EC2 实例管理

在 `/user/server/aws` 选择已启用的账户和区域。列表按区域分页读取并同步本地缓存。搜索会匹配实例名称、ID、IP、标签等字段，导出仅包括当前筛选结果，不导出密钥。勾选多台后可启动、停止、重启或终止。终止单台要输入实例 ID，批量终止需要输入页面显示的英文确认短语及台数。

- 点击名称查看实例、网卡、卷、标签和安全组。更名使用 [CreateTags](https://docs.aws.amazon.com/AWSEC2/latest/APIReference/API_CreateTags.html) 更新 Name 标签。
- 修改规格前请先停止实例，等待列表状态变为「已停止」。面板按实例实际架构过滤目标规格，包含 A1 等 ARM 机型，提交前会再次检查架构。变更前还要核对 [AWS 规格变更限制](https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/resize-limitations.html)，包括驱动程序、虚拟化类型和可用区支持。规格和终止保护使用 [ModifyInstanceAttribute](https://docs.aws.amazon.com/AWSEC2/latest/APIReference/API_ModifyInstanceAttribute.html)，详细监控使用 [MonitorInstances](https://docs.aws.amazon.com/AWSEC2/latest/APIReference/API_MonitorInstances.html) 和 UnmonitorInstances。请为调用身份授予相应权限。
- 「增加 IPv4」向主网卡申请辅助私有地址并关联新弹性 IP，系统内可能还需配置辅助地址。「更换 IPv4」会更改主地址。按 AWS 的 [AssociateAddress 规则](https://docs.aws.amazon.com/AWSEC2/latest/APIReference/API_AssociateAddress.html)，新弹性 IP 绑定时原地址自动解除关联。面板保留 `AllowReassociation=false`，防止将其他资源正在使用的新地址抢占过来。提交前复查目标，成功后核对新地址、网卡、私有 IP 和关联 ID，再尝试释放已闲置的旧地址。需要 DescribeAddresses、AllocateAddress、AssociateAddress、ReleaseAddress 等权限。辅助地址还需要 AssignPrivateIpAddresses 和 UnassignPrivateIpAddresses。
- 面板和内部 DNS 换 IP 接口都不会在配额不足时自动清理其他未关联 EIP。达到配额时会中止本次换 IP，请先确认哪些地址可以释放。内部 `stop_start` 方式也需要 `DescribeAddresses` 权限，主网卡已关联 EIP 时拒绝停机。
- 「增加 IPv6」和「更换 IPv6」只操作运行中实例的主网卡。增加地址可能修改既有 VPC、子网和默认 IPv6 路由，请先确认这些网络的共享范围和公网访问策略。更换时先[分配新地址](https://docs.aws.amazon.com/AWSEC2/latest/APIReference/API_AssignIpv6Addresses.html)并复查绑定，再[解绑所选旧地址](https://docs.aws.amazon.com/AWSEC2/latest/APIReference/API_UnassignIpv6Addresses.html)，因此需要至少一个额外的 IPv6 地址名额。AWS 标记为[主 IPv6](https://docs.aws.amazon.com/AWSEC2/latest/APIReference/API_InstanceIpv6Address.html)的地址无法解绑。主网卡有多个 IPv6 时，请从实时列表或缓存列表明确选择原地址，接口参数为 `expected_ipv6`。变更结果不确定时请先刷新并核对主网卡上的新旧地址。
- 「释放闲置 IP」针对所选账户的整个区域。提交前必须输入区域代码，不能保证能找回同一地址。面板先通过 [DescribeAddresses](https://docs.aws.amazon.com/AWSEC2/latest/APIReference/API_DescribeAddresses.html) 获取列表，再逐一复查并[释放](https://docs.aws.amazon.com/AWSEC2/latest/APIReference/API_ReleaseAddress.html)空闲地址。云端查询和释放分两次请求执行，请避免在操作期间通过其他客户端并发更改 IP。网络中断或状态不明时，请先核实绑定关系、未关联的弹性 IP 和实际账单。
- 账户配额检查支持自选区域。有任一区域返回数值配额即可通过面板的配额检查。没有读配额的权限时请先检查 IAM 配置。账户状态不能代表所有区域都可部署。原有账户如果被错误停用，请检查所选区域后刷新配额。
- 实例配置使用 `POST /user/server/aws/configure/:id`。管理和创建页面均使用会话头 `X-Cloud-Csrf`。离线验证可运行 `php tests/VmManagementTest.php` 和 `php tests/Ec2AddressTest.php`。
