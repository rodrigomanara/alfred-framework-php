//! Save metrics to PostgreSQL so you can look at history later.
//!
//! The `record` command takes a reading every N seconds and writes:
//!   system_metrics       one row per reading (CPU, memory, swap, load)
//!   php_process_metrics  one row per PHP process per reading
//!   mysql_query_metrics  the top N MySQL queries per reading (optional)
//!
//! Every row carries `recorded_at` and `host`, so several servers can
//! write into the same database. All rows of one reading share the same
//! `recorded_at` because they are written in one transaction, and
//! Postgres's `now()` is fixed for the whole transaction.
//!
//! Note: MySQL's performance_schema numbers are running totals since MySQL
//! started. To see "what happened in the last minute", subtract the
//! previous reading (e.g. with the SQL window function `lag()`).
//!
//! RUST CONCEPTS IN THIS FILE
//! - Transactions: `client.transaction()` borrows the client mutably;
//!   nothing is saved until `tx.commit()`. If we return early with `?`,
//!   the transaction is dropped and rolled back automatically.
//! - Integer casts with `as`: Postgres has no unsigned types, so our u64
//!   byte counts become i64 (`BIGINT`)
//! - `Option<&str>`: the MySQL URL is optional
//! - Recovering from errors in a long-running loop instead of exiting

use std::time::Duration;

use sysinfo::{ProcessesToUpdate, System};
use tokio_postgres::Client;

use crate::{mysql, php, postgres, system};

/// Tables are created on startup if they don't exist yet.
const SCHEMA: &str = r#"
    CREATE TABLE IF NOT EXISTS system_metrics (
        id               BIGSERIAL PRIMARY KEY,
        recorded_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
        host             TEXT NOT NULL,
        cpu_percent      REAL NOT NULL,
        mem_used_bytes   BIGINT NOT NULL,
        mem_total_bytes  BIGINT NOT NULL,
        swap_used_bytes  BIGINT NOT NULL,
        swap_total_bytes BIGINT NOT NULL,
        load1            DOUBLE PRECISION NOT NULL,
        load5            DOUBLE PRECISION NOT NULL,
        load15           DOUBLE PRECISION NOT NULL
    );
    CREATE INDEX IF NOT EXISTS system_metrics_host_time
        ON system_metrics (host, recorded_at);

    CREATE TABLE IF NOT EXISTS php_process_metrics (
        id            BIGSERIAL PRIMARY KEY,
        recorded_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
        host          TEXT NOT NULL,
        pid           BIGINT NOT NULL,
        parent_pid    BIGINT,
        name          TEXT NOT NULL,
        cpu_percent   REAL NOT NULL,
        memory_bytes  BIGINT NOT NULL,
        run_time_secs BIGINT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS php_process_metrics_host_time
        ON php_process_metrics (host, recorded_at);

    CREATE TABLE IF NOT EXISTS mysql_query_metrics (
        id            BIGSERIAL PRIMARY KEY,
        recorded_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
        host          TEXT NOT NULL,
        schema_name   TEXT,
        query         TEXT,
        calls         BIGINT NOT NULL,
        total_ms      DOUBLE PRECISION NOT NULL,
        avg_ms        DOUBLE PRECISION NOT NULL,
        rows_examined BIGINT NOT NULL,
        rows_sent     BIGINT NOT NULL,
        no_index_used BIGINT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS mysql_query_metrics_host_time
        ON mysql_query_metrics (host, recorded_at);
"#;

/// Settings for the `record` command.
pub struct RecordOptions {
    pub database_url: String,
    pub mysql_url: Option<String>,
    pub mysql_limit: u32,
    pub php_name: String,
    pub interval: u64,
    pub count: u32,
}

/// Connect and make sure the tables exist.
async fn connect(url: &str) -> anyhow::Result<Client> {
    let client = postgres::connect(url).await?;
    // `batch_execute` runs several statements separated by `;`.
    client.batch_execute(SCHEMA).await?;
    Ok(client)
}

/// Take readings forever (or `count` times) and save them.
pub async fn record(opts: RecordOptions) -> anyhow::Result<()> {
    let host = System::host_name().unwrap_or_else(|_| "unknown".into());
    let mut client = connect(&opts.database_url).await?;
    println!(
        "Recording metrics for host \"{host}\" every {}s (Ctrl+C to stop)",
        opts.interval
    );

    let mut sys = System::new_all()?;
    // Baseline reading so the first CPU numbers are meaningful.
    sys.refresh_cpu_usage();
    sys.refresh_processes(ProcessesToUpdate::All, true);
    tokio::time::sleep(sysinfo::MINIMUM_CPU_UPDATE_INTERVAL).await;

    let mut done = 0;
    loop {
        // If Postgres restarted, the old connection is dead: open a new one.
        if client.is_closed() {
            match connect(&opts.database_url).await {
                Ok(c) => client = c,
                Err(e) => eprintln!("postgres reconnect failed: {e:#}"),
            }
        }

        // A failed reading is reported, but the recorder keeps running.
        match record_once(&mut client, &mut sys, &host, &opts).await {
            Ok(summary) => println!("{summary}"),
            Err(e) => eprintln!("saving metrics failed: {e:#}"),
        }

        done += 1;
        if opts.count != 0 && done >= opts.count {
            return Ok(());
        }
        tokio::time::sleep(Duration::from_secs(opts.interval)).await;
    }
}

/// Take one reading of everything and save it in a single transaction.
async fn record_once(
    client: &mut Client,
    sys: &mut System,
    host: &str,
    opts: &RecordOptions,
) -> anyhow::Result<String> {
    // Collect first, then write, so the transaction stays short.
    let snap = system::snapshot(sys);
    sys.refresh_processes(ProcessesToUpdate::All, true);
    let procs = php::find(sys, &opts.php_name);

    // MySQL is optional, and if it is down we still save the rest.
    let queries = match &opts.mysql_url {
        Some(url) => match mysql::top_queries(url, opts.mysql_limit).await {
            Ok(q) => q,
            Err(e) => {
                eprintln!("mysql: {e:#}");
                Vec::new()
            }
        },
        None => Vec::new(),
    };

    let tx = client.transaction().await?;

    tx.execute(
        "INSERT INTO system_metrics
            (host, cpu_percent, mem_used_bytes, mem_total_bytes,
             swap_used_bytes, swap_total_bytes, load1, load5, load15)
         VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9)",
        &[
            &host,
            &snap.cpu_total,
            &(snap.mem_used as i64),
            &(snap.mem_total as i64),
            &(snap.swap_used as i64),
            &(snap.swap_total as i64),
            &snap.load_avg[0],
            &snap.load_avg[1],
            &snap.load_avg[2],
        ],
    )
    .await?;

    // Prepare once, run many times: Postgres parses the SQL only once.
    let php_stmt = tx
        .prepare(
            "INSERT INTO php_process_metrics
                (host, pid, parent_pid, name, cpu_percent, memory_bytes, run_time_secs)
             VALUES ($1, $2, $3, $4, $5, $6, $7)",
        )
        .await?;
    for p in &procs {
        tx.execute(
            &php_stmt,
            &[
                &host,
                &(p.pid as i64),
                &p.parent.map(|pp| pp as i64),
                &p.name,
                &p.cpu,
                &(p.memory as i64),
                &(p.run_time as i64),
            ],
        )
        .await?;
    }

    let mysql_stmt = tx
        .prepare(
            "INSERT INTO mysql_query_metrics
                (host, schema_name, query, calls, total_ms, avg_ms,
                 rows_examined, rows_sent, no_index_used)
             VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9)",
        )
        .await?;
    for q in &queries {
        tx.execute(
            &mysql_stmt,
            &[
                &host,
                &q.schema,
                &q.query,
                &(q.calls as i64),
                &q.total_ms,
                &q.avg_ms,
                &(q.rows_examined as i64),
                &(q.rows_sent as i64),
                &(q.no_index_used as i64),
            ],
        )
        .await?;
    }

    tx.commit().await?;

    Ok(format!(
        "saved: cpu {:.1}%, mem {:.1}%, {} php processes, {} mysql queries",
        snap.cpu_total,
        snap.mem_percent(),
        procs.len(),
        queries.len()
    ))
}
