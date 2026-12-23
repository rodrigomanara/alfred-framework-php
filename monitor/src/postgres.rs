//! PostgreSQL query profiler.
//!
//! Postgres records statistics for every query shape in the
//! `pg_stat_statements` view (an extension that ships with Postgres).
//! We read the top N by total execution time.
//!
//! Setup (once, as a superuser):
//!   1. In postgresql.conf:  shared_preload_libraries = 'pg_stat_statements'
//!      then restart Postgres.
//!   2. In your database:    CREATE EXTENSION IF NOT EXISTS pg_stat_statements;
//!   3. Monitoring user:     GRANT pg_read_all_stats TO monitor;
//!
//! Needs Postgres 13+ (the column names changed in 13).
//!
//! RUST CONCEPTS IN THIS FILE
//! - Spawning the connection as a background task: tokio-postgres splits a
//!   connection into a `Client` (you send queries) and a `Connection` (does
//!   the actual network I/O), which must be polled with `tokio::spawn`
//! - `row.get::<_, T>(index)`: reading typed columns from a row
//! - `$1` placeholders: Postgres's way of passing query parameters safely

use tokio_postgres::NoTls;

/// One row of our report.
#[derive(Debug)]
pub struct QueryStat {
    pub database: Option<String>,
    pub query: String,
    pub calls: i64,
    pub total_ms: f64,
    pub avg_ms: f64,
    pub rows: i64,
    pub cache_hit_pct: f64,
}

/// Open a connection. `url` looks like
/// postgres://user:password@127.0.0.1:5432/dbname
pub async fn connect(url: &str) -> anyhow::Result<tokio_postgres::Client> {
    let (client, connection) = tokio_postgres::connect(url, NoTls).await?;

    // The connection object does the talking to the server; it has to run
    // somewhere, so we give it its own task. It finishes when `client` is
    // dropped.
    tokio::spawn(async move {
        if let Err(e) = connection.await {
            eprintln!("postgres connection error: {e}");
        }
    });

    Ok(client)
}

pub async fn top_queries(url: &str, limit: i64) -> anyhow::Result<Vec<QueryStat>> {
    let client = connect(url).await?;

    let sql = r#"
        SELECT d.datname,
               LEFT(s.query, 120),
               s.calls,
               s.total_exec_time,
               s.mean_exec_time,
               s.rows,
               CASE WHEN s.shared_blks_hit + s.shared_blks_read = 0 THEN 100.0
                    ELSE 100.0 * s.shared_blks_hit / (s.shared_blks_hit + s.shared_blks_read)
               END::float8
        FROM pg_stat_statements s
        LEFT JOIN pg_database d ON d.oid = s.dbid
        ORDER BY s.total_exec_time DESC
        LIMIT $1
    "#;

    let rows = client.query(sql, &[&limit]).await?;

    // Postgres already reports times in milliseconds.
    let stats = rows
        .iter()
        .map(|row| QueryStat {
            database: row.get(0),
            query: row.get::<_, Option<String>>(1).unwrap_or_default(),
            calls: row.get(2),
            total_ms: row.get(3),
            avg_ms: row.get(4),
            rows: row.get(5),
            cache_hit_pct: row.get(6),
        })
        .collect();

    Ok(stats)
}

pub async fn report(url: &str, limit: i64) -> anyhow::Result<()> {
    let stats = top_queries(url, limit).await?;

    if stats.is_empty() {
        println!("No statements recorded yet. Run some queries and try again.");
        return Ok(());
    }

    for (i, q) in stats.iter().enumerate() {
        println!(
            "#{:<2} [{}] {}",
            i + 1,
            q.database.as_deref().unwrap_or("-"),
            q.query.split_whitespace().collect::<Vec<_>>().join(" ")
        );
        println!(
            "    calls {:<8} total {:>10.1} ms   avg {:>8.2} ms   rows {}   cache hit {:.1}%",
            q.calls, q.total_ms, q.avg_ms, q.rows, q.cache_hit_pct
        );

        // Low cache hit ratio means the query reads a lot from disk.
        if q.cache_hit_pct < 90.0 {
            println!("    ! only {:.1}% of blocks came from cache, check indexes / shared_buffers", q.cache_hit_pct);
        }
    }
    Ok(())
}
