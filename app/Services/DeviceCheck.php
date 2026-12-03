<?php
/**
 * Apple DeviceCheck: two bits per physical iPhone, kept by Apple across
 * delete-and-reinstall. We use bit0 = "this iPhone already claimed a referral".
 *
 * Optional: configure in _private/config.php
 *   'devicecheck' => ['team_id' => 'XXXXXXXXXX', 'key_id' => 'YYYYYYYYYY', 'p8_path' => PRIVATE_DIR . '/AuthKey_YYYYYYYYYY.p8'],
 * (Apple Developer → Keys → a key with "DeviceCheck" enabled; the APNs key can be reused if DeviceCheck is ticked.)
 * Without it, referrals fall back to one reward per app install.
 */

declare(strict_types=1);

namespace App\Services;

use App\Auth;

class DeviceCheck
{
    public static function configured(): bool
    {
        $c = config('devicecheck');
        return is_array($c) && !empty($c['team_id']) && !empty($c['key_id']) && !empty($c['p8_path']) && is_file((string) $c['p8_path']);
    }

    /**
     * Returns true/false for bit0, or null when Apple can't be asked (not configured,
     * bad token, network). $sandbox = development builds.
     */
    public static function claimedBefore(string $token, bool $sandbox = false): ?bool
    {
        $r = self::call('query_two_bits', $token, [], $sandbox);
        if ($r === null) {
            return null;
        }
        if ($r['status'] === 200 && trim($r['body']) === 'Failed to find bit state') {
            return false; // never set on this device
        }
        if ($r['status'] !== 200) {
            log_msg('devicecheck', 'query ' . $r['status'] . ' ' . substr($r['body'], 0, 200));
            return null;
        }
        $j = json_decode($r['body'], true);
        return is_array($j) ? !empty($j['bit0']) : false;
    }

    public static function markClaimed(string $token, bool $sandbox = false): bool
    {
        $r = self::call('update_two_bits', $token, ['bit0' => true, 'bit1' => false], $sandbox);
        return $r !== null && $r['status'] === 200;
    }

    /** @return array{status:int, body:string}|null */
    private static function call(string $endpoint, string $token, array $extra, bool $sandbox): ?array
    {
        if (!self::configured() || $token === '') {
            return null;
        }
        $jwt = self::jwt();
        if ($jwt === null) {
            return null;
        }
        $host = $sandbox ? 'https://api.development.devicecheck.apple.com' : 'https://api.devicecheck.apple.com';
        $payload = array_merge([
            'device_token' => $token,
            'transaction_id' => uuid(),
            'timestamp' => (int) round(microtime(true) * 1000),
        ], $extra);
        try {
            $res = Http::request('POST', $host . '/v1/' . $endpoint, json_encode($payload), [
                'Authorization: Bearer ' . $jwt,
                'Content-Type: application/json',
            ], 10);
        } catch (\Throwable $e) {
            log_msg('devicecheck', $endpoint . ' failed: ' . $e->getMessage());
            return null;
        }
        return ['status' => (int) ($res['status'] ?? 0), 'body' => (string) ($res['body'] ?? '')];
    }

    private static function jwt(): ?string
    {
        $c = config('devicecheck');
        $cacheFile = CACHE_DIR . '/devicecheck_token.json';
        if (is_file($cacheFile)) {
            $j = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($j) && !empty($j['jwt']) && (time() - (int) ($j['iat'] ?? 0)) < 3000 && ($j['kid'] ?? '') === $c['key_id']) {
                return $j['jwt'];
            }
        }
        $key = openssl_pkey_get_private((string) file_get_contents((string) $c['p8_path']));
        if ($key === false) {
            log_msg('devicecheck', '.p8 could not be loaded');
            return null;
        }
        $iat = time();
        $h = Auth::b64url((string) json_encode(['alg' => 'ES256', 'kid' => $c['key_id']]));
        $p = Auth::b64url((string) json_encode(['iss' => $c['team_id'], 'iat' => $iat]));
        $der = '';
        if (!openssl_sign($h . '.' . $p, $der, $key, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        $jwt = $h . '.' . $p . '.' . Auth::b64url(self::derToRaw($der, 32));
        @file_put_contents($cacheFile, json_encode(['jwt' => $jwt, 'iat' => $iat, 'kid' => $c['key_id']]), LOCK_EX);
        return $jwt;
    }

    private static function derToRaw(string $der, int $partLen): string
    {
        $pos = 2;
        if (ord($der[1]) & 0x80) {
            $pos = 2 + (ord($der[1]) & 0x7f);
        }
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $pos++;
            $len = ord($der[$pos++]);
            $int = ltrim(substr($der, $pos, $len), "\x00");
            $pos += $len;
            $out .= str_pad($int, $partLen, "\x00", STR_PAD_LEFT);
        }
        return $out;
    }
}
