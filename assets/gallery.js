/* Public gallery: masonry tiles + minimal lightbox viewer. */
(function () {
    'use strict';
    var el = window.SZ.el;
    var grid = document.getElementById('gallery');
    var emptyBox = document.getElementById('gallery-empty');
    var moreBtn = document.getElementById('load-more');
    var lede = document.getElementById('gallery-lede');
    var items = [];
    var offset = 0;
    var total = 0;
    var loading = false;
    var viewer = null;
    var vStage, vName, vInfo, vCopy, vDownload, vPrev, vNext;
    var current = -1;
    var lastFocus = null;

    function tile(item, index) {
        var btn = el('button', { type: 'button', class: 'tile', 'aria-label': (item.kind === 'video' ? '播放 ' : '查看 ') + item.name });
        if (item.thumb) {
            var img = el('img', { src: item.thumb, alt: '', loading: 'lazy', decoding: 'async' });
            btn.appendChild(img);
        } else {
            btn.appendChild(el('div', { class: 'tile-noposter' }));
        }
        if (item.kind === 'video') {
            btn.appendChild(el('span', { class: 'tile-play', 'aria-hidden': 'true' }));
            if (item.duration > 0) {
                btn.appendChild(el('span', { class: 'tile-dur', text: window.SZ.fmtDuration(item.duration) }));
            }
        }
        btn.appendChild(el('span', { class: 'tile-meta', text: item.name }));
        btn.addEventListener('click', function () { openViewer(index); });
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
        window.SZ.api('/api/public/list?limit=48&offset=' + start).then(function (data) {
            if (reset) {
                grid.textContent = '';
                items = [];
                offset = 0;
            }
            data.items.forEach(function (item) {
                var index = items.length;
                items.push(item);
                grid.appendChild(tile(item, index));
            });
            offset = start + data.items.length;
            total = data.total;
            refreshMore(data);
        }).catch(function (err) {
            window.SZ.toast('加载失败：' + (err.message || '网络错误'));
        }).finally(function () {
            loading = false;
            moreBtn.disabled = false;
        });
    }

    function buildViewer() {
        vName = el('div', { class: 'viewer-name' });
        vCopy = el('button', { type: 'button', class: 'btn btn-ghost', text: '复制链接' });
        vDownload = el('a', { class: 'btn btn-ghost', text: '下载', href: '#', target: '_blank', rel: 'noopener' });
        var closeBtn = el('button', { type: 'button', class: 'btn btn-ghost', text: '关闭' });
        vInfo = el('div', { class: 'viewer-info' });
        vPrev = el('button', { type: 'button', class: 'btn btn-ghost', text: '上一件' });
        vNext = el('button', { type: 'button', class: 'btn btn-ghost', text: '下一件' });
        vStage = el('div', { class: 'viewer-stage' });

        viewer = el('div', { class: 'viewer', role: 'dialog', 'aria-modal': 'true', 'aria-label': '查看作品' }, [
            el('div', { class: 'viewer-bar' }, [
                vName,
                el('div', { class: 'viewer-actions' }, [vCopy, vDownload, closeBtn])
            ]),
            vStage,
            el('div', { class: 'viewer-foot' }, [
                vInfo,
                el('div', { class: 'viewer-nav' }, [vPrev, vNext])
            ])
        ]);
        viewer.hidden = true;
        document.body.appendChild(viewer);

        closeBtn.addEventListener('click', closeViewer);
        vPrev.addEventListener('click', function () { step(-1); });
        vNext.addEventListener('click', function () { step(1); });
        vCopy.addEventListener('click', function () {
            if (current < 0) return;
            var url = window.location.origin + items[current].url;
            window.SZ.copyText(url).then(function () { window.SZ.toast('链接已复制'); }).catch(function () { window.SZ.toast('复制失败'); });
        });
        viewer.addEventListener('click', function (e) {
            if (e.target === viewer || e.target === vStage) closeViewer();
        });
    }

    function describe(item) {
        var bits = [];
        if (item.kind === 'image' && item.width && item.height) bits.push(item.width + ' × ' + item.height);
        if (item.kind === 'video') {
            if (item.width && item.height) bits.push(item.width + ' × ' + item.height);
            if (item.duration > 0) bits.push(window.SZ.fmtDuration(item.duration));
        }
        bits.push(window.SZ.fmtBytes(item.size));
        bits.push(window.SZ.fmtDate(item.created_at));
        return bits.join(' · ');
    }

    function openViewer(index) {
        if (!viewer) buildViewer();
        lastFocus = document.activeElement;
        current = index;
        var item = items[index];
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
    }

    function closeViewer() {
        if (!viewer || viewer.hidden) return;
        var v = vStage.querySelector('video');
        if (v) { try { v.pause(); } catch (e) {} }
        vStage.textContent = '';
        viewer.hidden = true;
        document.body.style.overflow = '';
        current = -1;
        if (lastFocus && lastFocus.focus) lastFocus.focus();
    }

    function step(delta) {
        if (current < 0 || items.length < 2) return;
        var next = (current + delta + items.length) % items.length;
        openViewer(next);
    }

    document.addEventListener('keydown', function (e) {
        if (!viewer || viewer.hidden) return;
        if (e.key === 'Escape') { closeViewer(); }
        else if (e.key === 'ArrowLeft') { step(-1); }
        else if (e.key === 'ArrowRight') { step(1); }
    });

    moreBtn.addEventListener('click', function () { load(false); });
    load(true);
})();
