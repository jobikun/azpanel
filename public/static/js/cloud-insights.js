// Provider timestamps are seconds on DigitalOcean and milliseconds on Linode.
function samples(values) {
    if (!Array.isArray(values)) return [];
    // The Linode OpenAPI example wraps each sample in a single-item array.
    return values.map(point => Array.isArray(point?.[0]) ? point[0] : point)
        .filter(point => Array.isArray(point) && point[1] != null && point[1] !== '')
        .map(([time, value]) => [Number(time) * (time < 1e11 ? 1000 : 1), Number(value)])
        .filter(([time, value]) => Number.isFinite(time) && time > 0 && Number.isFinite(value))
        .sort((a, b) => a[0] - b[0]);
}

// DigitalOcean reports cumulative CPU seconds by mode. Derive utilization from
// adjacent samples, discarding incomplete intervals and counter resets.
function cpuUsage(series) {
    const modes = series.map(row => ({mode:row.metric?.mode ?? row.metric?.['cpu.mode'], values:row.values})).filter(row => row.mode);
    if (!modes.some(row => row.mode === 'idle')) return [];
    const intervals = new Map();
    for (const row of modes) {
        const values = samples(row.values);
        for (let i = 1; i < values.length; ++i) {
            const [time, value] = values[i];
            const [start, previous] = values[i - 1];
            const delta = value - previous;
            if (delta < 0 || time === start) continue;
            const slot = intervals.get(time) ?? {start, count: 0, idle: 0, total: 0};
            if (slot.start !== start) continue;
            slot.total += delta;
            if (row.mode === 'idle') slot.idle += delta;
            slot.count++;
            intervals.set(time, slot);
        }
    }
    return [...intervals].filter(([, slot]) => slot.count === modes.length && slot.total > 0)
        .map(([time, slot]) => [time, 100 * (1 - slot.idle / slot.total)]);
}

const linodeMetrics = [
    ['cpu', 'CPU 使用率', '%'], ['io.io', '磁盘 I/O', '块'], ['io.swap', '交换分区', '块'],
    ['netv4.in', 'IPv4 入站', 'Mbps'], ['netv4.out', 'IPv4 出站', 'Mbps'],
    ['netv4.private_in', 'IPv4 私网入站', 'Mbps'], ['netv4.private_out', 'IPv4 私网出站', 'Mbps'],
    ['netv6.in', 'IPv6 入站', 'Mbps'], ['netv6.out', 'IPv6 出站', 'Mbps'],
    ['netv6.private_in', 'IPv6 私网入站', 'Mbps'], ['netv6.private_out', 'IPv6 私网出站', 'Mbps'],
];
const oceanMetrics = [
    ['cpu', 'CPU 使用率', '%'],
    ['bandwidth.public.inbound', '公网入站', 'Mbps'], ['bandwidth.public.outbound', '公网出站', 'Mbps'],
    ['bandwidth.private.inbound', '私网入站', 'Mbps'], ['bandwidth.private.outbound', '私网出站', 'Mbps'],
    ['memory_available', '可用内存', 'GiB'], ['memory_free', '空闲内存', 'GiB'],
    ['memory_cached', '缓存内存', 'GiB'], ['memory_total', '总内存', 'GiB'],
    ['filesystem_free', '文件系统可用空间', 'GiB'], ['filesystem_size', '文件系统容量', 'GiB'],
    ['load_1', '平均负载 · 1 分钟', ''], ['load_5', '平均负载 · 5 分钟', ''], ['load_15', '平均负载 · 15 分钟', ''],
];

const compact = n => Number(n.toFixed(Math.abs(n) < 0.1 ? 4 : 2)).toLocaleString('zh-CN', {maximumFractionDigits: 4});
const pad = n => String(n).padStart(2, '0');
const clock = (t, withDate = false) => {
    const d = new Date(t);
    const day = withDate ? (d.getMonth() + 1) + '/' + d.getDate() + ' ' : '';
    return day + pad(d.getHours()) + ':' + pad(d.getMinutes());
};

function drawChart(container, data, label, unit, help) {
    if (!data.length) {
        container.innerHTML = '<p class="ci-empty">所选时段暂无采样数据。' + help + '</p>';
        return;
    }
    const first = data[0][0], last = data[data.length - 1][0], duration = last - first;
    const max = data.reduce((m, [, value]) => Math.max(m, value), 0);
    const mean = data.reduce((sum, [, value]) => sum + value, 0) / data.length;
    const ceiling = unit === '%' && max <= 100 ? 100 : max * 1.1 || 1;
    const x = time => duration ? 100 * (time - first) / duration : 50;
    const y = value => 100 - value / ceiling * 100;
    const format = n => compact(n) + (unit === '%' ? unit : ' ' + unit);
    const positions = data.map(([time, value]) => (x(time) * 8).toFixed(2) + ',' + (y(value) * 2).toFixed(2));
    const gradient = 'ci-fill-' + Math.random().toString(36).slice(2);
    const ticks = [0, 1, 2, 3, 4];
    container.innerHTML = `
        <div class="ci-values">
            <div><span class="ci-when">最新采样</span><strong class="ci-reading"></strong></div>
            <div><span>平均值</span><strong>${format(mean)}</strong></div>
            <div><span>峰值</span><strong>${format(max)}</strong></div>
        </div>
        <div class="ci-axis">
            <div class="ci-scale">${ticks.map(t => '<span>' + compact(ceiling * (1 - t / 4)) + '</span>').join('')}</div>
            <div class="ci-plot" role="slider" tabindex="0" aria-label="${label}，使用左右键查看采样"
                aria-valuemin="0" aria-valuemax="${data.length - 1}">
                <svg viewBox="0 0 800 200" preserveAspectRatio="none" aria-hidden="true">
                    <defs><linearGradient id="${gradient}" x1="0" y1="0" x2="0" y2="1">
                        <stop stop-color="currentColor" stop-opacity=".19"/>
                        <stop offset="1" stop-color="currentColor" stop-opacity=".015"/>
                    </linearGradient></defs>
                    ${ticks.map(t => `<path d="M0 ${50 * t}H800" stroke="var(--line)" stroke-dasharray="4 4"/>`).join('')}
                    <polygon points="0,200 ${positions.join(' ')} 800,200" fill="url(#${gradient})" opacity="${duration ? 1 : 0}"/>
                    <polyline points="${positions.join(' ')}" fill="none" stroke="currentColor"
                        vector-effect="non-scaling-stroke" stroke-width="2" stroke-linejoin="round"/>
                </svg>
                <span class="ci-cursor"><i></i></span>
            </div>
            <div class="ci-times">${(duration ? ticks : [0]).map(t =>
                '<span>' + clock(first + duration * t / 4, duration > 86400000) + '</span>').join('')}</div>
        </div>`;
    const plot = container.querySelector('.ci-plot'), cursor = plot.querySelector('.ci-cursor');
    let selected;
    function mark(index) {
        selected = Math.max(0, Math.min(index, data.length - 1));
        const [time, value] = data[selected];
        const text = clock(time, true);
        cursor.style.left = x(time) + '%';
        cursor.firstElementChild.style.top = y(value) + '%';
        container.querySelector('.ci-when').textContent = (selected === data.length - 1 ? '最新 · ' : '') + text;
        container.querySelector('.ci-reading').textContent = format(value);
        plot.setAttribute('aria-valuenow', selected);
        plot.setAttribute('aria-valuetext', text + ' ' + format(value));
    }
    plot.onpointermove = plot.onpointerdown = event => {
        const box = plot.getBoundingClientRect();
        const time = first + duration * (event.clientX - box.left) / box.width;
        let low = 0, high = data.length - 1;
        while (low < high) {
            const mid = (low + high) >> 1;
            if (data[mid][0] < time) low = mid + 1;
            else high = mid;
        }
        mark(low > 0 && time - data[low - 1][0] < data[low][0] - time ? low - 1 : low);
    };
    plot.onpointerleave = event => { if (event.pointerType === 'mouse') mark(data.length - 1); };
    plot.onkeydown = event => {
        const next = {ArrowLeft: selected - 1, ArrowRight: selected + 1, Home: 0, End: data.length - 1}[event.key];
        if (next !== undefined) {
            event.preventDefault();
            mark(next);
        }
    };
    mark(data.length - 1);
}

export async function renderMetrics(ctx, instance) {
    const {el, isDO, icon, query} = ctx;
    const options = isDO ? oceanMetrics : linodeMetrics;
    el.innerHTML = `<section class="ci box">
        <header class="ci-header">
            <div class="ci-tools">
                <select aria-label="监控指标" class="ci-metric">
                    ${options.map(([key, label]) => `<option value="${key}">${label}</option>`).join('')}
                </select>
                <select aria-label="设备" class="ci-device" hidden></select>
            </div>
            <div class="ci-tools">
                <select aria-label="监控时段" class="ci-period">
                    <option value="1">近 1 小时</option><option value="6">近 6 小时</option>
                    <option value="24" selected>近 24 小时</option>${isDO ? '<option value="168">近 7 天</option>' : ''}
                </select>
                <button type="button" class="btnx ci-refresh">${icon('refresh-cw')}刷新</button>
            </div>
        </header>
        <div class="ci-chart" aria-live="polite"></div>
        <p class="ci-note">时间按浏览器本地时区显示，图表覆盖实际采样区间。</p>
    </section>`;
    const chart = el.querySelector('.ci-chart'), metric = el.querySelector('.ci-metric');
    const period = el.querySelector('.ci-period'), device = el.querySelector('.ci-device');
    const refresh = el.querySelector('.ci-refresh');
    let cache, revision = 0;
    async function load() {
        const job = ++revision;
        const [key, label, unit] = options.find(([value]) => value === metric.value);
        const hours = Number(period.value);
        chart.innerHTML = '<p class="ci-empty">正在读取监控数据…</p>';
        refresh.disabled = true;
        device.hidden = true;
        try {
            if (isDO) {
                const [name, network, direction] = key.split('.');
                const params = {id: instance.id, metric: name, hours};
                if (name === 'bandwidth') Object.assign(params, {interface: network, direction});
                const result = await query('metrics', params);
                if (job !== revision || !chart.isConnected) return;
                const series = result?.data?.result;
                if (!Array.isArray(series)) throw new Error('DigitalOcean 未返回可用的监控数据');
                const draw = () => {
                    const data = key === 'cpu' ? cpuUsage(series) : samples(series[Number(device.value)]?.values);
                    if (unit === 'GiB') data.forEach(p => p[1] /= 1073741824);
                    drawChart(chart, data, label, unit, '部分指标要求实例已安装 DigitalOcean 监控代理。');
                };
                device.replaceChildren(...series.map((row, i) => new Option(
                    row.metric?.mountpoint || row.metric?.device || '设备 ' + (i + 1), String(i))));
                device.hidden = series.length < 2 || key === 'cpu';
                device.onchange = draw;
                draw();
            } else {
                // Linode's daily stats include every metric. Filter the window locally.
                cache ??= query('metrics', {id: instance.id});
                const result = await cache;
                if (job !== revision || !chart.isConnected) return;
                const values = key.split('.').reduce((node, field) => node?.[field], result?.data);
                let data = samples(values);
                if (hours < 24) data = data.filter(([time]) => time >= Date.now() - hours * 3600000);
                if (unit === 'Mbps') data.forEach(p => p[1] /= 1e6);
                drawChart(chart, data, label, unit, '');
            }
        } catch (error) {
            if (job !== revision || !chart.isConnected) return;
            cache = null;
            chart.innerHTML = '<p class="ci-empty ci-error" role="alert">' + ctx.escape(error.message) + '，请刷新重试。</p>';
        } finally {
            if (job === revision && chart.isConnected) refresh.disabled = false;
        }
    }
    metric.onchange = period.onchange = load;
    refresh.onclick = () => { cache = null; load(); };
    await load();
}

const week = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
const weekdays = week.map(day => day.slice(0, 3).toUpperCase());
const localWeek = ['周日', '周一', '周二', '周三', '周四', '周五', '周六'];
const localTime = iso => {
    if (!iso) return '—';
    const date = new Date(iso.replace(/T\d\d:\d\d:\d\d(?:\.\d+)?$/, '$&Z'));
    return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString('zh-CN', {hour12: false});
};

function scheduleForm(isDO, policy, enabled) {
    if (!isDO && !enabled) return '<p class="ci-note">开通后可设置每日备份窗口与每周保留日。</p>';
    const size = isDO ? 4 : 2;
    const days = isDO ? weekdays : week;
    const options = days.map((day, i) =>
        `<option value="${day}" ${day === (isDO ? policy.weekday : policy.day) ? 'selected' : ''}>${localWeek[i]}</option>`);
    const start = isDO ? policy.hour : Number(policy.window?.replace('W', ''));
    const windows = Array.from({length: 24 / size}, (_, i) => {
        const hour = size * i;
        return `<option value="${hour}" ${hour === start ? 'selected' : ''}>${pad(hour)}:00 – ${pad(hour + size)}:00</option>`;
    });
    return `<div class="ci-choices">
        ${isDO ? `<label>备份频率<select name="plan">
            <option value="weekly">每周</option>
            <option value="daily" ${policy.plan === 'daily' ? 'selected' : ''}>每天</option>
        </select></label>` : ''}
        <label class="ci-day">${isDO ? '备份日' : '每周保留日'}<select name="day">${options.join('')}</select></label>
        <label>${isDO ? '备份窗口' : '每日窗口'}（UTC）<select name="hour">${windows.join('')}</select></label>
    </div>`;
}

function pointRows(rows, isDO, esc) {
    const states = {successful: '可恢复', available: '可恢复', running: '备份中', paused: '暂停中', pending: '排队中',
        needsPostProcessing: '处理中', new: '创建中', userAborted: '已中止', failed: '失败', deleted: '已删除'};
    return rows.length ? rows.map((row, index) => {
        const {id, name, label, status, available, type} = row;
        const snapshot = type === 'snapshot';
        const restorable = id && (isDO ? !snapshot && (!status || status === 'available') : available && status === 'successful');
        const title = name || label || (snapshot ? '手动快照' : '自动备份');
        const state = restorable ? '可恢复' : snapshot && isDO && (!status || status === 'available') ? '可用镜像'
            : available === false && status === 'successful' ? '维护中' : states[status] || status || '不可用';
        return `<li class="ci-row">
            <div><strong>${esc(title)}</strong><span>${snapshot ? '快照' : '备份'} · #${esc(id)}</span></div>
            <span>${localTime(row.created_at ?? row.created)}</span>
            <span class="pill ${restorable ? 'green' : status === 'failed' ? 'red' : ''}">${esc(state)}</span>
            ${restorable ? `<button type="button" class="btnx ci-restore" data-index="${index}">恢复</button>` : ''}
        </li>`;
    }).join('') : '<li class="ci-empty">暂无备份或手动快照</li>';
}

export async function renderBackups(ctx, instance) {
    const {el, account, isDO, icon, escape: esc, query, mutate, confirm, toast} = ctx;
    const id = instance.id;
    let busy = false;

    async function refresh(reloadInstance = true) {
        el.innerHTML = '<div class="ci box ci-empty" role="status">正在读取备份与快照…</div>';
        const pending = el.firstElementChild;
        try {
            const current = reloadInstance ? await query('instance', {id}) : instance;
            if (!pending.isConnected) return;
            if (String(current?.id) !== String(id)) throw new Error('实例信息不匹配，请刷新列表');
            const [backups, snapshots, schedule] = await Promise.allSettled([
                isDO || current.backups?.enabled ? query('backups', {id}) : null,
                isDO ? query('snapshots', {id}) : null,
                isDO ? query('backup_policy', {id}) : null
            ]);
            if (!pending.isConnected) return;
            if (reloadInstance) {
                if (isDO) instance.features = current.features;
                else instance.backups = current.backups;
            }
            const warnings = [backups, snapshots, schedule].map((result, i) => result.status === 'rejected'
                ? ['备份', '快照', '计划'][i] + '读取失败，' + result.reason.message : '').filter(Boolean);
            const data = backups.value;
            const rows = isDO ? [
                ...(data || []), ...(snapshots.value || []).map(row => ({...row, type: 'snapshot'}))
            ] : [...(data?.automatic || []), data?.snapshot?.current, data?.snapshot?.in_progress].filter(Boolean);
            rows.sort((a, b) => (b.created_at || b.created || '').localeCompare(a.created_at || a.created || ''));
            const enabled = isDO ? schedule.value?.backup_enabled ?? current.features?.includes('backups')
                : current.backups?.enabled;
            const policy = (isDO ? schedule.value?.backup_policy : current.backups?.schedule) || {};
            if (enabled && isDO && !['weekly', 'daily'].includes(policy.plan)) {
                warnings.push('面板仅支持每天或每周计划。当前策略无法显示，保存会替换原有策略。');
            }
            const next = schedule.value?.next_backup_window?.start || current.next_backup_window?.start;
            const snapshotAvailable = isDO || (enabled && !data?.snapshot?.in_progress);
            const fallbackLabel = 'snapshot-' + new Date().toISOString().slice(0, 16).replace(/[-:]/g, '');
            el.innerHTML = `<div class="ci-area">
                <section class="ci box">
                    <header class="ci-header"><h3>自动备份 <span class="pill ${enabled ? 'green' : ''}">
                        ${enabled == null ? '状态未知' : enabled ? '已开启' : '未开启'}</span></h3>
                        <button type="button" class="btnx ci-refresh">${icon('refresh-cw')}刷新</button>
                    </header>
                    ${warnings.map(msg => `<p role="alert" class="ci-warning">${esc(msg)}</p>`).join('')}
                    ${enabled != null ? `<form class="ci-policy">
                        ${scheduleForm(isDO, policy, enabled)}
                        <div class="ci-tools">
                            <button type="submit" class="btnx primary">${enabled ? '保存计划' : '开启自动备份'}</button>
                            ${enabled ? '<button type="button" class="btnx ci-disable">关闭自动备份</button>' : ''}
                        </div>
                    </form>` : ''}
                    <p class="ci-note">${enabled && next ? '下次窗口开始于本地时间 ' + localTime(next) + '。' : ''}
                        自动备份会产生费用，请核对云平台账单。</p>
                </section>
                <section class="ci box">
                    <h3>手动快照</h3>
                    ${snapshotAvailable ? `<form class="ci-manual">
                        <input type="text" name="name" aria-label="快照名称" required maxlength="255" value="${fallbackLabel}">
                        <button type="submit" class="btnx">${icon('plus')}创建快照</button>
                    </form>` : ''}
                    <p class="ci-note">${isDO ? '快照单独计费，可用作创建或重装时的镜像。建议先关机以保证数据一致。'
                        : !enabled ? '请先开启自动备份服务。' : data?.snapshot?.in_progress ? '正在创建快照，请稍后刷新。'
                        : '每台 Linode 仅保留一个手动快照，新快照将替换旧快照。'}</p>
                </section>
                <section class="ci box"><h3>备份与快照</h3>
                    <ul class="ci-points">${!rows.length && (backups.status === 'rejected' || snapshots.status === 'rejected')
                        ? '<li class="ci-empty">列表未完整加载，请检查权限并刷新。</li>' : pointRows(rows, isDO, esc)}</ul>
                </section>
                <p class="ci-error" role="alert" hidden></p>
            </div>`;
            const area = el.querySelector('.ci-area');
            area.querySelector('.ci-refresh').onclick = () => refresh();
            const subject = account.label + ' · ' + (current.label || current.name) + ' (#' + id + ')';
            async function execute(action, params, title, text, danger = false) {
                if (busy || !area.isConnected) return;
                const error = area.querySelector('.ci-error');
                busy = true;
                area.inert = true;
                error.hidden = true;
                try {
                    if (!await confirm({title, message: subject + '\n' + text, confirmText: title, danger})) return;
                    if (!area.isConnected) return;
                    await mutate(action, {id, ...params});
                    if (!area.isConnected) return;
                    toast(title + '请求已提交。云端处理需要时间，请稍后刷新确认。');
                    await refresh();
                } catch (err) {
                    error.textContent = err.message;
                    error.hidden = false;
                    error.scrollIntoView({block:'nearest'});
                } finally {
                    area.inert = false;
                    busy = false;
                }
            }

            const form = area.querySelector('.ci-policy');
            if (form) {
                const plan = form.elements.plan;
                if (plan) {
                    plan.onchange = () => { form.querySelector('.ci-day').hidden = plan.value === 'daily'; };
                    plan.onchange();
                }
                form.onsubmit = event => {
                    event.preventDefault();
                    const {day, hour} = form.elements;
                    const daily = plan?.value === 'daily';
                    const params = isDO ? {backup_policy: {plan: plan.value, hour: Number(hour.value),
                        ...(!daily && {weekday: day.value})}} : enabled ? {day: day.value, hour: Number(hour.value)} : {};
                    const scheduleText = hour ? (isDO ? daily ? '每天' : '每逢' + day.selectedOptions[0].text :
                        '每天备份，' + day.selectedOptions[0].text + '保留每周副本') + '，UTC ' + hour.selectedOptions[0].text + '。' : '';
                    execute(enabled ? 'change_backup_policy' : 'enable_backups', params, enabled ? '保存备份计划' : '开启自动备份',
                        scheduleText + '自动备份会产生费用，修改计划可能改变保留期限。');
                };
                if (enabled) area.querySelector('.ci-disable').onclick = () => execute('disable_backups', {}, '关闭自动备份',
                    isDO ? '将停止生成新备份，已有备份将在原定过期日删除。' : '将删除此实例的所有现有备份和手动快照，此操作无法撤销。', true);
            }
            const manual = area.querySelector('.ci-manual');
            if (manual) manual.onsubmit = event => {
                event.preventDefault();
                const field = manual.elements.namedItem('name');
                const name = field.value.trim();
                if (!name) { field.focus(); return; }
                execute('snapshot', isDO ? {name} : {label: name}, '创建快照', '快照「' + name + '」。' +
                    (isDO ? '新快照会产生存储费用。' : '如有旧的手动快照，将被覆盖。'), !isDO);
            };
            area.querySelectorAll('.ci-restore').forEach(button => {
                const target = rows[Number(button.dataset.index)];
                button.onclick = () => execute('restore', isDO ? {image: target.id} : {backup_id: target.id, overwrite: true},
                    '覆盖并恢复', '恢复点 #' + target.id + ' · ' + localTime(target.created_at ?? target.created) +
                    '。将覆盖当前实例的' + (isDO ? '系统盘' : '磁盘和配置') + '，之后写入的数据将丢失，服务可能中断。', true);
            });
        } catch (error) {
            if (!pending.isConnected) return;
            el.innerHTML = `<div class="ci box ci-empty"><span role="alert" class="ci-error">${esc(error.message)}</span>
                <button type="button" class="btnx">${icon('refresh-cw')}重新加载</button></div>`;
            el.querySelector('button').onclick = () => refresh();
        }
    }
    await refresh(false);
}
