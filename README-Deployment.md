# LabLink · XAMPP deployment

COMP3013 Database Management System · 2026 Fall · Group 14

Use XAMPP with Apache, PHP 8.2 (PDO MySQL, mbstring) and MariaDB 10.4. The tested setup uses Apache 2.4.58, PHP 8.2.12 and MariaDB 10.4.32. The site, language resources and campus illustration are bundled locally.

## 1. Import the database

Start **MySQL** in XAMPP. From a source checkout, import the schema below into a fresh MariaDB instance. For the course demonstration, import the separate **COMP3013 26F Group014 Database.sql** in its place to load the schema and synthetic data together.

```bat
C:\xampp\mysql\bin\mysql.exe -u root -p < "C:\lablink\database\001_schema.sql"
```

Use your MariaDB administrator credentials for import and database-account setup. In phpMyAdmin, create the local web user's account with your own password, then execute `database/app_grants.sql` from the website ZIP in the same administrator session.

```sql
CREATE USER 'lablink_app'@'127.0.0.1' IDENTIFIED BY 'replace-with-your-own-password';
```

Copy `config/local.example.php` to `config/local.php`. Enter the web database user's password and MariaDB port. The web application uses the limited `lablink_app` account.

## 2. Serve the website

Keep the source checkout or extracted website ZIP outside `htdocs`, for example `C:/lablink`. Point Apache at its `public` directory. For the example path, add this to the local XAMPP Apache configuration or an included configuration file, then start or restart Apache.

```apache
Alias "/lablink/" "C:/lablink/public/"
<Directory "C:/lablink/public">
    Require all granted
    Options -Indexes
    AllowOverride None
    DirectoryIndex index.php
</Directory>
```

Open **http://localhost/lablink/**. For a different Apache port, include it in the address. The account configuration and PHP modules live above the Web root.

## 3. Rehearse the workflows

| Account | Password | Workspace |
| --- | --- | --- |
| `demo_student` | `LabLink-Demo-3013` | Student |
| `demo_peer` | `LabLink-Demo-3013` | Second student |
| `demo_staff` | `LabLink-Demo-3013` | Staff |

These local demonstration accounts are loaded by the course database export. Public registration grants the student role. Historical synthetic accounts have no usable password.

1. Open the catalogue. Search **Canon EOS R50** or the exact tag `CAM-001`. On the resource detail, select the unit and review the reservation. To try multiple models, return to the catalogue and also select `AUD-001` (Zoom H5). The selected units share one interval. Times use UTC+8.
2. Choose a future slot. Confirm and note the reservation number. The second student can see availability but cannot open the first student's record. Cancelling from the booking's detail releases the slot and adds an event.
3. For checkout, book the units for a slot starting a minute or two ahead. Once it begins, sign in as staff, find the reservation in **Issue & return**, and enter the student account and every reserved asset tag. Return units individually. Returning a damaged unit requires a fault description and creates its linked repair ticket.
4. In **Maintenance**, open the linked ticket and close it with a recorded resolution. You can also view the seeded open ticket for `DEMO-REPAIR` and the overdue loan for `DEMO-OVERDUE`. **Reports** shows model checkout totals, outstanding overdue units and open tickets. The page shows measured database execution time and query count.
