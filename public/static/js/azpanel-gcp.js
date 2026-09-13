(function () {
    'use strict';
    var page = document.querySelector('[data-gcp-page]');
    if (!page) return;
    var byId = function (id) { return document.getElementById(id); };
    var message = function (value) { byId('gcp-message').textContent = value; };
    var escaped = function (value) { var span = document.createElement('span'); span.textContent = value; return span.innerHTML; };
    var pause = function (ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); };

    async function request(url, method, values) {
        var params = new URLSearchParams(values || {});
        var controller = new AbortController();
        var timeout = setTimeout(function () { controller.abort(); }, 90000);
        var options = {method: method || 'GET', credentials: 'same-origin', signal: controller.signal, headers: {'Accept': 'application/json'}};
        if (options.method === 'GET') {
            if (params.toString()) url += '?' + params.toString();
        } else {
            options.headers['X-Gcp-Csrf'] = byId('gcp-csrf').value;
            options.body = params;
        }
        try {
            var response = await fetch(url, options);
            if (response.redirected || !/application\/json/i.test(response.headers.get('Content-Type') || '')) {
                throw new Error('登录已失效或服务器返回异常，请刷新页面后重试；已提交的操作请先确认云端结果。');
            }
            var data = await response.json();
            if (!response.ok || String(data.status) !== '1') throw new Error(data.content || '请求失败');
            return data.data;
        } catch (error) {
            if (error.name === 'AbortError' || error instanceof TypeError) {
                throw new Error('请求超时或网络中断，云端操作可能已提交。请刷新实例确认结果后再重试。');
            }
            throw error;
        } finally {
            clearTimeout(timeout);
        }
    }

    function confirmAction(text, title) {
        return new Promise(function (resolve) {
            mdui.confirm(escaped(text), title || '操作确认', function () { resolve(true); }, function () { resolve(false); }, {confirmText: '确定', cancelText: '取消'});
        });
    }

    async function waitOperation(account, operation) {
        message('操作已提交，正在等待 GCP 完成：' + operation.name);
        var state = operation;
        for (var attempt = 0; attempt < 40; attempt++) {
            if (state.status === 'DONE') return true;
            await pause(3000);
            state = await request('/user/server/gcp/operation', 'GET', {account_id: account, zone: operation.zone, operation: operation.name});
        }
        message('操作仍在云端处理中，请稍后刷新实例确认结果。任务：' + operation.name);
        return false;
    }

    function cell(row, text) {
        var td = document.createElement('td');
        td.textContent = text;
        row.appendChild(td);
        return td;
    }

    async function quickCreate(account, onSubmitted) {
        if (!account) throw new Error('请先添加并选择 GCP 账户。');
        var summary = page.querySelector('[data-gcp-quick-summary]').textContent.trim();
        if (!await confirmAction('将按固定配置创建新 VPS：' + summary + '。使用 root 和个人资料的默认登录密码，实例、磁盘和公网地址按 GCP 标准计费。', '一键开机')) return null;
        message('正在读取个人资料密码并提交创建请求…');
        var data = await request('/user/server/gcp/quick', 'POST', {account_id: account});
        onSubmitted();
        var done = await waitOperation(account, data.operation);
        return done
            ? '已创建 ' + data.instance.name + '。请等待首次启动的密码初始化完成，再使用 root 和个人资料中的默认登录密码连接。'
            : byId('gcp-message').textContent;
    }

    function showQuota(data) {
        byId('gcp-quota').hidden = false;
        byId('gcp-quota-title').textContent = '配额：' + data.name;
        var rows = byId('gcp-quota-rows');
        rows.replaceChildren();
        (data.quotas || []).forEach(function (quota) {
            var row = document.createElement('tr');
            cell(row, quota.metric); cell(row, quota.usage); cell(row, quota.limit);
            rows.appendChild(row);
        });
        if (!(data.quotas || []).length) {
            var row = document.createElement('tr');
            cell(row, '此范围未返回配额数据').colSpan = 3;
            rows.appendChild(row);
        }
    }

    if (page.dataset.gcpPage === 'account-form') {
        var form = byId('gcp-account-form');
        var proxy = byId('proxy_id');
        // Retain a disabled/deleted binding until the user explicitly selects a replacement.
        var originalProxy = page.dataset.proxyId;
        if (originalProxy && !Array.from(proxy.options).some(function (option) { return option.value === originalProxy; })) {
            proxy.add(new Option('原绑定代理已不可用，请重新选择', '', true, true));
        }
        byId('gcp-json-file').addEventListener('change', async function () {
            var file = this.files[0];
            if (!file) return;
            if (file.size > 65536) { message('JSON 文件不能超过 64 KB'); this.value = ''; return; }
            try { byId('credentials').value = await file.text(); message('已读取文件，保存后生效。'); }
            catch (error) { message('文件读取失败，请重新选择或粘贴 JSON。'); }
        });
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (proxy.value === '') { message('请选择有效代理或不使用代理'); return; }
            var button = form.querySelector('button[type="submit"]');
            if (button.disabled) return;
            button.disabled = true;
            message('正在保存账户…');
            try {
                var id = Number(page.dataset.accountId);
                await request('/user/gcp' + (id ? '/' + id : ''), id ? 'PUT' : 'POST', new FormData(form));
                byId('credentials').value = '';
                window.location.assign('/user/gcp');
            } catch (error) { message(error.message); button.disabled = false; }
        });
    }

    if (page.dataset.gcpPage === 'accounts') {
        page.addEventListener('click', async function (event) {
            var button = event.target.closest('[data-gcp-check], [data-gcp-delete-account]');
            if (!button || button.disabled) return;
            button.disabled = true;
            try {
                if (button.dataset.gcpCheck) {
                    message('正在验证连接并查询配额…');
                    byId('gcp-quota').hidden = true;
                    showQuota(await request('/user/gcp/' + button.dataset.gcpCheck));
                    message('认证成功，已读取项目配额。');
                } else if (await confirmAction('仅从面板移除此账户。云端实例会保留并继续计费，确认移除？')) {
                    await request('/user/gcp/' + button.dataset.gcpDeleteAccount, 'DELETE');
                    window.location.reload();
                }
            } catch (error) { message(error.message); }
            finally { button.disabled = false; }
        });
    }

    if (page.dataset.gcpPage === 'create-instance') {
        var instanceForm = byId('gcp-instance-form');
        var accountSelect = byId('account_id');
        var zoneSelect = byId('zone');
        var machineSelect = byId('machine_type');
        var subnetSelect = byId('subnetwork');
        var createButton = byId('gcp-create');
        var revision = 0;
        var creating = false;
        var submitted = false;

        function fillSelect(select, entries, label, preferred) {
            select.replaceChildren();
            entries.forEach(function (entry) { select.add(new Option(label(entry), entry.name)); });
            if (!entries.length) select.add(new Option('没有可用选项', ''));
            if (preferred && entries.some(function (entry) { return entry.name === preferred; })) select.value = preferred;
            select.disabled = !entries.length;
        }

        async function loadZone() {
            var current = ++revision;
            createButton.disabled = true;
            fillSelect(machineSelect, [], function () {});
            fillSelect(subnetSelect, [], function () {});
            if (!zoneSelect.value) return;
            message('正在读取此可用区的机型和子网…');
            try {
                var options = await request('/user/server/gcp/options', 'GET', {account_id: accountSelect.value, zone: zoneSelect.value});
                if (current !== revision) return;
                fillSelect(machineSelect, options.machines, function (entry) { return entry.name + ' · ' + entry.guestCpus + ' vCPU / ' + (entry.memoryMb / 1024) + ' GB'; }, 'e2-micro');
                fillSelect(subnetSelect, options.subnetworks, function (entry) { return entry.name + ' · ' + entry.network.split('/').pop() + ' · ' + entry.ipCidrRange; }, 'default');
                createButton.disabled = submitted || !machineSelect.value || !subnetSelect.value;
                message(!subnetSelect.value ? '此区域没有可用子网，请先在 GCP 控制台创建 VPC 子网。' : (!machineSelect.value ? '此可用区没有受支持的机型，请换一个可用区。' : '选项已加载，请填写 SSH 公钥和实例参数。'));
            } catch (error) { if (current === revision) message(error.message); }
        }

        async function loadZones() {
            if (creating || submitted) return;
            var current = ++revision;
            createButton.disabled = true;
            [zoneSelect, machineSelect, subnetSelect].forEach(function (select) { fillSelect(select, [], function () {}); });
            if (!accountSelect.value) { message('请先添加 GCP 账户。'); return; }
            message('正在读取项目可用区…');
            try {
                var data = await request('/user/server/gcp/options', 'GET', {account_id: accountSelect.value});
                if (current !== revision) return;
                data.zones.sort(function (a, b) { return a.name.localeCompare(b.name); });
                fillSelect(zoneSelect, data.zones, function (zone) { return zone.name; }, 'asia-east1-b');
                if (data.zones.length) await loadZone();
                else message('未返回可用区，请检查 Compute Engine API 和项目权限。');
            } catch (error) { if (current === revision) message(error.message); }
        }
        accountSelect.addEventListener('change', loadZones);
        zoneSelect.addEventListener('change', loadZone);
        byId('gcp-reload-options').addEventListener('click', loadZones);
        byId('gcp-quick-create').addEventListener('click', async function () {
            if (creating || submitted) return;
            creating = true;
            ++revision; // Discard any outstanding custom-option response while quick creation is active.
            var account = accountSelect.value;
            var controls = Array.from(instanceForm.elements).map(function (element) { return [element, element.disabled]; });
            controls.forEach(function (pair) { pair[0].disabled = true; });
            try {
                var notice = await quickCreate(account, function () { submitted = true; });
                if (notice) message(notice + ' 可点击「返回列表」查看公网地址。');
            } catch (error) { message(error.message); }
            finally {
                creating = false;
                controls.forEach(function (pair) { pair[0].disabled = submitted || pair[1]; });
                if (!submitted) {
                    var noticeText = byId('gcp-message').textContent;
                    await loadZones();
                    message(noticeText);
                }
            }
        });
        instanceForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (creating || submitted || createButton.disabled) return;
            creating = true;
            createButton.disabled = true;
            var values = new FormData(instanceForm);
            var controls = Array.from(instanceForm.elements).map(function (element) { return [element, element.disabled]; });
            controls.forEach(function (pair) { pair[0].disabled = true; });
            try {
                if (!await confirmAction('将创建 ' + values.get('name') + '（' + values.get('machine_type') + '，' + values.get('zone') + '）。实例、磁盘和公网地址按 GCP 标准计费，确认创建？', '创建虚拟机')) return;
                message('正在提交创建请求…');
                var data = await request('/user/server/gcp', 'POST', values);
                submitted = true;
                var done = await waitOperation(values.get('account_id'), data.operation);
                if (done) {
                    message('实例创建完成，系统启动和 SSH 就绪还需片刻。正在返回列表…');
                    window.location.assign('/user/server/gcp?id=' + encodeURIComponent(values.get('account_id')));
                }
            } catch (error) { message(error.message); }
            finally {
                creating = false;
                controls.forEach(function (pair) { pair[0].disabled = pair[1]; });
                createButton.disabled = submitted || !machineSelect.value || !subnetSelect.value;
            }
        });
        loadZones();
    }

    if (page.dataset.gcpPage === 'instances') {
        var selection = byId('account_id');
        var rows = byId('gcp-instances');
        var busy = false;

        function lock(value) {
            busy = value;
            selection.disabled = value;
            page.querySelectorAll('button').forEach(function (button) { button.disabled = value || button.dataset.unavailable === 'true'; });
        }
        function emptyRow(text) {
            rows.replaceChildren();
            var row = document.createElement('tr'); row.className = 'az-empty-row';
            cell(row, text).colSpan = 6; rows.appendChild(row);
        }
        function actionButton(container, label, unavailable, callback) {
            var button = document.createElement('button');
            button.type = 'button'; button.className = 'mdui-btn mdui-btn-dense'; button.textContent = label;
            button.dataset.unavailable = String(unavailable); button.disabled = unavailable;
            button.addEventListener('click', callback); container.appendChild(button);
        }
        function renderInstances(instances, account) {
            rows.replaceChildren();
            instances.forEach(function (instance) {
                var row = document.createElement('tr');
                var title = cell(row, instance.name);
                if (instance.description) { var note = document.createElement('div'); note.textContent = instance.description; note.className = 'mdui-text-color-grey-600'; title.appendChild(note); }
                cell(row, instance.zone); cell(row, instance.machine_type); cell(row, instance.status);
                var addresses = cell(row, '');
                instance.interfaces.forEach(function (nic) {
                    var line = document.createElement('div'); line.textContent = nic.name + ': 内网 ' + (nic.internal_ip || '—') + ' / 公网 ' + (nic.external_ip || '—') + (nic.ipv6 ? ' / IPv6 ' + nic.ipv6 : ''); addresses.appendChild(line);
                });
                var actions = cell(row, '');
                var params = {zone: instance.zone, name: instance.name};
                ['start', 'stop', 'reset', 'delete'].forEach(function (action) {
                    var labels = {start: '开机', stop: '关机', reset: '强制重启', delete: '删除'};
                    var unavailable = (action === 'start' && instance.status !== 'TERMINATED') || ((action === 'stop' || action === 'reset') && instance.status !== 'RUNNING') || (action === 'delete' && instance.deletion_protection);
                    var warning = action === 'delete' ? '将永久删除实例及设置为随实例删除的磁盘，无法恢复。保留磁盘、静态 IP 等资源仍可能计费。' : (action === 'stop' ? '将关闭实例，临时公网 IPv4 可能释放，磁盘等资源仍可能计费。' : (action === 'reset' ? '强制重启可能丢失未写入磁盘的数据。' : '将启动实例并按 GCP 标准计费。'));
                    actionButton(actions, labels[action], unavailable, function () { runAction(account, instance, warning, '/user/server/gcp/' + account, action === 'delete' ? 'DELETE' : 'PUT', Object.assign({action: action}, params)); });
                });
                instance.interfaces.forEach(function (nic) {
                    actionButton(actions, (nic.external_ip ? '更换 IPv4' : '分配 IPv4') + (instance.interfaces.length > 1 ? ' (' + nic.name + ')' : ''), !['RUNNING', 'TERMINATED'].includes(instance.status), function () {
                        var warning = nic.external_ip ? '将解绑此网卡当前公网 IPv4，再申请临时 IPv4，会中断公网连接；不保证新地址与原地址不同。原静态 IP 不会释放，仍可能计费。更换失败时可刷新后使用「分配 IPv4」恢复。' : '将为此网卡申请临时公网 IPv4，地址可能单独计费。';
                        runAction(account, instance, warning, '/user/server/gcp/' + (nic.external_ip ? 'changeip' : 'addipv4'), 'POST', Object.assign({account_id: account, nic: nic.name}, params));
                    });
                });
                rows.appendChild(row);
            });
            if (!instances.length) emptyRow('此项目没有查到实例。');
        }
        async function refresh() {
            if (busy) return;
            var account = selection.value;
            byId('gcp-create-link').href = '/user/server/gcp/create' + (account ? '?id=' + encodeURIComponent(account) : '');
            byId('gcp-warnings').textContent = '';
            if (!account) { emptyRow('请先添加 GCP 账户。'); return; }
            lock(true); emptyRow('正在加载实例…'); message('正在查询所有可用区…');
            try {
                var data = await request('/user/server/gcp/' + account);
                renderInstances(data.instances, account);
                byId('gcp-warnings').textContent = data.warnings.join('\n');
                message('已加载 ' + data.instances.length + ' 台实例。' + (data.warnings.length ? '部分区域未完整返回，请查看提示。' : ''));
            } catch (error) { emptyRow('查询失败，可检查账户权限或代理后重试。'); message(error.message); }
            finally { lock(false); }
        }
        async function runAction(account, instance, warning, url, method, params) {
            if (busy) return;
            lock(true);
            var completedMessage = '';
            try {
                if (!await confirmAction(instance.name + '：' + warning)) return;
                message('正在提交操作…');
                var data = await request(url, method, params);
                var done = await waitOperation(account, data.operation);
                completedMessage = done ? '操作完成。' : byId('gcp-message').textContent;
            } catch (error) { completedMessage = error.message; }
            finally {
                lock(false);
                if (completedMessage) { await refresh(); message(completedMessage); }
            }
        }
        selection.addEventListener('change', function () { byId('gcp-quota').hidden = true; refresh(); });
        byId('gcp-refresh').addEventListener('click', refresh);
        byId('gcp-quick-create').addEventListener('click', async function () {
            if (busy) return;
            lock(true);
            var notice = '';
            try { notice = await quickCreate(selection.value, function () {}); }
            catch (error) { notice = error.message; }
            finally {
                lock(false);
                if (notice) { await refresh(); message(notice); }
            }
        });
        byId('gcp-region-quota').addEventListener('click', async function () {
            if (busy || !selection.value) return;
            var zone = byId('gcp-quota-zone').value.trim();
            if (!zone) { message('请填写可用区，例如 asia-east1-b'); return; }
            lock(true); byId('gcp-quota').hidden = true;
            try { showQuota(await request('/user/gcp/' + selection.value, 'GET', {zone: zone})); message('已读取区域配额。'); }
            catch (error) { message(error.message); }
            finally { lock(false); }
        });
        refresh();
    }
}());
