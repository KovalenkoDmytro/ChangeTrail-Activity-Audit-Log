<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Finds the visitor's real IP address behind Cloudflare or another reverse proxy.
 *
 * Forwarding headers are easy to fake, so they are only read when the request really comes from a trusted
 * proxy: REMOTE_ADDR must be inside Cloudflare's published ranges (bundled below, no remote requests) or in
 * the owner's list of trusted proxies. Otherwise REMOTE_ADDR is used as before.
 */
final class Kovalenko_Admin_Change_Audit_Proxy
{
    public const MODE_AUTO = 'auto';
    public const MODE_CUSTOM = 'custom';
    public const MODE_OFF = 'off';

    /** Cloudflare ranges from https://www.cloudflare.com/ips/ (checked December 2026). */
    public const CLOUDFLARE_RANGES = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    /** @var array{ip: string, proxy: string}|null */
    private static ?array $resolved = null;

    /**
     * Client IP and, when it came through a trusted proxy, the proxy's own address.
     *
     * @return array{ip: string, proxy: string}
     */
    public static function resolve(): array
    {
        if (self::$resolved !== null) {
            return self::$resolved;
        }

        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- Each value is validated with filter_var() below.
        $remote = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : '';
        $cf = isset($_SERVER['HTTP_CF_CONNECTING_IP']) ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_CF_CONNECTING_IP'])) : '';
        $forwarded = isset($_SERVER['HTTP_X_FORWARDED_FOR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_X_FORWARDED_FOR'])) : '';
        // phpcs:enable

        self::$resolved = self::resolve_from(
            $remote,
            $cf,
            $forwarded,
            (string) Kovalenko_Admin_Change_Audit_Settings::get('proxy_mode'),
            (array) Kovalenko_Admin_Change_Audit_Settings::get('trusted_proxies')
        );

        return self::$resolved;
    }

    /** Clears the per-request cache (used after settings change and in tests). */
    public static function reset(): void
    {
        self::$resolved = null;
    }

    /**
     * Pure resolver, separated from the request for testing.
     *
     * @param list<string> $trusted Custom trusted proxy IPs or CIDR ranges.
     *
     * @return array{ip: string, proxy: string}
     */
    public static function resolve_from(string $remote, string $cf_connecting_ip, string $x_forwarded_for, string $mode, array $trusted): array
    {
        $remote = self::valid($remote);
        $plain = ['ip' => $remote, 'proxy' => ''];
        if ($remote === '' || $mode === self::MODE_OFF) {
            return $plain;
        }

        $custom = $mode === self::MODE_CUSTOM ? $trusted : [];
        $is_cloudflare = self::in_ranges($remote, self::CLOUDFLARE_RANGES);
        $is_custom = $custom !== [] && self::in_ranges($remote, $custom);

        if (! $is_cloudflare && ! $is_custom) {
            return $plain;
        }

        // Cloudflare always sends CF-Connecting-IP with the visitor's address.
        $cf_ip = self::valid($cf_connecting_ip);
        if ($is_cloudflare && $cf_ip !== '') {
            return ['ip' => $cf_ip, 'proxy' => $remote];
        }

        // X-Forwarded-For: "client, proxy1, proxy2". Walk from the right and take the first address that is
        // not itself a trusted proxy; anything left of it could have been written by the client.
        $chain = array_reverse(array_filter(array_map('trim', explode(',', $x_forwarded_for))));
        $all_trusted = array_merge(self::CLOUDFLARE_RANGES, $custom);
        foreach ($chain as $hop) {
            $hop = self::valid($hop);
            if ($hop === '') {
                break;
            }
            if (! self::in_ranges($hop, $all_trusted)) {
                return ['ip' => $hop, 'proxy' => $remote];
            }
        }

        // A trusted proxy that did not say who the visitor is (for example a CDN health check).
        return $plain;
    }

    public static function is_cloudflare(string $ip): bool
    {
        return self::valid($ip) !== '' && self::in_ranges($ip, self::CLOUDFLARE_RANGES);
    }

    private static function valid(string $ip): string
    {
        $ip = trim($ip);
        // "[2001:db8::1]:443" or "203.0.113.5:443" from some proxies.
        if (preg_match('/^\[([0-9a-f:.]+)\](?::\d+)?$/i', $ip, $m) === 1) {
            $ip = $m[1];
        } elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $ip, $m) === 1) {
            $ip = $m[1];
        }

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
    }

    /**
     * @param list<string> $ranges IPs or CIDR ranges, IPv4 or IPv6.
     */
    public static function in_ranges(string $ip, array $ranges): bool
    {
        $packed = @inet_pton($ip); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid input returns false.
        if ($packed === false) {
            return false;
        }

        foreach ($ranges as $range) {
            $range = trim((string) $range);
            $bits = null;
            if (str_contains($range, '/')) {
                [$range, $bits] = explode('/', $range, 2);
                $bits = (int) $bits;
            }
            $subnet = @inet_pton($range); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid input returns false.
            if ($subnet === false || strlen($subnet) !== strlen($packed)) {
                continue;
            }
            $max = strlen($packed) * 8;
            $bits = $bits === null ? $max : max(0, min($max, $bits));

            $bytes = intdiv($bits, 8);
            if (substr($packed, 0, $bytes) !== substr($subnet, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($packed[$bytes]) & $mask) === (ord($subnet[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validates a list of trusted proxies typed by the owner: one IP or CIDR per line.
     *
     * @param list<string>|string $input
     *
     * @return list<string>
     */
    public static function sanitize_ranges($input): array
    {
        if (is_string($input)) {
            $input = preg_split('/[\s,]+/', $input) ?: [];
        }

        $valid = [];
        foreach ((array) $input as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            $address = $entry;
            $bits = null;
            if (str_contains($entry, '/')) {
                [$address, $bits] = explode('/', $entry, 2);
                if (! ctype_digit($bits)) {
                    continue;
                }
            }
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $max = str_contains($address, ':') ? 128 : 32;
            if ($bits !== null && (int) $bits > $max) {
                continue;
            }
            $valid[] = $bits !== null ? $address . '/' . (int) $bits : $address;
        }

        return array_slice(array_values(array_unique($valid)), 0, 50);
    }
}
