<?php if (!defined('SHIZHEN')) { http_response_code(404); exit; } ?>
<?php /** @var string $pageTitle */ /** @var string $active */ /** @var ?string $user */ /** @var string $bodyClass */ ?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <meta name="color-scheme" content="light">
    <meta name="theme-color" content="#f6f4ee">
    <link rel="icon" href="<?= sz_asset('favicon.svg') ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= sz_asset('app.css') ?>">
    <link rel="stylesheet" href="<?= sz_asset('pages.css') ?>">
</head>
<body class="site <?= htmlspecialchars($bodyClass, ENT_QUOTES, 'UTF-8') ?>">
<a class="skip" href="#main">跳到内容</a>
<header class="site-head">
    <div class="head-inner">
        <a class="brand" href="/" aria-label="拾帧 首页">
            <svg class="brand-mark" viewBox="0 0 32 32" aria-hidden="true">
                <rect x="3.5" y="3.5" width="19" height="24" rx="3.5" fill="none" stroke="currentColor" stroke-width="1.8"/>
                <path fill-rule="evenodd" clip-rule="evenodd" fill="currentColor"
                      d="M12 8h15a2.5 2.5 0 0 1 2.5 2.5v15A2.5 2.5 0 0 1 27 28H12a2.5 2.5 0 0 1-2.5-2.5v-15A2.5 2.5 0 0 1 12 8Zm7.5 14.5a5 5 0 1 0 0-10 5 5 0 0 0 0 10Z"/>
            </svg>
            <span class="brand-text">
                <span class="brand-cn">拾帧</span>
                <span class="brand-en">SHIZHEN</span>
            </span>
        </a>
        <nav class="nav" aria-label="主导航">
            <a class="nav-link<?= $active === 'gallery' ? ' is-active' : '' ?>" href="/"<?= $active === 'gallery' ? ' aria-current="page"' : '' ?>>图库</a>
            <a class="nav-link<?= $active === 'upload' ? ' is-active' : '' ?>" href="/upload"<?= $active === 'upload' ? ' aria-current="page"' : '' ?>>上传</a>
            <a class="nav-link<?= $active === 'admin' ? ' is-active' : '' ?>" href="/admin"<?= $active === 'admin' ? ' aria-current="page"' : '' ?>>管理</a>
        </nav>
        <div class="head-end">
            <?php if (!empty($user)): ?>
                <span class="who" title="已通过单点登录"><?= htmlspecialchars($user, ENT_QUOTES, 'UTF-8') ?></span>
                <a class="nav-link nav-quiet" href="/_auth/logout">退出</a>
            <?php else: ?>
                <a class="nav-link nav-quiet" href="/_auth/login">登录</a>
            <?php endif; ?>
        </div>
    </div>
</header>
<main id="main" class="site-main">
