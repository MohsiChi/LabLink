<?php
declare(strict_types=1);

use LabLink\Catalog\Catalog;
use LabLink\Circulation\Operations;
use LabLink\Circulation\StaffData;
use LabLink\Http\RuleViolation;
use LabLink\Reservations\Reservations;

$action = inputValue('action', $_POST);
$userId = (int) ($actor['user_id'] ?? 0);
$input = static fn(string $key): string => inputValue($key, $_POST);
$ops = new Operations($db);

switch ($page . ':' . $action) {
    case 'model-detail:select':
        if (($actor['role'] ?? null) !== 'STUDENT') {
            throw new RuleViolation('Sign in as a student to select units.', '请以学生身份登录后选择实物。', 403);
        }
        $model = positiveId($_GET['id'] ?? null);
        $catalog = new Catalog($db);
        $raw = idList($_POST['asset_ids'] ?? null);
        $ids = array_map('positiveId', $raw);
        if (!$ids || count($ids) > 3 || count($ids) !== count(array_unique($ids)) || in_array(0, $ids, true)) {
            throw new RuleViolation('Select one to three distinct units.', '请选择 1–3 件不同的实物。');
        }
        $units = $catalog->selectedUnits($ids);
        foreach ($units as $unit) {
            if ($unit['model_id'] !== $model || $unit['retired_at'] !== null) {
                throw new RuleViolation('Select listed units from this resource.', '请从当前资源的在册列表中选择实物。');
            }
        }
        if (count($units) !== count($ids)) {
            requireRecord(null);
        }
        $combined = array_values(array_unique([...($_SESSION['selection'] ?? []), ...$ids]));
        if (count($combined) > 3) {
            throw new RuleViolation('A reservation can contain up to three units. Review the current selection first.',
                '一笔预约最多包含三件实物，请先检查当前选择。');
        }
        Catalog::interval($input('start'), $input('end'));
        $_SESSION['selection'] = $combined;
        $_SESSION['slot'] = [$input('start'), $input('end')];
        redirect('reservation-create');

    case 'model-detail:save':
    case 'model-detail:unsave':
    case 'favorites:unsave':
        if (($actor['role'] ?? null) !== 'STUDENT') {
            throw new RuleViolation('A student account is required to save resources.', '收藏功能仅供学生账号使用。', 403);
        }
        $catalog = new Catalog($db);
        $model = positiveId($_POST['model_id'] ?? null);
        requireRecord($catalog->model($model));
        $catalog->favorite($userId, $model, $action === 'save');
        flash(...($action === 'save' ? ['Resource saved.', '已收藏资源。', $db] : ['Resource removed.', '已取消收藏。', $db]));
        redirect($page, $page === 'model-detail' ? ['id' => $model, 'start' => $input('start'), 'end' => $input('end'),
            'location' => positiveId($_POST['location'] ?? null)] : []);

    case 'reservation-create:clear':
        unset($_SESSION['selection'], $_SESSION['slot']);
        redirect('reservation-create');

    case 'reservation-create:reserve':
        $request = new Reservations($db);
        $result = $request->reserve($userId, idList($_POST['asset_ids'] ?? null), $input('start'), $input('end'),
            $input('purpose'), $input('request_key'));
        unset($_SESSION['selection'], $_SESSION['slot']);
        flash('Reservation confirmed.', '预约已确认。', $db);
        redirect('reservation-detail', ['id' => $result['reservation_id']]);

    case 'reservation-detail:cancel':
        $id = positiveId($_GET['id'] ?? null);
        $ops->cancel($id, $userId);
        flash('Reservation cancelled. The slot has been released.', '预约已取消，时段已释放。', $db);
        redirect('reservation-detail', ['id' => $id]);

    case 'admin-circulation:checkout':
        $id = positiveId($_GET['id'] ?? null);
        $tags = preg_split('/[\s,]+/', trim($input('tags')), -1, PREG_SPLIT_NO_EMPTY);
        $ops->checkout($id, $userId, trim($input('verified_account')), $tags);
        flash('Checkout recorded for all reserved units.', '已登记整单领取。', $db);
        redirect($page, ['id' => $id]);

    case 'admin-circulation:return':
        $id = positiveId($_GET['id'] ?? null);
        $condition = $input('condition');
        $reason = $condition === 'DAMAGED' ? textValue($input('reason'), 500) : '';
        $ops->returnUnit($id, positiveId($_POST['loan_id'] ?? null), $userId, $condition, $reason);
        flash('Return recorded.', '已登记归还。', $db);
        redirect($page, ['id' => $id]);

    case 'admin-maintenance:open':
        $data = new StaffData($db);
        $asset = requireRecord($data->assetByTag(textValue($input('asset_tag'), 60)));
        $id = $ops->openTicket($asset['asset_id'], $userId, textValue($input('reason'), 500));
        flash('Maintenance ticket opened.', '已开维修工单。', $db);
        redirect($page, ['id' => $id]);

    case 'admin-maintenance:start':
        $id = positiveId($_GET['id'] ?? null);
        $ops->startRepair($id, $userId);
        flash('Repair started.', '已开始维修。', $db);
        redirect($page, ['id' => $id]);

    case 'admin-maintenance:close':
        $id = positiveId($_GET['id'] ?? null);
        $ops->closeTicket($id, $userId, $input('outcome'), textValue($input('resolution'), 500));
        flash('Ticket closed.', '维修工单已结案。', $db);
        redirect($page, ['id' => $id]);

    case 'admin-assets:add-category':
        $db->run('INSERT INTO categories (category_name) VALUES (?)', [textValue($input('category_name'), 80)]);
        flash('Category added.', '已新增分类。', $db);
        redirect($page, ['view' => 'add-model']);

    case 'admin-assets:add-location':
        $db->run('INSERT INTO locations (location_name) VALUES (?)', [textValue($input('location_name'), 120)]);
        flash('Pickup location added.', '已新增领取点。', $db);
        redirect($page, ['view' => 'add-unit']);

    case 'admin-assets:add-model':
        $description = textValue($input('description'), 1500, false);
        $db->run('INSERT INTO equipment_models (category_id, brand, model_name, description) VALUES (?, ?, ?, ?)',
            [positiveId($_POST['category'] ?? null), textValue($input('brand'), 80), textValue($input('model_name'), 120),
                $description === '' ? null : $description]);
        flash('Model added.', '已新增型号。', $db);
        redirect($page, ['view' => 'add-unit']);

    case 'admin-assets:add-unit':
        $tag = textValue($input('asset_tag'), 60);
        if (!preg_match('/\A[A-Za-z0-9_.-]+\z/', $tag)) {
            throw new RuleViolation('Use letters, digits, dots, underscores or hyphens for the asset tag.',
                '资产标签使用英文字母、数字、点、下划线或连字符。');
        }
        $db->run('INSERT INTO assets (asset_tag, model_id, location_id, purchased_on) VALUES (?, ?, ?, ?)',
            [$tag, positiveId($_POST['model'] ?? null), positiveId($_POST['location'] ?? null), dateValue($input('purchased_on'))]);
        flash('Unit added.', '已新增实物。', $db);
        redirect($page, ['q' => $tag]);

    case 'admin-assets:move':
        $ops->move(positiveId($_POST['asset_id'] ?? null), $userId, positiveId($_POST['location'] ?? null));
        flash('Pickup location updated.', '领取点已更新。', $db);
        redirect($page, ['q' => $input('tag')]);

    case 'admin-assets:retire':
        $ops->retire(positiveId($_POST['asset_id'] ?? null), $userId);
        flash('Unit retired. Its history is retained.', '实物已退役，历史记录已保留。', $db);
        redirect($page, ['q' => $input('tag')]);
}
