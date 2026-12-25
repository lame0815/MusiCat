<?php
declare(strict_types=1);

final class FileWalker
{
    /** @return array<string, array> Schlüssel = sha1(rel_path) */
    public static function collect(string $base, string $scopeRel, array $extensions): array
    {
        $start = ($scopeRel === '') ? $base : $base . '/' . $scopeRel;
        $files = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($start, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($it as $file) {
        	echo ".";
            if (!$file->isFile()) {
                continue;
            }
            $ext = strtolower($file->getExtension());
            if (!in_array($ext, $extensions, true)) {
                continue;
            }
            $full = str_replace('\\', '/', $file->getPathname());
            $rel  = ltrim(substr($full, strlen($base)), '/');
            if (str_starts_with($file->getFilename(), '._')
                || preg_match('~(^|/)(__MACOSX|\.AppleDouble)(/|$)~i', $rel)) {
                continue;
            }
            $dir = dirname($rel);
            $files[sha1($rel)] = [
                'full' => $full, 'rel' => $rel, 'folder' => ($dir === '.') ? '' : $dir,
                'filename' => $file->getFilename(), 'ext' => $ext,
                'size' => (int)$file->getSize(), 'mtime' => (int)$file->getMTime(),
            ];
        }
        return $files;
    }
}