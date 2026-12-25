<?php
declare(strict_types=1);

/** Creates the license tables and the extra track columns if they are missing. Safe to call repeatedly. */
function license_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo = db();
    $has = static function (string $sql) use ($pdo): bool {
        return (int)$pdo->query($sql)->fetchColumn() > 0;
    };

    // Cheap check first, so normal requests run only two small queries
    if (
        $has("SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tracks' AND COLUMN_NAME = 'block_note'")
        && $has("SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'license_links'")
    ) {
        return;
    }

    $tail = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS licensors (
            id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
            name        VARCHAR(190) NOT NULL,
            website     VARCHAR(255) NULL,
            account_url VARCHAR(2048) NULL,
            contact     VARCHAR(255) NULL,
            note        TEXT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_licensors_name (name)
        ) $tail"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS licenses (
            id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
            licensor_id       INT UNSIGNED NOT NULL,
            label             VARCHAR(190) NOT NULL,
            kind              VARCHAR(32) NOT NULL DEFAULT 'purchase',
            reference         VARCHAR(190) NULL,
            tier              VARCHAR(100) NULL,
            purchased_on      DATE NULL,
            valid_from        DATE NULL,
            valid_until       DATE NULL,
            spdx_id           VARCHAR(100) NULL,
            attribution_text  VARCHAR(500) NULL,
            restrictions      TEXT NULL,
            legal_approved_on DATE NULL,
            legal_approved_by VARCHAR(190) NULL,
            validity_status   VARCHAR(32) NOT NULL DEFAULT 'unknown',
            validity_note     VARCHAR(500) NULL,
            note              TEXT NULL,
            created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY ix_licenses_until (valid_until),
            KEY ix_licenses_validity (validity_status),
            CONSTRAINT fk_licenses_licensor FOREIGN KEY (licensor_id) REFERENCES licensors (id) ON DELETE RESTRICT
        ) $tail"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS license_links (
            id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
            license_id      INT UNSIGNED NOT NULL,
            url             VARCHAR(2048) NOT NULL,
            label           VARCHAR(190) NOT NULL,
            doc_type        VARCHAR(32) NOT NULL DEFAULT 'other',
            note            VARCHAR(255) NULL,
            last_checked_on DATE NULL,
            added_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY ix_license_links_license (license_id),
            CONSTRAINT fk_license_links_license FOREIGN KEY (license_id) REFERENCES licenses (id) ON DELETE CASCADE
        ) $tail"
    );

    $pdo->exec(
        'ALTER TABLE tracks
            ADD COLUMN IF NOT EXISTS license_id INT UNSIGNED NULL,
            ADD COLUMN IF NOT EXISTS blocked    TINYINT(1) NOT NULL DEFAULT 0,
            ADD COLUMN IF NOT EXISTS block_note VARCHAR(500) NULL,
            ADD INDEX IF NOT EXISTS ix_tracks_license (license_id)'
    );

    // A named foreign key with IF NOT EXISTS still fails on a second run, so check explicitly
    if (!$has("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
               WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'tracks' AND CONSTRAINT_NAME = 'fk_tracks_license'")) {
        $pdo->exec(
            'ALTER TABLE tracks
                ADD CONSTRAINT fk_tracks_license FOREIGN KEY (license_id) REFERENCES licenses (id) ON DELETE RESTRICT'
        );
    }
}