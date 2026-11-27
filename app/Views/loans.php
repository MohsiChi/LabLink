<?php
use LabLink\Reservations\Bookings;

$p = pageNumber($_GET);
$loans = (new Bookings($db))->loans($actor['user_id'], ($p - 1) * 20);
intro($title, $titleZh, 'Track outstanding units and returns.', '查看待归还实物和历史归还记录。');
?>
<section class="surface">
<?php gridTable([['Asset tag', '资产标签'], ['Reservation', '预约'], ['Due (UTC+8)', '应还时间（UTC+8）'],
    ['Returned', '归还时间'], ['Condition', '状况']],
    array_map(static fn(array $loan): array => [
        h($loan['asset_tag']),
        '<a href="' . h(url('reservation-detail', ['id' => $loan['reservation_id']])) . '">' . h($loan['reservation_no']) . '</a>',
        h($loan['ends_at']), h($loan['returned_at'] ?? '—'),
        $loan['overdue'] ? statusLabel('OVERDUE_LOAN') : ($loan['return_condition'] ? statusLabel($loan['return_condition']) : statusLabel('Borrowed')),
    ], array_slice($loans, 0, 20)));
pager($page, [], $p, count($loans) > 20);
?>
</section>
