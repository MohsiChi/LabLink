"""Run the F03 transaction through independent PHP/PDO connections on fresh XAMPP MariaDB."""

import argparse
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from contextlib import ExitStack, contextmanager
from datetime import datetime, timezone
import json
from pathlib import Path
from queue import Empty, Queue
import subprocess
import sys
from threading import Barrier, Thread
import time

sys.dont_write_bytecode = True
from mariadb_instance import HIDDEN, PHP, PROJECT, isolated_instance


ADAPTER = PROJECT / "tests/reservations.php"
CODES = {"CREATED": 201, "REPLAYED": 200, "ASSET_CONFLICT": 409, "IDEMPOTENCY_MISMATCH": 409}


def require(ok, detail):
    if not ok:
        raise RuntimeError(detail)


class Worker:
    def __init__(self, process):
        self.process = process
        self.lines = Queue()
        self.reader = Thread(target=self.read_stdout, daemon=True)
        self.reader.start()

    def read_stdout(self):
        try:
            for line in self.process.stdout:
                self.lines.put(line.strip())
        finally:
            self.lines.put(None)

    def message(self):
        try:
            line = self.lines.get(timeout=15)
        except Empty as error:
            raise RuntimeError(f"Timed out reading PHP process {self.process.pid}") from error
        require(line is not None, f"PHP exited before its JSON response (PID {self.process.pid})")
        try:
            return json.loads(line)
        except ValueError as error:
            raise RuntimeError(f"PHP process {self.process.pid}: {line}") from error

    def ready(self):
        message = self.message()
        require(message.get("ready") is True and type(message.get("connection_id")) is int,
                f"Invalid PHP connection handshake: {message}")
        self.connection_id = message["connection_id"]
        return self.connection_id

    def send(self, request):
        self.process.stdin.write(json.dumps(request) + "\n")
        self.process.stdin.close()

    def finished(self):
        require(self.process.wait(timeout=15) == 0, f"PHP process {self.process.pid} failed")


@contextmanager
def php_worker(db, mode="--worker"):
    process = subprocess.Popen(
        [PHP, ADAPTER, mode], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
        text=True, encoding="utf-8", errors="replace", env=db.php_env, creationflags=HIDDEN,
    )
    with process:
        worker = Worker(process)
        try:
            yield worker
        finally:
            if process.poll() is None:
                process.kill()
            process.wait(timeout=8)
            worker.reader.join(timeout=2)


def wait_for_lock(db, worker, expected_blockers):
    """Read a live InnoDB wait edge, including the row/index and transaction isolation."""
    deadline = time.monotonic() + 8
    while True:
        rows = db.sql("""
            SELECT UTC_TIMESTAMP(6) AS observed_utc, a.trx_mysql_thread_id AS waiting_connection,
                   b.trx_mysql_thread_id AS blocking_connection, a.trx_isolation_level AS isolation_level,
                   l.lock_table, l.lock_index, l.lock_mode, l.lock_type, l.lock_data
            FROM information_schema.INNODB_LOCK_WAITS w
            JOIN information_schema.INNODB_TRX a ON a.trx_id = w.requesting_trx_id
            JOIN information_schema.INNODB_TRX b ON b.trx_id = w.blocking_trx_id
            JOIN information_schema.INNODB_LOCKS l ON l.lock_id = w.requested_lock_id
        """)
        for row in rows:
            row["waiting_connection"] = int(row["waiting_connection"])
            row["blocking_connection"] = int(row["blocking_connection"])
            target = row["lock_table"].replace("`", "")
            if (row["waiting_connection"] == worker.connection_id
                    and expected_blockers.get(row["blocking_connection"]) == target):
                require(row["isolation_level"] == "READ COMMITTED",
                        f"Waiting reservation transaction has unexpected isolation: {row}")
                return row
        if worker.process.poll() is not None:
            raise RuntimeError(f"Connection {worker.connection_id} finished before its lock wait: {worker.message()}")
        if time.monotonic() >= deadline:
            ids = ",".join(map(str, {worker.connection_id, *expected_blockers}))
            sessions = db.sql(f"""
                SELECT ID, STATE, TIME,
                       LEFT(REPLACE(REPLACE(INFO, CHAR(10), ' '), CHAR(13), ' '), 160) AS statement_text
                FROM information_schema.PROCESSLIST WHERE ID IN ({ids})
            """)
            raise RuntimeError(f"Missing lock wait from {worker.connection_id} to {expected_blockers}; "
                               f"visible waits: {rows}; sessions: {sessions}")
        # Leave the InnoDB instrumentation idle between snapshots so it can refresh.
        # Only an observed wait edge releases the gate.
        time.sleep(0.25)


def dispatch(db, requests, case, gate=None):
    with ExitStack() as stack:
        workers = [stack.enter_context(php_worker(db)) for _ in requests]
        ids = [worker.ready() for worker in workers]
        require(len(set(ids)) == len(requests), f"Workers shared a connection: {ids}")
        case["ready_connections"] = ids
        if gate:
            holder = stack.enter_context(php_worker(db, "--gate"))
            gate_id = holder.ready()
            require(gate_id not in ids, "The lock holder must have a third connection")
            case["gate_connection"] = gate_id
            waits = case["innodb_lock_waits"] = []
            workers[0].send(requests[0])
            waits.append(wait_for_lock(db, workers[0], {gate_id: "lablink.users"}))
            workers[1].send(requests[1])
            if gate == "same_asset":
                edge = wait_for_lock(db, workers[1], {ids[0]: "lablink.assets"})
                waits.append(edge)
                require(edge["lock_index"] == "PRIMARY" and edge["lock_type"] == "RECORD"
                        and edge["lock_mode"].split(",")[0] == "X"
                        and edge["lock_data"] == str(requests[0]["asset_ids"][0]),
                        f"Expected exclusive InnoDB primary-record wait on the contested asset: {edge}")
            else:
                # The writers have disjoint assets but share a user row and a unique key.
                waits.append(wait_for_lock(db, workers[1], {gate_id: "lablink.users", ids[0]: "lablink.reservations"}))
            holder.send({"release": True})
            holder.finished()
        elif len(workers) > 1:
            barrier = Barrier(len(workers))

            def release(worker, request):
                barrier.wait(timeout=5)
                worker.send(request)

            with ThreadPoolExecutor(max_workers=len(workers)) as pool:
                futures = [pool.submit(release, worker, req) for worker, req in zip(workers, requests)]
                for future in futures:
                    future.result()
        else:
            workers[0].send(requests[0])

        responses = []
        for worker, request in zip(workers, requests):
            response = worker.message()
            worker.finished()
            require(response.get("connection_id") == worker.connection_id
                    and response.get("request_key") == request["request_key"],
                    f"Response did not match its connection and request: {response}")
            responses.append(response)
        return responses


def counts(db):
    row, = db.sql("""
        SELECT (SELECT COUNT(*) FROM reservations) AS reservations,
               (SELECT COUNT(*) FROM reservation_items) AS items,
               (SELECT COUNT(*) FROM reservation_events) AS events,
               (SELECT COUNT(*) FROM reservation_events WHERE event_type='CREATED') AS created_events
    """)
    return {name: int(value) for name, value in row.items()}


def bookings(db):
    rows = db.sql("""
        SELECT r.reservation_id, r.reservation_no, r.user_id AS actor_id, r.request_key,
               r.starts_at, r.ends_at, r.purpose, r.status,
               (SELECT GROUP_CONCAT(i.asset_id ORDER BY i.asset_id) FROM reservation_items i
                WHERE i.reservation_id=r.reservation_id) AS asset_ids,
               (SELECT GROUP_CONCAT(a.asset_tag ORDER BY i.asset_id) FROM reservation_items i
                JOIN assets a ON a.asset_id=i.asset_id WHERE i.reservation_id=r.reservation_id) AS asset_tags,
               (SELECT COUNT(*) FROM reservation_events e WHERE e.reservation_id=r.reservation_id
                AND e.event_type='CREATED' AND e.actor_id=r.user_id) AS created_by_owner
        FROM reservations r ORDER BY r.reservation_id
    """)
    for row in rows:
        for field in ("actor_id", "reservation_id", "created_by_owner"):
            row[field] = int(row[field])
        row["asset_ids"] = [] if row["asset_ids"] == "NULL" else list(map(int, row["asset_ids"].split(",")))
        row["asset_tags"] = [] if row["asset_tags"] == "NULL" else row["asset_tags"].split(",")
    return rows


def identity(request):
    return request["actor_id"], request["request_key"]


class Cases:
    def __init__(self, db, report):
        self.db = db
        self.report = report
        self.confirmed = {}

    def run(self, name, requests, expected, *, gate=None, conflict_asset=None):
        case = {"name": name, "requests": requests}
        self.report.append(case)
        responses = dispatch(self.db, requests, case, gate)
        case["responses"] = responses
        actual = [row["result"] for row in responses]
        # A directly observed B-to-A asset wait fixes the order for these two workers.
        matched = actual == expected if gate == "same_asset" else Counter(actual) == Counter(expected)
        require(matched, f"{name}: expected {expected}, got {actual}")
        for request, response in zip(requests, responses):
            result = response["result"]
            require(response["code"] == CODES[result], f"{name}: wrong status code: {response}")
            key = identity(request)
            if result == "ASSET_CONFLICT":
                require(response.get("asset_id") == conflict_asset, f"{name}: wrong conflicting asset")
            if result == "CREATED":
                require(key not in self.confirmed and bool(response["reservation_no"]),
                        f"{name}: duplicate creation or missing booking number for {key}")
                self.confirmed[key] = (request, response)

        for request, response in zip(requests, responses):
            if response["result"] == "REPLAYED":
                original = self.confirmed[identity(request)][1]
                require((response["reservation_id"], response["reservation_no"]) ==
                        (original["reservation_id"], original["reservation_no"]),
                        f"{name}: replay returned a different booking")

        rows = bookings(self.db)
        measured = case["sql_counts"] = counts(self.db)
        total = len(self.confirmed)
        items = sum(len(req["asset_ids"]) for req, _ in self.confirmed.values())
        require(measured == dict(reservations=total, items=items, events=total, created_events=total),
                f"{name}: stored counts {measured} disagree with {total} commits / {items} items")
        for row in rows:
            require(identity(row) in self.confirmed, f"{name}: unexpected stored booking {row}")
            request, result = self.confirmed[identity(row)]
            require(all(row[k] == request[k] for k in ("starts_at", "ends_at", "purpose"))
                    and row["status"] == "CONFIRMED" and row["created_by_owner"] == 1
                    and row["asset_ids"] == sorted(request["asset_ids"])
                    and row["reservation_no"] == result["reservation_no"]
                    and row["reservation_id"] == result["reservation_id"],
                    f"{name}: stored payload differs from the original commit: {row}")
        keys = {identity(req) for req in requests}
        case["sql_rows_for_request_keys"] = [row for row in rows if identity(row) in keys]


def exercise(db, report):
    meta, = db.sql("""
        SELECT VERSION() AS version, @@version_comment AS distribution, @@global.time_zone AS global_time_zone,
               @@session.time_zone AS session_time_zone, NOW(6) AS run_at_hk, @@port AS port,
               CURRENT_DATE + INTERVAL 1 DAY AS booking_date
    """)
    report["database"] = {**meta, "temporary_datadir_verified": True}
    cases = Cases(db, report.setdefault("cases", []))
    day = meta["booking_date"]

    def request(key, actor, assets, start, end, purpose="Field recording"):
        return dict(actor_id=actor, asset_ids=assets, starts_at=f"{day} {start}:00",
                    ends_at=f"{day} {end}:00", purpose=purpose, request_key=key)

    cases.run("same_asset_same_slot", [
        request("race-a", 1, [1], "08:00", "09:00"), request("race-b", 2, [1], "08:00", "09:00"),
    ], ["CREATED", "ASSET_CONFLICT"], conflict_asset=1)
    cases.run("same_asset_observed_lock_wait", [
        request("wait-a", 1, [1], "09:00", "09:45"), request("wait-b", 2, [1], "09:30", "10:00"),
    ], ["CREATED", "ASSET_CONFLICT"], gate="same_asset", conflict_asset=1)
    cases.run("adjacent_intervals", [
        request("adjacent-a", 1, [1], "10:00", "11:00"), request("adjacent-b", 2, [1], "11:00", "12:00"),
    ], ["CREATED", "CREATED"])
    cases.run("different_assets_same_slot", [
        request("different-a", 1, [1], "12:00", "13:00"), request("different-b", 2, [2], "12:00", "13:00"),
    ], ["CREATED", "CREATED"])

    cases.run("book_microphone", [request("mic", 2, [2], "13:00", "14:00")], ["CREATED"])
    cases.run("second_asset_already_booked", [request("batch", 1, [1, 2], "13:00", "14:00")],
              ["ASSET_CONFLICT"], conflict_asset=2)
    cases.run("camera_after_failed_batch", [request("camera", 1, [1], "13:00", "14:00")], ["CREATED"])

    original = request("replay", 1, [1, 2], "14:00", "15:00")
    cases.run("first_submission", [original], ["CREATED"])
    cases.run("same_key_reordered_assets", [dict(original, asset_ids=[2, 1])], ["REPLAYED"])
    cases.run("same_key_changed_time", [dict(original, ends_at=f"{day} 15:30:00")], ["IDEMPOTENCY_MISMATCH"])
    cases.run("same_key_changed_purpose", [dict(original, purpose="Portrait session")], ["IDEMPOTENCY_MISMATCH"])
    cases.run("same_key_changed_assets", [dict(original, asset_ids=[3])], ["IDEMPOTENCY_MISMATCH"])

    simultaneous = request("simultaneous-replay", 1, [3, 4], "15:00", "16:00")
    cases.run("same_key_simultaneous_replay", [simultaneous, simultaneous], ["CREATED", "REPLAYED"],
              gate="same_asset")
    cases.run("same_key_disjoint_assets", [
        request("unique-race", 1, [1], "16:00", "17:00"), request("unique-race", 1, [2], "16:00", "17:00"),
    ], ["CREATED", "IDEMPOTENCY_MISMATCH"], gate="same_key")

    serial = subprocess.run([PHP, ADAPTER], env=db.php_env, capture_output=True, text=True,
                            encoding="utf-8", errors="replace", timeout=30, creationflags=HIDDEN)
    require(serial.returncode == 0, f"PHP serial checks failed: {serial.stderr.strip()} {serial.stdout.strip()}")
    report["serial_checks"] = json.loads(serial.stdout)
    require(report["serial_checks"].get("passed", 0) > 0, "PHP did not report passing boundary cases")
    report["final_sql_counts"] = counts(db)
    report["final_sql_bookings"] = bookings(db)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--workers", type=int, choices=[2], default=2, help="two competing PDO connections")
    parser.add_argument("--rounds", type=int, default=1, help="repeat with a fresh database each round")
    parser.add_argument("--output", type=Path, help="write the JSON evidence to this file (default: stdout)")
    args = parser.parse_args()
    if args.rounds <= 0:
        parser.error("--rounds must be positive")
    report = {"started_utc": datetime.now(timezone.utc).isoformat(), "workers": args.workers, "rounds": []}
    try:
        for number in range(1, args.rounds + 1):
            record = {"round": number}
            report["rounds"].append(record)
            with isolated_instance() as db:
                exercise(db, record)
        report["passed"] = True
    except (RuntimeError, OSError, subprocess.SubprocessError, ValueError, KeyError) as error:
        report.update(passed=False, error=str(error))
    encoded = json.dumps(report, indent=2)
    if args.output:
        args.output.write_text(encoded + "\n", encoding="utf-8")
    else:
        print(encoded)
    return 0 if report["passed"] else 1


if __name__ == "__main__":
    raise SystemExit(main())
