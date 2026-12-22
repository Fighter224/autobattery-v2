<?php

namespace App\Support;

use App\Link\Link;
use App\Link\LinkUnavailable;
use App\Link\Outbox;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Pictures of payments and receipts (an e-wallet screenshot, a transfer slip, a cheque). Kept as private files on the
 * system's own computer, never public, and copied to HQ, so a lost computer or a restored backup gets them back.
 *
 * The database keeps a short path, e.g. sales/2026/12/<uuid>.jpg. The file is storage/app/private/proofs/<path> on the
 * system's computer and storage/app/private/proofs-at-hq/<path> at HQ.
 */
final class Proofs
{
    /** Tables that keep a proof_path, per system. */
    public const TABLES = ['sales' => ['payments'], 'accounting' => ['supplier_payments', 'operating_expenses']];

    public const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public const MAX_KB = 5120;

    /** Bigger photos are made smaller (when PHP has GD) so they are quick to send and view. */
    private const LONGEST_SIDE = 1600;

    /** Checks an uploaded picture and saves it on this computer. @return string the path to keep in the database */
    public static function store(string $system, UploadedFile $file): string
    {
        if (! isset(self::TABLES[$system])) {
            throw new InvalidArgumentException("$system keeps no pictures.");
        }
        $bytes = (string) $file->get();
        $type = self::typeOf($bytes);
        if ($type === null) {
            throw ValidationException::withMessages(['proof' => 'The picture must be a photo or screenshot (JPG, PNG or WebP).']);
        }
        if (strlen($bytes) > self::MAX_KB * 1024) {
            throw ValidationException::withMessages(['proof' => 'The picture is bigger than 5 MB.']);
        }
        [$bytes, $ext] = self::shrink($bytes, self::TYPES[$type]);
        $path = $system.'/'.now()->format('Y/m').'/'.Str::uuid().'.'.$ext;
        File::ensureDirectoryExists(dirname(self::here($path)));
        if (File::put(self::here($path), $bytes) !== strlen($bytes)) {
            throw ValidationException::withMessages(['proof' => 'The picture could not be saved. Is the disk full?']);
        }

        return $path;
    }

    /**
     * Saves the picture, then runs $record with its path (null when there is none). If $record fails, the picture is
     * removed again, so no file is left without a payment.
     */
    public static function with(string $system, ?UploadedFile $file, callable $record): mixed
    {
        $path = $file ? self::store($system, $file) : null;
        try {
            return $record($path);
        } catch (\Throwable $e) {
            if ($path !== null) {
                File::delete(self::here($path));
            }
            throw $e;
        }
    }

    /**
     * Tells HQ to keep a copy. Call it inside the transaction that saves the payment: the event is saved with it. The
     * picture itself is read from the file when the event is sent (see attach), so the outbox and backups stay small.
     */
    public static function shareWithHq(string $system, string $path): void
    {
        self::check($path, $system);
        Outbox::add($system, 'hq', 'proof.stored', $path, [
            'system' => $system, 'path' => $path, 'sha256' => hash_file('sha256', self::here($path)), 'size' => filesize(self::here($path)),
        ]);
    }

    /** Outbox: adds the picture to a proof.stored event just before it is sent. */
    public static function attach(string $kind, array $payload): array
    {
        if ($kind !== 'proof.stored') {
            return $payload;
        }
        $file = self::here(self::check((string) ($payload['path'] ?? '')));
        if (! File::exists($file)) {
            throw new RuntimeException('The picture file is no longer on this computer.');
        }

        return $payload + ['data' => base64_encode(File::get($file))];
    }

    /** HQ: keeps the copy sent by a system. Safe to run twice; refuses a picture that arrived damaged. */
    public static function keepAtHq(array $p): void
    {
        $path = self::check((string) ($p['path'] ?? ''), (string) ($p['system'] ?? ''));
        $bytes = base64_decode((string) ($p['data'] ?? ''), true);
        if ($bytes === false || ! hash_equals((string) ($p['sha256'] ?? ''), hash('sha256', $bytes))) {
            throw new InvalidArgumentException('The picture arrived damaged.');
        }
        $file = self::atHq($path);
        if (File::exists($file) && hash_file('sha256', $file) === $p['sha256']) {
            return;
        }
        File::ensureDirectoryExists(dirname($file));
        File::put($file, $bytes);
    }

    /** Link call proof.get: the owning system answers from its own files, HQ from its copies. */
    public static function answer(string $system, array $data): array
    {
        $path = self::check((string) ($data['path'] ?? ''), $system === 'hq' ? null : $system);
        $file = $system === 'hq' ? self::atHq($path) : self::here($path);
        if (! File::exists($file)) {
            return ['missing' => true];
        }
        $bytes = File::get($file);

        return ['data' => base64_encode($bytes), 'sha256' => hash('sha256', $bytes)];
    }

    /**
     * A picture to show: from this computer, else from the system that took it, else from HQ's copy. A picture found
     * elsewhere for a system that runs here is saved again on this computer.
     *
     * @return array{state: 'ok'|'missing'|'offline', bytes?: string, from?: string}
     */
    public static function fetch(string $path): array
    {
        $system = explode('/', self::check($path))[0];
        $here = Systems::runsHere($system);
        if ($here && File::exists(self::here($path))) {
            return ['state' => 'ok', 'bytes' => File::get(self::here($path)), 'from' => $system];
        }
        $reached = false;
        foreach ($here ? ['hq'] : [$system, 'hq'] as $from) {
            try {
                $sent = Link::call($from, 'proof.get', ['system' => $system, 'path' => $path]);
            } catch (LinkUnavailable) {
                continue;
            }
            $reached = true;
            $bytes = self::unpack($sent);
            if ($bytes !== null) {
                if ($here) {
                    self::putHere($path, $bytes);
                }

                return ['state' => 'ok', 'bytes' => $bytes, 'from' => $from];
            }
        }

        return ['state' => $reached ? 'missing' : 'offline'];
    }

    /**
     * After a restore: pictures the restored data points to but this computer does not have are asked from HQ.
     *
     * @return array{back: int, missing: int, hq_off: bool}
     */
    public static function bringBack(string $system): array
    {
        $back = $missing = 0;
        $hqOff = false;
        foreach (self::TABLES[$system] ?? [] as $table) {
            foreach (DB::connection($system)->table($table)->whereNotNull('proof_path')->pluck('proof_path') as $path) {
                if (! self::valid($path, $system) || File::exists(self::here($path))) {
                    continue;
                }
                if (! $hqOff) {
                    try {
                        $bytes = self::unpack(Link::call('hq', 'proof.get', ['system' => $system, 'path' => $path]));
                        if ($bytes !== null) {
                            self::putHere($path, $bytes);
                            $back++;

                            continue;
                        }
                    } catch (LinkUnavailable) {
                        $hqOff = true;
                    }
                }
                $missing++;
            }
        }

        return ['back' => $back, 'missing' => $missing, 'hq_off' => $hqOff];
    }

    /** HQ: how many pictures it keeps for one system. */
    public static function countAtHq(string $system): int
    {
        $folder = storage_path("app/private/proofs-at-hq/$system");

        return File::isDirectory($folder) ? count(File::allFiles($folder)) : 0;
    }

    public static function mime(string $bytes): string
    {
        return self::typeOf($bytes) ?? 'image/jpeg';
    }

    public static function here(string $path): string
    {
        return storage_path('app/private/proofs/'.$path);
    }

    public static function atHq(string $path): string
    {
        return storage_path('app/private/proofs-at-hq/'.$path);
    }

    public static function valid(string $path, ?string $system = null): bool
    {
        return preg_match('#^(sales|accounting)/\d{4}/\d{2}/[0-9a-f-]{36}\.(jpg|png|webp)$#', $path, $m) === 1
            && ($system === null || $m[1] === $system);
    }

    /** Only paths this class made: nothing outside the pictures folder can be read or written. */
    private static function check(string $path, ?string $system = null): string
    {
        if (! self::valid($path, $system)) {
            throw new InvalidArgumentException('Unknown picture.');
        }

        return $path;
    }

    private static function unpack(array $sent): ?string
    {
        $bytes = base64_decode((string) ($sent['data'] ?? ''), true);

        return $bytes && hash_equals((string) ($sent['sha256'] ?? ''), hash('sha256', $bytes)) ? $bytes : null;
    }

    private static function putHere(string $path, string $bytes): void
    {
        File::ensureDirectoryExists(dirname(self::here($path)));
        File::put(self::here($path), $bytes);
    }

    /** What the bytes really are (not what the file name says). Works without GD. */
    private static function typeOf(string $bytes): ?string
    {
        $info = $bytes === '' ? false : @getimagesizefromstring($bytes);

        return $info !== false && isset(self::TYPES[$info['mime'] ?? '']) ? $info['mime'] : null;
    }

    /** With GD: at most 1600 px on the longest side, saved as JPEG (which also drops location data). Without: as it is. */
    private static function shrink(string $bytes, string $ext): array
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            return [$bytes, $ext];
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return [$bytes, $ext];
        }
        $image = self::upright($image, $bytes);
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1, self::LONGEST_SIDE / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // screenshots with see-through parts get white
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($out, null, 80);

        return [(string) ob_get_clean(), 'jpg'];
    }

    /** Phone photos say in their EXIF data which way is up. */
    private static function upright(\GdImage $image, string $bytes): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180, 6 => -90, 8 => 90, default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }
}
