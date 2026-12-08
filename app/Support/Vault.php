<?php

namespace App\Support;

use PDO;
use Throwable;

/**
 * Secrets lookup. Env vars win; otherwise read the devbox vault
 * (firecontrol.public.ai_providers, peer auth as the OS user running PHP).
 * Values are never logged.
 */
class Vault
{
    /** @var array<string, array<string, mixed>|null> */
    private static array $cache = [];

    public static function get(string $slug, string $field, ?string $envName = null): ?string
    {
        if ($envName !== null && ($v = env($envName)) !== null && $v !== '') {
            return (string) $v;
        }
        if (! config('planner.vault_enabled')) {
            return null;
        }
        if (! array_key_exists($slug, self::$cache)) {
            self::$cache[$slug] = self::load($slug);
        }
        $value = self::$cache[$slug][$field] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return array<string, mixed>|null */
    private static function load(string $slug): ?array
    {
        try {
            $pdo = new PDO('pgsql:dbname=firecontrol', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $stmt = $pdo->prepare('SELECT auth FROM ai_providers WHERE slug = ? AND is_active');
            $stmt->execute([$slug]);
            $auth = $stmt->fetchColumn();

            return $auth === false ? null : json_decode((string) $auth, true);
        } catch (Throwable) {
            return null;
        }
    }
}
