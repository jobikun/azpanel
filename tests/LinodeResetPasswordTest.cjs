// node tests/LinodeResetPasswordTest.cjs with Playwright and Chromium installed.
// All browser requests are fulfilled locally or blocked, including asset requests.
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require('playwright');

async function main() {
    const browser = await chromium.launch({channel:process.env.CHROME_CHANNEL});
    try {
        const page = await browser.newPage({serviceWorkers:'block'});
        page.setDefaultTimeout(4000);
        const origin = 'https://panel.invalid';
        const base = '/user/server/linode';
        const options = {provider:'linode', accounts:[{id:7, label:'Mock'}], proxies:[], csrf:'test-csrf'};
        const rows = [21, 42].map(id=>({id, label:'test-'+id, status:'offline', specs:{}}));
        const disks = [{id:12, label:'System', filesystem:'ext4'}, {id:13, label:'Swap', filesystem:'swap'}];
        const reads = [], writes = [], errors = [];
        page.on('pageerror', error=>errors.push(error.message));
        await page.route('**/*', route=>{
            const req = route.request();
            const url = new URL(req.url());
            if (url.origin !== origin) return route.abort();
            const file = url.pathname;
            if (file === base) {
                return route.fulfill({contentType:'text/html', body:`<!doctype html><meta charset="utf-8">
                    <nav id="navigation"></nav><span id="crumb"></span>
                    <div id="cloud-heading"></div><main id="cloud-content"></main>
                    <script type="application/json" id="cloud-options">${JSON.stringify(options)}</script>
                    <script type="module" src="/app.js"></script>`});
            }
            if (['/app.js','/ui.js','/instances.js'].includes(file)) {
                return route.fulfill({path:path.join(__dirname,'../public/static/js/cloud',file)});
            }
            if (!file.startsWith(base+'/7/')) return route.abort();
            const resource = file.slice((base+'/7/').length);
            const reply = data=>route.fulfill({json:{status:1, data}});
            if (req.method() === 'POST') {
                writes.push([resource, req.headers()['x-cloud-csrf'], req.postDataJSON()]);
                return reply({});
            }
            reads.push(resource+url.search);
            if (resource === 'instances') return reply(rows);
            if (resource === 'instance' && url.search === '?id=42') return reply(rows[1]);
            if (resource === 'disks' && url.search === '?id=42') return reply(disks);
            return route.fulfill({status:400, json:{status:0, content:'Unexpected request'}});
        });
        await page.goto(origin+base+'?id=7');
        await page.locator('tbody [data-act=settings]').nth(1).click();
        const diskRequest = page.waitForResponse(response=>new URL(response.url()).pathname.endsWith('/disks'));
        await page.locator('[data-act=reset_password]').click();
        assert.equal((await diskRequest).url(), origin+base+'/7/disks?id=42');
        const dialog = page.locator('dialog[open]');
        await dialog.waitFor();
        assert.deepEqual(reads, ['instances','instance?id=42','disks?id=42']);
        assert.equal(await dialog.locator('option[value="13"]').count(), 0);
        await dialog.locator('select[name=disk_id]').selectOption('12');
        await dialog.locator('[name=root_pass]').fill('offline-test-only');
        await dialog.locator('[type=submit]').click();
        await dialog.waitFor({state:'detached'});
        disks.shift(); // A swap-only disk list must not allow a second reset.
        await page.locator('[data-act=reset_password]').click();
        await page.getByText('当前实例没有可选的系统盘', {exact:false}).waitFor();
        assert.equal(await dialog.count(), 0);
        assert.deepEqual(writes, [['reset_password','test-csrf',{id:42,disk_id:'12',root_pass:'offline-test-only'}]]);
        assert.deepEqual(errors, []);
        console.log('PASS Linode UI loads the selected instance disks and submits the selected disk ID');
    } finally {
        await browser.close();
    }
}
main().catch(error=>{console.error(error); process.exitCode = 1;});
