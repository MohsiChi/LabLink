<?php
declare(strict_types=1);

use LabLink\Catalog\Catalog;
use LabLink\Circulation\StaffData;
use LabLink\Infrastructure\Database;
use LabLink\Reservations\Queries;

require __DIR__ . '/../app/bootstrap.php';

$db = Database::connect();

function elapsed(callable $operation): float
{
    $begin = hrtime(true);
    $operation();
    return (hrtime(true) - $begin) / 1e6;
}

function distribution(array $samples): array
{
    sort($samples, SORT_NUMERIC);
    $count = count($samples);
    return [
        'samples_ms' => array_map(static fn(float $ms): float => round($ms, 3), $samples),
        'median_ms' => round(($samples[intdiv($count - 1, 2)] + $samples[intdiv($count, 2)]) / 2, 3),
        'p95_ms' => round($samples[(int) ceil($count * .95) - 1], 3),
        'max_ms' => round(max($samples), 3),
    ];
}

function booking(Database $db): int
{
    $db->run("INSERT INTO reservations (reservation_no,user_id,starts_at,ends_at,request_key,purpose)
        VALUES ('BENCHMARK-BOOKING',1,NOW(),NOW()+INTERVAL 1 HOUR,'benchmark-booking','Timing sample')");
    return (int) $db->lastInsertId();
}

$cases = [
    'users' => ['user_id', "INSERT INTO users (account,password_hash) VALUES ('benchmark-user','!')"],
    'categories' => ['category_id', "INSERT INTO categories (category_name) VALUES ('Benchmark Category')"],
    'locations' => ['location_id', "INSERT INTO locations (location_name) VALUES ('Benchmark Location')"],
    'equipment_models' => ['model_id', "INSERT INTO equipment_models (category_id,brand,model_name)
        VALUES (1,'Benchmark','Model')"],
    'assets' => ['asset_id', "INSERT INTO assets (asset_tag,model_id,location_id) VALUES ('BENCHMARK-UNIT',1,1)"],
    'reservations' => ['reservation_id', "INSERT INTO reservations
        (reservation_no,user_id,starts_at,ends_at,request_key,purpose)
        VALUES ('BENCHMARK',1,NOW(),NOW()+INTERVAL 1 HOUR,'benchmark','Timing sample')"],
    'reservation_items' => ['item_id', 'INSERT INTO reservation_items (reservation_id,asset_id) VALUES (?,1)',
        static fn(Database $db): array => [booking($db)]],
    'loans' => ['loan_id', 'INSERT INTO loans (reservation_item_id,checked_out_at,checkout_by) VALUES (?,NOW(),2)',
        static function (Database $db): array {
            $db->run('INSERT INTO reservation_items (reservation_id,asset_id) VALUES (?,1)', [booking($db)]);
            return [(int) $db->lastInsertId()];
        }, true],
    'maintenance_tickets' => ['ticket_id', "INSERT INTO maintenance_tickets (asset_id,opened_by,reason)
        VALUES (6,2,'Timing sample')", null, true],
    'favorites' => ['user_id = 1 AND model_id', 'INSERT INTO favorites (user_id, model_id) VALUES (1,1)'],
    'reservation_events' => ['event_id', "INSERT INTO reservation_events (reservation_id,actor_id,event_type,note)
        VALUES (1,1,'BENCHMARK','Timing sample')"],
];

$tables = [];
foreach ($cases as $table => $case) {
    [$key, $insert] = $case;
    $samples = ['insert' => [], 'search' => [], 'delete' => []];
    for ($run = -2; $run < 10; ++$run) {
        $db->beginTransaction();
        try {
            $params = isset($case[2]) ? $case[2]($db) : [];
            $insertMs = elapsed(static fn() => $db->run($insert, $params));
            $id = $table === 'favorites' ? 1 : (int) $db->lastInsertId();
            $searchMs = elapsed(static function () use ($db, $table, $key, $id): void {
                if (!$db->row("SELECT * FROM $table WHERE $key = ?", [$id])) {
                    throw new RuntimeException("Missing benchmark row in $table.");
                }
            });
            $protected = $case[3] ?? false;
            $deleteMs = elapsed(static function () use ($db, $table, $key, $id, $protected): void {
                try {
                    $deleted = $db->run("DELETE FROM $table WHERE $key = ?", [$id])->rowCount();
                } catch (PDOException $e) {
                    if ($protected && $e->getCode() === '45000') {
                        return;
                    }
                    throw $e;
                }
                if ($deleted !== 1 || $protected) {
                    throw new RuntimeException("Unexpected delete outcome in $table.");
                }
            });
            if ($run >= 0) {
                $samples['insert'][] = $insertMs;
                $samples['search'][] = $searchMs;
                $samples['delete'][] = $deleteMs;
            }
        } finally {
            $db->rollBack();
        }
    }
    $tables[$table] = array_map('distribution', $samples) + ['delete_guarded' => $case[3] ?? false];
}

$catalog = new Catalog($db);
$staff = new StaffData($db);
$slot = array_map(static fn(string $time): string => str_replace('T', ' ', $time) . ':00', Catalog::defaultSlot());
$queries = [
    'catalogue_all_available_in_slot' => static fn() => $catalog->models('', 0, 0, $slot, 0),
    'asset_slot_conflict' => static fn() => Queries::occupancyConflict($db, [1], ...$slot),
    'checkout_ranking_all_history' => static fn() => $staff->checkoutTotals('2023-09-01', '2026-11-30', 0),
    'active_overdue' => static fn() => $staff->overdue(0),
    'open_maintenance' => static fn() => $staff->backlog(0),
];
$workloads = [];
foreach ($queries as $name => $execute) {
    $execute();
    $execute();
    $samples = [];
    for ($run = 0; $run < 10; ++$run) {
        $samples[] = elapsed($execute);
    }
    $workloads[$name] = distribution($samples);
}
$explain = $db->rows('EXPLAIN ' . Queries::occupancySql('i.asset_id = ?', 'i.asset_id') . ' LIMIT 1',
    [1, $slot[1], $slot[0]]);

echo json_encode([
    'php' => PHP_VERSION, 'os' => PHP_OS_FAMILY, 'php_pdo_mysql' => phpversion('pdo_mysql'),
    'warmups' => 2, 'repetitions' => 10,
    'tables' => $tables, 'workloads' => $workloads,
    'slot_lookup_explain' => $explain,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
