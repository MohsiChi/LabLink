<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title data-zh="<?= h($titleZh) ?> | LabLink"><?= h($title) ?> | LabLink</title>
<link rel="stylesheet" href="styles.css">
<link rel="stylesheet" href="app.css">
<script src="language.js" defer></script>
<script src="app.js" defer></script>
</head>
<body>
<a class="skip" href="#main"><?= tr('Skip to content', '跳到主要内容') ?></a>
<header class="top">
<div class="shell top-inner">
<a class="brand" href="<?= h(url('home')) ?>">LabLink</a>
<nav class="top-nav" aria-label="Main navigation">
<a href="<?= h(url('home')) ?>"<?= $page === 'home' ? ' aria-current="page"' : '' ?>><?= tr('Home', '首页') ?></a>
<a href="<?= h(url('catalog')) ?>"<?= $page === 'catalog' ? ' aria-current="page"' : '' ?>><?= tr('Catalogue', '资源目录') ?></a>
<?php if ($actor): ?>
<a href="<?= h(url(homeFor($actor))) ?>"><?= tr('Workspace', '工作台') ?></a>
<?php endif ?>
</nav>
<?php if ($actor): ?>
<form class="account-link account-form" method="post" action="<?= h(url('logout')) ?>">
<?= postFields() ?><button type="submit"><?= tr('Sign out', '退出') ?></button>
</form>
<?php else: ?>
<?= linkTo('login', 'Sign in', '登录', [], 'account-link') ?>
<?php endif ?>
</div>
</header>
<?php if ($workspace): ?>
<main id="main" class="shell workspace" tabindex="-1">
<aside class="side">
<p class="side-role"><?= tr(...($actor['role'] === 'STAFF' ? ['Staff', '工作人员'] : ['Student', '学生'])) ?></p>
<p class="side-account"><?= h($actor['account']) ?></p>
<nav class="side-nav" aria-label="Workspace navigation">
<?php foreach ($nav as $item): ?>
<a href="<?= h(url($item)) ?>"<?= $item === $page ? ' aria-current="page"' : '' ?>><?= tr($pages[$item][0], $pages[$item][1]) ?></a>
<?php endforeach ?>
</nav>
</aside>
<div class="page">
<?php else: ?>
<main id="main" class="<?= $page === 'home' && !$fatal ? 'public-main home-main' : 'shell public-main' ?>" tabindex="-1">
<?php endif ?>
<?php if ($notice): ?>
<div class="notice" role="status"><?= tr($notice[0], $notice[1]) ?>
<?php if ($notice[2]): ?><p class="query-meta"><?= tr(...$notice[2]) ?></p><?php endif ?>
</div>
<?php endif ?>
<?php if ($error): ?>
<p class="notice error" role="alert"><?= tr(...$error) ?></p>
<?php endif ?>
<?= $content ?>
<?php if ($db && $db->queries): ?>
<p class="query-meta" data-query-time data-query-count="<?= $db->queries ?>"><?= tr(...timing($db)) ?></p>
<?php endif ?>
<?php if ($workspace): ?></div><?php endif ?>
</main>
<footer class="foot"><div class="shell"><?php if ($page === 'home'): ?><span data-zh="LabLink 小组">LabLink Group</span> |&nbsp; Simo &nbsp; &nbsp;|&nbsp;Qinyi&nbsp; &nbsp;|&nbsp;Yicheng&nbsp; &nbsp;|&nbsp;Qihan&nbsp; &nbsp;|&nbsp;Qi&nbsp; &nbsp;|&nbsp;Zengyu<?php else: ?>LabLink<?php endif ?></div></footer>
</body>
</html>
