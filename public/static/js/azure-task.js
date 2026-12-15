// Shared by the Azure resource group list and VM detail view.
'use strict';
let azureBusy = false;

function runAzureTask(button, action, method, data, track = true) {
    if (azureBusy) return;
    azureBusy = true;
    const uuid = guid();
    const load = mdui.alert('<p id="hint">准备中</p><div class="mdui-progress"><div id="azure-progress" class="mdui-progress-' + (track ? 'determinate' : 'indeterminate') + '"></div></div>', '进行中');
    let timer, query;
    let stopped = false;
    function stop() {
        stopped = true;
        clearTimeout(timer);
        if (query) query.abort();
        window.removeEventListener('pagehide', stop);
        load.close();
        azureBusy = false;
    }
    function poll() {
        if (stopped) return;
        query = $.ajax({
            method: 'GET', url: '/user/progress/' + uuid, dataType: 'json', timeout: 8000,
            success: function (result) {
                if (stopped) return;
                $('#azure-progress').css('width', Math.min(100, Math.max(0, Number(result.schedule) || 0)) + '%');
                $('#hint').text(result.current || '');
            },
            complete: function () {
                if (!stopped) timer = setTimeout(poll, 2000);
            }
        });
    }
    window.addEventListener('pagehide', stop);
    if (track) {
        data.task_uuid = uuid;
        timer = setTimeout(poll, 1500);
    }
    $.ajax({
        method: method,
        headers: {'X-Cloud-Csrf': document.querySelector('meta[name="cloud-csrf"]').content},
        url: '/user/server/azure/' + action + '/' + encodeURIComponent($(button).data('id')),
        data: proxyRequestData(data), dataType: 'json', timeout: 360000,
        success: function (result) {
            if (stopped) return;
            stop();
            mdui.alert($('<div>').text(result.content || '').html(), $('<div>').text(result.title || '').html());
            if (result.status == '1') {
                setTimeout(function () { window.location.reload(); }, 1500);
            }
        },
        error: function () {
            if (stopped) return;
            stop();
            mdui.alert('请求中断或超时，操作可能仍在进行。请先核对 Azure 活动日志和资源状态，避免重复操作。', '结果未确认');
        }
    });
}

function guid() {
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
        var r = Math.random() * 16 | 0, v = c == 'x' ? r : (r & 0x3 | 0x8);
        return v.toString(16);
    });
}

function proxyRequestData(extra) {
    var mode = $('#proxy_mode').val() || 'none';
    var data = extra || {};
    data.proxy_mode = mode;
    data.proxy_id = mode.indexOf('pool:') === 0 ? mode.replace('pool:', '') : 0;
    return data;
}

function changeIpv4(that) {
    mdui.confirm('将创建新的公网 IPv4 并替换当前主 IPv4，旧公网 IPv4 会在解绑后删除。', '更换确认',
        function () { runAzureTask(that, 'change', 'POST', {}); });
}

function addIpv4(that) {
    mdui.confirm('将增加一个额外的公网 IPv4，并尝试重启虚拟机，可能增加费用。', '增加确认',
        function () { runAzureTask(that, 'addipv4', 'POST', {}); });
}
