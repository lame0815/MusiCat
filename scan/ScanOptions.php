<?php
declare(strict_types=1);

final class ScanOptions
{
    public const TYPES = ['music', 'sfx', 'unknown'];

    public string $path = '';
    public ?int $limit = null;
    public ?int $maxSeconds = null;
    public bool $quick = false;
    public bool $retag = false;
    public bool $dryRun = false;
    public bool $help = false;
    public string $typ = 'music';
    public bool $typExisting = false;
    public bool $thumbs = true;
    public ?int $license = null;

    public static function usage(): string
    {
        return <<<TXT
Usage: php scan.php [path] --license=ID [options]

  path / --path=PATH    Subfolder to scan (relative to MUSIC_ROOT, or absolute inside it)
  --license=ID          License ID assigned to NEW tracks (required)
  --typ=music|sfx|unknown
                        Type for NEW tracks (default: music)
  --typ-existing        Also set the type on all tracks in the path
  --retag               Re-read tags (style, mood) and ID3 fields for known files too
                        (only fills gaps, existing values are kept)
  --quick               Quick run: only new/changed files, no move detection,
                        no "missing" marking (default: --limit=200, --max-seconds=120)
  --limit=N             Analyze at most N files
  --max-seconds=S       Time budget in seconds
  --dry-run             Write nothing, only report
  --no-thumbs           Do not create covers/thumbnails
  --help                This help

TXT;
    }

    public static function fromArgv(array $argv): self
    {
        $o = new self();
        foreach (array_slice($argv, 1) as $arg) {
            if ($arg === '--quick') {
                $o->quick = true;
            } elseif ($arg === '--retag') {
                $o->retag = true;
            } elseif ($arg === '--dry-run') {
                $o->dryRun = true;
            } elseif ($arg === '--no-thumbs') {
                $o->thumbs = false;
            } elseif ($arg === '--typ-existing') {
                $o->typExisting = true;
            } elseif ($arg === '--help' || $arg === '-h') {
                $o->help = true;
            } elseif (preg_match('/^--([a-z-]+)=(.*)$/s', $arg, $m)) {
                switch ($m[1]) {
                    case 'path':
                        $o->path = $m[2];
                        break;
                    case 'typ':
                        if (!in_array($m[2], self::TYPES, true)) {
                            throw new InvalidArgumentException('--typ must be music, sfx or unknown.');
                        }
                        $o->typ = $m[2];
                        break;
                    case 'license':
                        if (!ctype_digit($m[2]) || (int)$m[2] < 1) {
                            throw new InvalidArgumentException('--license must be a positive number.');
                        }
                        $o->license = (int)$m[2];
                        break;
                    case 'limit':
                        if (!ctype_digit($m[2]) || (int)$m[2] < 1) {
                            throw new InvalidArgumentException('--limit must be a positive number.');
                        }
                        $o->limit = (int)$m[2];
                        break;
                    case 'max-seconds':
                        if (!ctype_digit($m[2]) || (int)$m[2] < 1) {
                            throw new InvalidArgumentException('--max-seconds must be a positive number.');
                        }
                        $o->maxSeconds = (int)$m[2];
                        break;
                    default:
                        throw new InvalidArgumentException("Unknown option: $arg");
                }
            } elseif (!str_starts_with($arg, '-') && $o->path === '') {
                $o->path = $arg;
            } else {
                throw new InvalidArgumentException("Unknown option: $arg");
            }
        }

        if ($o->quick && $o->retag) {
            throw new InvalidArgumentException('--retag cannot be combined with --quick.');
        }
        if ($o->quick) {
            $o->limit ??= 200;
            $o->maxSeconds ??= 120;
        }
        return $o;
    }
}