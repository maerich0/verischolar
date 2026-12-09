# VeriScholar

Scholarship Application Document Submission and Monitoring System for the **Polytechnic University of the Philippines – Sto. Tomas Campus (Office of Student Affairs and Services)**.

## Requirements
* PHP 8.1+ (with `ctype`, `fileinfo`, `mbstring`, `openssl`, and `pdo_pgsql` extensions)
* PostgreSQL 14+
* Composer

## Setup Instructions

1. **Clone the repository** into your web server root (e.g., `htdocs/verischolar`) or any local folder:
   ```bash
   git clone <repository-url>
   cd verischolar
   ```

2. **Install PHP dependencies:**
   ```bash
   composer install
   ```

3. **Create and initialize the PostgreSQL database:**
   - **Fresh install:**
     ```bash
     createdb verischolar
     psql -d verischolar -f database.sql
     psql -d verischolar -f sql/functions.sql
     psql -d verischolar -f sql/procedures.sql
     psql -d verischolar -f sql/triggers.sql
     ```
   - **Optional query optimization indexes (requires `pg_trgm` extension):**
     ```bash
     psql -d verischolar -f sql/indexes_and_benchmarks.sql
     ```
   - **Optional least-privilege database roles (review & change default passwords first):**
     ```bash
     psql -d verischolar -f sql/roles.sql
     ```
   - **Upgrading an existing database:**
     ```bash
     psql -d verischolar -f migrations.sql
     psql -d verischolar -f sql/functions.sql
     psql -d verischolar -f sql/procedures.sql
     psql -d verischolar -f sql/triggers.sql
     ```

4. **Configure the application:**
   - Copy `config/config.php.example` to `config/config.php` and set your PostgreSQL credentials (`DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_PORT`).
   - Copy `config/mail_config.php.example` to `config/mail_config.php` and set your Gmail SMTP credentials & `APP_PUBLIC_URL`.

5. **Create the initial OSAS Administrator account:**
   ```bash
   php scripts/create_admin.php
   ```

6. **File permissions (Linux/macOS):**
   Ensure the web server user can write to `uploads/` and `images/` (for uploaded student documents and scholarship cover images).

7. **Run the application:**
   - Using Apache/Nginx, point your document root or virtual host to the project folder.
   - Or for local development using PHP's built-in server:
     ```bash
     php -S localhost:8080
     ```

8. **Async email notifications:**
   Queued notification emails are automatically dispatched in the background at the end of the HTTP request (`dispatch_email_queue_async()` in `includes/mailer.php`). You can also schedule the worker via cron / Task Scheduler as a retry fallback for failed deliveries:
   ```bash
   php scripts/process_email_queue.php
   ```

## Additional Documentation
* [PostgreSQL High Availability (Streaming Replication) Guide](docs/ha_setup.md)
