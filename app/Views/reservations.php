<?php
use LabLink\Reservations\Bookings;

$staff = $actor['role'] === 'STAFF';
$status = inputValue('status', $_GET);
$q = $staff ? textValue(inputValue('q', $_GET), 40, false) : '';
$date = $staff ? dateValue(inputValue('date', $_GET)) : null;
$p = pageNumber($_GET);
$records = (new Bookings($db))->list($staff ? null : $actor['user_id'], $status, $q, $date, '', ($p - 1) * 20);
intro($title, $titleZh);
?>
<?php if ($staff): ?>
<form class="surface form" method="get" action="index.php">
<?= getField($page) ?>
<div class="form-grid">
<label><?= tr('Reservation number or account', '预约编号或站内账号') ?><input type="search" name="q" maxlength="40" value="<?= h($q) ?>"></label>
<label><?= tr('Booked date', '预约日期') ?><input type="date" name="date" value="<?= h($date) ?>"></label>
<label><?= tr('Status', '状态') ?><select name="status"><?= placeholderOption('All statuses', '全部状态') ?><?= statusOptions(Bookings::STATUSES, $status) ?></select></label>
</div>
<div class="actions"><button class="btn"><?= tr('Search', '查询') ?></button></div>
</form>
<?php else: ?>
<nav class="filters" aria-label="Reservation status">
<?php foreach (['' => ['All', '全部']] + array_combine(Bookings::STATUSES, array_map('displayStatus', Bookings::STATUSES)) as $value => $label): ?>
<a href="<?= h(url($page, ['status' => $value])) ?>"<?= $status === $value ? ' aria-current="page"' : '' ?>><?= tr(...$label) ?></a>
<?php endforeach ?>
</nav>
<div class="actions"><?= linkTo('reservation-create', 'New reservation', '新建预约', [], 'btn') ?></div>
<?php endif ?>
<section class="surface">
<?php
$columns = [['Reservation number', '预约编号'], ['Start time', '开始时间'], ['End time', '结束时间'], ['Status', '状态']];
if ($staff) {
    $columns[] = ['Account', '账号'];
}
$rows = [];
foreach (array_slice($records, 0, 20) as $record) {
    $row = ['<a href="' . h(url('reservation-detail', ['id' => $record['reservation_id']])) . '">' . h($record['reservation_no']) . '</a>',
        h($record['starts_at']), h($record['ends_at']), statusLabel($record['status'])];
    if ($staff) {
        $row[] = h($record['account']);
    }
    $rows[] = $row;
}
gridTable($columns, $rows);
pager($page, ['status' => $status, 'q' => $q, 'date' => $date], $p, count($records) > 20);
?>
</section>
