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
CREATE TABLE devices (
    id INTEGER PRIMARY KEY,
    brand TEXT NOT NULL,
    model TEXT NOT NULL,
    brand_model_key TEXT NOT NULL,
    model_key TEXT NOT NULL,
    source_path TEXT REFERENCES command_sets (source_path),
    coverage TEXT NOT NULL,
    metadata TEXT NOT NULL
);
CREATE INDEX devices_brand_model ON devices (brand_model_key);
CREATE INDEX devices_model ON devices (model_key);
