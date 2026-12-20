/* Public gallery: paginated masonry tiles and an accessible lightbox viewer. */
(function () {
    'use strict';
    var SZ = window.SZ;
    var el = SZ.el;
    var grid = document.getElementById('gallery');
    var emptyBox = document.getElementById('gallery-empty');
    var moreBtn = document.getElementById('load-more');
    var lede = document.getElementById('gallery-lede');
    var items = [];
    var offset = 0;
    var total = 0;
    var loading = false;
    var viewer = null;
    var vStage, vName, vInfo, vCopy, vDownload, vPrev, vNext, vClose;
    var current = -1;
    var lastFocus = null;

    function tile(item) {
        var btn = el('button', {
            type: 'button',
            class: 'tile',
            'aria-label': (item.kind === 'video' ? '播放 ' : '查看 ') + item.name
        });
        if (item.thumb) {
            btn.appendChild(el('img', { src: item.thumb, alt: '', loading: 'lazy', decoding: 'async' }));
        } else {
            btn.appendChild(el('div', { class: 'tile-noposter', 'aria-hidden': 'true' }));
        }
        if (item.kind === 'video') {
            btn.appendChild(el('span', { class: 'tile-play', 'aria-hidden': 'true' }));
            if (item.duration > 0) {
                btn.appendChild(el('span', {
                    class: 'tile-dur',
                    text: SZ.fmtDuration(item.duration),
                    'aria-hidden': 'true'
                }));
            }
        }
        btn.appendChild(el('span', { class: 'tile-meta', text: item.name }));
        btn.addEventListener('click', function () { openViewer(items.indexOf(item)); });
        return btn;
    }

    function refreshMore(data) {
        moreBtn.hidden = !data.has_more;
        emptyBox.hidden = total !== 0;
        if (total === 0) {
            lede.textContent = '所有图片与视频，点击即可放大查看。';
        } else {
            lede.textContent = '共 ' + total + ' 件作品 · 点击即可放大查看';
        }
    }

    function load(reset) {
        if (loading) return;
        loading = true;
        if (reset) {
            moreBtn.disabled = true;
        }
        var start = reset ? 0 : offset;
        SZ.api('/api/public/list?limit=48&offset=' + start).then(function (data) {
            if (reset) {
                grid.textContent = '';
                items = [];
                offset = 0;
            }
            data.items.forEach(function (item) {
                items.push(item);
                grid.appendChild(tile(item));
            });
            offset = start + data.items.length;
            total = data.total;
            refreshMore(data);
        }).catch(function (err) {
            SZ.toast('加载失败：' + SZ.loginNotice(err), 'error');
        }).finally(function () {
            loading = false;
            moreBtn.disabled = false;
        });
    }

    function buildViewer() {
        vName = el('div', { class: 'viewer-name', id: 'viewer-name' });
        vCopy = el('button', { type: 'button', class: 'btn btn-ghost', text: '复制链接' });
        vDownload = el('a', { class: 'btn btn-ghost', text: '下载', href: '#' });
        vClose = el('button', { type: 'button', class: 'btn btn-ghost', text: '关闭' });
        vInfo = el('div', { class: 'viewer-info' });
        vPrev = el('button', { type: 'button', class: 'btn btn-ghost', text: '上一件', 'aria-label': '上一件作品' });
        vNext = el('button', { type: 'button', class: 'btn btn-ghost', text: '下一件', 'aria-label': '下一件作品' });
        vStage = el('div', { class: 'viewer-stage' });

        viewer = el('div', {
            class: 'viewer',
            role: 'dialog',
            'aria-modal': 'true',
            'aria-labelledby': 'viewer-name'
        }, [
            el('div', { class: 'viewer-bar' }, [
                vName,
                el('div', { class: 'viewer-actions' }, [vCopy, vDownload, vClose])
            ]),
            vStage,
            el('div', { class: 'viewer-foot' }, [
                vInfo,
                el('div', { class: 'viewer-nav' }, [vPrev, vNext])
            ])
        ]);
        viewer.hidden = true;
        document.body.appendChild(viewer);

        vClose.addEventListener('click', closeViewer);
        vPrev.addEventListener('click', function () { step(-1); });
        vNext.addEventListener('click', function () { step(1); });
        vCopy.addEventListener('click', function () {
            if (current < 0) return;
            var url = window.location.origin + items[current].url;
            SZ.copyText(url).then(function () {
                SZ.toast('链接已复制');
            }).catch(function () {
                SZ.toast('复制失败', 'error');
            });
        });
        viewer.addEventListener('click', function (e) {
            if (e.target === viewer || e.target === vStage) closeViewer();
        });
        document.addEventListener('keydown', onViewerKey);
    }

    function viewerFocusables() {
        if (!viewer) return [];
        var nodes = viewer.querySelectorAll('button:not([disabled]), a[href], video[controls]');
        return Array.prototype.slice.call(nodes).filter(function (n) {
            return !n.hidden && n.offsetParent !== null;
        });
    }

    function onViewerKey(e) {
        if (!viewer || viewer.hidden) return;
        if (e.key === 'Escape') {
            e.preventDefault();
            closeViewer();
            return;
        }
        if (e.key === 'Tab') {
            var f = viewerFocusables();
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
            return;
        }
        var targetTag = e.target && e.target.tagName ? e.target.tagName : '';
        if (targetTag === 'VIDEO' || targetTag === 'INPUT' || targetTag === 'TEXTAREA') return;
        if (e.key === 'ArrowLeft') {
            e.preventDefault();
            step(-1);
        } else if (e.key === 'ArrowRight') {
            e.preventDefault();
            step(1);
        }
    }

    function describe(item) {
        var bits = [];
        if (item.kind === 'image' && item.width && item.height) bits.push(item.width + ' × ' + item.height);
        if (item.kind === 'video') {
            if (item.width && item.height) bits.push(item.width + ' × ' + item.height);
            if (item.duration > 0) bits.push(SZ.fmtDuration(item.duration));
        }
        bits.push(SZ.fmtBytes(item.size));
        bits.push(SZ.fmtDate(item.created_at));
        return bits.join(' · ');
    }

    function openViewer(index) {
        if (index < 0 || index >= items.length) return;
        if (!viewer) buildViewer();
        var wasHidden = viewer.hidden;
        if (wasHidden) lastFocus = document.activeElement;
        current = index;
        var item = items[index];
        var oldVideo = vStage.querySelector('video');
        if (oldVideo) {
            try { oldVideo.pause(); } catch (e) { /* detached video */ }
        }
        vStage.textContent = '';
        if (item.kind === 'video') {
            var v = el('video', {
                controls: true,
                autoplay: true,
                playsinline: true,
                preload: 'metadata',
                src: item.url,
                poster: item.thumb || null
            });
            vStage.appendChild(v);
        } else {
            vStage.appendChild(el('img', { src: item.url, alt: item.name }));
        }
        vName.textContent = item.name;
        vInfo.textContent = describe(item);
        vDownload.href = item.url + '?dl=1';
        vPrev.disabled = items.length < 2;
        vNext.disabled = items.length < 2;
        viewer.hidden = false;
        document.body.style.overflow = 'hidden';
        if (wasHidden) vClose.focus();
    }

    function closeViewer() {
        if (!viewer || viewer.hidden) return;
        var v = vStage.querySelector('video');
        if (v) {
            try { v.pause(); } catch (e) { /* video may already be detached */ }
        }
        vStage.textContent = '';
        viewer.hidden = true;
        document.body.style.overflow = '';
        current = -1;
        if (lastFocus && typeof lastFocus.focus === 'function') lastFocus.focus();
        lastFocus = null;
    }

    function step(delta) {
        if (current < 0 || items.length < 2) return;
        var next = (current + delta + items.length) % items.length;
        openViewer(next);
    }

    moreBtn.addEventListener('click', function () { load(false); });
    load(true);
})();
