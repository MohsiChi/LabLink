# LabLink

LabLink is a campus equipment reservation and lending system built with PHP, PDO and MariaDB. It supports availability checks, multi-unit reservations, checkout, returns, maintenance, and staff reports.

## Run locally

Follow the [XAMPP deployment guide](README-Deployment.md). The [database schema](database/001_schema.sql) creates a fresh database. Use [the configuration example](config/local.example.php) to configure the local connection and point Apache at [public/](public/).

| Directory | Contents |
|---|---|
| [app](app/) | Application modules and views |
| [public](public/) | Web entry point and static assets |
| [database](database/) | Schema, synthetic fixtures and application grants |
| [tests](tests/) | HTTP, reservation and concurrency checks |

Run the tests from this directory with XAMPP installed.

    python -B tests/web.py
    python -B tests/concurrency.py --workers 2 --rounds 1
