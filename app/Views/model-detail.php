<?php
use LabLink\Catalog\Catalog;

$catalog = new Catalog($db);
$id = positiveId($_GET['id'] ?? null);
$model = requireRecord($catalog->model($id));
$location = positiveId($_GET['location'] ?? null);
$start = inputValue('start', $_GET);
$end = inputValue('end', $_GET);
if ($start === '' && $end === '') {
    [$start, $end] = $_SESSION['slot'] ?? Catalog::defaultSlot();
}
$slot = Catalog::interval($start, $end);
$p = pageNumber($_GET);
$units = $catalog->units($id, $location, $slot, ($p - 1) * 20);
$isStudent = ($actor['role'] ?? null) === 'STUDENT';
$saved = $isStudent && $db->row('SELECT model_id FROM favorites WHERE user_id = ? AND model_id = ?', [$actor['user_id'], $id]);
$params = ['id' => $id, 'start' => $start, 'end' => $end, 'location' => $location];
?>
<header class="page-intro"><h1><?= h($model['brand'] . ' ' . $model['model_name']) ?></h1><p><?= h($model['category_name']) ?></p></header>
<?php if ($model['description']): ?><p><?= h($model['description']) ?></p><?php endif ?>
<?php if ($isStudent): ?>
<form class="actions" method="post" action="<?= h(url($page, $params)) ?>">
<?= postFields($saved ? 'unsave' : 'save') ?>
<?php foreach (['model_id' => $id, 'location' => $location, 'start' => $start, 'end' => $end] as $key => $value): ?>
<input type="hidden" name="<?= h($key) ?>" value="<?= h($value) ?>">
<?php endforeach ?>
<button class="btn secondary"><?= $saved ? tr('Remove from saved resources', '取消收藏') : tr('Save resource', '收藏资源') ?></button>
<?= linkTo('reservation-create', 'Review selection', '查看已选实物', [], 'btn secondary') ?>
</form>
<?php endif ?>
<form class="surface" method="get" action="index.php">
<?= getField($page) ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="location" value="<?= $location ?>">
<div class="form-grid">
<label><?= tr('Start time (UTC+8)', '开始时间（UTC+8）') ?><input type="datetime-local" name="start" value="<?= h($start) ?>" required></label>
<label><?= tr('End time (UTC+8)', '结束时间（UTC+8）') ?><input type="datetime-local" name="end" value="<?= h($end) ?>" required></label>
</div>
<div class="actions"><button class="btn secondary"><?= tr('Check availability', '检查可用性') ?></button></div>
</form>
<section class="surface">
<h2><?= tr('Physical units', '实物清单') ?></h2>
<?php if ($isStudent): ?>
<form method="post" action="<?= h(url($page, $params)) ?>">
<?= postFields('select') ?><input type="hidden" name="start" value="<?= h($start) ?>"><input type="hidden" name="end" value="<?= h($end) ?>">
<?php endif ?>
<?php
$columns = [['Asset tag', '资产标签'], ['Pickup location', '领取点'], ['Current status', '当前状态'], ['Selected time', '所选时段']];
if ($isStudent) {
    $columns[] = ['Select', '选择'];
}
$rows = [];
foreach (array_slice($units, 0, 20) as $unit) {
    $state = $unit['retired_at'] ? 'Retired' : $unit['asset_status'];
    $row = [h($unit['asset_tag']), h($unit['location_name']), statusLabel($state), statusLabel($unit['availability'])];
    if ($isStudent) {
        $row[] = $unit['availability'] === 'AVAILABLE'
            ? '<label class="check"><input type="checkbox" name="asset_ids[]" value="' . h($unit['asset_id']) . '">' . h($unit['asset_tag']) . '</label>'
            : '—';
    }
    $rows[] = $row;
}
gridTable($columns, $rows, 'Physical units');
?>
<?php if ($isStudent): ?>
<div class="actions"><button class="btn"><?= tr('Add selected units', '添加所选实物') ?></button></div>
</form>
<?php elseif (!$actor): ?>
<p class="after-form"><?= linkTo('login', 'Sign in to reserve equipment', '登录后预约设备') ?></p>
<?php endif ?>
<?php pager($page, $params, $p, count($units) > 20); ?>
</section>
<p class="after-form"><?= linkTo('catalog', 'Back to catalogue', '返回资源目录', ['start' => $start, 'end' => $end, 'location' => $location]) ?></p>
