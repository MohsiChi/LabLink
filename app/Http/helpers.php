<?php
declare(strict_types=1);

use LabLink\Http\RuleViolation;
use LabLink\Infrastructure\Database;

function h(string|int|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function tr(string $text, string $zh): string
{
    return '<span data-zh="' . h($zh) . '">' . h($text) . '</span>';
}

function url(string $page, array $query = []): string
{
    return 'index.php?' . http_build_query(['page' => $page] + $query);
}

function linkTo(string $page, string $text, string $zh, array $params = [], string $class = ''): string
{
    return '<a href="' . h(url($page, $params)) . '" class="' . h($class) . '">' . tr($text, $zh) . '</a>';
}

function inputValue(string $key, array $source): string
{
    return is_string($source[$key] ?? null) ? $source[$key] : '';
}

function positiveId(mixed $raw): int
{
    return filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]) ?: 0;
}

function idList(mixed $raw): array
{
    return is_array($raw) ? array_values($raw) : [];
}

function textValue(string $value, int $maximum, bool $required = true): string
{
    $value = trim($value);
    if (($required && $value === '') || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $maximum) {
        throw new RuleViolation('Check the required fields and their length.', '请检查必填项和输入长度。');
    }
    return $value;
}

function dateValue(string $value): ?string
{
    if ($value === '') {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value || $value < '1000-01-01' || $value > '9999-12-30') {
        throw new RuleViolation('Enter a valid date.', '请输入有效日期。');
    }
    return $value;
}

function csrf(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function postFields(string $action = ''): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf()) . '">' .
        ($action === '' ? '' : '<input type="hidden" name="action" value="' . h($action) . '">');
}

function getField(string $page): string
{
    return '<input type="hidden" name="page" value="' . h($page) . '">';
}

function redirect(string $page, array $query = []): never
{
    header('Location: ' . url($page, $query), true, 303);
    exit;
}

function flash(string $en, string $zh, ?Database $db = null): void
{
    $_SESSION['flash'] = [$en, $zh, $db ? timing($db) : null];
}

function timing(Database $db): array
{
    $ms = number_format($db->milliseconds, 2, '.', '');
    return ["Database time: {$ms} ms ({$db->queries} queries)", "数据库耗时 {$ms} 毫秒（{$db->queries} 次查询）"];
}

function homeFor(array $actor): string
{
    return $actor['role'] === 'STAFF' ? 'admin-dashboard' : 'my-reservations';
}

function requireRecord(?array $record): array
{
    return $record ?? throw new RuleViolation('The requested record was not found.', '未找到该记录。', 404);
}

function reservationMessage(\LabLink\Reservations\ReservationError $error, ?Database $db = null): array
{
    $message = match ($error->getMessage()) {
        'INVALID_ASSETS' => ['Select one to three distinct physical units.', '请选择 1–3 件不同的实物。'],
        'INVALID_TIME' => ['Booking intervals may start within 30 days and last up to 72 hours.',
            '预约须在当前时间至未来 30 天内开始，时长不得超过 72 小时。'],
        'INVALID_PURPOSE' => ['Enter a purpose of at most 255 characters.', '请填写用途，最长 255 字。'],
        'ASSET_CONFLICT', 'ASSET_BROKEN', 'ASSET_MAINTENANCE', 'OVERDUE_LOAN' => displayStatus($error->getMessage()),
        'ASSET_RETIRED' => ['A selected unit has been retired.', '所选实物中有已退役的设备。'],
        'ASSET_NOT_FOUND' => ['A selected unit no longer exists.', '所选实物中有设备已不存在。'],
        'STUDENT_REQUIRED' => ['An active student account is required.', '请使用启用的学生账号。'],
        'IDEMPOTENCY_MISMATCH', 'INVALID_REQUEST_KEY' =>
            ['Start a new reservation to change a submitted request.', '如需修改已提交的请求，请新建预约。'],
        default => ['The unit is busy. Try again shortly.', '该实物正由其他操作处理，请稍后重试。'],
    };
    if ($error->assetId !== null && $db) {
        $unit = $db->row('SELECT asset_tag FROM assets WHERE asset_id = ?', [$error->assetId]);
        if ($unit) {
            return [$unit['asset_tag'] . ' · ' . $message[0], $unit['asset_tag'] . ' · ' . $message[1]];
        }
    }
    return $message;
}

function displayStatus(string $code): array
{
    return match ($code) {
        'CONFIRMED' => ['Confirmed', '已确认'],
        'CANCELLED' => ['Cancelled', '已取消'],
        'IN_USE' => ['In use', '借用中'],
        'COMPLETED' => ['Completed', '已完成'],
        'Idle' => ['Idle', '空闲'],
        'Borrowed' => ['Borrowed', '已借出'],
        'Maintenance', 'ASSET_MAINTENANCE' => ['Maintenance', '维修中'],
        'Broken', 'ASSET_BROKEN' => ['Damaged', '已损坏'],
        'Retired', 'RETIRED' => ['Retired', '已退役'],
        'RESTORED' => ['Restored', '已修复'],
        'OPEN' => ['Open', '未结'],
        'CLOSED' => ['Closed', '已结'],
        'OK' => ['Good condition', '完好'],
        'DAMAGED' => ['Damaged', '受损'],
        'CREATED' => ['Reservation confirmed', '预约已确认'],
        'CHECKED_OUT' => ['Reservation issued', '已整单领用'],
        'RETURNED' => ['Unit returned', '实物已归还'],
        'OVERDUE_LOAN' => ['Overdue loan', '逾期未还'],
        'ASSET_CONFLICT' => ['Reserved for this slot', '该时段已被预约'],
        'AVAILABLE' => ['Available', '可预约'],
        default => [$code, $code],
    };
}

function statusLabel(string $code): string
{
    return tr(...displayStatus($code));
}

function statusOptions(array $codes, string $current): string
{
    $html = '';
    foreach ($codes as $code) {
        [$en, $zh] = displayStatus($code);
        $html .= '<option value="' . h($code) . '" data-zh="' . h($zh) . '"' .
            ($code === $current ? ' selected' : '') . '>' . h($en) . '</option>';
    }
    return $html;
}

function choices(array $rows, string $id, string $label, int $selected): string
{
    $html = '';
    foreach ($rows as $row) {
        $html .= '<option value="' . h($row[$id]) . '"' . ((int) $row[$id] === $selected ? ' selected' : '') .
            '>' . h($row[$label]) . '</option>';
    }
    return $html;
}

function placeholderOption(string $en, string $zh): string
{
    return '<option value="" data-zh="' . h($zh) . '">' . h($en) . '</option>';
}

function intro(string $en, string $zh, string $description = '', string $translation = ''): void
{
    echo '<header class="page-intro"><h1>', tr($en, $zh), '</h1>';
    if ($description !== '') {
        echo '<p>', tr($description, $translation), '</p>';
    }
    echo '</header>';
}

function gridTable(array $columns, array $rows, string $name = 'Results'): void
{
    if (!$rows) {
        echo '<div class="empty">', tr('No matching records.', '没有匹配的记录。'), '</div>';
        return;
    }
    echo '<div class="table-wrap" role="region" tabindex="0" aria-label="', h($name), '"><table><thead><tr>';
    foreach ($columns as $heading) {
        echo '<th scope="col">', tr(...$heading), '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr>';
        foreach ($row as $cell) {
            echo '<td>', $cell, '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

function pager(string $page, array $params, int $current, bool $hasNext): void
{
    if ($current === 1 && !$hasNext) {
        return;
    }
    unset($params['p']);
    echo '<nav class="actions" aria-label="Pagination">';
    if ($current > 1) {
        echo linkTo($page, 'Previous page', '上一页', $params + ['p' => $current - 1], 'btn secondary');
    }
    if ($hasNext) {
        echo linkTo($page, 'Next page', '下一页', $params + ['p' => $current + 1], 'btn secondary');
    }
    echo '</nav>';
}

function pageNumber(array $query): int
{
    return min(10000, max(1, positiveId($query['p'] ?? null)));
}
