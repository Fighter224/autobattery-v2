<?php

namespace App\Backup;

use App\Support\Systems;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Backup files in one folder per system: <id>.sqlite.gz with the data and <id>.json with the date, size, who made it
 * and a fingerprint. Plain files, so backups need no database table. HQ's shelf holds every system's backups; each
 * computer also has a small shelf of its own.
 */
final class Shelf
{
    private const KEEP = 7;

    private function __construct(private readonly string $folder) {}

    /** The backups HQ keeps for every system. */
    public static function hq(): self
    {
        return new self(storage_path('app/private/backups'));
    }

    /** Copies kept on this computer: the latest backup, and the data as it was before a restore. */
    public static function local(): self
    {
        return new self(storage_path('app/private/backups-here'));
    }

    /** @param array{by?: string, kind?: string} $about */
    public function put(string $system, string $gz, array $about): array
    {
        $folder = $this->folderOf($system);
        File::ensureDirectoryExists($folder);
        $id = now()->format('Ymd-His-u').'-'.Str::lower(Str::random(4));
        $info = ['id' => $id, 'system' => $system, 'made_at' => now()->toIso8601String(), 'size' => strlen($gz), 'sha256' => hash('sha256', $gz),
            'by' => mb_substr((string) ($about['by'] ?? 'automatic'), 0, 150), 'kind' => mb_substr((string) ($about['kind'] ?? 'manual'), 0, 30)];
        // The list reads the .json files, so write that last: a half-written backup is never offered.
        if (File::put("$folder/$id.sqlite.gz", $gz) !== strlen($gz) || File::put("$folder/$id.json", json_encode($info, JSON_PRETTY_PRINT)) === false) {
            throw new BackupFailed('The backup file could not be saved. Is the disk full?');
        }
        $this->prune($system);

        return $info;
    }

    /** @return list<array> newest first */
    public function list(string $system): array
    {
        $files = File::glob($this->folderOf($system).'/*.json');
        rsort($files);

        return array_values(array_filter(array_map(fn ($f) => json_decode(File::get($f), true), $files)));
    }

    /** @return array{info: array, gz: string} */
    public function get(string $system, string $id): array
    {
        $info = collect($this->list($system))->firstWhere('id', $id);
        $file = $info ? $this->folderOf($system)."/{$info['id']}.sqlite.gz" : null;
        if ($file === null || ! File::exists($file)) {
            throw new BackupFailed('That backup is no longer there.');
        }

        return ['info' => $info, 'gz' => File::get($file)];
    }

    /** Keeps the newest seven, and always the newest one made of all systems together. */
    private function prune(string $system): void
    {
        $all = $this->list($system);
        $together = collect($all)->firstWhere('kind', 'all systems')['id'] ?? null;
        foreach (array_slice($all, self::KEEP) as $old) {
            if ($old['id'] !== $together) {
                File::delete([$this->folderOf($system)."/{$old['id']}.json", $this->folderOf($system)."/{$old['id']}.sqlite.gz"]);
            }
        }
    }

    private function folderOf(string $system): string
    {
        if (! in_array($system, Systems::ALL, true)) {
            throw new BackupFailed('Unknown system.');
        }

        return $this->folder.'/'.$system;
    }
}
