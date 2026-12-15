<?php

// Post-unification account check (run AFTER `php artisan accounts:unify-desktop-names --apply`; see docs/operations/account-unification.md).
// The numbered scripts compare the per-city transfer and run BEFORE the unification: afterwards 60_kobo_staff reports merged accounts,
// moved credentials and grants in several cities by design. This script checks the unified state instead. Target only; counts and ids.
require __DIR__.'/lib.php';
$T = TGT;
$F = [];
function note($k, $id)
{
    global $F;
    $F[$k] ??= [0, []];
    $F[$k][0]++;
    if (count($F[$k][1]) < 8) {
        $F[$k][1][] = $id;
    }
}
$trim = fn ($s) => (string) preg_replace('/\A[\s\p{Z}\x{200B}-\x{200F}\x{FEFF}]+|[\s\p{Z}\x{200B}-\x{200F}\x{FEFF}]+\z/u', '', (string) $s);
$codes = [];
foreach (q("select id, code from $T.cities") as $r) {
    $codes[$r['id']] = $r['code'];
}
$accounts = [];
foreach (q("select id, username, email, password_hash is not null hashed, credential_legacy_user_id cred, disabled_at from $T.web_accounts") as $a) {
    $accounts[$a['id']] = $a;
}
$staff = [];
foreach (q("select id, city_id, legacy_user_id, username, disabled_at from $T.legacy_staff_users") as $u) {
    $staff[$u['id']] = $u;
}
$links = [];
$byStaff = [];
foreach (q("select account_id, city_id, legacy_staff_user_id s, revoked_at from $T.account_legacy_links") as $l) {
    $links[$l['account_id']][] = $l;
    $byStaff[$l['s']][] = $l;
}
$caps = [];
foreach (q("select account_id, city_id, count(*) c from $T.account_city_capabilities where revoked_at is null group by account_id, city_id") as $r) {
    $caps[$r['account_id']][$r['city_id']] = (int) $r['c'];
}

foreach ($staff as $id => $u) {
    if ((int) $u['legacy_user_id'] === 0) {
        continue;
    }
    $l = $byStaff[$id] ?? [];
    if (count($l) !== 1) {
        note('staff user without exactly one account link', $id);
    } elseif ($l[0]['revoked_at'] !== null) {
        note('info staff user link revoked', $id);
    } elseif ((int) $l[0]['city_id'] !== (int) $u['city_id']) {
        note('link city differs from staff user city', $id);
    }
}
$names = [];
foreach ($accounts as $id => $a) {
    $names[mb_strtolower($a['username'])][] = $id;
    $mine = $links[$id] ?? [];
    if (! $mine) {
        continue;
    } // seed/test or plain accounts
    $rows = array_map(fn ($l) => $staff[$l['s']], $mine);
    $real = array_filter($rows, fn ($u) => (int) $u['legacy_user_id'] !== 0);
    if (! in_array((int) $a['cred'], array_column($mine, 's'), false)) {
        note('credential is not one of the account\'s own staff users', $id);
    }
    $active = array_filter($real, fn ($u) => $u['disabled_at'] === null);
    if ($active && $staff[$a['cred']]['disabled_at'] !== null) {
        note('info credential out of service while another linked user is in service (owner marked the person out of service?)', $id);
    }
    if (! $active && $a['disabled_at'] === null && $real) {
        note('account ENABLED with no in-service desktop user', $id);
    }
    $keys = array_unique(array_map(fn ($u) => mb_strtolower($trim($u['username'])), $real));
    if (count($keys) > 1) {
        note('ONE account linked to DIFFERENT desktop names', $id);
    }
    if (count($real) > 1) {
        note('info account unified from several desktop users', $id);
    }
    if ($real) {
        $spellings = array_map(fn ($u) => $trim($u['username']), $real);
        $prefixed = array_map(fn ($u) => $codes[$u['city_id']].'.'.$trim($u['username']), $real);
        if (! in_array($a['username'], $spellings, true)) {
            note(in_array($a['username'], $prefixed, true) ? 'info login name kept a city prefix' : 'login name is not the desktop name', $id);
        }
    }
    if (count(array_filter($mine, fn ($l) => $l['revoked_at'] === null)) === 0) {
        note('account whose links are all revoked', $id);
    }
    foreach ($caps[$id] ?? [] as $city => $n) {
        $inCity = array_filter($real, fn ($u) => (int) $u['city_id'] === (int) $city);
        if ($inCity && ! array_filter($inCity, fn ($u) => $u['disabled_at'] === null)) {
            note('active capabilities in a city where every linked desktop user is out of service', $id);
        }
    }
    if ($a['disabled_at'] === null && ! isset($caps[$id]) && $active) {
        note('info enabled account with no active capability', $id);
    }
}
foreach ($names as $n => $ids) {
    if (count($ids) > 1) {
        note('login names equal when letter case is ignored', implode('/', $ids));
    }
}
$hashed = 0;
foreach ($accounts as $a) {
    $hashed += (int) $a['hashed'];
}
echo 'accounts ', count($accounts), ', with links ', count($links), ', with a web password hash ', $hashed, "\n";
echo 'unification audit events ', q("select count(*) c from $T.account_audit_events where decision_locator='owner/2026-12-03/one-account-per-person'")[0]['c'], "\n";
foreach ($F as $k => [$x, $ids]) {
    echo "$k: $x (".implode(',', $ids).")\n";
}
echo $F ? '' : "no findings\n";
