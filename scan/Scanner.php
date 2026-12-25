<?php
declare(strict_types=1);

final class Scanner
{
    public const EXTENSIONS = ['wav', 'mp3'];
    public const BATCH_SIZE = 200;   // new files analyzed and written per block

    private string $scope;
    private float $started = 0.0;
    private int $work = 0;
    private int $analyzed = 0;
    private int $newTotal = 0;
    private bool $truncated = false;
    private bool $aborted = false;
    private string $now = '';
    private array $newFiles = [];
    private array $meta = [];
    private array $orphans = [];
    private array $stats = [
        'new' => 0, 'updated' => 0, 'unchanged' => 0, 'moved' => 0,
        'hash_filled' => 0, 'retagged' => 0, 'merged' => 0,
        'skipped' => 0, 'missing' => 0, 'type_set' => 0, 'ai_flagged' => 0, 'errors' => 0,
    ];

    public function __construct(
        private TrackStore $store,
        private MetadataReader $reader,
        private ScanOptions $opt,
        private string $base,
        private ?ScanControl $control = null,
        private ?ThumbService $thumbs = null
    ) {
        $this->scope = $this->resolveScope($opt->path);
    }

    public function scope(): string
    {
        return $this->scope;
    }

    public function wasAborted(): bool
    {
        return $this->aborted;
    }

    private function resolveScope(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }
        $isAbs = (bool)preg_match('~^([A-Za-z]:[\\\\/]|/|\\\\\\\\)~', $path);
        $real = realpath($isAbs ? $path : $this->base . '/' . $path);
        if ($real === false || !is_dir($real)) {
            throw new RuntimeException("Path not found: $path");
        }
        $real = rtrim(str_replace('\\', '/', $real), '/');
        if (strtolower($real) === strtolower($this->base)) {
            return '';
        }
        if (!str_starts_with(strtolower($real), strtolower($this->base . '/'))) {
            throw new RuntimeException("Path is outside MUSIC_ROOT: $path");
        }
        return substr($real, strlen($this->base) + 1);
    }

    private function budgetLeft(): bool
    {
        if ($this->control !== null && $this->control->stopRequested()) {
            $this->aborted = true;
            return false;
        }
        if ($this->opt->limit !== null && $this->work >= $this->opt->limit) {
            return false;
        }
        if ($this->opt->maxSeconds !== null && (microtime(true) - $this->started) >= $this->opt->maxSeconds) {
            return false;
        }
        return true;
    }

    private function attachTags(int $trackId, array $m): void
    {
        foreach ($m['genres'] as $genre) {
            $this->store->attach($trackId, $this->store->tagId('stil', $genre));
        }
        foreach ($m['moods'] as $mood) {
            $this->store->attach($trackId, $this->store->tagId('mood', $mood));
        }
    }

    /** Creates the thumbnail file and frees the image data from memory. */
    private function makeThumb(array &$m, array $f, ?string $contentHash): void
    {
        $cover = $m['cover'] ?? null;
        $m['cover'] = null;
        if ($this->thumbs === null || $contentHash === null) {
            return;
        }
        try {
            $this->thumbs->create($cover, $f, $contentHash);
        } catch (Throwable $e) {
            $this->stats['errors']++;
            fwrite(STDERR, "Thumbnail error for {$f['rel']}: " . $e->getMessage() . "\n");
        }
    }

    public function run(): array
    {
        $o = $this->opt;
        $this->started = microtime(true);
        $this->now = date('Y-m-d H:i:s');

        $mode = $o->quick ? 'Quick run' : 'Full scan';
        echo $mode . ($o->dryRun ? ' (dry run)' : '') . ', path: '
            . ($this->scope === '' ? '(entire music folder)' : $this->scope) . ", type for new tracks: {$o->typ}\n";
        if ($this->thumbs !== null) {
            echo $this->thumbs->describe() . "\n";
        }

        $this->control?->update(['phase' => 'Searching files'], true);
        $files = FileWalker::collect($this->base, $this->scope, self::EXTENSIONS);
        $db = $this->store->loadScope($this->scope);
        echo count($files) . ' files found, ' . count($db) . " entries in the database (in this path).\n";
        $this->control?->update(['phase' => 'Files found', 'total' => count($files)], true);

        if (!$files && $db) {
            throw new RuntimeException('No files found, but the database is not empty. Is the drive reachable? Aborted without changes.');
        }

        $this->processKnown($files, $db);

        if (!$o->quick) {
            foreach ($db as $ph => $row) {
                if (!isset($files[$ph])) {
                    $this->orphans[(int)$row['id']] = $row;
                }
            }
        }

        // New files are analyzed and written in blocks, so an interrupted run keeps its progress
        $pending        = $this->newFiles;
        $this->newTotal = count($pending);
        $handled        = 0;
        foreach (array_chunk($pending, self::BATCH_SIZE, true) as $batch) {
            $this->newFiles = $batch;
            $this->meta     = [];

            $this->control?->update(['phase' => 'Analyzing new files', 'stats' => $this->stats], true);
            $this->analyzeNew();

            if (!$o->quick) {
                $this->detectMoves();
            }

            $this->control?->update(['phase' => 'Writing new tracks', 'stats' => $this->stats], true);
            $this->insertNew();

            $handled += count($batch);
            if ($this->truncated || $this->aborted) {
                break;
            }
        }
        $this->stats['skipped'] += max(0, $this->newTotal - $handled);
        $this->newFiles = [];
        $this->meta     = [];
        echo "\n";

        if (!$o->quick && !$this->truncated) {
            foreach ($this->orphans as $id => $orphan) {
                if ((int)$orphan['missing'] === 0) {
                    $this->store->markMissing($id);
                    $this->stats['missing']++;
                }
            }
        }

        if (!$o->quick && !$this->truncated && $this->scope === '' && !$o->dryRun) {
            $r = $this->store->mergeDuplicates($this->now);
            $this->stats['merged'] = $r['merged'];
            $this->stats['errors'] += $r['errors'];
        }

        if ($o->typExisting) {
            $this->stats['type_set'] = $this->store->setTypForScope($this->scope, $o->typ);
        }

        return $this->stats;
    }

    private function processKnown(array $files, array $db): void
    {
        $o = $this->opt;
        $n = 0;
        foreach ($files as $ph => $f) {
            $n++;
            if ($this->control !== null && $this->control->stopRequested()) {
                $this->aborted = true;
                $this->truncated = true;
                break;
            }
            if (!isset($db[$ph])) {
                $this->newFiles[$ph] = $f;
                continue;
            }
            $row = $db[$ph];
            $id = (int)$row['id'];
            try {
                $changed = ((int)$row['size_bytes'] !== $f['size']) || ((int)$row['mtime'] !== $f['mtime']);

                if ($changed) {
                    if (!$this->budgetLeft()) {
                        $this->truncated = true;
                        $this->stats['skipped']++;
                        continue;
                    }
                    $m = $this->reader->analyze($f['full'], $f['size']);
                    $this->work++;
                    $content = Hashing::range($f['full'], $m['avstart'], $m['avend']);
                    $this->makeThumb($m, $f, $content);
                    $this->store->updateTech($id, $f, Hashing::quick($f['full'], $f['size']), $content, $m, $this->now);
                    $this->store->fillTagFields($id, $m);
                    if ($o->retag) {
                        $this->attachTags($id, $m);
                    }
                    $this->stats['updated']++;
                } elseif ($o->retag) {
                    if (!$this->budgetLeft()) {
                        $this->truncated = true;
                        continue;
                    }
                    $m = $this->reader->analyze($f['full'], $f['size']);
                    $this->work++;
                    $content = $row['content_hash'] ?? Hashing::range($f['full'], $m['avstart'], $m['avend']);
                    $this->makeThumb($m, $f, $content);
                    $this->attachTags($id, $m);
                    $this->store->fillTagFields($id, $m);
                    if ($row['content_hash'] === null) {
                        $this->store->setContent($id, $content, $this->now);
                    } else {
                        $this->store->touch($id, $this->now);
                    }
                    $this->stats['retagged']++;
                } elseif (!$o->quick && $row['content_hash'] === null) {
                    $m = $this->reader->analyze($f['full'], $f['size']);
                    $this->store->setContent($id, Hashing::range($f['full'], $m['avstart'], $m['avend']), $this->now);
                    $this->stats['hash_filled']++;
                } elseif (!$o->quick || (int)$row['missing'] === 1) {
                    $this->store->touch($id, $this->now);
                    $this->stats['unchanged']++;
                } else {
                    $this->stats['unchanged']++;
                }
            } catch (Throwable $e) {
                $this->stats['errors']++;
                fwrite(STDERR, "ERROR for {$f['rel']}: " . $e->getMessage() . "\n");
            }
            if ($n % 200 === 0) {
                echo "… $n files checked\n";
                $this->control?->update([
                    'phase' => 'Checking known files', 'done' => $n,
                    'total' => count($files), 'stats' => $this->stats,
                ]);
            }
        }
    }

    private function analyzeNew(): void
    {
        foreach ($this->newFiles as $ph => $f) {
            if (!$this->budgetLeft()) {
                $this->truncated = true;
                $this->stats['skipped']++;
                unset($this->newFiles[$ph]);
                continue;
            }
            try {
                $m = $this->reader->analyze($f['full'], $f['size']);
                $this->work++;
                $content = Hashing::range($f['full'], $m['avstart'], $m['avend']);
                $this->makeThumb($m, $f, $content);
                $this->meta[$ph] = [
                    'm' => $m,
                    'content' => $content,
                    'quick' => Hashing::quick($f['full'], $f['size']),
                ];
            } catch (Throwable $e) {
                $this->stats['errors']++;
                fwrite(STDERR, "\nERROR for {$f['rel']}: " . $e->getMessage() . "\n");
                unset($this->newFiles[$ph]);
                continue;
            }

            $this->analyzed++;
            echo '+';
            if ($this->analyzed % 500 === 0) {
                echo '!';
            }
            $this->control?->update([
                'phase' => 'Analyzing new files', 'done' => $this->analyzed,
                'total' => $this->newTotal, 'stats' => $this->stats,
            ]);
        }
    }

    private function detectMoves(): void
    {
        if (!$this->newFiles || !$this->orphans) {
            return;
        }

        $newByContent = [];
        foreach ($this->newFiles as $ph => $f) {
            if ($this->meta[$ph]['content'] !== null) {
                $newByContent[$this->meta[$ph]['content']][] = $ph;
            }
        }
        $orphByContent = [];
        foreach ($this->orphans as $orphan) {
            if ($orphan['content_hash'] !== null) {
                $orphByContent[$orphan['content_hash']][] = $orphan;
            }
        }
        $this->applyPairs($this->pairUp($newByContent, $orphByContent));

        if (!$this->newFiles || !$this->orphans) {
            return;
        }
        $newByQuick = [];
        foreach ($this->newFiles as $ph => $f) {
            $newByQuick[$this->meta[$ph]['quick']][] = $ph;
        }
        $orphByQuick = [];
        foreach ($this->orphans as $orphan) {
            if ($orphan['content_hash'] === null && $orphan['file_hash'] !== null) {
                $orphByQuick[$orphan['file_hash']][] = $orphan;
            }
        }
        $this->applyPairs($this->pairUp($newByQuick, $orphByQuick));
    }

    private function pairUp(array $newByKey, array $orphByKey): array
    {
        $pairs = [];
        foreach ($newByKey as $key => $phList) {
            if (!isset($orphByKey[$key])) {
                continue;
            }
            $ol = $orphByKey[$key];
            if (count($phList) === 1 && count($ol) === 1) {
                $pairs[] = [$phList[0], $ol[0]];
                continue;
            }
            $newNames = [];
            foreach ($phList as $ph) {
                $newNames[mb_strtolower($this->newFiles[$ph]['filename'])][] = $ph;
            }
            $oldNames = [];
            foreach ($ol as $orphan) {
                $oldNames[mb_strtolower((string)$orphan['filename'])][] = $orphan;
            }
            foreach ($newNames as $name => $pl) {
                if (count($pl) === 1 && isset($oldNames[$name]) && count($oldNames[$name]) === 1) {
                    $pairs[] = [$pl[0], $oldNames[$name][0]];
                }
            }
        }
        return $pairs;
    }

    private function applyPairs(array $pairs): void
    {
        $claimed = [];
        foreach ($pairs as [$ph, $orphan]) {
            if (!isset($this->newFiles[$ph]) || isset($claimed[(int)$orphan['id']])) {
                continue;
            }
            $f = $this->newFiles[$ph];
            $mm = $this->meta[$ph];
            try {
                $this->store->relocate((int)$orphan['id'], $ph, $f, $mm['quick'], $mm['content'], $mm['m'], $this->now);
                $claimed[(int)$orphan['id']] = true;
                unset($this->newFiles[$ph], $this->orphans[(int)$orphan['id']]);
                $this->stats['moved']++;
                echo "\nMoved: {$orphan['filename']} -> {$f['rel']} (entry #{$orphan['id']})\n";
            } catch (Throwable $e) {
                $this->stats['errors']++;
                fwrite(STDERR, "\nERROR moving {$f['rel']}: " . $e->getMessage() . "\n");
            }
        }
    }

    private function insertNew(): void
    {
        foreach ($this->newFiles as $ph => $f) {
            $mm = $this->meta[$ph];
            try {
                $this->store->begin();
                $trackId = $this->store->insert(
                    $ph, $f, $mm['quick'], $mm['content'], $mm['m'], $this->opt->typ, $this->now
                );
                $this->attachTags($trackId, $mm['m']);
                $this->store->commit();
                $this->stats['new']++;
                if (!empty($mm['m']['ai'])) {
                    $this->stats['ai_flagged']++;
                    echo "\nAI detected in comment: {$f['rel']}\n";
                }
            } catch (Throwable $e) {
                $this->store->rollBack();
                $this->stats['errors']++;
                fwrite(STDERR, "\nERROR for {$f['rel']}: " . $e->getMessage() . "\n");
            }
        }
    }
}