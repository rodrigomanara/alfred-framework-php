# src/mysql.rs

- PICOS_PER_MS · constant · L20-L20 — const PICOS_PER_MS: f64 = 1_000_000_000.0;
- QueryStat · struct · L24-L33 — pub struct QueryStat
- top_queries · function · L35-L86 — pub async fn top_queries(url: &str, limit: u32) -> anyhow::Result<Vec<QueryStat>>
- report · function · L88-L121 — pub async fn report(url: &str, limit: u32) -> anyhow::Result<()>
