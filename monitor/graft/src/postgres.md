# src/postgres.rs

- QueryStat · struct · L26-L34 — pub struct QueryStat
- connect · function · L38-L51 — pub async fn connect(url: &str) -> anyhow::Result<tokio_postgres::Client>
- top_queries · function · L53-L89 — pub async fn top_queries(url: &str, limit: i64) -> anyhow::Result<Vec<QueryStat>>
- report · function · L91-L117 — pub async fn report(url: &str, limit: i64) -> anyhow::Result<()>
