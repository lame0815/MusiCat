<?php
declare(strict_types=1);

final class ThumbService
{
    public const DEFAULT_MAX_BYTES = 32768;
    public const DEFAULT_MAX_SOURCE_BYTES = 5242880;
    public const DEFAULT_MAX_DIM = 300;
    public const DEFAULT_COVER_NAMES = ['cover', 'folder', 'front', 'albumart', 'album'];
    private const MAX_PIXELS = 40000000;

    public array $stats = [
        'thumbs_new' => 0, 'thumbs_exists' => 0, 'thumbs_without_image' => 0,
        'thumbs_too_large' => 0, 'thumbs_invalid' => 0,
    ];

    private bool $enabled;
    private int $maxBytes;
    private int $maxSource;
    private int $maxDim;
    private string $dir;
    private array $names;
    private ?string $lastDir = null;
    private ?string $lastJpeg = null;

    public function __construct(private bool $dry)
    {
        $this->enabled   = function_exists('imagecreatefromstring') && function_exists('imagejpeg');
        $this->maxBytes  = self::cfgInt('THUMB_MAX_BYTES', self::DEFAULT_MAX_BYTES, 4096, 1048576);
        $this->maxSource = self::cfgInt('THUMB_MAX_SOURCE_BYTES', self::DEFAULT_MAX_SOURCE_BYTES, 1024, 33554432);
        $this->maxDim    = self::cfgInt('THUMB_MAX_DIM', self::DEFAULT_MAX_DIM, 32, 2000);
        $dir = defined('THUMB_DIR') ? (string)THUMB_DIR : dirname(__DIR__) . '/thumbdata';
        $this->dir = rtrim(str_replace('\\', '/', $dir), '/');

        $names = (defined('THUMB_COVER_NAMES') && is_array(THUMB_COVER_NAMES))
            ? THUMB_COVER_NAMES : self::DEFAULT_COVER_NAMES;
        $this->names = array_values(array_filter(
            array_map(static fn($n) => strtolower(trim((string)$n)), $names),
            static fn($n) => $n !== ''
        ));
    }

    private static function cfgInt(string $const, int $default, int $min, int $max): int
    {
        $v = defined($const) ? (int)constant($const) : $default;
        return max($min, min($max, $v));
    }

    public function describe(): string
    {
        if (!$this->enabled) {
            return 'Thumbnails: disabled (PHP extension GD is missing, enable extension=gd in php.ini)';
        }
        return sprintf('Thumbnails: max. %d bytes, max. %d px, folder %s', $this->maxBytes, $this->maxDim, $this->dir);
    }

    /** File name derived from the content hash, e.g. "xxh128:ab12…" -> "ab12….jpg". */
    public static function fileName(?string $contentHash): ?string
    {
        if ($contentHash === null) {
            return null;
        }
        $hex = strtolower(preg_replace('/^[a-z0-9]+:/i', '', $contentHash) ?? '');
        return preg_match('/^[a-f0-9]{16,128}$/', $hex) ? $hex . '.jpg' : null;
    }

    /** Creates the thumbnail if it does not exist yet. Embedded image first, then a cover file in the folder. */
    public function create(?array $cover, array $f, string $contentHash): void
    {
        if (!$this->enabled) {
            return;
        }
        $name = self::fileName($contentHash);
        if ($name === null) {
            return;
        }
        $target = $this->dir . '/' . $name;
        if (is_file($target)) {
            $this->stats['thumbs_exists']++;
            return;
        }

        $jpeg = null;
        if ($cover !== null && isset($cover['data']) && is_string($cover['data'])) {
            $jpeg = $this->encode($cover['data']);
        }
        if ($jpeg === null) {
            $jpeg = $this->fromFolder(dirname($f['full']));
        }
        if ($jpeg === null) {
            $this->stats['thumbs_without_image']++;
            return;
        }

        if (!$this->dry) {
            if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
                throw new RuntimeException('Cannot create thumbnail folder: ' . $this->dir);
            }
            $tmp = $target . '.tmp';
            if (file_put_contents($tmp, $jpeg) === false || !@rename($tmp, $target)) {
                @unlink($tmp);
                throw new RuntimeException('Cannot write thumbnail: ' . $target);
            }
        }
        $this->stats['thumbs_new']++;
    }

    private function fromFolder(string $dir): ?string
    {
        if ($this->lastDir === $dir) {
            return $this->lastJpeg;
        }
        $this->lastDir = $dir;
        $this->lastJpeg = null;

        $file = $this->findCoverFile($dir);
        if ($file === null) {
            return null;
        }
        $size = @filesize($file);
        if ($size === false || $size <= 0) {
            return null;
        }
        if ($size > $this->maxSource) {
            $this->stats['thumbs_too_large']++;
            return null;
        }
        $bytes = @file_get_contents($file);
        if ($bytes === false) {
            return null;
        }
        return $this->lastJpeg = $this->encode($bytes);
    }

    private function findCoverFile(string $dir): ?string
    {
        $entries = @scandir($dir);
        if ($entries === false) {
            return null;
        }
        $map = [];
        foreach ($entries as $e) {
            $map[strtolower($e)] = $e;
        }
        foreach ($this->names as $name) {
            foreach (['jpg', 'jpeg', 'png'] as $ext) {
                $key = $name . '.' . $ext;
                if (isset($map[$key]) && is_file($dir . '/' . $map[$key])) {
                    return $dir . '/' . $map[$key];
                }
            }
        }
        return null;
    }

    /** Resizes and encodes as JPEG until it fits into maxBytes. */
    private function encode(string $bytes): ?string
    {
        $len = strlen($bytes);
        if ($len === 0) {
            return null;
        }
        if ($len > $this->maxSource) {
            $this->stats['thumbs_too_large']++;
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            $this->stats['thumbs_invalid']++;
            return null;
        }
        $w = (int)$info[0];
        $h = (int)$info[1];
        if ($w < 1 || $h < 1 || $w * $h > self::MAX_PIXELS) {
            $this->stats['thumbs_invalid']++;
            return null;
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            $this->stats['thumbs_invalid']++;
            return null;
        }

        foreach ([1.0, 0.75, 0.5, 0.33] as $factor) {
            $dim = max(16, (int)($this->maxDim * $factor));
            $ratio = min(1.0, $dim / max($w, $h));
            $nw = max(1, (int)round($w * $ratio));
            $nh = max(1, (int)round($h * $ratio));
            $dst = imagecreatetruecolor($nw, $nh);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            foreach ([85, 75, 65, 55, 45, 35] as $q) {
                ob_start();
                imagejpeg($dst, null, $q);
                $out = (string)ob_get_clean();
                if ($out !== '' && strlen($out) <= $this->maxBytes) {
                    return $out;
                }
            }
        }
        $this->stats['thumbs_too_large']++;
        return null;
    }
}