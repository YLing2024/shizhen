/* Upload page: drop / paste / pick, client-side video posters, chunked upload. */
(function () {
    'use strict';
    var SZ = window.SZ;
    var el = SZ.el;
    var drop = document.getElementById('drop');
    var input = document.getElementById('file-input');
    var queueEl = document.getElementById('queue');
    var queueHead = document.getElementById('queue-head');
    var queueSum = document.getElementById('queue-sum');

    var IMAGE_EXT = { jpg: 1, jpeg: 1, png: 1, gif: 1, webp: 1 };
    var VIDEO_EXT = { mp4: 1, webm: 1, mov: 1 };
    var MAX_UPLOAD = 300 * 1024 * 1024;
    var rows = [];
    var busy = false;

    function extOf(name) {
        var i = name.lastIndexOf('.');
        return i >= 0 ? name.slice(i + 1).toLowerCase() : '';
    }

    function kindFor(file) {
        var ext = extOf(file.name);
        if (IMAGE_EXT[ext]) return 'image';
        if (VIDEO_EXT[ext]) return 'video';
        if (/^image\/(jpeg|png|gif|webp)$/.test(file.type)) return 'image';
        if (/^video\/(mp4|webm|quicktime)$/.test(file.type)) return 'video';
        return '';
    }

    function updateSummary() {
        if (!rows.length) {
            queueHead.hidden = true;
            return;
        }
        queueHead.hidden = false;
        var done = 0, failed = 0;
        rows.forEach(function (r) { if (r.state === 'done') done++; if (r.state === 'error') failed++; });
        queueSum.textContent = rows.length + ' 个文件 · ' + done + ' 完成' + (failed ? ' · ' + failed + ' 失败' : '');
    }

    function setProgress(row, ratio) {
        var pct = Math.max(0, Math.min(100, Math.round(ratio * 100)));
        row.bar.style.width = pct + '%';
        return pct;
    }

    function setThumb(row, item) {
        row.thumb.textContent = '';
        row.thumb.className = 'qthumb';
        if (item && item.thumb) {
            row.thumb.appendChild(el('img', { class: 'qthumb', src: item.thumb, alt: '' }));
            row.thumb.style.padding = '0';
            row.thumb.style.border = '0';
            row.thumb.style.overflow = 'hidden';
            row.thumb.style.width = '56px';
            row.thumb.style.height = '56px';
        } else {
            row.thumb.textContent = 'VIDEO';
            row.thumb.classList.add('qthumb-empty');
        }
    }

    function makeRow(file) {
        var kind = kindFor(file);
        var row = el('div', { class: 'qitem' });
        var thumb = el('div', { class: 'qthumb' });
        var name = el('div', { class: 'qname', text: file.name });
        var meta = el('div', { class: 'qmeta', text: SZ.fmtBytes(file.size) + ' · ' + (kind === 'video' ? '视频' : kind === 'image' ? '图片' : '不支持') });
        var barWrap = el('div', { class: 'qbar' }, [el('span')]);
        var bar = barWrap.firstChild;
        var linkBox = el('div');
        var actions = el('div', { class: 'q-actions' });
        var main = el('div', { class: 'qmain' }, [name, meta, barWrap, linkBox]);
        row.appendChild(thumb);
        row.appendChild(main);
        row.appendChild(actions);
        row._refs = { row: row, thumb: thumb, name: name, meta: meta, barWrap: barWrap, bar: bar, linkBox: linkBox, actions: actions };
        return row;
    }

    function installRow(file, index) {
        var row = makeRow(file);
        queueEl.appendChild(row);
        var rec = Object.assign({ file: file, kind: kindFor(file), state: 'pending', row: row }, row._refs);
        rec.retry = function () {
            rec.state = 'pending';
            rec.linkBox.textContent = '';
            rec.actions.textContent = '';
            rec.bar.style.width = '0';
            rec.barWrap.hidden = false;
            rec.meta.textContent = SZ.fmtBytes(file.size) + ' · ' + (rec.kind === 'video' ? '视频' : '图片');
            updateSummary();
            processQueue();
        };
        rows.push(rec);
        updateSummary();
        return rec;
    }

    function failRow(rec, err) {
        rec.state = 'error';
        rec.barWrap.hidden = true;
        rec.actions.textContent = '';
        var msg = (err && err.message) || '上传失败';
        rec.meta.textContent = SZ.fmtBytes(rec.file.size) + ' · 失败';
        rec.linkBox.textContent = '';
        rec.linkBox.appendChild(el('div', { class: 'qerror', text: msg }));
        rec.actions.appendChild(el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: '重试', onclick: function () { rec.retry(); } }));
        if (err && err.name === 'AuthError') {
            rec.actions.appendChild(el('a', { class: 'btn btn-ghost btn-sm', href: '/_auth/login', text: '重新登录' }));
        }
        updateSummary();
    }

    function doneRow(rec, item) {
        rec.state = 'done';
        rec.barWrap.hidden = true;
        rec.meta.textContent = '完成 · ' + SZ.fmtBytes(item.size) +
            (item.kind === 'video' && item.duration > 0 ? ' · ' + SZ.fmtDuration(item.duration) : '');
        setThumb(rec, item);
        rec.actions.textContent = '';
        var url = window.location.origin + item.url;
        var link = el('a', { class: 'qlink', href: item.url, target: '_blank', rel: 'noopener', text: url });
        rec.linkBox.textContent = '';
        rec.linkBox.appendChild(link);
        rec.actions.appendChild(el('button', {
            type: 'button', class: 'btn btn-sm', text: '复制链接',
            onclick: function () {
                SZ.copyText(url).then(function () { SZ.toast('链接已复制'); }).catch(function () { SZ.toast('复制失败，请手动选择'); });
            }
        }));
        rec.actions.appendChild(el('a', { class: 'btn btn-ghost btn-sm', href: '/admin', text: '管理' }));
        updateSummary();
    }

    function inspectVideo(file) {
        return new Promise(function (resolve) {
            var url = URL.createObjectURL(file);
            var v = document.createElement('video');
            var done = false;
            var timer = setTimeout(function () { finish({}); }, 9000);
            function finish(val) {
                if (done) return;
                done = true;
                clearTimeout(timer);
                try { v.removeAttribute('src'); v.load(); } catch (e) {}
                URL.revokeObjectURL(url);
                resolve(val || {});
            }
            v.preload = 'metadata';
            v.muted = true;
            v.playsInline = true;
            v.onerror = function () { finish({}); };
            v.onloadedmetadata = function () {
                var w = v.videoWidth || 0;
                var h = v.videoHeight || 0;
                var d = isFinite(v.duration) ? v.duration : 0;
                if (!w || !h) { finish({ width: w, height: h, duration: d }); return; }
                var draw = function () {
                    try {
                        var dstW = Math.min(w, 960);
                        var c = document.createElement('canvas');
                        c.width = dstW;
                        c.height = Math.max(1, Math.round(h * (dstW / w)));
                        c.getContext('2d').drawImage(v, 0, 0, c.width, c.height);
                        finish({ width: w, height: h, duration: d, poster: c.toDataURL('image/jpeg', 0.82) });
                    } catch (e) {
                        finish({ width: w, height: h, duration: d });
                    }
                };
                v.onseeked = draw;
                try { v.currentTime = Math.min(Math.max(0.1, d * 0.08), 1.5); } catch (e) { draw(); }
                setTimeout(function () { if (!done) draw(); }, 1400);
            };
            v.src = url;
        });
    }

    function sendChunk(uploadId, index, blob) {
        var fd = new FormData();
        fd.append('chunk', blob, 'chunk');
        return fetch('/api/admin/upload/chunk?upload_id=' + encodeURIComponent(uploadId) + '&index=' + index, {
            method: 'POST',
            credentials: 'same-origin',
            body: fd,
            headers: { 'Accept': 'application/json' }
        }).then(function (res) {
            var ct = res.headers.get('content-type') || '';
            if (res.redirected || ct.indexOf('application/json') === -1) {
                throw new SZ.AuthError();
            }
            return res.json().then(function (data) {
                if (res.ok && data.ok === true) return data;
                var err = new Error(data.error || ('分片上传失败（' + res.status + '）'));
                if (res.status === 409 && typeof data.expected_index === 'number') {
                    err.expectedIndex = data.expected_index;
                }
                throw err;
            });
        });
    }

    function uploadOne(rec) {
        var file = rec.file;
        var kind = kindFor(file);
        rec.state = 'working';
        rec.meta.textContent = '准备中…';
        updateSummary();

        var pre = kind === 'video' ? inspectVideo(file) : Promise.resolve({});
        return pre.then(function (meta) {
            return SZ.api('/api/admin/upload/init', {
                method: 'POST',
                body: { name: file.name, size: file.size, type: file.type || '' }
            }).then(function (init) {
                rec.meta.textContent = '上传中 · 0%';
                var chunkSize = init.chunk_size;
                var offset = 0;
                function next() {
                    if (offset >= file.size) return Promise.resolve();
                    var index = Math.floor(offset / chunkSize);
                    var blob = file.slice(offset, Math.min(offset + chunkSize, file.size));
                    return sendChunk(init.upload_id, index, blob).then(function () {
                        offset += blob.size;
                        var pct = setProgress(rec, offset / file.size);
                        rec.meta.textContent = '上传中 · ' + pct + '%';
                        return next();
                    }).catch(function (err) {
                        if (err && typeof err.expectedIndex === 'number') {
                            offset = err.expectedIndex * chunkSize;
                            return next();
                        }
                        throw err;
                    });
                }
                return next().then(function () {
                    rec.meta.textContent = '正在保存…';
                    setProgress(rec, 1);
                    return SZ.api('/api/admin/upload/finish', {
                        method: 'POST',
                        body: {
                            upload_id: init.upload_id,
                            title: '',
                            width: meta.width || 0,
                            height: meta.height || 0,
                            duration: meta.duration || 0,
                            poster: meta.poster || ''
                        }
                    });
                });
            });
        }).then(function (res) {
            doneRow(rec, res.item);
        }).catch(function (err) {
            failRow(rec, err);
        });
    }

    function processQueue() {
        if (busy) return;
        var next = null;
        for (var i = 0; i < rows.length; i++) {
            if (rows[i].state === 'pending') { next = rows[i]; break; }
        }
        if (!next) return;
        busy = true;
        uploadOne(next).then(function () {
            busy = false;
            updateSummary();
            processQueue();
        });
    }

    function enqueue(files) {
        var accepted = 0;
        Array.prototype.forEach.call(files, function (file) {
            var rec = installRow(file, rows.length);
            if (!rec.kind) {
                failRow(rec, new Error('只支持 JPG / PNG / GIF / WEBP / MP4 / WEBM / MOV'));
                return;
            }
            if (file.size > MAX_UPLOAD) {
                failRow(rec, new Error('文件超过 300 MB 上限'));
                return;
            }
            if (file.size === 0) {
                failRow(rec, new Error('空文件'));
                return;
            }
            accepted++;
        });
        if (accepted > 0) processQueue();
    }

    /* --- dropzone interactions --- */

    drop.addEventListener('click', function () { input.click(); });
    drop.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            input.click();
        }
    });
    input.addEventListener('change', function () {
        if (input.files && input.files.length) enqueue(input.files);
        input.value = '';
    });

    var dragDepth = 0;
    ['dragenter', 'dragover'].forEach(function (evt) {
        drop.addEventListener(evt, function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (evt === 'dragenter') dragDepth++;
            drop.classList.add('is-drag');
        });
    });
    drop.addEventListener('dragleave', function (e) {
        e.preventDefault();
        dragDepth = Math.max(0, dragDepth - 1);
        if (dragDepth === 0) drop.classList.remove('is-drag');
    });
    drop.addEventListener('drop', function (e) {
        e.preventDefault();
        e.stopPropagation();
        dragDepth = 0;
        drop.classList.remove('is-drag');
        if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
            enqueue(e.dataTransfer.files);
        }
    });
    ['dragover', 'drop'].forEach(function (evt) {
        window.addEventListener(evt, function (e) { e.preventDefault(); });
    });

    document.addEventListener('paste', function (e) {
        var items = e.clipboardData && e.clipboardData.items;
        if (!items || !items.length) return;
        var files = [];
        for (var i = 0; i < items.length; i++) {
            if (items[i].kind === 'file') {
                var f = items[i].getAsFile();
                if (f) files.push(f);
            }
        }
        if (files.length) {
            e.preventDefault();
            if (files.length === 1 && files[0].type && files[0].type.indexOf('image/') === 0 && !/\./.test(files[0].name)) {
                files[0] = new File([files[0]], 'pasted-' + Date.now() + '.png', { type: files[0].type });
            }
            enqueue(files);
        }
    });
})();
