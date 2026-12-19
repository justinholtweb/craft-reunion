<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Support;

use Illuminate\Encryption\MissingAppKeyException;

/**
 * HMAC signing with the application key.
 *
 * Craft 5's `Security::hashData()` and `securityKey` are gone in Craft 6. Reunion signs three
 * things — the form stamp, unsubscribe links and the IP hash — with HMAC-SHA256 over Laravel's
 * `app.key`, which is what core does for its own short signed values (`Mcp\AssetUploads`).
 * Checks use `hash_equals()`.
 *
 * An empty key would make every signature forgeable, so it is refused rather than used.
 */
final class Signer
{
    public static function key(): string
    {
        $key = (string) config('app.key');

        if ($key === '') {
            throw new MissingAppKeyException;
        }

        return $key;
    }

    public static function hmac(string $data): string
    {
        return hash_hmac('sha256', $data, self::key());
    }

    /** `hashData()`'s shape: the signature, then the data. */
    public static function sign(string $data): string
    {
        return self::hmac($data).$data;
    }

    /** `validateData()`'s shape: the data when the signature matches, otherwise null. */
    public static function verify(string $signed): ?string
    {
        if (strlen($signed) < 64) {
            return null;
        }

        $signature = substr($signed, 0, 64);
        $data = substr($signed, 64);

        return hash_equals(self::hmac($data), $signature) ? $data : null;
    }
}
