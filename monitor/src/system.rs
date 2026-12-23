//! Whole-server CPU and memory monitoring.
//!
//! RUST CONCEPTS IN THIS FILE
//! - `struct` to group related data, `impl` to attach functions to it
//! - `pub` makes items visible to other modules (everything is private by default)
//! - `&mut` borrows: `snapshot` needs to *change* `sys` (refresh it), so it
//!   takes a mutable reference instead of taking ownership
//! - Integer types: u64 for byte counts, f32 for percentages
//! - Closures: `|cpu| cpu.usage()` is a small inline function

use std::time::Duration;
use sysinfo::System;

/// One reading of the server's state.
/// `Debug` lets us print it with {:?}; `Clone` lets us copy it.
#[derive(Debug, Clone)]
pub struct Snapshot {
    pub cpu_total: f32,      // % across all cores
    pub cpu_per_core: Vec<f32>,
    pub mem_used: u64,       // bytes
    pub mem_total: u64,      // bytes
    pub swap_used: u64,
    pub swap_total: u64,
    pub load_avg: [f64; 3],  // 1, 5, 15 minutes (Linux/macOS)
}

impl Snapshot {
    /// Memory use as a percentage. `&self` = read-only access to the struct.
    pub fn mem_percent(&self) -> f64 {
        if self.mem_total == 0 {
            return 0.0;
        }
        self.mem_used as f64 / self.mem_total as f64 * 100.0
    }
}

/// Take a reading. CPU usage is "how busy since the last refresh",
/// so the caller must refresh at least twice with a pause in between
/// before the CPU numbers mean anything.
pub fn snapshot(sys: &mut System) -> Snapshot {
    sys.refresh_cpu_usage();
    sys.refresh_memory();

    // load_average() returns a Result because it isn't available on every
    // OS (e.g. Windows). `unwrap_or_default()` uses zeros if it fails.
    let load = System::load_average().unwrap_or_default();

    Snapshot {
        cpu_total: sys.global_cpu_usage(),
        cpu_per_core: sys.cpus().iter().map(|cpu| cpu.usage()).collect(),
        mem_used: sys.used_memory(),
        mem_total: sys.total_memory(),
        swap_used: sys.used_swap(),
        swap_total: sys.total_swap(),
        load_avg: [load.one, load.five, load.fifteen],
    }
}

/// Turn bytes into something readable, e.g. 1536 -> "1.5 KiB".
pub fn human_bytes(bytes: u64) -> String {
    const UNITS: [&str; 5] = ["B", "KiB", "MiB", "GiB", "TiB"];
    let mut value = bytes as f64;
    let mut unit = 0;
    while value >= 1024.0 && unit < UNITS.len() - 1 {
        value /= 1024.0;
        unit += 1;
    }
    format!("{value:.1} {}", UNITS[unit])
}

/// Draw a text bar like [#######-------------] for a percentage.
fn bar(percent: f64, width: usize) -> String {
    let filled = ((percent / 100.0) * width as f64).round() as usize;
    let filled = filled.min(width); // never more than the bar width
    format!("[{}{}]", "#".repeat(filled), "-".repeat(width - filled))
}

/// Print a reading every `interval` seconds.
pub async fn watch(interval: u64, count: u32) -> anyhow::Result<()> {
    let mut sys = System::new_all()?;

    // First refresh only sets the baseline for CPU usage.
    sys.refresh_cpu_usage();
    tokio::time::sleep(sysinfo::MINIMUM_CPU_UPDATE_INTERVAL).await;

    let mut shown = 0;
    loop {
        let s = snapshot(&mut sys);

        println!("---------------------------------------------");
        println!(
            "CPU  {} {:5.1}%   load {:.2} {:.2} {:.2}",
            bar(s.cpu_total as f64, 20),
            s.cpu_total,
            s.load_avg[0],
            s.load_avg[1],
            s.load_avg[2]
        );
        println!(
            "MEM  {} {:5.1}%   {} / {}",
            bar(s.mem_percent(), 20),
            s.mem_percent(),
            human_bytes(s.mem_used),
            human_bytes(s.mem_total)
        );
        if s.swap_total > 0 {
            println!(
                "SWAP {} / {}",
                human_bytes(s.swap_used),
                human_bytes(s.swap_total)
            );
        }
        // `enumerate` gives (index, value) pairs.
        for (i, usage) in s.cpu_per_core.iter().enumerate() {
            println!("  core {i:<2} {} {usage:5.1}%", bar(*usage as f64, 20));
        }

        shown += 1;
        if count != 0 && shown >= count {
            return Ok(());
        }
        tokio::time::sleep(Duration::from_secs(interval)).await;
    }
}

// Unit tests live next to the code. Run them with `cargo test`.
#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn human_bytes_picks_the_right_unit() {
        assert_eq!(human_bytes(500), "500.0 B");
        assert_eq!(human_bytes(1536), "1.5 KiB");
        assert_eq!(human_bytes(1024 * 1024 * 1024), "1.0 GiB");
    }

    #[test]
    fn bar_never_overflows() {
        assert_eq!(bar(0.0, 4), "[----]");
        assert_eq!(bar(50.0, 4), "[##--]");
        assert_eq!(bar(150.0, 4), "[####]");
    }
}
