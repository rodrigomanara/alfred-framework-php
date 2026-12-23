//! MySQL query profiler.
//!
//! MySQL already records statistics for every query shape ("digest") in
//! performance_schema. We read the top N by total time spent.
//!
//! Needs MySQL 5.7+ / 8.x (or MariaDB 10.5+ with performance_schema=ON),
//! and a user with: GRANT SELECT ON performance_schema.* TO 'monitor'@'%';
//!
//! RUST CONCEPTS IN THIS FILE
//! - `async` / `.await`: talking to a database over the network without
//!   blocking a thread
//! - Tuples: each row comes back as a tuple matching the SELECT columns
//! - `Option<String>` for SQL columns that can be NULL
//! - Constants with `const`
//! - The `?` operator: returns early with the error if something fails

use mysql_async::prelude::*;

/// performance_schema measures time in picoseconds (10^-12 s).
const PICOS_PER_MS: f64 = 1_000_000_000.0;

/// One row of our report.
#[derive(Debug)]
pub struct QueryStat {
    pub schema: Option<String>,
    pub query: Option<String>,
    pub calls: u64,
    pub total_ms: f64,
    pub avg_ms: f64,
    pub rows_examined: u64,
    pub rows_sent: u64,
    pub no_index_used: u64,
}

pub async fn top_queries(url: &str, limit: u32) -> anyhow::Result<Vec<QueryStat>> {
    let pool = mysql_async::Pool::new(url);
    let mut conn = pool.get_conn().await?;

    // `r#"..."#` is a raw string: no need to escape quotes or newlines.
    let sql = r#"
        SELECT SCHEMA_NAME,
               LEFT(DIGEST_TEXT, 120),
               COUNT_STAR,
               SUM_TIMER_WAIT,
               AVG_TIMER_WAIT,
               SUM_ROWS_EXAMINED,
               SUM_ROWS_SENT,
               SUM_NO_INDEX_USED
        FROM performance_schema.events_statements_summary_by_digest
        WHERE DIGEST_TEXT IS NOT NULL
        ORDER BY SUM_TIMER_WAIT DESC
        LIMIT ?
    "#;

    // `exec_map` runs the query with parameters and turns each row
    // (a tuple) into a QueryStat using the closure.
    let stats = conn
        .exec_map(
            sql,
            (limit,),
            |(schema, query, calls, total, avg, examined, sent, no_index): (
                Option<String>,
                Option<String>,
                u64,
                u64,
                u64,
                u64,
                u64,
                u64,
            )| QueryStat {
                schema,
                query,
                calls,
                total_ms: total as f64 / PICOS_PER_MS,
                avg_ms: avg as f64 / PICOS_PER_MS,
                rows_examined: examined,
                rows_sent: sent,
                no_index_used: no_index,
            },
        )
        .await?;

    drop(conn); // give the connection back before closing the pool
    pool.disconnect().await?;
    Ok(stats)
}

pub async fn report(url: &str, limit: u32) -> anyhow::Result<()> {
    let stats = top_queries(url, limit).await?;

    if stats.is_empty() {
        println!("No statements recorded. Is performance_schema enabled?");
        return Ok(());
    }

    for (i, q) in stats.iter().enumerate() {
        println!(
            "#{:<2} [{}] {}",
            i + 1,
            q.schema.as_deref().unwrap_or("-"),
            q.query.as_deref().unwrap_or("?")
        );
        println!(
            "    calls {:<8} total {:>10.1} ms   avg {:>8.2} ms   rows examined/sent {}/{}",
            q.calls, q.total_ms, q.avg_ms, q.rows_examined, q.rows_sent
        );

        // A simple hint: lots of rows read for few rows returned, or no
        // index at all, usually means an index is missing.
        if q.no_index_used > 0 {
            println!("    ! ran {} times without using an index", q.no_index_used);
        }
        if q.rows_sent > 0 && q.rows_examined / q.rows_sent > 100 {
            println!(
                "    ! examines {}x more rows than it returns, check indexes",
                q.rows_examined / q.rows_sent
            );
        }
    }
    Ok(())
}
