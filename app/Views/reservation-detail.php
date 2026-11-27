<?php
use LabLink\Reservations\Bookings;

$service = new Bookings($db);
$id = positiveId($_GET['id'] ?? null);
$student = $actor['role'] === 'STUDENT';
$record = requireRecord($service->find($id, $student ? $actor['user_id'] : null));
$items = $service->items($id);
intro($title, $titleZh);
?>
<section class="surface">
<div class="definition-grid">
<div><span><?= tr('Reservation number', '预约编号') ?></span><strong><?= h($record['reservation_no']) ?></strong></div>
<div><span><?= tr('Status', '状态') ?></span><strong><?= statusLabel($record['status']) ?></strong></div>
<div><span><?= tr('Student account', '学生账号') ?></span><strong><?= h($record['account']) ?></strong></div>
<div><span><?= tr('Booked interval (UTC+8)', '预约时段（UTC+8）') ?></span><strong><?= h($record['starts_at'] . ' → ' . $record['ends_at']) ?></strong></div>
</div>
<p><?= tr('Purpose', '用途') ?> · <?= h($record['purpose']) ?></p>
<h2 class="section-gap"><?= tr('Reserved units', '预约实物') ?></h2>
<?php gridTable([['Asset tag', '实物标签'], ['Pickup location', '领取点'], ['Current status', '当前状态'], ['Returned', '归还时间']],
    array_map(static fn(array $unit): array => [h($unit['asset_tag']), h($unit['location_name']), statusLabel($unit['asset_status']),
        h($unit['returned_at'] ?? '—')], $items), 'Reserved units'); ?>
<?php if ($student && $record['status'] === 'CONFIRMED' && !array_filter(array_column($items, 'loan_id'))): ?>
<form class="actions" method="post" action="<?= h(url($page, ['id' => $id])) ?>">
<?= postFields('cancel') ?><button class="btn secondary"><?= tr('Cancel reservation', '取消预约') ?></button>
</form>
<?php elseif (!$student): ?>
<div class="actions"><?= linkTo('admin-circulation', 'Open issue & return', '办理领用或归还', ['id' => $id], 'btn') ?></div>
<?php endif ?>
</section>
<section class="surface">
<h2><?= tr('Event history', '事件记录') ?></h2>
<?php gridTable([['Event', '事件'], ['Time (UTC+8)', '时间（UTC+8）'], ['Account', '经办账号']],
    array_map(static fn(array $event): array => [statusLabel($event['event_type']), h($event['occurred_at']), h($event['account'])],
        $service->events($id)), 'Event history'); ?>
</section>
