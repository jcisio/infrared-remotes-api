PRAGMA foreign_keys = ON;

CREATE TABLE catalog (
    schema_version INTEGER NOT NULL,
    archive_revision TEXT NOT NULL
);
CREATE TABLE command_sets (
    source_path TEXT PRIMARY KEY,
    commands TEXT NOT NULL,
    coverage TEXT NOT NULL
);
CREATE TABLE remotes (
    id TEXT PRIMARY KEY,
    models TEXT NOT NULL,
    source_path TEXT NOT NULL REFERENCES command_sets (source_path),
    evidence TEXT NOT NULL,
    captured_from_remote TEXT,
    import_source TEXT,
    matcher TEXT
);
CREATE INDEX remote_source ON remotes (source_path);
CREATE INDEX named_remotes ON remotes (id) WHERE models <> '[]';
CREATE TABLE appliances (
    id INTEGER PRIMARY KEY,
    brand TEXT NOT NULL,
    model TEXT NOT NULL,
    brand_model_key TEXT NOT NULL,
    model_key TEXT NOT NULL,
    remote_id TEXT REFERENCES remotes (id),
    metadata TEXT NOT NULL,
    confidence TEXT CHECK (confidence IN ('high', 'medium', 'low'))
);
CREATE INDEX devices_brand_model ON appliances (brand_model_key);
CREATE INDEX devices_model ON appliances (model_key);

CREATE INDEX devices_remote ON appliances (remote_id, id);
CREATE VIEW devices AS
SELECT a.*, r.source_path, coalesce(c.coverage, 'missing') AS coverage
FROM appliances a LEFT JOIN remotes r ON r.id = a.remote_id
LEFT JOIN command_sets c ON c.source_path = r.source_path;
CREATE VIEW catalog_aliases AS
SELECT a.id AS device_id, r.models AS remote_models,
       r.captured_from_remote, r.import_source, r.matcher
FROM remotes r CROSS JOIN appliances a ON a.remote_id = r.id WHERE r.models <> '[]';

CREATE TABLE signals (
    id INTEGER PRIMARY KEY,
    source_path TEXT NOT NULL REFERENCES command_sets (source_path),
    command TEXT NOT NULL,
    frame INTEGER NOT NULL,
    timings TEXT NOT NULL
);
CREATE INDEX signals_source_command ON signals (source_path, command);
CREATE TABLE fingerprints (
    fingerprint TEXT NOT NULL,
    signal_id INTEGER NOT NULL REFERENCES signals (id),
    PRIMARY KEY (fingerprint, signal_id)
) WITHOUT ROWID;

CREATE TABLE decoded_signals (
    protocol TEXT NOT NULL,
    address INTEGER NOT NULL,
    code INTEGER NOT NULL,
    source_path TEXT NOT NULL REFERENCES command_sets (source_path),
    command TEXT NOT NULL,
    PRIMARY KEY (protocol, address, code, source_path, command)
) WITHOUT ROWID;
