const byId = id => document.getElementById(id);
const form = byId('ec-form');
const fields = form.elements;
const dialog = byId('ec-confirm');
const submit = byId('create');
const status = byId('ec-progress');
const summary = byId('ec-summary');
const manual = byId('ec-manual');
const choice = select => select.selectedOptions[0]?.textContent || '未选择';
const split = value => value.replaceAll('，', ',').split(',').map(item => item.trim());
const toggle = (field, show) => {
    field.disabled = !show;
    field.closest('label').hidden = !show;
};

function render() {
    const windows = fields.vm_image.value.startsWith('Windows_');
    const dual = fields.ipv6_network.value === 'true';
    const custom = fields.vm_size.value === 'custom';
    const type = custom ? fields.specified_size.value.trim() : fields.vm_size.value;
    const family = type.split('.')[0];
    const arm = family === 'a1' || /\d+g/.test(family);
    const auth = fields.auth_mode;
    if (windows) auth.value = 'key';
    for (const option of auth.options) option.disabled = windows && option.value !== 'key';
    toggle(fields.key_name, auth.value === 'key');
    toggle(fields.vm_passwd, auth.value === 'password');
    toggle(fields.specified_size, custom);
    fields.vm_script.disabled = byId('ec-init').hidden = windows;
    manual.disabled = manual.hidden = fields.proxy_mode.value !== 'manual';
    fields.iops.max = Math.min(80000, Math.max(3000, Number(fields.vm_disk_size.value)*500));
    fields.throughput.max = Math.min(2000, Math.max(125, Math.floor(Number(fields.iops.value)/4)));
    const warning = windows && arm;
    fields.vm_image.setCustomValidity(warning ? 'Windows 镜像不支持 ARM，请更换规格' : '');
    byId('ec-arch').textContent = warning ? 'Windows 镜像不支持 ARM，请更换规格' :
        (arm ? 'ARM64' : 'x86_64') + ' · 创建前会检查当前区域的镜像和系统盘最低容量。';
    byId('ec-arch').classList.toggle('ec-error',warning);
    byId('ec-port').textContent = windows ? 'RDP 登录来源 · TCP 3389' : 'SSH 登录来源 · TCP 22';
    byId('ec-login').textContent = windows ? '需使用 RSA 密钥对。请在 AWS 控制台使用私钥解密 Windows 管理员密码。' :
        auth.value === 'key' ? '请保管好本地私钥。登录用户通常为 Ubuntu 的 ubuntu、Debian 的 admin 或 Amazon Linux 的 ec2-user。' :
        '将开启 root 密码登录。密码摘要将写入 EC2 用户数据，建议优先使用密钥对并限制管理来源。';
    const count = split(fields.vm_name.value).filter(Boolean).length;
    byId('ec-count').textContent = count + ' 台';
    const rows = [
        ['账户',choice(fields.vm_account)],['区域',fields.vm_location.value],['镜像',fields.vm_image.value],['规格',type || '待填写'],
        ['系统盘', fields.vm_disk_size.value+' GiB · gp3'+(fields.encrypted.checked?' · 加密':'')],
        ['性能', fields.iops.value+' IOPS · '+fields.throughput.value+' MiB/s'],
        ['登录',choice(auth)],['网络',dual?'双栈 · 本批共用一个新 VPC':'IPv4 · 默认 VPC'],
        ['监控',fields.detailed_monitoring.checked?'详细监控':'基础监控'],['代理',choice(fields.proxy_mode)]
    ];
    summary.replaceChildren();
    for (const [label,value] of rows) {
        const dt = document.createElement('dt'), dd = document.createElement('dd');
        dt.textContent = label;
        dd.textContent = value;
        summary.append(dt, dd);
    }
    return rows;
}
form.addEventListener('input',render);
form.addEventListener('change',render);
render();

function show(message, failed=false) {
    status.textContent = message;
    status.classList.toggle('ec-error',failed);
}
byId('test_socks5').onclick = async function () {
    const output = byId('ec-proxy-status');
    output.textContent = '';
    let mode = fields.proxy_mode.value;
    // A fieldset is never a candidate for constraint validation. Check its controls.
    if (mode === 'manual') {
        for (const input of manual.elements) {
            if (input.willValidate && !input.reportValidity()) return;
        }
    }
    if (mode === 'account') {
        if (!fields.vm_account.reportValidity()) return;
        const id = Number(fields.vm_account.selectedOptions[0]?.dataset.proxy);
        mode = id > 0 ? 'pool:'+id : id === -1 ? 'default' : 'none';
    }
    const payload = new URLSearchParams({proxy_mode:mode});
    if (mode === 'manual') for (const input of manual.elements) payload.set(input.name,input.value);
    this.disabled = true;
    output.textContent = '正在测试连接…';
    try {
        const response = await fetch('/proxy/test',{
            method:'POST', body:payload, headers:{'X-Cloud-Csrf':form.dataset.csrf}
        });
        const result = await response.json();
        output.textContent = response.ok && (result.status === true || result.status == 1)
            ? result.msg : '代理不可用，请检查配置';
    } catch { output.textContent = '连接测试失败'; }
    finally { this.disabled = false; }
};

function taskUuid() {
    if (crypto.randomUUID) return crypto.randomUUID();
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    return [...bytes].map((byte,i)=>([4,6,8,10].includes(i)?'-':'')+byte.toString(16).padStart(2,'0')).join('');
}

let pending;
form.onsubmit = event => {
    event.preventDefault();
    if (submit.disabled) return;
    const rows = render();
    if (!form.reportValidity()) return;
    pending = new FormData(form);
    const names = split(fields.vm_name.value);
    pending.set('vm_name', names.join(','));
    pending.set('vm_remark', split(fields.vm_remark.value).join(','));
    byId('ec-confirm-text').textContent = [
        '将创建 '+names.length+' 台实例，名称为 '+ names.join('、'),
        ...rows.map(([label,value])=>label+'　'+value),
        '管理来源　'+fields.management_cidr.value,
        fields.keep_disk.checked ? '终止后保留系统盘并继续计费。' : '实例终止时一并删除系统盘。',
        '创建将产生 AWS 费用。批量创建可能部分成功，超时后请核对已有资源。'
    ].join('\n');
    dialog.showModal();
};
byId('ec-cancel').onclick = ()=>dialog.close();
byId('ec-launch').onclick = async () => {
    if (submit.disabled || !pending) return;
    dialog.close();
    const data = pending;
    pending = null;
    const uuid = taskUuid();
    data.set('task_uuid',uuid);
    submit.disabled = true;
    form.querySelector('.ec-steps').inert = true;
    show('正在提交，请不要离开页面…');
    let active = true;
    const poll = setInterval(async()=>{
        try {
            const response = await fetch('/user/progress/'+uuid,{cache:'no-store'});
            if (!response.ok) return;
            const progress = await response.json();
            if (active && progress.schedule != null && typeof progress.current === 'string') {
                show(progress.schedule + '% · ' + progress.current);
            }
        } catch { /* A progress read does not determine the result of the launch. */ }
    },2500);
    try {
        const response = await fetch(form.action,{method:'POST',body:data,headers:{'X-Cloud-Csrf':form.dataset.csrf}});
        const result = await response.json();
        const ok = String(result.status)==='1';
        show(result.content, !ok);
        if (ok) {
            const link = document.createElement('a');
            link.href = '/user/server/aws?id=' + data.get('vm_account') + '&location=' + data.get('vm_location');
            link.textContent = ' 查看实例';
            status.append(link);
        } else submit.disabled = false;
    } catch {
        show('未能确认提交结果，请先在 AWS 控制台核对已创建的资源，避免重复计费。',true);
        submit.disabled = false;
    } finally {
        active = false;
        clearInterval(poll);
        form.querySelector('.ec-steps').inert = false;
        status.scrollIntoView({block:'nearest'});
    }
};
