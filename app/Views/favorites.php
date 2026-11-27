<?php
use LabLink\Catalog\Catalog;

$p = pageNumber($_GET);
$saved = (new Catalog($db))->saved($actor['user_id'], ($p - 1) * 20);
intro($title, $titleZh);
?>
<section class="surface">
<?php gridTable([['Resource', '资源'], ['Saved at', '收藏时间'], ['Action', '操作']],
    array_map(static fn(array $model): array => [
        '<a href="' . h(url('model-detail', ['id' => $model['model_id']])) . '">' . h($model['brand'] . ' ' . $model['model_name']) . '</a>',
        h($model['created_at']),
        '<form method="post" action="' . h(url('favorites')) . '">' . postFields('unsave') .
        '<input type="hidden" name="model_id" value="' . h($model['model_id']) . '"><button class="btn secondary">' .
        tr('Remove', '取消收藏') . '</button></form>',
    ], array_slice($saved, 0, 20)));
pager($page, [], $p, count($saved) > 20);
?>
</section>
<div class="actions"><?= linkTo('catalog', 'Browse catalogue', '浏览资源目录', [], 'btn secondary') ?></div>
