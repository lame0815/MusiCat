<?php
declare(strict_types=1);

final class MetadataReader
{
    private getID3 $g;
    private array $aiTerms;

    /** @param 'always'|'prefix'|'off' $moodFromComment */
    public function __construct(private string $moodFromComment = 'always', array $aiTerms = [])
    {
        $this->aiTerms = array_values(array_filter(
            array_map(static fn($t): string => trim((string)$t), $aiTerms),
            static fn(string $t): bool => $t !== ''
        ));
        $this->g = new getID3();
        $this->g->option_md5_data = false;
        $this->g->option_sha1_data = false;
    }

    public function raw(string $path): array
    {
        return $this->g->analyze($path);
    }
    
    
/** Eingebettetes Bild (bevorzugt Frontcover, Typ 3). */
    private function extractCover(array $info): ?array
    {
        $candidates = [];
        foreach ([$info['id3v2']['APIC'] ?? null, $info['comments']['picture'] ?? null] as $frames) {
            if (!is_array($frames)) {
                continue;
            }
            foreach ($frames as $fr) {
                if (!is_array($fr) || !isset($fr['data']) || !is_string($fr['data']) || $fr['data'] === '') {
                    continue;
                }
                $candidates[] = [
                    'data' => $fr['data'],
                    'mime' => isset($fr['image_mime']) ? (string)$fr['image_mime'] : null,
                    'type' => (int)($fr['picturetypeid'] ?? -1),
                ];
            }
            if ($candidates) {
                break;
            }
        }
        if (!$candidates) {
            return null;
        }
        foreach ($candidates as $c) {
            if ($c['type'] === 3) {
                return $c;
            }
        }
        return $candidates[0];
    }

    public function analyze(string $path, int $size): array
    {
        $out = [
            'ok' => false, 'duration' => null, 'samplerate' => null, 'bitdepth' => null,
            'channels' => null, 'title' => null, 'composer' => null, 'bpm' => null,
            'key' => null, 'genres' => [], 'moods' => [], 'avstart' => 0, 'avend' => $size,
            'year' => null, 'album' => null, 'publisher' => null, 'encoded_by' => null,
            'track_number' => null, 'album_artist' => null, 'subtitle' => null, 'ai' => false,
        ];
        try {
            $info = $this->g->analyze($path);
            $tags = (isset($info['tags']) && is_array($info['tags'])) ? $info['tags'] : [];

            $out['duration']   = self::numOrNull($info['playtime_seconds'] ?? null);
            $out['samplerate'] = self::numOrNull($info['audio']['sample_rate'] ?? null);
            $out['bitdepth']   = self::numOrNull($info['audio']['bits_per_sample'] ?? null);
            $out['channels']   = self::numOrNull($info['audio']['channels'] ?? null);
            $out['title']      = self::findTag($tags, ['title']);
            $out['composer']   = self::findTag($tags, ['artist', 'composer']);
            $out['bpm']        = self::numOrNull(self::findTag($tags, ['bpm']));
            $out['key']        = self::findTag($tags, ['initial_key', 'key']);

            $out['album']        = self::pick($tags, $info, ['album', 'product'], 'TALB');
            $out['publisher']    = self::pick($tags, $info, ['publisher', 'label'], 'TPUB');
            $out['encoded_by']   = self::pick($tags, $info, ['encoded_by', 'encodedby'], 'TENC');
            $out['album_artist'] = self::pick($tags, $info, ['band', 'album_artist', 'albumartist'], 'TPE2');
            $out['subtitle']     = self::pick($tags, $info, ['subtitle'], 'TIT3');
            $out['year']         = self::yearOrNull(
                self::pick($tags, $info, ['year', 'recording_time', 'creation_date', 'date'], 'TYER')
                ?? self::frameText($info, 'TDRC')
            );
            $out['track_number'] = self::trackOrNull(
                self::pick($tags, $info, ['track_number', 'track', 'tracknumber'], 'TRCK')
            );

            $genreRaw = [];
            foreach ($tags as $fields) {
                if (is_array($fields) && isset($fields['genre'])) {
                    array_push($genreRaw, ...self::flattenValues($fields['genre']));
                }
            }
            $out['genres'] = self::cleanTagNames($genreRaw, false);

            $moods = self::cleanTagNames($this->moodRaw($info, $tags), true);
            if (!$moods) {
                $moods = $this->commentMoods($info, $tags);
            }
            $out['moods'] = $moods;
            $out['cover'] = $this->extractCover($info);
            $out['ai'] = $this->detectAi($info, $tags);

            $s = isset($info['avdataoffset']) ? (int)$info['avdataoffset'] : 0;
            $e = isset($info['avdataend']) ? (int)$info['avdataend'] : $size;
            if ($s >= 0 && $e <= $size && $e > $s) {
                $out['avstart'] = $s;
                $out['avend'] = $e;
            }
            $out['ok'] = true;
        } catch (Throwable $e) {
            fwrite(STDERR, "Note: getID3 could not read $path (" . $e->getMessage() . ")\n");
        }
        return $out;
    }

    private function moodRaw(array $info, array $tags): array
    {
        $raw = [];
        if (isset($info['id3v2']['TMOO'])) {
            array_push($raw, ...self::flattenValues($info['id3v2']['TMOO']));
        }
        if (isset($info['id3v2']['TXXX']) && is_array($info['id3v2']['TXXX'])) {
            foreach ($info['id3v2']['TXXX'] as $frame) {
                if (is_array($frame) && self::isMoodKey((string)($frame['description'] ?? ''))) {
                    array_push($raw, ...self::flattenValues($frame['data'] ?? null));
                }
            }
        }
        self::collectByKey($tags, $raw);
        if (isset($info['comments']) && is_array($info['comments'])) {
            self::collectByKey($info['comments'], $raw);
        }
        if (isset($info['id3v2']['comments']) && is_array($info['id3v2']['comments'])) {
            self::collectByKey($info['id3v2']['comments'], $raw);
        }
        return $raw;
    }

    /** Mood als kommaseparierte Liste im Kommentarfeld. */
    private function commentMoods(array $info, array $tags): array
    {
        if ($this->moodFromComment === 'off') {
            return [];
        }
        $texts = [];
        foreach ($tags as $group => $fields) {
            if ($group === 'id3v1' || !is_array($fields) || !isset($fields['comment'])) {
                continue;
            }
            array_push($texts, ...self::flattenValues($fields['comment']));
        }
        if (isset($info['id3v2']['COMM'])) {
            array_push($texts, ...self::flattenValues($info['id3v2']['COMM']));
        }

        $prefixRe = '/^\s*(moods?|stimmung)\s*[:=]\s*/iu';
        $out = [];
        foreach (array_unique($texts) as $t) {
            if (!mb_check_encoding($t, 'UTF-8')) {
                $t = mb_convert_encoding($t, 'UTF-8', 'Windows-1252');
            }
            $t = trim($t);
            if ($t === '' || strlen($t) > 300) {
                continue;
            }
            $hasPrefix = (bool)preg_match($prefixRe, $t);
            $t = preg_replace($prefixRe, '', $t) ?? $t;
            if (!$hasPrefix) {
                if ($this->moodFromComment === 'prefix') {
                    continue;
                }
                if (preg_match('~https?://|[.!?]|\R~u', $t)) {
                    continue;
                }
            }
            $parts = self::cleanTagNames([$t], true);
            if (!$parts || count($parts) > 12) {
                continue;
            }
            foreach ($parts as $p) {
                if (mb_strlen($p) > 40) {
                    continue 2;
                }
            }
            array_push($out, ...$parts);
        }
        return array_values(array_unique($out));
    }
    
    
    /** True if the ID3 comment contains one of the configured AI terms (case-insensitive substring). */
    private function detectAi(array $info, array $tags): bool
    {
        if (!$this->aiTerms) {
            return false;
        }
        $texts = [];
        foreach ($tags as $fields) {
            if (is_array($fields) && isset($fields['comment'])) {
                array_push($texts, ...self::flattenValues($fields['comment']));
            }
        }
        if (isset($info['id3v2']['COMM'])) {
            array_push($texts, ...self::flattenValues($info['id3v2']['COMM']));
        }
        foreach (array_unique($texts) as $t) {
            if (!mb_check_encoding($t, 'UTF-8')) {
                $t = mb_convert_encoding($t, 'UTF-8', 'Windows-1252');
            }
            foreach ($this->aiTerms as $term) {
                if (mb_stripos($t, $term) !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function pick(array $tags, array $info, array $names, string $frame): ?string
    {
        return self::findTag($tags, $names) ?? self::frameText($info, $frame);
    }

    private static function frameText(array $info, string $frame): ?string
    {
        if (!isset($info['id3v2'][$frame])) {
            return null;
        }
        foreach (self::flattenValues($info['id3v2'][$frame]) as $v) {
            $v = trim($v);
            if ($v !== '') {
                return mb_substr($v, 0, 255);
            }
        }
        return null;
    }

    private static function yearOrNull(?string $v): ?int
    {
        if ($v !== null && preg_match('/(?<!\d)(\d{4})(?!\d)/', $v, $m)) {
            $y = (int)$m[1];
            return ($y >= 1000 && $y <= 2200) ? $y : null;
        }
        return null;
    }

    private static function trackOrNull(?string $v): ?int
    {
        if ($v !== null && preg_match('/^\s*(\d{1,5})/', $v, $m)) {
            return (int)$m[1];
        }
        return null;
    }

    private static function isMoodKey(string $k): bool
    {
        return in_array(strtolower(trim($k)), ['mood', 'moods', 'stimmung'], true);
    }

    private static function collectByKey(array $node, array &$raw, int $depth = 0): void
    {
        foreach ($node as $k => $v) {
            if (is_string($k) && self::isMoodKey($k)) {
                array_push($raw, ...self::flattenValues($v));
            } elseif (is_array($v) && $depth < 4) {
                self::collectByKey($v, $raw, $depth + 1);
            }
        }
    }

    public static function numOrNull(mixed $v): int|float|null
    {
        while (is_array($v)) {
            $v = reset($v);
        }
        return is_numeric($v) ? $v + 0 : null;
    }

    public static function firstScalar(mixed $v): ?string
    {
        while (is_array($v)) {
            $v = reset($v);
        }
        if ($v === false || $v === null) {
            return null;
        }
        $v = trim((string)$v);
        return $v === '' ? null : mb_substr($v, 0, 255);
    }

    public static function findTag(array $tags, array $names): ?string
    {
        foreach ($tags as $fields) {
            if (!is_array($fields)) {
                continue;
            }
            foreach ($names as $name) {
                if (isset($fields[$name])) {
                    $val = self::firstScalar($fields[$name]);
                    if ($val !== null) {
                        return $val;
                    }
                }
            }
        }
        return null;
    }

    public static function flattenValues(mixed $v): array
    {
        if (is_string($v) || is_int($v) || is_float($v)) {
            return [(string)$v];
        }
        if (!is_array($v)) {
            return [];
        }
        if (array_key_exists('data', $v)) {
            return self::flattenValues($v['data']);
        }
        $out = [];
        foreach ($v as $item) {
            array_push($out, ...self::flattenValues($item));
        }
        return $out;
    }

    public static function cleanTagNames(array $raw, bool $splitExtra): array
    {
        $pattern = $splitExtra ? '/[;\x00,\/|]+/u' : '/[;\x00]+/u';
        $out = [];
        foreach ($raw as $value) {
            if (!mb_check_encoding($value, 'UTF-8')) {
                $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
            }
            foreach (preg_split($pattern, $value) ?: [] as $part) {
                $part = trim(preg_replace('/^\(\d+\)/', '', trim($part)) ?? '');
                if ($part === '' || preg_match('/^\d+$/', $part)) {
                    continue;
                }
                $part = mb_substr($part, 0, 100);
                $out[$part] = $part;
            }
        }
        return array_values($out);
    }
}
