<?php if (!defined('SHIZHEN')) { http_response_code(404); exit; } ?>
<section class="intro intro-narrow">
    <h1 class="display">上传</h1>
    <p class="lede">图片或视频，单个不超过 300 MB。可以拖拽、粘贴，或点击选择文件。</p>
</section>

<div class="dropzone-wrap intro-narrow">
    <div id="drop" class="dropzone" tabindex="0" role="button" aria-label="选择或拖入文件">
        <div class="drop-mark" aria-hidden="true">+</div>
        <div class="drop-title">拖入文件，或点击选择</div>
        <div class="drop-sub">JPG · PNG · GIF · WEBP · MP4 · WEBM · MOV</div>
        <input id="file-input" type="file"
               accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/webm,video/quicktime"
               multiple hidden>
    </div>
    <p id="upload-rule" class="fineprint">上传会经过主站单点登录；文件存于独立主机，链接可公开访问。</p>
</div>

<section class="queue-wrap intro-narrow" aria-live="polite">
    <div class="queue-head" id="queue-head" hidden>
        <span class="eyebrow">本轮上传</span>
        <span id="queue-sum" class="queue-sum"></span>
    </div>
    <div id="queue" class="queue"></div>
</section>
