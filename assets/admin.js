/* Admin page: storage stats, paginated item list and guarded deletion.
 * Handles gateway/session expiry (AuthError) with an inline re-login prompt.
 * All item fields are rendered with textContent (never innerHTML). */
(function () {
    'use strict';
    var SZ = window.SZ;
    var el = SZ.el;
    var statCount = document.getElementById('stat-count');
    var statKinds = document.getElementById('stat-kinds');
    var statUsed = document.getElementById('stat-used');
    var statRemaining = document.getElementById('stat-remaining');
    var statQuota = document.getElementById('stat-quota');
    var notice = document.getElementById('admin-notice');
    var tableWrap = document.getElementById('admin-table');
    var listEl = document.getElementById('admin-list');
    var emptyEl = document.getElementById('admin-empty');
    var moreBtn = document.getElementById('admin-more');
    var modal = document.getElementById('confirm');
    var confirmTitle = document.getElementById('confirm-title');
    var confirmText = document.getElementById('confirm-text');
    var confirmCancel = document.getElementById('confirm-cancel');
    var confirmOk = document.getElementById('confirm-ok');

    var items = [];
    var offset = 0;
    var total = 0;
    var loading = false;
    var listLoaded = false;
    var pending = null;
    var lastFocus = null;
    var deleting = false;

    function showError(err) {
        if (SZ.isAuthError(err)) {
            notice.hidden = false;
        }
        SZ.toast(SZ.loginNotice(err), 'error');
    }

    function setStats(stats) {
        if (!stats) return;
        statCount.textContent = String(stats.count);
        statKinds.textContent = '图片 ' + stats.images + ' · 视频 ' + stats.videos;
        statUsed.textContent = SZ.fmtBytes(stats.used);
        statRemaining.textContent = '剩余 ' + SZ.fmtBytes(stats.remaining);
        statQuota.textContent = SZ.fmtBytes(stats.quota);
    }

    function loadStats() {
        return SZ.api('/api/admin/stats').then(function (data) {
            notice.hidden = true;
            setStats(data.stats);
        }).catch(showError);
    }

    function updateChrome() {
        var loaded = listEl.children.length;
        emptyEl.hidden = !(listLoaded && total === 0);
        tableWrap.hidden = listLoaded && total === 0 && loaded === 0;
        moreBtn.hidden = !listLoaded || loaded >= total;
    }

    function kindLabel(item) {
        var kind = item.kind === 'video' ? '视频' : '图片';
        var ext = (item.ext || '').toUpperCase();
        return ext ? kind + ' · ' + ext : kind;
    }

    function buildThumb(item) {
        if (item.thumb) {
            return el('a', {
                class: 'arow-thumb-link',
                href: item.url,
                target: '_blank',
                rel: 'noopener',
                'aria-label': '打开 ' + item.name
            }, [
                el('img', {
                    class: 'arow-thumb',
                    src: item.thumb,
                    alt: '',
                    loading: 'lazy',
                    decoding: 'async'
                })
            ]);
        }
        var placeholder = el('span', {
            class: 'arow-thumb arow-thumb-empty',
            'aria-hidden': 'true',
            text: item.kind === 'video' ? '视频' : (item.ext || '').toUpperCase()
        });
        return placeholder;
    }

    function buildRow(item) {
        var copyBtn = el('button', {
            type: 'button',
            class: 'btn btn-ghost btn-sm',
            text: '复制',
            'aria-label': '复制 ' + item.name + ' 的链接',
            title: '复制链接'
        });
        copyBtn.addEventListener('click', function () {
            var url = window.location.origin + item.url;
            SZ.copyText(url).then(function () {
                SZ.toast('链接已复制');
            }).catch(function () {
                SZ.toast('复制失败，请手动选择链接', 'error');
            });
        });

        var openLink = el('a', {
            class: 'btn btn-ghost btn-sm',
            href: item.url,
            target: '_blank',
            rel: 'noopener',
            text: '原图',
            'aria-label': '打开 ' + item.name + ' 原图',
            title: '打开原图'
        });

        var delBtn = el('button', {
            type: 'button',
            class: 'btn btn-ghost btn-sm btn-del',
            text: '删除',
            'aria-label': '删除 ' + item.name,
            title: '删除'
        });
        var row = el('div', {
            class: 'admin-cols arow',
            role: 'listitem',
            dataset: { id: item.id }
        }, [
            buildThumb(item),
            el('div', { class: 'arow-name' }, [
                el('div', { class: 'arow-title', text: item.name, title: item.name }),
                el('div', { class: 'arow-id', text: item.id })
            ]),
            el('span', { class: 'arow-kind', text: kindLabel(item) }),
            el('span', { class: 'arow-size', text: SZ.fmtBytes(item.size) }),
            el('time', { class: 'arow-time', text: SZ.fmtDate(item.created_at, true) }),
            el('div', { class: 'arow-actions' }, [copyBtn, openLink, delBtn])
        ]);
        delBtn.addEventListener('click', function () { openConfirm(item, row); });
        return row;
    }

    function loadList(reset) {
        if (loading) return;
        loading = true;
        moreBtn.disabled = true;
        var start = reset ? 0 : offset;
        SZ.api('/api/public/list?limit=48&offset=' + start).then(function (data) {
            if (reset) {
                listEl.textContent = '';
                items = [];
                offset = 0;
            }
            data.items.forEach(function (item) {
                items.push(item);
                listEl.appendChild(buildRow(item));
            });
            offset = listEl.children.length;
            total = data.total;
            listLoaded = true;
            updateChrome();
        }).catch(showError).finally(function () {
            loading = false;
            moreBtn.disabled = false;
            updateChrome();
        });
    }

    /* --- delete confirmation --- */

    function focusables() {
        return Array.prototype.slice.call(
            modal.querySelectorAll('button:not([disabled]), a[href]')
        );
    }

    function openConfirm(item, row) {
        if (deleting) return;
        lastFocus = document.activeElement;
        pending = { item: item, row: row };
        confirmTitle.textContent = '删除这件作品？';
        confirmText.textContent = '「' + item.name + '」及其所有链接会被移除，不能恢复。';
        modal.hidden = false;
        document.body.style.overflow = 'hidden';
        confirmCancel.focus();
    }

    function closeConfirm(restoreFocus) {
        if (modal.hidden) return;
        modal.hidden = true;
        document.body.style.overflow = '';
        pending = null;
        if (restoreFocus !== false && lastFocus && document.contains(lastFocus)) {
            lastFocus.focus();
        }
        lastFocus = null;
    }

    function submitDelete() {
        if (!pending || deleting) return;
        deleting = true;
        confirmCancel.disabled = true;
        confirmOk.disabled = true;
        confirmOk.textContent = '删除中…';
        var target = pending;
        SZ.api('/api/admin/delete', {
            method: 'POST',
            body: { id: target.item.id }
        }).then(function (data) {
            var nextRow = target.row.nextElementSibling || target.row.previousElementSibling;
            target.row.remove();
            items = items.filter(function (it) { return it.id !== target.item.id; });
            offset = listEl.children.length;
            total = data.stats && typeof data.stats.count === 'number'
                ? data.stats.count
                : Math.max(0, total - 1);
            if (data.stats) setStats(data.stats);
            updateChrome();
            closeConfirm(false);
            SZ.toast('已删除');
            if (nextRow) {
                var btn = nextRow.querySelector('.btn-del');
                if (btn) btn.focus();
            }
            loadStats();
        }).catch(function (err) {
            closeConfirm(false);
            showError(err);
        }).finally(function () {
            deleting = false;
            confirmCancel.disabled = false;
            confirmOk.disabled = false;
            confirmOk.textContent = '删除';
        });
    }

    confirmCancel.addEventListener('click', function () { closeConfirm(true); });
    confirmOk.addEventListener('click', submitDelete);
    modal.addEventListener('click', function (e) {
        if (e.target === modal && !deleting) closeConfirm(true);
    });
    document.addEventListener('keydown', function (e) {
        if (modal.hidden) return;
        if (e.key === 'Escape') {
            if (!deleting) {
                e.preventDefault();
                closeConfirm(true);
            }
            return;
        }
        if (e.key === 'Tab') {
            var f = focusables();
            if (!f.length) return;
            var first = f[0];
            var last = f[f.length - 1];
            if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        }
    });

    moreBtn.addEventListener('click', function () { loadList(false); });
    loadStats();
    loadList(true);
})();
