<?php
$register = $page === 'register';
intro($title, $titleZh, ...($register
    ? ['Use an account name and password to reserve campus resources.', '通过站内账号和密码预约校园资源。']
    : ['Sign in with your LabLink account.', '使用 LabLink 站内账号登录。']));
?>
<form class="surface form" method="post" action="<?= h(url($page)) ?>">
<?= postFields() ?>
<div class="form-grid">
<label><?= tr('Account name', '站内账号') ?>
<input name="account" value="<?= h(inputValue('account', $_POST)) ?>" maxlength="40" autocomplete="username" required
    <?= $register ? 'minlength="3" pattern="[A-Za-z0-9_.\-]{3,40}"' : '' ?>></label>
<label><?= tr('Password', '密码') ?><input type="password" name="password" maxlength="72" autocomplete="<?= $register ? 'new-password' : 'current-password' ?>" <?= $register ? 'minlength="8"' : '' ?> required></label>
<?php if ($register): ?>
<label><?= tr('Confirm password', '确认密码') ?><input type="password" name="confirm" minlength="8" maxlength="72" autocomplete="new-password" required></label>
<?php endif ?>
</div>
<div class="actions"><button class="btn"><?= tr($title, $titleZh) ?></button></div>
</form>
<p class="after-form"><?= $register ? linkTo('login', 'Already registered? Sign in', '已有账号？登录') : linkTo('register', 'Register a student account', '注册学生账号') ?></p>
