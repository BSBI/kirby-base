<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use RuntimeException;

/**
 * Keeps each day's crawler requests from Cloudflare as a JSON file, because
 * Cloudflare keeps only about 31 days of history on the free plan.
 *
 * The raw rows (user agent, path, status, count, the server's status, the
 * verified-bot category) are kept rather than totals,
 * so the figures can be recalculated when the bot list or robots.txt changes.
 */
final readonly class CrawlerDayStore
{
    /**
     * @param string $dir the folder holding one file per day (created when first needed)
     */
    public function __construct(private string $dir)
    {
    }

    /**
     * Whether a day has been saved.
     *
     * @param string $day YYYY-MM-DD
     * @return bool
     */
    public function has(string $day): bool
    {
        return is_file($this->file($day));
    }

    /**
     * Save a day's rows.
     *
     * @param string $day YYYY-MM-DD
     * @param list<array{0: string, 1: string, 2: int, 3: int, 4: int, 5: string}> $rows
     *     user agent, path, status sent, count,
     *     the server's own status (0 when Cloudflare answered without asking it),
     *     and Cloudflare's verified-bot category ('' when it couldn't verify the crawler)
     * @param bool $incomplete true if Cloudflare's row limit cut the day short
     * @throws RuntimeException if the file can't be written
     */
    public function save(string $day, array $rows, bool $incomplete): void
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new RuntimeException("Can't create {$this->dir}");
        }
        $json = (string)json_encode(['day' => $day, 'incomplete' => $incomplete, 'rows' => $rows]);
        if (file_put_contents($this->file($day), $json, LOCK_EX) === false) {
            throw new RuntimeException("Can't write the crawler figures for {$day}");
        }
    }

    /**
     * A saved day, or null if there is none (or it can't be read).
     *
     * @param string $day YYYY-MM-DD
     * @return array{incomplete: bool, rows: list<array{0: string, 1: string, 2: int, 3: int, 4: int, 5: string}>}|null
     */
    public function load(string $day): ?array
    {
        if (!$this->has($day)) {
            return null;
        }
        $data = json_decode((string)file_get_contents($this->file($day)), true);
        if (!is_array($data) || !is_array($data['rows'] ?? null)) {
            return null;
        }
        $rows = [];
        foreach ($data['rows'] as $row) {
            if (
                is_array($row) && is_string($row[0] ?? null) && is_string($row[1] ?? null)
                && is_int($row[2] ?? null) && is_int($row[3] ?? null) && is_int($row[4] ?? null)
                && is_string($row[5] ?? null)
            ) {
                $rows[] = [$row[0], $row[1], $row[2], $row[3], $row[4], $row[5]];
            }
        }
        return ['incomplete' => ($data['incomplete'] ?? false) === true, 'rows' => $rows];
    }

    /**
     * @param string $day YYYY-MM-DD
     * @return string
     */
    private function file(string $day): string
    {
        return rtrim($this->dir, '/') . '/' . preg_replace('/[^0-9-]/', '', $day) . '.json';
    }
}
