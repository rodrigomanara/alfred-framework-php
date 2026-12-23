//! HTTP endpoint that exposes metrics in Prometheus text format, so you can
//! graph them in Grafana.
//!
//!   curl http://127.0.0.1:9100/metrics
//!
//! RUST CONCEPTS IN THIS FILE
//! - Shared state between threads: `Arc<Mutex<T>>`
//!   Arc   = "atomically reference counted": several owners of one value
//!   Mutex = only one task may change the value at a time
//! - `tokio::spawn`: run a background task (refreshing stats) alongside
//!   the web server
//! - `use std::fmt::Write`: lets `writeln!` write into a String

use std::fmt::Write;
use std::sync::{Arc, Mutex};
use std::time::Duration;

use axum::{Router, extract::State, routing::get};
use sysinfo::{ProcessesToUpdate, System};

use crate::php;

/// The state our handler reads. Wrapped in Arc<Mutex<..>> below.
struct AppState {
    sys: System,
}

type Shared = Arc<Mutex<AppState>>;

pub async fn serve(addr: &str) -> anyhow::Result<()> {
    let state: Shared = Arc::new(Mutex::new(AppState {
        sys: System::new_all()?,
    }));

    // Background task: refresh the numbers every 5 seconds so CPU usage
    // is always measured over a real time window.
    let bg = Arc::clone(&state); // cheap: copies the pointer, not the data
    tokio::spawn(async move {
        loop {
            {
                // The lock is released at the end of this block.
                let mut s = bg.lock().unwrap();
                s.sys.refresh_cpu_usage();
                s.sys.refresh_memory();
                s.sys.refresh_processes(ProcessesToUpdate::All, true);
            }
            tokio::time::sleep(Duration::from_secs(5)).await;
        }
    });

    let app = Router::new()
        .route("/", get(|| async { "rust-server-monitor: see /metrics\n" }))
        .route("/metrics", get(metrics_handler))
        .with_state(state);

    let listener = tokio::net::TcpListener::bind(addr).await?;
    println!("Serving metrics on http://{addr}/metrics  (Ctrl+C to stop)");
    axum::serve(listener, app).await?;
    Ok(())
}

/// Build the Prometheus text output.
async fn metrics_handler(State(state): State<Shared>) -> String {
    let s = state.lock().unwrap();
    let sys = &s.sys;
    let mut out = String::new();

    // Reading values directly instead of calling system::snapshot(), which
    // would refresh again and reset the CPU measuring window.
    let load = System::load_average().unwrap_or_default();

    // writeln! into a String can't really fail, so ignoring the result is fine.
    let _ = writeln!(out, "# HELP node_cpu_usage_percent CPU usage across all cores");
    let _ = writeln!(out, "# TYPE node_cpu_usage_percent gauge");
    let _ = writeln!(out, "node_cpu_usage_percent {:.2}", sys.global_cpu_usage());

    let _ = writeln!(out, "# TYPE node_cpu_core_usage_percent gauge");
    for (i, cpu) in sys.cpus().iter().enumerate() {
        let _ = writeln!(out, "node_cpu_core_usage_percent{{core=\"{i}\"}} {:.2}", cpu.usage());
    }

    let _ = writeln!(out, "# TYPE node_memory_used_bytes gauge");
    let _ = writeln!(out, "node_memory_used_bytes {}", sys.used_memory());
    let _ = writeln!(out, "# TYPE node_memory_total_bytes gauge");
    let _ = writeln!(out, "node_memory_total_bytes {}", sys.total_memory());
    let _ = writeln!(out, "# TYPE node_load1 gauge");
    let _ = writeln!(out, "node_load1 {:.2}", load.one);

    // PHP processes, summed.
    let procs = php::find(sys, "php");
    let _ = writeln!(out, "# TYPE php_processes gauge");
    let _ = writeln!(out, "php_processes {}", procs.len());
    let _ = writeln!(out, "# TYPE php_memory_bytes gauge");
    let _ = writeln!(out, "php_memory_bytes {}", procs.iter().map(|p| p.memory).sum::<u64>());
    let _ = writeln!(out, "# TYPE php_cpu_usage_percent gauge");
    let _ = writeln!(out, "php_cpu_usage_percent {:.2}", procs.iter().fold(0.0_f32, |acc, p| acc + p.cpu));

    out
}
