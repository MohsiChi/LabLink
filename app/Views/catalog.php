<?php
use LabLink\Catalog\Catalog;

$catalog = new Catalog($db);
$q = textValue(inputValue('q', $_GET), 120, false);
$category = positiveId($_GET['category'] ?? null);
$location = positiveId($_GET['location'] ?? null);
$start = inputValue('start', $_GET);
$end = inputValue('end', $_GET);
$slot = ($start !== '' || $end !== '') ? Catalog::interval($start, $end) : null;
$p = pageNumber($_GET);
$models = $catalog->models($q, $category, $location, $slot, ($p - 1) * 20);
intro('Browse resources', '浏览资源', 'Search by name, category or pickup location. Set both times to find available units.', '按名称、分类或领取点查询。填写起止时间可筛选时段内可约的实物。');
?>
<form class="surface form" method="get" action="index.php">
<?= getField($page) ?>
<div class="form-grid">
<label><?= tr('Search', '搜索') ?><input type="search" name="q" maxlength="120" value="<?= h($q) ?>"></label>
<label><?= tr('Category', '分类') ?><select name="category"><?= placeholderOption('All categories', '全部分类') ?><?= choices($catalog->categories(), 'category_id', 'category_name', $category) ?></select></label>
<label><?= tr('Pickup location', '领取点') ?><select name="location"><?= placeholderOption('All locations', '全部领取点') ?><?= choices($catalog->locations(), 'location_id', 'location_name', $location) ?></select></label>
<div></div>
<label><?= tr('Start time', '开始时间') ?><input name="start" type="datetime-local" value="<?= h($start) ?>"></label>
<label><?= tr('End time', '结束时间') ?><input name="end" type="datetime-local" value="<?= h($end) ?>"></label>
</div>
<p class="after-form"><?= tr('Times shown in campus time (UTC+8).', '时间均为校园时间（UTC+8）。') ?></p>
<div class="actions"><button class="btn"><?= tr('Search', '搜索') ?></button><?= linkTo($page, 'Clear filters', '清除筛选', [], 'btn secondary') ?></div>
</form>
<section class="surface">
<?php
$params = ['location' => $location, 'start' => $start, 'end' => $end];
$rows = array_map(static fn(array $m): array => [
    '<a href="' . h(url('model-detail', ['id' => $m['model_id']] + $params)) . '">' . h($m['brand'] . ' ' . $m['model_name']) . '</a>',
    h($m['category_name']), h($m['units']),
], array_slice($models, 0, 20));
gridTable([['Resource', '资源'], ['Category', '分类'], $slot ? ['Available units', '可约实物'] : ['Units in catalogue', '在册实物']], $rows);
pager($page, $params + ['q' => $q, 'category' => $category], $p, count($models) > 20);
?>
</section>
