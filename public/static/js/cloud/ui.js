const opts = JSON.parse(document.getElementById('cloud-options').textContent);
export const {provider, accounts, proxies} = opts;
export const isDO = provider === 'digitalocean';
export const title = isDO ? 'DigitalOcean' : 'Linode';
export const root = '/user/' + provider;
export const server = '/user/server/' + provider;
export const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({
    '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'
})[c]);
export const icon = key => `<svg class="ico" aria-hidden="true"><use href="/static/img/icons.svg#${key}"/></svg>`;
export const btn = (action, text, glyph, style = '') =>
    `<button type="button" class="btnx ${style}" data-act="${action}">${glyph ? icon(glyph) : ''}${esc(text)}</button>`;
export const link = (action, text, style = '') =>
    `<button type="button" class="text-btn ${style}" data-act="${action}">${esc(text)}</button>`;
export const stamp = value => {
    if (!value) return '—';
    const date = new Date(typeof value === 'number' ? value * 1000 : String(value).replace(/T\d\d:\d\d:\d\d$/, '$&Z'));
    return isNaN(date.getTime()) ? '—' : date.toLocaleString('zh-CN', {hour12:false});
};
export const region = r => r.region?.slug || r.region || r.region_slug || '';
export const nameOf = r => r.name || r.label || r.domain || r.ip || r.address || r.id;
export const ipOf = r => isDO ? r.networks?.v4?.find(v=>v.type==='public')?.ip_address : r.ipv4?.find(ip=>!ip.startsWith('192.168.'));
export const statusLabel = value => {
    const states = {stopped:'已停止',deallocated:'已释放计算资源',pending:'启动中',terminated:'已终止','shutting-down':'终止中',
        deallocating:'释放中',starting:'启动中',stopping:'停止中',deleting:'删除中',unknown:'未知',active:'运行中',running:'运行中',off:'已关机',offline:'已关机',new:'创建中',booting:'启动中',rebooting:'重启中',
        shutting_down:'关机中',provisioning:'部署中',rebuilding:'重建中',enabled:'已启用',disabled:'已停用',available:'可用',
        completed:'已完成',successful:'成功',failed:'失败',errored:'出错',in_progress:'进行中',started:'进行中',locked:'已锁定',succeeded:'成功'};
    return states[value] || value || '未知';
};
export const status = value => {
    const color = ['running','active','available','enabled','completed','successful','succeeded'].includes(value) ? 'green' :
        ['errored','failed','locked'].includes(value) ? 'red' : ['off','offline','stopped','terminated','deallocated','disabled',null,undefined].includes(value) ? '' : 'amber';
    return `<span class="pill ${color}">${esc(statusLabel(value))}</span>`;
};

export async function request(url, method = 'GET', params = {}) {
    const write = method !== 'GET';
    const options = {method, cache:'no-store', headers:{'Accept':'application/json'}};
    if (write) {
        options.headers['Content-Type'] = 'application/json';
        options.headers['X-Cloud-Csrf'] = opts.csrf;
        options.body = JSON.stringify(params);
    } else if (Object.keys(params).length) url += '?' + new URLSearchParams(params);
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), write ? 120000 : 45000);
    let response, result;
    try {
        response = await fetch(url, {...options, signal:controller.signal});
        result = await response.json();
    } catch {
        if (response?.redirected) throw new Error('登录状态已过期，请重新登录');
        const reason = controller.signal.aborted ? '请求超时' : '未能读取云端响应';
        throw new Error(reason + (write ? '，操作结果未确认。请先刷新云端状态，避免重复提交或计费。' : '，请稍后刷新。'));
    } finally {
        clearTimeout(timer);
    }
    if (response.redirected) throw new Error('登录状态已过期，请重新登录');
    if (!response.ok || result?.status !== 1) {
        throw new Error(result?.content || '请求异常，请刷新确认结果（HTTP ' + response.status + '）');
    }
    return result.data;
}

export async function copyAddress(value) {
    try {
        await navigator.clipboard.writeText(value);
        toast('已复制公网 IPv4');
    } catch {
        // Only non-sensitive addresses may use a manual fallback.
        await form({title:'手动复制公网 IPv4', readOnly:true, confirmText:'关闭',
            message:'浏览器未允许自动复制，请选中下方地址手动复制。', content:'<pre class="cf-json">'+esc(value)+'</pre>'});
    }
}

export function toast(message, error = false) {
    document.querySelector('.cloud-toast')?.remove();
    const el = document.createElement('div');
    el.className = 'cloud-toast' + (error ? ' error' : '');
    el.setAttribute('role', 'status');
    el.textContent = message;
    document.body.append(el);
    setTimeout(() => el.remove(), error ? 7500 : 4000);
}

export function loading(target, text = '正在同步云端资源…') {
    target.innerHTML = `<div class="box feedback">${icon('loader-circle')}${esc(text)}</div>`;
}
export function failure(target, message, retry) {
    target.innerHTML = `<div class="box feedback error">${icon('circle-alert')}<strong>加载失败</strong>${esc(message)}${btn('retry','重新加载','refresh-cw')}</div>`;
    target.querySelector('button').onclick = retry;
}
export async function run(button, callback) {
    if (button.disabled) return;
    button.disabled = true;
    try { await callback(); }
    catch (error) { toast(error.message, true); }
    finally { button.disabled = false; }
}

function input(field) {
    const {key, label, type = 'text', value = '', options, placeholder = '', optional = false, help, min} = field;
    const attrs = `name="${key}" ${optional ? '' : 'required'} placeholder="${esc(placeholder)}"`;
    if (type === 'checkbox') return `<label class="cf-check"><input type="checkbox" name="${key}" ${value ? 'checked' : ''}>${esc(label)}</label>`;
    let control;
    if (options) {
        control = `<select ${attrs}>${options.map(item => {
            const [id, text] = Array.isArray(item) ? item : [item, item];
            return `<option value="${esc(id)}" ${String(value) === String(id) ? 'selected' : ''}>${esc(text)}</option>`;
        }).join('')}</select>`;
    } else if (type === 'textarea') control = `<textarea rows="4" ${attrs}>${esc(value)}</textarea>`;
    else control = `<input type="${type}" value="${esc(value)}" ${attrs} ${min != null ? 'min="' + Number(min) + '"' : ''} autocomplete="${type === 'password' ? 'new-password' : 'off'}">`;
    return `<label class="cf-field">${esc(label)}${optional ? '（选填）' : ''}${control}${help ? '<small>' + esc(help) + '</small>' : ''}</label>`;
}

// The operation runs inside the modal so validation errors never discard the form.
export function form({title, message, fields = [], confirmText = '确定', danger = false, submit, setup, content = '', readOnly = false}) {
    return new Promise(resolve => {
        const dialog = document.createElement('dialog');
        dialog.className = 'cloud-dialog';
        dialog.setAttribute('aria-label', title);
        dialog.innerHTML = `<form>
            <header><h2>${esc(title)}</h2><button class="ic-btn" type="button" data-close aria-label="关闭">${icon('x')}</button></header>
            <div class="cf-body">${message ? `<p class="cf-msg ${danger ? 'warn' : ''}">${esc(message)}</p>` : ''}
                ${content}${fields.map(input).join('')}<p role="alert" class="cf-error" hidden></p></div>
            <footer>${readOnly ? '' : '<button class="btnx" type="button" data-close>取消</button>'}<button class="btnx ${danger?'danger':'primary'}" type="submit">${esc(confirmText)}</button></footer>
        </form>`;
        const node = dialog.querySelector('form');
        const error = node.querySelector('.cf-error');
        const save = node.querySelector('[type=submit]');
        setup?.(node);
        dialog.querySelectorAll('[data-close]').forEach(b=>b.onclick=()=>{ if (!save.disabled) dialog.close(); });
        dialog.oncancel = e => { if (save.disabled) e.preventDefault(); };
        dialog.onclose = () => { dialog.remove(); resolve(dialog.returnValue === 'ok'); };
        node.onsubmit = async e => {
            e.preventDefault();
            if (save.disabled) return;
            const params = Object.fromEntries(new FormData(node));
            node.querySelectorAll('input[type=checkbox]:enabled').forEach(i=>params[i.name]=i.checked);
            save.disabled = true;
            error.hidden = true;
            save.textContent = '提交中…';
            try {
                if (submit) await submit(params);
                dialog.close('ok');
            } catch (err) {
                error.textContent = err.message;
                error.hidden = false;
                error.scrollIntoView({block:'nearest'});
            } finally { save.disabled = false; save.textContent = confirmText; }
        };
        document.body.append(dialog);
        dialog.showModal();
    });
}
export const confirmAction = options => form(options);

export function facts(pairs) {
    return `<dl class="cf-facts">${pairs.map(([label, value]) =>
        `<div><dt>${esc(label)}</dt><dd>${esc(value == null || value === '' ? '—' : value)}</dd></div>`).join('')}</dl>`;
}
export async function inspect(title, data) {
    const labels = {
        id:'ID', name:'名称', label:'名称', type:'类型', region:'区域', status:'状态', created:'创建时间',
        created_at:'创建时间', updated:'更新时间', updated_at:'更新时间', description:'说明', version:'版本',
        tags:'标签', ip:'IP 地址', ipv4:'IPv4', ipv6:'IPv6', address:'地址', gateway:'网关', public:'公开',
        size:'大小', size_gigabytes:'容量 (GB)', size_slug:'规格', disk:'磁盘 (GB)', memory:'内存 (MB)',
        vcpus:'vCPU', image:'镜像', filesystem:'文件系统', engine:'引擎', cluster_size:'集群规模',
        node_count:'节点数', tier:'服务等级', transfer:'流量', used:'已用', quota:'配额', amount:'金额'
    };
    const pairs = Object.entries(data).filter(([,value])=>value != null && (typeof value !== 'object'
        || (Array.isArray(value) && value.every(item=>typeof item !== 'object')))).map(([key,value])=>{
        const label = Object.hasOwn(labels,key) ? labels[key] : key.replaceAll('_',' ');
        if (key==='status') value = statusLabel(value);
        else if (['created','created_at','updated','updated_at'].includes(key)) value = stamp(value);
        else if (typeof value==='boolean') value = value ? '是' : '否';
        else if (Array.isArray(value)) value = value.join('、');
        return [label,value];
    });
    const json = `<pre class="cf-json">${esc(JSON.stringify(data, null, 2))}</pre>`;
    return form({title, readOnly:true, confirmText:'关闭', content:pairs.length
        ? facts(pairs) + `<details class="cf-source"><summary>查看原始数据</summary>${json}</details>` : json});
}

export function table(target, {rows, columns, heading, tools='', onAction, batchTools='', selectable=false, empty='暂无资源', filter, search='搜索名称、ID 或地址'}) {
    const limit = 15;
    let page = 0, visible, matches;
    const selected = new Set();
    target.innerHTML = `<section class="box cf-table"><header><div class="box-title"><h2>${esc(heading)}</h2><span class="count">${rows.length}</span></div>
        <div class="actions">${filter ? '<select aria-label="筛选状态"><option value="">全部状态</option>' + Array.from(new Set(rows.map(filter))).filter(Boolean).map(s => `<option value="${esc(s)}">${esc(statusLabel(s))}</option>`).join('') + '</select>' : ''}
        <label class="cf-search">${icon('search')}<input type="search" aria-label="搜索" placeholder="${esc(search)}"></label>${tools}</div></header>
        ${selectable ? `<div class="cf-batch" hidden><span></span>${btn('boot','开机','play')}${btn('shutdown','关机','power')}${btn('reboot','重启','rotate-cw')}${batchTools}</div>` : ''}
        <div class="cf-scroll"><table><thead><tr>${selectable ? '<th><input type="checkbox" aria-label="全选当页"></th>' : ''}
        ${columns.map(([label])=>'<th>'+esc(label)+'</th>').join('')}</tr></thead><tbody></tbody></table></div>
        <div class="cf-empty" hidden>${icon('layers')}<span></span></div><footer></footer></section>`;
    const body = target.querySelector('tbody'), footer = target.querySelector('footer');
    const all = target.querySelector('thead input'), batch = target.querySelector('.cf-batch');
    function sync() {
        if (!all) return;
        all.checked = visible.length > 0 && visible.every(r=>selected.has(r));
        all.indeterminate = !all.checked && visible.some(r=>selected.has(r));
        batch.hidden = !selected.size;
        batch.querySelector('span').textContent = '已选 ' + selected.size + ' 项';
    }
    function draw() {
        const needle = target.querySelector('input[type=search]').value.toLowerCase().trim();
        const choice = target.querySelector('header select')?.value;
        matches = rows.filter(r=>(!choice || filter(r)===choice) && (!needle || JSON.stringify(r).toLowerCase().includes(needle)));
        target.querySelector('.count').textContent = matches.length;
        visible = matches.slice(page*limit, page*limit + limit);
        body.innerHTML = visible.map((r,i)=>`<tr data-row="${i}">${selectable ? `<td><input type="checkbox" aria-label="选择 ${esc(nameOf(r))}" ${selected.has(r) ? 'checked' : ''}></td>` : ''}
            ${columns.map(([label, render])=>`<td data-label="${esc(label)}">${render(r)}</td>`).join('')}</tr>`).join('');
        const blank = target.querySelector('.cf-empty');
        blank.hidden = !!visible.length;
        blank.querySelector('span').textContent = rows.length ? '没有匹配的资源' : empty;
        footer.hidden = matches.length <= limit;
        footer.innerHTML = `共 ${matches.length} 项 · 第 ${page+1} 页 ${btn('prev','上一页')}${btn('next','下一页')}`;
        footer.firstElementChild.disabled = page === 0;
        footer.lastElementChild.disabled = (page+1)*limit >= matches.length;
        sync();
    }
    function reset() { page=0; selected.clear(); draw(); }
    target.querySelector('input[type=search]').oninput = reset;
    if (filter) target.querySelector('header select').onchange = reset;
    if (all) all.onchange = () => {
        visible.forEach(r=>all.checked ? selected.add(r) : selected.delete(r));
        draw();
    };
    body.onchange = e => {
        const row = visible[e.target.closest('tr').dataset.row];
        e.target.checked ? selected.add(row) : selected.delete(row);
        sync();
    };
    target.querySelector('section').onclick = e => {
        const button = e.target.closest('[data-act]');
        if (!button) return;
        const action = button.dataset.act;
        if (['prev','next'].includes(action)) { page += action==='prev' ? -1 : 1; draw(); return; }
        const row = visible[button.closest('tr')?.dataset.row];
        run(button,()=>onAction(action, row, [...selected], matches));
    };
    draw();
}
