<?php if (!defined('SHIZHEN')) { http_response_code(404); exit; } ?>
</main>
<footer class="site-foot">
    <div class="foot-inner">
        <span class="foot-brand">拾帧 · SHIZHEN</span>
        <span class="foot-note">Images &amp; motion, kept quietly.</span>
    </div>
</footer>
<div id="toast" class="toast" role="status" aria-live="polite"></div>
<script src="<?= sz_asset('common.js') ?>"></script>
<?php foreach (($scripts ?? []) as $s): ?>
<script src="<?= sz_asset($s) ?>"></script>
<?php endforeach; ?>
</body>
</html>
