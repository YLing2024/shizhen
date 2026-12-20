<?php if (!defined('SHIZHEN')) { http_response_code(404); exit; } ?>
<section class="intro intro-admin">
    <h1 class="display">管理</h1>
    <p class="lede">全部作品、占用空间与删除。</p>
</section>

<section class="stats" id="stats" aria-label="存储概览">
    <div class="stat">
        <span class="stat-k">作品</span>
        <span class="stat-v" id="stat-count">—</span>
        <span class="stat-sub" id="stat-kinds">&nbsp;</span>
    </div>
    <div class="stat">
        <span class="stat-k">已用</span>
        <span class="stat-v" id="stat-used">—</span>
        <span class="stat-sub" id="stat-remaining">&nbsp;</span>
    </div>
    <div class="stat">
        <span class="stat-k">容量</span>
        <span class="stat-v" id="stat-quota">—</span>
        <span class="stat-sub">含缩略图与封面</span>
    </div>
</section>

<div id="admin-notice" class="notice" role="alert" hidden>
    <span>登录已过期，请重新登录后再管理。</span>
    <a class="btn btn-sm" href="/login?next=%2Fadmin">重新登录</a>
</div>

<div class="admin-table" id="admin-table">
    <div class="admin-cols admin-headrow" aria-hidden="true">
        <span></span>
        <span>名称</span>
        <span>类型</span>
        <span>大小</span>
        <span>时间</span>
        <span class="align-right">操作</span>
    </div>
    <div id="admin-list" role="list" aria-label="作品列表"></div>
</div>

<div id="admin-empty" class="empty" hidden>
    <p class="empty-title">还没有内容</p>
    <p class="empty-text">上传之后，作品会列在这里。</p>
    <a class="btn" href="/upload">去上传</a>
</div>

<div class="more-wrap">
    <button id="admin-more" class="btn btn-ghost" type="button" hidden>继续加载</button>
</div>

<div id="confirm" class="modal" hidden role="dialog" aria-modal="true" aria-labelledby="confirm-title" aria-describedby="confirm-text">
    <div class="modal-card">
        <p class="eyebrow">删除</p>
        <h2 id="confirm-title" class="modal-title">删除这张作品？</h2>
        <p class="modal-text" id="confirm-text">文件和链接会一起消失，不能恢复。</p>
        <div class="modal-actions">
            <button id="confirm-cancel" class="btn btn-ghost" type="button">取消</button>
            <button id="confirm-ok" class="btn btn-danger" type="button">删除</button>
        </div>
    </div>
</div>
