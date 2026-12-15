// Both providers use the same three steps. Keep provider-native IDs and units at the API boundary.
const cities = {
    'Singapore':'新加坡', 'Tokyo':'东京', 'Osaka':'大阪', 'Mumbai':'孟买', 'Jakarta':'雅加达', 'Bangalore':'班加罗尔',
    'Bengaluru':'班加罗尔', 'Chennai':'金奈', 'Sydney':'悉尼', 'Melbourne':'墨尔本', 'San Francisco':'旧金山',
    'Los Angeles':'洛杉矶', 'Seattle':'西雅图', 'Fremont':'弗里蒙特', 'Dallas':'达拉斯', 'New York':'纽约',
    'Newark':'纽瓦克', 'Atlanta':'亚特兰大', 'Washington':'华盛顿', 'Chicago':'芝加哥', 'Miami':'迈阿密',
    'Toronto':'多伦多', 'London':'伦敦', 'Frankfurt':'法兰克福', 'Amsterdam':'阿姆斯特丹', 'Paris':'巴黎',
    'Madrid':'马德里', 'Milan':'米兰', 'Stockholm':'斯德哥尔摩', 'Sao Paulo':'圣保罗',
};
const families = {nanode:'共享 CPU',standard:'共享 CPU',dedicated:'独享 CPU',premium:'高级 CPU',
    highmem:'高内存',accelerated:'加速型',gpu:'GPU',Basic:'基础型','General Purpose':'通用型',
    'CPU-Optimized':'计算优化','Memory-Optimized':'内存优化','Storage-Optimized':'存储优化'};
const chip = (value, active) => value === active ? ' checked' : '';
const option = (value, active) => value === active ? ' selected' : '';
const money = n => '$' + Number(n).toLocaleString('en-US', {maximumFractionDigits: 4});
const memory = n => n >= 1024 ? n / 1024 + ' GB' : n + ' MB';
const names = text => text.split(/[,，\n]/).map(n => n.trim()).filter(Boolean);
const linodePrice = (item, id) => item?.region_prices?.find(x => x.id === id) ?? item?.price ?? {};

function datacenters(raw, isDO) {
    return raw.filter(r => isDO ? r.available !== false : (!r.status || r.status === 'ok') &&
        r.site_type !== 'distributed' && (!r.capabilities || r.capabilities.includes('Linodes'))).map(r => {
        const id = isDO ? r.slug : r.id;
        const name = (r.name || r.label || id).split(',')[0];
        const city = name.replace(/ \d+$/, '');
        const flag = r.country || ({sgp:'sg',lon:'gb',ams:'nl',nyc:'us',sfo:'us',tor:'ca',fra:'de',blr:'in',syd:'au'})[id.slice(0,3)];
        return {id, name, label:(cities[city] || city) + name.slice(city.length), flag, raw:r};
    }).sort((a,b) => {
        const order = ['sg','jp','us','gb','de','au','in','nl','ca','id'];
        const rank = r => order.includes(r.flag) ? order.indexOf(r.flag) : 100;
        return rank(a) - rank(b) || a.name.localeCompare(b.name, 'en');
    });
}

function planOptions(all, region, availability, image, isDO) {
    const stock = availability.filter(a => a.region === region.id);
    const byId = new Map(stock.map(a => [a.plan, a.available]));
    const minDisk = isDO ? image?.min_disk_size : image?.size;
    return all.filter(p => {
        if (p.disk < minDisk || p.available === false) return false;
        if (isDO) {
            return (!p.regions || p.regions.includes(region.id)) &&
                (!region.raw.sizes || region.raw.sizes.includes(p.slug));
        }
        return !stock.length || byId.get(p.id);
    }).map(p => {
        const price = isDO ? {monthly:p.price_monthly, hourly:p.price_hourly} : linodePrice(p, region.id);
        const family = (isDO ? (p.gpu_info?.count ? 'gpu' : p.description) : p.class) || '其他';
        if (isDO && family === 'gpu' && !price.monthly) delete price.monthly;
        return {
            id:isDO ? p.slug : p.id, label:p.label || p.slug, family:families[family] || family,
            cpu:p.vcpus, memory:p.memory, disk:isDO ? p.disk : p.disk / 1024, gpu:isDO && family === 'gpu',
            transfer:p.transfer == null ? '—' : (isDO ? p.transfer + ' TB' : p.transfer + ' GB'),
            backup:isDO ? {} : linodePrice(p.addons?.backups, region.id), ...price,
        };
    }).sort((a,b) => (a.hourly ?? a.monthly / 672) - (b.hourly ?? b.monthly / 672));
}

function imageOptions(raw, source, region, isDO) {
    return raw.filter(i => {
        if (i.status && i.status !== 'available') return false;
        if (isDO) return i.resource_type !== 'volume' && (!i.regions?.length || i.regions.includes(region.id));
        if (i.deprecated || !i.id.startsWith(source === 'private' ? 'private/' : 'linode/')) return false;
        // Replication locations are not a deployment allowlist for private Linode images.
        return true;
    }).map(i => {
        const id = String(isDO ? i.slug || i.id : i.id);
        const vendor = source === 'distribution' ? (i.distribution || i.vendor || '') : '';
        const name = i.name || i.label || id;
        return {id, label:(vendor && !name.toLowerCase().startsWith(vendor.toLowerCase()) ? vendor + ' ' : '') + name,
            vendor, min_disk_size:i.min_disk_size, size:i.size, capabilities:i.capabilities};
    }).sort((a,b) => a.label.localeCompare(b.label, 'en', {numeric:true}));
}

function validateNames(list, isDO) {
    if (!list.length || list.length > 10 || new Set(list).size !== list.length) return '请填写 1 至 10 个不同的实例名称';
    if (isDO) {
        if (list.some(n => !/^[a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,253}[a-zA-Z0-9])?$/.test(n)))
            return '名称最长 255 个字符，首尾为字母或数字，中间可含点和连字符';
    } else if (list.some(n => n.length > 64 || !/^[a-zA-Z]((?!--|__|\.\.)[a-zA-Z0-9_.-])+[a-zA-Z0-9]$/.test(n))) {
        return '名称需 3 至 64 位，以字母开头，字母或数字结尾，可含不相邻重复的 - _ .';
    }
    return '';
}

export async function renderCreate(ctx) {
    const {el, account, isDO, query, mutate, icon, escape:esc, navigate, toast, confirm} = ctx;
    const $ = selector => el.querySelector(selector);
    const list = selector => Array.from(el.querySelectorAll(selector));
    const opt = (id, text, selected) => '<option value="' + esc(id) + '"' + option(id, selected) + '>' + esc(text) + '</option>';
    const warn = msg => '<p class="cc-warning">' + icon('circle-alert') + '<span>' + esc(msg) + '</span></p>';
    const title = (glyph, text) => '<h3>' + icon(glyph) + text + '</h3>';
    const spin = '<div class="cc-wait">' + icon('loader-circle') + '正在获取云端配置…</div>';
    const steps = ['地区与镜像','实例规格','部署设置'];
    const sources = isDO ? {distribution:'系统镜像',application:'应用市场',private:'私有镜像',snapshots:'快照'}
        : {distribution:'系统镜像',private:'私有镜像'};
    let step = 0, expanded = false, submitting = false, extraLoaded = false, extraPending = false;
    let region, plan, image, choices = [], category = '', source = 'distribution', requestId = 0;
    let vpcs = [], keys = [], volumes = [], firewallOptions = [], interfaceSettings = null, netVersion = 0, networkRegion = '';
    let regions, plans, stock = [], stockError = '', catalog = {};

    el.innerHTML = '<div class="cc-wizard box">' + spin + '</div>';
    try {
        let raw;
        [raw, plans, catalog.distribution, stock] = await Promise.all([
            query('regions'), query('plans'), query('images'),
            isDO ? [] : query('availability').catch(e => { stockError = e.message; return []; }),
        ]);
        regions = datacenters(raw, isDO);
        if (!isDO) catalog.private = catalog.distribution;
        region = regions[0];
        if (!region || !plans.length) throw Error('当前账户未返回可用地区或实例规格');
    } catch (e) {
        el.innerHTML = '<div class="cc-wizard cc-load box">' + warn(e.message) +
            '<button class="btnx" type="button">' + icon('refresh-cw') + '重试</button></div>';
        $('button').onclick = () => renderCreate(ctx);
        return;
    }

    el.innerHTML = `<div class="cc-wizard">
        <div class="cc-flow">
            <div class="cc-main box">
                <nav class="cc-steps" aria-label="创建步骤">${steps.map((name,i) =>
                    '<button type="button" data-step="'+i+'"><span>'+(i+1)+'</span>'+name+'</button>').join('')}</nav>
                <section class="cc-stage" data-stage="0">
                    <div class="cc-row">${title('map-pin','选择地区')}
                        <input class="cc-search" type="search" aria-label="搜索地区" placeholder="搜索城市或区域代码">
                    </div>
                    <div class="cc-regions" role="group" aria-label="可用地区"></div>
                    <button type="button" class="cc-more"></button>
                    <hr>
                    ${title('layers','选择镜像')}
                    <div class="cc-modes" role="group" aria-label="镜像来源">${Object.entries(sources).map(([key,name]) =>
                        '<button type="button" data-source="'+key+'">'+name+'</button>').join('')}</div>
                    <div class="cc-images"></div>
                </section>
                <section class="cc-stage" data-stage="1" hidden>
                    <div class="cc-row">${title('cpu','选择实例规格')}
                        <select class="cc-family" aria-label="规格类型"></select>
                    </div>
                    ${stockError ? warn('无法核对区域库存，实际可用性以提交结果为准。' + stockError) : ''}
                    <div class="cc-plans"></div>
                    <p class="cc-hint">仅显示符合当前地区与镜像要求的规格，价格为美元。</p>
                </section>
                <section class="cc-stage" data-stage="2" hidden>
                    ${title('server','实例信息')}
                    <div class="cc-pair">
                        <label>实例名称<input class="cc-names" placeholder="web-01, web-02" autocomplete="off" autocapitalize="off"></label>
                        <label>标签（可选）<input class="cc-tags" placeholder="web, production" autocomplete="off"></label>
                    </div>
                    <p class="cc-hint">多个名称或标签用逗号分隔，一次最多创建 10 台。</p>
                    <hr>
                    ${title('key-round','登录方式')}
                    <div class="cc-modes cc-auth" role="group" aria-label="登录方式">
                        <button type="button" data-auth="ssh">SSH 密钥</button>
                        ${isDO ? '<button type="button" data-auth="email">邮件密码</button>' :
                            '<button type="button" data-auth="profile">个人默认密码</button><button type="button" data-auth="password">设置密码</button>'}
                    </div>
                    <div data-login="ssh">
                        <div class="cc-keys"></div>
                        ${isDO ? '' : '<label>补充公钥（可选）<textarea class="cc-pub" rows="2" placeholder="每行一条 OpenSSH 公钥"></textarea></label>'}
                    </div>
                    ${isDO ? '<p class="cc-hint" data-login="email" hidden>未注入 SSH 密钥。请按镜像说明和账户邮件完成登录，部分自定义镜像可能无法通过密码登录。</p>' :
                        '<div data-login="profile" hidden><p class="cc-hint">使用<a href="/user/profile" target="_blank" rel="noopener">个人资料</a>中设置的默认登录密码。</p></div>' +
                        '<label data-login="password" hidden>Root 密码<input type="password" autocomplete="new-password" class="cc-root" minlength="7" maxlength="128" placeholder="7 至 128 个字符"></label>'}
                    <hr>
                    ${title('network','网络与备份')}
                    <div class="cc-extra"></div><div class="cc-net"></div>
                    <div class="cc-switches">
                        ${isDO ?
                            '<label><input type="checkbox" class="cc-public" checked> 公网访问</label><label><input type="checkbox" class="cc-ipv6"> 启用 IPv6</label><label><input type="checkbox" class="cc-monitor" checked> 监控代理</label>' :
                            '<label><input type="checkbox" class="cc-private"> 传统私有 IPv4</label><label><input type="checkbox" class="cc-boot" checked> 创建后启动</label>'}
                        <label><input type="checkbox" class="cc-backup"> 自动备份（付费）</label>
                    </div>
                    <div class="cc-network-note"></div>
                    <details class="cc-data">
                        <summary>${icon('square-terminal')} 初始化脚本 <span>cloud-init</span>${icon('chevron-down')}</summary>
                        <textarea class="cc-script" aria-label="初始化脚本" rows="6" spellcheck="false" placeholder="#cloud-config"></textarea>
                        <p class="cc-hint">脚本交由实例在首次启动时执行。请勿填写长期密钥。</p>
                    </details>
                </section>
            </div>
            <aside class="cc-review box">
                ${title('list-checks','配置摘要')}
                <div class="cc-summary"></div>
                <div class="cc-gpu"></div>
                <div class="cc-feedback" role="alert"></div>
                <div class="cc-actions"><button class="btnx cc-prev" type="button">上一步</button>
                <button class="btnx primary cc-next" type="button"></button></div>
            </aside>
        </div>
    </div>`;

    function showRegions() {
        const search = $('.cc-search').value.trim().toLowerCase();
        const matches = regions.filter(r => [r.label,r.id,r.name,r.flag].join(' ').toLowerCase().includes(search));
        const visible = search || expanded ? matches : matches.slice(0,6);
        if (!search && !visible.includes(region)) visible[visible.length - 1] = region;
        $('.cc-regions').innerHTML = visible.map(r => {
            const flag = /^[a-z]{2}$/i.test(r.flag || '') ? String.fromCodePoint(...r.flag.toUpperCase().split('').map(c => c.charCodeAt(0) + 127397)) : icon('globe');
            return `<label class="cc-choice"><input type="radio" name="cc-region" value="${esc(r.id)}"${chip(r,region)}>
                <span class="cc-flag" aria-hidden="true">${flag}</span><span>${esc(r.label)}<small>${esc(r.id)}</small></span>${icon('check')}</label>`;
        }).join('') || '<p class="cc-hint">未找到匹配的地区</p>';
        $('.cc-more').hidden = !!search || regions.length <= 6;
        $('.cc-more').innerHTML = (expanded ? '收起' : '展开全部 ' + regions.length + ' 个地区') + icon('chevron-down');
        $('.cc-more').setAttribute('aria-expanded', String(expanded));
    }

    async function showImages() {
        const token = ++requestId;
        list('[data-source]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.source === source)));
        if (!(source in catalog)) {
            $('.cc-images').innerHTML = spin;
            image = plan = null;
            review();
            const selected = source;
            try {
                catalog[selected] = await (selected === 'snapshots' ? query('snapshots') : query('images', {type:selected}));
            } catch (e) {
                if (requestId === token) $('.cc-images').innerHTML = warn(e.message);
                return;
            }
            if (requestId !== token) return;
        }
        const images = imageOptions(catalog[source], source, region, isDO);
        image = images.find(i => i.id === image?.id) || images.find(i => /ubuntu.*24[.-]?04/i.test(i.label)) || images[0];
        $('.cc-images').innerHTML = image ?
            '<label>镜像版本<select class="cc-image">' + images.map(i => opt(i.id,i.label + (source === 'distribution' ? '' : ' · ' + i.id),image.id)).join('') +
            '</select></label>' : '<p class="cc-hint">该地区暂无可用镜像，请更换地区或镜像来源。</p>';
        if (image) $('.cc-image').onchange = e => {
            image = images.find(i => i.id === e.target.value);
            showPlans();
        };
        showPlans();
    }

    function showPlans() {
        choices = image ? planOptions(plans,region,stock,image,isDO) : [];
        const families = Array.from(new Set(choices.map(p => p.family)));
        if (!families.includes(category)) category = '';
        const filtered = choices.filter(p => !category || category === p.family);
        plan = filtered.find(p => p.id === plan?.id) || filtered[0];
        $('.cc-family').innerHTML = opt('','全部类型',category) + families.map(f => opt(f,f,category)).join('');
        $('.cc-plans').innerHTML = plan ? `<div class="cc-plan-head"><span>规格</span><span>vCPU</span><span>内存</span><span>磁盘</span><span>流量</span><span>价格</span></div>
            ${filtered.map(p => `<label class="cc-plan">
                <span><input type="radio" name="cc-plan" value="${esc(p.id)}"${chip(p,plan)}><span>${esc(p.label)}<small>${esc(p.family)}</small></span></span>
                <span>${esc(p.cpu)}<small> vCPU</small></span><span>${esc(memory(p.memory))}</span>
                <span>${esc(p.disk)} GB<small> 磁盘</small></span><span>${esc(p.transfer)}<small> 流量</small></span>
                <span>${p.monthly != null ? money(p.monthly) + '/月' : ''}<small>${p.hourly != null ? money(p.hourly) + '/时' : ''}</small></span>
                </label>`).join('')}` : warn('当前镜像或地区没有匹配的实例规格，请更换镜像或地区。');
        review();
    }

    function price() {
        if (!plan) return '—';
        const n = Math.max(1,names($('.cc-names').value).length);
        const unit = plan.monthly != null ? 'monthly' : 'hourly';
        if (plan[unit] == null) return '以云端为准';
        return money((+plan[unit] + ($('.cc-backup').checked ? Number(plan.backup[unit] || 0) : 0)) * n) +
            (unit === 'monthly' ? ' / 月' : ' / 小时');
    }

    function review() {
        const n = names($('.cc-names').value).length || 1;
        const backup = $('.cc-backup').checked;
        const rows = [['账户',account.label],['地区',region.label + ' · ' + region.id],['镜像',image?.label || '待选择'],
            ['规格',plan?.label || '待选择'],['数量', n + ' 台']];
        $('.cc-summary').innerHTML = '<dl>' + rows.map(([k,v]) => '<div><dt>' + k + '</dt><dd>' + esc(v) + '</dd></div>').join('') + '</dl>' +
            '<div class="cc-price"><span>预估费用</span><strong>' + price() + '</strong></div><p class="cc-hint">' +
            (backup ? (isDO || !plan?.backup?.monthly ? '自动备份费用另计。' : '已包含自动备份。') : '') +
            '税费、流量超额等费用以云端账单为准。</p>';
        $('.cc-next').disabled = submitting || !image || (step > 0 && !plan) || (step === 2 && extraPending);
        if (isDO) {
            $('.cc-gpu').innerHTML = plan?.gpu ? warn('GPU 实例建议使用已安装驱动的镜像。临时磁盘不在备份范围内。') : '';
            $('[data-auth="email"]').disabled = !!plan?.gpu;
            if (plan?.gpu) loginMode('ssh');
        }
        if (isDO && $('.cc-volume')) {
            $('.cc-volume').disabled = n > 1;
            if (n > 1) $('.cc-volume').value = '';
        }
    }

    function loginMode(mode) {
        list('[data-auth]').forEach(b => b.setAttribute('aria-pressed',String(b.dataset.auth === mode)));
        list('[data-login]').forEach(b => b.hidden = b.dataset.login !== mode);
    }

    function network() {
        if (!extraLoaded || networkRegion === region.id) return;
        networkRegion = region.id;
        netVersion++;
        const networks = vpcs.filter(v => v.region === region.id);
        const vpcSelect = '<label>VPC 网络<select class="cc-vpc">' + opt('',isDO ? '地区默认网络' : '不加入 VPC') +
            networks.map(v => opt(v.id, (v.name || v.label) + (v.default ? ' · 默认' : ''))).join('') + '</select></label>';
        if (isDO) {
            const available = volumes.filter(v => v.region?.slug === region.id && !v.droplet_ids?.length);
            $('.cc-net').innerHTML = '<div class="cc-pair">' + vpcSelect +
                '<label>挂载云硬盘（仅单台）<select class="cc-volume">' + opt('', '不挂载') +
                available.map(v => opt(v.id, v.name + ' · ' + v.size_gigabytes + ' GB')).join('') + '</select></label></div>';
        } else {
            const legacyOnly = interfaceSettings?.linode === false;
            const modernOnly = interfaceSettings?.legacy_config === false;
            const hint = legacyOnly ? '账户仅允许传统配置。本向导的 VPC 子网选项需要新版网卡。'
                : modernOnly ? '账户仅允许新版网卡。如需私网，请选择 VPC 子网。'
                : interfaceSettings?.default ? '已按账户默认网卡类型选择。VPC 使用新版网卡，传统私有 IPv4 使用传统配置。'
                : '无法读取账户网卡设置。请按账户支持的类型选择。VPC 使用新版网卡，传统私有 IPv4 使用传统配置。';
            $('.cc-net').innerHTML = '<div class="cc-pair">' + vpcSelect +
                '<label>公网防火墙<select class="cc-firewall">' + opt('', '使用账户默认设置') +
                firewallOptions.filter(f => f.status === 'enabled').map(f => opt(f.id, f.label)).join('') +
                '</select></label></div><div class="cc-subnets"></div>' +
                '<div class="cc-pair cc-nic-mode" hidden><label>防火墙关联方式<select class="cc-interface">' +
                (interfaceSettings?.default ? '' : opt('', '请选择关联方式')) +
                (legacyOnly ? '' : opt('linode', '新版网卡 · 关联公网接口')) +
                (modernOnly ? '' : opt('legacy_config', '传统配置 · 关联整台实例')) +
                '</select></label></div><p class="cc-hint">' + hint + '</p>';
            const legacy = $('.cc-private');
            $('.cc-interface').value = interfaceSettings?.default || '';
            $('.cc-vpc').disabled = legacyOnly;
            legacy.disabled = modernOnly;
            if (modernOnly) legacy.checked = false;
            const showMode = () => {
                $('.cc-nic-mode').hidden = !$('.cc-firewall').value || !!$('.cc-vpc').value || legacy.checked;
            };
            legacy.onchange = $('.cc-firewall').onchange = showMode;
            $('.cc-vpc').onchange = async e => {
                const id = e.target.value;
                const token = ++netVersion;
                legacy.disabled = modernOnly || !!id;
                if (id) legacy.checked = false;
                showMode();
                const target = $('.cc-subnets');
                target.innerHTML = id ? spin : '';
                if (!id) return;
                try {
                    const subnets = await query('subnets',{id});
                    if (token !== netVersion) return;
                    target.innerHTML = subnets.length ? '<label>VPC 子网（使用新版网卡）<select class="cc-subnet">' +
                        subnets.map(s => opt(s.id, s.label + ' · ' + s.ipv4)).join('') + '</select></label>' :
                        warn('该 VPC 暂无子网，请先创建子网或切换网络。');
                } catch (e) {
                    if (token === netVersion) target.innerHTML = warn(e.message);
                }
            };
        }
        review();
    }

    async function extras() {
        if (extraLoaded) return network();
        if (extraPending) return;
        extraPending = true;
        $('.cc-keys').innerHTML = $('.cc-net').innerHTML = spin;
        review();
        const errors = [];
        const load = (resource, label) => query(resource).catch(e => {
            errors.push(label + '读取失败。' + e.message);
            return [];
        });
        [keys,vpcs,volumes,firewallOptions,interfaceSettings] = await Promise.all([
            load('keys','SSH 密钥'), load('vpcs','VPC'),
            isDO ? load('volumes','云硬盘') : [],
            isDO ? [] : load('firewalls','防火墙'),
            isDO ? null : query('interface_settings').catch(() => null),
        ]);
        if (!el.isConnected) return;
        extraPending = false;
        extraLoaded = true;
        $('.cc-keys').innerHTML = keys.map((key,i) =>
            `<label><input type="checkbox" value="${i}"><span>${esc(key.name || key.label)}<small>${esc(key.fingerprint || ('ID ' + key.id))}</small></span></label>`
        ).join('') || '<p class="cc-hint">暂无可选公钥。请先添加 SSH 密钥或切换登录方式。</p>';
        $('.cc-extra').innerHTML = errors.map(warn).join('');
        network();
    }

    function deployment(batch) {
        const tags = Array.from(new Set(names($('.cc-tags').value)));
        const userData = $('.cc-script').value;
        const payload = {region:region.id, image:image.id, tags};
        const mode = $('[data-auth][aria-pressed="true"]').dataset.auth;
        if (userData.trim()) payload.user_data = userData;
        if (mode === 'ssh') {
            const selected = list('.cc-keys input:checked').map(input => keys[input.value]);
            const keyList = isDO ? selected.map(k => k.id) : Array.from(new Set([
                ...selected.map(k => k.ssh_key), ...$('.cc-pub').value.split('\n').map(s => s.trim()).filter(Boolean)
            ]));
            if (!keyList.length) throw Error('请选择 SSH 密钥或切换登录方式');
            payload[isDO ? 'ssh_keys' : 'authorized_keys'] = keyList;
        } else if (mode === 'profile') {
            payload.default_password = true;
        } else if (mode === 'password') {
            payload.root_pass = $('.cc-root').value;
            if (payload.root_pass.length < 7 || payload.root_pass.length > 128) throw Error('Root 密码长度需为 7 至 128 个字符');
        }
        const vpc = $('.cc-vpc').value;
        const backup = $('.cc-backup').checked;
        if (isDO) {
            Object.assign(payload, {size:plan.id, public_networking:$('.cc-public').checked, ipv6:$('.cc-ipv6').checked, monitoring:$('.cc-monitor').checked, backups:backup});
            if (vpc) payload.vpc_uuid = vpc;
            if (batch.length === 1 && $('.cc-volume').value) payload.volumes = [$('.cc-volume').value];
            if (batch.length > 1) payload.names = batch;
            else payload.name = batch[0];
        } else {
            Object.assign(payload, {type:plan.id, booted:$('.cc-boot').checked, private_ip:$('.cc-private').checked, backups_enabled:backup});
            if ($('.cc-firewall').value) payload.firewall_id = $('.cc-firewall').value;
            if (vpc) {
                payload.subnet_id = $('.cc-subnet')?.value;
                if (!payload.subnet_id) throw Error('当前 VPC 需要一个有效子网');
                payload.interface_generation = 'linode';
            } else if (payload.private_ip) payload.interface_generation = 'legacy_config';
            else if (payload.firewall_id) {
                payload.interface_generation = $('.cc-interface').value;
                if (!payload.interface_generation) throw Error('请按账户的网卡类型选择防火墙关联方式');
            }
        }
        return payload;
    }

    async function submit() {
        const batch = names($('.cc-names').value);
        const invalid = validateNames(batch,isDO);
        const feedback = $('.cc-feedback');
        feedback.innerHTML = '';
        if (invalid) {
            $('.cc-names').focus();
            feedback.innerHTML = warn(invalid);
            return;
        }
        submitting = true;
        $('.cc-flow').inert = true;
        const completed = [];
        try {
            const payload = deployment(batch);
            const extra = $('.cc-summary .cc-hint').textContent + (payload.public_networking === false ? '\n仅启用私网，之后无法直接分配公网地址。' : '');
            const mode = $('[data-auth][aria-pressed="true"]').textContent;
            const message = `将在 ${account.label}（#${account.id}）的 ${region.label}（${region.id}）创建 ${batch.length} 台实例。\n${batch.join('、')}\n${image.label} · ${plan.label} · ${mode}\n${$('.cc-backup').checked ? '已勾选付费备份。' : ''}预估 ${price()}。${extra}`;
            if (!await confirm({title:'确认创建并计费', message, confirmText:'创建 ' + batch.length + ' 台'}) || !el.isConnected) return;
            if (isDO) {
                $('.cc-next').textContent = '正在创建…';
                const result = await mutate('create',payload);
                if (batch.length > 1 && (!Array.isArray(result) || result.length !== batch.length)) {
                    throw Error('批量创建返回的实例数量不符，请先到实例列表核对，避免重复计费。');
                }
            } else {
                for (const label of batch) {
                    if (!el.isConnected) return;
                    $('.cc-next').textContent = `提交中 ${completed.length + 1}/${batch.length}`;
                    await mutate('create',{...payload,label});
                    completed.push(label);
                }
            }
            if (!el.isConnected) return;
            toast('已提交 ' + batch.length + ' 台实例的创建请求，请刷新查看部署进度');
            navigate(plan.gpu ? 'gpus' : 'instances');
        } catch (e) {
            if (!el.isConnected) return;
            if (completed.length) {
                $('.cc-names').value = batch.slice(completed.length).join(', ');
                feedback.innerHTML = warn('已提交 ' + completed.join('、') + '。其余实例已暂停，核对云端后再重试。' + e.message);
            } else feedback.innerHTML = warn(e.message);
        } finally {
            submitting = false;
            if (el.isConnected) {
                $('.cc-flow').inert = false;
                $('.cc-next').textContent = '创建实例';
                review();
            }
        }
    }

    function setStep(i) {
        if (submitting || (i > 0 && !image) || (i > 1 && !plan)) return;
        step = i;
        list('[data-stage]').forEach(node => node.hidden = Number(node.dataset.stage) !== i);
        list('[data-step]').forEach((button,n) => {
            button.disabled = n > i;
            button.setAttribute('aria-current', n === i ? 'step' : 'false');
            button.querySelector('span').innerHTML = n < i ? icon('check') : String(n+1);
        });
        $('.cc-next').textContent = i === 2 ? '创建实例' : '下一步';
        $('.cc-prev').textContent = i === 0 ? '取消' : '上一步';
        $('.cc-feedback').innerHTML = '';
        if (i === 2) extras();
        review();
        if (el.getBoundingClientRect().top < 56) $('.cc-wizard').scrollIntoView({block:'start'});
    }

    $('.cc-search').oninput = showRegions;
    $('.cc-more').onclick = () => { expanded = !expanded; showRegions(); };
    $('.cc-regions').onchange = e => {
        region = regions.find(r => r.id === e.target.value);
        showImages();
    };
    $('.cc-family').onchange = e => { category = e.target.value; showPlans(); };
    $('.cc-plans').onchange = e => {
        plan = choices.find(p => p.id === e.target.value);
        review();
    };
    list('[data-source]').forEach(b => b.onclick = () => { source = b.dataset.source; showImages(); });
    list('[data-auth]').forEach(b => b.onclick = () => loginMode(b.dataset.auth));
    list('[data-step]').forEach(b => b.onclick = () => setStep(Number(b.dataset.step)));
    $('.cc-backup').onchange = $('.cc-names').oninput = review;
    if (isDO) $('.cc-public').onchange = e => {
        const privateOnly = !e.target.checked;
        $('.cc-ipv6').disabled = privateOnly;
        if (privateOnly) $('.cc-ipv6').checked = false;
        $('.cc-network-note').innerHTML = privateOnly ? warn('当前仅启用私网，创建后无法直接为此实例分配公网地址。请确认可以通过 VPC 连接。') : '';
    };
    $('.cc-prev').onclick = () => step ? setStep(step-1) : navigate('instances');
    $('.cc-next').onclick = () => step === 2 ? submit() : setStep(step+1);
    loginMode('ssh');
    showRegions();
    setStep(0);
    await showImages();
}
