<?php
use LabLink\Catalog\Catalog;
use LabLink\Circulation\StaffData;
use LabLink\Http\RuleViolation;

$data = new StaffData($db);
$category = positiveId($_GET['category'] ?? null);
$from = dateValue(inputValue('from', $_GET)) ?? (new DateTimeImmutable('-1 year'))->format('Y-m-d');
$to = dateValue(inputValue('to', $_GET)) ?? (new DateTimeImmutable())->format('Y-m-d');
if ($from > $to) {
    throw new RuleViolation('The end date must be on or after the start date.', '结束日期须在起始日期当天或之后。');
}
$rank = $data->checkoutTotals($from, $to, $category);
$overdue = $data->overdue($category);
$backlog = $data->backlog($category);
intro($title, $titleZh, 'Choose a date range for checkouts. Overdue loans and maintenance show the current backlog.',
    '选择日期范围统计领用次数。逾期和维修报表显示当前未处理记录。');
?>
<form class="surface form" method="get" action="index.php">
<?= getField($page) ?>
<div class="form-grid">
<label><?= tr('From', '起始日期') ?><input type="date" name="from" value="<?= h($from) ?>"></label>
<label><?= tr('To', '结束日期') ?><input type="date" name="to" value="<?= h($to) ?>"></label>
<label><?= tr('Category', '分类') ?><select name="category"><?= placeholderOption('All categories', '全部分类') ?><?= choices((new Catalog($db))->categories(), 'category_id', 'category_name', $category) ?></select></label>
</div>
<div class="actions"><button class="btn"><?= tr('Run report', '生成报表') ?></button></div>
</form>
<section class="surface">
<h2><?= tr('Checkouts by model', '按型号统计领用') ?></h2>
<?php gridTable([['Model', '型号'], ['Units issued', '领用件次']],
    array_map(static fn(array $row): array => [h($row['brand'] . ' ' . $row['model_name']), h($row['total'])], $rank)); ?>
</section>
<section class="surface">
<h2><?= tr('Overdue units', '逾期实物') ?></h2>
<?php gridTable([['Asset tag', '资产标签'], ['Borrower', '借用人'], ['Due', '应还时间'], ['Action', '操作']],
    array_map(static fn(array $row): array => [h($row['asset_tag']), h($row['account']), h($row['ends_at']),
        linkTo('admin-circulation', 'Issue & return', '领用与归还', ['id' => $row['reservation_id']])], $overdue)); ?>
</section>
<section class="surface">
<h2><?= tr('Maintenance backlog', '未结维修') ?></h2>
<?php gridTable([['Asset tag', '资产标签'], ['Opened', '开单时间'], ['Reason', '原因']],
    array_map(static fn(array $row): array => [
        '<a href="' . h(url('admin-maintenance', ['id' => $row['ticket_id']])) . '">' . h($row['asset_tag']) . '</a>',
        h($row['opened_at']), h($row['reason'])], $backlog)); ?>
</section>
