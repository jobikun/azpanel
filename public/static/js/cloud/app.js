import {provider, isDO, title, root, server, accounts, proxies, esc, icon, btn, link, stamp, form, table, toast,
    request, loading, failure, confirmAction} from './ui.js?v=20261215-2';

const header = document.querySelector('#cloud-heading');
const content = document.querySelector('#cloud-content');
const isAccountPage = location.pathname.startsWith(root);
const logo = `<img class="cloud-logo" alt="" src="/static/img/${provider}.svg">`;
const tabs = {
    instances:[isDO ? 'Droplets' : '实例', 'server'], volumes:['块存储','hard-drive'],
    snapshots:[isDO ? '快照' : '私有镜像','layers'], vpcs:['VPC','network'],
    ips:[isDO ? '保留 IP' : 'IP 地址','globe'], firewalls:['防火墙','shield'],
    domains:['域名解析','globe-lock'], keys:['SSH 密钥','key-round'],
    ...(isDO ? {projects:['项目','folder'], tags:['标签','tag']} : {}),
    services:['托管服务','boxes'], billing:['账单','wallet'], events:['事件','history']
};
const proxyOptions = [[0,'不使用代理'],[-1,'跟随默认代理'], ...proxies.map(p=>[p.id,p.name || '代理 #'+p.id])];
const proxyName = id => proxyOptions.find(o=>Number(o[0])===Number(id))?.[1] ?? '已失效的代理';
const active = accounts.filter(a=>!Number(a.disable));
const accountId = new URLSearchParams(location.search).get('id');
const account = accountId ? active.find(a=>String(a.id)===accountId) : active[0];
const tokenURL = isDO ? 'https://cloud.digitalocean.com/account/api/tokens' : 'https://cloud.linode.com/profile/tokens';

function credentials(a) {
    const options = [...proxyOptions];
    if (a?.proxy_id && !options.some(([id])=>String(id)===String(a.proxy_id))) options.unshift([a.proxy_id,'已失效，请选择其他代理']);
    return [
        {key:'label',label:'账户名称',placeholder:'如 production-sg',value:a?.label},
        {key:'token',label:'个人访问令牌',type:'password',placeholder:a ? '留空保留原令牌' : 'Personal Access Token',optional:!!a},
        {key:'proxy_id',label:'请求代理',options,value:a?.proxy_id ?? 0},
        {key:'mark',label:'备注',optional:true,value:a?.mark}
    ];
}
async function editAccount(a) {
    let saved;
    const ok = await form({
        title:(a ? '编辑 ' : '添加 ') + title + ' 账户',
        message:'令牌在服务器端加密保存。' + (a ? '替换令牌时请使用同一账户。' : '保存时会通过所选代理验证身份。'),
        fields:credentials(a), confirmText:a ? '保存更改' : '验证并添加',
        content:`<a href="${tokenURL}" target="_blank" rel="noopener">获取访问令牌 ${icon('external-link')}</a>`,
        submit: async data => { saved = await request(a ? root+'/'+a.id : root, a ? 'PUT' : 'POST', data); }
    });
    if (ok) location.assign(a ? root : server + '?id=' + saved.id);
    else if (location.pathname === root + '/create') location.replace(root);
}
function onboarding(el) {
    el.innerHTML = `<section class="box onboard">
        <div><span class="connect-logo">${logo}</span><h2>连接 ${title} 账户</h2>
            <p>连接后可在这里管理${isDO?' Droplet':' Linode'} 实例、监控、备份和网络资源。</p>
            <div class="actions">${btn('add','添加账户','plus','primary')}
                <a href="${tokenURL}" target="_blank" rel="noopener">获取访问令牌 ${icon('arrow-up-right')}</a></div>
        </div>
        <ol><li><b>创建访问令牌</b><p>在 ${title} 控制台创建个人访问令牌，按需授权。先授予${isDO?'账户和 Droplet 读取权限':'个人资料和实例读取权限'}。</p></li>
            <li><b>验证并绑定账户</b><p>为账户设置易于区分的名称，可选择已配置的 HTTP 或 SOCKS5 代理。</p></li>
            <li><b>同步云端资源</b><p>通过官方 API 读取资源。移除本地账户会保留云端资源。</p></li></ol></section>`;
    el.querySelector('button').onclick = ()=>editAccount();
}
function renderAccounts(el) {
    if (!accounts.length) onboarding(el);
    else table(el, {
        heading:'已添加的账户',rows:accounts, search:'搜索名称、邮箱或备注',
        columns:[
            ['账户', a=>`<b>${esc(a.label)}</b><small>${esc(a.email)}</small>`],
            ['状态',a=>Number(a.disable) ? '<span class="pill red">已停用</span>':'<span class="pill green">已接入</span>'],
            ['请求代理',a=>esc(proxyName(a.proxy_id))], ['备注',a=>esc(a.mark || '—')],
            ['更新时间',a=>stamp(a.updated_at)],
            ['操作',a=>`<div class="cf-links"><a href="${server}?id=${a.id}">实例</a>${link('verify','验证')}${link('edit','编辑')}${link('remove','移除','danger')}</div>`]
        ],
        async onAction(action,a) {
            if (action==='edit') return editAccount(a);
            const url = root + '/' + a.id;
            if (action==='verify') {
                await request(url,'PUT',{action:'refresh'});
                toast('验证成功，正在更新账户资料');
                setTimeout(()=>location.reload(),650);
            } else if (action==='remove' && await form({
                title:'移除账户',message:'仅移除本地账户「' + a.label + '」，云端资源与计费将继续保留。',danger:true,
                confirmText:'移除账户',submit:()=>request(url,'DELETE')
            })) location.assign(root);
        }
    });
    if (location.pathname.endsWith('/create')) editAccount();
}
function route() {
    if (isAccountPage) return 'accounts';
    if (location.pathname.endsWith('/create')) return 'create';
    const key = location.hash.slice(1);
    return Object.hasOwn(tabs,key) ? key : 'instances';
}
function heading(tab) {
    const pageTitle = tab==='accounts'?'账户管理':tab==='create'?'创建实例':tabs[tab][0];
    document.querySelector('#crumb').textContent = title + ' / ' + pageTitle;
    document.title = title + ' · ' + pageTitle;
    const suffix = account ? '?id='+account.id : '';
    header.innerHTML = `<div class="page-line"><h1>${logo}${title}</h1>
        <div class="actions">
        ${isAccountPage ? (accounts.length ? btn('add','添加账户','plus','primary') : '') :
        (active.length ? `<select class="account-pick" aria-label="当前账户">${account ? '' : '<option value="">选择云账户</option>'}${active.map(a=>`<option value="${a.id}" ${a===account ? 'selected':''}>${esc(a.label)} · #${a.id}</option>`).join('')}</select>` : '')
        + (account && tab!=='create' ? `${btn('reload','刷新','refresh-cw')}<a class="btnx primary" href="${server}/create${suffix}">${icon('plus')}创建实例</a>`:'')}
        </div></div>
        <nav class="cf-tabs" aria-label="${title} 资源">
            <a href="${root}" ${isAccountPage?'aria-current="page"':''}>${icon('users')}账户管理</a>
            ${Object.entries(tabs).map(([key,[name,glyph]])=>`<a href="${server}${suffix}#${key}" ${tab===key || (key==='instances' && tab==='create') ? 'aria-current="page"':''}>${icon(glyph)}${name}</a>`).join('')}
        </nav>`;
    const nav = header.querySelector('nav');
    const current = nav.querySelector('[aria-current]');
    nav.scrollLeft = current.offsetLeft - nav.offsetWidth/2 + current.offsetWidth/2;
    // A detail view can share the address of its parent tab.
    current.addEventListener('click', event => {
        if (current.href === location.href && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            event.preventDefault();
            render();
        }
    });
    header.querySelector('[data-act=add]')?.addEventListener('click',()=>editAccount());
    header.querySelector('[data-act=reload]')?.addEventListener('click',render);
    header.querySelector('select')?.addEventListener('change',e=>{
        if (e.target.value) location.assign(location.pathname+'?id='+e.target.value+location.hash);
    });
}
async function render() {
    const tab = route();
    heading(tab);
    // Detached targets keep a slow response from replacing another account or tab.
    const el = document.createElement('div');
    content.replaceChildren(el);
    if (tab==='accounts') return renderAccounts(el);
    const menu = document.querySelector('#navigation');
    for (const item of menu.querySelectorAll('a')) {
        if (item.pathname === server || item.pathname === server+'/create') {
            if (account) item.search = '?id='+account.id;
            if (item.pathname === server) {
                if (tab==='instances') item.setAttribute('aria-current','page');
                else item.removeAttribute('aria-current');
            }
        }
    }
    if (!account) {
        if (!accounts.length) return onboarding(el);
        el.innerHTML = `<section class="box feedback">${icon('circle-alert')}当前账户不可用，请重新选择或验证账户。<a href="${root}">管理账户</a></section>`;
        return;
    }
    if (!accountId) history.replaceState(null,'',location.pathname+'?id='+account.id+location.hash);
    const api = server+'/'+account.id+'/';
    const ctx = {
        el, account, isDO, icon, escape:esc, toast, confirm:confirmAction,
        query:(resource, params)=>request(api+resource,'GET',params),
        mutate:(action, params)=>{
            if (!el.isConnected) return Promise.reject(new Error('当前页面已变更，请重新确认操作'));
            return request(api+action,'POST',params);
        },
        navigate(key) {
            if (!el.isConnected) return;
            if (key===tab) return render();
            location.assign(server+'?id='+account.id+'#'+key);
        },
        reload:()=>{if(el.isConnected) render();}
    };
    loading(el);
    try {
        if (tab==='create') await (await import('../cloud-create.js?v=20261215-2')).renderCreate(ctx);
        else if (tab==='instances') await (await import('./instances.js?v=20261215-2')).renderInstances(ctx,isDO && location.hash==='#gpus');
        else await (await import('./resources.js?v=20261215-2')).renderResources(ctx, tab, tabs[tab][0]);
    } catch (error) { failure(el,error.message,render); }
}
window.addEventListener('hashchange',render);
window.addEventListener('pageshow',e=>{ if (e.persisted) location.reload(); });
render();
