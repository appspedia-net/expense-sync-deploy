<?php
/**
 * Server-driven Pro: feature rules, paywall text, server grants and referral settings.
 *
 * The owner edits one JSON document in the dashboard (/admin-tech/pro). The app
 * reads it with POST /v1/pro/state at launch and falls back to its own built-in
 * defaults (the same values as DEFAULTS below) when the server can't be reached.
 *
 * Document shape (every key optional — missing keys fall back to DEFAULTS):
 *
 *   features   { "<feature>": { free?: bool, limit?: int, free_uses?: int, plans?: ["monthly","yearly","lifetime"] } }
 *              limit      = how many a free user may create (counted features)
 *              free_uses  = uses a free user gets before the feature locks
 *              plans      = which purchases unlock it (default: all)
 *   grant_all  { enabled: bool, until: "YYYY-MM-DD" | null }   — everyone is Pro (promos)
 *   paywall    { plans, default_plan, after_onboarding, after_transactions, launch_every_days, save_badge, items, text{} }
 *              text values are a string or { "en": "...", "ur": "...", ... }
 *   referral   { enabled, sharer_days, new_user_days, max_rewards, claim_within_hours, auto_paste, link_base, text{} }
 *   countries  { "pk": { …same keys, deep-merged over the rest for that country… } }
 */

declare(strict_types=1);

namespace App\Services;

use PDO;

class ProConfig
{
    public const PLANS = ['monthly', 'yearly', 'lifetime'];

    /** Every feature the app knows. Counted features use "limit"; the rest are on/off. */
    public const FEATURES = [
        'accounts' => 'Accounts (count)',
        'category_budgets' => 'Category budgets (count)',
        'goals' => 'Savings goals (count)',
        'recurring' => 'Recurring rules (count)',
        'templates' => 'Templates (count)',
        'spaces' => 'Shared spaces (count)',
        'space_members' => 'Members per shared space (count)',
        'export' => 'PDF / Excel / JSON export',
        'trip_pdf' => 'Trip summary PDF (spaces)',
        'receipt_scan' => 'AI receipt scan',
        'auto_backup' => 'iCloud auto backup',
        'auto_export' => 'Scheduled auto-export',
        'app_icons' => 'Alternate app icons',
        'themes' => 'Colour themes',
        'net_worth' => 'Net worth tracking',
        'multi_currency' => 'Multi-currency entries / accounts',
        'web_access' => 'Open on your computer',
    ];

    public const DEFAULTS = [
        'features' => [
            'accounts' => ['limit' => 2],
            'category_budgets' => ['limit' => 2],
            'goals' => ['limit' => 1],
            'recurring' => ['limit' => 1],
            'templates' => ['limit' => 3],
            'spaces' => ['limit' => 1],
            'space_members' => ['limit' => 3],
            'export' => ['free_uses' => 0],
            'trip_pdf' => ['free_uses' => 0],
            'receipt_scan' => ['free_uses' => 0],
            'auto_backup' => [],
            'auto_export' => [],
            'app_icons' => [],
            'themes' => [],
            'net_worth' => [],
            'multi_currency' => [],
            'web_access' => [],
        ],
        'grant_all' => ['enabled' => false, 'until' => null],
        'paywall' => [
            'plans' => ['yearly', 'monthly', 'lifetime'],
            'default_plan' => 'yearly',
            'after_onboarding' => true,
            'after_transactions' => 10,
            'launch_every_days' => 0,
            'save_badge' => true,
            'items' => ['auto_backup', 'export', 'web_access', 'budgets', 'limits', 'spaces', 'themes', 'no_ads'],
            'text' => [],
        ],
        'referral' => [
            'enabled' => false,
            'sharer_days' => 7,
            'new_user_days' => 0,
            'max_rewards' => 5,
            'claim_within_hours' => 72,
            'auto_paste' => true,
            'link_base' => 'https://codevessa.com/r/',
            'text' => [],
        ],
        'countries' => [],
    ];

    // ------------------------------------------------------------------ storage

    public static function ensureTables(PDO $db): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $flag = CACHE_DIR . '/pro_schema_v1';
        if (is_file($flag)) {
            $done = true;
            return;
        }
        $db->exec("CREATE TABLE IF NOT EXISTS pro_settings (
            id          TINYINT UNSIGNED NOT NULL,
            json        MEDIUMTEXT   NOT NULL,
            updated_at  DATETIME     NOT NULL,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS pro_devices (
            device_id   VARCHAR(64)  NOT NULL,
            code        VARCHAR(12)  NOT NULL,
            platform    VARCHAR(16)  NULL,
            package     VARCHAR(191) NULL,
            country     VARCHAR(8)   NULL,
            user_id     CHAR(36)     NULL,
            app_version INT UNSIGNED NULL,
            created_at  DATETIME     NOT NULL,
            last_seen   DATETIME     NOT NULL,
            PRIMARY KEY (device_id),
            UNIQUE KEY uq_pro_dev_code (code),
            KEY ix_pro_dev_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS pro_grants (
            id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
            kind        VARCHAR(8)   NOT NULL,
            value       VARCHAR(191) NOT NULL,
            until       DATETIME     NULL,
            note        VARCHAR(191) NULL,
            created_at  DATETIME     NOT NULL,
            PRIMARY KEY (id),
            KEY ix_pro_grant (kind, value)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS referral_claims (
            id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
            code           VARCHAR(12)  NOT NULL,
            referrer_device VARCHAR(64) NOT NULL,
            new_device     VARCHAR(64)  NOT NULL,
            ip             VARCHAR(45)  NULL,
            country        VARCHAR(8)   NULL,
            devicecheck    VARCHAR(12)  NULL,
            rewarded       TINYINT(1)   NOT NULL DEFAULT 0,
            sharer_days    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            created_at     DATETIME     NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_ref_new_device (new_device),
            KEY ix_ref_code (code, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!is_dir(CACHE_DIR)) {
            @mkdir(CACHE_DIR, 0775, true);
        }
        @file_put_contents($flag, now());
        $done = true;
    }

    /** The owner's saved document (raw, not merged), or [] when never saved. */
    public static function saved(PDO $db): array
    {
        self::ensureTables($db);
        $raw = $db->query('SELECT json FROM pro_settings WHERE id = 1')->fetchColumn();
        $j = $raw ? json_decode((string) $raw, true) : null;
        return is_array($j) ? $j : [];
    }

    public static function save(PDO $db, array $doc): void
    {
        self::ensureTables($db);
        $json = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $db->prepare('REPLACE INTO pro_settings (id, json, updated_at) VALUES (1, ?, ?)')->execute([$json, now()]);
    }

    /** Defaults ← saved document ← country override. */
    public static function effective(PDO $db, ?string $country = null): array
    {
        $defaults = json_decode((string) json_encode(self::DEFAULTS), true);
        $doc = self::merge($defaults, self::saved($db));
        $cc = strtolower((string) $country);
        $over = $doc['countries'][$cc] ?? null;
        unset($doc['countries']);
        if (is_array($over)) {
            $doc = self::merge($doc, $over);
            unset($doc['countries']);
        }
        return $doc;
    }

    /**
     * Deep merge: associative arrays merge key by key; lists and scalars replace.
     */
    public static function merge(array $base, array $over): array
    {
        foreach ($over as $k => $v) {
            if (is_array($v) && !self::isList($v) && isset($base[$k]) && is_array($base[$k]) && !self::isList($base[$k])) {
                $base[$k] = self::merge($base[$k], $v);
            } else {
                $base[$k] = $v;
            }
        }
        return $base;
    }

    private static function isList(array $a): bool
    {
        return $a === [] ? false : array_keys($a) === range(0, count($a) - 1);
    }

    /**
     * Checks a document the owner typed. Returns a list of human-readable problems (empty = fine).
     */
    public static function validate(array $doc): array
    {
        $err = [];
        $known = ['features', 'grant_all', 'paywall', 'referral', 'countries'];
        foreach (array_keys($doc) as $k) {
            if (!in_array($k, $known, true)) {
                $err[] = "Unknown top-level key \"$k\" (allowed: " . implode(', ', $known) . ')';
            }
        }
        $checkPart = function (array $part, string $where) use (&$err): void {
            foreach (($part['features'] ?? []) as $f => $rule) {
                if (!is_array($rule)) {
                    $err[] = "$where features.$f must be an object";
                    continue;
                }
                foreach ($rule as $rk => $rv) {
                    if (!in_array($rk, ['free', 'limit', 'free_uses', 'plans'], true)) {
                        $err[] = "$where features.$f: unknown setting \"$rk\" (free, limit, free_uses, plans)";
                    } elseif ($rk === 'free' && !is_bool($rv)) {
                        $err[] = "$where features.$f.free must be true or false";
                    } elseif (($rk === 'limit' || $rk === 'free_uses') && (!is_int($rv) || $rv < -1)) {
                        $err[] = "$where features.$f.$rk must be a whole number (-1 = unlimited)";
                    } elseif ($rk === 'plans' && (!is_array($rv) || array_diff($rv, self::PLANS))) {
                        $err[] = "$where features.$f.plans may only contain " . implode(', ', self::PLANS);
                    }
                }
            }
            $pw = $part['paywall'] ?? [];
            if (isset($pw['plans']) && (!is_array($pw['plans']) || array_diff($pw['plans'], self::PLANS))) {
                $err[] = "$where paywall.plans may only contain " . implode(', ', self::PLANS);
            }
            if (isset($pw['default_plan']) && !in_array($pw['default_plan'], self::PLANS, true)) {
                $err[] = "$where paywall.default_plan must be one of " . implode(', ', self::PLANS);
            }
            foreach (['after_transactions', 'launch_every_days'] as $n) {
                if (isset($pw[$n]) && (!is_int($pw[$n]) || $pw[$n] < 0)) {
                    $err[] = "$where paywall.$n must be a whole number ≥ 0";
                }
            }
            foreach (['sharer_days', 'new_user_days', 'max_rewards', 'claim_within_hours'] as $n) {
                if (isset($part['referral'][$n]) && (!is_int($part['referral'][$n]) || $part['referral'][$n] < 0)) {
                    $err[] = "$where referral.$n must be a whole number ≥ 0";
                }
            }
            $until = $part['grant_all']['until'] ?? null;
            if ($until !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $until)) {
                $err[] = "$where grant_all.until must be YYYY-MM-DD or null";
            }
        };
        $checkPart($doc, '');
        foreach (($doc['countries'] ?? []) as $cc => $part) {
            if (!preg_match('/^[a-z]{2}$/', (string) $cc) || !is_array($part)) {
                $err[] = "countries.$cc: use a 2-letter lowercase country code with an object";
                continue;
            }
            $checkPart($part, "countries.$cc:");
        }
        return array_map('trim', $err);
    }

    // ------------------------------------------------------------------ grants

    /**
     * Active server grant for a device code and/or a signed-in user's email, or null.
     * Returns ['until' => ISO8601|null, 'note' => string|null, 'source' => 'all'|'code'|'email'].
     */
    public static function grantFor(PDO $db, array $cfg, ?string $code, ?string $email): ?array
    {
        $all = $cfg['grant_all'] ?? [];
        if (!empty($all['enabled'])) {
            $until = !empty($all['until']) ? strtotime($all['until'] . ' 23:59:59 UTC') : null;
            if ($until === null || $until > time()) {
                return ['until' => $until ? gmdate('c', $until) : null, 'note' => null, 'source' => 'all'];
            }
        }
        $where = [];
        $args = [];
        if ($code) {
            $where[] = "(kind = 'code' AND value = ?)";
            $args[] = strtoupper($code);
        }
        if ($email) {
            $where[] = "(kind = 'email' AND value = ?)";
            $args[] = strtolower(trim($email));
        }
        if (!$where) {
            return null;
        }
        $st = $db->prepare('SELECT kind, until, note FROM pro_grants WHERE (' . implode(' OR ', $where) . ') AND (until IS NULL OR until > ?) ORDER BY until IS NULL DESC, until DESC LIMIT 1');
        $args[] = now();
        $st->execute($args);
        $g = $st->fetch();
        if (!$g) {
            return null;
        }
        return [
            'until' => $g['until'] ? gmdate('c', strtotime($g['until'] . ' UTC')) : null,
            'note' => $g['note'],
            'source' => $g['kind'],
        ];
    }

    // ------------------------------------------------------------------ referral

    /**
     * Pro-until for a sharer from their rewarded claims: each reward adds
     * sharer_days, counted from the later of the claim time and the running end.
     */
    public static function referralUntil(PDO $db, string $code): ?int
    {
        $st = $db->prepare('SELECT created_at, sharer_days FROM referral_claims WHERE code = ? AND rewarded = 1 ORDER BY created_at');
        $st->execute([$code]);
        $until = null;
        foreach ($st->fetchAll() as $r) {
            $t = strtotime($r['created_at'] . ' UTC');
            $start = ($until !== null && $until > $t) ? $until : $t;
            $until = $start + (int) $r['sharer_days'] * 86400;
        }
        return $until;
    }

    public static function rewardCount(PDO $db, string $code): int
    {
        $st = $db->prepare('SELECT COUNT(*) FROM referral_claims WHERE code = ? AND rewarded = 1');
        $st->execute([$code]);
        return (int) $st->fetchColumn();
    }
}
