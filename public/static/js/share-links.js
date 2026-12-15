(() => {
    'use strict';
    // A configured canonical URL may differ from the management UI. Otherwise use
    // the browser origin, never an untrusted host value echoed by the server.
    function shareUrl(path) {
        const browserOrigin = new URL(location.origin);
        browserOrigin.protocol = 'https:';
        const value = new URL(path, browserOrigin);
        if (value.protocol !== 'https:' || value.username || value.password || value.pathname !== '/share'
            || !/^\?token=(?:[a-f0-9]{24}|[a-f0-9]{64})$/.test(value.search) || value.hash) {
            throw new Error('分享链接无效');
        }
        return value.href;
    }

    async function copy(pathPromise) {
        const link = Promise.resolve(pathPromise).then(shareUrl);
        try {
            if (navigator.clipboard?.write && window.ClipboardItem) {
                const content = link.then(value => new Blob([value], {type: 'text/plain'}));
                await navigator.clipboard.write([new ClipboardItem({'text/plain':content})]);
            } else {
                const value = await link;
                if (!navigator.clipboard?.writeText) throw new Error();
                await navigator.clipboard.writeText(value);
            }
            mdui.snackbar({message:'链接已复制，请直接导入，不要预览'});
        } catch {
            try {
                const value = await link;
                window.prompt('剪贴板不可用，请手动复制。链接只可领取一次，请勿预览。', value);
            } catch {
                mdui.alert('无法获取分享链接，请刷新列表核对领取状态和有效期。');
            }
        }
    }
    window.panelShares = {copy};
    async function request(id, action) {
        const reply = await fetch('/user/share/' + id + '/' + action, {
            method: 'POST', cache: 'no-store',
            headers: {'X-Cloud-Csrf': document.querySelector('meta[name="cloud-csrf"]').content}
        });
        const data = await reply.json();
        if (!reply.ok || Number(data.status) !== 1) throw new Error();
        return data;
    }
    document.querySelectorAll('[data-share-id]').forEach(button => {
        button.onclick = async () => {
            button.disabled = true;
            try {
                await copy(request(button.dataset.shareId, 'copy').then(data => data.path));
            } finally {
                button.disabled = false;
            }
        };
    });
    document.querySelectorAll('[data-renew-id]').forEach(button => {
        button.onclick = () => mdui.confirm('确认重新签发？新链接有效期为 24 小时，仅可领取一次。', '重新签发', async () => {
            button.disabled = true;
            try {
                await request(button.dataset.renewId, 'renew');
                location.reload();
            } catch {
                button.disabled = false;
                mdui.alert('无法重新签发，请刷新后检查链接状态及密钥。');
            }
        });
    });
})();
