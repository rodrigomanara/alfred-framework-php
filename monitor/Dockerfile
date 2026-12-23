    # rust-server-monitor ("rsm") for the docker-compose stack.
# Edition 2024 needs Rust >= 1.85; the official image also carries the C toolchain
# that aws-lc-sys / libz-sys (pulled in by reqwest / mysql_async) need to build.
FROM rust:1-bookworm AS build
WORKDIR /build

# Build dependencies first so source edits don't recompile the whole tree.
COPY Cargo.toml Cargo.lock ./
RUN mkdir src && echo 'fn main() {}' > src/main.rs \
    && cargo build --release --locked \
    && rm -rf src target/release/.fingerprint/rust-server-monitor-* \
              target/release/deps/rust_server_monitor-* target/release/rust-server-monitor*

COPY src ./src
# COPY keeps the sources' old mtimes; touch them so cargo doesn't reuse the stub build.
RUN find src -name '*.rs' -exec touch {} + && cargo build --release --locked

FROM debian:bookworm-slim
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates zlib1g \
    && rm -rf /var/lib/apt/lists/*
COPY --from=build /build/target/release/rust-server-monitor /usr/local/bin/rsm

EXPOSE 9100
ENTRYPOINT ["rsm"]
# Must bind 0.0.0.0: the default 127.0.0.1 is unreachable through the port mapping.
CMD ["serve", "--addr", "0.0.0.0:9100"]
