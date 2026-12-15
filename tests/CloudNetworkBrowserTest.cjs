// Run with Playwright and Chromium. All cloud requests are intercepted locally.
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require('playwright');

async function main() {
    const browser = await chromium.launch({channel:process.env.CHROME_CHANNEL});
    try {
        const page = await browser.newPage({serviceWorkers:'block'});
        page.setDefaultTimeout(4500);
        const origin = 'https://panel.invalid';
        const errors = [], writes = [];
        const data = {
            regions:[{id:'us-east',label:'Newark'}],
            plans:[{id:'g6-nanode-1',class:'nanode',label:'Nanode',disk:25600,memory:1024,vcpus:1,price:{monthly:5}}],
            images:[{id:'linode/debian12',label:'Debian 12'}],
            keys:[], availability:[], instances:[], records:[],
            domains:[{id:5,domain:'example.org',name:'example.org'}],
            vpcs:[{id:12,region:'us-east',label:'Network'}],
            firewalls:[{id:9,label:'public-fw',status:'enabled'}],
        };
        page.on('pageerror', error=>errors.push(error.message));
        await page.route('**/*', route=>{
            const req = route.request();
            const url = new URL(req.url());
            if (url.origin !== origin) return route.abort();
            if (/^\/(cloud\/(app|ui|instances|resources)|cloud-(create|firewall))\.js$/.test(url.pathname)) {
                return route.fulfill({path:path.join(__dirname,'../public/static/js',url.pathname)});
            }
            const match = url.pathname.match(/^\/user\/server\/(linode|digitalocean)(?:\/create|\/7\/(\w+))?$/);
            if (!match) return route.abort();
            const [,provider,resource] = match;
            if (!resource) {
                const options = {provider, accounts:[{id:7, label:'Mock'}], proxies:[], csrf:'test-csrf'};
                return route.fulfill({contentType:'text/html', body:`<!doctype html><meta charset="utf-8">
                    <nav id="navigation"></nav><span id="crumb"></span>
                    <div id="cloud-heading"></div><main id="cloud-content"></main>
                    <script type="application/json" id="cloud-options">${JSON.stringify(options)}</script>
                    <script type="module" src="/cloud/app.js"></script>`});
            }
            if (req.method() === 'POST') {
                writes.push([provider, resource, req.postDataJSON()]);
                return route.fulfill({json:{status:1,data:{id:42}}});
            }
            if (resource === 'interface_settings' && !data.interface_settings) {
                return route.fulfill({json:{status:0,content:'HTTP 403'}});
            }
            if (!Object.hasOwn(data,resource)) errors.push('Unexpected resource ' + resource);
            return route.fulfill({json:{status:1,data:data[resource] || []}});
        });

        const next = page.locator('.cc-next');
        for (const settings of [
            {default:'legacy_config',legacy_config:true,linode:false},
            {default:'linode',legacy_config:false,linode:true},
            {default:'legacy_config',legacy_config:true,linode:true},
            null,
        ]) {
            data.interface_settings = settings;
            await page.goto(origin+'/user/server/linode/create?id=7');
            await next.click();
            await next.click();
            await page.locator('.cc-names').fill('demo-01');
            await page.locator('[data-auth=profile]').click();
            await page.locator('.cc-firewall').selectOption('9');
            const mode = page.locator('.cc-interface');
            assert.equal(await mode.inputValue(), settings?.default || '');
            assert.equal(await page.locator('.cc-vpc').isDisabled(), settings?.linode === false);
            assert.equal(await page.locator('.cc-private').isDisabled(), settings?.legacy_config === false);
            if (!settings) {
                await next.click();
                await page.locator('.cc-feedback').getByText('请按账户的网卡类型选择防火墙关联方式').waitFor();
                assert.equal(writes.length, 0);
                await mode.selectOption('legacy_config');
            }
            await next.click();
            await page.locator('dialog[open] [type=submit]').click();
            await page.waitForURL(origin+'/user/server/linode?id=7#instances');
            assert.equal(writes.length, 1);
            const [provider,resource,params] = writes.shift();
            assert.equal(provider,'linode');
            assert.equal(resource,'create');
            assert.equal(params.interface_generation, settings?.default || 'legacy_config');
            assert.equal(params.firewall_id,'9');
        }

        for (const provider of ['digitalocean','linode']) {
            const isDO = provider === 'digitalocean';
            const base = origin+'/user/server/'+provider+'?id=7';
            await page.goto(base+'#domains');
            await page.locator('tbody [data-act=records]').first().click();
            await page.locator('[data-act=create_record]').click();
            const ttl = page.locator('dialog [name='+(isDO?'ttl':'ttl_sec')+']');
            await ttl.fill(isDO?'29':'');
            assert.equal(await ttl.evaluate(input=>input.checkValidity()), !isDO);
            await ttl.fill('30');
            assert.equal(await ttl.evaluate(input=>input.checkValidity()), true);
            await page.locator('dialog [data-close]').first().click();
            await page.goto(base+'#firewalls');
            await page.locator('[data-act=firewall]').click();
            const name = page.locator('.fw-editor [name=name]');
            await name.fill('x');
            assert.equal(await name.evaluate(input=>input.checkValidity()), false);
            await name.fill(isDO?'ab':'abc');
            assert.equal(await name.evaluate(input=>input.checkValidity()), true);
            const max = isDO ? 50 : 25;
            await page.locator('[data-add=inbound]').click();
            await page.locator('[data-add=outbound]').evaluate((button,count)=>{
                for (let i=1; i<count; i++) button.click();
            }, max);
            assert.equal(await page.locator('.fw-rule').count(), max);
            assert.equal(await page.locator('[data-add]:disabled').count(), 2);
        }
        assert.deepEqual(writes, []);
        assert.deepEqual(errors, []);
        console.log('PASS Linode interface selection, manual fallback, DigitalOcean and Linode firewall and DNS boundaries');
    } finally {
        await browser.close();
    }
}
main().catch(error=>{console.error(error); process.exitCode = 1;});
