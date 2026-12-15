// Older views use both MDUI and jQuery. Keep tokens off external and read-only requests.
(() => {
    'use strict';
    const token = document.querySelector('meta[name="cloud-csrf"]')?.content;
    if (!token) return;
    function attach(options) {
        const method = String(options.method || options.type || 'GET').toUpperCase();
        if (['GET', 'HEAD'].includes(method) || new URL(options.url || location.href, document.baseURI).origin !== location.origin) return;
        options.headers = {...options.headers, 'X-Cloud-Csrf': token};
    }
    window.jQuery?.ajaxPrefilter(attach);
    const $ = window.mdui?.$;
    if (!$) return;
    const send = $.ajax;
    $.ajax = function (options) {
        const request = {...options};
        attach(request);
        return send.call(this, request);
    };
})();
