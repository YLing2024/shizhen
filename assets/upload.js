/* Upload page: pick/drop/paste queue, browser video posters, chunked upload
 * with per-chunk retry, server-side resume via /upload/status, and auth expiry
 * recovery. All rows are constructed with SZ.el (no innerHTML). */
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
    var MIME_EXT = {
        'image/jpeg': 'jpg',
        'image/png': 'png',
        'image/gif': 'gif',
        'image/webp': 'webp',
        'video/mp4': 'mp4',
        'video/webm': 'webm',
        'video/quicktime': 'mov'
    };
    // Mirrors the server defaults (SZ_MAX_UPLOAD / SZ_CHUNK); the server
    // remains the source of truth and answers 413 if limits differ.
    var MAX_UPLOAD = 300 * 1024 * 1024;
    // 1 initial attempt + 3 backoff retries (~3.5s total) for transient
    // network/5xx failures; 4xx (except 429/408) fails immediately.
    var CHUNK_TRIES = 4;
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
        return '';
    }

    function normalizeFile(file, index) {
        var ext = extOf(file.name);
        if (ext) return file;
        var mapped = MIME_EXT[file.type];
        if (!mapped) return file;
        var name = 'pasted-' + Date.now() + '-' + index + '.' + mapped;
        try {
            return new File([file], name, { type: file.type, lastModified: file.lastModified || Date.now() });
        } catch (e) {
            return file;
        }
    }

    function updateSummary() {
        if (!rows.length) {
            queueHead.hidden = true;
            return;
        }
        queueHead.hidden = false;
        var done = 0, failed = 0, active = 0;
        rows.forEach(function (r) {
            if (r.state === 'done') done++;
            else if (r.state === 'error') failed++;
            else active++;
        });
        var text = rows.length + ' 个文件 · ' + done + ' 完成';
        if (active) text += ' · ' + active + ' 进行中';
        if (failed) text += ' · ' + failed + ' 失败';
        queueSum.textContent = text;
    }

    function setProgress(rec, ratio) {
        var pct = Math.round(Math.max(0, Math.min(1, ratio)) * 100);
        rec.bar.style.width = pct + '%';
        rec.barWrap.setAttribute('aria-valuenow', String(pct));
        return pct;
    }

    function setThumb(rec, item) {
        rec.thumb.textContent = '';
        rec.thumb.className = 'qthumb';
        if (item && item.thumb) {
            rec.thumb.appendChild(el('img', { src: item.thumb, alt: '' }));
        } else {
            rec.thumb.classList.add('qthumb-empty');
            rec.thumb.textContent = item && item.kind === 'video' ? 'VIDEO' : (item ? item.ext.toUpperCase() : '');
        }
    }

    function makeRow(file) {
        var kind = kindFor(file);
        var thumb = el('div', { class: 'qthumb', 'aria-hidden': 'true' });
        var name = el('div', { class: 'qname', text: file.name });
        var meta = el('div', {
            class: 'qmeta',
            text: SZ.fmtBytes(file.size) + ' · ' + (kind === 'video' ? '视频' : kind === 'image' ? '图片' : '不支持')
        });
        var bar = el('span');
        var barWrap = el('div', {
            class: 'qbar',
            role: 'progressbar',
            'aria-valuemin': '0',
            'aria-valuemax': '100',
            'aria-valuenow': '0'
        }, [bar]);
        var linkBox = el('div', { class: 'qlink-box' });
        var actions = el('div', { class: 'q-actions' });
        var main = el('div', { class: 'qmain' }, [name, meta, barWrap, linkBox]);
        var row = el('div', { class: 'qitem' }, [thumb, main, actions]);
        return {
            row: row, file: file, kind: kind, state: 'pending',
            thumb: thumb, name: name, meta: meta, barWrap: barWrap, bar: bar,
            linkBox: linkBox, actions: actions, session: null, metaData: null
        };
    }

    function installRow(file) {
        var rec = makeRow(file);
        queueEl.appendChild(rec.row);
        rec.retry = function () {
            if (rec.state === 'working') return;
            rec.state = 'pending';
            rec.linkBox.textContent = '';
            rec.actions.textContent = '';
            rec.bar.style.width = '0';
            rec.barWrap.setAttribute('aria-valuenow', '0');
            rec.barWrap.hidden = false;
            rec.meta.textContent = SZ.fmtBytes(rec.file.size) + ' · ' + (rec.kind === 'video' ? '视频' : '图片');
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
        rec.meta.textContent = SZ.fmtBytes(rec.file.size) + ' · 失败';
        rec.linkBox.textContent = '';
        rec.linkBox.appendChild(el('div', { class: 'qerror', text: SZ.loginNotice(err) }));
        rec.actions.appendChild(el('button', {
            type: 'button', class: 'btn btn-ghost btn-sm', text: '重试',
            onclick: function () { rec.retry(); }
        }));
        if (SZ.isAuthError(err)) {
            var next = (window.location.pathname || '/') + (window.location.search || '');
            rec.actions.appendChild(el('a', {
                class: 'btn btn-ghost btn-sm',
                href: '/login?next=' + encodeURIComponent(next),
                text: '重新登录'
            }));
        }
        updateSummary();
    }

    function doneRow(rec, item) {
        rec.state = 'done';
        rec.session = null;
        rec.barWrap.hidden = true;
        rec.meta.textContent = '完成 · ' + SZ.fmtBytes(item.size) +
            (item.kind === 'video' && item.duration > 0 ? ' · ' + SZ.fmtDuration(item.duration) : '');
        setThumb(rec, item);
        rec.actions.textContent = '';
        var url = window.location.origin + item.url;
        rec.linkBox.textContent = '';
        rec.linkBox.appendChild(el('a', {
            class: 'qlink', href: item.url, target: '_blank', rel: 'noopener', text: url
        }));
        rec.actions.appendChild(el('button', {
            type: 'button', class: 'btn btn-sm', text: '复制链接',
            onclick: function () {
                SZ.copyText(url).then(function () {
                    SZ.toast('链接已复制');
                }).catch(function () {
                    SZ.toast('复制失败，请手动选择', 'error');
                });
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
            // 9s ceiling: some browsers stall metadata on MOV/WebM without
            // erroring; upload must still proceed with zero metadata.
            var timer = setTimeout(function () { finish({}); }, 9000);
            function finish(val) {
                if (done) return;
                done = true;
                clearTimeout(timer);
                v.removeAttribute('src');
                v.load();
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
                var d = (typeof v.duration === 'number' && isFinite(v.duration) && v.duration > 0) ? v.duration : 0;
                if (!w || !h) {
                    finish({ width: w, height: h, duration: d });
                    return;
                }
                var draw = function () {
                    try {
                        // Match SZ_THUMB_MAX so the poster stays small.
                        var dstW = Math.min(w, 960);
                        var c = document.createElement('canvas');
                        c.width = dstW;
                        c.height = Math.max(1, Math.round(h * (dstW / w)));
                        c.getContext('2d').drawImage(v, 0, 0, c.width, c.height);
                        finish({ width: w, height: h, duration: d, poster: c.toDataURL('image/jpeg', 0.8) });
                    } catch (e) {
                        finish({ width: w, height: h, duration: d });
                    }
                };
                v.onseeked = draw;
                try {
                    v.currentTime = Math.min(Math.max(0.1, d * 0.08), 1.5);
                } catch (e) {
                    draw();
                }
                // Some browsers need a fallback frame if seeked never fires.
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
            return res.json().catch(function () {
                throw new Error('服务返回异常');
            }).then(function (data) {
                if (res.status === 401) {
                    throw new SZ.AuthError();
                }
                if (res.ok && data && data.ok === true) return data;
                var err = new Error((data && data.error) || ('分片上传失败（' + res.status + '）'));
                err.status = res.status;
                if (res.status === 409 && data && typeof data.expected_index === 'number') {
                    err.expectedIndex = data.expected_index;
                }
                throw err;
            });
        }, function () {
            throw new Error('网络连接失败，请重试');
        });
    }

    function sendChunkWithRetry(uploadId, index, blob, rec) {
        var attempt = 0;
        function once() {
            attempt++;
            return sendChunk(uploadId, index, blob).catch(function (err) {
                if (SZ.isAuthError(err) || (err && typeof err.expectedIndex === 'number')) throw err;
                var status = err && err.status;
                var transient = !status || status >= 500 || status === 429 || status === 408;
                if (!transient || attempt >= CHUNK_TRIES) throw err;
                var delay = 500 * Math.pow(2, attempt - 1);
                rec.meta.textContent = '上传中断，正在重试（' + attempt + '/' + (CHUNK_TRIES - 1) + '）…';
                return new Promise(function (resolve) { setTimeout(resolve, delay); }).then(once);
            });
        }
        return once();
    }

    function resumeSession(rec) {
        if (!rec.session) return Promise.resolve(null);
        var sid = rec.session.upload_id;
        return SZ.api('/api/admin/upload/status?upload_id=' + encodeURIComponent(sid)).then(function (st) {
            if (st.size !== rec.file.size) {
                rec.session = null;
                return null;
            }
            rec.session.chunkSize = st.chunk_size;
            rec.session.offset = Math.max(0, Math.min(rec.file.size, st.received || 0));
            return rec.session;
        }).catch(function (err) {
            if (SZ.isAuthError(err)) throw err;
            if (err && err.status === 404) {
                rec.session = null;
                return null;
            }
            throw err;
        });
    }

    function ensureSession(rec) {
        return resumeSession(rec).then(function (existing) {
            if (existing) return existing;
            return SZ.api('/api/admin/upload/init', {
                method: 'POST',
                body: { name: rec.file.name, size: rec.file.size, type: rec.file.type || '' }
            }).then(function (init) {
                rec.session = { upload_id: init.upload_id, chunkSize: init.chunk_size, offset: 0 };
                return rec.session;
            });
        });
    }

    function sendAllChunks(rec, session) {
        var file = rec.file;
        function next() {
            if (session.offset >= file.size) return Promise.resolve();
            var index = Math.floor(session.offset / session.chunkSize);
            var start = index * session.chunkSize;
            if (session.offset !== start) session.offset = start;
            var blob = file.slice(start, Math.min(start + session.chunkSize, file.size));
            return sendChunkWithRetry(session.upload_id, index, blob, rec).then(function (res) {
                var received = res && typeof res.received === 'number' ? res.received : start + blob.size;
                session.offset = Math.max(start, Math.min(file.size, received));
                var pct = setProgress(rec, session.offset / file.size);
                rec.meta.textContent = '上传中 · ' + pct + '%';
                return next();
            }).catch(function (err) {
                if (err && typeof err.expectedIndex === 'number') {
                    session.offset = Math.max(0, Math.min(file.size, err.expectedIndex * session.chunkSize));
                    return next();
                }
                throw err;
            });
        }
        return next();
    }

    function uploadOne(rec) {
        var file = rec.file;
        rec.state = 'working';
        rec.meta.textContent = '准备中…';
        updateSummary();

        var pre = rec.metaData
            ? Promise.resolve(rec.metaData)
            : (rec.kind === 'video' ? inspectVideo(file) : Promise.resolve({}));
        if (!rec.metaData) {
            pre = pre.then(function (meta) { rec.metaData = meta || {}; return rec.metaData; });
        }

        return pre.then(function (meta) {
            return ensureSession(rec).then(function (session) {
                rec.meta.textContent = '上传中 · ' + Math.round((session.offset / file.size) * 100) + '%';
                setProgress(rec, session.offset / file.size);
                return sendAllChunks(rec, session).then(function () {
                    rec.meta.textContent = '正在保存…';
                    setProgress(rec, 1);
                    return SZ.api('/api/admin/upload/finish', {
                        method: 'POST',
                        body: {
                            upload_id: session.upload_id,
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
            var st = err && err.status;
            if (st === 400 || st === 413 || st === 415) {
                rec.session = null;
            }
            failRow(rec, err);
        });
    }

    function processQueue() {
        if (busy) return;
        var next = null;
        for (var i = 0; i < rows.length; i++) {
            if (rows[i].state === 'pending') {
                next = rows[i];
                break;
            }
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
        Array.prototype.forEach.call(files, function (file, i) {
            var normalized = normalizeFile(file, i);
            var rec = installRow(normalized);
            if (!rec.kind) {
                failRow(rec, new Error('只支持 JPG / PNG / GIF / WEBP / MP4 / WEBM / MOV'));
                return;
            }
            if (normalized.size > MAX_UPLOAD) {
                failRow(rec, new Error('文件超过 300 MB 上限'));
                return;
            }
            if (normalized.size === 0) {
                failRow(rec, new Error('空文件'));
                return;
            }
            accepted++;
        });
        if (accepted > 0) processQueue();
    }

    /* --- dropzone interactions --- */

    drop.addEventListener('click', function (e) {
        if (e.target === input) return;
        input.click();
    });
    input.addEventListener('click', function (e) { e.stopPropagation(); });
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
            enqueue(files);
        }
    });
})();
