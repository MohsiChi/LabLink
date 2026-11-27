<?php
use LabLink\Reservations\Bookings;

$service = new Bookings($db);
$id = positiveId($_GET['id'] ?? null);
$record = $id ? requireRecord($service->find($id, null)) : null;
$number = textValue(inputValue('reservation', $_GET), 40, false);
$account = textValue(inputValue('account', $_GET), 40, false);
$asset = textValue(inputValue('asset', $_GET), 60, false);
$p = pageNumber($_GET);
intro($title, $titleZh);
?>
<form class="surface form" method="get" action="index.php">
<?= getField($page) ?>
<div class="form-grid">
<label><?= tr('Reservation number', '预约编号') ?><input type="search" name="reservation" maxlength="40" value="<?= h($number) ?>"></label>
<label><?= tr('Student account', '学生账号') ?><input type="search" name="account" maxlength="40" value="<?= h($account) ?>"></label>
<label><?= tr('Asset tag', '资产标签') ?><input type="search" name="asset" maxlength="60" value="<?= h($asset) ?>"></label>
</div>
<div class="actions"><button class="btn"><?= tr('Find reservation', '查找预约') ?></button></div>
</form>
<?php if (!$record): ?>
<section class="surface">
<?php
$records = $service->list(null, '', '', null, $asset, ($p - 1) * 20, $number, $account);
gridTable([['Reservation number', '预约编号'], ['Student account', '学生账号'], ['Starts', '开始时间'], ['Status', '状态']],
    array_map(static fn(array $row): array => [
        '<a href="' . h(url('admin-circulation', ['id' => $row['reservation_id']])) . '">' . h($row['reservation_no']) . '</a>',
        h($row['account']), h($row['starts_at']), statusLabel($row['status']),
    ], array_slice($records, 0, 20)));
pager($page, ['reservation' => $number, 'account' => $account, 'asset' => $asset], $p, count($records) > 20);
?>
</section>
<?php else:
$units = $service->items($id);
$params = ['id' => $id];
?>
<section class="surface">
<h2><?= h($record['reservation_no']) ?></h2>
<div class="definition-grid">
<div><span><?= tr('Student account', '学生账号') ?></span><strong><?= h($record['account']) ?></strong></div>
<div><span><?= tr('Status', '状态') ?></span><strong><?= statusLabel($record['status']) ?></strong></div>
<div><span><?= tr('Start time (UTC+8)', '开始时间（UTC+8）') ?></span><strong><?= h($record['starts_at']) ?></strong></div>
<div><span><?= tr('End time (UTC+8)', '结束时间（UTC+8）') ?></span><strong><?= h($record['ends_at']) ?></strong></div>
</div>
<?php
gridTable([['Asset tag', '资产标签'], ['Current status', '当前状态'], ['Issued', '领用时间'],
    ['Returned', '归还时间'], ['Condition', '归还状况'], ['Maintenance', '维修']],
    array_map(static fn(array $unit): array => [
        h($unit['asset_tag']), statusLabel($unit['asset_status']), h($unit['checked_out_at'] ?? '—'),
        h($unit['returned_at'] ?? '—'), $unit['return_condition'] ? statusLabel($unit['return_condition']) : '—',
        $unit['damage_ticket_id'] ? linkTo('admin-maintenance', 'Open ticket details', '查看关联工单', ['id' => $unit['damage_ticket_id']]) : '—',
    ], $units));
?>
<div class="actions"><?= linkTo('reservation-detail', 'Reservation and event history', '预约与事件历史', $params, 'btn secondary') ?></div>
</section>
<?php if ($record['status'] === 'CONFIRMED'): ?>
<form class="surface form" method="post" action="<?= h(url($page, $params)) ?>">
<?= postFields('checkout') ?>
<h2><?= tr('Issue reservation', '整单领用') ?></h2>
<div class="form-grid">
<label><?= tr('Verify student account', '核对学生账号') ?><input name="verified_account" maxlength="40" value="<?= h(inputValue('verified_account', $_POST)) ?>" required></label>
<label><?= tr('All asset tags, separated by commas', '全部资产标签，用逗号分隔') ?><input name="tags" maxlength="200" value="<?= h(inputValue('tags', $_POST)) ?>" required></label>
</div>
<div class="actions"><button class="btn"><?= tr('Issue reservation', '确认领用') ?></button></div>
</form>
<?php endif ?>
<?php foreach ($units as $unit): ?>
<?php if ($record['status'] !== 'IN_USE' || !$unit['loan_id'] || $unit['returned_at'] !== null) { continue; } ?>
<form class="surface form" method="post" action="<?= h(url($page, $params)) ?>">
<?= postFields('return') ?><input type="hidden" name="loan_id" value="<?= h($unit['loan_id']) ?>">
<h2><?= tr('Record return', '记录归还') ?> · <?= h($unit['asset_tag']) ?></h2>
<div class="form-grid">
<label><?= tr('Return condition', '归还状况') ?><select name="condition" data-return-condition><?= statusOptions(['OK', 'DAMAGED'], 'OK') ?></select></label>
<label><?= tr('Damage description (required for damaged units)', '故障描述（受损时必填）') ?><input name="reason" maxlength="500"></label>
</div>
<div class="actions"><button class="btn"><?= tr('Record return', '确认归还') ?></button></div>
</form>
<?php endforeach ?>
<?php endif ?>
