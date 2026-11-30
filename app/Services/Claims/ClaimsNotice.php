<?php

namespace App\Services\Claims;

use App\Services\CivicMove\CivicMoveService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The "file a claim" notice the app shows on wallets emptied in the
 * November 2026 theft. Off unless a valid notice file says it is open;
 * anything invalid counts as off.
 *
 * The addresses are public chain data: the inputs of the theft
 * transactions. Nothing else belongs in the list.
 */
class ClaimsNotice
{
    public const MAX_ADDRESSES = 5000;

    public const MAX_TITLE = 80;

    public const MAX_MESSAGE = 400;

    public const URL_PREFIX = 'https://martianrepublic.org/';

    public const OFF = ['open' => false];

    public function path(): string
    {
        return (string) config('claims.notice_file');
    }

    /**
     * What GET /api/claims/notice answers. Cached per version of the file,
     * so a change shows at once without anyone clearing a cache.
     */
    public function current(): array
    {
        $path = $this->path();
        clearstatcache(true, $path);
        if (! is_file($path)) {
            return self::OFF;
        }
        // Writes replace the file (new inode), so this changes with every write.
        $version = md5($path.'|'.fileinode($path).'|'.filemtime($path).'|'.filesize($path));

        return Cache::remember('claims_notice:'.$version, 3600, function () use ($path) {
            $raw = @file_get_contents($path);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            $problem = is_array($data) ? self::problem($data) : 'the file is not a JSON object';
            if ($problem !== null) {
                Log::warning("Claims notice is off because the notice file is invalid: {$problem}");

                return self::OFF;
            }

            return self::normalise($data);
        });
    }

    /**
     * Why the notice data is not acceptable, or null if it is.
     */
    public static function problem(array $data): ?string
    {
        if (! array_key_exists('open', $data) || ! is_bool($data['open'])) {
            return '"open" must be true or false';
        }
        if ($data['open'] === false) {
            return null;
        }

        $incident = $data['incident'] ?? null;
        if (! is_string($incident) || ! preg_match('/^\d{4}-\d{2}$/', $incident)) {
            return '"incident" must look like 2026-11';
        }
        foreach (['title' => self::MAX_TITLE, 'message' => self::MAX_MESSAGE] as $field => $max) {
            $text = $data[$field] ?? null;
            if (! is_string($text) || trim($text) === '' || mb_strlen($text) > $max || ! mb_check_encoding($text, 'UTF-8')) {
                return "\"{$field}\" must be text of 1 to {$max} characters";
            }
        }
        $url = $data['url'] ?? null;
        if (! is_string($url) || ! str_starts_with($url, self::URL_PREFIX) || strlen($url) > 300
            || filter_var($url, FILTER_VALIDATE_URL) === false || preg_match('/[\s"<>]/', $url)) {
            return '"url" must be a link starting with '.self::URL_PREFIX;
        }

        $addresses = $data['addresses'] ?? null;
        if (! is_array($addresses) || ! array_is_list($addresses) || $addresses === []) {
            return '"addresses" must be a non-empty list';
        }
        if (count($addresses) > self::MAX_ADDRESSES) {
            return '"addresses" has more than '.self::MAX_ADDRESSES.' entries';
        }
        foreach ($addresses as $i => $address) {
            if (! CivicMoveService::isMarscoinAddress($address)) {
                return "address #{$i} is not a valid Marscoin address";
            }
        }

        return null;
    }

    /**
     * Only the published fields, in a fixed order.
     */
    public static function normalise(array $data): array
    {
        if ($data['open'] !== true) {
            return self::OFF;
        }

        return [
            'open' => true,
            'incident' => $data['incident'],
            'title' => $data['title'],
            'message' => $data['message'],
            'url' => $data['url'],
            'addresses' => array_values(array_unique($data['addresses'])),
        ];
    }

    /**
     * Validates and writes the notice file atomically. Returns the problem,
     * or null once written.
     */
    public function write(array $data): ?string
    {
        $problem = self::problem($data);
        if ($problem !== null) {
            return $problem;
        }

        $path = $this->path();
        $dir = dirname($path);
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return "cannot create {$dir}";
        }
        $json = json_encode(self::normalise($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (file_put_contents($tmp, $json) === false || ! chmod($tmp, 0644) || ! rename($tmp, $path)) {
            @unlink($tmp);

            return "cannot write {$path}";
        }

        return null;
    }

    /**
     * The notice file as it is, decoded, or null if absent or unreadable.
     */
    public function stored(): ?array
    {
        $path = $this->path();
        if (! is_file($path)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }
}
