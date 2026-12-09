# VeriScholar

Scholarship Application Document Submission and Monitoring System for **PUP – Sto. Tomas Campus (OSAS)**.

---

## What You Need Installed
* **PHP 8.1 or newer** (with `ctype`, `fileinfo`, `mbstring`, `openssl`, and `pdo_pgsql` enabled)
* **PostgreSQL 14 or newer** (includes **pgAdmin**)
* **Composer**

---

## Easy Setup Guide

### 1. Download the project
Download the ZIP from GitHub and extract it (or run `git clone <repository-url>`), then open a terminal inside the `verischolar` folder.

### 2. Install required PHP packages
```bash
composer install
```

### 3. Set up the database using pgAdmin
1. Open **pgAdmin**.
2. Right-click **Databases** → **Create** → **Database…**, type `verischolar`, and click **Save**.
3. Right-click your new `verischolar` database → **Query Tool**.
4. Click the **Open File** (folder) icon, open each file below **one by one in this exact order**, and click **Execute (▶)** after each:
   1. `database.sql`
   2. `sql/functions.sql`
   3. `sql/procedures.sql`
   4. `sql/triggers.sql`

> **Already have an older VeriScholar database?** Run `migrations.sql` instead of `database.sql`, then run `sql/functions.sql`, `sql/procedures.sql`, and `sql/triggers.sql`.

### 4. Add your database and email settings
1. Open the `config` folder.
2. Copy `config.php.example` and rename the copy to `config.php`. Open it and enter your PostgreSQL username (`DB_USER`) and password (`DB_PASS`).
3. Copy `mail_config.php.example` and rename the copy to `mail_config.php`. Open it and enter your Gmail address, Gmail App Password, and website URL (`APP_PUBLIC_URL`).

### 5. Create your first OSAS Admin account
Run this command in the terminal and follow the prompts:
```bash
php scripts/create_admin.php
```

### 6. Start the website
* **Quick local start:** Run this in the terminal, then open `http://localhost:8080` in your browser:
  ```bash
  php -S localhost:8080
  ```
* **Or using Apache (XAMPP / Laragon):** Place the `verischolar` folder inside `htdocs` / `www` and open `http://localhost/verischolar`.

*(On Linux/macOS, make sure the `uploads/` and `images/` folders are writable by your web server.)*

---

## Optional / Advanced
* **Email notifications:** Emails are sent automatically in the background. You can also run `php scripts/process_email_queue.php` on a schedule as a retry backup.
* **Search speed indexes:** Run `sql/indexes_and_benchmarks.sql` in pgAdmin's Query Tool.
* **Database user roles:** See `sql/roles.sql` (change the default passwords before using in production).
* **High Availability (Primary/Standby replication):** See [docs/ha_setup.md](docs/ha_setup.md).
