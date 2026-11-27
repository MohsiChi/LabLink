<?php
use LabLink\Catalog\Catalog;

[$start, $end] = $_SESSION['slot'] ?? Catalog::defaultSlot();
$ids = $_SESSION['selection'] ?? [];
$key = bin2hex(random_bytes(24));
if ($method === 'POST') {
    $start = inputValue('start', $_POST);
    $end = inputValue('end', $_POST);
    $ids = array_filter(array_map('positiveId', array_slice(idList($_POST['asset_ids'] ?? null), 0, 3)));
    $key = inputValue('request_key', $_POST) ?: $key;
}
$units = (new Catalog($db))->selectedUnits($ids);
intro($title, $titleZh, 'Reserve up to three units for one time interval. All requested units must be available.', '同一时段最多预约三件实物，全部可用方可确认。');
?>
<?php if ($units): ?>
<form class="surface form" method="post" action="<?= h(url($page)) ?>">
<?= postFields('reserve') ?><input type="hidden" name="request_key" value="<?= h($key) ?>">
<div class="form-grid">
<label><?= tr('Start time (UTC+8)', '开始时间（UTC+8）') ?><input type="datetime-local" name="start" value="<?= h($start) ?>" required></label>
<label><?= tr('End time (UTC+8)', '结束时间（UTC+8）') ?><input type="datetime-local" name="end" value="<?= h($end) ?>" required></label>
<label class="full"><?= tr('Purpose', '用途') ?><textarea name="purpose" maxlength="255" required><?= h(inputValue('purpose', $_POST)) ?></textarea></label>
</div>
<?php gridTable([['Select', '选择'], ['Model', '型号'], ['Pickup location', '领取点']],
    array_map(static fn(array $unit): array => [
        '<label class="check"><input type="checkbox" name="asset_ids[]" checked value="' . h($unit['asset_id']) . '">' . h($unit['asset_tag']) . '</label>',
        h($unit['model_name']), h($unit['location_name']),
    ], $units), 'Selected units'); ?>
<div class="actions"><button class="btn"><?= tr('Confirm reservation', '确认预约') ?></button></div>
</form>
<form class="actions" method="post" action="<?= h(url($page)) ?>"><?= postFields('clear') ?><button class="btn secondary"><?= tr('Clear selection', '清空已选实物') ?></button></form>
<?php else: ?>
<div class="empty"><?= tr('Select physical units from the catalogue to start.', '请先从资源目录选择实物。') ?></div>
<?php endif ?>
<div class="actions"><?= linkTo('catalog', 'Browse catalogue', '浏览资源目录', ['start' => $start, 'end' => $end], 'btn secondary') ?></div>
