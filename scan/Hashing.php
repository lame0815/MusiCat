<?php
declare(strict_types=1);

final class Hashing
{
    public static function quick(string $path, int $size): string
    {
        $chunk = @file_get_contents($path, false, null, 0, 1048576);
        return sha1($size . ':' . ($chunk === false ? '' : $chunk));
    }

    public static function range(string $path, int $start, int $end): ?string
    {
        $algo = in_array('xxh128', hash_algos(), true) ? 'xxh128' : 'sha256';
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        $ctx = hash_init($algo);
        fseek($fh, $start);
        $left = $end - $start;
        while ($left > 0 && !feof($fh)) {
            $buf = fread($fh, (int)min(1048576, $left));
            if ($buf === false || $buf === '') {
                break;
            }
            hash_update($ctx, $buf);
            $left -= strlen($buf);
        }
        fclose($fh);
        return $algo . ':' . hash_final($ctx);
    }
}