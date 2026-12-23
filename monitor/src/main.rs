//! rust-server-monitor: a learning project.
//!
//! Commands:
//!   system   live CPU + memory usage of the whole server
//!   php      CPU + memory of PHP / PHP-FPM worker processes
//!   mysql    slowest queries from MySQL's performance_schema
//!   postgres slowest queries from PostgreSQL's pg_stat_statements
//!   record   save system, PHP and MySQL metrics to PostgreSQL
//!   serve    HTTP /metrics endpoint (Prometheus format)
//!   api      example HTTP client requests (GET + POST JSON)
//!
//! RUST CONCEPTS IN THIS FILE
//! - `mod` declares a module; each one lives in src/<name>.rs
//! - `#[derive(Parser)]` makes clap generate the CLI parser from a struct
//! - `enum` with data: each subcommand carries its own options
//! - `match` must handle every enum variant (the compiler checks this)
//! - `anyhow::Result` lets us use `?` to pass errors up without boilerplate

mod api;
mod metrics;
mod mysql;
mod php;
mod postgres;
mod storage;
mod system;

use clap::{Parser, Subcommand};

#[derive(Parser)]
#[command(name = "rsm", about = "A small server monitor written in Rust")]
struct Cli {
    #[command(subcommand)]
    command: Command,
}

#[derive(Subcommand)]
enum Command {
    /// Show CPU and memory usage, refreshing every N seconds
    System {
        #[arg(short, long, default_value_t = 2)]
        interval: u64,
        /// Stop after this many refreshes (0 = run forever)
        #[arg(short, long, default_value_t = 0)]
        count: u32,
    },
    /// Show PHP / PHP-FPM processes and their resource use
    Php {
        /// Part of the process name to look for
        #[arg(short, long, default_value = "php")]
        name: String,
    },
    /// Show the slowest queries recorded by MySQL
    Mysql {
        /// e.g. mysql://user:password@127.0.0.1:3306/
        #[arg(short, long, env = "MYSQL_URL")]
        url: String,
        #[arg(short, long, default_value_t = 10)]
        limit: u32,
    },
    /// Show the slowest queries recorded by PostgreSQL (pg_stat_statements)
    Postgres {
        /// e.g. postgres://user:password@127.0.0.1:5432/dbname
        #[arg(short, long, env = "DATABASE_URL")]
        url: String,
        #[arg(short, long, default_value_t = 10)]
        limit: i64,
    },
    /// Save system, PHP and MySQL metrics to PostgreSQL every N seconds
    Record {
        /// Where to save, e.g. postgres://user:password@127.0.0.1:5432/monitor
        #[arg(short, long, env = "DATABASE_URL")]
        database_url: String,
        /// Also record the top MySQL queries (optional)
        #[arg(short, long, env = "MYSQL_URL")]
        mysql_url: Option<String>,
        /// How many MySQL queries to save per reading
        #[arg(long, default_value_t = 10)]
        mysql_limit: u32,
        /// Part of the process name to treat as PHP
        #[arg(short, long, default_value = "php")]
        php_name: String,
        /// Seconds between readings
        #[arg(short, long, default_value_t = 60)]
        interval: u64,
        /// Stop after this many readings (0 = run forever)
        #[arg(short, long, default_value_t = 0)]
        count: u32,
    },
    /// Serve metrics at http://<addr>/metrics for Prometheus
    Serve {
        #[arg(short, long, default_value = "127.0.0.1:9100")]
        addr: String,
    },
     
}

// `#[tokio::main]` turns `main` into an async function running on the
// Tokio runtime. We need async for the MySQL client and the web server.
#[tokio::main]
async fn main() -> anyhow::Result<()> {
    let cli = Cli::parse();

    match cli.command {
        Command::System { interval, count } => system::watch(interval, count).await,
        Command::Php { name } => php::report(&name).await,
        Command::Mysql { url, limit } => mysql::report(&url, limit).await,
        Command::Postgres { url, limit } => postgres::report(&url, limit).await,
        Command::Record {
            database_url,
            mysql_url,
            mysql_limit,
            php_name,
            interval,
            count,
        } => {
            storage::record(storage::RecordOptions {
                database_url,
                mysql_url,
                mysql_limit,
                php_name,
                interval,
                count,
            })
            .await
        }
        Command::Serve { addr } => metrics::serve(&addr).await,
    }
}
