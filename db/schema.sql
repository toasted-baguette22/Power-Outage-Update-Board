-- Power Outage Update Board - SQLite schema (Assignment 2)
-- All timestamps are stored as UTC ISO-8601 text, e.g. 2026-11-29T16:30:00Z.

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS zones (
  code TEXT PRIMARY KEY,
  name TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS services (
  key   TEXT PRIMARY KEY,
  label TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS outages (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  zone_code     TEXT    NOT NULL REFERENCES zones(code),
  reporter_name TEXT    NOT NULL CHECK (length(reporter_name) BETWEEN 2 AND 60),
  email         TEXT    NOT NULL DEFAULT '',
  severity      TEXT    NOT NULL CHECK (severity IN ('partial', 'full')),
  description   TEXT    NOT NULL CHECK (length(description) BETWEEN 10 AND 280),
  started_at    TEXT    NOT NULL,
  status        TEXT    NOT NULL DEFAULT 'reported'
                CHECK (status IN ('reported', 'verified', 'crew', 'restored')),
  etr_at        TEXT,
  etr_note      TEXT    NOT NULL DEFAULT '',
  restored_at   TEXT,
  owner_token   TEXT    NOT NULL,          -- random per-session id of the creator
  created_at    TEXT    NOT NULL,
  updated_at    TEXT    NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_outages_zone   ON outages(zone_code);
CREATE INDEX IF NOT EXISTS idx_outages_status ON outages(status);

CREATE TABLE IF NOT EXISTS outage_services (
  outage_id   INTEGER NOT NULL REFERENCES outages(id) ON DELETE CASCADE,
  service_key TEXT    NOT NULL REFERENCES services(key),
  PRIMARY KEY (outage_id, service_key)
);

CREATE TABLE IF NOT EXISTS confirmations (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  outage_id  INTEGER NOT NULL REFERENCES outages(id) ON DELETE CASCADE,
  voter_token TEXT   NOT NULL,
  created_at TEXT    NOT NULL,
  UNIQUE (outage_id, voter_token)           -- one confirmation per session per report
);

CREATE TABLE IF NOT EXISTS timeline_events (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  outage_id  INTEGER NOT NULL REFERENCES outages(id) ON DELETE CASCADE,
  event_type TEXT    NOT NULL CHECK (event_type IN ('reported', 'verified', 'crew', 'note', 'restored')),
  message    TEXT    NOT NULL,
  created_at TEXT    NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_timeline_outage ON timeline_events(outage_id, created_at);
