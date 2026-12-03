<?php
/**
 * Server-driven Pro + referral reward.
 *
 *   POST /v1/pro/state        {device_id, platform?, package?, country?, app_version?}
 *        → {code, rules, grant, referral:{enabled, link, rewards, max_rewards, until, claimed}}
 *        Registers the install on first call (gives it a short code: support ID + referral code).
 *   POST /v1/referrals/claim  {device_id, code, devicecheck_token?, devicecheck_sandbox?, first_launch_ms?}
 *        → {ok:true, new_user_until?} | error referral_*
 *
 * Only X-App-Key is required; a bearer token (signed-in user) also matches email grants.
 */

declare(strict_types=1);

namespace App\Controllers;

use App\Services\DeviceCheck;
use App\Services\ProConfig;
use App\Services\RateLimit;

class ProController extends Controller
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O/1/I

    public function state(array $params): void
    {
        ProConfig::ensureTables($this->db);
        $in = input();
        $deviceId = $this->deviceId($in);
        $country = strtolower((string) str_input($in, 'country', 8, false, ''));
        $country = preg_match('/^[a-z]{2}$/', $country) ? $country : null;
        $user = auth_optional();

        $dev = $this->device($deviceId);
        if (!$dev) {
            RateLimit::guard('pro-register:' . client_ip(), 30, 3600);
            $code = $this->freshCode();
            $this->db->prepare('INSERT INTO pro_devices (device_id, code, platform, package, country, user_id, app_version, created_at, last_seen) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([
                    $deviceId, $code,
                    str_input($in, 'platform', 16), str_input($in, 'package', 191), $country,
                    $user['id'] ?? null, isset($in['app_version']) ? (int) $in['app_version'] : null,
                    now(), now(),
                ]);
            $dev = $this->device($deviceId);
        } else {
            $this->db->prepare('UPDATE pro_devices SET last_seen = ?, country = COALESCE(?, country), user_id = COALESCE(?, user_id), app_version = COALESCE(?, app_version) WHERE device_id = ?')
                ->execute([now(), $country, $user['id'] ?? null, isset($in['app_version']) ? (int) $in['app_version'] : null, $deviceId]);
        }

        $cfg = ProConfig::effective($this->db, $country);
        $grant = ProConfig::grantFor($this->db, $cfg, $dev['code'], $user['email'] ?? null);
        if ($grant) {
            unset($grant['note']); // owner's private note stays on the server
        }

        $ref = $cfg['referral'];
        $refUntil = ProConfig::referralUntil($this->db, $dev['code']);
        $st = $this->db->prepare('SELECT 1 FROM referral_claims WHERE new_device = ?');
        $st->execute([$deviceId]);

        json([
            'code' => $dev['code'],
            'rules' => self::forApp($cfg),
            'grant' => $grant,
            'referral' => [
                'enabled' => !empty($ref['enabled']),
                'link' => rtrim((string) $ref['link_base'], '/') . '/' . $dev['code'],
                'rewards' => ProConfig::rewardCount($this->db, $dev['code']),
                'max_rewards' => (int) $ref['max_rewards'],
                'until' => $refUntil && $refUntil > time() ? gmdate('c', $refUntil) : null,
                'claimed' => (bool) $st->fetchColumn(),
            ],
            'server_time' => gmdate('c'),
        ]);
    }

    public function claim(array $params): void
    {
        ProConfig::ensureTables($this->db);
        $in = input();
        $deviceId = $this->deviceId($in);
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($in['code'] ?? '')));
        RateLimit::guard('ref-claim-ip:' . client_ip(), 10, 86400, 'Too many invite codes from this network today');
        RateLimit::guard('ref-claim-dev:' . $deviceId, 5, 3600);

        $dev = $this->device($deviceId);
        if (!$dev) {
            fail('referral_unknown_device', 'Open the app once while online, then try again', 409);
        }
        $cfg = ProConfig::effective($this->db, $dev['country']);
        $ref = $cfg['referral'];
        if (empty($ref['enabled'])) {
            fail('referral_disabled', 'Invites are not available right now', 409);
        }
        $sharer = $this->deviceByCode($code);
        if (!$sharer) {
            fail('referral_invalid_code', 'This invite code was not found', 404);
        }
        if ($sharer['device_id'] === $deviceId || ($dev['user_id'] && $dev['user_id'] === $sharer['user_id'])) {
            fail('referral_own_code', 'You can\'t use your own invite code', 409);
        }
        // Only fresh installs: new to us, and the app saw a first launch
        // (installed_ms) recently — existing users updating the app don't count.
        $hours = (int) $ref['claim_within_hours'];
        $installedMs = isset($in['installed_ms']) && is_numeric($in['installed_ms']) ? (int) $in['installed_ms'] : 0;
        if ($installedMs <= 0) {
            fail('referral_too_late', 'Invite codes only work on a new install', 409);
        }
        if ($hours > 0 && (strtotime($dev['created_at'] . ' UTC') < time() - $hours * 3600 || $installedMs < (time() - $hours * 3600) * 1000)) {
            fail('referral_too_late', 'Invite codes only work on a new install', 409);
        }
        $st = $this->db->prepare('SELECT 1 FROM referral_claims WHERE new_device = ?');
        $st->execute([$deviceId]);
        if ($st->fetchColumn()) {
            fail('referral_already_claimed', 'An invite code was already used on this phone', 409);
        }

        // Same iPhone after delete + reinstall? Apple keeps bit0 for us.
        $token = (string) ($in['devicecheck_token'] ?? '');
        $sandbox = !empty($in['devicecheck_sandbox']);
        $dc = 'none';
        if ($token !== '' && DeviceCheck::configured()) {
            $before = DeviceCheck::claimedBefore($token, $sandbox);
            if ($before === true) {
                fail('referral_already_claimed', 'An invite code was already used on this phone', 409);
            }
            $dc = $before === false ? 'new' : 'error';
        }

        $rewarded = ProConfig::rewardCount($this->db, $sharer['code']) < (int) $ref['max_rewards'];
        $sharerDays = $rewarded ? (int) $ref['sharer_days'] : 0;
        try {
            $this->db->prepare('INSERT INTO referral_claims (code, referrer_device, new_device, ip, country, devicecheck, rewarded, sharer_days, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$sharer['code'], $sharer['device_id'], $deviceId, client_ip(), $dev['country'], $dc, $rewarded && $sharerDays > 0 ? 1 : 0, $sharerDays, now()]);
        } catch (\PDOException $e) {
            fail('referral_already_claimed', 'An invite code was already used on this phone', 409);
        }
        if ($dc === 'new') {
            DeviceCheck::markClaimed($token, $sandbox);
        }

        $newDays = (int) $ref['new_user_days'];
        json([
            'ok' => true,
            'new_user_until' => $newDays > 0 ? gmdate('c', time() + $newDays * 86400) : null,
            'new_user_days' => $newDays,
        ]);
    }

    // ------------------------------------------------------------------ helpers

    /** Rules as the app reads them (empty maps stay JSON objects). */
    public static function forApp(array $cfg): array
    {
        $features = [];
        foreach (($cfg['features'] ?? []) as $name => $rule) {
            $features[$name] = (object) (is_array($rule) ? $rule : []);
        }
        $cfg['features'] = (object) $features;
        foreach (['paywall', 'referral'] as $k) {
            $cfg[$k]['text'] = (object) ($cfg[$k]['text'] ?? []);
        }
        return $cfg;
    }

    private function deviceId(array $in): string
    {
        $id = (string) ($in['device_id'] ?? '');
        if (!preg_match('/^[A-Za-z0-9-]{16,64}$/', $id)) {
            fail('validation', 'Invalid device_id', 400, ['field' => 'device_id']);
        }
        return $id;
    }

    private function device(string $deviceId): ?array
    {
        $st = $this->db->prepare('SELECT * FROM pro_devices WHERE device_id = ? LIMIT 1');
        $st->execute([$deviceId]);
        $r = $st->fetch();
        return $r ?: null;
    }

    private function deviceByCode(string $code): ?array
    {
        if (!preg_match('/^[A-Z0-9]{4,12}$/', $code)) {
            return null;
        }
        $st = $this->db->prepare('SELECT * FROM pro_devices WHERE code = ? LIMIT 1');
        $st->execute([$code]);
        $r = $st->fetch();
        return $r ?: null;
    }

    private function freshCode(): string
    {
        for ($i = 0; $i < 20; $i++) {
            $c = '';
            for ($j = 0; $j < 6; $j++) {
                $c .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            if (!$this->deviceByCode($c)) {
                return $c;
            }
        }
        fail('server_error', 'Could not create a code', 500);
    }
}
