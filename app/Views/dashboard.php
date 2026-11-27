<?php
use LabLink\Circulation\StaffData;

$data = new StaffData($db);
$counts = $data->overview();
intro($title, $titleZh);
?>
<dl class="stats">
<div><dt><?= tr('Awaiting pickup', '等待领用') ?></dt><dd><?= h($counts['pickups']) ?></dd></div>
<div><dt><?= tr('Overdue units', '逾期实物') ?></dt><dd><?= h($counts['overdue']) ?></dd></div>
<div><dt><?= tr('Open tickets', '未结工单') ?></dt><dd><?= h($counts['tickets']) ?></dd></div>
</dl>
<div class="actions">
<?= linkTo('admin-circulation', 'Issue & return', '领用与归还', [], 'btn') ?>
<?= linkTo('admin-maintenance', 'Maintenance', '维修管理', ['status' => 'OPEN'], 'btn secondary') ?>
<?= linkTo('admin-analytics', 'Reports', '运营报表', [], 'btn secondary') ?>
</div>
<section class="surface">
<h2><?= tr('Overdue units', '逾期实物') ?></h2>
<?php gridTable([['Asset tag', '资产标签'], ['Borrower', '借用人'], ['Due', '应还时间'], ['Action', '操作']],
    array_map(static fn(array $unit): array => [h($unit['asset_tag']), h($unit['account']), h($unit['ends_at']),
        linkTo('admin-circulation', 'Issue & return', '领用与归还', ['id' => $unit['reservation_id']])], $data->overdue(0))); ?>
</section>
