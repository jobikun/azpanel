// Run with Playwright. The test host and its resources are served entirely by interception.
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require('playwright');

async function main() {
    const browser = await chromium.launch({channel:process.env.CHROME_CHANNEL});
    try {
        const page = await browser.newPage({serviceWorkers:'block', viewport:{width:390,height:844}});
        page.setDefaultTimeout(5000);
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        await page.route('**/*', route => {
            const {origin, pathname} = new URL(route.request().url());
            if (origin !== 'http://panel.invalid') return route.abort();
            if (pathname === '/') return route.fulfill({contentType:'text/html', body:
                '<!doctype html><meta charset="utf-8"><main></main>' +
                '<script id="cloud-options" type="application/json">{"provider":"linode","csrf":"test"}</script>'});
            if (['/cloud/ui.js','/cloud/instances.js','/cloud-insights.js'].includes(pathname)) {
                return route.fulfill({path:path.join(__dirname,'../public/static/js',pathname)});
            }
            return route.abort();
        });
        await page.goto('http://panel.invalid/');
        await page.evaluate(async () => {
            const ui = await import('/cloud/ui.js');
            const {renderInstances} = await import('/cloud/instances.js');
            const {renderBackups, renderMetrics} = await import('/cloud-insights.js');
            const root = document.querySelector('main');
            const row = {id:9, label:'current', ipv4:['192.0.2.11'], specs:{}, status:'offline', backups:{enabled:false}};
            const ctx = {
                el:root, escape:ui.esc, icon:ui.icon, account:{label:'fixture'}, query,
                mutate:()=>{ throw Error('Unexpected write'); }
            };
            const pending = [];
            function query(name) {
                return new Promise((resolve,reject) => pending.push({name,resolve,reject}));
            }
            function next(name) {
                const entry = pending.shift();
                if (!entry || entry.name !== name) throw Error('Unexpected read, expected ' + name);
                return entry;
            }
            const stale = renderInstances(ctx);
            const fresh = renderInstances(ctx);
            const old = next('instances');
            next('instances').resolve([row]);
            await fresh;
            old.resolve([{...row,id:1,label:'stale'}]);
            await stale;
            Object.assign(window,{ctx,ui,row,next,renderMetrics,renderBackups});
        });
        assert.equal(await page.locator('[data-act=detail]').textContent(), 'current');
        await page.locator('[data-act=copy]').click();
        assert.equal(await page.locator('dialog pre').textContent(), '192.0.2.11');
        await page.locator('dialog [type=submit]').click();
        await page.locator('[data-act=settings]').click();
        await page.evaluate(() => next('instance').resolve(row));
        await page.locator('[data-act=reset_password]').click();
        await page.locator('[data-act=network]').click();
        await page.evaluate(() => next('disks').resolve([{id:7,label:'OS',filesystem:'ext4'}]));
        assert.equal(await page.locator('dialog').count(),0);
        await page.locator('[data-act=instance_ips]').click();
        await page.locator('[data-act=detail]').click();
        await page.evaluate(() => next('instance_ips').resolve({private:'example'}));
        assert.equal(await page.locator('dialog').count(),0);
        assert.equal(await page.evaluate(async () => {
            await renderBackups(ctx,row);
            ctx.el.querySelector('.ci-refresh').click();
            const stale = next('instance');
            await renderBackups(ctx,row);
            stale.resolve({...row,backups:{enabled:true}});
            await Promise.resolve();
            return row.backups.enabled;
        }),false);
        assert.equal((await page.locator('.ci-area .pill').textContent()).trim(),'未开启');
        await page.evaluate(async () => {
            const current = {...ctx,isDO:true};
            const pending = renderMetrics(current,row);
            const first = next('metrics');
            const selector = document.querySelector('.ci-period');
            selector.value='1';
            selector.dispatchEvent(new Event('change'));
            next('metrics').resolve({data:{result:[]}});
            first.reject(Error('stale error'));
            await pending;
        });
        assert.equal(await page.locator('.ci-chart [role=alert]').count(),0);
        const timeout = await page.evaluate(async () => {
            const originalTimer = window.setTimeout;
            const originalFetch = window.fetch;
            const waits = [], messages = [], calls = [];
            try {
                window.setTimeout = (fn, ms) => {waits.push(ms); return originalTimer(fn,0);};
                window.fetch = (url,{signal,method}) => {
                    calls.push(method);
                    const stalled = () => new Promise((resolve,reject) =>
                        signal.addEventListener('abort',()=>reject(signal.reason),{once:true}));
                    return method === 'GET' ? stalled() : Promise.resolve({ok:true,json:stalled});
                };
                for (const method of ['GET','POST']) {
                    try { await ui.request('/fake',method); }
                    catch(e) { messages.push(e.message); }
                }
            } finally { window.setTimeout=originalTimer; window.fetch=originalFetch; }
            return {waits,calls,messages};
        });
        assert.deepEqual(timeout.waits,[45000,120000]);
        assert.deepEqual(timeout.calls,['GET','POST']);
        assert.match(timeout.messages[0],/超时/);
        assert.match(timeout.messages[1],/结果未确认.*重复提交/);
        assert.deepEqual(errors,[]);
        console.log('PASS cloud navigation, stale dialogs, backup/metrics ordering, clipboard fallback and fetch timeouts');
    } finally { await browser.close(); }
}
main().catch(error=>{console.error(error); process.exitCode=1;});
