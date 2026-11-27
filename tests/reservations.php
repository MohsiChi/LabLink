<?php
declare(strict_types=1);

use LabLink\Reservations\ReservationError;
use LabLink\Reservations\Reservations;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function emit(array $row): void
{
    echo json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), PHP_EOL;
    fflush(STDOUT);
}

function connectForTest(): PDO
{
    $dsn = getenv('LABLINK_TEST_DSN');
    check($dsn !== false && $dsn !== '', 'Start the isolated instance with tests/concurrency.py.');
    $db = new PDO($dsn, getenv('LABLINK_TEST_USER'), getenv('LABLINK_TEST_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->exec("SET time_zone = '+08:00'");
    return $db;
}

function submit(PDO $db, array $request): array
{
    $file = __DIR__ . '/../app/Reservations/Reservations.php';
    check(is_file($file), 'F03 cannot create a reservation yet: the reservation service is missing.');
    require_once $file;
    $clock = new DateTimeZone('Asia/Hong_Kong');
    $start = new DateTimeImmutable('now', $clock);
    $timer = hrtime(true);
    try {
        $booking = (new Reservations($db))->reserve(
            $request['actor_id'], $request['asset_ids'], $request['starts_at'],
            $request['ends_at'], $request['purpose'], $request['request_key']
        );
        $response = [
            'result' => $booking['replayed'] ? 'REPLAYED' : 'CREATED',
            'code' => $booking['replayed'] ? 200 : 201,
            'reservation_no' => $booking['reservation_no'],
            'reservation_id' => $booking['reservation_id'],
        ];
    } catch (ReservationError $e) {
        $response = ['result' => $e->getMessage(), 'code' => $e->getCode(), 'asset_id' => $e->assetId];
    }
    return $response + [
        'request_key' => $request['request_key'],
        'started_at' => $start->format('Y-m-d\TH:i:s.uP'),
        'finished_at' => (new DateTimeImmutable('now', $clock))->format('Y-m-d\TH:i:s.uP'),
        'elapsed_ms' => round((hrtime(true) - $timer) / 1e6, 3),
    ];
}

function serialChecks(PDO $db): void
{
    $date = new DateTimeImmutable($db->query('SELECT CURRENT_DATE')->fetchColumn(), new DateTimeZone('Asia/Hong_Kong'));
    $slot = $date->modify('+14 days')->setTime(10, 0);
    $format = 'Y-m-d H:i:s';
    $base = [
        'actor_id' => 1, 'asset_ids' => [1], 'starts_at' => $slot->format($format),
        'ends_at' => $slot->modify('+1 hour')->format($format), 'purpose' => 'Field recording',
    ];
    $cases = [];
    $expect = function (string $key, array $changes, string $result) use ($db, $base, &$cases): array {
        $observed = submit($db, $changes + ['request_key' => 'serial-' . $key] + $base);
        check($observed['result'] === $result, "$key expected $result, got {$observed['result']}");
        $cases[$key] = $observed['result'];
        return $observed;
    };

    $triple = $expect('three', ['asset_ids' => [3, 1, 2]], 'CREATED');
    $replay = $expect('three-reordered', ['request_key' => 'serial-three', 'asset_ids' => [2, 3, 1]], 'REPLAYED');
    check($triple['reservation_no'] === $replay['reservation_no'], 'Reordering an asset set changed the booking.');
    $rows = $db->prepare('SELECT asset_id FROM reservation_items WHERE reservation_id = ? ORDER BY asset_id');
    $rows->execute([$triple['reservation_id']]);
    check(array_map('intval', $rows->fetchAll(PDO::FETCH_COLUMN)) === [1, 2, 3], 'Wrong three-item booking.');
    $expect('reused-key-73h', ['request_key' => 'serial-three', 'asset_ids' => [1, 2, 3],
        'ends_at' => $slot->modify('+73 hours')->format($format)], 'IDEMPOTENCY_MISMATCH');

    foreach (['empty' => [], 'four' => [1, 2, 3, 4], 'duplicate' => [1, 1], 'zero' => [0]] as $name => $ids) {
        $expect($name, ['asset_ids' => $ids], 'INVALID_ASSETS');
    }
    $expect('missing-asset', ['asset_ids' => [99999]], 'ASSET_NOT_FOUND');
    $expect('zero-time', ['ends_at' => $base['starts_at']], 'INVALID_TIME');
    $expect('over-72h', ['ends_at' => $slot->modify('+72 hours 1 second')->format($format)], 'INVALID_TIME');
    $expect('bad-date', ['starts_at' => '2026-02-30 12:00'], 'INVALID_TIME');
    $expect('in-the-past', ['starts_at' => $date->modify('-1 hour')->format($format),
        'ends_at' => $date->format($format)], 'INVALID_TIME');
    $expect('over-30-days', ['starts_at' => $slot->modify('+20 days')->format($format),
        'ends_at' => $slot->modify('+20 days 1 hour')->format($format)], 'INVALID_TIME');
    $expect('exactly-72h', ['asset_ids' => [4], 'ends_at' => $slot->modify('+72 hours')->format($format)], 'CREATED');
    $expect('staff', ['actor_id' => 3], 'STUDENT_REQUIRED');
    $expect('disabled', ['actor_id' => 4], 'STUDENT_REQUIRED');
    $expect('empty-purpose', ['purpose' => '  '], 'INVALID_PURPOSE');

    $now = $date->setTime(8, 0, 45);
    $db->exec('SET timestamp = ' . $now->getTimestamp());
    try {
        $expect('current-minute', ['starts_at' => $now->setTime(8, 0)->format($format),
            'ends_at' => $now->modify('+20 minutes')->format($format)], 'CREATED');
        $limit = $now->modify('+30 days');
        $expect('exactly-30-days', ['starts_at' => $limit->format($format),
            'ends_at' => $limit->modify('+1 hour')->format($format)], 'CREATED');
    } finally {
        $db->exec('SET timestamp = DEFAULT');
    }

    // A delayed retry of an existing success still returns its number after its interval.
    $db->exec('SET timestamp = ' . $slot->modify('+2 days')->getTimestamp());
    try {
        $late = $expect('late-replay', ['request_key' => 'serial-three', 'asset_ids' => [1, 2, 3]], 'REPLAYED');
        check($late['reservation_no'] === $triple['reservation_no'], 'Delayed retry changed the booking number.');
    } finally {
        $db->exec('SET timestamp = DEFAULT');
    }

    // This table exists only on this connection. Fail the last INSERT after the real header/items were written.
    $db->exec("CREATE TEMPORARY TABLE reservation_events (
        reservation_id INT UNSIGNED, actor_id INT UNSIGNED, occurred_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        event_type VARCHAR(32) CHECK (event_type <> 'CREATED'), note TEXT
    ) ENGINE=InnoDB");
    $failure = ['request_key' => 'serial-event-failure', 'asset_ids' => [1, 2],
        'starts_at' => $slot->modify('+6 hours')->format($format),
        'ends_at' => $slot->modify('+7 hours')->format($format)] + $base;
    $countsSql = 'SELECT (SELECT COUNT(*) FROM reservations), (SELECT COUNT(*) FROM reservation_items)';
    $before = $db->query($countsSql)->fetch(PDO::FETCH_NUM);
    try {
        submit($db, $failure);
        throw new RuntimeException('The simulated event write should fail.');
    } catch (PDOException $e) {
        check((int) ($e->errorInfo[1] ?? 0) === 4025, 'Expected the test event CHECK violation.');
    } finally {
        $db->exec('DROP TEMPORARY TABLE reservation_events');
    }
    check(!$db->inTransaction() && $db->query($countsSql)->fetch(PDO::FETCH_NUM) === $before,
        'Failed event left a partial booking or transaction.');
    $cases['failed-event-write'] = 'ROLLED_BACK';
    $expect('retry-after-write-failure', $failure, 'CREATED');

    $db->exec("INSERT INTO assets (asset_id, asset_tag, model_id, location_id, retired_at)
        VALUES (5, 'QA-REPAIR', 1, 1, NULL), (6, 'QA-RETIRED', 1, 1, CURRENT_TIMESTAMP)");
    $db->exec("INSERT INTO maintenance_tickets (asset_id, opened_by, reason) VALUES (5, 3, 'Lens inspection')");
    $expect('open-ticket', ['asset_ids' => [5]], 'ASSET_MAINTENANCE');
    $expect('retired', ['asset_ids' => [6]], 'ASSET_RETIRED');

    // Move just this session's clock into the three-item reservation and return the first item early.
    $db->exec('SET timestamp = ' . $slot->modify('+10 minutes')->getTimestamp());
    try {
        $markInUse = $db->prepare("UPDATE reservations SET status = 'IN_USE' WHERE reservation_id = ?");
        $markInUse->execute([$triple['reservation_id']]);
        $checkout = $db->prepare('INSERT INTO loans (reservation_item_id, checked_out_at, checkout_by)
            SELECT item_id, ?, 3 FROM reservation_items WHERE reservation_id = ?');
        $checkout->execute([$base['starts_at'], $triple['reservation_id']]);
        $return = $db->prepare("UPDATE loans l JOIN reservation_items i ON i.item_id = l.reservation_item_id
            SET l.returned_at = CURRENT_TIMESTAMP, l.return_by = 3, l.return_condition = 'OK'
            WHERE i.reservation_id = ? AND i.asset_id = 1");
        $return->execute([$triple['reservation_id']]);
        $within = ['starts_at' => $slot->modify('+15 minutes')->format($format),
            'ends_at' => $slot->modify('+45 minutes')->format($format)];
        $expect('returned-item', ['asset_ids' => [1]] + $within, 'CREATED');
        $expect('unreturned-item', ['asset_ids' => [2]] + $within, 'ASSET_CONFLICT');
        $expect('borrowed-next-slot', ['asset_ids' => [2], 'starts_at' => $base['ends_at'],
            'ends_at' => $slot->modify('+2 hours')->format($format)], 'CREATED');
        check($db->query('SELECT asset_status FROM assets WHERE asset_id = 2')->fetchColumn() === 'Borrowed',
            'A future reservation changed the current loan status.');

        $db->beginTransaction();
        $db->exec("INSERT INTO maintenance_tickets (asset_id, opened_by, reason) VALUES (2, 3, 'Cracked casing')");
        $damaged = $db->prepare("UPDATE loans l JOIN reservation_items i ON i.item_id = l.reservation_item_id
            SET l.returned_at = CURRENT_TIMESTAMP, l.return_by = 3, l.return_condition = 'DAMAGED', l.damage_ticket_id = ?
            WHERE i.reservation_id = ? AND i.asset_id = 2");
        $damaged->execute([$db->lastInsertId(), $triple['reservation_id']]);
        $db->commit();
        $tomorrow = ['asset_ids' => [2], 'starts_at' => $slot->modify('+1 day')->format($format),
            'ends_at' => $slot->modify('+1 day 1 hour')->format($format)];
        $expect('damaged-return', $tomorrow, 'ASSET_BROKEN');
        $db->exec("UPDATE assets SET asset_status = 'Maintenance' WHERE asset_id = 2");
        $expect('repair-started', $tomorrow, 'ASSET_MAINTENANCE');
        $db->exec("UPDATE maintenance_tickets SET closed_at = CURRENT_TIMESTAMP, closed_by = 3,
            close_outcome = 'RESTORED', resolution = 'Replaced casing' WHERE open_asset_id = 2");
        $expect('repair-finished', $tomorrow, 'CREATED');

        $db->exec('SET timestamp = ' . $slot->modify('+2 hours')->getTimestamp());
        $expect('overdue', ['asset_ids' => [3], 'starts_at' => $slot->modify('+1 day')->format($format),
            'ends_at' => $slot->modify('+1 day 1 hour')->format($format)], 'OVERDUE_LOAN');
    } finally {
        $db->exec('SET timestamp = DEFAULT');
    }
    // Prepare cancelled and completed histories directly to test the F03 availability query.
    $historyStart = $slot->modify('+4 days');
    $history = ['starts_at' => $historyStart->format($format),
        'ends_at' => $historyStart->modify('+1 hour')->format($format)];
    $cancelled = $expect('history-fixture', $history, 'CREATED');
    $changeStatus = $db->prepare('UPDATE reservations SET status = ? WHERE reservation_id = ?');
    $changeStatus->execute(['CANCELLED', $cancelled['reservation_id']]);
    $finished = $expect('cancelled-released', $history, 'CREATED');
    $db->exec('SET timestamp = ' . $historyStart->modify('+15 minutes')->getTimestamp());
    try {
        $changeStatus->execute(['IN_USE', $finished['reservation_id']]);
        $loan = $db->prepare("INSERT INTO loans
            (reservation_item_id, checked_out_at, returned_at, checkout_by, return_by, return_condition)
            SELECT item_id, ?, CURRENT_TIMESTAMP, 3, 3, 'OK' FROM reservation_items WHERE reservation_id = ?");
        $loan->execute([$history['starts_at'], $finished['reservation_id']]);
        $changeStatus->execute(['COMPLETED', $finished['reservation_id']]);
        $expect('completed-released', ['starts_at' => $historyStart->modify('+20 minutes')->format($format),
            'ends_at' => $history['ends_at']], 'CREATED');
    } finally {
        $db->exec('SET timestamp = DEFAULT');
    }
    emit(['serial_cases' => $cases, 'passed' => count($cases)]);
}

try {
    $db = connectForTest();
    $mode = $argv[1] ?? '';
    if ($mode === '--worker' || $mode === '--gate') {
        $cid = (int) $db->query('SELECT CONNECTION_ID()')->fetchColumn();
        if ($mode === '--gate') {
            // The service locks its assets, then checks the active student under a shared row lock.
            $db->beginTransaction();
            $db->query('SELECT user_id FROM users WHERE user_id = 1 FOR UPDATE')->fetchColumn();
        }
        emit(['ready' => true, 'connection_id' => $cid]);
        $line = fgets(STDIN);
        check($line !== false, 'Coordinator disconnected before releasing the worker.');
        if ($mode === '--gate') {
            $db->commit();
        } else {
            $request = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            emit(['connection_id' => $cid] + submit($db, $request));
        }
    } else {
        check($mode === '', 'Unknown test mode.');
        serialChecks($db);
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
