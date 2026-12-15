# VeriScholar — PostgreSQL High Availability (Streaming Replication) Guide

This guide sets up a **Primary** (`port 5432`) and **Standby** (`port 5433`) PostgreSQL instance on Windows using physical streaming replication, and configures VeriScholar's PDO connection for automatic failover.

---

## 1. Configure the Primary Server (`port 5432`)

1. Create a dedicated replication user:
   ```sql
   CREATE ROLE replicator WITH REPLICATION LOGIN PASSWORD 'Strong_Repl_Password_2026!';
   ```
2. Edit Primary's `postgresql.conf`:
   ```ini
   listen_addresses = '*'
   port = 5432
   wal_level = replica
   max_wal_senders = 3
   wal_keep_size = 64MB
   ```
3. Edit Primary's `pg_hba.conf` to allow replication connections:
   ```text
   host    replication     replicator      127.0.0.1/32            scram-sha-256
   ```
4. Restart the Primary PostgreSQL service.

---

## 2. Initialize the Standby Server (`port 5433`)

1. Create a new empty data directory (e.g., `C:\pg_standby`) and run `pg_basebackup` from the Primary:
   ```powershell
   pg_basebackup -h 127.0.0.1 -p 5432 -U replicator -D "C:\pg_standby" -Fp -Xs -P -R
   ```
   The `-R` flag automatically creates `standby.signal` and writes `primary_conninfo` into `postgresql.auto.conf`.
2. Edit `C:\pg_standby\postgresql.conf`:
   ```ini
   port = 5433
   hot_standby = on
   ```
3. Start the Standby server:
   ```powershell
   pg_ctl -D "C:\pg_standby" -l "C:\pg_standby\standby.log" start
   ```

---

## 3. Verify & Monitor Replication

- **On Primary (`port 5432`):**
  ```sql
  SELECT client_addr, state, sync_state, sent_lsn, write_lsn, flush_lsn, replay_lsn
  FROM pg_stat_replication;
  ```
- **On Standby (`port 5433`):**
  ```sql
  SELECT pg_is_in_recovery(); -- returns true while acting as standby
  SELECT pg_last_wal_receive_lsn(), pg_last_wal_replay_lsn();
  ```
- Insert or update a record on the Primary and verify it appears immediately on the Standby (`psql -p 5433 -d verischolar`).

---

## 4. Application Failover Configuration

Update `config/config.php` to list both servers so `includes/core/db.php` automatically adds `target_session_attrs=read-write;connect_timeout=4` and connects quickly to whichever node is currently writable:

```php
const DB_HOST = '127.0.0.1,127.0.0.1';
const DB_PORT = '5432,5433';
```

---

## 5. Primary Failure Simulation & Standby Promotion

1. **Simulate Primary failure:** *(adjust `18` to your installed PostgreSQL major version)*
   ```powershell
   pg_ctl -D "C:\Program Files\PostgreSQL\18\data" stop -m immediate
   ```
2. **Promote Standby to Primary:**
   ```powershell
   pg_ctl -D "C:\pg_standby" promote
   ```
3. **Verify promotion on `port 5433`:**
   ```sql
   SELECT pg_is_in_recovery(); -- now returns false
   ```
4. **Verify VeriScholar connectivity:** Refresh the web app (or open **Monitor → DB & Trigger Monitor**)—PDO automatically routes read/write traffic to `port 5433` with zero code changes.

---

## 6. Two-Laptop LAN / Wi-Fi Setup

When running Primary on **Laptop A** (`<LAPTOP_A_IP>`) and Standby on **Laptop B** (`<LAPTOP_B_IP>`):

1. **Allow PostgreSQL in Windows Firewall on both laptops** (Admin PowerShell):
   ```powershell
   New-NetFirewallRule -DisplayName "PostgreSQL 5432" -Direction Inbound -Protocol TCP -LocalPort 5432 -Action Allow
   ```
2. **On Laptop A `pg_hba.conf`** (before running `pg_basebackup` so Laptop B inherits the rules):
   ```text
   host    replication     replicator      <LAPTOP_B_IP>/32        scram-sha-256
   host    verischolar     all             <LAPTOP_A_IP>/32        scram-sha-256
   host    verischolar     all             <LAPTOP_B_IP>/32        scram-sha-256
   ```
3. **On Laptop B**, clone from `<LAPTOP_A_IP>` (both laptops can use port `5432`):
   ```powershell
   pg_basebackup -h <LAPTOP_A_IP> -p 5432 -U replicator -D "C:\pg_standby" -Fp -Xs -P -R
   ```
   Set `listen_addresses = '*'`, `port = 5432`, and `hot_standby = on` in `C:\pg_standby\postgresql.conf`, then start it with `pg_ctl -D "C:\pg_standby" -l "C:\pg_standby\standby.log" start`.
4. **On the Web Server laptop's `config/config.php`**:
   ```php
   const DB_HOST = '<LAPTOP_A_IP>,<LAPTOP_B_IP>';
   const DB_PORT = '5432,5432';
   ```
   When Laptop A goes down and Laptop B is promoted (`pg_ctl -D "C:\pg_standby" promote`), VeriScholar automatically fails over to `<LAPTOP_B_IP>:5432`.
