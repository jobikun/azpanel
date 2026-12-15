(() => {
    'use strict';
    const $ = s => document.querySelector(s);
    const icon = name => '<svg aria-hidden="true" class="ico"><use href="/static/img/icons.svg#' + name + '"/></svg>';
    const logo = key => '<img class="cloud-logo" src="/static/img/' + key + '.svg" alt="">';
    const clouds = {
        digitalocean: 'DigitalOcean', linode: 'Linode', azure: 'Microsoft Azure',
        aws: 'AWS', gcp: 'Google Cloud', alibaba: '阿里云国际'
    };
    try { localStorage.removeItem('socks5_passwd'); } catch { /* storage may be disabled */ }
    document.querySelectorAll('button[data-reveal]').forEach(button=>{
        button.onclick = ()=>{
            const input = document.getElementById(button.dataset.reveal);
            input.type = input.type==='password'?'text':'password';
            button.textContent = input.type==='password'?'显示':'隐藏';
            button.setAttribute('aria-pressed', String(input.type==='text'));
        };
    });
    const admin = document.body.dataset.console === 'admin';
    const path = location.pathname.replace(/\/$/, '');
    const entries = [];
    function link([name, url, glyph], parent = '') {
        entries.push([parent + name, url, glyph]);
        const active = path === url && !url.includes('#');
        return '<a href="' + url + '"' + (active ? ' aria-current="page"' : '') + '>' +
            (glyph ? icon(glyph) : '') + name + '</a>';
    }
    function group(name, links) {
        return '<h2>' + name + '</h2>' + links.map(item => link(item)).join('');
    }
    function provider(key) {
        const name = clouds[key], account = '/user/' + key, server = '/user/server/' + key;
        const links = [['账户管理', account], ['添加账户', account + '/create']];
        if (key !== 'alibaba') links.push(['实例列表', server], ['创建实例', server + '/create']);
        if (key === 'aws') links.push(['缓存实例', server + '/cached']);
        if (key === 'azure') links.push(['回收站', '/user/recycle'], ['账户分享', '/user/share']);
        if (['linode','digitalocean'].includes(key)) {
            for (const [resource, label] of Object.entries({volumes:'块存储',snapshots:'快照与镜像',vpcs:'VPC 网络',ips:'IP 地址',firewalls:'防火墙',domains:'域名解析',keys:'SSH 密钥',services:'托管服务 · 数据库 · Kubernetes · 负载均衡',billing:'费用账单',events:'操作记录'})) {
                const id = new URLSearchParams(location.search).get('id');
                const selected = path.startsWith(server) && /^\d+$/.test(id) ? '?id=' + id : '';
                entries.push([name + ' · ' + label,server + selected + '#' + resource,'cloud']);
            }
        }
        const active = path.startsWith(account) || path.startsWith(server) && !path.includes('/rule') || links.some(l=>l[1] === path);
        return '<details' + (active ? ' open' : '') + '><summary>' + logo(key) + name + icon('chevron-right') +
            '</summary>' + links.map(item => link(item, name + ' · ')).join('') + '</details>';
    }
    $('#navigation').innerHTML = admin ?
        link(['管理概览','/admin','layout-dashboard']) +
        group('站点管理', [['用户管理','/admin/user','users'],['添加用户','/admin/user/create','user-round-plus'],['站点报告','/admin/user/report','chart-area'],['公告管理','/admin/ann','megaphone'],['发布公告','/admin/ann/create','plus']]) +
        group('系统设置', [['通用设置','/admin/setting','settings'],['邮件设置','/admin/setting/email','mail'],['网站设置','/admin/setting/custom','panels-top-left'],['解析设置','/admin/setting/resolv','globe'],['Telegram Bot','/admin/setting/telegram','radio-tower']]) +
        group('站点日志', [['任务日志','/admin/log/task','scroll-text'],['登录日志','/admin/log/login','history'],['验证码日志','/admin/log/verify','key-round'],['升降配日志','/admin/log/resize','cpu'],['流量日志','/admin/log/traffic','activity']]) +
        group('工作区', [['用户中心','/user','arrow-left']]) :
        link(['资源概览','/user','layout-dashboard']) +
        '<h2>云平台</h2>' + Object.keys(clouds).map(provider).join('') +
        group('资源管理', [['代理管理','/user/proxy','network'],['流量控制','/user/server/azure/rule','activity'],['流量日志','/user/server/azure/rule/log','scroll-text']]) +
        group('我的账户', [['个人资料','/user/profile','user-round'],['登录记录','/user/login','history'],['使用文档','/user/docs','book-open'],
            ...(document.body.dataset.admin === '1' ? [['管理后台','/admin','settings']] : [])]);
    const mobile = matchMedia('(max-width: 960px)');
    function closeNav() { document.body.classList.remove('nav-open'); }
    $('#toggle-nav').onclick = () => document.body.classList.toggle(mobile.matches ? 'nav-open' : 'nav-folded');
    $('.veil').onclick = closeNav;
    $('#navigation').addEventListener('click', e=>{ if (e.target.closest('a')) closeNav(); });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') { closeNav(); $('.profile-menu').open = false; }
        if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k' && !$('dialog[open]')) {
            e.preventDefault();
            $('#search-page').click();
        }
    });
    document.addEventListener('click', e => {
        if (!e.target.closest('.profile-menu')) $('.profile-menu').open = false;
    });
    const finder = $('#finder'), search = $('#finder input'), list = $('.finder-list');
    let items;
    function results() {
        const found = items.filter(i=>i[0].toLowerCase().includes(search.value.toLowerCase().trim()));
        list.innerHTML = found.map(([name,url,glyph])=>'<a href="' + url + '">' +
            (clouds[glyph] ? logo(glyph) : icon(glyph || 'arrow-up-right')) + name + icon('chevron-right') + '</a>').join('') || '<p>没有匹配的功能</p>';
    }
    function openFinder(mode) {
        items = mode ? Object.keys(clouds).filter(key => mode !== 'server' || key !== 'alibaba')
            .map(key => [clouds[key] + (mode === 'server' ? ' · 创建实例' : ' · 添加账户'), '/user/' + (mode === 'server' ? 'server/' : '') + key + '/create', key]) : entries;
        search.placeholder = mode ? '选择云平台' : '搜索云平台、资源或功能';
        search.value = '';
        results();
        finder.showModal();
        search.focus();
    }
    search.oninput = results;
    search.onkeydown = e => {
        if (e.key === 'Enter') list.querySelector('a')?.click();
        if (e.key === 'ArrowDown') { e.preventDefault(); list.querySelector('a')?.focus(); }
    };
    finder.onclick = e => { if (e.target === finder || e.target.closest('button, a')) finder.close(); };
    $('#search-page').onclick = () => openFinder();
    if (!navigator.platform.includes('Mac')) $('.command kbd').textContent = 'Ctrl K';
    document.querySelectorAll('[data-pick]').forEach(button=>button.onclick = ()=>openFinder(button.dataset.pick));
    $('#logout').onclick = async () => {
        if (!confirm('确定退出登录？')) return;
        const response = await fetch('/logout',{method:'POST'});
        if (response.ok) location.assign('/login');
    };
    if ($('pre code[class*="language-"]') && !window.Prism) {
        const css = document.createElement('link'), js = document.createElement('script');
        css.rel = 'stylesheet';
        css.href = '/static/prism/prism.css';
        js.src = '/static/prism/prism.js';
        document.head.append(css, js);
    }
    if ($('[data-provider]')) {
        document.querySelectorAll('[data-provider]').forEach(row => {
            row.querySelector('strong').textContent = clouds[row.dataset.provider];
        });
    }
    window.azConsole = {icon,logo,clouds};
})();
