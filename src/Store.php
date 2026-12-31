<?php
declare(strict_types=1);

namespace AiReadyCheck;

/**
 * Small file storage, so no database is needed.
 * Files end in .php and start with an exit line: opened in a browser they show nothing.
 */
final class Store
{
    private const GUARD = "<?php http_response_code(404); exit; ?>\n";

    public function __construct(private string $dir)
    {
    }

    public function isWritable(): bool
    {
        return (is_dir($this->dir) || @mkdir($this->dir, 0750, true)) && is_writable($this->dir);
    }

    /** @return array<mixed> */
    public function read(string $name): array
    {
        $file = $this->path($name);
        if (!is_file($file)) {
            return [];
        }
        $handle = fopen($file, 'r');
        flock($handle, LOCK_SH);
        $raw = stream_get_contents($handle);
        fclose($handle);
        return self::decode($raw, $file);
    }

    /**
     * Change a file while holding its lock, so two visitors cannot overwrite each other.
     * @param callable(array<mixed>):array<mixed> $change
     */
    public function update(string $name, callable $change): void
    {
        if (!$this->isWritable()) {
            throw new \RuntimeException('The data folder is not writable.');
        }
        $file = $this->path($name);
        $handle = fopen($file, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('Could not save data.');
        }
        try {
            $data = $change(self::decode((string) stream_get_contents($handle), $file));
            $raw = self::GUARD . json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, $raw);
            fflush($handle);
        } finally {
            fclose($handle);
        }
        @chmod($file, 0640);
    }

    /** True when this key has not yet used up its tries. Counts this try. */
    public function allow(string $action, string $who, int $limit, int $seconds): bool
    {
        $allowed = false;
        $key = $action . ':' . hash('sha256', $who);
        $this->update('limits', static function (array $all) use ($key, $limit, $seconds, &$allowed): array {
            $now = time();
            foreach ($all as $k => $entry) {
                if ($entry['until'] <= $now) {
                    unset($all[$k]);
                }
            }
            $entry = $all[$key] ?? ['count' => 0, 'until' => $now + $seconds];
            $allowed = $entry['count'] < $limit;
            if ($allowed) {
                $entry['count']++;
            }
            $all[$key] = $entry;
            return $all;
        });
        return $allowed;
    }

    public function clear(string $action, string $who): void
    {
        $key = $action . ':' . hash('sha256', $who);
        $this->update('limits', static function (array $all) use ($key): array {
            unset($all[$key]);
            return $all;
        });
    }

    private function path(string $name): string
    {
        return $this->dir . '/' . $name . '.php';
    }

    /** @return array<mixed> */
    private static function decode(string $raw, string $file): array
    {
        if ($raw === '') {
            return [];
        }
        $data = json_decode(substr($raw, strlen(self::GUARD)), true);
        if (!is_array($data)) {
            // Stop here: saving over a damaged file would lose the leads in it.
            throw new \RuntimeException('Damaged data file: ' . basename($file));
        }
        return $data;
    }
}
