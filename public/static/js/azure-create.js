const root = document.querySelector('.av-create');
const by = id => document.getElementById(id);
const val = id => by(id).value;
const selected = id => by(id).selectedOptions[0]?.textContent || '—';
const windows = () => val('vm_image').startsWith('Win');
const fields = ids => Object.fromEntries(ids.split(' ').map(id=>[id, val(id)]));
const base = '/user/server/azure';
const dialog = by('av-dialog');
const progress = dialog.querySelector('progress');
let sequence = 0, pricing = 0, loading = false, busy = false, timer;
let rate = null;
const fallback = '网络或响应异常。若已提交创建，请先同步资源，避免重复计费。';

async function post(path, params) {
    const response = await fetch(path,{
        method:'POST', headers:{'X-Cloud-Csrf':root.dataset.token,Accept:'application/json'},
        body:new URLSearchParams(params)
    });
    if (response.redirected) throw Error('请重新登录后重试');
    const result = await response.json().catch(()=>null);
    if (!response.ok || !result || result.status == 0) throw Error(result?.content || result?.msg || fallback);
    return result;
}

function show(title, message, confirmText = '') {
    by('av-title').textContent = title;
    by('av-message').textContent = message;
    by('av-cancel').hidden = !confirmText;
    by('av-ok').textContent = confirmText || '知道了';
    dialog.returnValue = '';
    dialog.showModal();
    return new Promise(resolve=>{
        dialog.onclose = ()=>resolve(dialog.returnValue === 'ok');
    });
}
by('av-ok').onclick = ()=>dialog.close('ok');
by('av-cancel').onclick = ()=>dialog.close();
dialog.oncancel = e=>{if(busy) e.preventDefault();};

function proxy(followAccount = false) {
    let mode = val('proxy_mode');
    if (mode==='manual') {
        if (!val('socks5_address').trim() || !val('socks5_port') || !by('socks5_port').checkValidity())
            throw Error('请先填写手动代理地址及有效端口');
        return {proxy_mode:mode,...fields('proxy_protocol socks5_address socks5_port socks5_user socks5_passwd')};
    }
    if (!followAccount && mode==='account') {
        const id = Number(by('vm_account').selectedOptions[0]?.dataset.proxyId);
        mode = id===-1?'default':id>0?'pool:'+id:'none';
    }
    return {proxy_mode:mode};
}

function summary() {
    const key = by('vm_ssh_key');
    for (const option of key.options) {
        if (Number(option.value)>0) option.disabled = windows();
    }
    if (windows() && Number(key.value)>0) key.value = 'default';
    by('av-password').hidden = key.value!=='0';
    root.querySelectorAll('.av-linux').forEach(node=>node.hidden=windows());
    root.querySelectorAll('.av-manual').forEach(node=>node.hidden=val('proxy_mode')!=='manual');
    by('nyanpass_options').hidden = windows() || !by('nyanpass_enable').checked;
    by('av-ipv6').hidden = val('create_ipv6')!=='1';
    const closed = val('vm_inbound')==='closed';
    const port = windows()?'RDP 3389':'SSH 22';
    by('av-source').hidden = closed;
    by('av-ports').hidden = val('vm_inbound')!=='custom';
    by('av-inbound-hint').textContent = closed ? '保留 Azure 默认安全规则。公网 SSH 和 RDP 都将不可用，请确认有其他登录通道。'
        : '管理端口为 '+port+'，建议只允许自己的 IPv4。输入 * 会允许所有来源。额外端口会向公网开放。';
    const premium = by('vm_size').selectedOptions[0]?.dataset.premium === 'true';
    by('vm_disk_type').querySelector('[value=Premium_LRS]').disabled = !premium;
    const invalidTier = !premium && val('vm_disk_type')==='Premium_LRS';
    const names = val('vm_name').split(',').map(v=>v.trim()).filter(Boolean);
    const quantity = names.length || 1;
    const items = [
        ['账户',selected('vm_account')],['地区',val('vm_location')],['规格',val('vm_size') || '—'],
        ['镜像',selected('vm_image')],['系统盘',selected('vm_disk_size')+' · '+selected('vm_disk_type')],
        ['公网',selected('create_ipv6')],['入站',selected('vm_inbound')],
        ...(!closed ? [[port,val('vm_source').trim()==='*'?'所有来源':val('vm_source').trim() || '待填写']] : []),
        ...(val('vm_inbound')==='custom' ? [['额外端口',val('vm_ports') || '请填写']] : []),
        ['数量', quantity+' 台']
    ];
    by('av-summary').replaceChildren(...items.flatMap(([label,value])=>{
        const dt = document.createElement('dt'), dd = document.createElement('dd');
        dt.textContent = label;
        dd.textContent = value;
        return [dt,dd];
    }));
    by('av-price').textContent = typeof rate === 'number'
        ? '$'+rate.toFixed(4)+' / 台时 · 合计约 $'+(rate*quantity*730).toFixed(2)+' / 730 小时'
        : rate || '请选择规格后查询';
    by('create').disabled = busy || loading || !val('vm_size') || !val('vm_account') || invalidTier;
    by('create').textContent = invalidTier ? '请更换磁盘类型' : '检查并创建';
    by('query_price').disabled = !val('vm_size') || loading;
    return items;
}

function resetRate() {
    ++pricing;
    rate = null;
}

function reloadSizes() {
    const version = ++sequence;
    clearTimeout(timer);
    resetRate();
    const size = by('vm_size');
    if (size.value) size.dataset.default = size.value;
    size.replaceChildren(new Option(val('vm_account')?'正在读取可用规格…':'请选择订阅账户',''));
    const status = by('av-size-status');
    status.classList.remove('av-error');
    status.textContent = '';
    loading = !!val('vm_account');
    summary();
    if (!loading) return;
    timer = setTimeout(async()=>{
        try {
            const data = await post(base+'/available', {
                ...proxy(true), ...fields('vm_account vm_image vm_scope'), location:val('vm_location')
            });
            if (version!==sequence) return;
            if (!Array.isArray(data) || !data.length) throw Error('未找到可用规格，请切换到全部规格、其他镜像或地区。');
            size.replaceChildren(...data.map(row=>{
                const option = new Option(row.size_name,row.name);
                option.dataset.premium = String(row.premium);
                return option;
            }));
            if (data.some(row=>row.name===size.dataset.default)) size.value = size.dataset.default;
            status.textContent = '已找到 '+data.length+' 种规格。实际容量与配额以创建时的订阅状态为准。';
        } catch (error) {
            if (version!==sequence) return;
            size.replaceChildren(new Option('暂无可用规格',''));
            status.textContent = error.message;
            status.classList.add('av-error');
        } finally {
            if (version===sequence) {loading = false; summary();}
        }
    },250);
}

by('query_price').onclick = async()=>{
    const version = ++pricing;
    rate = '正在查询…';
    summary();
    try {
        const data = await post(base+'/price',{...proxy(),vm_size:val('vm_size'),location:val('vm_location')});
        if (version===pricing) rate = data.rates?.[windows()?'windows':'linux'] ?? '暂无此规格的按需报价';
    } catch (error) {
        if (version===pricing) rate = error.message;
    }
    summary();
};
by('load_available_models').onclick = reloadSizes;
by('test_socks5').onclick = async e=>{
    e.currentTarget.disabled = true;
    try {await show('代理测试',(await post('/proxy/test',proxy())).msg);}
    catch (error) {await show('测试失败',error.message);}
    finally {by('test_socks5').disabled = false;}
};
by('check_malaysiawest').onclick = async()=>{
    const account = val('vm_account');
    if (!account) return show('检查区域','请先选择订阅账户');
    if (!await show('Malaysia West 检查','将尝试为 '+selected('vm_account')+' 检查或开启此区域。','继续')) return;
    by('check_malaysiawest').disabled = true;
    try {
        const result = await post('/user/azure/malaysiawest/'+account,proxy());
        await show(result.title,result.text || '请重新加载页面后再检查地区。');
        if (val('vm_location')==='malaysiawest') reloadSizes();
    } catch (error) {await show('检查失败',error.message);}
    finally {by('check_malaysiawest').disabled = false;}
};

function payload() {
    const auth = val('vm_ssh_key');
    const install = !windows() && by('nyanpass_enable').checked;
    if (!val('vm_name').trim() || !val('vm_user').trim()) throw Error('请填写虚拟机名称和管理员用户名');
    if (auth==='0' && !val('vm_passwd')) throw Error('请填写管理员密码');
    if (install && (!val('nyanpass_url') || !val('nyanpass_token'))) throw Error('请填写 nyanpass 地址和密钥');
    if (val('vm_inbound')!=='closed' && !val('vm_source').trim()) throw Error('请填写实际管理来源 IPv4 或网段，或选择不允许公网入站');
    if (val('vm_inbound')==='custom' && !val('vm_ports')) throw Error('请填写额外开放的 TCP 端口');
    return {
        ...proxy(true), ...fields('vm_name vm_remark vm_user vm_image vm_size vm_location vm_account vm_disk_size vm_disk_type vm_cache vm_inbound vm_source vm_ports vm_tags vm_diagnostics vm_traffic_rule create_ipv6 create_check'),
        vm_use_default:auth==='default'?'1':'0',vm_ssh_key:auth==='default'?'0':auth,
        vm_passwd:auth==='0'?val('vm_passwd'):'',vm_script:windows()?'':val('vm_script'),
        nyanpass_enable:install?'1':'0',nyanpass_token:install?val('nyanpass_token'):'',nyanpass_url:install?val('nyanpass_url'):'',
        task_uuid:'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g,c=>{
            const byte = crypto.getRandomValues(new Uint8Array(1))[0];
            return (c==='x' ? byte&15 : (byte&3)|8).toString(16);
        })
    };
}

by('create').onclick = async()=>{
    if (busy) return;
    let data;
    try { data = payload(); } catch(error) {return show('检查配置',error.message);}
    const message = summary().map(([k,v])=>k+'　'+v).join('\n')
        + '\n名称　'+data.vm_name+'\n代理　'+selected('proxy_mode')
        + '\n\n删除虚拟机时，新建的系统盘、网卡及其公网 IP 默认一并删除。请提前备份所需数据。'
        + '\n创建后开始计费。部分失败时已创建的资源会保留，请核对后再试。';
    if (!await show('确认创建虚拟机',message,'同意计费并创建')) return;
    busy = true;
    summary();
    progress.hidden = false;
    progress.value = 0;
    by('av-ok').hidden = true;
    show('正在创建','正在检查订阅，请勿关闭页面');
    const poll = setInterval(async()=>{
        try {
            const res = await fetch('/user/progress/'+data.task_uuid);
            const task = await res.json();
            if (busy) {
                progress.value = Number(task.schedule);
                by('av-message').textContent = task.current;
            }
        } catch { /* The create response is authoritative. */ }
    },1800);
    let result;
    try { result = await post(base,data); }
    catch (error) { result = {title:'创建未完成',content:error.message || fallback}; }
    finally {
        clearInterval(poll);
        busy = false;
        progress.hidden = true;
        by('av-ok').hidden = false;
        by('av-title').textContent = result?.title || '创建结果';
        by('av-message').textContent = result?.content || fallback;
        summary();
    }
    if (result.status==1) {
        by('create').disabled = true;
        setTimeout(()=>location.assign(base),1200);
    }
};

for (const el of root.querySelectorAll('select[data-default]')) {
    if ([...el.options].some(option=>option.value===el.dataset.default)) el.value = el.dataset.default;
}
const refreshIds = new Set('vm_account vm_location vm_image vm_scope proxy_mode proxy_protocol socks5_port socks5_address socks5_user socks5_passwd'.split(' '));
by('av-settings').addEventListener('change',event=>{
    if (refreshIds.has(event.target.id)) return reloadSizes();
    if (event.target.id==='vm_size') resetRate();
    summary();
});
by('av-settings').addEventListener('input',event=>{
    if (event.target.tagName==='INPUT') summary();
});
reloadSizes();
