//! PHP process monitor.
//!
//! This is step 1 of a PHP profiler: it finds PHP / PHP-FPM worker
//! processes and shows how much CPU and memory each one uses. That already
//! answers questions like "is one FPM worker leaking memory?" or
//! "how many workers are busy?".
//!
//! A full profiler (which *function* is slow) is a later step; see the
//! README for how it works.
//!
//! RUST CONCEPTS IN THIS FILE
//! - Iterators: `.filter()`, `.map()`, `.collect()` instead of manual loops
//! - `Option<T>`: a value that might be missing (parent pid, for example)
//! - `to_string_lossy()`: process names are OS strings, which may not be
//!   valid UTF-8, so we convert them carefully
//! - Sorting by a key with `sort_by_key` and `std::cmp::Reverse`

use sysinfo::{ProcessesToUpdate, System};

use crate::system::human_bytes;

/// What we keep about each PHP process.
#[derive(Debug, Clone)]
pub struct PhpProcess {
    pub pid: u32,
    pub parent: Option<u32>,
    pub name: String,
    pub cpu: f32,          // % of one core
    pub memory: u64,       // resident memory in bytes
    pub run_time: u64,     // seconds since the process started
}

/// Find every process whose name contains `pattern` (case-insensitive).
pub fn find(sys: &System, pattern: &str) -> Vec<PhpProcess> {
    let pattern = pattern.to_lowercase();

    let mut list: Vec<PhpProcess> = sys
        .processes()
        .iter()
        .filter(|(_, p)| {
            p.name()
                .to_string_lossy()
                .to_lowercase()
                .contains(&pattern)
        })
        .map(|(pid, p)| PhpProcess {
            pid: pid.as_u32(),
            parent: p.parent().map(|pp| pp.as_u32()),
            name: p.name().to_string_lossy().into_owned(),
            cpu: p.cpu_usage(),
            memory: p.memory(),
            run_time: p.run_time(),
        })
        .collect();

    // Biggest memory users first. `Reverse` flips the order to descending.
    list.sort_by_key(|p| std::cmp::Reverse(p.memory));
    list
}

/// Print a table of PHP processes plus a summary line.
pub async fn report(pattern: &str) -> anyhow::Result<()> {
    let mut sys = System::new_all()?;

    // Same idea as the CPU monitor: CPU % needs two readings.
    tokio::time::sleep(sysinfo::MINIMUM_CPU_UPDATE_INTERVAL).await;
    sys.refresh_processes(ProcessesToUpdate::All, true);

    let procs = find(&sys, pattern);

    if procs.is_empty() {
        println!("No processes matching \"{pattern}\" found.");
        println!("Tip: PHP-FPM workers are often called php-fpm8.3 or php-fpm.");
        return Ok(());
    }

    println!(
        "{:>8} {:>8} {:<20} {:>7} {:>11} {:>9}",
        "PID", "PARENT", "NAME", "CPU %", "MEMORY", "UPTIME"
    );
    for p in &procs {
        // `map_or` gives a default when the Option is None.
        let parent = p.parent.map_or("-".to_string(), |x| x.to_string());
        println!(
            "{:>8} {:>8} {:<20} {:>7.1} {:>11} {:>8}s",
            p.pid,
            parent,
            p.name,
            p.cpu,
            human_bytes(p.memory),
            p.run_time
        );
    }

    // Totals, using iterator adaptors instead of a manual loop.
    let total_mem: u64 = procs.iter().map(|p| p.memory).sum();
    // `fold` starts from 0.0 and adds each value. (Plain `.sum()` on an empty
    // list of floats gives -0.0, which prints as "-0.0".)
    let total_cpu = procs.iter().fold(0.0_f32, |acc, p| acc + p.cpu);
    let busy = procs.iter().filter(|p| p.cpu > 1.0).count();

    println!();
    println!(
        "{} processes, {} busy (>1% CPU), total CPU {:.1}%, total memory {}",
        procs.len(),
        busy,
        total_cpu,
        human_bytes(total_mem)
    );
    Ok(())
}
