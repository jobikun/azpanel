// Both providers replace the complete rule set in one write. Never drop an
// unsupported rule or attachment while editing another row.
const directions = ['inbound', 'outbound'];
const resources = {
    droplet_ids: 'Droplet ID',
    tags: '资源标签',
    load_balancer_uids: '负载均衡器 UUID',
    kubernetes_ids: 'Kubernetes 集群 UUID'
};
const targetKey = direction => direction === 'inbound' ? 'sources' : 'destinations';
const field = (parent, key) => parent.querySelector(`[name="${key}"]`);
const split = value => value.split(/[,，\s]+/).filter(Boolean);
const acceptsPorts = protocol => ['tcp', 'udp', '6', '17', '132'].includes(protocol.toLowerCase());
const unsupported = () => { throw new Error('防火墙含有暂不支持的规则或关联信息。为保留现有配置，请在服务商控制台编辑。'); };

function unpack(data, isDO) {
    const rules = {};
    for (const dir of directions) {
        const list = data[isDO ? dir + '_rules' : dir];
        if (!Array.isArray(list) && list !== null) unsupported();
        rules[dir] = list ?? [];
        if (!isDO) {
            rules[dir + '_policy'] = data[dir + '_policy'];
            if (!['ACCEPT', 'DROP'].includes(rules[dir + '_policy'])) unsupported();
        }
    }
    if (isDO) {
        for (const key of ['droplet_ids', 'tags']) {
            if (!Array.isArray(data[key]) && data[key] !== null) unsupported();
            rules[key] = data[key] ?? [];
        }
        rules.name = data.name;
    }
    return rules;
}

function readRow(row, dir, isDO) {
    const value = key => field(row, key).value.trim();
    if (row.dataset.ruleset) return { ruleset: Number(row.dataset.ruleset) };
    const protocol = value('protocol');
    const rule = { action: value('action'), protocol };
    const ports = acceptsPorts(protocol) ? value('ports').replace(/\s*,\s*/g, ',') : '0';
    if (isDO || ports !== '0') rule.ports = ports;

    const targets = {};
    const keys = isDO ? ['addresses', ...Object.keys(resources)] : ['ipv4', 'ipv6'];
    for (const key of keys) {
        const values = split(value(key));
        if (!values.length) continue;
        if (key === 'droplet_ids') {
            if (values.some(id => !/^[1-9]\d*$/.test(id) || !Number.isSafeInteger(Number(id)))) {
                field(row, key).focus();
                throw new Error('请填写有效的 Droplet ID，多个 ID 用逗号分隔。');
            }
            targets[key] = values.map(Number);
        } else if (!isDO) {
            targets[key] = values.map(ip => ip.includes('/') || ip.startsWith('pl::')
                ? ip : ip + (key === 'ipv4' ? '/32' : '/128'));
        } else {
            targets[key] = values;
        }
    }
    if (!Object.keys(targets).length) {
        field(row, keys[0]).focus();
        throw new Error(dir === 'inbound' ? '请指定入站流量来源。' : '请指定出站流量目标。');
    }
    rule[isDO ? targetKey(dir) : 'addresses'] = targets;
    if (!isDO) {
        if ((targets.ipv4?.length || 0) + (targets.ipv6?.length || 0) > 255) {
            throw new Error('每条规则最多可填写 255 个 IPv4 和 IPv6 地址或网段。');
        }
        for (const key of ['label', 'description']) {
            if (value(key)) rule[key] = value(key);
        }
    }
    return rule;
}

export async function renderFirewall(ctx, firewall) {
    const { el, isDO, escape: esc, icon, query, mutate, navigate, toast } = ctx;
    const editing = Boolean(firewall);
    const title = editing ? '编辑防火墙' : '创建防火墙';
    const load = () => query(isDO ? 'firewall' : 'firewall_rules', { id: firewall.id });
    const actions = isDO ? { allow: '允许', deny: '拒绝' } : { ACCEPT: '允许', DROP: '丢弃' };
    const protocols = isDO ? ['tcp', 'udp', 'icmp'] : ['TCP', 'UDP', 'ICMP', 'IPENCAP', 'ALL'];
    const back = () => navigate('firewalls');
    let original;

    function select(key, options, selected, label) {
        return `<select aria-label="${label}" name="${key}">${Object.entries(options).map(([value, text]) =>
            `<option value="${esc(value)}"${selected === value ? ' selected' : ''}>${esc(text)}</option>`).join('')}</select>`;
    }

    function section(dir) {
        const inbound = dir === 'inbound';
        const policy = dir + '_policy';
        return `<section class="box fw-section" data-direction="${dir}">
            <div class="fw-heading">
                <h2>${icon('arrow-right')}${inbound ? '入站规则' : '出站规则'} <span class="fw-count"></span></h2>
                ${isDO ? '' : `<label class="fw-policy">默认策略 ${select(policy, actions, original[policy], inbound ? '入站默认策略' : '出站默认策略')}</label>`}
                <button type="button" class="btnx" data-add="${dir}">${icon('plus')}添加规则</button>
            </div>
            <div class="fw-rows"></div>
            <p class="fw-empty">暂无${inbound ? '入站' : '出站'}规则${isDO ? '' : '，未匹配的流量按默认策略处理'}。</p>
        </section>`;
    }

    function addRow(dir, rule = null) {
        const row = document.createElement('div');
        row.className = 'fw-rule';
        const bar = `<div class="fw-tools">
            ${[['up', '上移'], ['down', '下移'], ['remove', '移除规则']].map(([key, label]) =>
                `<button type="button" data-move="${key}" aria-label="${label}" title="${label}">${icon(key === 'remove' ? 'trash-2' : 'chevron-down')}</button>`).join('')}
        </div>`;
        const list = el.querySelector(`[data-direction="${dir}"] .fw-rows`);
        if (!isDO && rule?.ruleset && Object.keys(rule).length === 1 && Number.isSafeInteger(rule.ruleset)) {
            row.dataset.ruleset = rule.ruleset;
            row.innerHTML = `<div class="fw-heading"><strong>引用规则集 #${rule.ruleset}</strong>${bar}</div>`;
            list.append(row);
            return;
        }
        const protocol = rule?.protocol ?? protocols[0];
        const action = rule?.action ?? Object.keys(actions)[0];
        const peer = dir === 'inbound' ? '来源' : '目标';
        const target = isDO ? targetKey(dir) : 'addresses';
        const addresses = rule?.[target] ?? {};
        const allowed = ['protocol', 'ports', 'action', target, ...isDO ? [] : ['label', 'description']];
        const addressKeys = isDO ? ['addresses', ...Object.keys(resources)] : ['ipv4', 'ipv6'];
        const choices = [...protocols];
        if (!isDO && /^\d{1,3}$/.test(protocol)) choices.push(protocol);
        if (rule && (!choices.includes(rule.protocol) || !Object.hasOwn(actions, action)
            || Object.keys(rule).some(key => !allowed.includes(key))
            || Object.entries(addresses).some(([key, items]) => !addressKeys.includes(key)
                || (items != null && !Array.isArray(items))))) unsupported();

        const input = (key, placeholder) =>
            `<input name="${key}" value="${esc((addresses[key] ?? []).join(', '))}" placeholder="${placeholder}" spellcheck="false">`;
        const extra = isDO
            ? Object.entries(resources).map(([key, label]) => `<label>${label}${input(key, '可选，多个用逗号分隔')}</label>`).join('')
            : `<label>规则名称<input name="label" minlength="3" maxlength="32" value="${esc(rule?.label ?? '')}"></label>
                <label>描述<input name="description" maxlength="100" value="${esc(rule?.description ?? '')}"></label>`;
        const expanded = isDO ? Object.keys(resources).some(key => addresses[key]?.length) : rule?.label || rule?.description;
        const ports = rule ? String(rule.ports ?? '0').replace(/^all$/, '0') : '';
        row.innerHTML = `<div class="fw-fields">
            <label>协议${select('protocol', Object.fromEntries(choices.map(p => [p, p.toUpperCase()])), protocol, '协议')}</label>
            <label>端口<input name="ports" value="${esc(ports)}" placeholder="${isDO ? '443 或 8000-8080' : '22, 443, 8000-8080'}" required></label>
            <label>${peer}${isDO ? ' IP / CIDR' : ' IPv4'}${input(addressKeys[0], '192.0.2.0/24')}</label>
            ${isDO ? '' : `<label>${peer} IPv6${input('ipv6', '2001:db8::/32')}</label>`}
            <label>操作${select('action', actions, action, '操作')}</label>
            ${bar}
        </div>
        <details${expanded ? ' open' : ''}>
            <summary>${isDO ? '其他' + peer + '资源' : '规则名称与描述'}</summary>
            <div class="fw-extra">${extra}</div>
        </details>`;
        const syncPorts = () => {
            const input = field(row, 'ports');
            input.disabled = !acceptsPorts(field(row, 'protocol').value);
            if (input.disabled) input.value = '';
            input.placeholder = input.disabled ? '不适用' : (isDO ? '443 或 8000-8080' : '22, 443, 8000-8080');
        };
        field(row, 'protocol').addEventListener('change', syncPorts);
        syncPorts();
        list.append(row);
        if (!rule) field(row, 'protocol').focus();
    }

    const form = document.createElement('form');
    form.className = `fw-editor fw-${isDO ? 'do' : 'linode'}`;
    const rowCount = () => form.querySelectorAll('.fw-rule').length;
    function refresh() {
        for (const panel of form.querySelectorAll('.fw-section')) {
            const count = panel.querySelectorAll('.fw-rule').length;
            panel.querySelector('.fw-count').textContent = count;
            panel.querySelector('[data-add]').disabled = rowCount() >= (isDO ? 50 : 25);
        }
    }

    el.textContent = '正在读取防火墙配置…';
    try {
        original = editing ? unpack(await load(), isDO)
            : { inbound: [], outbound: [], inbound_policy: 'DROP', outbound_policy: 'ACCEPT', tags: [], droplet_ids: [] };
        const name = editing ? (isDO ? original.name : firewall.label) : '';
        const assignment = editing
            ? (isDO ? `保存时保留已关联的 ${original.droplet_ids.length} 台 Droplet 和 ${original.tags.length} 个标签。` : '仅更新规则与默认策略，已关联的设备保持不变。')
            : '创建后可在防火墙列表中关联实例。';
        form.innerHTML = `<div class="fw-heading"><h1>${title}</h1><span>${esc(ctx.account.label)}</span></div>
            <div class="box fw-info">
                <label>防火墙名称<input name="name" minlength="${isDO ? 2 : 3}" maxlength="${isDO ? 255 : 32}" required value="${esc(name)}" placeholder="web-firewall" ${editing && !isDO ? 'readonly' : ''}></label>
                <p>${assignment}<br>${isDO ? '每条规则可填写一个端口或连续范围。入站与出站合计最多 50 条。' : '按顺序匹配，首条命中的规则生效。入站与出站合计最多 25 条。'}端口 0 表示全部，多个地址用逗号分隔。</p>
            </div>
            ${directions.map(section).join('')}
            <p class="fw-error" role="alert"></p>
            <div class="actions fw-submit">
                <button type="button" class="btnx" data-cancel>取消</button>
                <button type="submit" class="btnx primary">${icon('save')}${editing ? '保存更改' : title}</button>
            </div>`;
        el.replaceChildren(form);
        for (const dir of directions) {
            for (const rule of original[dir]) addRow(dir, rule);
        }
        refresh();
    } catch (error) {
        el.innerHTML = `<div class="box fw-info"><p role="alert">${esc(error.message)}</p><button type="button" class="btnx">返回列表</button></div>`;
        el.querySelector('button').onclick = back;
        return;
    }

    form.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button || button.disabled) return;
        if (button.hasAttribute('data-cancel')) return back();
        if (button.dataset.add) addRow(button.dataset.add);
        const move = button.dataset.move;
        if (move) {
            const row = button.closest('.fw-rule');
            if (move === 'remove') row.remove();
            if (move === 'up') row.previousElementSibling?.before(row);
            if (move === 'down') row.nextElementSibling?.after(row);
        }
        refresh();
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (form.inert) return;
        const errorBox = form.querySelector('.fw-error');
        errorBox.textContent = '';
        try {
            if (isDO && !rowCount()) throw new Error('请至少添加一条防火墙规则。');
            const name = field(form, 'name').value.trim();
            if (isDO && !/^[a-zA-Z0-9][a-zA-Z0-9.-]+$/.test(name)) {
                throw new Error('名称至少 2 个字符，以字母或数字开头，只可包含字母、数字、点和短横线。');
            }
            const body = editing ? { id: firewall.id } : {};
            if (isDO) Object.assign(body, { name, tags: original.tags, droplet_ids: original.droplet_ids });
            else {
                if (!editing) body.label = name;
                body.rules = {};
            }
            for (const dir of directions) {
                const rows = form.querySelectorAll(`[data-direction="${dir}"] .fw-rule`);
                const rules = Array.from(rows, row => readRow(row, dir, isDO));
                if (isDO) body[dir + '_rules'] = rules;
                else {
                    body.rules[dir] = rules;
                    body.rules[dir + '_policy'] = field(form, dir + '_policy').value;
                }
            }

            form.inert = true;
            const action = editing ? (isDO ? 'update_firewall' : 'update_firewall_rules') : 'create_firewall';
            if (editing) {
                const approved = await ctx.confirm({
                    title: '保存防火墙更改？',
                    message: '将替换完整的入站与出站规则，并影响关联的资源。请确认已保留所需的管理连接。',
                    confirmText: '保存更改', danger: true
                });
                if (!approved || !form.isConnected) return;
                const latest = unpack(await load(), isDO);
                if (JSON.stringify(latest) !== JSON.stringify(original)) {
                    throw new Error('云端配置已更新。请返回列表重新打开防火墙，核对最新规则后再保存。');
                }
            }
            if (!form.isConnected) return;
            await mutate(action, body);
            toast(editing ? '防火墙更改已提交' : '防火墙已创建');
            if (form.isConnected) back();
        } catch (error) {
            errorBox.textContent = error.message;
        } finally {
            form.inert = false;
        }
    });
}
