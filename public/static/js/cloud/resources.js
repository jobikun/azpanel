import {isDO, esc, icon, btn, link, nameOf, region, stamp, status, form, table, toast, facts,
    loading, failure, inspect} from './ui.js?v=20261215-2';

const idOf = r => r?.ip ?? r?.address ?? r?.id ?? r?.name;
const label = isDO ? 'name' : 'label';
const size = isDO ? 'size_gigabytes' : 'size';
const money = v => v == null ? '—' : '$' + esc(v);
const text = v => esc(v ?? '—');
const details = ['详情',()=>link('info','查看')];
const nameCol = ['名称',r=>`<b>${esc(nameOf(r))}</b>`];
const locationCol = ['区域',r=>text(region(r))];
const timestamp = ['创建时间',r=>stamp(r.created_at || r.created)];
const statusCol = ['状态',r=>status(r.status)];
const attached = r => r.droplet_ids?.[0] || r.linode_id;
const verbs = {
    create_volume:'创建卷',attach_volume:'挂载',detach_volume:'卸载',resize_volume:'扩容',clone_volume:'克隆',snapshot_volume:'创建快照',delete_volume:'删除',
    delete_snapshot:'删除快照',delete_image:'删除镜像',create_key:'添加公钥',delete_key:'移除',
    create_vpc:'创建 VPC',delete_vpc:'删除',create_subnet:'创建子网',delete_subnet:'删除',
    create_ip:'预留 IP',assign_ip:'分配',unassign_ip:'解绑',delete_ip:'释放',update_rdns:'反向解析',
    create_domain:'添加域名',delete_domain:'删除',create_record:'添加记录',update_record:'编辑',delete_record:'删除',
    attach_firewall:'关联',detach_firewall:'解绑',delete_firewall:'删除',enable_firewall:'启用',disable_firewall:'停用',
    create_project:'创建项目',assign_project:'分配实例',delete_project:'删除',create_tag:'新建标签',attach_tag:'绑定实例',detach_tag:'解绑实例',delete_tag:'删除',
    rules:'编辑规则',devices:'已关联设备',subnets:'子网',vpc_members:'成员',records:'解析记录',project_resources:'项目资源',invoice_items:'明细',info:'详情'
};
const destructive = op=>/^(delete|detach|disable|unassign)_/.test(op);
function actions(...ops) {
    return ['操作',row=>'<div class="cf-links">'+ops.map(op=>typeof op==='function'?op(row):op).filter(Boolean)
        .map(op=>link(op,verbs[op],destructive(op)?'danger':'')).join('')+'</div>'];
}
const columns = {
    volumes:[nameCol,locationCol,['容量',r=>text(r[size])+' GB'],['挂载目标',r=>attached(r)?'#'+esc(attached(r)):'未挂载'],
        actions('info',r=>attached(r)?'detach_volume':'attach_volume','resize_volume',isDO?'snapshot_volume':'clone_volume',r=>!attached(r)&&'delete_volume')],
    snapshots:[nameCol, ['来源',r=>text(r.resource_type || r.type)],['大小', r=>text(r.size_gigabytes ?? r.size)+(isDO?' GB':' MB')], timestamp, actions('info',isDO?'delete_snapshot':'delete_image')],
    keys:[nameCol,['指纹或公钥',r=>`<span class="short-key">${text(r.fingerprint || r.ssh_key)}</span>`],['ID',r=>text(r.id)],actions('info','delete_key')],
    vpcs:[nameCol,locationCol,isDO?['IP 地址段',r=>text(r.ip_range)]:['子网数',r=>text(r.subnets?.length)],['说明',r=>text(r.description)],
        actions('info',isDO?'vpc_members':'subnets',r=>!r.default&&'delete_vpc')],
    subnets:[nameCol,['ID',r=>text(r.id)],['IPv4 网段',r=>text(r.ipv4)],actions('info','delete_subnet')],
    vpc_members:[['资源标识',r=>text(r.urn)],['名称',r=>text(r.name)],['接入时间',r=>stamp(r.created_at)],details],
    ips:[['IP 地址',r=>text(idOf(r))],locationCol,['实例',r=>text(r.droplet?.name ?? r.linode_id ?? '未绑定')],
        ...(!isDO?[['反向解析',r=>text(r.rdns)]]:[]),
        isDO ? actions('info',r=>r.droplet?'unassign_ip':'assign_ip',r=>!r.droplet&&'delete_ip') : actions('info','update_rdns')],
    firewalls:[nameCol,statusCol,['入站 / 出站',r=>text(r.inbound_rules?.length ?? r.rules?.inbound?.length)+' / '+text(r.outbound_rules?.length ?? r.rules?.outbound?.length)],
        actions('rules','devices','attach_firewall',isDO?null:r=>r.status==='enabled'?'disable_firewall':'enable_firewall','delete_firewall')],
    devices:[['实例或设备',r=>esc(r.entity?.label ?? r.label ?? r.id)],['类型',r=>text(r.entity?.type ?? 'Droplet')],['ID',r=>text(r.entity?.id ?? r.id)],actions('detach_firewall')],
    domains:[['域名',r=>link('records',r.domain || r.name)],['TTL（秒）',r=>text(r.ttl ?? r.ttl_sec)],...(!isDO?[statusCol]:[]),actions('records','delete_domain')],
    records:[['类型',r=>text(r.type)],['主机记录',r=>esc(r.name || '@')],['记录值',r=>`<span class="wrap-text">${text(r.data ?? r.target)}</span>`],['TTL',r=>text(r.ttl ?? r.ttl_sec)],actions('info','update_record','delete_record')],
    projects:[nameCol,['环境',r=>text(r.environment)],['用途',r=>text(r.purpose)],actions('project_resources','assign_project',r=>!r.is_default&&'delete_project')],
    project_resources:[['资源',r=>text(r.urn)],['加入时间',r=>stamp(r.assigned_at)],details],
    tags:[nameCol,['资源数',r=>text(r.resources?.count)],['实例数',r=>text(r.resources?.droplets?.count)],actions('attach_tag','detach_tag','delete_tag')],
    events:[['操作',r=>text(r.action || r.type)],['资源',r=>text(r.entity?.label || r.resource_type || r.resource_id)],statusCol,
        ['时间',r=>stamp(r.created || r.started_at)],['进度',r=>r.percent_complete!=null?esc(r.percent_complete)+'%':stamp(r.finished_at)],details],
    billing:[['账单日期',r=>stamp(r.date)],['项目',r=>text(r.description || r.label)],['金额',r=>money(r.amount ?? r.total)],isDO ? details : actions('invoice_items')],
    invoice_items:[['项目',r=>text(r.label)],['数量',r=>text(r.quantity)],['单价',r=>money(r.unit_price)],['金额',r=>money(r.amount)],details]
};
const createFor = {volumes:'create_volume',vpcs:'create_vpc',firewalls:'firewall',domains:'create_domain',keys:'create_key',
    ips:isDO?'create_ip':null,projects:'create_project',tags:'create_tag',subnets:'create_subnet',records:'create_record'};
const childTabs = new Set(['devices','vpc_members','subnets','project_resources','invoice_items','records']);
const hints = {
    snapshots:isDO?'在实例的「备份与快照」或块存储列表中创建快照。':'在实例的「磁盘」页创建私有镜像。实例快照可在「备份与快照」中管理。',
    ips:isDO?'保留 IP 可在同一区域内重新分配。闲置 IP 可能产生费用。':'可在实例的「设置」中为其分配 IPv4 地址。',
    events:'最近 100 条云端事件。异步任务完成后，请刷新相关资源确认结果。',
    keys:'只添加 OpenSSH 格式的公钥。请妥善保管私钥，切勿上传。'
};
async function billing(ctx,el) {
    const [account,balance] = await Promise.allSettled([ctx.query('account'),ctx.query(isDO?'billing':'transfer')]);
    const a=account.value, b=balance.value;
    const items = isDO ? [
        ['团队',a?.team?.name || a?.email],['账户余额 (USD)',b?.account_balance],
        ['本月用量 (USD)',b?.month_to_date_usage],['本月余额 (USD)',b?.month_to_date_balance],
        ['实例上限',a?.droplet_limit],['更新时间',stamp(b?.generated_at)]
    ] : [
        ['账户余额 (USD)',a?.balance],['未出账 (USD)',a?.balance_uninvoiced],['已用流量 (GB)',b?.used],
        ['流量额度 (GB)',b?.quota],['超额流量 (GB)',b?.billable],['账户邮箱',a?.email]
    ];
    el.innerHTML = `<div class="box cf-detail"><div class="box-title"><h2>账户与用量</h2></div>${facts(items)}</div>` +
        [account,balance].filter(r=>r.status==='rejected').map(r=>`<p class="cf-msg warn">${esc(r.reason.message)}</p>`).join('');
}

export async function renderResources(ctx,tab,heading,parent) {
    if (tab==='services') return services(ctx);
    const {el,query}=ctx;
    const create = createFor[tab];
    const back = parent ? `<div class="actions child-head">${btn('back','返回','arrow-left')}<h2>${esc(nameOf(parent))}</h2></div>` : '';
    el.innerHTML = back + (tab==='billing'?'<div class="bill-overview"></div>':'')+
        (hints[tab]?`<p class="cf-note">${icon('circle-help')}${esc(hints[tab])}</p>`:'')+'<div class="resource-list"></div>';
    if (parent) el.querySelector('[data-act=back]').onclick=ctx.reload;
    if (tab==='billing') billing(ctx,el.querySelector('.bill-overview'));
    const target=el.querySelector('.resource-list');
    const refresh=()=>renderResources(ctx,tab,heading,parent);
    loading(target);
    try {
        let rows;
        if (tab==='devices') rows = isDO ? (parent.droplet_ids || []).map(id=>({id})) : await query('firewall_devices',{id:parent.id});
        else if (tab==='records') rows=await query(tab,{domain_id:idOf(parent)});
        else if (tab==='billing' && isDO) rows=await query('billing_history');
        else rows=await query(tab,parent?{id:parent.id}:{});
        table(target,{rows, columns:columns[tab], heading,search:'筛选当前列表',
            empty:'暂无'+heading,tools:create ? btn(create,verbs[create] || '创建防火墙','plus','primary'):'',
            async onAction(op,row) {
                if (op==='info') return inspect(heading+'详情',row);
                if (childTabs.has(op)) return renderResources(ctx,op,verbs[op],row);
                if (op==='rules' || op==='firewall') {
                    return (await import('../cloud-firewall.js?v=20261215-2')).renderFirewall(ctx,row||null);
                }
                const ok=await edit(ctx,op,row,parent);
                if (ok && target.isConnected) {
                    toast(verbs[op]+'请求已提交');
                    if (tab==='devices' && isDO) ctx.reload();
                    else await refresh();
                }
            }
        });
    } catch (error) { failure(target,error.message,refresh); }
}

const field = (key,label,placeholder='',optional=false) => ({key,label,placeholder,optional});
const number = (key,label,value,min=0) => ({key,label,value,min,type:'number'});
const select = (key,label,options,value) => ({key,label,options,value});
function records(r={}) {
    const types=['A','AAAA','CNAME','MX','NS','TXT','SRV','CAA',...(isDO?[]:['PTR'])];
    const data=isDO?'data':'target', ttl=isDO?'ttl':'ttl_sec';
    const fields = [
        select('type','类型',r.type?[r.type]:types,r.type),
        {key:'name',label:'主机记录',value:r.name || '@',help:'根域名填写 @'},
        {key:data,label:'记录值',value:r[data],type:'textarea'},
        {...number(ttl,'TTL（秒）',r[ttl]??300,isDO?30:0),optional:!isDO,
            help:isDO?'至少 30 秒':r.type?'留空保留原值':'留空使用 300 秒'},
        number('priority','优先级',r.priority??10),number('port','端口',r.port??443),number('weight','权重',r.weight??0),
        select('tag','CAA 标签',['issue','issuewild','iodef'],r.tag),
        ...(isDO?[number('flags','CAA flags',r.flags??0)]:[{key:'service',label:'服务名',value:r.service},{key:'protocol',label:'协议',value:r.protocol}])
    ];
    function setup(form) {
        const type=form.elements.namedItem('type');
        function sync() {
            const srv=type.value==='SRV', caa=type.value==='CAA';
            for(const [key,show] of Object.entries({name:isDO||!srv,priority:srv||type.value==='MX',port:srv,weight:srv,tag:caa,flags:caa,service:srv,protocol:srv})) {
                const input=form.elements.namedItem(key);
                if (input) { input.disabled=!show; input.closest('label').hidden=!show; }
            }
        }
        type.onchange=sync;
        sync();
    }
    return {fields,setup};
}
async function edit(ctx,op,row,parent) {
    const {query,mutate}=ctx;
    const base=row?{id:idOf(row)}:{};
    const name=field(label,'名称'), desc=field('description','说明','',true);
    const fields=[];
    let setup;
    const instances = new Map();
    const regionField=async()=>select('region','区域',(await query('regions')).filter(r=>r.available!==false).map(r=>[r.slug||r.id,(r.name||r.label||r.id)+' · '+(r.slug||r.id)]));
    const instanceField=async(zone)=>{
        // DigitalOcean lists CPU and GPU Droplets in separate result sets.
        const [cpu,gpu] = await Promise.allSettled([query('instances'),isDO?query('instances',{type:'gpus'}):[]]);
        const options = [['','请选择目标实例']];
        for (const result of [cpu,gpu]) {
            for (const item of result.value || []) {
                const key = String(item.id);
                if ((zone && region(item)!==zone) || instances.has(key)) continue;
                instances.set(key,item);
                options.push([key,nameOf(item)+' · '+region(item)+' · #'+key+(result===gpu?' · GPU':'')]);
            }
        }
        if (!instances.size) throw cpu.reason || gpu.reason || new Error('当前账户或所选区域没有可用实例');
        return {...select('instance_id','实例',options),help:cpu.reason?.message || gpu.reason?.message};
    };
    switch(op) {
        case 'create_volume':
            fields.push(name,await regionField(),number(size,'容量 (GB)',10,isDO?1:10));
            if (isDO) fields.push({...select('filesystem_type','文件系统',[['','不格式化'],'ext4','xfs']),optional:true},desc);
            break;
        case 'resize_volume':
            base.region=region(row);
            fields.push(number(size,'扩容后容量 (GB)',Number(row[size])+1,Number(row[size])+1)); break;
        case 'attach_volume':
            base.region=region(row);
            fields.push(await instanceField(base.region)); break;
        case 'detach_volume':
            base.region=region(row); base.instance_id=attached(row); break;
        case 'clone_volume':case 'snapshot_volume':case 'create_tag':
            fields.push(name); break;
        case 'create_key':
            fields.push(name,{key:isDO?'public_key':'ssh_key',type:'textarea',label:'SSH 公钥',placeholder:'ssh-ed25519 AAAA…'}); break;
        case 'create_vpc':
            fields.push(name,await regionField(),desc);
            if (isDO) fields.push(field('ip_range','IPv4 地址段','10.20.0.0/16',true));
            break;
        case 'create_subnet':
            base.id=parent.id;
            fields.push(name,field('ipv4','IPv4 地址段','10.30.0.0/24'));break;
        case 'delete_subnet': base.id=parent.id; base.subnet_id=row.id;break;
        case 'create_ip': fields.push(await regionField());break;
        case 'assign_ip': fields.push(await instanceField(region(row)));break;
        case 'update_rdns':
            fields.push({key:'rdns',label:'反向解析主机名',value:row.rdns,optional:true,help:'留空重置为默认值'});break;
        case 'create_domain':
            fields.push(field(isDO?'name':'domain','域名','example.com'), isDO?field('ip_address','IPv4 地址','',true):{key:'soa_email',label:'SOA 管理邮箱',type:'email',value:ctx.account.email});break;
        case 'delete_record':case 'update_record':case 'create_record': {
            base.domain_id=idOf(parent);
            if (op!=='delete_record') {
                const record=records(row);
                fields.push(...record.fields);
                setup=record.setup;
            }
            break;
        }
        case 'attach_firewall':
            fields.push(await instanceField());
            if (!isDO) {
                fields.push(select('interface_id','关联网络接口',[]));
                setup = node => {
                    const instance = node.elements.namedItem('instance_id');
                    const nic = node.elements.namedItem('interface_id');
                    let revision = 0;
                    instance.onchange = async () => {
                        const current = ++revision;
                        const vm = instances.get(instance.value);
                        nic.disabled = nic.closest('label').hidden = vm?.interface_generation !== 'linode';
                        if (nic.disabled) return;
                        // Leave a required, empty selection until a valid interface is explicitly chosen.
                        nic.replaceChildren(new Option('正在读取网络接口…',''));
                        try {
                            const interfaces = await query('interfaces',{id:vm.id});
                            if (revision!==current) return;
                            const supported = interfaces.filter(item=>item.public || item.vpc);
                            nic.replaceChildren(new Option(supported.length?'请选择要保护的接口':'没有可关联的公网或 VPC 接口',''),
                                ...supported.map(item=>new Option((item.public?'公网':'VPC')+' · #'+item.id+' · '+(item.mac_address || ''),item.id)));
                        } catch (error) {
                            if (revision===current) nic.replaceChildren(new Option(error.message,''));
                        }
                    };
                    instance.onchange();
                };
            }
            break;
        case 'detach_firewall':
            base.id=parent.id;
            base[isDO?'instance_id':'device_id']=row.id; break;
        case 'create_project':
            fields.push(name,field('purpose','用途','Web Application'),select('environment','环境',['Development','Staging','Production']),desc);
            break;
        case 'assign_project': fields.push(await instanceField());break;
        case 'attach_tag':case 'detach_tag':
            base.name=row.name; fields.push(await instanceField()); break;
    }
    const notes = {
        detach_volume:'请先在操作系统内卸载文件系统，以免数据损坏。',
        resize_volume:'扩容不可逆，将增加费用。完成后还需扩展文件系统。',
        delete_domain:'删除后该域名下所有 DNS 记录都会丢失。',
        delete_key:'从云账户移除公钥不会撤销已有实例的访问权限。',
        delete_ip:'释放后无法保证能再次申请原地址。',
        create_ip:'未绑定实例的保留 IP 可能产生费用。',
        assign_project:'此操作会将所选实例移入该项目。'
    };
    if (!ctx.el.isConnected) return false;
    const subject = [ctx.account.label,parent && nameOf(parent),row && nameOf(row)].filter(Boolean).join(' / ');
    const note = notes[op] || (op.startsWith('delete_')?'这项云端删除操作不可撤销。':destructive(op)?'此操作可能影响网络连通性，请确认。':/volume/.test(op)?'此操作可能产生费用，以服务商账单为准。':'');
    return form({title:verbs[op],fields,setup,confirmText:'确认'+verbs[op],danger:destructive(op),
        message:subject+(note?'\n'+note:''),
        submit:params=>{
            if (op==='attach_firewall' && params.interface_id) delete params.instance_id;
            return mutate(op,{...base,...params});
        }
    });
}

function services(ctx) {
    const catalog = {
        databases:['托管数据库','database',[
            ['引擎',r=>esc([r.engine,r.version].filter(Boolean).join(' '))],['规格',r=>text(r.type || r.size)],
            ['节点数',r=>text(r.num_nodes ?? r.cluster_size)]
        ]],
        clusters:['Kubernetes','boxes',[
            ['版本',r=>text(r.version || r.k8s_version)],...(isDO ?
                [['节点池',r=>text(r.num_pools)],['节点数',r=>text(r.num_nodes)]] :
                [['层级',r=>text(r.tier)],['高可用',r=>r.high_availability==null?'—':r.high_availability?'已启用':'未启用']])
        ]],
        balancers:[isDO?'负载均衡器':'NodeBalancers','network',[
            ['类型',r=>text(r.type)],...(isDO ? [['入口 IP',r=>text(r.ip)],['实例数',r=>text(r.num_droplets)]] :
                [['后端网络',r=>text(r.backend_connectivity)],['连接限速',r=>text(r.client_conn_throttle)]])
        ]]
    };
    const root = ctx.el;
    root.innerHTML = `<div class="actions service-picker">${Object.entries(catalog).map(([key,[name,glyph]])=>btn(key,name,glyph)).join('')}</div>
        <p class="cf-note">${icon('circle-help')}此处仅展示资源信息。创建、变更配置和删除请前往服务商控制台。</p><div class="service-list"></div>`;
    async function show(key) {
        for (const b of root.querySelectorAll('.service-picker button')) b.classList.toggle('primary',b.dataset.act===key);
        const target = document.createElement('div');
        root.querySelector('.service-list').replaceChildren(target);
        loading(target);
        try {
            const rows = await ctx.query(key);
            const [heading,,extra] = catalog[key];
            const state = rows.some(r=>r.status) ? [statusCol] : [];
            table(target,{heading,rows,columns:[nameCol,locationCol,...state,...extra,timestamp,details],
                onAction:(_,row)=>inspect(heading+'详情',row)});
        } catch (error) { failure(target,error.message,()=>show(key)); }
    }
    for (const b of root.querySelectorAll('.service-picker button')) b.onclick=()=>show(b.dataset.act);
    return show('databases');
}
