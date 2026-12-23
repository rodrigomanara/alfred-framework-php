-- Runs once, when the postgres service starts with an empty data volume.
-- pg_stat_statements is preloaded via the service's `command`; this exposes its view
-- in the monitor database so `rsm postgres` can read it.
CREATE EXTENSION IF NOT EXISTS pg_stat_statements;
