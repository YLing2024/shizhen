<?php if (!defined('SHIZHEN')) { http_response_code(404); exit; } ?>
<section class="intro">
    <h1 class="display">图库</h1>
    <p class="lede" id="gallery-lede">所有图片与视频，点击即可放大查看。</p>
</section>

<section id="gallery" class="masonry" aria-label="图库"></section>

<div id="gallery-empty" class="empty" hidden>
    <p class="empty-title">还没有内容</p>
    <p class="empty-text">上传第一张图片或第一段视频，它会出现在这里。</p>
    <a class="btn" href="/upload">去上传</a>
</div>

<div class="more-wrap">
    <button id="load-more" class="btn btn-ghost" type="button" hidden>继续加载</button>
</div>
