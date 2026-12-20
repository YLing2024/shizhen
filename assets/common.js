/* Shared DOM, formatting, clipboard, toast and API helpers.
 * All untrusted strings are inserted with textContent / attributes, never
 * innerHTML. Exposes window.SZ for page scripts. */
(function () {
    'use strict';

    var SVG_NS = 'http://www.w3.org/2000/svg';

    function el(tag, props, children) {
        var node = document.createElement(tag);
        if (props) {
            Object.keys(props).forEach(function (k) {
                var v = props[k];
                if (v === null || v === undefined || v === false) return;
                if (k === 'class') node.className = v;
                else if (k === 'text') node.textContent = v;
                else if (k === 'dataset') {
                    Object.keys(v).forEach(function (d) { node.dataset[d] = v[d]; });
                } else if (k.indexOf('on') === 0 && typeof v === 'function') {
                    node.addEventListener(k.slice(2), v);
                } else if (k === 'hidden' || k === 'disabled' || k === 'checked' || k === 'selected') {
                    if (v) node[k] = true;
                } else {
                    node.setAttribute(k, v === true ? '' : String(v));
                }
            });
        }
        (children || []).forEach(function (c) {
            if (c === null || c === undefined || c === false) return;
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
    function toast(msg, kind) {
        var box = document.getElementById('toast');
        if (!box) return;
        box.textContent = msg;
        box.classList.toggle('is-error', kind === 'error');
        box.setAttribute('aria-live', kind === 'error' ? 'assertive' : 'polite');
        box.classList.add('is-on');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            box.classList.remove('is-on');
            box.classList.remove('is-error');
        }, kind === 'error' ? 3200 : 2200);
    }

    function legacyCopy(text) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.top = '-1000px';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        var ok = false;
        try {
            ok = document.execCommand('copy');
        } catch (e) {
            ok = false;
        }
        document.body.removeChild(ta);
        if (!ok) throw new Error('copy failed');
    }

    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text).catch(function () {
                return new Promise(function (resolve, reject) {
                    try { legacyCopy(text); resolve(true); } catch (e) { reject(e); }
                });
            });
        }
        return new Promise(function (resolve, reject) {
            try { legacyCopy(text); resolve(true); } catch (e) { reject(e); }
        });
    }

    function AuthError(message) {
        this.name = 'AuthError';
        this.message = message || '登录已过期';
    }
    AuthError.prototype = Object.create(Error.prototype);
    AuthError.prototype.constructor = AuthError;

    function isAuthError(err) {
        return !!(err && (err instanceof AuthError || err.name === 'AuthError'));
    }

    /**
     * Same-origin JSON API helper.
     * Treats a gateway redirect/login HTML response or a JSON 401 as
     * AuthError; all other failures become Error with the server message.
     */
    function api(path, opts) {
        opts = opts || {};
        var headers = Object.assign({ 'Accept': 'application/json' }, opts.headers || {});
        var init = {
            method: opts.method || 'GET',
            credentials: 'same-origin',
            headers: headers
        };
        if (opts.body !== undefined) {
            if (opts.body instanceof FormData) {
                init.body = opts.body;
            } else {
                headers['Content-Type'] = 'application/json';
                init.body = JSON.stringify(opts.body);
            }
        }
        return fetch(path, init).then(function (res) {
            var ct = res.headers.get('content-type') || '';
            if (res.redirected || ct.indexOf('application/json') === -1) {
                throw new AuthError();
            }
            return res.json().catch(function () {
                throw new Error('服务返回异常');
            }).then(function (data) {
                if (res.status === 401) {
                    throw new AuthError();
                }
                if (!res.ok || !data || data.ok !== true) {
                    var err = new Error((data && data.error) || ('请求失败（' + res.status + '）'));
                    err.status = res.status;
                    throw err;
                }
                return data;
            });
        }, function () {
            throw new Error('网络连接失败，请重试');
        });
    }

    function loginNotice(err) {
        if (isAuthError(err)) {
            return '登录已过期，请重新登录';
        }
        return (err && err.message) || '出错了';
    }

    /* Small helper for the inline frame logo used by empty/notice blocks. */
    function brandMark(size) {
        var svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('viewBox', '0 0 32 32');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('class', 'brand-mark');
        if (size) { svg.style.width = size + 'px'; svg.style.height = size + 'px'; }
        var r = document.createElementNS(SVG_NS, 'rect');
        r.setAttribute('x', '3.5'); r.setAttribute('y', '3.5');
        r.setAttribute('width', '19'); r.setAttribute('height', '24'); r.setAttribute('rx', '3.5');
        r.setAttribute('fill', 'none'); r.setAttribute('stroke', 'currentColor');
        r.setAttribute('stroke-width', '1.8');
        var p = document.createElementNS(SVG_NS, 'path');
        p.setAttribute('fill-rule', 'evenodd'); p.setAttribute('clip-rule', 'evenodd');
        p.setAttribute('fill', 'currentColor');
        p.setAttribute('d', 'M12 8h15a2.5 2.5 0 0 1 2.5 2.5v15A2.5 2.5 0 0 1 27 28H12a2.5 2.5 0 0 1-2.5-2.5v-15A2.5 2.5 0 0 1 12 8Zm7.5 14.5a5 5 0 1 0 0-10 5 5 0 0 0 0 10Z');
        svg.appendChild(r);
        svg.appendChild(p);
        return svg;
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
        isAuthError: isAuthError,
        loginNotice: loginNotice,
        brandMark: brandMark
    };
})();
