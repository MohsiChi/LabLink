<?php
use LabLink\Catalog\Catalog;
use LabLink\Circulation\StaffData;

$catalog = new Catalog($db);
$data = new StaffData($db);
$view = inputValue('view', $_GET);
$tag = textValue(inputValue('q', $_GET), 60, false);
$p = pageNumber($_GET);
$locations = $catalog->locations();
$categories = $catalog->categories();
intro($title, $titleZh);
?>
<nav class="actions" aria-label="Resource management">
<?= linkTo($page, 'Physical units', '实物清单', [], 'btn secondary') ?>
<?= linkTo($page, 'Add model', '新增型号', ['view' => 'add-model'], 'btn secondary') ?>
<?= linkTo($page, 'Add unit', '新增实物', ['view' => 'add-unit'], 'btn secondary') ?>
</nav>
<?php if ($view === 'add-model'): ?>
<form class="surface" method="post" action="<?= h(url($page, ['view' => $view])) ?>">
<?= postFields('add-model') ?>
<h2><?= tr('Add model', '新增型号') ?></h2>
<div class="form-grid">
<label><?= tr('Category', '分类') ?><select name="category" required><?= placeholderOption('Select category', '选择分类') ?><?= choices($categories, 'category_id', 'category_name', positiveId($_POST['category'] ?? null)) ?></select></label>
<label><?= tr('Brand', '品牌') ?><input name="brand" maxlength="80" value="<?= h(inputValue('brand', $_POST)) ?>" required></label>
<label><?= tr('Model name', '型号名称') ?><input name="model_name" maxlength="120" value="<?= h(inputValue('model_name', $_POST)) ?>" required></label>
<label class="full"><?= tr('Description', '说明') ?><textarea name="description" maxlength="1500"><?= h(inputValue('description', $_POST)) ?></textarea></label>
</div>
<div class="actions"><button class="btn"><?= tr('Save model', '保存型号') ?></button></div>
</form>
<form class="surface" method="post" action="<?= h(url($page, ['view' => $view])) ?>">
<?= postFields('add-category') ?>
<label><?= tr('New category name', '新分类名称') ?><input name="category_name" maxlength="80" required></label>
<div class="actions"><button class="btn secondary"><?= tr('Add category', '新增分类') ?></button></div>
</form>
<?php elseif ($view === 'add-unit'): ?>
<form class="surface" method="post" action="<?= h(url($page, ['view' => $view])) ?>">
<?= postFields('add-unit') ?>
<h2><?= tr('Add physical unit', '新增实物') ?></h2>
<div class="form-grid">
<label><?= tr('Model', '型号') ?><select name="model" required><?= placeholderOption('Select model', '选择型号') ?><?= choices($data->models(), 'model_id', 'label', positiveId($_POST['model'] ?? null)) ?></select></label>
<label><?= tr('Asset tag', '资产标签') ?><input name="asset_tag" maxlength="60" value="<?= h(inputValue('asset_tag', $_POST)) ?>" required></label>
<label><?= tr('Pickup location', '领取点') ?><select name="location" required><?= placeholderOption('Select location', '选择地点') ?><?= choices($locations, 'location_id', 'location_name', positiveId($_POST['location'] ?? null)) ?></select></label>
<label><?= tr('Purchase date', '购置日期') ?><input type="date" name="purchased_on" value="<?= h(inputValue('purchased_on', $_POST)) ?>"></label>
</div>
<div class="actions"><button class="btn"><?= tr('Save unit', '保存实物') ?></button></div>
</form>
<form class="surface" method="post" action="<?= h(url($page, ['view' => $view])) ?>">
<?= postFields('add-location') ?>
<label><?= tr('New pickup location', '新领取点') ?><input name="location_name" maxlength="120" required></label>
<div class="actions"><button class="btn secondary"><?= tr('Add location', '新增地点') ?></button></div>
</form>
<?php else:
$assets = $data->assets($tag, ($p - 1) * 20);
?>
<form class="surface" method="get" action="index.php">
<?= getField($page) ?>
<label><?= tr('Asset tag', '资产标签') ?><input name="q" type="search" maxlength="60" value="<?= h($tag) ?>"></label>
<div class="actions"><button class="btn"><?= tr('Search', '查询') ?></button><?= linkTo($page, 'Clear filters', '清除筛选', [], 'btn secondary') ?></div>
</form>
<section class="surface">
<?php gridTable([['Asset tag', '资产标签'], ['Model', '型号'], ['Pickup location', '领取点'], ['Status', '状态']],
    array_map(static fn(array $unit): array => [
        '<a href="' . h(url('admin-assets', ['q' => $unit['asset_tag']])) . '">' . h($unit['asset_tag']) . '</a>',
        h($unit['model_name']), h($unit['location_name']), statusLabel($unit['retired_at'] ? 'Retired' : $unit['asset_status']),
    ], array_slice($assets, 0, 20)));
pager($page, ['q' => $tag], $p, count($assets) > 20);
?>
</section>
<?php if ($tag !== '' && $assets):
$unit = $assets[0]; $params = ['q' => $tag];
?>
<div class="actions">
<?= linkTo('admin-circulation', 'Loan history', '借出历史', ['asset' => $unit['asset_tag']], 'btn secondary') ?>
<?= linkTo('admin-maintenance', 'Maintenance history', '维修历史', ['asset' => $unit['asset_tag']], 'btn secondary') ?>
</div>
<?php if (!$unit['retired_at']): ?>
<form class="surface form" method="post" action="<?= h(url($page, $params)) ?>">
<?= postFields('move') ?><input type="hidden" name="asset_id" value="<?= h($unit['asset_id']) ?>"><input type="hidden" name="tag" value="<?= h($tag) ?>">
<label><?= tr('Pickup location', '领取点') ?><select name="location" required><?= choices($locations, 'location_id', 'location_name', $unit['location_id']) ?></select></label>
<div class="actions"><button class="btn secondary"><?= tr('Update pickup location', '更新领取点') ?></button></div>
</form>
<details class="surface">
<summary class="summary"><?= tr('Retire unit', '退役实物') ?></summary>
<form class="actions" method="post" action="<?= h(url($page, $params)) ?>">
<?= postFields('retire') ?><input type="hidden" name="asset_id" value="<?= h($unit['asset_id']) ?>"><input type="hidden" name="tag" value="<?= h($tag) ?>">
<button class="btn secondary"><?= tr('Confirm retirement', '确认退役') ?></button>
</form>
</details>
<?php endif ?>
<?php endif ?>
<?php endif ?>
