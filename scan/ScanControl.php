<?php
declare(strict_types=1);

final class ScanControl
{
    private array $status = ['state' => 'idle'];
    private float $lastWrite = 0.0;
    private float $lastStopCheck = 0.0;
    private bool $stop = false;

    public static function dir(): string
    {
        $dir = defined('SCAN_STATE_DIR') ? (string)SCAN_STATE_DIR : dirname(__DIR__) . '/scandata';
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    public static function path(string $name): string
    {
        return self::dir() . '/' . $name;
    }

    public function begin(array $argv): void
    {
        @unlink(self::path('stop.flag'));
        $this->status = [
            'state' => 'running', 'pid' => getmypid(),
            'started' => date('Y-m-d H:i:s'), 'finished' => null,
            'args' => implode(' ', array_slice($argv, 1)),
            'phase' => 'Start', 'done' => 0, 'total' => 0, 'stats' => [], 'error' => null,
        ];
        $this->write();
    }

    public function update(array $data, bool $force = false): void
    {
        $this->status = array_merge($this->status, $data);
        if ($force || (microtime(true) - $this->lastWrite) >= 1.0) {
            $this->write();
        }
    }

    public function finish(string $state, array $stats, ?string $error = null): void
    {
        $this->status['state'] = $state;
        $this->status['finished'] = date('Y-m-d H:i:s');
        $this->status['phase'] = match ($state) {
            'done' => 'Fertig', 'stopped' => 'Gestoppt', default => 'Fehler',
        };
        if ($stats) {
            $this->status['stats'] = $stats;
        }
        if ($error !== null) {
            $this->status['error'] = $error;
        }
        $this->write();
    }

    public function state(): string
    {
        return (string)($this->status['state'] ?? 'idle');
    }

    public function stopRequested(): bool
    {
        if ($this->stop) {
            return true;
        }
        $now = microtime(true);
        if ($now - $this->lastStopCheck >= 0.5) {
            $this->lastStopCheck = $now;
            $file = self::path('stop.flag');
            clearstatcache(true, $file);
            $this->stop = is_file($file);
        }
        return $this->stop;
    }

    private function write(): void
    {
        $this->lastWrite = microtime(true);
        $file = self::path('status.json');
        $tmp = $file . '.tmp';
        $json = json_encode($this->status, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json !== false && @file_put_contents($tmp, $json) !== false) {
            @rename($tmp, $file);
        }
    }

    /** L�uft ein Scan? Pr�ft, ob die Sperrdatei von einem Prozess gehalten wird. */
    public static function isRunning(): bool
    {
        $fh = @fopen(self::path('scan.lock'), 'c');
        if ($fh === false) {
            return false;
        }
        $got = flock($fh, LOCK_EX | LOCK_NB);
        if ($got) {
            flock($fh, LOCK_UN);
        }
        fclose($fh);
        return !$got;
    }

    public static function read(): array
    {
        $raw = @file_get_contents(self::path('status.json'));
        $st = $raw ? json_decode($raw, true) : null;
        if (!is_array($st)) {
            $st = ['state' => 'idle'];
        }
        $running = self::isRunning();
        if (($st['state'] ?? '') === 'running' && !$running) {
            $st['state'] = 'error';
            $st['error'] = $st['error'] ?? 'Der Scan-Prozess wurde unerwartet beendet.';
        }
        $st['running'] = $running;
        return $st;
    }

    public static function requestStop(): void
    {
        @file_put_contents(self::path('stop.flag'), date('c'));
    }

    /** @return string[] */
    public static function logTail(int $lines = 30): array
    {
        $file = self::path('scan.log');
        $size = @filesize($file);
        if ($size === false || $size === 0) {
            return [];
        }
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return [];
        }
        fseek($fh, max(0, $size - 16384));
        $text = (string)stream_get_contents($fh);
        fclose($fh);
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $all = preg_split('/\r\n|\r|\n/', rtrim($text)) ?: [];
        return array_slice($all, -$lines);
    }
}