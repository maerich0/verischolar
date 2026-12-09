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

Update `config/config.php` to list both servers so `includes/db.php` automatically adds `target_session_attrs=read-write` and connects to whichever node is currently writable:

```php
const DB_HOST = '127.0.0.1,127.0.0.1';
const DB_PORT = '5432,5433';
```

---

## 5. Primary Failure Simulation & Standby Promotion

1. **Simulate Primary failure:**
   ```powershell
   pg_ctl -D "C:\Program Files\PostgreSQL\16\data" stop -m immediate
   ```
2. **Promote Standby to Primary:**
   ```powershell
   pg_ctl -D "C:\pg_standby" promote
   ```
3. **Verify promotion on `port 5433`:**
   ```sql
   SELECT pg_is_in_recovery(); -- now returns false
   ```
4. **Verify VeriScholar connectivity:** Refresh the web app—PDO automatically routes read/write traffic to `port 5433` with zero code changes.
