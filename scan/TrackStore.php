<?php
declare(strict_types=1);

final class TrackStore
{
    /** @var array<string, PDOStatement> */
    private array $stmts = [];
    private array $tagCache = [];
    private ?int $licenseId = null;
    public int $tagsNew = 0;

    public function __construct(private PDO $pdo, private bool $dry)
    {
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** License assigned to tracks created by this scan. Existing tracks keep their license. */
    public function setLicenseId(?int $id): void
    {
        $this->licenseId = $id;
    }

    private function stmt(string $sql): PDOStatement
    {
        return $this->stmts[$sql] ??= $this->pdo->prepare($sql);
    }

    private function ddl(string $sql, string $msg): void
    {
        if ($this->dry) {
            echo "[Dry run] Would execute: $msg\n";
            return;
        }
        $this->pdo->exec($sql);
        echo $msg . "\n";
    }

    public function begin(): void
    {
        if (!$this->dry) {
            $this->pdo->beginTransaction();
        }
    }

    public function commit(): void
    {
        if (!$this->dry && $this->pdo->inTransaction()) {
            $this->pdo->commit();
        }
    }

    public function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /** Additive schema changes only. */
    public function ensureSchema(): void
    {
        $pdo = $this->pdo;

        if (!$pdo->query("SHOW COLUMNS FROM tracks LIKE 'content_hash'")->fetch()) {
            $this->ddl(
                'ALTER TABLE tracks ADD COLUMN content_hash VARCHAR(80) NULL, ADD INDEX idx_content_hash (content_hash)',
                'Column content_hash created.'
            );
        }

        if (!$pdo->query("SHOW COLUMNS FROM tracks LIKE 'parentId'")->fetch()) {
            $idType = (string)$pdo->query("SHOW COLUMNS FROM tracks LIKE 'id'")->fetch()['Type'];
            $this->ddl(
                "ALTER TABLE tracks ADD COLUMN parentId $idType NULL, ADD INDEX idx_tracks_parent (parentId),
                 ADD CONSTRAINT fk_tracks_parent FOREIGN KEY (parentId) REFERENCES tracks (id)
                 ON DELETE SET NULL ON UPDATE CASCADE",
                'Column parentId created.'
            );
        }

        if (!$pdo->query("SHOW COLUMNS FROM tracks LIKE 'typ'")->fetch()) {
            $this->ddl(
                "ALTER TABLE tracks ADD COLUMN typ ENUM('music','sfx','unknown') NOT NULL DEFAULT 'music', ADD INDEX idx_tracks_typ (typ)",
                'Column typ created (default: music).'
            );
        }

        $newCols = [
            'year'         => 'SMALLINT UNSIGNED NULL',
            'album'        => 'VARCHAR(255) NULL',
            'publisher'    => 'VARCHAR(255) NULL',
            'encoded_by'   => 'VARCHAR(255) NULL',
            'track_number' => 'SMALLINT UNSIGNED NULL',
            'album_artist' => 'VARCHAR(255) NULL',
            'subtitle'     => 'VARCHAR(255) NULL',
        ];
        foreach ($newCols as $col => $def) {
            if (!$this->hasColumn('tracks', $col)) {
                $this->ddl("ALTER TABLE tracks ADD COLUMN `$col` $def", "Column $col created.");
            }
        }

        $nameCol = $pdo->query("SHOW FULL COLUMNS FROM tags WHERE Field = 'name'")->fetch();
        if ($nameCol && !str_ends_with(strtolower((string)$nameCol['Collation']), '_bin')) {
            $null = ($nameCol['Null'] === 'YES') ? 'NULL' : 'NOT NULL';
            $this->ddl(
                "ALTER TABLE tags MODIFY name {$nameCol['Type']} CHARACTER SET utf8mb4 COLLATE utf8mb4_bin $null",
                'tags.name switched to case-sensitive collation (utf8mb4_bin).'
            );
        }
    }

    public function hasColumn(string $table, string $col): bool
    {
        $t = preg_replace('/[^a-z0-9_]/i', '', $table);
        return (bool)$this->pdo->query("SHOW COLUMNS FROM `$t` LIKE " . $this->pdo->quote($col))->fetch();
    }

    /** Known tracks in the path (empty = all), keyed by path_hash. */
    public function loadScope(string $scopeRel): array
    {
        $sql = 'SELECT id, path_hash, size_bytes, mtime, duration_sec, file_hash, content_hash, filename, missing FROM tracks';
        $params = [];
        if ($scopeRel !== '') {
            $sql .= ' WHERE rel_path LIKE ?';
            $params[] = self::likePrefix($scopeRel);
        }
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $db = [];
        foreach ($st as $r) {
            $db[$r['path_hash']] = $r;
        }
        return $db;
    }

    private static function likePrefix(string $scopeRel): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $scopeRel) . '/%';
    }

    public function touch(int $id, string $now): void
    {
        if ($this->dry) {
            return;
        }
        $this->stmt('UPDATE tracks SET missing=0, last_seen=? WHERE id=?')->execute([$now, $id]);
    }

    public function setContent(int $id, ?string $hash, string $now): void
    {
        if ($this->dry) {
            return;
        }
        $this->stmt('UPDATE tracks SET content_hash=?, missing=0, last_seen=? WHERE id=?')->execute([$hash, $now, $id]);
    }

    public function updateTech(int $id, array $f, string $quick, ?string $content, array $m, string $now): void
    {
        if ($this->dry) {
            return;
        }
        $this->stmt(
            'UPDATE tracks SET size_bytes=?, mtime=?, file_hash=?, content_hash=?, missing=0, last_seen=?,
                    duration_sec=COALESCE(?, duration_sec), samplerate=COALESCE(?, samplerate),
                    bitdepth=COALESCE(?, bitdepth), channels=COALESCE(?, channels)
             WHERE id=?'
        )->execute([
            $f['size'], $f['mtime'], $quick, $content, $now,
            $m['duration'], $m['samplerate'], $m['bitdepth'], $m['channels'], $id,
        ]);
    }

    /**
     * Fills only empty ID3 fields; existing (also manual) values stay.
     * The AI flag is only ever raised here, never cleared.
     */
    public function fillTagFields(int $id, array $m): void
    {
        if ($this->dry) {
            return;
        }
        $this->stmt(
            'UPDATE tracks SET `year`=COALESCE(`year`, ?), album=COALESCE(album, ?),
                    publisher=COALESCE(publisher, ?), encoded_by=COALESCE(encoded_by, ?),
                    track_number=COALESCE(track_number, ?), album_artist=COALESCE(album_artist, ?),
                    subtitle=COALESCE(subtitle, ?), ai=IF(? = 1, 1, ai)
             WHERE id=?'
        )->execute([
            $m['year'], $m['album'], $m['publisher'], $m['encoded_by'],
            $m['track_number'], $m['album_artist'], $m['subtitle'],
            !empty($m['ai']) ? 1 : 0, $id,
        ]);
    }

    public function relocate(int $id, string $ph, array $f, string $quick, ?string $content, array $m, string $now): void
    {
        if ($this->dry) {
            return;
        }
        $this->stmt(
            'UPDATE tracks SET path_hash=?, rel_path=?, folder=?, filename=?, ext=?, size_bytes=?, mtime=?,
                    file_hash=?, content_hash=?, missing=0, last_seen=?,
                    duration_sec=COALESCE(duration_sec, ?), samplerate=COALESCE(samplerate, ?),
                    bitdepth=COALESCE(bitdepth, ?), channels=COALESCE(channels, ?)
             WHERE id=?'
        )->execute([
            $ph, $f['rel'], $f['folder'], $f['filename'], $f['ext'], $f['size'], $f['mtime'],
            $quick, $content, $now,
            $m['duration'], $m['samplerate'], $m['bitdepth'], $m['channels'], $id,
        ]);
    }

    public function insert(string $ph, array $f, string $quick, ?string $content, array $m, string $typ, string $now): int
    {
        if ($this->dry) {
            return 0;
        }
        $title = $m['title'] ?? pathinfo($f['filename'], PATHINFO_FILENAME);
        $bpm = ($m['bpm'] !== null && $m['bpm'] > 0 && $m['bpm'] < 400) ? (int)$m['bpm'] : null;

        $cols = 'path_hash, rel_path, folder, filename, ext, size_bytes, mtime, file_hash, content_hash,
                 missing, last_seen, duration_sec, samplerate, bitdepth, channels,
                 title, composer, bpm, musical_key, typ,
                 `year`, album, publisher, encoded_by, track_number, album_artist, subtitle,
                 license_id, ai, parentId';
        $values = implode(',', array_fill(0, 9, '?')) . ',0,' . implode(',', array_fill(0, 19, '?')) . ',NULL';

        $this->stmt("INSERT INTO tracks ($cols) VALUES ($values)")->execute([
            $ph, $f['rel'], $f['folder'], $f['filename'], $f['ext'], $f['size'], $f['mtime'],
            $quick, $content, $now,
            $m['duration'], $m['samplerate'], $m['bitdepth'], $m['channels'],
            $title, $m['composer'], $bpm, $m['key'], $typ,
            $m['year'], $m['album'], $m['publisher'], $m['encoded_by'],
            $m['track_number'], $m['album_artist'], $m['subtitle'],
            $this->licenseId, !empty($m['ai']) ? 1 : 0,
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function markMissing(int $id): void
    {
        if ($this->dry) {
            return;
        }
        $this->stmt('UPDATE tracks SET missing=1 WHERE id=?')->execute([$id]);
    }

    /** Sets typ for all tracks in the path; returns the number of affected rows. */
    public function setTypForScope(string $scopeRel, string $typ): int
    {
        if ($this->dry) {
            return 0;
        }
        if ($scopeRel === '') {
            $st = $this->pdo->prepare('UPDATE tracks SET typ=? WHERE typ <> ?');
            $st->execute([$typ, $typ]);
        } else {
            $st = $this->pdo->prepare('UPDATE tracks SET typ=? WHERE typ <> ? AND rel_path LIKE ?');
            $st->execute([$typ, $typ, self::likePrefix($scopeRel)]);
        }
        return $st->rowCount();
    }

    public function tagId(string $category, string $name): int
    {
        $key = $category . "\0" . $name;
        if (isset($this->tagCache[$key])) {
            return $this->tagCache[$key];
        }
        $st = $this->stmt('SELECT id FROM tags WHERE category = ? AND BINARY name = BINARY ?');
        $st->execute([$category, $name]);
        $id = (int)$st->fetchColumn();
        if ($id === 0) {
            if (!$this->dry) {
                $this->stmt('INSERT INTO tags (category, name) VALUES (?, ?)')->execute([$category, $name]);
                $id = (int)$this->pdo->lastInsertId();
            }
            $this->tagsNew++;
            echo "New tag ($category): $name\n";
        }
        return $this->tagCache[$key] = $id;
    }

    public function attach(int $trackId, int $tagId): void
    {
        if ($this->dry || $trackId === 0 || $tagId === 0) {
            return;
        }
        $this->stmt('INSERT IGNORE INTO track_tags (track_id, tag_id) VALUES (?, ?)')->execute([$trackId, $tagId]);
    }

    /** Merges empty duplicates from earlier scans whose original was moved. */
    public function mergeDuplicates(string $now): array
    {
        $res = ['merged' => 0, 'errors' => 0];
        $pdo = $this->pdo;
        $rows = $pdo->query(
            'SELECT t.id, t.file_hash, t.content_hash, t.missing, t.rating, t.intensity, t.note, t.favorite,
                    (SELECT COUNT(*) FROM track_tags tt WHERE tt.track_id = t.id) AS tagcount
             FROM tracks t WHERE t.file_hash IS NOT NULL'
        )->fetchAll();
        $groups = [];
        foreach ($rows as $r) {
            $groups[$r['file_hash']][(int)$r['missing'] === 1 ? 'old' : 'cur'][] = $r;
        }
        $getCur = $pdo->prepare(
            'SELECT path_hash, rel_path, folder, filename, ext, size_bytes, mtime, file_hash, content_hash FROM tracks WHERE id = ?'
        );
        $delTags = $pdo->prepare('DELETE FROM track_tags WHERE track_id = ?');
        $delRow  = $pdo->prepare('DELETE FROM tracks WHERE id = ?');
        $moveOld = $pdo->prepare(
            'UPDATE tracks SET path_hash=?, rel_path=?, folder=?, filename=?, ext=?, size_bytes=?, mtime=?,
                    file_hash=?, content_hash=COALESCE(?, content_hash), missing=0, last_seen=? WHERE id=?'
        );
        foreach ($groups as $g) {
            if (empty($g['old']) || empty($g['cur']) || count($g['old']) !== 1 || count($g['cur']) !== 1) {
                continue;
            }
            [$old, $cur] = [$g['old'][0], $g['cur'][0]];
            $untouched = (int)$cur['tagcount'] === 0 && $cur['rating'] === null && $cur['intensity'] === null
                      && $cur['note'] === null && (int)$cur['favorite'] === 0;
            $contentOk = $old['content_hash'] === null || $cur['content_hash'] === null
                      || $old['content_hash'] === $cur['content_hash'];
            if (!$untouched || !$contentOk) {
                continue;
            }
            try {
                $pdo->beginTransaction();
                $getCur->execute([$cur['id']]);
                $c = $getCur->fetch();
                $delTags->execute([$cur['id']]);
                $delRow->execute([$cur['id']]);
                $moveOld->execute([
                    $c['path_hash'], $c['rel_path'], $c['folder'], $c['filename'], $c['ext'], $c['size_bytes'],
                    $c['mtime'], $c['file_hash'], $c['content_hash'], $now, $old['id'],
                ]);
                $pdo->commit();
                $res['merged']++;
                echo "Merged: entry #{$old['id']} takes over {$c['rel_path']} (empty duplicate #{$cur['id']} removed)\n";
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $res['errors']++;
                fwrite(STDERR, "ERROR merging #{$old['id']}/#{$cur['id']}: " . $e->getMessage() . "\n");
            }
        }
        return $res;
    }
}