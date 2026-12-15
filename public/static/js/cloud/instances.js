import {isDO, nameOf, region, ipOf, stamp, esc, status, icon, btn, link, table, form, facts, loading,
    failure, toast, run, inspect, copyAddress} from './ui.js?v=20261215-2';

const running = r => ['active','running'].includes(r.status);
const stopped = r => ['off','offline'].includes(r.status);
const cores = r => r.vcpus ?? r.specs?.vcpus;
const ram = r => (r.memory ?? r.specs?.memory) / 1024;
const disk = r => isDO ? r.disk : r.specs?.disk / 1024;
const size = r => r.size_slug || r.type;
const imageName = r => r.image?.name || r.image || '—';
const verbs = {boot:'开机', shutdown:'关机', reboot:'重启', power_off:'强制断电', power_cycle:'强制重启',
    enable_ipv6:'启用 IPv6', rename:'重命名', resize:'调整规格', rebuild:'重装系统', delete:'删除实例',
    clone:'克隆实例', update_tags:'编辑标签', password_reset:'重置密码', reset_password:'重置密码',
    create_image:'创建私有镜像', allocate_ip:'分配 IPv4'};
const dangerous = new Set(['delete','rebuild','power_off','power_cycle','reset_password','password_reset']);
const warnings = {
    delete:'云端实例及其本地磁盘将被永久删除，此操作无法撤销。',
    rebuild:'重装将清空实例磁盘并覆盖现有数据，请确认已备份。',
    resize:'此操作可能需要关机并产生额外费用。扩大的磁盘无法缩小。',
    clone:'将复制这台实例，新实例会单独计费。',
    create_image:'私有镜像可能产生存储费用。',
    enable_ipv6:'启用前需要关机，之后请按系统要求配置网络。',
    allocate_ip:'额外的公网 IP 可能需要授权，并产生费用。',
    password_reset:'服务商将重置 root 密码并通过账户邮箱发送通知。',
    reset_password:'请先关闭实例。多磁盘环境请选择系统盘。',
    power_cycle:'可能导致未保存的数据丢失。', power_off:'未写入磁盘的数据可能丢失。'
};

function powerButtons(row) {
    return (running(row) ? link('shutdown','关机') + link('reboot','重启') : stopped(row) ? link('boot','开机') : '');
}
function stats(items) {
    return `<div class="cf-stats">${items.map(([label,value,glyph])=>`<section class="box">
        <span class="tint">${icon(glyph)}</span><div><span>${esc(label)}</span><strong>${esc(value)}</strong></div></section>`).join('')}</div>`;
}
async function batch(ctx,action,rows) {
    if (!rows.length || !await ctx.confirm({title:'批量' + verbs[action],
        message:`账户「${ctx.account.label}」下的 ${rows.length} 台实例将执行${verbs[action]}。\n${rows.map(nameOf).join('、')}`,
        danger:action!=='boot',confirmText:'确认'+verbs[action]})) return;
    const errors = [];
    let sent = 0;
    for (const row of rows) {
        if (!ctx.el.isConnected) break;
        loading(ctx.el, `正在提交 ${++sent} / ${rows.length} · ${nameOf(row)}`);
        try { await ctx.mutate(action,{id:row.id}); }
        catch (error) { errors.push(nameOf(row)+' · '+error.message); }
    }
    if (!ctx.el.isConnected) return;
    const text = '已提交 '+(sent-errors.length)+' 台，失败 '+errors.length+' 台';
    if (errors.length) await form({title:text, message:errors.join('\n'),confirmText:'查看列表'});
    else toast(text);
    ctx.reload();
}
// Replacing the mount invalidates pending loads and dialogs from the previous screen.
function beginView(ctx) {
    const el = document.createElement('div');
    ctx.el.replaceChildren(el);
    loading(el);
    return el;
}

export async function renderInstances(ctx, gpu=false) {
    const el = beginView(ctx);
    let rows;
    try { rows = await ctx.query('instances',gpu?{type:'gpus'}:{}); }
    catch (error) {
        if (el.isConnected) failure(el,error.message,ctx.reload);
        return;
    }
    if (!el.isConnected) return;
    const online = rows.filter(running).length;
    el.innerHTML = stats([['实例总数',rows.length,'server'],['运行中',online,'activity'],['已关机',rows.filter(stopped).length,'power'],
        ['覆盖区域',new Set(rows.map(region).filter(Boolean)).size,'globe']]) + '<div class="inventory"></div>';
    table(el.querySelector('.inventory'),{
        heading: isDO ? (gpu ? 'GPU Droplets' : 'Droplets') : 'Linode 实例',
        rows, selectable:true, filter:r=>r.status,
        tools:isDO ? btn('gpu',gpu?'CPU 实例':'GPU 实例','cpu'):'',
        columns:[
            ['实例名称', r=>`${link('detail', nameOf(r))}<small>#${esc(r.id)}</small>`],
            ['状态',r=>status(r.status)],['区域',r=>esc(region(r))],
            ['公网 IPv4',r=>ipOf(r)?'<button type="button" class="text-btn ip-copy" data-act="copy" title="复制 IP">'+esc(ipOf(r))+' '+icon('copy')+'</button>':'—'],
            ['配置',r=>`${esc(cores(r))} 核 · ${ram(r)} GB<small>${esc(disk(r))} GB</small>`],
            ['操作',r=>`<div class="cf-links">${link('metrics','监控')}${powerButtons(r)}${link('settings','管理')}</div>`]
        ],
        empty:gpu?'当前账户没有 GPU 实例':'当前账户还没有实例，可通过右上角创建',
        async onAction(action,row,selected) {
            if (action==='gpu') {
                location.hash = gpu ? 'instances' : 'gpus';
                return;
            }
            if (!el.isConnected) return;
            if (!row) return batch({...ctx,el},action,selected);
            if (action==='copy') return copyAddress(ipOf(row));
            if (verbs[action]) return operate({...ctx,el},row,action,()=>renderInstances(ctx,gpu));
            return details(ctx,row.id,action, gpu);
        }
    });
}
async function details(ctx,id,page,gpu) {
    const el=beginView(ctx);
    let row;
    try {
        row=await ctx.query('instance',{id});
        if (String(row?.id)!==String(id)) throw new Error('实例信息不匹配，请刷新列表');
    } catch (error) {
        if (el.isConnected) failure(el,error.message,ctx.reload);
        return;
    }
    if (!el.isConnected) return;
    const panels={detail:'概览', metrics:'监控', backups:'备份与快照', network:'网络', ...(isDO?{events:'事件'}:{disks:'磁盘',configs:'配置'}),settings:'设置'};
    el.innerHTML = `<section class="box instance-head"><div class="actions">
        ${btn('back','实例列表','arrow-left')}<h2>${esc(nameOf(row))}</h2>${status(row.status)}
        <span class="spacer"></span>${powerButtons(row)}${btn('sync','刷新状态','refresh-cw')}</div>
        <div class="cf-tabs">${Object.entries(panels).map(([key,label])=>link(key,label)).join('')}</div></section>
        <div class="instance-body"></div>`;
    const back = ()=>renderInstances(ctx,gpu);
    const sync = ()=>details(ctx,id,page,gpu);
    async function select(key) {
        page = key;
        for (const b of el.querySelectorAll('.instance-head .cf-tabs button')) {
            if (b.dataset.act === page) b.setAttribute('aria-current','page');
            else b.removeAttribute('aria-current');
        }
        const body = document.createElement('div');
        el.querySelector('.instance-body').replaceChildren(body);
        loading(body);
        try {
            if (page==='metrics' || page==='backups') {
                const views = await import('../cloud-insights.js?v=20261215-2');
                if (!body.isConnected) return;
                await (key==='metrics'?views.renderMetrics:views.renderBackups)({...ctx,el:body},row);
            } else if (page==='detail') {
                body.innerHTML = stats([['处理器',cores(row)+' vCPU','cpu'],['内存',ram(row)+' GB','memory-stick'],
                    ['磁盘',disk(row)+' GB','hard-drive'],['区域',region(row),'map-pin']]) +
                    `<section class="box cf-detail"><div class="box-title"><h2>实例信息</h2>${link('raw','完整信息')}</div>${facts([
                        ['实例 ID',row.id],['当前规格',size(row)],['镜像',imageName(row)],['公网 IPv4',ipOf(row)],
                        ['IPv6', isDO ? row.networks?.v6?.[0]?.ip_address : row.ipv6],
                        ['创建时间',stamp(row.created_at || row.created)],['标签',row.tags?.join('、')],
                        ['自动备份',(isDO ? row.features?.includes('backups') : row.backups?.enabled)?'开启':'关闭'],
                        ['所属账户',ctx.account.label]
                    ])}</section>`;
            } else if (page==='settings') {
                const controls = [
                    ['常用操作',['rename','resize',...(isDO ? []:['clone','update_tags'])]],
                    ['网络',isDO?['enable_ipv6']:['allocate_ip']],
                    ['高风险操作', [...(isDO?['power_off','power_cycle','password_reset']:['reset_password']),'rebuild','delete']]
                ];
                body.innerHTML = controls.map(([label,actions])=>`<section class="box cf-setting">
                    <h3>${esc(label)}</h3><div class="actions">${actions.map(action=>btn(action,verbs[action],null,dangerous.has(action)?'warning':'')).join('')}</div>
                    </section>`).join('');
            } else if (page==='network') {
                const addresses = isDO ? Object.values(row.networks || {}).flat().map(ip=>[ip.type,ip.ip_address]) :
                    [...(row.ipv4 || []).map(ip=>['IPv4',ip]),['IPv6',row.ipv6]];
                body.innerHTML = `<section class="box cf-detail"><div class="box-title"><h2>网络地址</h2></div>${facts(addresses)}
                    <div class="actions">${isDO ? btn('firewalls','关联防火墙','shield') : btn('instance_ips','地址详情','globe') + btn('interfaces','网络接口','network') + btn('instance_transfer','流量用量','activity')}</div></section>`;
            } else {
                const rows=await ctx.query(key,{id});
                if (!body.isConnected) return;
                const cols = key==='events' ? [['事件',r=>esc(r.type)], ['状态',r=>status(r.status)], ['时间',r=>stamp(r.started_at)]] :
                    [['名称',r=>esc(r.label)],['ID',r=>esc(r.id)],...(key==='disks'?[['文件系统',r=>esc(r.filesystem)],['容量',r=>esc(r.size)+' MB']]:[['内核',r=>esc(r.kernel)]])];
                table(body,{rows,heading:panels[key],columns:[...cols,['操作',()=>'<div class="cf-links">'+link('view','详情')+(key==='disks'?link('create_image','创建镜像'):'')+'</div>']],
                    onAction:(action,data)=>action==='view'?inspect(panels[key],data):operate({...ctx,el:body},row,action,sync,{disk_id:data.id})});
                return;
            }
            if (['network','settings','detail'].includes(key)) body.onclick = e=>{
                const b=e.target.closest('[data-act]');
                if (!b) return;
                run(b,async()=>{
                    const action=b.dataset.act;
                    if (action==='raw') return inspect('实例详情',row);
                    if (verbs[action]) return operate({...ctx,el:body},row,action,action==='delete'?back:sync);
                    const params = action==='interfaces' && row.interface_generation==='legacy_config'
                        ? {id,interface_generation:'legacy_config'} : {id};
                    const result=await ctx.query(action,params);
                    if (body.isConnected) return inspect(b.textContent,result);
                });
            };
        } catch (error) { if (body.isConnected) failure(body,error.message,()=>select(key)); }
    }
    el.querySelector('.instance-head').onclick=e=>{
        const b=e.target.closest('[data-act]');
        if (!b) return;
        const key=b.dataset.act;
        run(b,()=>key==='back'?back():key==='sync'?sync():verbs[key]?operate({...ctx,el},row,key,sync):select(key));
    };
    await select(page);
}

async function operate(ctx,row,action,refresh,initial={}) {
    const fields=[], name=isDO?'name':'label';
    if (['rename','clone','create_image'].includes(action)) fields.push({key:name,label:'名称',value:action==='rename'?nameOf(row):''});
    if (action==='clone') {
        const regions=await ctx.query('regions');
        fields.push({key:'region',label:'区域',value:region(row),options:regions.map(v=>[v.id,v.label || v.id])});
    }
    if (action==='resize'||action==='clone') {
        const plans=await ctx.query('plans');
        const available=plans.filter(p=>!isDO || (p.available!==false && (!p.regions || p.regions.includes(region(row)))));
        fields.push({key:isDO?'size':'type',label:'实例规格',value:size(row),options:available.map(p=>{
            const price=p.region_prices?.find(item=>item.id===region(row))?.monthly ?? p.price_monthly ?? p.price?.monthly;
            return [p.slug||p.id,`${p.slug||p.label} · ${p.vcpus} 核 / ${p.memory/1024} GB · $${price??'—'}/月`];
        })});
        if (action==='resize') fields.push({key:isDO?'disk':'allow_auto_disk_resize',label:'同时扩展磁盘（不可逆）',type:'checkbox'});
    }
    if (action==='rebuild') {
        const images=await ctx.query('images');
        if (isDO) images.push(...await ctx.query('images',{type:'private'}).catch(()=>[]));
        fields.push({key:'image',label:'目标镜像',options:[['','选择镜像'],...images.map(i=>[i.slug||i.id,(i.distribution||'')+' '+(i.label||i.name)])]});
        if (!isDO) fields.push({key:'root_pass',label:'新 root 密码',type:'password'});
    }
    if (action==='reset_password') {
        const disks=(await ctx.query('disks',{id:row.id})).filter(d=>d.filesystem!=='swap');
        if (!ctx.el.isConnected) return;
        if (!disks.length) throw new Error('当前实例没有可选的系统盘，请检查磁盘配置');
        fields.push({key:'disk_id',label:'系统盘',options:[['','选择系统盘'],...disks.map(d=>[d.id,d.label+' (#'+d.id+')'])]},
            {key:'root_pass',label:'新 root 密码',type:'password'});
    }
    if (action==='update_tags') fields.push({key:'tags',label:'标签（逗号分隔）',optional:true,value:row.tags?.join(', ')});
    if (action==='allocate_ip') fields.push({key:'public',label:'地址类型',options:[['false','私网'],['true','公网']]});
    if (['delete','rebuild'].includes(action)) fields.push({key:'verify',label:'输入实例名确认操作',placeholder:nameOf(row)});
    if (!ctx.el.isConnected) return;
    const accepted=await form({
        title:verbs[action],confirmText:'确认'+verbs[action],danger:dangerous.has(action),fields,
        message:`${ctx.account.label} / ${nameOf(row)} (#${row.id})\n${warnings[action] || '确认要对这台实例执行'+verbs[action]+'操作吗？'}`,
        submit:async ({verify,...params})=>{
            if (!ctx.el.isConnected) throw new Error('当前实例页面已变更，请重新确认操作');
            if (verify!=null && verify!==nameOf(row)) throw new Error('实例名不匹配');
            if (action==='update_tags') params.tags=params.tags.split(/[,，]/).map(s=>s.trim()).filter(Boolean);
            await ctx.mutate(action,{id:row.id,...initial,...params});
        }
    });
    if (accepted && ctx.el.isConnected) { toast(verbs[action]+'请求已提交，可在事件中查看进度'); await refresh(); }
}
