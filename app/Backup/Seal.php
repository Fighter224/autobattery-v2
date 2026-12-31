<?php

namespace App\Backup;

/**
 * Backups hold customers' details, so every file is encrypted (AES-256-GCM): on this computer, on its way to HQ, at HQ and on
 * a USB drive. The key comes from BACKUP_KEY, or from the LINK_TOKEN all five computers share, so any of them can open its own
 * backup again after a reinstall. Backups made before this are not encrypted and still open.
 */
final class Seal
{
    private const MARK = 'ABSEAL1';

    private const CIPHER = 'aes-256-gcm';

    public static function close(string $data): string
    {
        $iv = random_bytes(12);
        $sealed = openssl_encrypt($data, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag);

        return self::MARK.$iv.$tag.$sealed;
    }

    public static function open(string $file): string
    {
        if (! str_starts_with($file, self::MARK)) {
            return $file;
        }
        $at = strlen(self::MARK);
        $data = openssl_decrypt(substr($file, $at + 28), self::CIPHER, self::key(), OPENSSL_RAW_DATA, substr($file, $at, 12), substr($file, $at + 12, 16));
        if ($data === false) {
            throw new BackupFailed('This backup cannot be opened: the file is damaged, or it was made with another LINK_TOKEN or BACKUP_KEY. Nothing was changed.');
        }

        return $data;
    }

    private static function key(): string
    {
        return hash('sha256', 'autobattery-backup:'.(config('autobattery.backup_key') ?: config('autobattery.link_token') ?: config('app.key')), true);
    }
}
