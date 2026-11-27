<?php
use LabLink\Circulation\StaffData;

$data = new StaffData($db);
$id = positiveId($_GET['id'] ?? null);
$work = $id ? requireRecord($data->ticket($id)) : null;
$tag = textValue(inputValue('asset', $_GET), 60, false);
$status = inputValue('status', $_GET);
$p = pageNumber($_GET);
intro($title, $titleZh);
?>
<?php if ($work): ?>
<section class="surface">
<h2><?= tr('Ticket', '工单') ?> #<?= h($work['ticket_id']) ?></h2>
<div class="definition-grid">
<div><span><?= tr('Asset tag', '资产标签') ?></span><strong><?= h($work['asset_tag']) ?></strong></div>
<div><span><?= tr('Status', '状态') ?></span><strong><?= statusLabel($work['closed_at'] ? 'CLOSED' : 'OPEN') ?></strong></div>
<div><span><?= tr('Opened', '开单时间') ?></span><strong><?= h($work['opened_at']) ?> · <?= h($work['opened_account']) ?></strong></div>
<div><span><?= tr('Closed', '结案时间') ?></span><strong><?= h($work['closed_at'] ?? '—') ?> <?= h($work['closed_account']) ?></strong></div>
</div>
<p><?= tr('Reason', '原因') ?> · <?= h($work['reason']) ?></p>
<?php if ($work['closed_at']): ?>
<p><?= tr('Outcome', '结案结果') ?> · <?= statusLabel($work['close_outcome']) ?> · <?= h($work['resolution']) ?></p>
<?php endif ?>
<div class="actions"><?= linkTo($page, 'Back to tickets', '返回工单列表', ['asset' => $work['asset_tag']], 'btn secondary') ?></div>
</section>
<?php if (!$work['closed_at']): ?>
<section class="surface">
<h2><?= tr('Affected upcoming bookings', '受影响的后续预约') ?></h2>
<?php gridTable([['Reservation number', '预约编号'], ['Start time', '开始时间'], ['End time', '结束时间']],
    array_map(static fn(array $record): array => [
        '<a href="' . h(url('reservation-detail', ['id' => $record['reservation_id']])) . '">' . h($record['reservation_no']) . '</a>',
        h($record['starts_at']), h($record['ends_at']),
    ], $data->affected($work['asset_id']))); ?>
</section>
<?php if ($work['asset_status'] === 'Broken'): ?>
<form class="actions" method="post" action="<?= h(url($page, ['id' => $id])) ?>"><?= postFields('start') ?><button class="btn secondary"><?= tr('Start repair', '开始维修') ?></button></form>
<?php endif ?>
<form class="surface" method="post" action="<?= h(url($page, ['id' => $id])) ?>">
<?= postFields('close') ?>
<h2><?= tr('Close ticket', '结案') ?></h2>
<div class="form-grid">
<label><?= tr('Outcome', '结案结果') ?><select name="outcome"><?= statusOptions(['RESTORED', 'RETIRED'], inputValue('outcome', $_POST)) ?></select></label>
<label class="full"><?= tr('Resolution', '处理说明') ?><textarea name="resolution" maxlength="500" required><?= h(inputValue('resolution', $_POST)) ?></textarea></label>
</div>
<div class="actions"><button class="btn"><?= tr('Close ticket', '确认结案') ?></button></div>
</form>
<?php endif ?>
<?php else:
$tickets = $data->tickets($tag, $status, ($p - 1) * 20);
?>
<form class="surface form" method="get" action="index.php">
<?= getField($page) ?>
<div class="form-grid">
<label><?= tr('Asset tag', '资产标签') ?><input type="search" name="asset" maxlength="60" value="<?= h($tag) ?>"></label>
<label><?= tr('Ticket status', '工单状态') ?><select name="status"><?= placeholderOption('All statuses', '全部状态') ?><?= statusOptions(['OPEN', 'CLOSED'], $status) ?></select></label>
</div>
<div class="actions"><button class="btn"><?= tr('Filter', '筛选') ?></button></div>
</form>
<section class="surface">
<?php gridTable([['Ticket', '工单'], ['Asset tag', '资产标签'], ['Opened', '开单时间'], ['Status', '状态'], ['Outcome', '结案结果']],
    array_map(static fn(array $row): array => [
        '<a href="' . h(url('admin-maintenance', ['id' => $row['ticket_id']])) . '">#' . h($row['ticket_id']) . '</a>',
        h($row['asset_tag']), h($row['opened_at']), statusLabel($row['closed_at'] ? 'CLOSED' : 'OPEN'),
        $row['close_outcome'] ? statusLabel($row['close_outcome']) : '—',
    ], array_slice($tickets, 0, 20)));
pager($page, ['asset' => $tag, 'status' => $status], $p, count($tickets) > 20);
?>
</section>
<details class="surface"<?= $method === 'POST' ? ' open' : '' ?>>
<summary class="summary"><?= tr('Open maintenance ticket', '新建维修工单') ?></summary>
<form method="post" action="<?= h(url($page)) ?>">
<?= postFields('open') ?>
<div class="form-grid">
<label><?= tr('Asset tag', '资产标签') ?><input name="asset_tag" maxlength="60" value="<?= h(inputValue('asset_tag', $_POST) ?: $tag) ?>" required></label>
<label class="full"><?= tr('Reason', '原因') ?><textarea name="reason" maxlength="500" required><?= h(inputValue('reason', $_POST)) ?></textarea></label>
</div>
<div class="actions"><button class="btn"><?= tr('Open ticket', '开工单') ?></button></div>
</form>
</details>
<?php endif ?>
