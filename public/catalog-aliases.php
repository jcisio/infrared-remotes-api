<?php
declare(strict_types=1);

function loadCatalogAliases(SQLite3 $db): void
{
    // Rebuilt catalogs resolve commands and handset metadata at build time.
    if ($db->querySingle("SELECT 1 FROM sqlite_schema WHERE name = 'catalog_aliases'")) {
        return;
    }

    // Older v2 databases and the HTTP fixture have no named remotes.
    $db->exec('CREATE TEMP TABLE catalog_aliases (
        device_id INTEGER PRIMARY KEY, remote_models TEXT, captured_from_remote TEXT,
        import_source TEXT, matcher TEXT
    )');
}
