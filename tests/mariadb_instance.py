"""Start and own one disposable Windows XAMPP MariaDB instance for F03."""

import os
from pathlib import Path
import secrets
import socket
import subprocess
import tempfile
import time
from contextlib import contextmanager


PROJECT = Path(__file__).resolve().parents[1]
XAMPP = Path(os.environ.get("XAMPP_ROOT", r"C:\xampp"))
MYSQL_BIN = XAMPP / "mysql" / "bin"
PHP = XAMPP / "php" / "php.exe"
HIDDEN = getattr(subprocess, "CREATE_NO_WINDOW", 0)


class MariaDB:
    def __init__(self, port, password):
        self.port = port
        self.client_args = [
            "--no-defaults", "--protocol=tcp", "--host=127.0.0.1",
            f"--port={port}", "--user=root", "--connect-timeout=2",
        ]
        self.client_env = {**os.environ, "MYSQL_PWD": password}
        self.php_env = {
            **os.environ,
            "LABLINK_TEST_DSN": f"mysql:host=127.0.0.1;port={port};dbname=lablink;charset=utf8mb4",
            "LABLINK_TEST_USER": "root",
            "LABLINK_TEST_PASSWORD": password,
        }

    def sql(self, sql, *, database=True, timeout=15):
        args = [MYSQL_BIN / "mysql.exe", *self.client_args,
                "--batch", "--raw", "--default-character-set=utf8mb4"]
        if database:
            args.append("--database=lablink")
        result = subprocess.run(
            args, input=sql.encode("utf-8"), capture_output=True, timeout=timeout,
            env=self.client_env, creationflags=HIDDEN,
        )
        if result.returncode:
            raise RuntimeError(result.stderr.decode("utf-8", "replace").strip())
        lines = result.stdout.decode("utf-8").splitlines()
        if not lines:
            return []
        columns = lines[0].split("\t")
        return [dict(zip(columns, line.split("\t"), strict=True)) for line in lines[1:]]

    def stop(self):
        subprocess.run(
            [MYSQL_BIN / "mysqladmin.exe", *self.client_args, "shutdown"],
            env=self.client_env, capture_output=True, timeout=10, creationflags=HIDDEN,
        )


@contextmanager
def isolated_instance(*, schema=True, fixture=True):
    """Yield a verified disposable server, then stop its process and remove its files."""
    for executable in ("mysql_install_db.exe", "mysqld.exe", "mysql.exe", "mysqladmin.exe"):
        if not (MYSQL_BIN / executable).is_file():
            raise FileNotFoundError(MYSQL_BIN / executable)
    if not PHP.is_file():
        raise FileNotFoundError(PHP)
    with tempfile.TemporaryDirectory(prefix="lablink-f03-") as scratch:
        root = Path(scratch).resolve()
        data = root / "data"
        password = secrets.token_hex(24)
        # Hold the port while bootstrapping. The private password and datadir check
        # also protect against another process taking the port just before launch.
        with socket.socket() as listener:
            listener.bind(("127.0.0.1", 0))
            port = listener.getsockname()[1]
            try:
                init = subprocess.run(
                    [MYSQL_BIN / "mysql_install_db.exe", f"--datadir={data}", f"--port={port}",
                     f"--password={password}"],
                    capture_output=True, timeout=90, cwd=root, creationflags=HIDDEN,
                )
            except subprocess.TimeoutExpired:
                # The Windows bootstrap utility takes its initial password on its command line.
                raise RuntimeError("Timed out initializing the disposable MariaDB datadir") from None
            if init.returncode:
                detail = (init.stdout + init.stderr).decode("utf-8", "replace").replace(password, "***")
                raise RuntimeError(f"MariaDB initialization failed: {detail.strip()}")

        db = MariaDB(port, password)
        log = root / "mariadb.log"
        server = subprocess.Popen(
            [MYSQL_BIN / "mysqld.exe", "--no-defaults", f"--basedir={MYSQL_BIN.parent}",
             f"--datadir={data}", f"--tmpdir={root}", f"--log-error={log}",
             f"--pid-file={root / 'server.pid'}", "--bind-address=127.0.0.1", f"--port={port}",
             "--default-time-zone=+08:00", "--innodb-buffer-pool-size=32M"],
            cwd=root, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL, creationflags=HIDDEN,
        )
        verified = False
        try:
            deadline = time.monotonic() + 30
            while True:
                if server.poll() is not None:
                    detail = log.read_text(encoding="utf-8", errors="replace") if log.exists() else ""
                    raise RuntimeError(f"MariaDB exited during startup ({server.returncode}): {detail}")
                try:
                    row, = db.sql("SELECT @@datadir AS datadir, @@port AS port", database=False)
                except RuntimeError:
                    if time.monotonic() >= deadline:
                        raise
                    time.sleep(0.1)
                    continue
                if not data.samefile(row["datadir"]) or int(row["port"]) != port:
                    raise RuntimeError("The connected MariaDB does not own the new test datadir and port.")
                verified = True
                break
            if schema:
                db.sql((PROJECT / "database/001_schema.sql").read_text(encoding="utf-8-sig"), database=False)
                if fixture:
                    db.sql((PROJECT / "tests/fixtures/f03.sql").read_text(encoding="utf-8-sig"))
            yield db
        finally:
            if server.poll() is None:
                try:
                    if verified:
                        db.stop()
                        server.wait(timeout=8)
                finally:
                    if server.poll() is None:
                        server.kill()
                        server.wait(timeout=8)
