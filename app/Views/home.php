<div class="shell">
<section class="home-hero">
<p class="kicker" data-zh="全校资源共享">Campus-wide resource sharing</p>
<h1><span data-zh="共享资源|">Shared resources|</span><br><span data-zh="一座校园">one campus</span></h1>
<p data-zh="在一个统一系统中预约、领用和归还校园共享资源。">Reserve, borrow and return shared campus resources through one consistent system.</p>
<div class="actions">
<?= linkTo('catalog', 'Browse catalogue', '浏览资源目录', [], 'btn') ?>
<?= $actor ? linkTo(homeFor($actor), 'Workspace', '工作台', [], 'btn secondary')
    : linkTo('register', 'Create account', '注册账号', [], 'btn secondary') ?>
</div>
</section>
</div>
<div class="hero-art" aria-hidden="true">
<img src="assets/campus-editorial.webp" width="1756" height="739" alt="">
</div>
