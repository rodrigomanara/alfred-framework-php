# src/system.rs

- Snapshot · struct · L17-L25 — pub struct Snapshot
- mem_percent · function · L29-L34 — pub fn mem_percent(&self) -> f64
- snapshot · function · L40-L57 — pub fn snapshot(sys: &mut System) -> Snapshot
- human_bytes · function · L60-L69 — pub fn human_bytes(bytes: u64) -> String
- UNITS · constant · L61-L61 — const UNITS: [&str; 5] = ["B", "KiB", "MiB", "GiB", "TiB"];
- bar · function · L72-L76 — fn bar(percent: f64, width: usize) -> String
- watch · function · L79-L124 — pub async fn watch(interval: u64, count: u32) -> anyhow::Result<()>
- tests · module · L128-L144 — mod tests
- human_bytes_picks_the_right_unit · function · L132-L136 — fn human_bytes_picks_the_right_unit()
- bar_never_overflows · function · L139-L143 — fn bar_never_overflows()
