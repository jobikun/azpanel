import {provider, accounts, root, server, esc, status, statusLabel, stamp, icon, btn, link,
    copyAddress, toast, table, loading, failure, form, facts, run} from './cloud/ui.js?v=20261215-2';

const options = JSON.parse(document.getElementById('cloud-options').textContent);
const aws = provider === 'aws';
const title = aws ? 'AWS EC2' : 'Microsoft Azure';
const heading = document.querySelector('#vm-heading');
const content = document.querySelector('#vm-content');
const logo = `<img class="cloud-logo" alt="" src="/static/img/${provider}.svg">`;
const params = new URLSearchParams(location.search);
if (!params.has('region') && params.has('location')) params.set('region',params.get('location'));
const verbs = {
    boot:'开机',shutdown:'关机',reboot:'重启',deallocate:'释放计算资源',refresh:'刷新状态',
    terminate:'终止实例',remove:'移出列表',destroy:'删除虚拟机',sync:'同步解析',check:'检查 IPv4',
    remark:'修改备注',rename:'重命名',protection:'终止保护',monitoring:'详细监控',resize:'更改规格',
    addipv4:'增加 IPv4',changeip:'更换 IPv4',addipv6:'增加 IPv6',changeipv6:'更换 IPv6',release:'释放闲置 IPv4',
};
const warnings = {
    terminate:'将永久终止所选 EC2 实例。启用了随实例删除的卷也会被删除。请先核对备份和终止保护。',
    shutdown:aws?'停止会中断业务。实例存储上的数据可能丢失，重启后公网地址可能改变。':'普通关机仍保留计算资源并继续计费。如需停止计算计费，请选择「释放计算资源」。',
    deallocate:'实例将关机并解除分配。动态公网 IP 可能改变，保留的磁盘和网络资源可能继续计费。',
    destroy:'删除虚拟机不可撤销。新版面板新建的系统盘、网卡及关联的公网 IP 默认随虚拟机删除。既有资源按 Azure 删除策略处理，保留资源可能继续计费。请先核对备份和删除选项。',
    remove:'仅移出面板列表，云端虚拟机将继续运行并计费。',
    release:'将释放当前账户和区域所有未关联的弹性 IPv4 地址，无法保证找回原地址。',
    changeip:'将更换主公网 IPv4 并释放原地址，可能导致现有连接中断。公网 IPv4 可能单独计费。',
    addipv4:aws?'将为主网卡分配辅助私有 IPv4 并绑定新的弹性 IP。可能产生费用，并需要在操作系统中配置辅助地址。':'分配新的公网 IPv4，可能产生额外费用或需要重启实例。',
    addipv6:'可能会修改 VPC、子网及路由配置。',changeipv6:'原有公网 IPv6 会解绑，现有连接可能中断。',
    monitoring:'开启 EC2 详细监控可能产生 CloudWatch 费用。',protection:'关闭后，实例可以通过 API 终止。',
    resize:'请先停止实例，并核对架构和区域兼容性。更改规格会影响费用，完成后需手动开机。',
    sync:'将把已配置的域名解析指向当前公网 IP。',check:'将把此 IPv4 提交到 vps234.com 检查连通性。'
};
const power = {boot:'start',shutdown:'stop',reboot:'restart',deallocate:'deallocate',terminate:'terminate'};
const plain = value=>String(value ?? '').replace(/<br\s*\/?>|<\/p>/gi,'\n').replace(/<[^>]*>/g,'').trim();
const opt = ([value,text])=>`<option value="${esc(value)}">${esc(text)}</option>`;
const url = (name, text, glyph='')=>`<a class="btnx" href="${esc(name)}">${glyph?icon(glyph):''}${esc(text)}</a>`;
const label = r=>r.name || r.id;
const button = key=>btn(key,verbs[key],null,['remove','destroy','terminate','release'].includes(key)?'warning':'');
const pick = id=>document.getElementById('vm-'+id);
const state = value=>String(value || 'unknown').replace(/^PowerState\//,'').replace(/^null$/,'unknown');

async function request(path, method='GET', data={}) {
    const init = {method, cache:'no-store',headers:{Accept:'application/json'}};
    if (method!=='GET') {
        init.headers['X-Cloud-Csrf'] = options.csrf;
        init.headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(data);
    }
    let response;
    try { response = await fetch(path,init); }
    catch { throw Error('网络中断，请先到云端核对结果，避免重复操作'); }
    if (response.redirected) throw Error('登录状态已过期，请重新登录');
    const result = await response.json().catch(()=>null);
    if (!response.ok || !result || Number(result.ret)===0 || Number(result.status)===0) {
        throw Error(plain(result?.msg || result?.content) || '请求失败，请刷新核对（HTTP '+response.status+'）');
    }
    return result;
}

function azureRows() {
    return options.servers.map(r=>({
        id:r.vm_id, local:r.id, account:String(r.account_id), email:r.account_email, name:r.name,
        status:state(r.status), region:r.location, size:r.vm_size, group:r.resource_group,
        ips:r.addresses.filter(ip=>ip && ip!=='null'), ipv6:r.ipv6_address==='null'?'':r.ipv6_address,
        os:[r.os_offer,r.os_sku].filter(Boolean).join(' '), disk:r.disk_size, updated:r.updated_at, remark:r.user_remark
    }));
}

function ec2Rows(data, scope) {
    if (!Array.isArray(data.Reservations)) throw Error('未收到有效的实例列表');
    return data.Reservations.flatMap(r=>r.Instances || []).map(r=>{
        const interfaces = r.NetworkInterfaces ?? [];
        const primary = interfaces.find(n=>n.Attachment?.DeviceIndex===0 && (n.Attachment.NetworkCardIndex ?? 0)===0);
        const addresses = interfaces.flatMap(n=>n.PrivateIpAddresses?.map(ip=>ip.Association?.PublicIp) ?? []);
        return {
            id:r.InstanceId, name:r.Tags?.find(t=>t.Key==='Name')?.Value || '', status:state(r.State?.Name),
            account:scope.account, email:scope.email, region:scope.region, size:r.InstanceType, zone:r.Placement?.AvailabilityZone,
            ips:[...new Set([r.PublicIpAddress,...addresses].filter(Boolean))], privateIp:r.PrivateIpAddress,
            arch:r.Architecture, replaceable:(primary?.Ipv6Addresses || []).filter(ip=>!ip.IsPrimaryIpv6).map(ip=>ip.Ipv6Address),
            ipv6:interfaces.flatMap(n=>n.Ipv6Addresses?.map(ip=>ip.Ipv6Address) ?? []).join('、'),
            os:r.PlatformDetails, image:r.ImageId, created:r.LaunchTime, vpc:r.VpcId, subnet:r.SubnetId, key:r.KeyName,
            monitoring:r.Monitoring?.State, groups:r.SecurityGroups?.map(g=>g.GroupName+' · '+g.GroupId).join('、'),
            tags:r.Tags?.map(t=>t.Key+'='+t.Value).join('、'), disks:r.BlockDeviceMappings?.map(d=>d.Ebs?.VolumeId).filter(Boolean).join('、')
        };
    });
}

function download(rows) {
    if (!rows.length) return toast('当前没有可导出的实例');
    const header = ['名称','实例 ID','账户','区域','状态','规格','公网 IPv4','IPv6','操作系统',aws?'可用区':'资源组',aws?'私网 IPv4':'备注'];
    const encode = v=>{
        const text = String(v ?? '');
        return '"' + (/^[\s\u0000-\u001f]*[=+@-]/.test(text)?"'":'') + text.replaceAll('"','""') + '"';
    };
    const items = rows.map(r=>[r.name,r.id,r.email,r.region,statusLabel(r.status),r.size,r.ips.join(' '),r.ipv6,r.os,
        aws?r.zone:r.group,aws?r.privateIp:r.remark]);
    const csv = [header,...items].map(row=>row.map(encode).join(',')).join('\r\n');
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob(['\uFEFF',csv],{type:'text/csv;charset=utf-8'}));
    a.download = provider+'-instances.csv';
    a.click();
    setTimeout(()=>URL.revokeObjectURL(a.href),1000);
}

function summary(rows) {
    const cards = [
        ['实例总数',rows.length,'server'],['运行中',rows.filter(r=>r.status==='running').length,'play'],
        [aws?'已停止':'已解除分配',rows.filter(r=>r.status===(aws?'stopped':'deallocated')).length,'power'],
        [aws?'可用区':'资源组',new Set(rows.map(r=>aws?r.zone:r.group).filter(Boolean)).size,aws?'map-pin':'folder']
    ];
    return `<div class="cf-stats">${cards.map(([name,num,glyph])=>`<section class="box"><span class="tint">${icon(glyph)}</span>
        <div>${name}<strong>${num}</strong></div></section>`).join('')}</div>`;
}

let rows = aws ? [] : azureRows();
let scope;
function setup() {
    heading.innerHTML=`<div class="page-line"><h1>${logo}${title}</h1><div class="actions">
        <a class="btnx primary" id="vm-create" href="${server}/create">${icon('plus')}创建实例</a></div></div>
        <nav class="cf-tabs"><a href="${root}">${icon('users')}账户管理</a>
        <a aria-current="page" href="${server}">${icon('server')}${aws?'EC2 实例':'虚拟机'}</a>
        ${aws?`<a href="${server}/cached">${icon('database')}缓存实例</a>`:
            `<a href="${server}/rule">${icon('activity')}流量控制</a><a href="/user/recycle">${icon('archive-restore')}回收站</a>`}
        </nav>`;
    if (!accounts.length && !rows.length) {
        content.innerHTML=`<section class="box feedback">${icon('cloud')}<h2>暂无可用账户</h2>
            <p>添加或启用 ${title} 账户后，即可查看和管理云端实例。</p><div class="actions">${url(root,'账户管理')}${url(root+'/create','添加账户','plus')}</div></section>`;
        return;
    }
    const regions = aws ? Object.entries(options.regions).map(([key,name])=>[key,key+' · '+name]) :
        [['','全部区域'],...Array.from(new Set(rows.map(r=>r.region))).sort().map(r=>[r,r])];
    heading.insertAdjacentHTML('beforeend',`<div class="box vm-scope">
        <label class="cf-field">云账户<select id="vm-account">${aws?'':opt(['','全部账户'])}${accounts.map(a=>opt([a.id,(a.email || title)+' · #'+a.id])).join('')}</select></label>
        <label class="cf-field">区域<select id="vm-region">${regions.map(opt).join('')}</select></label>
        ${aws?'':`<label class="cf-field">操作代理<select id="vm-proxy"><option value="account">使用账户配置</option>
            <option value="none">不使用代理</option><option value="default">默认代理池</option>${options.proxies.map(p=>opt(['pool:'+p.id,p.name])).join('')}</select></label>`}
        <div class="actions">${aws?btn('reload','刷新列表','refresh-cw'):btn('discover','同步实例','cloud-download')}
        ${aws?btn('release','释放闲置 IP','unplug'):`<a id="vm-groups" class="btnx">${icon('folder')}资源组</a>`}</div></div>`);
    if (accounts.some(a=>String(a.id)===params.get('id'))) pick('account').value=params.get('id');
    if (regions.some(([id])=>id===params.get('region'))) pick('region').value=params.get('region');
    for (const name of ['account','region']) pick(name).onchange=load;
    heading.onclick=e=>{
        const b=e.target.closest('[data-act]');
        if (!b) return;
        if (b.dataset.act==='reload') return load();
        run(b,()=>operate(b.dataset.act,[]));
    };
    load();
}

async function load() {
    const account=pick('account').value, region=pick('region').value;
    const current=scope={account,region,email:accounts.find(a=>String(a.id)===account)?.email};
    const query=new URLSearchParams();
    if (account) query.set('id',account);
    if (region) query.set('region',region);
    history.replaceState(null,'',server+(query.size?'?'+query:''));
    pick('create').href=server+'/create'+(account?'?id='+account:'');
    if (!aws) {
        pick('groups').href=root+'/resources/'+account;
        pick('groups').hidden=!account;
        heading.querySelector('[data-act=discover]').disabled=!account;
        return render();
    }
    loading(content);
    try {
        const data=await request(server+'/'+account+'?location='+encodeURIComponent(region));
        if (current!==scope) return;
        rows=ec2Rows(data,current);
        if (data.cache_warning) toast(data.cache_warning,true);
        render();
    } catch (error) { if (current===scope) failure(content,error.message,load); }
}
function render() {
    const filtered=rows.filter(r=>(!scope.account||scope.account===r.account)&&(!scope.region||r.region===scope.region));
    content.innerHTML=summary(filtered)+
        `<div class="cf-note">${icon('circle-help')}${aws?'来自当前区域的 EC2 清单。可按名称、ID、地址或标签查找。':
            '显示本地清单。选择账户后可同步云端增删，勾选实例可刷新电源状态。'}</div><div id="vm-list"></div>`;
    const sizes = Array.from(new Set(filtered.map(r=>r.size))).sort();
    function draw(size='') {
        table(pick('list'),{
            rows:filtered.filter(r=>!size||r.size===size),heading:aws?'EC2 实例':'虚拟机',filter:r=>r.status,selectable:true,
            empty:aws?'此区域暂无实例，试试切换区域或创建实例':'暂无本地实例，请选择账户并同步实例',
            search:aws?'名称、地址、标签':'名称、备注、资源组',
            tools:`<select aria-label="筛选规格" id="vm-size">${opt(['','全部规格'])}${sizes.map(v=>opt([v,v])).join('')}</select>`+btn('csv','导出','download'),
            batchTools:aws?button('terminate'):btn('refresh','刷新状态','refresh-cw')+button('deallocate'),
            columns:[
                ['实例名称',r=>`<div class="vm-cell">${link('manage',label(r))}<small>${esc(aws?(r.name?r.id:'未设置 Name 标签'):r.remark || r.email)}</small></div>`],
                ['状态',r=>status(r.status)], [aws?'可用区':'区域',r=>esc(r.zone || r.region)],
                ['公网 IPv4',r=>r.ips.length?`<button class="text-btn ip-copy" data-act="copy" title="复制全部公网 IPv4">${esc(r.ips[0])} ${icon('copy')}</button>${r.ips.length>1?'<small>共 '+r.ips.length+' 个</small>':''}`:'—'],
                ['规格',r=>`<div class="vm-cell">${esc(r.size?.replace(/^Standard_/,''))}<small>${esc(r.os)}</small></div>`],
                ['操作',r=>`<div class="cf-links">${r.status==='running'?link('shutdown','关机')+link('reboot','重启'):['stopped','deallocated'].includes(r.status)?link('boot','开机'):''}
                    ${aws?'':link('refresh','刷新')}${link('manage','管理')}</div>`]
            ],
            async onAction(key,row,selected,matches) {
                if (key==='csv') return download(matches);
                if (key==='copy') return copyAddress(row.ips.join('\n'));
                if (key==='manage') return manage(row);
                return operate(key,row?[row]:selected);
            }
        });
        pick('size').value=size;
        pick('size').onchange=e=>draw(e.target.value);
    }
    draw();
}

async function manage(r) {
    const pairs=[['账户',r.email],['实例 ID',r.id],['区域',r.region],['状态',statusLabel(r.status)],['规格',r.size],
        ['系统',r.os],['公网 IPv4',r.ips.join('、')],['IPv6',r.ipv6]];
    if (aws) pairs.push(['架构',r.arch],['私网 IPv4',r.privateIp],['可用区',r.zone],['镜像',r.image],['密钥对',r.key],['VPC',r.vpc],['子网',r.subnet],
        ['详细监控',({enabled:'已开启',disabled:'已关闭'})[r.monitoring] || r.monitoring],['启动时间',stamp(r.created)],['卷',r.disks],['安全组',r.groups],['标签',r.tags]);
    else pairs.push(['资源组',r.group],['系统盘 (GB)',r.disk],['备注',r.remark],['最后更新',stamp(r.updated)]);
    const active = !['terminated','shutting-down','deleting'].includes(r.status);
    const groups = active ? [
        ['电源', ['boot','shutdown','reboot',...(aws?[]:['deallocate','refresh'])]],
        ['设置', aws?['rename','resize','monitoring','protection']:['remark']],
        ['网络', aws?['addipv4','changeip','addipv6','changeipv6']:['addipv4','changeip',...(r.ips.length?['check']:[]),...(options.can_sync?['sync']:[])]],
        ['危险操作',aws?['terminate']:['remove','destroy']]
    ] : aws ? [] : [['状态',['refresh','remove']]];
    let selected;
    await form({
        title:label(r), readOnly:true,confirmText:'关闭',
        content:`<div class="vm-inspector">${aws?'':`<div class="actions">${url(server+'/'+r.local,'磁盘与规格','settings')+url(server+'/'+r.local+'/chart','监控图表','chart-area')}</div>`}
            ${facts(pairs)}${groups.map(([group,keys])=>`<div class="vm-op"><strong>${group}</strong><div class="actions">${keys.map(button).join('')}</div></div>`).join('')}</div>`,
        setup(node) {
            node.querySelectorAll('[data-act]').forEach(b=>b.onclick=()=>{
                selected=b.dataset.act;
                node.closest('dialog').close();
            });
        }
    });
    if (selected) return operate(selected,[r]);
}

async function configure(key,r) {
    const isToggle = ['protection','monitoring'].includes(key);
    const field = {key:'value',label:verbs[key]};
    if (isToggle) field.options=[['','请选择目标状态'],['on','开启'],['off','关闭']];
    else if (key==='remark') Object.assign(field,{optional:true,value:r.remark || ''});
    else if (key==='resize') {
        if (!['x86_64','arm64'].includes(r.arch)) return toast('当前架构不支持变配，或架构信息不完整');
        const arm = new Set(options.arm_sizes);
        field.options=[['','选择新规格'],...options.sizes.filter(s=>s!==r.size && arm.has(s)===(r.arch==='arm64'))];
        field.label='目标规格（当前 '+r.size+'）';
    } else field.value=r.name;
    const ok=await form({
        title:verbs[key], message:label(r)+' · '+r.region+'\n'+(warnings[key] || ''), fields:[field],confirmText:'保存',
        async submit({value}) {
            if (aws) {
                await request(server+'/configure/'+r.account,'POST',{
                    instance_id:r.id, location:r.region, action:key, value:isToggle?value==='on':value
                });
            } else {
                await request(server+'/remark/'+r.id,'POST',{remark:value});
                r.remark=value.trim();
            }
        }
    });
    if (ok) { toast(aws?'设置已提交，请稍后核对':'备注已更新'); await load(); }
}

async function operate(key, targets) {
    const r=targets[0];
    if (['rename','resize','monitoring','protection','remark'].includes(key)) return configure(key,r);
    const current=scope;
    const proxy_mode=pick('proxy')?.value;
    const name=key==='discover'?'同步实例':verbs[key];
    const danger=['terminate','destroy','remove','release','deallocate','shutdown','reboot','changeip','changeipv6'].includes(key);
    const verification = key==='terminate'?(targets.length===1?r.id:'TERMINATE '+targets.length):
        key==='destroy'?r.name:key==='release'?current.region:null;
    const message = [targets.length?targets.map(t=>`${t.email} · ${t.region} · ${label(t)}${t.name?' ('+t.id+')':''}`).join('\n'):
        [current.email,current.region].filter(Boolean).join(' · '),
        key==='discover'?'将导入新实例并清理云端已不存在的本地记录。要获取已有实例的电源状态，请勾选实例并选择「刷新状态」。':warnings[key]].filter(Boolean).join('\n\n');
    let result, expectedIp;
    const fields = verification ? [{label:'请输入 '+verification+' 以确认',key:'confirm'}] : [];
    if (key==='changeipv6') {
        if (!r.replaceable.length) return toast('主网卡没有可解绑的 IPv6。AWS 设为主 IPv6 的地址不可解绑。');
        fields.push({key:'address',label:'需解绑的主网卡 IPv6',options:[['','选择原地址'],...r.replaceable]});
    }
    if (!await form({title:name+(targets.length>1?' · '+targets.length+' 台':''),danger,message,
        fields,confirmText:'确认'+name,
        submit({confirm,address}) {
            if (key==='changeipv6') {
                if (!r.replaceable.includes(address)) throw Error('请选择需解绑的 IPv6');
                expectedIp=address;
            }
            if (verification && verification!==confirm) throw Error('确认内容不匹配');
            if (scope!==current) throw Error('当前账户已变更，请重新操作');
        }
    })) return;
    if (scope!==current) return;
    const panel=document.querySelector('.vm-panel');
    panel.inert=true;
    const errors=[];
    let completed=0;
    try {
        if (key==='discover') {
            result=await request(root+'/update/'+current.account,'POST');
        } else if (aws) {
            const data={account_id:current.account, location:current.region, confirm:verification};
            if (power[key]) {
                result=await request(server+'/'+current.account,'PUT',{...data,action:power[key],instances:targets.map(t=>t.id)});
            } else {
                if (expectedIp) data.expected_ipv6=expectedIp;
                const path=key==='release'?'releaseunusedips':key;
                result=await request(server+'/'+path,'POST',{...data,instance_id:r?.id});
            }
        } else {
            for (const item of targets) {
                const action=power[key] || (key==='changeip'?'change':key);
                const id=key==='check'?item.ips[0]:item.id;
                const method=['destroy','remove'].includes(key)?'DELETE':power[key]?'PATCH':'POST';
                loading(content,`${name} · ${completed+errors.length+1} / ${targets.length} · ${label(item)}`);
                try {
                    result=await request(server+'/'+action+'/'+encodeURIComponent(id),method,
                        {proxy_mode,confirm:verification,task_uuid:jobId()});
                    completed++;
                    if (result.removed || key==='remove') rows=rows.filter(t=>t!==item);
                    if (result.power) { item.status=state(result.power);item.updated=Date.now()/1000; }
                    if (key==='destroy') item.status='deleting';
                    if (power[key]) item.status=({boot:'starting',shutdown:'stopping',reboot:'rebooting',deallocate:'deallocating'})[key];
                } catch(error) { errors.push(label(item)+' · '+error.message); }
            }
        }
    } finally { panel.inert=false; }
    if (key==='discover' || (!aws && !errors.length && ['changeip','addipv4'].includes(key))) return location.reload();
    if (aws) await load();
    else render();
    if (errors.length) return form({title:name+'结果',readOnly:true,confirmText:'关闭',danger:true,
        message:`成功 ${completed} 台，失败 ${errors.length} 台\n${errors.join('\n')}`});
    const feedback=plain(result?.content) || '已提交，请刷新云端状态确认结果';
    if (['check','release','changeip','addipv4','changeipv6','addipv6'].includes(key)) return form({title:name+'结果',readOnly:true,confirmText:'关闭',message:feedback});
    toast(targets.length>1?'已处理 '+targets.length+' 台 · '+feedback:feedback);
}

function jobId() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6]&15)|64;
    bytes[8] = (bytes[8]&63)|128;
    return [...bytes].map((byte,i)=>([4,6,8,10].includes(i)?'-':'')+byte.toString(16).padStart(2,'0')).join('');
}
setup();
