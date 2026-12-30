#!/usr/bin/env python3
"""
RTX SMS - one-command local/Termux launcher.

This file is intentionally standalone: it does not modify the existing PHP
application files. It only checks/installs the runtime dependencies that are
missing, prepares the local database when possible, and starts PHP's built-in
server with the project's router.php.

Usage:
    python run.py

The project is PHP + MySQL/MariaDB; there are no Python packages required.
"""
from __future__ import annotations

import os
import platform
import re
import shutil
import socket
import subprocess
import sys
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parent
HOST = os.environ.get("RTX_HOST", "0.0.0.0")
PORT = int(os.environ.get("RTX_PORT", "8080"))
ENV_FILE = ROOT / "config" / ".env"
SCHEMA = ROOT / "database" / "schema.sql"
ROUTER = ROOT / "router.php"
PUBLIC = ROOT / "public"


def run(cmd, *, check=True, shell=False):
    print("+", cmd if isinstance(cmd, str) else " ".join(map(str, cmd)))
    return subprocess.run(cmd, check=check, shell=shell)


def exists(cmd):
    return shutil.which(cmd) is not None


def install_runtime():
    """Install only missing system runtime packages. No application files are changed."""
    system = platform.system().lower()
    is_termux = (
        "TERMUX_VERSION" in os.environ
        or os.environ.get("PREFIX", "").startswith("/data/data/com.termux/")
    )

    if exists("php") and (exists("mariadb") or exists("mysql")):
        return

    if is_termux:
        if not exists("pkg"):
            raise RuntimeError("Termux 'pkg' command was not found.")
        packages = []
        if not exists("php"):
            packages.append("php")
        if not (exists("mariadb") or exists("mysql")):
            packages.append("mariadb")
        if packages:
            run(["pkg", "update", "-y"])
            run(["pkg", "install", "-y", *packages])
        return

    if system == "linux" and exists("apt-get"):
        packages = []
        if not exists("php"):
            packages.append("php")
        # PHP's PDO MySQL driver is packaged separately on Debian/Ubuntu.
        if not exists("php-mysql"):
            packages.append("php-mysql")
        if not (exists("mariadb") or exists("mysql")):
            packages.append("mariadb-server")
        if packages:
            run(["sudo", "apt-get", "update"])
            run(["sudo", "apt-get", "install", "-y", *packages])
        return

    if system == "darwin" and exists("brew"):
        packages = []
        if not exists("php"):
            packages.append("php")
        if not (exists("mariadb") or exists("mysql")):
            packages.append("mariadb")
        if packages:
            run(["brew", "install", *packages])
        return

    missing = []
    if not exists("php"):
        missing.append("PHP")
    if not (exists("mariadb") or exists("mysql")):
        missing.append("MySQL/MariaDB")
    if missing:
        raise RuntimeError(
            "Missing runtime: " + ", ".join(missing) +
            ". Install PHP with PDO-MySQL and MySQL/MariaDB, then run this file again."
        )


def check_php_extensions():
    """Fail early with a useful message if the PHP PDO MySQL driver is absent."""
    out = subprocess.run(
        ["php", "-m"], capture_output=True, text=True, check=False
    ).stdout.lower()
    required = ["pdo", "pdo_mysql"]
    missing = [x for x in required if x not in out]
    if missing:
        raise RuntimeError(
            "PHP is installed, but required PHP extensions are missing: "
            + ", ".join(missing) +
            ". On Termux, reinstall/update PHP with: pkg install php"
        )


def start_database():
    """Start MariaDB/MySQL when it is installed; harmless if already running."""
    if exists("mariadbd"):
        # Termux commonly uses mariadbd-safe. Do not kill an already-running DB.
        if not db_port_open():
            if exists("mariadbd-safe"):
                subprocess.Popen(
                    ["mariadbd-safe", "--datadir=" + str(
                        Path(os.environ.get("PREFIX", "")) / "var/lib/mysql"
                    )],
                    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL
                )
            else:
                subprocess.Popen(
                    ["mariadbd"],
                    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL
                )
            wait_for_port(3306, 15)
        return

    if exists("mysql"):
        if platform.system().lower() == "linux" and exists("systemctl"):
            subprocess.run(["sudo", "systemctl", "start", "mariadb"],
                           check=False)
        elif platform.system().lower() == "darwin" and exists("brew"):
            subprocess.run(["brew", "services", "start", "mariadb"],
                           check=False)


def db_port_open(host="127.0.0.1", port=3306):
    try:
        with socket.create_connection((host, port), timeout=0.5):
            return True
    except OSError:
        return False


def wait_for_port(port, seconds):
    end = time.time() + seconds
    while time.time() < end:
        if db_port_open(port=port):
            return True
        time.sleep(0.5)
    return False


def mysql_command():
    return "mariadb" if exists("mariadb") else "mysql"


def mysql_admin_available():
    return exists("mariadb-admin") or exists("mysqladmin")


def mysql_exec(sql, user=None, password=None, database=None, capture=False):
    """Run a MySQL/MariaDB statement without changing application files."""
    cmd = [mysql_command()]
    if user:
        cmd += ["-u", user]
    if password is not None:
        cmd += [f"-p{password}"]
    if database:
        cmd += [database]
    cmd += ["-e", sql]
    return subprocess.run(cmd, check=False, text=True, capture_output=capture)


def read_env():
    vals = {}
    if ENV_FILE.exists():
        for raw in ENV_FILE.read_text(errors="ignore").splitlines():
            line = raw.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            k, v = line.split("=", 1)
            vals[k.strip()] = v.strip().strip('"').strip("'")
    return vals


def _mysql_args(user, password=None, database=None):
    cmd = [mysql_command(), "-u", user]
    if password is not None:
        cmd.append(f"-p{password}")
    if database:
        cmd.append(database)
    return cmd


def _mysql_can_connect(user, password=None, database=None):
    result = subprocess.run(
        _mysql_args(user, password, database) + ["-Nse", "SELECT 1"],
        check=False,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    return result.returncode == 0


def _schema_create_table_statements():
    """Extract CREATE TABLE statements only; INSERT/sample data is never replayed."""
    if not SCHEMA.exists():
        return []
    sql = SCHEMA.read_text(encoding="utf-8", errors="ignore")
    return re.findall(
        r"CREATE\s+TABLE\s+`[^`]+`\s*\(.*?\)\s*ENGINE\s*=.*?;",
        sql,
        flags=re.IGNORECASE | re.DOTALL,
    )


def repair_missing_schema_tables(db, user, password):
    """Create missing shipped-schema tables while preserving all existing data."""
    created = []
    failed = []
    for statement in _schema_create_table_statements():
        m = re.search(r"CREATE\s+TABLE\s+`([^`]+)`", statement, re.IGNORECASE)
        if not m:
            continue
        table = m.group(1)
        safe_table = table.replace("'", "''")
        check = subprocess.run(
            _mysql_args(user, password, db) + ["-Nse", f"SHOW TABLES LIKE '{safe_table}'"],
            check=False,
            capture_output=True,
            text=True,
        )
        if check.returncode == 0 and check.stdout.strip():
            continue
        safe_statement = re.sub(
            r"^CREATE\s+TABLE\s+",
            "CREATE TABLE IF NOT EXISTS ",
            statement,
            count=1,
            flags=re.IGNORECASE,
        )
        result = subprocess.run(
            _mysql_args(user, password, db),
            input=safe_statement,
            text=True,
            check=False,
            capture_output=True,
        )
        if result.returncode == 0:
            created.append(table)
        else:
            failed.append((table, (result.stderr or "").strip()))
    if created:
        print("Database repaired; created missing tables: " + ", ".join(created))
    if failed:
        print("Some optional schema tables could not be auto-created:")
        for table, error in failed:
            tail = error.splitlines()[-1] if error else "unknown error"
            print(f"  - {table}: {tail}")


def ensure_auth_tables(db, user, password):
    """Guarantee login-support tables exist before the PHP server starts."""
    auth_sql = r"""
CREATE TABLE IF NOT EXISTS `login_attempts` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `username` VARCHAR(100) NOT NULL,
    `ip_address` VARCHAR(45) NOT NULL,
    `attempts` INT DEFAULT 1,
    `locked_until` DATETIME DEFAULT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_username` (`username`),
    KEY `idx_ip` (`ip_address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `captcha_sessions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `session_id` VARCHAR(64) NOT NULL,
    `captcha_answer` INT NOT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `expires_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_session` (`session_id`),
    KEY `idx_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
"""
    result = subprocess.run(
        _mysql_args(user, password, db),
        input=auth_sql,
        text=True,
        check=False,
        capture_output=True,
    )
    if result.returncode != 0:
        detail = (result.stderr or "database error").strip().splitlines()[-1]
        raise RuntimeError(
            "Could not create required login tables (login_attempts/captcha_sessions): " + detail
        )
    safe_db = db.replace("'", "''")
    verify = subprocess.run(
        _mysql_args(user, password, db) + [
            "-Nse",
            "SELECT COUNT(*) FROM information_schema.tables "
            f"WHERE table_schema='{safe_db}' "
            "AND table_name IN ('login_attempts','captcha_sessions')",
        ],
        capture_output=True,
        text=True,
        check=False,
    )
    if verify.returncode != 0 or verify.stdout.strip() != "2":
        raise RuntimeError("Required login database tables are still unavailable.")


def setup_database():
    """Bootstrap DB if needed, repair missing tables, and preserve existing records."""
    if not SCHEMA.exists():
        raise RuntimeError("Database schema not found: database/schema.sql")

    env = read_env()
    db = env.get("DB_NAME", "mbc_sms")
    db_user = env.get("DB_USER", "mbc_user")
    db_pass = env.get("DB_PASS", "mbc_secure_pass_2024")
    root_user = os.environ.get("RTX_DB_ROOT_USER", "root")
    root_pass = os.environ.get("RTX_DB_ROOT_PASS")

    if not db_port_open():
        raise RuntimeError(
            "MariaDB/MySQL did not start on 127.0.0.1:3306. Start MariaDB and run python run.py again."
        )

    # Existing configured account: repair missing tables instead of returning early.
    if _mysql_can_connect(db_user, db_pass, db):
        repair_missing_schema_tables(db, db_user, db_pass)
        ensure_auth_tables(db, db_user, db_pass)
        return

    # Fresh/broken local DB: use root to create DB/user, then continue as app user.
    if not _mysql_can_connect(root_user, root_pass):
        raise RuntimeError(
            "Could not authenticate to MariaDB with the configured app account or local root. "
            "Check config/.env or set RTX_DB_ROOT_PASS."
        )

    root_args = _mysql_args(root_user, root_pass)
    escaped_pass = db_pass.replace("'", "''")
    escaped_user = db_user.replace("'", "''")
    escaped_db = db.replace("`", "``")
    statements = [
        f"CREATE DATABASE IF NOT EXISTS `{escaped_db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
        f"CREATE USER IF NOT EXISTS '{escaped_user}'@'localhost' IDENTIFIED BY '{escaped_pass}'",
        f"ALTER USER '{escaped_user}'@'localhost' IDENTIFIED BY '{escaped_pass}'",
        f"GRANT ALL PRIVILEGES ON `{escaped_db}`.* TO '{escaped_user}'@'localhost'",
        "FLUSH PRIVILEGES",
    ]
    for sql in statements:
        result = subprocess.run(root_args + ["-e", sql], check=False, capture_output=True, text=True)
        if result.returncode != 0:
            detail = (result.stderr or "database error").strip().splitlines()[-1]
            raise RuntimeError("Database bootstrap failed: " + detail)

    if not _mysql_can_connect(db_user, db_pass, db):
        raise RuntimeError("Database user exists but cannot connect to the configured database.")

    repair_missing_schema_tables(db, db_user, db_pass)
    ensure_auth_tables(db, db_user, db_pass)

def run_setup_script():
    setup = ROOT / "scripts" / "setup.php"
    if not setup.exists() or not db_port_open():
        return
    print("Running existing RTX SMS database setup...")
    subprocess.run(["php", str(setup)], cwd=ROOT, check=False)


def start_php():
    if not ROUTER.exists() or not PUBLIC.exists():
        raise RuntimeError("Project files are incomplete: router.php/public not found.")
    print()
    print("RTX SMS is starting...")
    print(f"Local URL: http://127.0.0.1:{PORT}")
    print(f"LAN URL:   http://<your-phone-ip>:{PORT}")
    print("Press Ctrl+C to stop.")
    print()
    # Existing router.php is used unchanged.
    os.execvp("php", ["php", "-S", f"{HOST}:{PORT}", "-t", str(PUBLIC), str(ROUTER)])


def main():
    os.chdir(ROOT)
    print("RTX SMS one-command launcher")
    print("Project:", ROOT)
    install_runtime()
    check_php_extensions()
    start_database()
    setup_database()
    run_setup_script()
    start_php()


if __name__ == "__main__":
    try:
        main()
    except KeyboardInterrupt:
        print("\nStopped.")
    except Exception as exc:
        print(f"\nERROR: {exc}", file=sys.stderr)
        sys.exit(1)
