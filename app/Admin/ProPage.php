<?php
/**
 * /admin-tech/pro — server-driven Pro: rules JSON, Pro grants, referral stats.
 * Rendered inside Panel (login, CSRF and layout come from there).
 */

declare(strict_types=1);

namespace App\Admin;

use App\Services\ProConfig;
use PDO;

class ProPage
{
    private PDO $db;
    /** @var callable(string):string */
    private $e;
    private string $csrf;

    public function __construct(PDO $db, callable $escape, string $csrfField)
    {
        $this->db = $db;
        $this->e = $escape;
        $this->csrf = $csrfField;
        ProConfig::ensureTables($db);
    }

    private function e(?string $s): string
    {
        return ($this->e)((string) $s);
    }

    /** Handles POST actions, returns the page HTML. */
    public function render(string $method): string
    {
        $msg = '';
        $draft = null;
        if ($method === 'POST') {
            [$msg, $draft] = $this->post();
        }
        return '<h1>Pro &amp; referrals</h1>' . $msg
            . '<p class="muted">Everything here reaches the app at its next launch (no update needed). The app keeps its built-in defaults when it is offline.</p>'
            . $this->grantsCard()
            . $this->rulesCard($draft)
            . $this->referralCard()
            . $this->lookupCard();
    }

    /** @return array{0:string,1:?string} [message html, textarea draft to keep after an error] */
    private function post(): array
    {
        $act = (string) ($_POST['act'] ?? '');
        if ($act === 'rules') {
            $raw = trim((string) ($_POST['json'] ?? ''));
            $doc = $raw === '' ? [] : json_decode($raw, true);
            if (!is_array($doc)) {
                return ['<div class="err">That is not valid JSON: ' . $this->e(json_last_error_msg()) . '. Nothing was saved.</div>', $raw];
            }
            $problems = ProConfig::validate($doc);
            if ($problems) {
                return ['<div class="err"><b>Not saved:</b><br>' . implode('<br>', array_map([$this, 'e'], $problems)) . '</div>', $raw];
            }
            ProConfig::save($this->db, $doc);
            return ['<div class="ok">Rules saved. Apps pick them up at their next launch.</div>', null];
        }
        if ($act === 'grant') {
            $kind = ($_POST['kind'] ?? '') === 'email' ? 'email' : 'code';
            $value = trim((string) ($_POST['value'] ?? ''));
            $value = $kind === 'email' ? strtolower($value) : strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $value));
            if ($value === '' || ($kind === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL))) {
                return ['<div class="err">Enter the user\'s code (Settings → Your code) or a valid email.</div>', null];
            }
            $days = (int) ($_POST['days'] ?? 0);
            $until = $days > 0 ? gmdate('Y-m-d H:i:s', time() + $days * 86400) : null;
            $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 190) ?: null;
            $this->db->prepare('INSERT INTO pro_grants (kind, value, until, note, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$kind, $value, $until, $note, now()]);
            return ['<div class="ok">Pro granted to ' . $this->e($value) . ($days > 0 ? " for $days days" : ' forever') . '. It shows on their phone at the next app launch.</div>', null];
        }
        if ($act === 'revoke') {
            $this->db->prepare('DELETE FROM pro_grants WHERE id = ?')->execute([(int) ($_POST['id'] ?? 0)]);
            return ['<div class="ok">Grant removed.</div>', null];
        }
        return ['', null];
    }

    private function grantsCard(): string
    {
        $rows = '';
        foreach ($this->db->query('SELECT * FROM pro_grants ORDER BY created_at DESC LIMIT 200')->fetchAll() as $g) {
            $active = $g['until'] === null || strtotime($g['until'] . ' UTC') > time();
            $rows .= '<tr><td>' . $this->e($g['kind']) . '</td><td class="mono">' . $this->e($g['value']) . '</td><td>'
                . ($g['until'] ? $this->e(substr($g['until'], 0, 10)) : 'forever') . ' ' . ($active ? '<span class="tag ok">active</span>' : '<span class="tag">ended</span>')
                . '</td><td>' . $this->e($g['note']) . '</td><td>' . $this->e(substr($g['created_at'], 0, 10)) . '</td><td><form method="post" class="inline">' . $this->csrf
                . '<input type="hidden" name="act" value="revoke"><input type="hidden" name="id" value="' . (int) $g['id'] . '"><button class="btn2">Remove</button></form></td></tr>';
        }
        return '<h2>Give Pro to someone</h2><div class="card"><form method="post" class="bar">' . $this->csrf . '<input type="hidden" name="act" value="grant">'
            . '<select name="kind"><option value="code">Code (Settings → Your code)</option><option value="email">Email (signed-in users)</option></select>'
            . '<input name="value" placeholder="e.g. AB12CD or name@example.com" required>'
            . '<select name="days"><option value="7">7 days</option><option value="30">30 days</option><option value="90">90 days</option><option value="365">1 year</option><option value="0">Forever</option></select>'
            . '<input name="note" placeholder="Note (tester, support, promo…)"><button>Give Pro</button></form>'
            . '<p class="muted small">Free gifts only (testers, support, promos). Apple doesn\'t allow selling Pro outside in-app purchase.</p>'
            . '<table><tr><th>Type</th><th>Who</th><th>Until</th><th>Note</th><th>Added</th><th></th></tr>'
            . ($rows ?: '<tr><td colspan="6" class="muted">No grants yet.</td></tr>') . '</table></div>';
    }

    private function rulesCard(?string $draft): string
    {
        $saved = ProConfig::saved($this->db);
        $text = $draft ?? ($saved ? json_encode($saved, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '');
        $defaults = json_encode(ProConfig::DEFAULTS, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $feat = '';
        foreach (ProConfig::FEATURES as $k => $label) {
            $feat .= '<tr><td class="mono">' . $k . '</td><td>' . $this->e($label) . '</td></tr>';
        }
        $example = <<<'JSON'
{
  "features": {
    "export": { "free_uses": 1 },
    "accounts": { "limit": 3 },
    "web_access": { "plans": ["yearly", "lifetime"] }
  },
  "paywall": {
    "default_plan": "yearly",
    "text": {
      "title": { "en": "Unlock Expense Tracker Pro", "ur": "ایکسپینس ٹریکر Pro حاصل کریں" },
      "subtitle": "Every feature, no ads, ever."
    }
  },
  "referral": { "enabled": true, "sharer_days": 7, "new_user_days": 0, "max_rewards": 5 },
  "countries": { "pk": { "features": { "export": { "free_uses": 2 } } } }
}
JSON;
        return '<h2>Rules</h2><div class="card"><p>Only write what you want to change. Anything left out uses the default on the right. '
            . 'Per feature: <span class="mono">free</span> (true = free for everyone), <span class="mono">limit</span> (how many a free user may create, -1 = unlimited), '
            . '<span class="mono">free_uses</span> (free tries before it locks), <span class="mono">plans</span> (which purchases unlock it). '
            . 'Paywall text: any key from the list below, as plain text or per language. Trial wording only ever appears when Apple actually offers a trial.</p>'
            . '<form method="post">' . $this->csrf . '<input type="hidden" name="act" value="rules">'
            . '<textarea name="json" rows="22" spellcheck="false" style="width:100%;font:12.5px ui-monospace,Menlo,monospace;padding:10px;border:1px solid var(--line);border-radius:10px">'
            . $this->e($text) . '</textarea><p><button>Save rules</button></p></form>'
            . '<div class="grid2"><div><h3>Example</h3><pre class="mono">' . $this->e($example) . '</pre>'
            . '<h3>Features</h3><table>' . $feat . '</table>'
            . '<h3>Paywall text keys</h3><p class="mono small">title, title_onboarding, subtitle, button, button_trial, yearly_note, yearly_note_trial, save_badge, best_value_badge, lifetime_note, legal_subscription, legal_trial, legal_lifetime, continue_free, item_&lt;id&gt;_title, item_&lt;id&gt;_subtitle</p>'
            . '<p class="mono small">items: auto_backup, export, web_access, budgets, limits, spaces, themes, receipt_scan, net_worth, multi_currency, no_ads</p>'
            . '<h3>Referral text keys</h3><p class="mono small">title, subtitle, share_message (use {link}), code_hint</p></div>'
            . '<div><h3>Defaults</h3><pre class="mono">' . $this->e($defaults) . '</pre></div></div></div>';
    }

    private function referralCard(): string
    {
        $c = function (string $sql, array $a = []): int {
            $st = $this->db->prepare($sql);
            $st->execute($a);
            return (int) $st->fetchColumn();
        };
        $d30 = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
        $top = '';
        $st = $this->db->prepare('SELECT code, COUNT(*) n, SUM(rewarded) r, MAX(created_at) last FROM referral_claims GROUP BY code ORDER BY n DESC LIMIT 20');
        $st->execute();
        foreach ($st->fetchAll() as $r) {
            $top .= '<tr><td class="mono">' . $this->e($r['code']) . '</td><td class="n">' . (int) $r['n'] . '</td><td class="n">' . (int) $r['r'] . '</td><td>' . $this->e(substr($r['last'], 0, 16)) . '</td></tr>';
        }
        return '<h2>Referrals</h2><div class="kpis">'
            . '<div class="kpi"><div class="kl">Installs registered</div><div class="kv">' . $c('SELECT COUNT(*) FROM pro_devices') . '</div></div>'
            . '<div class="kpi"><div class="kl">Invite installs (30 days)</div><div class="kv">' . $c('SELECT COUNT(*) FROM referral_claims WHERE created_at >= ?', [$d30]) . '</div></div>'
            . '<div class="kpi"><div class="kl">Rewards given (all time)</div><div class="kv">' . $c('SELECT COUNT(*) FROM referral_claims WHERE rewarded = 1') . '</div></div>'
            . '<div class="kpi"><div class="kl">Sharers</div><div class="kv">' . $c('SELECT COUNT(DISTINCT code) FROM referral_claims') . '</div></div>'
            . '</div><div class="card"><h3>Top sharers</h3><table><tr><th>Code</th><th>Invite installs</th><th>Rewarded</th><th>Last (UTC)</th></tr>'
            . ($top ?: '<tr><td colspan="4" class="muted">No invite installs yet.</td></tr>') . '</table></div>';
    }

    private function lookupCard(): string
    {
        $q = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($_GET['code'] ?? '')));
        $out = '';
        if ($q !== '') {
            $st = $this->db->prepare('SELECT d.*, u.email FROM pro_devices d LEFT JOIN users u ON u.id = d.user_id WHERE d.code = ?');
            $st->execute([$q]);
            $d = $st->fetch();
            if (!$d) {
                $out = '<p class="err">No install with code ' . $this->e($q) . '.</p>';
            } else {
                $until = ProConfig::referralUntil($this->db, $q);
                $out = '<table class="kv">'
                    . '<tr><th>Code</th><td class="mono">' . $this->e($d['code']) . '</td></tr>'
                    . '<tr><th>Platform / country</th><td>' . $this->e(($d['platform'] ?? '?') . ' · ' . ($d['country'] ?? '?')) . '</td></tr>'
                    . '<tr><th>Signed in as</th><td>' . $this->e($d['email'] ?? '—') . '</td></tr>'
                    . '<tr><th>First seen / last seen</th><td>' . $this->e($d['created_at'] . ' / ' . $d['last_seen']) . ' UTC</td></tr>'
                    . '<tr><th>Referral rewards</th><td>' . ProConfig::rewardCount($this->db, $q) . ($until && $until > time() ? ' · Pro until ' . gmdate('Y-m-d', $until) : '') . '</td></tr>'
                    . '</table>';
            }
        }
        return '<h2>Look up a user</h2><div class="card"><form method="get" class="bar"><input name="code" value="' . $this->e($q) . '" placeholder="Code from the user\'s Settings"><button>Look up</button></form>' . $out . '</div>';
    }
}
