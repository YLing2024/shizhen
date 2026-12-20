/* Shared helpers. No framework, no innerHTML with untrusted data. */
(function () {
    'use strict';

    function el(tag, props, children) {
        var node = document.createElement(tag);
        if (props) {
            Object.keys(props).forEach(function (k) {
                var v = props[k];
                if (v === null || v === undefined || v === false) return;
                if (k === 'class') node.className = v;
                else if (k === 'text') node.textContent = v;
                else if (k === 'dataset') Object.keys(v).forEach(function (d) { node.dataset[d] = v[d]; });
                else if (k.indexOf('on') === 0 && typeof v === 'function') node.addEventListener(k.slice(2), v);
                else node.setAttribute(k, v === true ? '' : v);
            });
        }
        (children || []).forEach(function (c) {
            if (c === null || c === undefined) return;
            node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
        });
        return node;
    }

    function fmtBytes(n) {
        n = Number(n) || 0;
        if (n >= 1073741824) return (n / 1073741824).toFixed(2) + ' GB';
        if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
        if (n >= 1024) return Math.round(n / 1024) + ' KB';
        return n + ' B';
    }

    function pad(n) { return n < 10 ? '0' + n : '' + n; }

    function fmtDate(ts, withTime) {
        var d = new Date((Number(ts) || 0) * 1000);
        var out = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
        if (withTime) out += ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
        return out;
    }

    function fmtDuration(sec) {
        sec = Math.max(0, Math.round(Number(sec) || 0));
        var h = Math.floor(sec / 3600);
        var m = Math.floor((sec % 3600) / 60);
        var s = sec % 60;
        if (h > 0) return h + ':' + pad(m) + ':' + pad(s);
        return m + ':' + pad(s);
    }

    var toastTimer = null;
    function toast(msg) {
        var box = document.getElementById('toast');
        if (!box) return;
        box.textContent = msg;
        box.classList.add('is-on');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { box.classList.remove('is-on'); }, 2200);
    }

    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text).catch(function () { return legacyCopy(text); });
        }
        return Promise.resolve(legacyCopy(text));
    }

    function legacyCopy(text) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.top = '-1000px';
        document.body.appendChild(ta);
        ta.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        document.body.removeChild(ta);
        if (!ok) throw new Error('copy failed');
    }

    function AuthError(message) {
        this.name = 'AuthError';
        this.message = message || '登录已过期';
    }
    AuthError.prototype = Object.create(Error.prototype);

    /**
     * fetch JSON from same-origin API. Throws AuthError if the gateway
     * bounced us to an HTML login page, Error with the server's message
     * otherwise.
     */
    function api(path, opts) {
        opts = opts || {};
        var init = {
            method: opts.method || 'GET',
            credentials: 'same-origin',
            headers: Object.assign({ 'Accept': 'application/json' }, opts.headers || {})
        };
        if (opts.body !== undefined) {
            if (opts.body instanceof FormData) {
                init.body = opts.body;
            } else {
                init.headers['Content-Type'] = 'application/json';
                init.body = JSON.stringify(opts.body);
            }
        }
        return fetch(path, init).then(function (res) {
            var ct = res.headers.get('content-type') || '';
            if (res.redirected || ct.indexOf('application/json') === -1) {
                throw new AuthError();
            }
            return res.json().catch(function () { throw new Error('服务返回异常'); }).then(function (data) {
                if (!res.ok || !data || data.ok !== true) {
                    throw new Error((data && data.error) || ('请求失败（' + res.status + '）'));
                }
                return data;
            });
        });
    }

    function loginNotice(err) {
        if (err && err.name === 'AuthError') {
            return '登录已过期，请重新登录（点击右上角登录）';
        }
        return (err && err.message) || '出错了';
    }

    window.SZ = {
        el: el,
        fmtBytes: fmtBytes,
        fmtDate: fmtDate,
        fmtDuration: fmtDuration,
        toast: toast,
        copyText: copyText,
        api: api,
        AuthError: AuthError,
        loginNotice: loginNotice
    };
})();
