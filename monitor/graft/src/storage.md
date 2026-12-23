# src/storage.rs

- SCHEMA · constant · L34-L80 — const SCHEMA: &str = r#"
- RecordOptions · struct · L83-L90 — pub struct RecordOptions
- connect · function · L93-L98 — async fn connect(url: &str) -> anyhow::Result<Client>
- record · function · L101-L137 — pub async fn record(opts: RecordOptions) -> anyhow::Result<()>
- record_once · function · L140-L243 — async fn record_once(
