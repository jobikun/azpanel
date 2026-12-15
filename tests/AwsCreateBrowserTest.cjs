// Optional, offline browser test. Both the page and every HTTP response are local fixtures.
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { chromium } = require('playwright');

const source = file => readFileSync(resolve(__dirname, '..', file), 'utf8');
const options = {
    accounts: '<option value="1" data-proxy="9">Demo</option>',
    images: '<option value="ubuntu-24.04">Ubuntu</option>',
    sizes: '<option value="t3.small">t3.small</option>',
    locations: '<option value="us-east-1">us-east-1</option>',
    proxies: '<option value="pool:9">Proxy</option>',
};
const html = source('app/view/user/aws/server/create.html')
    .replace(/{volist name="(\w+)"[^}]*}[\s\S]*?{\/volist}/g, (_, key) => options[key])
    .replace(/{if [^}]*}[\s\S]*?{\/if}|{include [^}]*}/g, '')
    .replace('{$csrf}', 'browser-test-csrf');
const uuidPattern = source('route/app.php').match(/'uuid'\s*=>\s*'([^']+)'/)[1];
const routeUuid = new RegExp('^' + uuidPattern + '$');

async function scenario(browser, fallback) {
    const page = await browser.newPage({ serviceWorkers: 'block' });
    page.setDefaultTimeout(7000);
    const errors = [], proxies = [], launches = [], polls = [];
    page.on('pageerror', e => errors.push(e.message));
    if (fallback) await page.addInitScript(() => Object.defineProperty(crypto, 'randomUUID', {value: undefined}));
    const origin = 'https://azpanel.invalid';
    let complete;
    const pending = new Promise(resolve => { complete = resolve; });
    await page.route('**/*', route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname === '/user/server/aws/create') return route.fulfill({contentType:'text/html', body:html});
        if (url.pathname === '/static/js/aws-create.js') {
            return route.fulfill({contentType:'text/javascript', body:source('public/static/js/aws-create.js')});
        }
        if (url.pathname === '/proxy/test') {
            proxies.push(request);
            return route.fulfill({json:{status:true, msg:'Proxy OK'}});
        }
        if (url.pathname === '/user/server/aws' && request.method() === 'POST') {
            launches.push(request);
            return pending.then(() => route.fulfill({json:{status:'1', content:'Launch OK'}}));
        }
        if (url.pathname.startsWith('/user/progress/')) {
            polls.push(url.pathname);
            return route.fulfill({json:{schedule:35, current:'Checking image'}});
        }
        return route.abort();
    });
    try {
        await page.goto(origin + '/user/server/aws/create');
        await page.selectOption('#vm_size', 'custom');
        await page.fill('#specified_size', 'a1.medium');
        assert.match(await page.textContent('#ec-arch'), /^ARM64/);
        await page.selectOption('#vm_size', 't3.small');
        assert.match(await page.textContent('#ec-arch'), /^x86_64/);
        await page.selectOption('#ipv6_network', 'true');
        assert.match(await page.textContent('#ec-summary'), /本批共用一个新 VPC/);
        await page.locator('details:has(#proxy_mode) summary').click();
        await page.selectOption('#proxy_mode', 'manual');
        await page.click('#test_socks5');
        assert.equal(await page.evaluate(() => document.activeElement.name), 'socks5_address');
        await page.fill('[name=socks5_address]', 'example.invalid');
        await page.fill('[name=socks5_port]', '65536');
        await page.click('#test_socks5');
        assert.equal(await page.evaluate(() => document.activeElement.name), 'socks5_port');
        await page.fill('[name=socks5_port]', '1080');
        await page.click('#test_socks5');
        await page.getByText('Proxy OK').waitFor();
        assert.equal(proxies.length, 1);
        assert.equal(proxies[0].headers()['x-cloud-csrf'], 'browser-test-csrf');
        assert.equal(new URLSearchParams(proxies[0].postData()).get('socks5_port'), '1080');

        await page.selectOption('#proxy_mode', 'account');
        const tested = page.waitForResponse(origin + '/proxy/test');
        await page.click('#test_socks5');
        await tested;
        assert.equal(proxies[1].postData(), 'proxy_mode=pool%3A9');
        await page.fill('#vm_name', 'web-01');
        await page.fill('#key_name', 'demo');
        await page.fill('#management_cidr', '192.0.2.1');
        await page.click('#create');
        await page.click('#ec-launch');
        await page.getByText('35% · Checking image').waitFor();
        assert.equal(launches.length, 1);
        const launch = launches[0];
        assert.equal(launch.headers()['x-cloud-csrf'], 'browser-test-csrf');
        const body = launch.postDataBuffer().toString('utf8');
        assert.ok(!body.includes('socks5_address'));
        const uuid = body.match(/name="task_uuid"\r\n\r\n([^\r]+)/)[1];
        assert.match(uuid, routeUuid);
        assert.match(uuid, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
        assert.ok(polls.length && polls.every(path => path === '/user/progress/' + uuid));
        complete();
        await page.locator('#ec-progress a').waitFor();
        assert.deepEqual(errors, []);
    } finally {
        complete();
        await page.close();
    }
}

async function management(browser) {
    const page = await browser.newPage({serviceWorkers:'block'});
    page.setDefaultTimeout(5000);
    const errors = [], writes = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(() => Object.defineProperty(navigator, 'clipboard', {value: undefined}));
    const origin = 'https://azpanel.invalid';
    const settings = {
        provider:'aws', csrf:'test-csrf', regions:{'us-east-1':'US East'},
        accounts:[{id:1,email:'demo@example.invalid'}],
        sizes:['t3.small','t3.micro','c7g.medium','a1.medium'], arm_sizes:['c7g.medium','a1.medium']
    };
    const vm = source('app/view/user/vm.html').replace('{$vm_options|raw}', JSON.stringify(settings));
    const fixture = {Reservations:[{Instances:[{
        InstanceId:'i-12345678', InstanceType:'t3.small', Architecture:'x86_64',
        PublicIpAddress:'192.0.2.1', State:{Name:'running'},
        NetworkInterfaces:[
            {Attachment:{DeviceIndex:1}, Ipv6Addresses:[{Ipv6Address:'2001:db8::99'}]},
            {Attachment:{DeviceIndex:0}, Ipv6Addresses:[{Ipv6Address:'2001:db8::1',IsPrimaryIpv6:true},{Ipv6Address:'2001:db8::2'}]}
        ],
    }]}]};
    await page.route('**/*', route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname === '/user/server/aws') return route.fulfill({contentType:'text/html', body:vm});
        if (['/static/js/vm.js','/static/js/cloud/ui.js'].includes(url.pathname)) {
            return route.fulfill({contentType:'text/javascript',body:source('public'+url.pathname)});
        }
        if (url.pathname === '/user/server/aws/1') return route.fulfill({json:fixture});
        if (url.pathname === '/user/server/aws/changeipv6') {
            writes.push(request);
            return route.fulfill({json:{status:1,content:'IPv6 OK'}});
        }
        return route.abort();
    });
    try {
        await page.goto(origin + '/user/server/aws');
        await page.click('[data-act=copy]');
        assert.equal(await page.textContent('dialog pre'), '192.0.2.1');
        await page.click('dialog button[type=submit]');
        await page.getByText('管理',{exact:true}).click();
        await page.click('dialog [data-act=resize]');
        await page.waitForSelector('dialog select[name=value]');
        assert.deepEqual(await page.locator('dialog option').allTextContents(), ['选择新规格','t3.micro']);
        await page.click('dialog footer [data-close]');
        await page.getByText('管理',{exact:true}).click();
        await page.click('dialog [data-act=changeipv6]');
        await page.waitForSelector('dialog select[name=address]');
        assert.deepEqual(await page.locator('dialog option').allTextContents(), ['选择原地址','2001:db8::2']);
        await page.selectOption('dialog select[name=address]', '2001:db8::2');
        await page.click('dialog button[type=submit]');
        await page.getByText('IPv6 OK').waitFor();
        assert.equal(writes.length, 1);
        assert.equal(writes[0].headers()['x-cloud-csrf'], 'test-csrf');
        assert.equal(writes[0].postDataJSON().expected_ipv6, '2001:db8::2');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
}

(async () => {
    const browser = await chromium.launch({channel:process.env.CHROME_CHANNEL || undefined});
    try {
        await scenario(browser, false);
        await scenario(browser, true);
        await management(browser);
        console.log('AWS browser: proxy, CSRF, UUID, polling, ARM, batch network, resize, copy and IPv6 passed');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
