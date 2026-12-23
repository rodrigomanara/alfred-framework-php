# rust-server-monitor

A small server monitor written in Rust, built as a **learning project**.
Every source file starts with a "RUST CONCEPTS IN THIS FILE" comment, so you
can read the code in order and learn one idea at a time.

It can:

| Command | What it does |
|---|---|
| `system` | Live CPU (total + per core), memory, swap and load average |
| `php` | Lists PHP / PHP-FPM processes with their CPU and memory |
| `mysql` | Shows the slowest queries from MySQL `performance_schema` and flags missing indexes |
| `postgres` | Shows the slowest queries from PostgreSQL `pg_stat_statements` |
| `record` | Saves system, PHP and MySQL metrics to PostgreSQL every N seconds |
| `serve` | Runs a web server with a `/metrics` page for Prometheus/Grafana |

## 1. Install Rust

```bash
curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | sh
```

## 2. Build and run

```bash
cd rust-server-monitor
cargo build            # compile (first time takes a minute)
cargo test             # run the unit tests

cargo run -- system                  # live CPU/memory, Ctrl+C to stop
cargo run -- system --interval 1 --count 5
cargo run -- php                     # all processes with "php" in the name
cargo run -- php --name php-fpm
cargo run -- serve                   # then open http://127.0.0.1:9100/metrics
cargo run -- --help                  # see every option
```

Everything after `--` goes to your program, not to cargo.

For a fast production binary: `cargo build --release`, then copy
`target/release/rust-server-monitor` to your server. It's a single file and
needs nothing else installed.

## 3. Using the MySQL profiler

Create a read-only user for monitoring (run in the MySQL console):

```sql
CREATE USER 'monitor'@'127.0.0.1' IDENTIFIED BY 'choose-a-password';
GRANT SELECT ON performance_schema.* TO 'monitor'@'127.0.0.1';
```

Make sure `performance_schema` is on (it's on by default in MySQL 8; in
MariaDB add `performance_schema=ON` under `[mysqld]` in my.cnf and restart).

```bash
cargo run -- mysql --url mysql://monitor:choose-a-password@127.0.0.1:3306/
# or put the URL in an environment variable:
export MYSQL_URL=mysql://monitor:choose-a-password@127.0.0.1:3306/
cargo run -- mysql --limit 20
```

Example output:

```
#3  [shop] SELECT COUNT ( * ) FROM `orders` WHERE `customer` = ?
    calls 2   total 4.4 ms   avg 2.19 ms   rows examined/sent 40000/2
    ! ran 2 times without using an index
    ! examines 20000x more rows than it returns, check indexes
```

That warning tells you to run `CREATE INDEX idx_customer ON orders(customer);`.

## 3b. Using the PostgreSQL profiler

Enable `pg_stat_statements` (once, as a superuser):

```bash
# postgresql.conf, then restart Postgres:
shared_preload_libraries = 'pg_stat_statements'
```

```sql
CREATE EXTENSION IF NOT EXISTS pg_stat_statements;
CREATE USER monitor WITH PASSWORD 'choose-a-password';
GRANT pg_read_all_stats TO monitor;
```

```bash
cargo run -- postgres --url postgres://monitor:choose-a-password@127.0.0.1:5432/postgres
# or:
export DATABASE_URL=postgres://monitor:choose-a-password@127.0.0.1:5432/postgres
cargo run -- postgres --limit 20
```

## 3c. Saving metrics to PostgreSQL

`record` takes a reading every `--interval` seconds (default 60) and saves it
to PostgreSQL. The tables are created automatically on first run:

| Table | One row per |
|---|---|
| `system_metrics` | reading: CPU, memory, swap, load average |
| `php_process_metrics` | PHP process per reading: pid, CPU, memory, uptime |
| `mysql_query_metrics` | top MySQL query per reading (only with `--mysql-url`) |

Every row has `recorded_at` and `host`, so several servers can share one database.

```sql
CREATE DATABASE monitor;
CREATE USER recorder WITH PASSWORD 'choose-a-password';
ALTER DATABASE monitor OWNER TO recorder;
```

```bash
export DATABASE_URL=postgres://recorder:choose-a-password@127.0.0.1:5432/monitor
export MYSQL_URL=mysql://monitor:choose-a-password@127.0.0.1:3306/   # optional
cargo run -- record --interval 30
```

Example queries:

```sql
-- CPU and memory for the last hour
SELECT recorded_at, cpu_percent, 100.0 * mem_used_bytes / mem_total_bytes AS mem_pct
FROM system_metrics
WHERE recorded_at > now() - interval '1 hour'
ORDER BY recorded_at;

-- PHP memory over time
SELECT recorded_at, count(*) AS workers, sum(memory_bytes) AS total_memory
FROM php_process_metrics
GROUP BY recorded_at ORDER BY recorded_at;
```

MySQL numbers are running totals since MySQL started; compare two readings
(e.g. with `lag()`) to see what happened in between.

## 4. Suggested reading order

1. `src/main.rs` covers modules, structs, enums, `match`, and the CLI.
2. `src/system.rs` covers structs with `impl`, borrowing (`&` / `&mut`), loops and tests.
3. `src/php.rs` covers iterators (`filter`, `map`, `collect`), `Option`, and sorting.
4. `src/mysql.rs` covers `async`/`.await`, the `?` operator, and tuples.
5. `src/metrics.rs` covers `Arc<Mutex<T>>`, background tasks, and a web server.
6. `src/postgres.rs` and `src/storage.rs` cover database connections, transactions, and error recovery.

## 5. Exercises (in order of difficulty)

1. **Disk usage:** add a `disk` command using `sysinfo::Disks`.
2. **Colors:** print the CPU bar in red when it's above 80% (try the `colored` crate).
3. **Alerts:** in `system`, print a warning when memory stays above 90% for 3 readings in a row.
4. **Top processes:** add a `top` command showing the 10 processes using the most CPU.
5. **MySQL metrics:** add MySQL stats (connections, slow queries count from
   `SHOW GLOBAL STATUS`) to the `/metrics` endpoint.
6. **Config file:** read settings from `config.toml` with the `serde` + `toml` crates.
7. **TUI dashboard:** draw live graphs in the terminal with the `ratatui` crate.

## 6. Next big step: a real PHP profiler

The `php` command shows *which process* is busy. A real profiler shows
*which PHP function* is slow. There are two ways to build that in Rust:

- **Sampling profiler (like `phpspy`):** about 100 times a second, read the
  memory of a PHP-FPM worker (`process_vm_readv` on Linux, via the `nix` or
  `remoteprocess` crates). Find PHP's `executor_globals` structure, follow
  the pointer to the current stack frame, and read the function names.
  Count how often each stack appears, and draw a flame graph with the
  `inferno` crate. It needs no changes to PHP, but you must learn PHP's
  internal memory layout, which differs per PHP version.
- **PHP extension in Rust (crate `ext-php-rs`):** PHP loads your Rust code
  and calls it on every function start and end (PHP 8 Observer API), so you
  can time each call exactly. It's simpler to get right, but it adds
  overhead and must be installed in `php.ini`.

Do the exercises above first. They'll teach you the Rust you need for this.
