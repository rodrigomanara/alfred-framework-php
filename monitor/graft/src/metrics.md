# src/metrics.rs

- AppState · struct · L24-L26 — struct AppState
- Shared · type · L28-L28 — type Shared = Arc<Mutex<AppState>>;
- serve · function · L30-L60 — pub async fn serve(addr: &str) -> anyhow::Result<()>
- metrics_handler · function · L63-L99 — async fn metrics_handler(State(state): State<Shared>) -> String
