<?php
/**
 * Regeltests für Altersgrenze, Sichtbarkeit, Eltern-Zustimmung und Login-Sperre.
 *
 * Läuft gegen das lokale WordPress aus tools/lokal-test.sh (SQLite, Testdaten, keine echten Mails):
 *   tools/lokal-test.sh test
 * Jeder Lauf legt seine Konten selbst an und räumt sie wieder auf.
 */
namespace Eintrikot\Community;

$wp_root = getenv('WP_ROOT') ?: dirname(__DIR__) . '/.lokal/wordpress';
if (!is_file($wp_root . '/wp-load.php')) {
    fwrite(STDERR, "Kein lokales WordPress unter $wp_root. Zuerst: tools/lokal-test.sh setup\n");
    exit(2);
}
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
require $wp_root . '/wp-load.php';

$failed = 0;
$passed = 0;
function check($name, $condition) {
    global $failed, $passed;
    if ($condition) {
        $passed++;
        return;
    }
    $failed++;
    echo "FEHLER: $name\n";
}
function day($offset) {
    return (new \DateTimeImmutable('today', wp_timezone()))->modify($offset)->format('Y-m-d');
}
$created = [];
function make_user($role, $profile = [], $meta = []) {
    global $created;
    $login = 'test_' . wp_generate_password(8, false);
    $id = wp_insert_user([
        'user_login' => $login,
        'user_email' => $login . '@example.test',
        'user_pass' => wp_generate_password(24),
        'role' => $role
    ]);
    $created[] = $id;
    update_user_meta($id, 'eintrikot_profile', $profile);
    foreach ($meta as $k => $v) {
        update_user_meta($id, $k, $v);
    }
    return $id;
}

/* ---------- Altersgrenze ---------- */

// Genau am 18. Geburtstag gilt Erwachsenenrecht, einen Tag davor noch Jugendrecht.
check('18 heute = erwachsen', !is_minor_data(['birthday' => day('-18 years')]));
check('18 morgen = minderjährig', is_minor_data(['birthday' => day('-18 years +1 day')]));
check('ohne Geburtsdatum = erwachsen', !is_minor_data([]));
check('Geburtsdatum in der Zukunft = erwachsen', !is_minor_data(['birthday' => day('+1 year')]));
check('ungültiges Datum = erwachsen', !is_minor_data(['birthday' => '2020-02-31']));
check('Alter wird richtig berechnet', member_years(['birthday' => day('-40 years -3 days')]) === 40);

/* ---------- Sichtbarkeit ---------- */

$shared = [
    'city' => 'Köln',
    'team' => 'Damen',
    'region' => 'NRW',
    'age_class' => 'U16',
    'visibility' => [
        'city' => 'members',
        'team' => 'members',
        'region' => 'members',
        'age_class' => 'members'
    ]
];
$adult = $shared + ['birthday' => day('-30 years')];
$kid = $shared + ['birthday' => day('-15 years')];
check('Erwachsener: freigegebener Wohnort sichtbar', visible_value($adult, 'city') === 'Köln');
check('Erwachsener: nicht freigegeben = leer', visible_value(['city' => 'Köln'], 'city') === '');
check('Standard ist privat', visible_value(['city' => 'Köln', 'visibility' => []], 'city') === '');
check('Minderjährig: Wohnort trotz Freigabe verborgen', visible_value($kid, 'city') === '');
check('Minderjährig: Team sichtbar', visible_value($kid, 'team') === 'Damen');
check('Minderjährig: Altersklasse sichtbar', visible_value($kid, 'age_class') === 'U16');
check('Minderjährig: Region sichtbar', visible_value($kid, 'region') === 'NRW');
check('Minderjährig: Vita verborgen', minor_hides($kid, 'stations'));

$with_age = $adult + ['show_age' => true];
check('Alter nur auf Wunsch', member_age($adult) === null);
check('Alter bei Freigabe', member_age($with_age) === 30);
check('Minderjährig: nie ein Alter', member_age($kid + ['show_age' => true]) === null);

/* ---------- Geburtstag: nur, was das Mitglied freigibt ---------- */

$birth_adult = ['birthday' => '1990-05-17'];
check(
    'Geburtstag: ohne Wahl privat',
    birthday_mode($birth_adult) === '' && birthday_text($birth_adult) === ''
);
check(
    'Geburtstag: Tag und Monat ohne Jahr',
    preg_match('/^17\. \p{L}+$/u', birthday_text($birth_adult + ['birthday_visibility' => 'day'])) === 1
);
check(
    'Geburtstag: mit Jahr',
    preg_match('/^17\. \p{L}+ 1990$/u', birthday_text($birth_adult + ['birthday_visibility' => 'full'])) === 1
);
check(
    'Geburtstag: ungültige Wahl = privat',
    birthday_mode($birth_adult + ['birthday_visibility' => 'alle']) === ''
);
check(
    'Geburtstag: altes Häkchen gilt als Tag und Monat',
    birthday_mode($birth_adult + ['birthday_notice' => true]) === 'day'
);
check(
    'Geburtstag: neue Wahl schlägt das alte Häkchen',
    birthday_mode($birth_adult + ['birthday_notice' => true, 'birthday_visibility' => '']) === ''
);
$kid_birth = ['birthday' => day('-15 years'), 'birthday_visibility' => 'full'];
check(
    'Geburtstag: Minderjährige zeigen nie einen Geburtstag',
    birthday_mode($kid_birth) === '' && birthday_text($kid_birth) === ''
);
check('Geburtstag: ohne gültiges Datum nichts', birthday_mode(['birthday_visibility' => 'full']) === '');

$bday_day = make_user(
    'eintrikot_member',
    ['birthday' => day('+10 days -30 years'), 'birthday_visibility' => 'day'],
    ['eintrikot_activated_at' => time()]
);
$bday_full = make_user(
    'eintrikot_member',
    ['birthday' => day('+12 days -40 years'), 'birthday_visibility' => 'full'],
    ['eintrikot_activated_at' => time()]
);
$bday_private = make_user(
    'eintrikot_member',
    ['birthday' => day('+11 days -35 years')],
    ['eintrikot_activated_at' => time()]
);
$bday_hidden = make_user(
    'eintrikot_member',
    ['birthday' => day('+13 days -33 years'), 'birthday_visibility' => 'full', 'directory_listing' => 'hide'],
    ['eintrikot_activated_at' => time()]
);
$bday_kid = make_user(
    'eintrikot_member',
    ['birthday' => day('+14 days -15 years'), 'birthday_visibility' => 'full'],
    [
        'eintrikot_activated_at' => time(),
        'eintrikot_consent' => 'given',
        'eintrikot_consent_record' => ['method' => 'manual']
    ]
);
$titles = array_column(birthday_items(60), 'title');
$name = fn($id) => get_user_by('id', $id)->display_name;
check('Termine: Tag und Monat ohne Alter', in_array('Geburtstag: ' . $name($bday_day), $titles, true));
check(
    'Termine: mit Jahr zeigt das neue Alter',
    in_array('Geburtstag: ' . $name($bday_full) . ' (wird 40)', $titles, true)
);
check(
    'Termine: privat erscheint nicht',
    !array_filter($titles, fn($t) => str_contains($t, $name($bday_private)))
);
check(
    'Termine: im Verzeichnis ausgeblendete Konten erscheinen nicht',
    !array_filter($titles, fn($t) => str_contains($t, $name($bday_hidden)))
);
check(
    'Termine: Minderjährige erscheinen nicht',
    !array_filter($titles, fn($t) => str_contains($t, $name($bday_kid)))
);

/* ---------- Eltern-Zustimmung ---------- */

$kid_id = make_user('eintrikot_member', ['birthday' => day('-15 years')]);
$adult_id = make_user('eintrikot_member', ['birthday' => day('-30 years')]);
check('Kind ohne Zustimmung: Zustand kid', consent_state($kid_id) === 'kid');
check('Kind ohne Zustimmung: wartet', consent_pending($kid_id));
check('Erwachsener: keine Zustimmung nötig', consent_state($adult_id) === '' && !consent_pending($adult_id));
check('Kind ohne Zustimmung: nicht im Verzeichnis', !minor_listed($kid_id));

$token = consent_token($kid_id, 'kid');
check('Token gültig', consent_token_valid($kid_id, 'kid', $token));
check('Falscher Token abgelehnt', !consent_token_valid($kid_id, 'kid', $token . 'x'));
check('Leerer Token abgelehnt', !consent_token_valid($kid_id, 'kid', ''));
check('Token gilt nicht für anderen Schritt', !consent_token_valid($kid_id, 'parent', $token));
check('Token gilt nicht für anderes Konto', !consent_token_valid($adult_id, 'kid', $token));
update_user_meta($kid_id, 'eintrikot_consent_kid_at', time() - (CONSENT_VALID_DAYS + 1) * DAY_IN_SECONDS);
check('Abgelaufener Token abgelehnt', !consent_token_valid($kid_id, 'kid', $token));

update_user_meta($kid_id, 'eintrikot_activated_at', time());
update_user_meta($kid_id, 'eintrikot_consent', 'given');
update_user_meta($kid_id, 'eintrikot_consent_record', ['method' => 'online', 'directory' => false]);
check('Zustimmung erteilt: nicht mehr wartend', !consent_pending($kid_id));
check('Eltern erlauben Verzeichnis nicht: nicht gelistet', !minor_listed($kid_id));
update_user_meta($kid_id, 'eintrikot_consent_record', ['method' => 'online', 'directory' => true]);
check('Eltern erlauben Verzeichnis: gelistet', minor_listed($kid_id));
update_user_meta($kid_id, 'eintrikot_consent_record', ['method' => 'manual']);
check('Manuell erfasste Zustimmung: gelistet', minor_listed($kid_id));

/* ---------- Eltern-Seite: Meldungen nur aus fester Liste ---------- */

$page_user = make_user('eintrikot_member', ['birthday' => day('-15 years')]);
$page_token = consent_token($page_user, 'kid');
$render = function ($error) use ($page_user, $page_token) {
    $_GET = ['step' => 'kid', 'u' => (string) $page_user, 'k' => $page_token];
    if ($error !== null) {
        $_GET['fehler'] = $error;
    }
    return render_consent();
};
check('Seite mit gültigem Schlüssel zeigt das Formular', str_contains($render(null), 'parent_email'));
check('Bekannte Meldung wird angezeigt', str_contains($render('email_own'), 'eigene Adresse'));
check(
    'Frei erfundener Text wird nicht angezeigt',
    !str_contains($render('Ihr Konto ist gesperrt, rufen Sie an'), 'gesperrt')
);
check(
    'HTML in der Meldung wird nicht ausgegeben',
    !str_contains($render('<script>alert(1)</script>'), '<script>alert')
);
check('Alle Meldungen vorhanden', count(consent_errors()) === 6);
$_GET = [];

/* ---------- Verzeichnis ---------- */

check('Mitglied ist gelistet', directory_listed(get_user_by('id', $adult_id)));
update_user_meta($adult_id, 'eintrikot_profile', [
    'birthday' => day('-30 years'),
    'directory_listing' => 'hide'
]);
check('Verwaltung kann ausblenden', !directory_listed(get_user_by('id', $adult_id)));
$other = make_user('subscriber');
check('Technisches Konto nicht gelistet', !directory_listed(get_user_by('id', $other)));

/* ---------- Kennzahlen: Privates bleibt privat ---------- */

flush_caps_stats();
$base = caps_stats();
$member_stations = [
    [
        'role' => 'Spieler/in',
        'organisation' => 'Damen',
        'age_class' => 'U16',
        'from' => '1901',
        'to' => '1902'
    ]
];
make_user('eintrikot_member', [
    'birthday' => day('-60 years'),
    'caps' => '11',
    'stations' => $member_stations,
    'visibility' => ['stations' => 'private', 'caps' => 'private']
]);
flush_caps_stats();
$private = caps_stats();
check('Privates Jahr zählt nicht', $private['first_year'] === $base['first_year']);
check('Private Länderspiele zählen nicht', $private['sum'] === $base['sum']);
check('Konto zählt als Mitglied', $private['total'] === $base['total'] + 1);

make_user(
    'eintrikot_member',
    [
        'birthday' => day('-14 years'),
        'caps' => '5',
        'stations' => $member_stations,
        'visibility' => ['stations' => 'members', 'caps' => 'members']
    ],
    [
        'eintrikot_activated_at' => time(),
        'eintrikot_consent' => 'given',
        'eintrikot_consent_record' => ['method' => 'manual']
    ]
);
flush_caps_stats();
$kids = caps_stats();
check('Jugendliche: freigegebene Station zählt nicht', $kids['first_year'] === $base['first_year']);
check('Jugendliche: Länderspiele zählen nicht', $kids['sum'] === $base['sum']);

make_user('eintrikot_member', [
    'birthday' => day('-60 years'),
    'caps' => '11',
    'stations' => $member_stations,
    'visibility' => ['stations' => 'members', 'caps' => 'members']
]);
flush_caps_stats();
$open = caps_stats();
check('Freigegebenes Jahr zählt', $open['first_year'] === 1901);
check('Freigegebene Länderspiele zählen', $open['sum'] === $base['sum'] + 11);

/* ---------- Zwischenspeicher der Kennzahlen wird bei Profiländerungen geleert ---------- */

$cache_user = make_user('eintrikot_member', ['birthday' => day('-30 years')]);
caps_stats();
check('Kennzahlen sind zwischengespeichert', get_transient('eintrikot_caps_stats') !== false);
update_user_meta($cache_user, 'eintrikot_profile', ['birthday' => day('-30 years'), 'caps' => '3']);
check('Profiländerung leert den Zwischenspeicher', get_transient('eintrikot_caps_stats') === false);

/* ---------- Import: Spaltennamen der MeinVerein-Datei ---------- */

$import_rows = [
    ['Mitgliedsnr.', 'Vorname', 'Nachname', 'E-Mail', 'Geburtstag', 'Mitglied seit', 'Zusatzbetrag NDAlumni'],
    [
        '4711',
        'Test',
        'Import',
        'import.' . wp_generate_password(6, false) . '@example.test',
        '35000',
        '45923',
        '60.0'
    ]
];
$import_map = import_extract($import_rows, [])['map'];
check('Import: Mitgliedsnummer erkannt', $import_map['number'] === 0);
check('Import: Geburtstag erkannt', $import_map['birthday'] === 4);
check('Import: Mitglied seit erkannt', $import_map['joined'] === 5);
check('Import: Zusatzbetrag NDAlumni wird zur Jahresspende', $import_map['donation'] === 6);
$import_checked = import_check(import_extract($import_rows, [])['rows']);
check(
    'Import: Excel-Datum und Spende gelesen',
    $import_checked[0]['birthday'] === '1995-10-28' && $import_checked[0]['donation'] === '6000'
);
check('Import: Eintritt am Gründungstag ist gültig', $import_checked[0]['status'] === 'new');
$before = import_check([
    [
        'first_name' => 'A',
        'last_name' => 'B',
        'email' => 'vorher@example.test',
        'number' => '1',
        'joined' => '2020-12-15',
        'birthday' => '',
        'donation' => ''
    ]
]);
check('Import: Eintritt vor der Gründung wird abgelehnt', $before[0]['status'] === 'invalid');

/* ---------- Aktuelles: Termine und Anmeldung ---------- */

$event_posts = [];
function make_event($title, $meta) {
    global $event_posts;
    $id = wp_insert_post([
        'post_type' => 'et_calendar',
        'post_status' => 'publish',
        'post_title' => $title,
        'post_content' => 'Beschreibung ' . $title
    ]);
    foreach ($meta as $k => $v) {
        update_post_meta($id, $k, $v);
    }
    $event_posts[] = $id;
    return $id;
}
$ev_open = make_event('Test Treffen Köln', [
    'et_date' => day('+20 days'),
    'et_time' => '18:30',
    'et_end_time' => '21:00',
    'et_place' => 'Test-Ort',
    'et_meetpoint' => 'Eingang',
    'et_contact' => 'Anna',
    'et_format' => 'treffen',
    'et_signup' => '1'
]);
$ev_multi = make_event('Test Turnier', [
    'et_date' => day('+30 days'),
    'et_end_date' => day('+31 days'),
    'et_format' => 'unterwegs',
    'et_signup' => '1'
]);
$ev_cancel = make_event('Test Abgesagt', [
    'et_date' => day('+25 days'),
    'et_signup' => '1',
    'et_cancelled' => '1'
]);
$ev_past = make_event('Test Vergangen', ['et_date' => day('-5 days'), 'et_signup' => '1']);
$ev_running = make_event('Test Läuft gerade', [
    'et_date' => day('-1 day'),
    'et_end_date' => day('+1 day'),
    'et_signup' => '1'
]);
$ev_deadline = make_event('Test Schluss', [
    'et_date' => day('+40 days'),
    'et_signup' => '1',
    'et_deadline' => day('-1 day')
]);
$ev_annual = make_event('Test Jahrestag', [
    'et_date' => day('+10 days -3 years'),
    'et_annual' => '1',
    'et_signup' => '1'
]);
$ev_free = make_event('Test Ohne Anmeldung', ['et_date' => day('+50 days')]);
$ev_draft = wp_insert_post([
    'post_type' => 'et_calendar',
    'post_status' => 'draft',
    'post_title' => 'Test Entwurf'
]);
update_post_meta($ev_draft, 'et_date', day('+5 days'));
$event_posts[] = $ev_draft;
$items = event_items();
$by = array_column($items, null, 'id');
check('Termine: Entwurf erscheint nicht', !isset($by[$ev_draft]));
check('Termine: Vergangenes erscheint nicht', !isset($by[$ev_past]));
check('Termine: laufender mehrtägiger Termin erscheint', isset($by[$ev_running]));
check(
    'Termine: Felder gelesen',
    ($by[$ev_open]['place'] ?? '') === 'Test-Ort' &&
        ($by[$ev_open]['meetpoint'] ?? '') === 'Eingang' &&
        ($by[$ev_open]['format'] ?? '') === 'treffen'
);
check('Termine: Uhrzeit-Text', event_time_text($by[$ev_open]) === '18:30–21:00 Uhr');
check('Termine: mehrtägig hat Ende', ($by[$ev_multi]['end'] ?? '') === day('+31 days'));
check(
    'Termine: Jahrestag hat keine Anmeldung',
    ($by[$ev_annual]['signup'] ?? true) === false &&
        str_contains($by[$ev_annual]['title'] ?? '', '3. Jahrestag')
);
check(
    'Termine: Jahrestag zeigt immer das Format Jahrestag, auch wenn Sonstiges gewählt war',
    ($by[$ev_annual]['format'] ?? '') === 'jahrestag' && event_formats()['jahrestag'] === 'Jahrestag'
);
check(
    'Termine: unbekanntes Format wird Sonstiges',
    (event_from_post(
        get_post(make_event('Test Format', ['et_date' => day('+9 days'), 'et_format' => 'quatsch']))
    )['format'] ??
        '') ===
        'sonstiges'
);
$sorted = array_column($items, 'date');
$copy = $sorted;
sort($copy);
check('Termine: nach Datum sortiert', $sorted === $copy);
check(
    'Termine: Geburtstage stehen nicht in der Terminliste',
    !array_filter($items, fn($i) => str_starts_with($i['title'], 'Geburtstag'))
);

$m1 = make_user('eintrikot_member', ['birthday' => day('-35 years')], ['eintrikot_activated_at' => time()]);
$m2 = make_user('eintrikot_member', ['birthday' => day('-28 years')], ['eintrikot_activated_at' => time()]);
$m_kid = make_user(
    'eintrikot_member',
    ['birthday' => day('-14 years')],
    [
        'eintrikot_activated_at' => time(),
        'eintrikot_consent' => 'given',
        'eintrikot_consent_record' => ['method' => 'manual']
    ]
);
$m_hidden = make_user(
    'eintrikot_member',
    ['birthday' => day('-40 years'), 'directory_listing' => 'hide'],
    ['eintrikot_activated_at' => time()]
);
$outsider = make_user('subscriber');
check(
    'Anmeldung: Mitglied kann sich anmelden',
    event_signup($ev_open, $m1) === '' && event_is_signed($ev_open, $m1)
);
check(
    'Anmeldung: doppelt zählt einmal',
    event_signup($ev_open, $m1) === '' && count(event_attendee_ids($ev_open)) === 1
);
event_signup($ev_open, $m2);
event_signup($ev_open, $m_kid);
event_signup($ev_open, $m_hidden);
check('Anmeldung: Teilnehmerzahl stimmt', count(event_attendee_ids($ev_open)) === 4);
$who = event_visible_attendees($ev_open);
check('Liste: Erwachsene mit Namen', isset($who['names'][$m1], $who['names'][$m2]));
check('Liste: Minderjährige nie mit Namen', !isset($who['names'][$m_kid]));
check('Liste: ausgeblendete Konten nie mit Namen', !isset($who['names'][$m_hidden]));
check('Liste: Verborgene zählen mit', $who['hidden'] === 2);
event_unsign($ev_open, $m2);
check('Abmelden entfernt die Anmeldung', !event_is_signed($ev_open, $m2));
check(
    'Anmeldung: Abgesagtes nicht möglich',
    event_signup($ev_cancel, $m1) !== '' && !event_is_signed($ev_cancel, $m1)
);
check('Anmeldung: Vergangenes nicht möglich', event_signup($ev_past, $m1) !== '');
check('Anmeldung: nach Anmeldeschluss nicht möglich', event_signup($ev_deadline, $m1) !== '');
check('Anmeldung: Jahrestag nicht möglich', event_signup($ev_annual, $m1) !== '');
check('Anmeldung: Termin ohne Anmeldung nicht möglich', event_signup($ev_free, $m1) !== '');
check('Anmeldung: Entwurf nicht möglich', event_signup($ev_draft, $m1) !== '');
check('Anmeldung: Technisches Konto nicht möglich', event_signup($ev_open, $outsider) !== '');
check(
    'Anmeldung: mehrtägig und laufend möglich',
    event_signup($ev_multi, $m1) === '' && event_signup($ev_running, $m1) === ''
);
wp_set_current_user($m1);
$_GET = ['view' => 'aktuelles', 'tab' => 'termine'];
ob_start();
render_news();
$page = ob_get_clean();
check(
    'Seite Aktuelles: Titel und Reiter',
    str_contains($page, 'Aktuelles') && str_contains($page, 'news-tabs')
);
check(
    'Seite: Termin mit Ort und Format',
    str_contains($page, 'Test Treffen Köln') &&
        str_contains($page, 'Test-Ort') &&
        str_contains($page, 'Treffen')
);
check(
    'Seite: Abmelden für Angemeldeten',
    str_contains($page, 'Du bist angemeldet') && str_contains($page, 'value="leave"')
);
wp_set_current_user($m2);
ob_start();
render_news();
$page2 = ob_get_clean();
check(
    'Seite: Anmelden für Offenen',
    str_contains($page2, 'Für Veranstaltung anmelden') && str_contains($page2, 'value="join"')
);
check(
    'Seite: Teilnehmerliste mit Namen und Zahl',
    str_contains($page2, 'Wer ist dabei?') && str_contains($page2, get_user_by('id', $m1)->display_name)
);
check('Seite: Namen von Kindern fehlen', !str_contains($page, get_user_by('id', $m_kid)->display_name));
check(
    'Seite: Entwurf und Vergangenes fehlen',
    !str_contains($page, 'Test Entwurf') && !str_contains($page, 'Test Vergangen')
);
wp_set_current_user(0);
$_GET = [];
check(
    'Navigation: Aktuelles statt Vereinsinfos und Termine',
    isset(portal_nav_items()['aktuelles']) &&
        !isset(portal_nav_items()['infos']) &&
        !isset(portal_nav_items()['events'])
);
check('Navigation: mobil vier Punkte', count(portal_mobile_items()) === 4);
global $wpdb;
$wpdb->insert(signup_table(), [
    'event_id' => $ev_open,
    'user_id' => $outsider,
    'event_date' => day('-400 days'),
    'created_at' => current_time('mysql', true)
]);
$retention = run_retention();
check(
    'Aufbewahrung: alte Anmeldungen werden gelöscht',
    $retention['signups'] >= 1 && !event_is_signed($ev_open, $outsider)
);
check('Aufbewahrung: aktuelle bleiben', event_is_signed($ev_open, $m1));
$wpdb->query(
    "DELETE FROM {$wpdb->prefix}eintrikot_event_signups WHERE event_id IN (" .
        implode(',', array_map('intval', $event_posts)) .
        ')'
);
foreach ($event_posts as $pid) {
    wp_delete_post($pid, true);
}

/* ---------- Import: Zahlen aus Excel, Tore, weitere Ausbildung, Ausschluss ---------- */

check(
    'Excel-Zahl 3.0 wird 3',
    import_whole_number('3.0') === '3' && import_whole_number('1270.0') === '1270'
);
check(
    'Text und Kommazahlen bleiben',
    import_whole_number('185 (A-Kader)') === '185 (A-Kader)' && import_whole_number('12.5') === '12.5'
);
$num_row = import_check([
    [
        'first_name' => 'A',
        'last_name' => 'B',
        'email' => 'zahl@example.test',
        'number' => '127.0',
        'joined' => '2026-01-26',
        'birthday' => '',
        'donation' => ''
    ]
]);
check('Import: Mitgliedsnummer 127.0 bleibt 127 (nicht 1270)', $num_row[0]['number'] === '127');
$notes = [];
$profile = nda_profile(
    [
        'anzahlvonnationalspielen' => '185.0',
        'anzahlvontoren' => '12.0',
        'interessen' => '',
        'akademischedaten2abschluss' => 'Master',
        'akademischedaten2programm' => 'BWL',
        'akademischedaten2schuleuniversitatinstitut' => 'Uni Test',
        'akademischedaten2von' => '2008',
        'akademischedaten2bis' => '2011',
        'akademischedaten3programm' => 'Jura'
    ],
    $notes
);
check('Import: Länderspiele ohne .0', ($profile['caps'] ?? '') === '185');
check('Import: Tore ohne .0', ($profile['goals'] ?? '') === '12');
check(
    'Import: weitere Ausbildung als Text',
    str_contains($profile['support'] ?? '', 'Weitere Ausbildung: Master, BWL, Uni Test (2008–2011); Jura')
);
check(
    'Jahr 2003.0 bleibt 2003 (nicht 1905)',
    nda_year('2003.0') === '2003' && nda_year('1989.0') === '1989' && nda_year('2003') === '2003'
);
check('Excel-Datumswert wird zum Jahr', nda_year('46003.0') === '2025');
$notes_y = [];
$station_profile = nda_profile(
    [
        'hockeylebenslauf1mannschaft' => 'A-Kader',
        'hockeylebenslauf1position' => 'Sturm',
        'hockeylebenslauf1von' => '2003.0',
        'hockeylebenslauf1bis' => '2010.0',
        'anrede' => 'Herr',
        'akademischedaten1abschluss' => 'Master',
        'akademischedaten1von' => '2004.0',
        'akademischedaten1bis' => '2009.0'
    ],
    $notes_y
);
check(
    'Import: Station mit Jahren 2003 bis 2010',
    ($station_profile['stations'][0]['from'] ?? '') === '2003' &&
        ($station_profile['stations'][0]['to'] ?? '') === '2010'
);
check('Import: Ausbildungszeitraum 2004–2009', ($station_profile['education_period'] ?? '') === '2004–2009');
$n_fix = [];
$fixed = nda_profile(
    [
        'anrede' => 'Herr',
        'mannschaft' => '',
        'teamkorrektur' => 'Damen',
        'altersklassekorrektur' => 'A-Nationalteam'
    ],
    $n_fix
);
check('Korrektur: Team aus der Tabelle statt Anrede', ($fixed['team'] ?? '') === 'Damen');
check(
    'Kein Team ohne Angabe: die Anrede wird nicht als Team geraten',
    !isset(nda_profile(['anrede' => 'Frau', 'mannschaft' => ''], $n_fix)['team']) &&
        !isset(nda_profile(['anrede' => 'Herr', 'mannschaft' => 'Staff'], $n_fix)['team'])
);
check(
    'Team aus "Mannschaft" bleibt',
    (nda_profile(['anrede' => 'Herr', 'mannschaft' => 'A-Kader Damen'], $n_fix)['team'] ?? '') === 'Damen'
);
check('Korrektur: Altersklasse aus der Tabelle', ($fixed['age_class'] ?? '') === 'A-Nationalteam');
$both = nda_profile(['anrede' => 'Herr', 'teamkorrektur' => 'beides'], $n_fix);
check('Korrektur: "beides" lässt das Team leer', !isset($both['team']));
$stat = nda_profile(
    [
        'anrede' => 'Herr',
        'hockeylebenslauf1mannschaft' => 'Staff',
        'hockeylebenslauf1position' => 'Trainer',
        'hockeylebenslauf1von' => '2010.0',
        'hockeylebenslauf1bis' => '2012.0',
        'hockeylebenslauf1rollekorrektur' => 'Athletiktrainer/in',
        'hockeylebenslauf1teamkorrektur' => 'Damen',
        'hockeylebenslauf1altersklassekorrektur' => 'U21',
        'hockeylebenslauf6mannschaft' => 'Staff',
        'hockeylebenslauf6position' => 'Trainer',
        'hockeylebenslauf6von' => '2013.0',
        'hockeylebenslauf6bis' => '2015.0',
        'hockeylebenslauf6teamkorrektur' => 'Herren',
        'hockeylebenslauf6altersklassekorrektur' => 'A-Nationalteam'
    ],
    $n_fix
);
$st = $stat['stations'] ?? [];
check(
    'Korrektur: Station mit Rolle, Team und Altersklasse',
    ($st[0]['role'] ?? '') === 'Athletiktrainer/in' &&
        ($st[0]['organisation'] ?? '') === 'Damen' &&
        ($st[0]['age_class'] ?? '') === 'U21'
);
check(
    'Korrektur: sechste Station (für Herren) wird gelesen',
    count($st) === 2 && ($st[1]['organisation'] ?? '') === 'Herren' && ($st[1]['from'] ?? '') === '2013'
);
check(
    'Korrektur: ungültige Rolle wird ignoriert',
    (nda_profile(
        [
            'hockeylebenslauf1mannschaft' => 'U16',
            'hockeylebenslauf1position' => 'Sturm',
            'hockeylebenslauf1rollekorrektur' => 'Zauberer',
            'anrede' => 'Frau'
        ],
        $n_fix
    )['stations'][0]['role'] ??
        '') ===
        'Spieler/in'
);
check('Profil kennt das Feld Tore', isset(profile_fields()['goals']));
$map = nda_map([
    ['Bevorzugte E-Mail-Adresse', 'Vorname', 'Nachname', 'Gestorben am', 'Gekündigt am'],
    ['aktiv@example.test', 'Aaa', 'Bbb', '', ''],
    ['tot@example.test', 'Ccc', 'Ddd', '2024-01-01', ''],
    ['weg@example.test', 'Eee', 'Fff', '', '2025-12-31']
]);
check(
    'Import: Verstorbene und Gekündigte werden ausgeschlossen',
    count($map['people']) === 1 && ($map['notes']['Gekündigt oder verstorben: nicht übernommen'] ?? 0) === 2
);

/* ---------- Geburtsdatum nachfragen ---------- */

$bd_none = make_user('eintrikot_member', ['city' => 'Test'], ['eintrikot_member_number' => '9101']);
$bd_has = make_user(
    'eintrikot_member',
    ['birthday' => day('-40 years')],
    ['eintrikot_member_number' => '9102']
);
$bd_tech = make_user('administrator');
check('Geburtsdatum fehlt: Seite nötig', birthday_needed($bd_none));
check('Geburtsdatum da: Seite nicht nötig', !birthday_needed($bd_has));
check('Technisches Konto ohne Mitgliedsnummer: nicht nötig', !birthday_needed($bd_tech));
check('Nicht angemeldet: nicht nötig', !birthday_needed(0));
foreach (['', 'abc', '2020-02-31', day('+1 day'), '1899-12-31', '17.05.1990'] as $bad_date) {
    check(
        'Ungültiges Datum abgelehnt: "' . $bad_date . '"',
        save_member_birthday($bd_none, $bad_date) === 'invalid'
    );
}
check(
    'Unter 18 wird abgelehnt und nicht gespeichert',
    save_member_birthday($bd_none, day('-15 years')) === 'minor' && birthday_needed($bd_none)
);
check(
    'Genau 18 ist erlaubt',
    save_member_birthday($bd_none, day('-18 years')) === '' && !birthday_needed($bd_none)
);
update_user_meta($bd_none, 'eintrikot_profile', ['city' => 'Test']);
$before_page = save_member_birthday($bd_none, '1990-05-17');
check(
    'Gültiges Datum wird gespeichert',
    $before_page === '' && (profile_data($bd_none)['birthday'] ?? '') === '1990-05-17'
);
check('Andere Profilangaben bleiben', (profile_data($bd_none)['city'] ?? '') === 'Test');
check(
    'Ein vorhandenes Geburtsdatum wird nicht überschrieben',
    save_member_birthday($bd_none, '1985-01-01') === '' &&
        (profile_data($bd_none)['birthday'] ?? '') === '1990-05-17'
);
global $wpdb;
check(
    'Eintrag im Änderungsprotokoll',
    (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}eintrikot_audit WHERE target = %d AND field = 'birthday'",
            $bd_none
        )
    ) >= 1
);
$bd_page = (function () {
    ob_start();
    render_birthday_page();
    return ob_get_clean();
})();
check(
    'Seite: Frage, Begründung mit Beitrag und Knopf',
    str_contains($bd_page, 'name="birthday[day]"') &&
        str_contains($bd_page, 'name="birthday[month]"') &&
        str_contains($bd_page, 'name="birthday[year]"') &&
        !str_contains($bd_page, 'type="date"') &&
        str_contains($bd_page, 'ab 32 Jahren') &&
        str_contains($bd_page, 'Speichern und weiter')
);
/* Tag, Monat, Jahr */
$p = fn($d, $m, $y) => ['day' => $d, 'month' => $m, 'year' => $y];
check('Datum: 14. März 1985', birthday_from_parts($p('14', '3', '1985')) === ['1985-03-14', '']);
check('Datum: führende Null beim Tag', birthday_from_parts($p('04', '11', '1970')) === ['1970-11-04', '']);
check('Datum: leer ist Pflicht auf der Seite', birthday_from_parts($p('', '', ''))[1] === 'empty');
check('Datum: leer ist im Profil erlaubt', birthday_from_parts($p('', '', ''), false) === ['', '']);
check('Datum: Tag fehlt', birthday_from_parts($p('', '3', '1985'))[1] === 'day');
check('Datum: Tag 32', birthday_from_parts($p('32', '3', '1985'))[1] === 'day');
check('Datum: Monat fehlt', birthday_from_parts($p('14', '', '1985'))[1] === 'month');
check('Datum: Jahr zweistellig', birthday_from_parts($p('14', '3', '85'))[1] === 'year');
check('Datum: 31. April', birthday_from_parts($p('31', '4', '1985'))[1] === 'nodate');
check('Datum: 29. Februar im Schaltjahr', birthday_from_parts($p('29', '2', '1988'))[0] === '1988-02-29');
check('Datum: 29. Februar ohne Schaltjahr', birthday_from_parts($p('29', '2', '1987'))[1] === 'nodate');
check('Datum: vor 1900', birthday_from_parts($p('1', '1', '1899'))[1] === 'old');
check('Datum: Zukunft', birthday_from_parts($p('1', '1', (string) ((int) wp_date('Y') + 1)))[1] === 'future');
check('Datum: Meldung nennt Tag und Monat', str_contains(birthday_error_text('nodate', $p('31', '4', '1985')), '31. April'));
check('Datum: gespeichertes Datum wird in Felder zerlegt', birthday_parts('1985-03-14') === $p('14', '3', '1985'));
$_POST = ['birthday' => ['day' => ' 7 ', 'month' => '12', 'year' => '1990']];
check('Datum: Formular wird gelesen', birthday_parts_from_post('birthday') === $p('7', '12', '1990'));
$_POST = ['birthday' => '1990-12-07'];
check('Datum: altes Einzelfeld wird noch gelesen', birthday_parts_from_post('birthday') === $p('7', '12', '1990'));
$_POST = ['birthday' => ['day' => ['x'], 'month' => '12', 'year' => '1990']];
check('Datum: Unsinn im Formular wird leer', birthday_parts_from_post('birthday')['day'] === '');
$_POST = [];
$bd_fields = birthday_date_fields('birthday', '1985-03-14', ['error' => 'Fehler', 'bad' => 'year']);
check(
    'Datum: Felder vorbelegt, nur das Jahr als fehlerhaft markiert',
    str_contains($bd_fields, 'value="14"') &&
        str_contains($bd_fields, '<option value="3" selected') &&
        substr_count($bd_fields, 'aria-invalid="true"') === 1 &&
        str_contains($bd_fields, 'autocomplete="bday-year" placeholder="JJJJ" value="1985" aria-invalid="true"')
);
wp_set_current_user($bd_none);
set_transient(birthday_draft_key($bd_none), $p('31', '4', '1985'), 60);
$_GET = ['fehler' => 'nodate'];
$bd_draft = (function () {
    ob_start();
    render_birthday_page();
    return ob_get_clean();
})();
check(
    'Seite: nach einem Fehler bleibt das Eingetragene stehen',
    str_contains($bd_draft, 'Den 31. April gibt es nicht') && str_contains($bd_draft, 'value="1985"')
);
delete_transient(birthday_draft_key($bd_none));
wp_set_current_user(0);

/* Import: bestehendes Konto ohne Geburtsdatum bekommt es aus MeinVerein */
$fill_mail = 'fill.' . wp_generate_password(6, false) . '@example.test';
$fill_user = make_user('eintrikot_member', ['city' => 'Test'], ['eintrikot_member_number' => '9301']);
wp_update_user(['ID' => $fill_user, 'user_email' => $fill_mail]);
$fill_row = ['email' => $fill_mail, 'birthday' => '1975-06-01'];
check('Import: bestehendes Konto ohne Geburtsdatum erkannt', import_birthday_target($fill_row) === $fill_user);
check(
    'Import: Geburtsdatum ergänzt, andere Angaben bleiben',
    import_fill_birthday($fill_row) &&
        (profile_data($fill_user)['birthday'] ?? '') === '1975-06-01' &&
        (profile_data($fill_user)['city'] ?? '') === 'Test'
);
check(
    'Import: vorhandenes Geburtsdatum wird nicht überschrieben',
    !import_fill_birthday(['email' => $fill_mail, 'birthday' => '1980-01-01']) &&
        (profile_data($fill_user)['birthday'] ?? '') === '1975-06-01'
);

$_GET = ['fehler' => 'minor'];
$bd_err = (function () {
    ob_start();
    render_birthday_page();
    return ob_get_clean();
})();
check('Seite: Hinweis bei unter 18', str_contains($bd_err, 'Zustimmung deiner Eltern'));
$_GET = ['fehler' => '<script>alert(1)</script>'];
$bd_xss = (function () {
    ob_start();
    render_birthday_page();
    return ob_get_clean();
})();
check('Seite: erfundene Meldung wird nicht angezeigt', !str_contains($bd_xss, '<script>alert'));
$gate_user = make_user(
    'eintrikot_member',
    ['city' => 'Test'],
    ['eintrikot_member_number' => '9103', 'eintrikot_activated_at' => time()]
);
wp_set_current_user($gate_user);
$_GET = ['view' => 'members'];
$gated = do_shortcode('[eintrikot_portal]');
check(
    'Portal: ohne Geburtsdatum nur die Abfrage, auch bei anderer Ansicht',
    str_contains($gated, 'Noch eine Angabe') && !str_contains($gated, 'class="member-search')
);
save_member_birthday($gate_user, '1980-03-04');
$_GET = ['view' => 'profile'];
$free = do_shortcode('[eintrikot_portal]');
check(
    'Portal: mit Geburtsdatum normale Ansicht',
    !str_contains($free, 'Noch eine Angabe') && str_contains($free, 'Profil bearbeiten')
);
wp_set_current_user(0);
$_GET = [];

/* ---------- WordPress löscht ?error aus der Adresse: Meldungen laufen über ?fehler ---------- */

$_SERVER['QUERY_STRING'] = 'error=1';
check(
    'Der Parameter heißt nicht "error" (reserviert in WordPress)',
    !str_contains(
        file_get_contents(dirname(__DIR__) . '/wp-content/plugins/eintrikot-community-core/consent.php') .
            file_get_contents(dirname(__DIR__) . '/wp-content/plugins/eintrikot-community-core/birthday.php'),
        "directory_param('error')"
    )
);

/* ---------- Rollenwechsel im Änderungsprotokoll ---------- */

$role_admin = make_user('administrator');
$role_user = make_user(
    'eintrikot_member',
    ['city' => 'Test'],
    ['eintrikot_member_number' => '9301', 'eintrikot_activated_at' => time()]
);
$role_count = fn($target) => (int) $wpdb->get_var(
    $wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}eintrikot_audit WHERE target = %d AND field = 'role'",
        $target
    )
);
check('Neues Konto: keine Rolle im Protokoll', $role_count($role_user) === 0);
wp_set_current_user($role_admin);
(new \WP_User($role_user))->set_role('eintrikot_board');
check('Rollenwechsel steht im Protokoll', $role_count($role_user) === 1);
$role_row = $wpdb->get_row(
    $wpdb->prepare(
        "SELECT actor, before_value, after_value FROM {$wpdb->prefix}eintrikot_audit WHERE target = %d AND field = 'role' ORDER BY id DESC LIMIT 1",
        $role_user
    )
);
check(
    'Protokoll: wer, vorher, nachher',
    (int) $role_row->actor === $role_admin &&
        str_contains($role_row->before_value, 'EINTRIKOT Mitglied') &&
        str_contains($role_row->after_value, 'EINTRIKOT Vorstand')
);
(new \WP_User($role_user))->set_role('eintrikot_board');
check('Gleiche Rolle noch einmal: kein neuer Eintrag', $role_count($role_user) === 1);
check('Rolle als Text', user_role_text($role_user) === 'EINTRIKOT Vorstand');
$role_view = function ($id) {
    ob_start();
    render_member($id);
    return ob_get_clean();
};
check(
    'Verwaltung sieht die Rolle im Profil',
    str_contains($role_view($role_user), 'Rolle: EINTRIKOT Vorstand')
);
wp_set_current_user($m1);
check('Mitglieder sehen die Rolle nicht', !str_contains($role_view($role_user), 'Rolle:'));

/* ---------- Profile außerhalb des Verzeichnisses ---------- */

$pv_hidden = make_user(
    'eintrikot_member',
    ['birthday' => day('-41 years'), 'directory_listing' => 'hide'],
    ['eintrikot_activated_at' => time()]
);
$pv_kid = make_user('eintrikot_member', ['birthday' => day('-13 years')]);
$pv_name = fn($id) => get_userdata($id)->display_name;
check(
    'Profil: sichtbares Mitglied für Mitglieder abrufbar',
    str_contains($role_view($role_user), esc_html($pv_name($role_user)))
);
check(
    'Profil: ausgeblendetes Konto per Adresse nicht abrufbar',
    str_contains($role_view($pv_hidden), 'Profil nicht verfügbar') &&
        !str_contains($role_view($pv_hidden), esc_html($pv_name($pv_hidden)))
);
check(
    'Profil: Kind ohne Zustimmung per Adresse nicht abrufbar',
    str_contains($role_view($pv_kid), 'Profil nicht verfügbar')
);
check(
    'Profil: Admin-Konto per Adresse nicht abrufbar',
    str_contains($role_view($role_admin), 'Profil nicht verfügbar')
);
wp_set_current_user($pv_hidden);
check(
    'Profil: das eigene ausgeblendete Profil bleibt sichtbar',
    !str_contains($role_view($pv_hidden), 'Profil nicht verfügbar')
);
wp_set_current_user($role_admin);
check(
    'Profil: Verwaltung sieht ausgeblendete Konten',
    !str_contains($role_view($pv_hidden), 'Profil nicht verfügbar') &&
        !str_contains($role_view($pv_kid), 'Profil nicht verfügbar')
);
wp_set_current_user(0);

/* ---------- Konto löschen: Anmeldungen verschwinden sofort ---------- */

require_once ABSPATH . 'wp-admin/includes/user.php';
$del_event = make_event('Test Löschung', ['et_date' => day('+20 days'), 'et_signup' => '1']);
$del_user = make_user(
    'eintrikot_member',
    ['birthday' => day('-33 years')],
    ['eintrikot_activated_at' => time()]
);
$stay_user = make_user(
    'eintrikot_member',
    ['birthday' => day('-34 years')],
    ['eintrikot_activated_at' => time()]
);
event_signup($del_event, $del_user);
event_signup($del_event, $stay_user);
check('Vor dem Löschen: zwei Anmeldungen', count(event_attendee_ids($del_event)) === 2);
log_change($del_user, 'city', 'Köln', 'Berlin', 'Umzug gemeldet');
wp_delete_user($del_user);
check(
    'Nach dem Löschen: Anmeldung des Kontos ist weg',
    !in_array($del_user, event_attendee_ids($del_event), true)
);
$del_rows = $wpdb->get_results(
    $wpdb->prepare(
        "SELECT field, before_value, after_value, reason FROM {$wpdb->prefix}eintrikot_audit WHERE target = %d",
        $del_user
    )
);
check(
    'Protokoll: Werte und Gründe der gelöschten Person sind ersetzt',
    $del_rows &&
        !array_filter(
            $del_rows,
            fn($r) => $r->field !== 'account' &&
                ($r->before_value !== '"[gelöscht]"' ||
                    $r->after_value !== '"[gelöscht]"' ||
                    $r->reason !== '[gelöscht]')
        )
);
check(
    'Protokoll: die Löschung selbst steht drin',
    (bool) array_filter($del_rows, fn($r) => $r->field === 'account' && $r->reason === 'Konto gelöscht')
);
check('Anmeldung anderer bleibt', event_is_signed($del_event, $stay_user));
wp_delete_post($del_event, true);
$wpdb->delete(signup_table(), ['event_id' => $del_event], ['%d']);

/* ---------- Login-Sperre ---------- */

$locked_id = make_user('eintrikot_member');
wp_set_password('Richtig-Test-Pw-9x!', $locked_id);
$locked_login = get_user_by('id', $locked_id)->user_email;
$ok = wp_authenticate($locked_login, 'Richtig-Test-Pw-9x!');
check('Richtiges Passwort funktioniert', $ok instanceof \WP_User);
for ($i = 0; $i < LOGIN_MAX_FAILS; $i++) {
    wp_authenticate($locked_login, 'falsch-' . $i);
}
$result = wp_authenticate($locked_login, 'Richtig-Test-Pw-9x!');
check(
    'Nach 5 Fehlversuchen gesperrt, auch mit richtigem Passwort',
    is_wp_error($result) && $result->get_error_code() === 'et_locked'
);
$unknown = wp_authenticate('niemand_' . wp_generate_password(6, false) . '@example.test', 'egal');
check(
    'Unbekannte Adresse: gleiche Meldung wie falsches Passwort',
    is_wp_error($unknown) && $unknown->get_error_code() === 'et_failed'
);
delete_transient(login_throttle_key($locked_login));
delete_transient(login_ip_key());
for ($i = 0; $i < LOGIN_IP_MAX_FAILS; $i++) {
    wp_authenticate('raten_' . $i . '@example.test', 'falsch');
}
$ip_result = wp_authenticate($locked_login, 'Richtig-Test-Pw-9x!');
check(
    'Viele Namen von einer Adresse: gesperrt, auch für ein anderes Konto',
    is_wp_error($ip_result) && $ip_result->get_error_code() === 'et_locked'
);
delete_transient(login_ip_key());
check(
    'Nach Ablauf der Adress-Sperre funktioniert die Anmeldung wieder',
    wp_authenticate($locked_login, 'Richtig-Test-Pw-9x!') instanceof \WP_User
);

/* ---------- Zweite Anmeldestufe ---------- */

// RFC 6238, Anhang B: Schlüssel "12345678901234567890", Zeit 59 s ergibt 94287082 (hier die letzten 6 Stellen).
$tf_secret = base32_encode('12345678901234567890');
check(
    '2FA: Base32 wie in RFC 4648',
    $tf_secret === 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ' && base32_decode($tf_secret) === '12345678901234567890'
);
check('2FA: TOTP-Testvektor aus RFC 6238', totp_code($tf_secret, 1) === '287082');
check(
    '2FA: Code gilt mit einem Schritt Abweichung',
    totp_verify($tf_secret, '287082', 59 + 30) === 1 && totp_verify($tf_secret, '287082', 59 + 90) === false
);
check(
    '2FA: falsche oder kurze Codes zählen nicht',
    totp_verify($tf_secret, '000000', 59) === false && totp_verify($tf_secret, '28708', 59) === false
);
$tf_admin = make_user('administrator');
$tf_member = make_user('eintrikot_member');
check(
    '2FA: Pflicht für Admins, nicht für Mitglieder',
    twofa_required($tf_admin) && !twofa_required($tf_member)
);
$tf_codes = twofa_new_recovery_codes($tf_admin);
check('2FA: zehn Wiederherstellungscodes', count($tf_codes) === TWOFA_RECOVERY_CODES);
check(
    '2FA: Wiederherstellungscode gilt genau einmal',
    twofa_use_recovery_code($tf_admin, $tf_codes[0]) &&
        !twofa_use_recovery_code($tf_admin, $tf_codes[0]) &&
        !twofa_use_recovery_code($tf_admin, 'falsch-code')
);
check(
    '2FA: wp_authenticate außerhalb der Anmeldeseite unverändert',
    wp_authenticate(get_user_by('id', $tf_admin)->user_login, 'falsch') instanceof \WP_Error
);
delete_transient(login_ip_key());

/* ---------- Ansicht wechseln (Vorschau für Administratoren) ---------- */

$pv_admin = make_user('administrator');
$pv_member = make_user('eintrikot_member');
wp_set_current_user($pv_admin);
check(
    'Vorschau: ohne Auswahl die eigene Ansicht',
    preview_role() === '' && view_admin() && view_manager() && view_can_edit_infos()
);
$expect = [
    'member' => [false, false, false],
    'editor' => [true, false, false],
    'board' => [true, true, false]
];
foreach ($expect as $role => $want) {
    update_user_meta($pv_admin, PREVIEW_META, $role);
    check(
        "Vorschau $role: Redaktion, Verwaltung, Administrator",
        [view_can_edit_infos(), view_manager(), view_admin()] === $want
    );
    check("Vorschau $role: echte Rechte bleiben", manager_access() && current_user_can('manage_options'));
    check("Vorschau $role: Leiste sichtbar", str_contains(preview_bar(), 'Zurück zu Administrator'));
    check(
        "Vorschau $role: Verwaltung nicht im Menü",
        $role === 'board' ? isset(portal_nav_items()['admin']) : !isset(portal_nav_items()['admin'])
    );
}
update_user_meta($pv_admin, PREVIEW_META, 'unsinn');
check('Vorschau: unbekannter Wert = eigene Ansicht', preview_role() === '' && preview_bar() === '');
delete_user_meta($pv_admin, PREVIEW_META);
wp_set_current_user($pv_member);
update_user_meta($pv_member, PREVIEW_META, 'board');
check(
    'Vorschau: Mitglied kann sich keine Rechte geben',
    preview_role() === '' && !view_manager() && !view_can_edit_infos() && preview_bar() === ''
);
ob_start();
render_preview_page();
check('Vorschau: Auswahlseite für Mitglied gesperrt', str_contains(ob_get_clean(), 'Kein Zugriff'));
wp_set_current_user($pv_admin);
update_user_meta($pv_admin, PREVIEW_META, 'member');
do_action('wp_logout', $pv_admin);
check('Vorschau: endet beim Abmelden', preview_role() === '');
wp_set_current_user(0);

/* ---------- Testphase: Mails aus, Testdaten anlegen und restlos entfernen ---------- */

$tp_mail = [
    'to' => 'a@example.test',
    'subject' => 's',
    'message' => 'm',
    'headers' => [],
    'attachments' => []
];
check('Testphase: lokal nicht aktiv', !testphase_active() && testphase_bar() === '');
add_filter('eintrikot_testphase', '__return_true');
check(
    'Testphase: aktiv per Filter, Banner da',
    testphase_active() && str_contains(testphase_bar(), 'Rückmeldung geben')
);
check('Testphase: keine E-Mail wird verschickt', apply_filters('pre_wp_mail', null, $tp_mail) === false);
$tp_robots = function () {
    ob_start();
    wp_robots();
    return (string) ob_get_clean();
};
$tp_public = get_option('blog_public');
update_option('blog_public', '1');
check(
    'Testphase: Suchmaschinen ausgesperrt, auch wenn die Einstellung sie erlaubt',
    get_option('blog_public') === '0' && str_contains($tp_robots(), 'noindex')
);
remove_filter('eintrikot_testphase', '__return_true');
check(
    'Testphase: außerhalb der Phase gilt die Einstellung',
    (string) get_option('blog_public') === '1' && !str_contains($tp_robots(), 'noindex')
);
update_option('blog_public', $tp_public);
check('Testphase: Mailsperre nur während der Phase', apply_filters('pre_wp_mail', null, $tp_mail) !== false);

$tp_users_before = count(get_users(['fields' => 'ID']));
check(
    'Testphase: Demo-Daten',
    testphase_create_demo() === 18 && count(testphase_user_ids()) === 18 && count(testphase_post_ids()) === 5
);
check(
    'Testphase: Demo-Daten nicht doppelt',
    testphase_create_demo() === 0 && count(testphase_user_ids()) === 18
);
$demo_user = get_user_by('login', 'testmitglied1');
check(
    'Testphase: Demo-Mitglied im Verzeichnis, mit Geburtstag, kein Gate',
    $demo_user &&
        directory_listed($demo_user) &&
        !birthday_needed($demo_user->ID) &&
        str_ends_with($demo_user->user_email, '@example.test')
);
$tp_rows = testphase_create_testers([
    ['name' => 'Erika Teststein', 'email' => 'erika.teststein@example.test'],
    ['name' => '', 'email' => 'x@example.test'],
    ['name' => 'Ohne Mail', 'email' => 'keine-mail']
]);
check(
    'Testphase: nur gültige Zeilen werden Konten',
    count($tp_rows) === 1 && $tp_rows[0][1] === 'erika.teststein' && strlen($tp_rows[0][2]) === 14
);
$tp_tester = get_user_by('login', 'erika.teststein');
check(
    'Testphase: Beiratskonto ist Mitglied und hat die Geburtstagsseite vor sich',
    $tp_tester && in_array('eintrikot_member', $tp_tester->roles, true) && birthday_needed($tp_tester->ID)
);
$tp_event = array_values(
    array_filter(testphase_post_ids(), fn($id) => get_post_type($id) === 'et_calendar')
)[0];
event_signup($tp_event, $tp_tester->ID);
$tp_request = wp_insert_post([
    'post_type' => 'et_request',
    'post_status' => 'publish',
    'post_title' => 'Testanfrage',
    'post_author' => $tp_tester->ID
]);
$tp_feedback = wp_insert_post([
    'post_type' => 'et_feedback',
    'post_status' => 'publish',
    'post_author' => 0,
    'post_title' => 'Beispiel',
    'post_content' => 'Das war unklar.'
]);
update_post_meta($tp_feedback, 'et_fb_status', 'new');
check('Testphase: Rückmeldung als Text', str_contains(feedback_as_text(), 'Das war unklar.'));
$left = testphase_end();
check(
    'Testphase beenden: nichts bleibt übrig',
    $left['users'] === 0 && $left['posts'] === 0 && count(get_users(['fields' => 'ID'])) === $tp_users_before
);
check('Testphase beenden: Anfrage des Testkontos ist weg', get_post($tp_request) === null);
check(
    'Testphase beenden: Anmeldungen sind weg',
    !in_array($tp_tester->ID, event_attendee_ids($tp_event), true)
);
check('Testphase beenden: Rückmeldungen bleiben', get_post($tp_feedback) !== null);
wp_delete_post($tp_feedback, true);

/* ---------- News wird Stories ---------- */

$st_page = wp_insert_post([
    'post_type' => 'page',
    'post_status' => 'draft',
    'post_title' => 'News',
    'post_content' =>
        '<h1>News.</h1><a href="/community-news/">Alle News →</a> Newsletter und "label": "News"'
]);
$st_nav = wp_insert_post([
    'post_type' => 'wp_navigation',
    'post_status' => 'publish',
    'post_title' => 'Test',
    'post_content' => '<!-- wp:navigation-link {"label": "News", "url": "/community-news/"} /-->'
]);
$st_msg = update_news_to_stories();
$st_after = get_post($st_page);
check(
    'Stories: Titel, Überschrift, Link, Menüpunkt ersetzt',
    $st_after->post_title === 'Stories' &&
        str_contains($st_after->post_content, '<h1>Stories.</h1>') &&
        str_contains($st_after->post_content, 'Alle Stories') &&
        str_contains(get_post($st_nav)->post_content, 'Stories') &&
        !str_contains(get_post($st_nav)->post_content, '"News"')
);
check(
    'Stories: Newsletter und Adresse bleiben',
    str_contains($st_after->post_content, 'Newsletter') &&
        str_contains($st_after->post_content, '/community-news/')
);
check('Stories: zweiter Lauf ändert nichts', str_contains(update_news_to_stories(), 'Nichts zu ändern'));
wp_delete_post($st_page, true);
wp_delete_post($st_nav, true);

/* ---------- Menschen-Seite prüfen ---------- */

$pp_page = wp_insert_post([
    'post_type' => 'page',
    'post_status' => 'publish',
    'post_title' => 'Menschen Test',
    'post_name' => PEOPLE_PAGE,
    'post_content' =>
        '<h3>Pia Prüfstein</h3><h3>Doppel Name</h3><h3>Nora Ohnebild</h3><h3>Unbekannt Niemand</h3>'
]);
delete_transient('eintrikot_people_names');
$pp_img = 'data:image/jpeg;base64,/9j/4AAQ';
$pp_ok = wp_insert_user([
    'user_login' => 'zz_pia',
    'user_pass' => wp_generate_password(),
    'user_email' => 'zz_pia@example.test',
    'role' => 'eintrikot_member',
    'display_name' => 'Pia Prüfstein'
]);
update_user_meta($pp_ok, 'eintrikot_avatar', $pp_img);
update_user_meta($pp_ok, 'eintrikot_profile', ['public_photo' => '1']);
$pp_d1 = wp_insert_user([
    'user_login' => 'zz_dop1',
    'user_pass' => wp_generate_password(),
    'user_email' => 'zz_d1@example.test',
    'role' => 'eintrikot_member',
    'display_name' => 'Doppel Name'
]);
$pp_d2 = wp_insert_user([
    'user_login' => 'zz_dop2',
    'user_pass' => wp_generate_password(),
    'user_email' => 'zz_d2@example.test',
    'role' => 'administrator',
    'display_name' => 'Doppel Name'
]);
$pp_no = wp_insert_user([
    'user_login' => 'zz_nora',
    'user_pass' => wp_generate_password(),
    'user_email' => 'zz_nora@example.test',
    'role' => 'eintrikot_member',
    'display_name' => 'Nora Ohnebild'
]);
update_user_meta($pp_no, 'eintrikot_profile', ['public_photo' => '1']);
$pp = array_column(people_diagnosis(), null, 'name');
check('Menschen prüfen: alles in Ordnung', str_contains($pp['Pia Prüfstein']['reason'], 'Alles in Ordnung'));
check(
    'Menschen prüfen: doppelter Name erkannt',
    count($pp['Doppel Name']['accounts']) === 2 &&
        str_contains($pp['Doppel Name']['reason'], 'Mehrere Konten')
);
// Fest eingestelltes Konto: trotz doppeltem Namen gilt genau dieses.
update_user_meta($pp_d2, 'eintrikot_avatar', $pp_img);
update_user_meta($pp_d2, 'eintrikot_profile', ['public_photo' => '1']);
$pp_pin = fn() => ['Doppel Name' => 'zz_d2@example.test'];
add_filter('eintrikot_people_pinned', $pp_pin);
$pp_pinned = array_column(people_diagnosis(), null, 'name');
$pp_html = do_blocks(
    '<!-- wp:group {"className":"board-person"} --><div class="wp-block-group board-person"><!-- wp:html --><div class="wp-block-cover "><div class="wp-block-cover__inner-container">x</div></div><h3>Doppel Name</h3><!-- /wp:html --></div><!-- /wp:group -->'
);
check(
    'Menschen: fest eingestelltes Konto trotz Doppelname',
    (int) person_account('Doppel Name')->ID === $pp_d2 &&
        count($pp_pinned['Doppel Name']['accounts']) === 1 &&
        str_contains($pp_pinned['Doppel Name']['reason'], 'Alles in Ordnung') &&
        str_contains($pp_html, 'et-person-photo')
);
remove_filter('eintrikot_people_pinned', $pp_pin);
check('Menschen: ohne Festlegung bleibt Doppelname leer', person_account('Doppel Name') === null);
check('Menschen: andere Namen wie gehabt', (int) person_account('Pia Prüfstein')->ID === $pp_ok);
check('Menschen prüfen: Bild fehlt', str_contains($pp['Nora Ohnebild']['reason'], 'kein Profilbild'));
check('Menschen prüfen: kein Konto', str_contains($pp['Unbekannt Niemand']['reason'], 'Kein Konto'));
wp_delete_post($pp_page, true);
delete_transient('eintrikot_people_names');
foreach ([$pp_ok, $pp_d1, $pp_d2, $pp_no] as $uid) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user($uid);
}

/* ---------- Mitglieder: Sortierung und Buchstaben ---------- */

$ab_a = wp_insert_user([
    'user_login' => 'zz_ab1',
    'user_pass' => wp_generate_password(),
    'user_email' => 'zz_ab1@example.test',
    'role' => 'eintrikot_member',
    'display_name' => 'Zora Älbrecht',
    'first_name' => 'Zora',
    'last_name' => 'Älbrecht'
]);
$ab_b = wp_insert_user([
    'user_login' => 'zz_ab2',
    'user_pass' => wp_generate_password(),
    'user_email' => 'zz_ab2@example.test',
    'role' => 'eintrikot_member',
    'display_name' => 'Anton van der Berg'
]);
$ab_c = wp_insert_user([
    'user_login' => 'zz_ab3',
    'user_pass' => wp_generate_password(),
    'user_email' => 'zz_ab3@example.test',
    'role' => 'eintrikot_member',
    'display_name' => 'Cher'
]);
[$f1, $l1] = directory_name_parts(get_user_by('id', $ab_a));
[$f2, $l2] = directory_name_parts(get_user_by('id', $ab_b));
[$f3, $l3] = directory_name_parts(get_user_by('id', $ab_c));
check('Namen: gespeicherter Nachname', $f1 === 'Zora' && $l1 === 'Älbrecht');
check('Namen: ohne Nachname zählt das letzte Wort', $f2 === 'Anton van der' && $l2 === 'Berg');
check('Namen: ein Wort ist der Vorname', $f3 === 'Cher' && $l3 === '');
check(
    'Buchstabe: Umlaut zählt zu A',
    directory_letter('Älbrecht') === 'A' &&
        directory_letter('Östlund') === 'O' &&
        directory_letter('éric') === 'E'
);
check(
    'Buchstabe: Zahl und Sonderzeichen unter #',
    directory_letter('1. FC') === '#' && directory_letter('"x') === '#' && directory_letter('') === '#'
);
foreach ([$ab_a, $ab_b, $ab_c] as $uid) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user($uid);
}

/* ---------- Stories: Kopfbereich wird Cover-Block ---------- */

ob_start();
include WP_PLUGIN_DIR . '/../themes/eintrikot-community/patterns/mvp-news.php';
$st_pattern = ob_get_clean();
$st_group =
    '<!-- wp:group {"tagName":"section","className":"section page-intro","layout":{"type":"default"}} --><section class="wp-block-group section page-intro"><!-- wp:paragraph --><p>Aus dem Netzwerk</p><!-- /wp:paragraph --><!-- wp:heading {"level":1} --><h1 class="wp-block-heading">Stories.</h1><!-- /wp:heading --></section><!-- /wp:group --><!-- wp:group {"className":"rest"} --><div class="wp-block-group rest"><p>Rest</p></div><!-- /wp:group -->';
check(
    'Stories: Muster nutzt einen Cover-Block',
    str_contains($st_pattern, 'wp:cover') &&
        str_contains($st_pattern, 'et-mvp-page-hero') &&
        !str_contains($st_pattern, 'wp:group {"tagName":"section","className":"section page-intro"')
);
$st_existing = get_page_by_path('community-news');
$st_new = !$st_existing
    ? wp_insert_post([
        'post_type' => 'page',
        'post_status' => 'draft',
        'post_title' => 'Stories',
        'post_name' => 'community-news',
        'post_content' => $st_group
    ])
    : 0;
if ($st_new) {
    check(
        'Stories-Kopf: wird Cover, Inhalt und Rest bleiben',
        str_contains(update_stories_hero(), 'Cover-Block') &&
            str_contains(get_post($st_new)->post_content, 'wp:cover') &&
            str_contains(get_post($st_new)->post_content, '<h1 class="wp-block-heading">Stories.</h1>') &&
            str_contains(get_post($st_new)->post_content, '<p>Rest</p>') &&
            !str_contains(get_post($st_new)->post_content, 'wp:group {"tagName":"section"')
    );
    check(
        'Stories-Kopf: zweiter Lauf ändert nichts',
        str_contains(update_stories_hero(), 'Nichts zu ändern')
    );
    wp_delete_post($st_new, true);
}

/* ---------- Startseite: im Hero nur „Mitglied werden“ ---------- */

$hh_pattern = pattern_markup('mvp-startseite');
check(
    'Startseiten-Muster: Hero ohne „Anmelden“, „Mitglied werden“ schwarz',
    !is_wp_error($hh_pattern) &&
        !str_contains(explode('<!-- /wp:cover -->', $hh_pattern)[0], '/community-portal/') &&
        str_contains(
            $hh_pattern,
            '"backgroundColor":"black","textColor":"white"} --><div class="wp-block-button button solid"><a class="wp-block-button__link has-white-color has-black-background-color'
        )
);
$hh_old = '<!-- wp:cover {"overlayColor":"blue","dimRatio":100,"isUserOverlayColor":true,"className":"hero et-mvp-hero"} --><div class="wp-block-cover hero et-mvp-hero"><div class="wp-block-cover__inner-container"><!-- wp:heading {"level":1} --><h1 class="wp-block-heading">Das Netzwerk<br>der Nationalteams.</h1><!-- /wp:heading -->
<!-- wp:group {"className":"actions","tagName":"div","layout":{"type":"default"}} --><div class="wp-block-group actions"><!-- wp:button {"className":"button white","backgroundColor":"white","textColor":"black"} --><div class="wp-block-button button white"><a class="wp-block-button__link has-black-color has-white-background-color has-text-color has-background wp-element-button" href="/mitglied-werden/">Mitglied werden</a></div><!-- /wp:button -->
<!-- wp:button {"className":"button ","backgroundColor":"white","textColor":"black"} --><div class="wp-block-button button "><a class="wp-block-button__link has-black-color has-white-background-color has-text-color has-background wp-element-button" href="/community-portal/">Anmelden</a></div><!-- /wp:button -->
</div><!-- /wp:group -->
</div></div><!-- /wp:cover -->
<!-- wp:paragraph --><p><a href="/community-portal/">Anmelden</a></p><!-- /wp:paragraph -->';
$hh_front_before = get_option('page_on_front');
$hh_page = wp_insert_post([
    'post_type' => 'page',
    'post_status' => 'draft',
    'post_title' => 'Start-Test',
    'post_content' => $hh_old
]);
update_option('page_on_front', $hh_page);
$hh_msg = update_home_hero_button();
$hh_new = get_post($hh_page)->post_content;
check(
    'Hero-Button: „Anmelden“ im Hero entfernt, „Mitglied werden“ schwarz',
    is_string($hh_msg) &&
        str_contains($hh_msg, 'entfernt') &&
        !str_contains(explode('<!-- /wp:cover -->', $hh_new)[0], '/community-portal/') &&
        str_contains($hh_new, 'has-white-color has-black-background-color') &&
        str_contains($hh_new, '"backgroundColor":"black","textColor":"white"')
);
check(
    'Hero-Button: Inhalt außerhalb des Hero bleibt',
    str_contains($hh_new, '<p><a href="/community-portal/">Anmelden</a></p>') &&
        str_contains($hh_new, 'Das Netzwerk<br>der Nationalteams.')
);
check('Hero-Button: zweiter Lauf ändert nichts', str_contains(update_home_hero_button(), 'Nichts zu ändern'));
update_option('page_on_front', $hh_front_before);
wp_delete_post($hh_page, true);

/* ---------- Stories: Hinweis unten ---------- */

ob_start();
include WP_PLUGIN_DIR . '/../themes/eintrikot-community/patterns/mvp-news.php';
$ht_pattern = ob_get_clean();
check(
    'Stories-Hinweis: Muster endet mit dem Hinweis',
    str_contains($ht_pattern, 'story-tip') && str_contains($ht_pattern, 'mailto:info@eintrikot.de')
);
$ht_page = get_page_by_path('community-news')
    ? 0
    : wp_insert_post([
        'post_type' => 'page',
        'post_status' => 'draft',
        'post_title' => 'Stories',
        'post_name' => 'community-news',
        'post_content' => '<!-- wp:paragraph --><p>Liste</p><!-- /wp:paragraph -->'
    ]);
if ($ht_page) {
    check(
        'Stories-Hinweis: wird unten angehängt',
        str_contains(update_stories_hint(), 'eingefügt') &&
            str_ends_with(trim(get_post($ht_page)->post_content), '<!-- /wp:group -->') &&
            str_contains(get_post($ht_page)->post_content, 'berichte uns doch davon')
    );
    check(
        'Stories-Hinweis: zweiter Lauf ändert nichts',
        str_contains(update_stories_hint(), 'Nichts zu ändern') &&
            substr_count(get_post($ht_page)->post_content, 'story-tip') === 2
    );
    wp_delete_post($ht_page, true);
}

/* ---------- Stories: Rubriken, Filter, Platzhalter, Layout-Umbau ---------- */

check(
    'Stories: fünf Rubriken in fester Reihenfolge',
    array_keys(story_categories()) === ['menschen', 'teams', 'treffen', 'verein', 'hockeywelt']
);
$sc_term = wp_insert_term('Treffen', 'category', ['slug' => 'treffen']);
$sc_term_id = is_wp_error($sc_term)
    ? (int) get_term_by('slug', 'treffen', 'category')->term_id
    : (int) $sc_term['term_id'];
$sc_post = wp_insert_post([
    'post_type' => 'post',
    'post_status' => 'publish',
    'post_title' => 'Rubrik-Test',
    'post_content' => 'Text',
    'post_category' => [$sc_term_id]
]);
$_GET['rubrik'] = 'treffen';
$sc_html = do_shortcode('[eintrikot_stories_filter]');
check(
    'Stories-Filter: Rubrik mit Beitrag erscheint, aktive ist markiert',
    (bool) preg_match(
        '/class="chip on" href="[^"]*rubrik=treffen"[^>]*aria-current="true">Treffen</',
        $sc_html
    )
);
$_GET['rubrik'] = 'treffen';
$sc_list = new \WP_Block(['blockName' => 'core/post-template', 'attrs' => ['className' => 'story-list']]);
check(
    'Stories-Liste: Rubrik aus der Adresse filtert',
    (apply_filters('query_loop_block_query_vars', [], $sc_list, 1)['category_name'] ?? '') === 'treffen'
);
$_GET['rubrik'] = 'gibt-es-nicht';
check(
    'Stories-Liste: unbekannte Rubrik wird ignoriert',
    !isset(apply_filters('query_loop_block_query_vars', [], $sc_list, 1)['category_name'])
);
unset($_GET['rubrik']);
$sc_other = new \WP_Block(['blockName' => 'core/post-template', 'attrs' => ['className' => 'andere']]);
$_GET['rubrik'] = 'treffen';
check(
    'Andere Listen (Startseite, Archiv) bleiben unberührt',
    !isset(apply_filters('query_loop_block_query_vars', [], $sc_other, 1)['category_name'])
);
unset($_GET['rubrik']);
$sc_more = new \WP_Block(['blockName' => 'core/post-template', 'attrs' => ['className' => 'story-more']]);
check(
    'Mehr Stories: schließt die offene Story aus',
    array_key_exists('post__not_in', apply_filters('query_loop_block_query_vars', [], $sc_more, 1))
);
$sc_img = new \WP_Block(['blockName' => 'core/post-featured-image'], ['postId' => $sc_post]);
$sc_filled = apply_filters('render_block_core/post-featured-image', '', [], $sc_img);
check(
    'Stories: ohne Bild eine Markenfläche in der Rubrikfarbe',
    str_contains($sc_filled, 'et-story-noimg') && str_contains($sc_filled, 'tone-gold')
);
check(
    'Stories: mit Bild bleibt das Bild',
    apply_filters('render_block_core/post-featured-image', '<figure>x</figure>', [], $sc_img) ===
        '<figure>x</figure>'
);
wp_delete_post($sc_post, true);

$sl_old =
    '<!-- wp:group {"tagName":"section","className":"section page-intro"} --><section>Kopf</section><!-- /wp:group --><!-- wp:group {"tagName":"section","className":"section news-archive","layout":{"type":"default"}} --><section class="wp-block-group section news-archive"><!-- wp:query {"queryId":23} --><div>alte Liste</div><!-- /wp:query --></section><!-- /wp:group --><!-- wp:group {"className":"rest"} --><div>Hinweis</div><!-- /wp:group -->';
$sl_page = get_page_by_path('community-news')
    ? 0
    : wp_insert_post([
        'post_type' => 'page',
        'post_status' => 'draft',
        'post_title' => 'Stories',
        'post_name' => 'community-news',
        'post_content' => $sl_old
    ]);
if ($sl_page) {
    $sl_msg = update_stories_layout();
    $sl_new = get_post($sl_page)->post_content;
    check(
        'Stories-Layout: Liste ersetzt, Kopf und Hinweis bleiben',
        str_contains($sl_msg, 'Karten') &&
            str_contains($sl_new, 'story-list') &&
            str_contains($sl_new, 'eintrikot_stories_filter') &&
            str_contains($sl_new, 'Kopf') &&
            str_contains($sl_new, 'Hinweis') &&
            !str_contains($sl_new, 'alte Liste')
    );
    check(
        'Stories-Layout: zweiter Lauf ändert nichts',
        str_contains(update_stories_layout(), 'Nichts zu ändern')
    );
    wp_delete_post($sl_page, true);
}
/* ---------- Engagement: Förderprojekte ---------- */

$fp_section = pattern_markup('mvp-foerderprojekte');
ob_start();
include WP_PLUGIN_DIR . '/../themes/eintrikot-community/patterns/mvp-engagement.php';
$fp_engagement = ob_get_clean();
check(
    'Förderprojekte: Engagement-Muster enthält den Abschnitt, ohne Fotos in den Bereichen, neuer Text',
    !is_wp_error($fp_section) &&
        str_contains($fp_engagement, $fp_section) &&
        !str_contains($fp_engagement, 'et-optional-image') &&
        str_contains($fp_engagement, ENGAGEMENT_FUNDING_NEW)
);
check(
    'Förderprojekte: keine projektbezogenen Spendenaufrufe',
    !str_contains($fp_section, 'spenden ↗') && !str_contains($fp_section, 'In Förderung')
);
preg_match_all(
    '#src="/wp-content/themes/eintrikot-community/(assets/foerderprojekte/[a-z-]+\.jpg)"#',
    $fp_section,
    $fp_imgs
);
check(
    'Förderprojekte: zehn Bilder, alle im Theme vorhanden',
    count($fp_imgs[1]) === 10 &&
        count(array_filter($fp_imgs[1], fn($f) => is_readable(get_theme_file_path($f)))) === 10
);
check(
    'Förderprojekte: Blöcke sauber geschachtelt',
    substr_count($fp_section, '<!-- wp:group') === substr_count($fp_section, '<!-- /wp:group -->') &&
        substr_count($fp_section, '<!-- wp:image') === substr_count($fp_section, '<!-- /wp:image -->')
);
$fp_old =
    '<!-- wp:cover {"className":"section page-intro et-mvp-page-hero"} --><div>Kopfbild</div><!-- /wp:cover -->' .
    '<!-- wp:group {"tagName":"section","className":"section info-grid engagement-topics"} --><section><!-- wp:group {"tagName":"article"} --><article><!-- wp:image {"sizeSlug":"full","className":"et-icon"} --><figure class="et-icon"><img src="icon-1.svg"/></figure><!-- /wp:image -->' .
    "\n\n" .
    '<!-- wp:image {"id":169,"sizeSlug":"large","className":"et-optional-image"} --><figure class="et-optional-image"><img src="foto.jpg"/></figure><!-- /wp:image -->' .
    "\n\n" .
    '<!-- wp:paragraph --><p>Eigener Text</p><!-- /wp:paragraph --></article><!-- /wp:group --></section><!-- /wp:group -->' .
    '<!-- wp:group {"className":"section","tagName":"section"} --><section><!-- wp:heading --><h2>Aus der Community.<br>Für die Zukunft.</h2><!-- /wp:heading --><!-- wp:paragraph --><p>' .
    ENGAGEMENT_FUNDING_OLD .
    '</p><!-- /wp:paragraph --></section><!-- /wp:group -->';
$fp_page = get_page_by_path('community-engagement')
    ? 0
    : wp_insert_post([
        'post_type' => 'page',
        'post_status' => 'draft',
        'post_title' => 'Engagement',
        'post_name' => 'community-engagement',
        'post_content' => $fp_old
    ]);
if ($fp_page) {
    $fp_msg = update_engagement_projects();
    $fp_new = get_post($fp_page)->post_content;
    check(
        'Förderprojekte: eingefügt vor „Aus der Community“',
        is_string($fp_msg) &&
            strpos($fp_new, 'et-foerderprojekte') < strpos($fp_new, 'Aus der Community.') &&
            strpos($fp_new, 'engagement-topics') < strpos($fp_new, 'et-foerderprojekte')
    );
    check(
        'Förderprojekte: Fotos raus, Icons, Kopfbild und eigener Text bleiben',
        !str_contains($fp_new, 'foto.jpg') &&
            str_contains($fp_new, 'icon-1.svg') &&
            str_contains($fp_new, 'Kopfbild') &&
            str_contains($fp_new, 'Eigener Text')
    );
    check(
        'Förderprojekte: Abschlusstext ersetzt',
        str_contains($fp_new, ENGAGEMENT_FUNDING_NEW) && !str_contains($fp_new, ENGAGEMENT_FUNDING_OLD)
    );
    check(
        'Förderprojekte: zweiter Lauf ändert nichts',
        str_contains(update_engagement_projects(), 'Nichts zu ändern') &&
            substr_count(get_post($fp_page)->post_content, 'et-foerderprojekte') ===
                substr_count($fp_section, 'et-foerderprojekte')
    );
    wp_delete_post($fp_page, true);
}

foreach (['single', 'index', 'search'] as $tpl) {
    $tpl_html = file_get_contents(get_theme_file_path('templates/' . $tpl . '.html'));
    check(
        "Vorlage $tpl: Karten mit Rubrik und Datum",
        str_contains($tpl_html, 'story-meta') && str_contains($tpl_html, 'post-terms')
    );
}
check(
    'Vorlage single: Mehr Stories und Hinweis',
    str_contains(file_get_contents(get_theme_file_path('templates/single.html')), 'story-more') &&
        str_contains(file_get_contents(get_theme_file_path('templates/single.html')), 'story-tip')
);

/* ---------- Stories-Import: Aufbereitung, Paket, Import, Zurücknehmen ---------- */

require_once dirname(__DIR__) . '/tools/stories-lib.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
check(
    'Titel: Reihenfolge-Präfix und doppelte Leerzeichen',
    stories_clean_title('(M)EinTrikot – Was macht eigentlich…  Heike Wedekind?') ===
        'Was macht eigentlich… Heike Wedekind?'
);
check(
    'Titel: Punkte, Leerzeichen nach dem Auslassungszeichen',
    stories_clean_title('Was macht eigentlich...Lisa Altenburg?') === 'Was macht eigentlich… Lisa Altenburg?'
);
check(
    'Titel: Apostroph, Anführungszeichen, kaufmännisches Und, Newsletter',
    stories_clean_title('Axel ´ s Favourites') === 'Axel’s Favourites' &&
        stories_clean_title('"Unser Spiel." Meetup') === '„Unser Spiel.“ Meetup' &&
        stories_clean_title('Podium& hier vorab') === 'Podium – hier vorab' &&
        stories_clean_title('News - Juli 2026') === 'Newsletter Juli 2026'
);
$st_used = [];
check(
    'Adresse: Umlaute, Länge, eindeutig',
    stories_slug('Müde Beine waren gestern… U21 happy!', $st_used) ===
        'muede-beine-waren-gestern-u21-happy' &&
        stories_slug('Müde Beine waren gestern… U21 happy!', $st_used) ===
            'muede-beine-waren-gestern-u21-happy-2' &&
        strlen(stories_slug(str_repeat('Langer Titel ', 20), $st_used)) <= 70
);
check(
    'Rubriken: Menschen, Teams, Treffen, Hockeywelt, Verein',
    [
        stories_rubric('Was macht eigentlich… X?'),
        stories_rubric('Der Alumni Beirat. Teil 4'),
        stories_rubric('Hallen-Europameisterschaften der Damen 2026'),
        stories_rubric('Einladung zum Bridge-Turnier'),
        stories_rubric('Ausgewählte Bundesliga-Spiele live'),
        stories_rubric('Besondere Ehrungen für Alumni')
    ] === ['menschen', 'menschen', 'teams', 'treffen', 'hockeywelt', 'verein']
);
[$st_blocks, $st_images, $st_warn] = stories_html_to_blocks(
    '<p><img src="media/a/x.png" data-eintrikot-media="media/a/x.png" class="align_center">Text <strong>fett</strong><br> neu <a href="https://x.de/a">Link</a></p><h3>Zwischentitel</h3><ul><li>Eins</li></ul><p><a class="btn btn-inverse" href="https://y.de">Knopf</a></p><p>Hallo {usersFirstname},<br> liebe Familie,</p><p><a href="javascript:alert(1)">böse</a> <span onclick="x()">Text</span></p>',
    'Alt'
);
check(
    'Blöcke: Bild zuerst mit Platzhaltern und Alternativtext',
    $st_images === ['media/a/x.png'] &&
        str_starts_with($st_blocks, '<!-- wp:image {"id":{{id:media/a/x.png}}') &&
        str_contains($st_blocks, 'alt="Alt"') &&
        !str_contains($st_blocks, 'align_center') &&
        !str_contains($st_blocks, 'data-eintrikot')
);
check(
    'Blöcke: Absatz, Fett, Zeilenumbruch, externer Link',
    str_contains(
        $st_blocks,
        '<p>Text <strong>fett</strong><br>neu <a href="https://x.de/a" rel="noopener noreferrer">Link</a></p>'
    )
);
check(
    'Blöcke: Überschrift, Liste, Knopf',
    str_contains($st_blocks, '"level":3') &&
        str_contains($st_blocks, '<!-- wp:list-item -->') &&
        str_contains($st_blocks, 'wp:buttons') &&
        str_contains($st_blocks, 'wp-block-button__link')
);
check(
    'Blöcke: Serienbrief-Anrede weg, gefährlicher Link und Handler weg',
    !str_contains($st_blocks, 'usersFirstname') &&
        str_contains($st_blocks, '<p>Liebe Familie,</p>') &&
        !str_contains($st_blocks, 'javascript:') &&
        !str_contains($st_blocks, 'onclick') &&
        in_array('Serienbrief-Anrede entfernt', $st_warn, true)
);

$im_admin = make_user('administrator');
wp_set_current_user($im_admin);
$im_png = imagecreatetruecolor(40, 30);
ob_start();
imagepng($im_png);
$im_bytes = ob_get_clean();
$im_zip_file = \wp_tempnam('stories-test') . '.zip';
$im_zip = new \ZipArchive();
$im_zip->open($im_zip_file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
$im_content =
    stories_image_block('media/test/bild.png', 'Bildtext') .
    "\n\n<!-- wp:paragraph -->\n<p>Hallo Welt</p>\n<!-- /wp:paragraph -->";
$im_zip->addFromString(
    'stories.json',
    wp_json_encode([
        'schema' => 1,
        'posts' => [
            [
                'title' => 'Importtest Story',
                'slug' => 'importtest-story',
                'date' => '2025-05-02 10:00:00',
                'rubric' => 'menschen',
                'content' => $im_content,
                'excerpt' => 'Vorschau',
                'source_url' => 'https://example.test/alt/importtest',
                'featured' => 'media/test/bild.png',
                'images' => [['path' => 'media/test/bild.png', 'alt' => 'Bildtext']]
            ]
        ]
    ])
);
$im_zip->addFromString('media/test/bild.png', $im_bytes);
$im_zip->close();
[$im_state, $im_err] = stories_import_stage($im_zip_file);
check(
    'Import: Paket wird angenommen und geprüft',
    is_array($im_state) && $im_err === '' && $im_state['count'] === 1
);
$im_posts = stories_import_posts($im_state);
check(
    'Import: Probelauf legt nichts an',
    !stories_import_existing('https://example.test/alt/importtest') && count($im_posts) === 1
);
check('Import: Story wird angelegt', stories_import_one($im_state, $im_posts[0]) === 'created');
$im_id = stories_import_existing('https://example.test/alt/importtest');
$im_post = get_post($im_id);
check(
    'Import: Entwurf mit Datum, Adresse, Vorschau, Rubrik',
    $im_post->post_status === 'draft' &&
        substr($im_post->post_date, 0, 10) === '2025-05-02' &&
        $im_post->post_name === 'importtest-story' &&
        $im_post->post_excerpt === 'Vorschau' &&
        has_term('menschen', 'category', $im_post)
);
check(
    'Import: Bild in Mediathek, Titelbild gesetzt, Platzhalter ersetzt',
    (int) get_post_thumbnail_id($im_id) > 0 &&
        !str_contains($im_post->post_content, '{{') &&
        str_contains($im_post->post_content, 'wp-image-' . get_post_thumbnail_id($im_id)) &&
        get_post_meta(get_post_thumbnail_id($im_id), '_wp_attachment_image_alt', true) === 'Bildtext'
);
check(
    'Import: Bildadresse im Text ist relativ (Umzug auf andere Domain)',
    (bool) preg_match('#<img src="/[^"]*uploads/#', $im_post->post_content)
);
check(
    'Import: zweiter Lauf legt nichts doppelt an',
    stories_import_one($im_state, $im_posts[0]) === 'skipped'
);
stories_import_remove_dir(stories_import_base_dir() . '/' . $im_state['token']);
check(
    'Import: temporärer Ordner wird gelöscht',
    !is_dir(stories_import_base_dir() . '/' . $im_state['token'])
);
[$im_removed, $im_pics] = stories_import_rollback();
check(
    'Zurücknehmen: Story und Bild sind weg',
    $im_removed >= 1 &&
        $im_pics >= 1 &&
        !stories_import_existing('https://example.test/alt/importtest') &&
        get_post($im_id) === null
);
$im_bad = \wp_tempnam('stories-bad') . '.zip';
$im_bad_zip = new \ZipArchive();
$im_bad_zip->open($im_bad, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
$im_bad_zip->addFromString('stories.json', '{}');
$im_bad_zip->addFromString('media/test/../../evil.php', '<?php echo 1;');
$im_bad_zip->close();
check('Import: Paket mit unerlaubter Datei wird abgelehnt', stories_import_stage($im_bad)[0] === null);
$im_bad2 = \wp_tempnam('stories-bad2') . '.zip';
$im_bad_zip = new \ZipArchive();
$im_bad_zip->open($im_bad2, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
$im_bad_zip->addFromString(
    'stories.json',
    wp_json_encode([
        'schema' => 1,
        'posts' => [
            [
                'title' => 'x',
                'slug' => 'x',
                'date' => '2025-05-02 10:00:00',
                'rubric' => 'gibt-es-nicht',
                'content' => 'x',
                'source_url' => 'https://example.test/x'
            ]
        ]
    ])
);
$im_bad_zip->close();
check('Import: unbekannte Rubrik wird abgelehnt', stories_import_stage($im_bad2)[0] === null);
foreach ([$im_zip_file, $im_bad, $im_bad2] as $im_f) {
    wp_delete_file($im_f);
}
wp_set_current_user(0);

/* ---------- Stories: Kopfbild getrennt vom Beitragsbild ---------- */

$kb_admin = make_user('administrator');
wp_set_current_user($kb_admin);
$kb_post = wp_insert_post([
    'post_type' => 'post',
    'post_status' => 'publish',
    'post_title' => 'Kopfbild-Test',
    'post_content' => 'Text'
]);
function kb_attachment($w, $h) {
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $im = imagecreatetruecolor($w, $h);
    $dir = wp_upload_dir();
    $file = $dir['path'] . '/kopfbild-' . $w . 'x' . $h . '.png';
    imagepng($im, $file);
    $id = wp_insert_attachment(
        ['post_mime_type' => 'image/png', 'post_title' => 'kb', 'post_status' => 'inherit'],
        $file
    );
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $file));
    return $id;
}
$kb_wide = kb_attachment(2400, 900);
$kb_small = kb_attachment(800, 600);
$kb_block = new \WP_Block(['blockName' => 'core/post-featured-image'], ['postId' => $kb_post]);
$kb_head = ['attrs' => ['className' => 'story-banner']];
$kb_card = ['attrs' => []];
$kb_run = fn($html, $parsed) => apply_filters(
    'render_block_core/post-featured-image',
    $html,
    $parsed,
    $kb_block
);
check(
    'Kopfbild: ohne Bild die Markenfläche als Band',
    str_contains($kb_run('', $kb_head), 'et-story-noimg story-banner is-wide')
);
update_post_meta($kb_post, '_et_head_image', $kb_wide);
$kb_out = $kb_run(
    '<figure class="wp-block-post-featured-image story-banner"><img src="x"></figure>',
    $kb_head
);
check(
    'Kopfbild: eigenes breites Bild ersetzt das Beitragsbild und wird Banner',
    str_contains($kb_out, '<img') &&
        !str_contains($kb_out, 'src="x"') &&
        str_contains($kb_out, 'is-wide') &&
        str_contains($kb_out, 'kopfbild-2400x900')
);
update_post_meta($kb_post, '_et_head_image', $kb_small);
check('Kopfbild: kleines Bild steht in der Textspalte', str_contains($kb_run('', $kb_head), 'is-column'));
check(
    'Kopfbild: die Kachel bleibt beim Beitragsbild',
    $kb_run('<figure>Kachel</figure>', $kb_card) === '<figure>Kachel</figure>'
);
update_post_meta($kb_post, '_et_head_hide', '1');
check(
    'Kopfbild: Haken „Oben kein Bild“ blendet es aus (auch ohne Markenfläche)',
    $kb_run('<figure>x</figure>', $kb_head) === '' && $kb_run('', $kb_head) === ''
);
check(
    'Kopfbild: Haken wirkt nicht auf die Kachel',
    $kb_run('<figure>Kachel</figure>', $kb_card) === '<figure>Kachel</figure>'
);
delete_post_meta($kb_post, '_et_head_hide');
delete_post_meta($kb_post, '_et_head_image');
$_POST = [
    'et_story_head_nonce' => wp_create_nonce('et_story_head'),
    'et_head_image' => (string) $kb_wide,
    'et_head_hide' => '1'
];
do_action('save_post_post', $kb_post);
check(
    'Kopfbild: Speichern merkt Bild und Haken',
    story_head_state($kb_post) === ['hide' => true, 'id' => $kb_wide]
);
$_POST = ['et_story_head_nonce' => wp_create_nonce('et_story_head'), 'et_head_image' => '999999'];
do_action('save_post_post', $kb_post);
check(
    'Kopfbild: unbekanntes Bild und fehlender Haken werden entfernt',
    story_head_state($kb_post) === ['hide' => false, 'id' => 0]
);
$_POST = ['et_head_image' => (string) $kb_wide, 'et_head_hide' => '1'];
do_action('save_post_post', $kb_post);
check(
    'Kopfbild: ohne Sicherheitsschlüssel wird nichts gespeichert',
    story_head_state($kb_post) === ['hide' => false, 'id' => 0]
);
$_POST = [];
wp_delete_post($kb_post, true);
wp_delete_attachment($kb_wide, true);
wp_delete_attachment($kb_small, true);
wp_set_current_user(0);

/* ---------- Eingabehilfen ---------- */

$_POST['k'] = ['kein', 'Text'];
check('post_choice: Liste statt Text = Standard', post_choice('k', ['a', 'b'], 'x') === 'x');
$_POST['k'] = 'b';
check('post_choice: erlaubter Wert', post_choice('k', ['a', 'b']) === 'b');
$_POST['k'] = 'c';
check('post_choice: unbekannter Wert = leer', post_choice('k', ['a', 'b']) === '');
check('client_ip', client_ip() === '203.0.113.7');

/* ---------- Härtung ---------- */

check(
    'Härtung: kein Generator-Hinweis',
    apply_filters('the_generator', '<meta name="generator" content="WordPress">', 'html') === '' &&
        !has_action('wp_head', 'wp_generator')
);
$hd_headers = apply_filters('wp_headers', []);
check('Härtung: nosniff-Header', ($hd_headers['X-Content-Type-Options'] ?? '') === 'nosniff');
check('Härtung: Permissions-Policy', str_contains($hd_headers['Permissions-Policy'] ?? '', 'camera=()'));
check(
    'Härtung: kein Einbetten in fremde Seiten',
    ($hd_headers['X-Frame-Options'] ?? '') === 'SAMEORIGIN' &&
        str_contains($hd_headers['Content-Security-Policy'] ?? '', "frame-ancestors 'self'")
);
check(
    'Härtung: CSP lädt nur von dieser Seite',
    str_contains($hd_headers['Content-Security-Policy'] ?? '', "default-src 'self'") &&
        str_contains($hd_headers['Content-Security-Policy'] ?? '', "object-src 'none'") &&
        str_contains($hd_headers['Content-Security-Policy'] ?? '', "form-action 'self'")
);
check(
    'Härtung: Referrer-Policy',
    ($hd_headers['Referrer-Policy'] ?? '') === 'strict-origin-when-cross-origin'
);
check(
    'Härtung: XML-RPC ohne Methoden',
    apply_filters('xmlrpc_methods', ['pingback.ping' => 'x', 'system.multicall' => 'y']) === []
);
check('Härtung: keine Anwendungspasswörter', !wp_is_application_passwords_available());
check('Härtung: keine Emoji-Skripte von s.w.org', !has_action('wp_head', 'print_emoji_detection_script'));
$hd_user = get_current_user_id();
wp_set_current_user(0);
// wp_login_form() builds its default redirect from the request, which a command-line run does not have.
// Restored afterwards: with a host, redirect_canonical() would redirect and end later tests.
$hd_server = $_SERVER;
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/';
check(
    'Anmeldung: E-Mail-Tastatur im Adressfeld',
    str_contains(do_shortcode('[eintrikot_portal]'), 'name="log" inputmode="email"')
);
check(
    'Anmeldung: „Angemeldet bleiben“ nicht vorab angehakt',
    !preg_match('/name="rememberme"[^>]*checked/', do_shortcode('[eintrikot_portal]'))
);
$_SERVER = $hd_server;
wp_set_current_user($hd_user);
check('Härtung: HSTS nur über https', isset($hd_headers['Strict-Transport-Security']) === is_ssl());
$hd_embed = apply_filters(
    'oembed_response_data',
    ['author_name' => 'X', 'author_url' => 'https://x.test/author/x/', 'title' => 'T'],
    get_post(get_option('eintrikot_portal_page')),
    600,
    338
);
check(
    'Härtung: oEmbed ohne Autor',
    !isset($hd_embed['author_name']) && !isset($hd_embed['author_url']) && $hd_embed['title'] === 'T'
);
wp_set_current_user(0);
$_GET['author'] = '1';
$GLOBALS['wp_query'] = new \WP_Query();
do_action('template_redirect');
check('Härtung: Autorenseite ohne Rechte = 404', $GLOBALS['wp_query']->is_404());
unset($_GET['author']);

$ml_member = make_user('eintrikot_member');
$ml_sample = strtolower(get_userdata($ml_member)->user_email);
$ml_mail = 'verteiler-' . $ml_member . '@mail-test.invalid';
check(
    'E-Mail-Verteiler: Beispieladressen der Testphase fehlen',
    !in_array($ml_sample, mail_list_addresses(), true)
);
wp_update_user(['ID' => $ml_member, 'user_email' => $ml_mail]);
$ml_list = mail_list_addresses();
check(
    'E-Mail-Verteiler: Mitglied steht drin, ohne Doppelte, sortiert',
    in_array($ml_mail, $ml_list, true) &&
        $ml_list === array_values(array_unique($ml_list)) &&
        $ml_list ===
            (function ($l) {
                sort($l);
                return $l;
            })($ml_list)
);
wp_set_current_user($ml_member);
$_GET['view'] = 'maillist';
ob_start();
render_mail_list();
$ml_page = ob_get_clean();
check(
    'E-Mail-Verteiler: Mitglied sieht ihn nicht',
    str_contains($ml_page, 'Kein Zugriff') && !str_contains($ml_page, $ml_mail)
);
wp_set_current_user(1);
ob_start();
render_mail_list();
$ml_page = ob_get_clean();
check(
    'E-Mail-Verteiler: Administrator sieht Liste und Kopierknopf',
    str_contains($ml_page, $ml_mail) && str_contains($ml_page, 'data-copy-target="mail-list"')
);
unset($_GET['view']);
wp_set_current_user(0);

$bk_member = make_user('eintrikot_member');
wp_set_current_user($bk_member);
check(
    'Backend: Mitglied wird umgeleitet',
    member_backend_blocked('index.php') && member_backend_blocked('profile.php')
);
check(
    'Backend: admin-post und admin-ajax bleiben offen',
    !member_backend_blocked('admin-post.php') && !member_backend_blocked('admin-ajax.php')
);
wp_set_current_user(1);
check('Backend: Administrator bleibt drin', !member_backend_blocked('index.php'));
wp_set_current_user(0);
check('Backend: nicht angemeldet wird nicht umgeleitet', !member_backend_blocked('index.php'));

$nl_member = make_user('eintrikot_member');
$nl_mail = 'newsletter-' . $nl_member . '@mail-test.invalid';
wp_update_user(['ID' => $nl_member, 'user_email' => $nl_mail]);
wp_set_current_user($nl_member);
check('Newsletter: neues Konto ist nicht beantwortet', newsletter_consent($nl_member)['state'] === '');
check('Newsletter: nicht beantwortet bekommt nichts', !in_array($nl_mail, newsletter_recipients(), true));
check('Newsletter: Frage ist fällig', newsletter_prompt_due($nl_member));
check(
    'Newsletter: Hinweis zeigt Ja, Nein und Später',
    str_contains(newsletter_prompt_bar(), 'value="yes"') &&
        str_contains(newsletter_prompt_bar(), 'value="no"') &&
        str_contains(newsletter_prompt_bar(), 'value="later"')
);
check(
    'Newsletter: ungültige Antwort wird abgelehnt',
    !newsletter_set_consent($nl_member, 'vielleicht') && newsletter_consent($nl_member)['state'] === ''
);
check(
    'Newsletter: Später blendet die Frage aus',
    newsletter_postpone($nl_member) && !newsletter_prompt_due($nl_member) && newsletter_prompt_bar() === ''
);
$nl_c = newsletter_consent($nl_member);
$nl_c['snooze_until'] = time() - 5;
update_user_meta($nl_member, 'eintrikot_newsletter', $nl_c);
check('Newsletter: nach der Pause kommt die Frage wieder', newsletter_prompt_due($nl_member));
check(
    'Newsletter: Ja wird gespeichert',
    newsletter_set_consent($nl_member, 'yes') &&
        newsletter_consent($nl_member)['state'] === 'yes' &&
        newsletter_consent($nl_member)['version'] === NEWSLETTER_TEXT_VERSION
);
check('Newsletter: Ja steht in der Empfängerliste', in_array($nl_mail, newsletter_recipients(), true));
check(
    'Newsletter: nach Ja wird nicht mehr gefragt',
    !newsletter_prompt_due($nl_member) && !newsletter_postpone($nl_member)
);
global $wpdb;
check(
    'Newsletter: Änderung steht im Verlauf',
    (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}eintrikot_audit WHERE target = %d AND field = 'newsletter'",
            $nl_member
        )
    ) === 1
);
check(
    'Newsletter: gleiche Antwort schreibt nichts mehr',
    newsletter_set_consent($nl_member, 'yes') &&
        (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}eintrikot_audit WHERE target = %d AND field = 'newsletter'",
                $nl_member
            )
        ) === 1
);
check(
    'Newsletter: Nein nimmt die Adresse aus der Liste',
    newsletter_set_consent($nl_member, 'no') && !in_array($nl_mail, newsletter_recipients(), true)
);
check('Newsletter: nach Nein wird nicht sofort wieder gefragt', !newsletter_prompt_due($nl_member));
$nl_c = newsletter_consent($nl_member);
$nl_c['at'] = time() - 366 * DAY_IN_SECONDS;
update_user_meta($nl_member, 'eintrikot_newsletter', $nl_c);
check(
    'Newsletter: nach 12 Monaten wird nach einem Nein neu gefragt',
    newsletter_prompt_due($nl_member) && str_contains(newsletter_prompt_bar(), 'doch bekommen')
);
check(
    'Newsletter: Später nach Nein pausiert lange',
    newsletter_postpone($nl_member) &&
        !newsletter_prompt_due($nl_member) &&
        newsletter_consent($nl_member)['snooze_until'] > time() + 300 * DAY_IN_SECONDS
);
$nl_kid = make_user('eintrikot_member', ['birthday' => day('-12 years')]);
check(
    'Newsletter: unter 18 keine Frage, keine Einwilligung',
    !newsletter_prompt_due($nl_kid) &&
        !newsletter_set_consent($nl_kid, 'yes') &&
        newsletter_consent($nl_kid)['state'] === ''
);
$nl_own = newsletter_profile_section($nl_member);
check('Newsletter: eigenes Profil bietet die Auswahl an', str_contains($nl_own, 'name="newsletter_consent"'));
$nl_other = make_user('eintrikot_member');
wp_set_current_user(1);
check(
    'Newsletter: die Verwaltung sieht nur den Zustand',
    !str_contains(newsletter_profile_section($nl_member), 'name="newsletter_consent"') &&
        str_contains(newsletter_profile_section($nl_member), 'Nein')
);
wp_set_current_user($nl_other);
check(
    'Newsletter: kein Zugriff auf die Auswahl eines anderen',
    !str_contains(newsletter_profile_section($nl_member), 'name="newsletter_consent"')
);
wp_set_current_user(0);
check('Newsletter: ohne Anmeldung kein Hinweis', newsletter_prompt_bar() === '');

/* ---------- Datenschutz: Absatz Geburtstagsgruß ---------- */
$ds_pattern = pattern_markup('mvp-datenschutz');
check(
    'Datenschutz-Muster: Absatz zum Geburtstagsgruß mit Widerspruch, Stand November',
    !is_wp_error($ds_pattern) &&
        str_contains($ds_pattern, 'Zu Ihrem Geburtstag schicken wir') &&
        str_contains($ds_pattern, 'widersprechen') &&
        str_contains($ds_pattern, 'Stand: November 2026')
);
$ds_old =
    "<!-- wp:paragraph --><p>Vorher.</p><!-- /wp:paragraph -->\n<!-- wp:paragraph --><p>Unseren Newsletter … jede Ausgabe enthält außerdem einen Abmeldelink. Rechtsgrundlage ist Ihre Einwilligung nach Art. 6 Abs. 1 lit. a DSGVO.</p><!-- /wp:paragraph -->\n<!-- wp:heading --><h2 class=\"wp-block-heading\">8. Kontakt</h2><!-- /wp:heading -->\n<!-- wp:paragraph --><p>Eigene Änderung im Editor.</p><!-- /wp:paragraph -->\n<!-- wp:paragraph --><p><em>Stand: Oktober 2026</em></p><!-- /wp:paragraph -->";
$ds_existing = get_page_by_path('datenschutz');
if ($ds_existing) {
    wp_update_post(['ID' => $ds_existing->ID, 'post_name' => 'datenschutz-alt']);
}
$ds_page = wp_insert_post([
    'post_type' => 'page',
    'post_status' => 'publish',
    'post_title' => 'Datenschutz',
    'post_name' => 'datenschutz',
    'post_content' => $ds_old
]);
$ds_msg = update_privacy_birthday();
$ds_new = get_post($ds_page)->post_content;
$ds_pos_nl = strpos($ds_new, 'Abmeldelink');
$ds_pos_bd = strpos($ds_new, 'Zu Ihrem Geburtstag schicken wir');
$ds_pos_k = strpos($ds_new, '8. Kontakt');
check(
    'Datenschutz: Absatz nach dem Newsletter, vor „8. Kontakt“',
    is_string($ds_msg) && $ds_pos_bd !== false && $ds_pos_nl < $ds_pos_bd && $ds_pos_bd < $ds_pos_k
);
check(
    'Datenschutz: Rest bleibt, Stand November',
    str_contains($ds_new, 'Eigene Änderung im Editor.') &&
        str_contains($ds_new, '<p>Vorher.</p>') &&
        str_contains($ds_new, 'Stand: November 2026') &&
        !str_contains($ds_new, 'Oktober 2026')
);
check(
    'Datenschutz: zweiter Lauf ändert nichts',
    str_contains(update_privacy_birthday(), 'Nichts zu ändern') &&
        substr_count(get_post($ds_page)->post_content, 'Zu Ihrem Geburtstag') === 1
);
wp_update_post([
    'ID' => $ds_page,
    'post_content' => '<!-- wp:paragraph --><p>Ganz anders.</p><!-- /wp:paragraph -->'
]);
check(
    'Datenschutz: ohne Newsletter-Absatz keine Änderung',
    is_wp_error(update_privacy_birthday()) &&
        get_post($ds_page)->post_content === '<!-- wp:paragraph --><p>Ganz anders.</p><!-- /wp:paragraph -->'
);
wp_delete_post($ds_page, true);
if ($ds_existing) {
    wp_update_post(['ID' => $ds_existing->ID, 'post_name' => 'datenschutz']);
}

/* ---------- Geburtstagsgruß ---------- */

$gr_tz = wp_timezone();
$gr_at = fn($date, $time = '09:00') => new \DateTimeImmutable($date . ' ' . $time, $gr_tz);
check('Gruß: Geburtstag heute', greeting_is_birthday($gr_at('1990-05-17'), $gr_at('2027-05-17')));
check(
    'Gruß: nicht am Tag davor oder danach',
    !greeting_is_birthday($gr_at('1990-05-17'), $gr_at('2027-05-16')) &&
        !greeting_is_birthday($gr_at('1990-05-17'), $gr_at('2027-05-18'))
);
check(
    'Gruß: 29. Februar im Schaltjahr am 29.',
    greeting_is_birthday($gr_at('1992-02-29'), $gr_at('2028-02-29')) &&
        !greeting_is_birthday($gr_at('1992-02-29'), $gr_at('2028-02-28'))
);
check(
    'Gruß: 29. Februar sonst am 28.',
    greeting_is_birthday($gr_at('1992-02-29'), $gr_at('2027-02-28')) &&
        !greeting_is_birthday($gr_at('1992-02-29'), $gr_at('2027-03-01'))
);

$gr_mails = [];
$gr_fail = false;
add_filter(
    'pre_wp_mail',
    function ($short, $args) use (&$gr_mails, &$gr_fail) {
        if ($gr_fail) {
            return false;
        }
        $gr_mails[] = $args;
        return true;
    },
    99,
    2
); // nach dem Mail-Abfänger der lokalen Seite, damit ein Fehlschlag durchkommt
$gr_real = function ($id) {
    wp_update_user([
        'ID' => $id,
        'user_email' => 'gruss' . $id . '@example.net',
        'display_name' => 'Anna Beispiel' . $id
    ]);
    return $id;
};
$gr_today = new \DateTimeImmutable('today', $gr_tz);
$gr_bday = fn($years) => $gr_today->modify('-' . $years . ' years')->format('Y-m-d');
$gr_member = ['eintrikot_member_number' => '8801', 'eintrikot_activated_at' => time()];
$gr_yes = $gr_real(make_user('eintrikot_member', ['birthday' => $gr_bday(35)], $gr_member));
$gr_other_day = $gr_real(
    make_user(
        'eintrikot_member',
        ['birthday' => $gr_today->modify('-35 years +1 day')->format('Y-m-d')],
        $gr_member
    )
);
$gr_inactive = $gr_real(
    make_user('eintrikot_member', ['birthday' => $gr_bday(36)], ['eintrikot_member_number' => '8802'])
);
$gr_no_number = $gr_real(
    make_user('eintrikot_member', ['birthday' => $gr_bday(37)], ['eintrikot_activated_at' => time()])
);
$gr_sample = make_user('eintrikot_member', ['birthday' => $gr_bday(38)], $gr_member); // @example.test
$gr_off = $gr_real(
    make_user('eintrikot_member', ['birthday' => $gr_bday(39)], $gr_member + ['eintrikot_no_greeting' => 1])
);
$gr_bad_date = $gr_real(make_user('eintrikot_member', ['birthday' => '1990-02-31'], $gr_member));
$gr_kid = $gr_real(make_user('eintrikot_member', ['birthday' => $gr_bday(15)], $gr_member));
$gr_kid_ok = $gr_real(
    make_user('eintrikot_member', ['birthday' => $gr_bday(16)], $gr_member + ['eintrikot_consent' => 'given'])
);
$gr_mails = []; // Mails beim Anlegen der Konten (Adressänderung) zählen nicht.
$gr_due = greeting_due();
check('Gruß: aktiviertes Mitglied mit Geburtstag heute', in_array($gr_yes, $gr_due, true));
check('Gruß: Geburtstag morgen nicht heute', !in_array($gr_other_day, $gr_due, true));
check(
    'Gruß: nicht aktiviert, ohne Mitgliedsnummer, Beispieladresse → keiner',
    !array_intersect([$gr_inactive, $gr_no_number, $gr_sample], $gr_due)
);
check(
    'Gruß: von der Verwaltung ausgeschaltet, ungültiges Datum → keiner',
    !array_intersect([$gr_off, $gr_bad_date], $gr_due)
);
check(
    'Gruß: unter 18 nur mit Zustimmung der Eltern',
    !in_array($gr_kid, $gr_due, true) && in_array($gr_kid_ok, $gr_due, true)
);

$gr_settings = get_option('eintrikot_greeting');
$gr_date = $gr_today->format('Y-m-d');
update_option('eintrikot_greeting', ['enabled' => false]);
check('Gruß: Hauptschalter aus → nichts', run_greetings($gr_at($gr_date, '09:00')) === [0, 0] && !$gr_mails);
update_option('eintrikot_greeting', ['enabled' => true]);
check('Gruß: vor 8 Uhr → nichts', run_greetings($gr_at($gr_date, '07:59')) === [0, 0] && !$gr_mails);
[$gr_sent] = run_greetings($gr_at($gr_date, '08:00'));
$gr_to = array_map(fn($m) => is_array($m['to']) ? $m['to'][0] : $m['to'], $gr_mails);
check(
    'Gruß: ab 8 Uhr an alle mit Geburtstag',
    $gr_sent === count($gr_due) && in_array('gruss' . $gr_yes . '@example.net', $gr_to, true)
);
check(
    'Gruß: Jahr wird vermerkt',
    get_user_meta($gr_yes, 'eintrikot_greeted_year', true) === $gr_today->format('Y')
);
$gr_count = count($gr_mails);
check(
    'Gruß: zweiter Lauf am selben Tag schickt nichts doppelt',
    run_greetings($gr_at($gr_date, '15:00')) === [0, 0] && count($gr_mails) === $gr_count
);
$gr_first = $gr_mails[array_search('gruss' . $gr_yes . '@example.net', $gr_to, true)];
check('Gruß: Betreff mit Vorname', $gr_first['subject'] === 'Alles Gute zum Geburtstag, Anna!');
check(
    'Gruß: Text, Unterschrift, kein Hinweis zum Abschalten, kein Alter',
    str_contains($gr_first['message'], 'heute hast du Geburtstag') &&
        str_contains($gr_first['message'], 'dein EINTRIKOT-Vorstand') &&
        !str_contains($gr_first['message'], 'abschalten') &&
        !str_contains($gr_first['message'], 'Profil') &&
        !str_contains($gr_first['message'], 'wirst 35')
);
check(
    'Gruß: Kopf statt Farbband',
    str_contains($gr_first['message'], 'Alles Gute,<br>Anna!') &&
        !str_contains($gr_first['message'], 'height:10px;background:#c8e2ee')
);

// Fehler beim Versand: höchstens dreimal am Tag, danach Ruhe; am nächsten Tag kein Nachholen.
$gr_retry = $gr_real(make_user('eintrikot_member', ['birthday' => $gr_bday(41)], $gr_member));
$gr_fail = true;
wp_clear_scheduled_hook('eintrikot_greetings_retry');
[, $gr_failed] = run_greetings($gr_at($gr_date, '08:00'));
check(
    'Gruß: Fehler wird gezählt und später erneut versucht',
    $gr_failed === 1 && wp_next_scheduled('eintrikot_greetings_retry')
);
wp_clear_scheduled_hook('eintrikot_greetings_retry');
run_greetings($gr_at($gr_date, '09:00'));
wp_clear_scheduled_hook('eintrikot_greetings_retry');
run_greetings($gr_at($gr_date, '10:00'));
check(
    'Gruß: nach drei Versuchen kein weiterer Versuch geplant',
    !wp_next_scheduled('eintrikot_greetings_retry')
);
$gr_fail = false;
check(
    'Gruß: nach drei Fehlversuchen am selben Tag nichts mehr',
    run_greetings($gr_at($gr_date, '11:00')) === [0, 0]
);
check(
    'Gruß: am nächsten Tag kein Nachholen',
    !in_array($gr_retry, greeting_due($gr_today->modify('+1 day')), true)
);
wp_clear_scheduled_hook('eintrikot_greetings_retry');
check(
    'Gruß: kein Wiederholungsversuch nach Mitternacht',
    (function () use ($gr_at, $gr_date, $gr_real, $gr_bday, $gr_member, &$gr_fail) {
        $id = $gr_real(make_user('eintrikot_member', ['birthday' => $gr_bday(42)], $gr_member));
        $gr_fail = true;
        run_greetings($gr_at($gr_date, '23:30'));
        $gr_fail = false;
        return !wp_next_scheduled('eintrikot_greetings_retry');
    })()
);

// Testmail: nur an die angegebene Adresse, mit [TEST], ohne Vermerk.
$gr_mails = [];
send_greeting($gr_other_day, 'pruef@example.net');
check(
    'Gruß: Testmail mit [TEST] an die eigene Adresse',
    count($gr_mails) === 1 &&
        $gr_mails[0]['to'] === 'pruef@example.net' &&
        str_starts_with($gr_mails[0]['subject'], '[TEST] ')
);
check('Gruß: Testmail vermerkt nichts', get_user_meta($gr_other_day, 'eintrikot_greeted_year', true) === '');

// Verwaltung: Vorschau ohne Namen, Häkchen nur für die Verwaltung, Änderung im Protokoll.
$gr_outlook = greeting_outlook();
check(
    'Gruß: Vorschau zählt heute und morgen',
    count($gr_outlook) === 7 && $gr_outlook[0]['count'] >= 1 && $gr_outlook[1]['count'] >= 1
);
wp_set_current_user(1);
$gr_page = (function () {
    ob_start();
    render_greetings();
    return ob_get_clean();
})();
check(
    'Gruß: Verwaltungsseite mit Schalter, Testmail, ohne Namen',
    str_contains($gr_page, 'et_greeting_switch') &&
        str_contains($gr_page, 'et_greeting_test') &&
        !str_contains($gr_page, 'Anna Beispiel')
);
check(
    'Gruß: Häkchen im Verwaltungsteil des Profils',
    str_contains(
        (function () use ($gr_yes) {
            ob_start();
            render_profile($gr_yes);
            return ob_get_clean();
        })(),
        'name="no_greeting"'
    )
);
$_POST['no_greeting'] = '1';
greeting_profile_save($gr_yes, '');
unset($_POST['no_greeting']);
check(
    'Gruß: Verwaltung schaltet für ein Konto ab',
    (bool) get_user_meta($gr_yes, 'eintrikot_no_greeting', true) && !greeting_eligible($gr_yes)
);
check(
    'Gruß: Änderung im Protokoll',
    (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}eintrikot_audit WHERE target = %d AND field = 'birthday_greeting'",
            $gr_yes
        )
    ) === 1
);
greeting_profile_save($gr_yes, '');
check('Gruß: Verwaltung schaltet wieder ein', !get_user_meta($gr_yes, 'eintrikot_no_greeting', true));
wp_set_current_user($gr_other_day);
check(
    'Gruß: das Mitglied sieht das Häkchen im eigenen Profil nicht',
    !str_contains(
        (function () use ($gr_other_day) {
            ob_start();
            render_profile($gr_other_day);
            return ob_get_clean();
        })(),
        'name="no_greeting"'
    )
);
$gr_denied = (function () {
    ob_start();
    render_greetings();
    return ob_get_clean();
})();
check('Gruß: Mitglieder kommen nicht auf die Verwaltungsseite', str_contains($gr_denied, 'Kein Zugriff'));
wp_set_current_user(0);
$gr_settings === false
    ? delete_option('eintrikot_greeting')
    : update_option('eintrikot_greeting', $gr_settings);
wp_clear_scheduled_hook('eintrikot_greetings_retry');

/* ---------- „Zeig dich“: erste Karte auf „Start“, bis „Über dich“ freigegeben ist ---------- */

$sm_profile = [
    'birthday' => day('-40 years'),
    'city' => 'Hamburg',
    'region' => 'Hamburg',
    'club' => 'Club an der Alster',
    'team' => 'Damen',
    'visibility' => ['city' => 'private', 'region' => 'private', 'club' => 'private', 'team' => 'private']
];
$sm_html = function () {
    ob_start();
    echo showme_card();
    return ob_get_clean();
};
$sm_user = make_user('eintrikot_member', $sm_profile);
wp_set_current_user($sm_user);
$sm_card = $sm_html();
check(
    'Zeig dich: zwei getrennte Fragen auf einer Karte (Freigabe und Newsletter)',
    showme_due($sm_user) &&
        newsletter_prompt_due($sm_user) &&
        str_contains($sm_card, 'Zwei kurze Fragen zum Start.') &&
        str_contains($sm_card, 'value="share"') &&
        str_contains($sm_card, 'value="et_newsletter"') &&
        str_contains($sm_card, 'value="yes"') &&
        str_contains($sm_card, esc_html(newsletter_wording())) &&
        !str_contains($sm_card, 'checked')
);
check(
    'Zeig dich: Vorschau sind echte Verzeichniskarten, so wie andere sie sehen',
    str_contains($sm_card, 'Noch keine Angaben geteilt') &&
        str_contains($sm_card, '<b>Hamburg</b>') &&
        str_contains($sm_card, 'class="et-avatar tone-neutral"') && // Team privat: keine Farbe
        str_contains($sm_card, 'class="member-arrow"')
);
check(
    'Zeig dich: keine zweite Newsletter-Leiste neben der Karte',
    !str_contains(portal_shell('', 'portal'), 'newsletter-bar')
);
check('Zeig dich: nur auf „Start“', !str_contains(portal_shell('', 'members'), 'showme'));
check('Zeig dich: Freigeben gelingt', showme_share($sm_user) === true);
$sm_after = profile_data($sm_user);
check(
    'Zeig dich: nur „Über dich“ wird geteilt, Hockey und Newsletter bleiben unberührt',
    visible_value($sm_after, 'city') === 'Hamburg' &&
        visible_value($sm_after, 'club') === 'Club an der Alster' &&
        visible_value($sm_after, 'team') === '' &&
        $sm_after['birthday'] === $sm_profile['birthday'] &&
        newsletter_consent($sm_user)['state'] === ''
);
check('Zeig dich: Freigabe danach nicht mehr gefragt', !showme_due($sm_user));
update_user_meta($sm_user, 'eintrikot_showme_done', 1);
$sm_rest = $sm_html();
check(
    'Zeig dich: nach der Freigabe bleibt die Newsletter-Frage auf der Karte',
    str_contains($sm_rest, 'Noch eine kurze Frage.') &&
        str_contains($sm_rest, 'Freigegeben.') &&
        str_contains($sm_rest, 'Newsletter per E-Mail?') &&
        !str_contains($sm_rest, 'value="share"')
);
check(
    'Zeig dich: beim nächsten Besuch übernimmt die Newsletter-Leiste',
    $sm_html() === '' && str_contains(portal_shell('', 'portal'), 'newsletter-bar')
);
newsletter_set_consent($sm_user, 'no', 'Test');
update_user_meta($sm_user, 'eintrikot_showme_done', 1);
$sm_done = $sm_html();
check(
    'Zeig dich: ist alles beantwortet, kommt die grüne Bestätigung genau einmal',
    str_contains($sm_done, 'showme-done') && str_contains($sm_done, 'abschnitt-hockey') && $sm_html() === ''
);
global $wpdb;
check(
    'Zeig dich: Freigabe steht im Änderungsprotokoll',
    (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}eintrikot_audit WHERE target=%d AND reason LIKE %s",
            $sm_user,
            '%Zeig dich%'
        )
    ) > 0
);

$sm_nl = make_user('eintrikot_member', $sm_profile);
newsletter_set_consent($sm_nl, 'yes', 'Test');
wp_set_current_user($sm_nl);
$sm_nl_card = $sm_html();
check(
    'Zeig dich: Newsletter schon beantwortet, dann nur die Freigabe',
    str_contains($sm_nl_card, 'Zeig dich den anderen.') &&
        !str_contains($sm_nl_card, 'Newsletter per E-Mail?')
);

$sm_later = make_user('eintrikot_member', $sm_profile);
wp_set_current_user($sm_later);
update_user_meta($sm_later, 'eintrikot_showme_later', time() + SHOWME_LATER_DAYS * DAY_IN_SECONDS);
newsletter_postpone($sm_later);
check(
    'Zeig dich: „Später erinnern“ pausiert beide Fragen',
    !showme_due($sm_later) && $sm_html() === '' && !str_contains(portal_shell('', 'portal'), 'newsletter-bar')
);
update_user_meta($sm_later, 'eintrikot_showme_later', time() - 1);
check('Zeig dich: nach der Pause kommt die Freigabe wieder', showme_due($sm_later));

$sm_empty = make_user('eintrikot_member', ['birthday' => day('-40 years')]);
wp_set_current_user($sm_empty);
$sm_empty_card = $sm_html();
check(
    'Zeig dich: ohne Angaben „Jetzt ergänzen“ statt Freigeben, ohne Vorschau',
    str_contains($sm_empty_card, 'Jetzt ergänzen') &&
        !str_contains($sm_empty_card, 'value="share"') &&
        !str_contains($sm_empty_card, 'showme-preview')
);

$sm_minor = make_user('eintrikot_member', array_merge($sm_profile, ['birthday' => day('-15 years')]));
wp_set_current_user($sm_minor);
$sm_minor_card = $sm_html();
check(
    'Zeig dich: unter 18 die Region freigeben, ohne Newsletter',
    showme_due($sm_minor) &&
        str_contains($sm_minor_card, 'Gib deine Region frei') &&
        !str_contains($sm_minor_card, 'Newsletter') &&
        !str_contains($sm_minor_card, 'Club an der Alster')
);
showme_share($sm_minor);
$sm_minor_after = profile_data($sm_minor);
check(
    'Zeig dich: unter 18 bleiben Wohnort und Verein trotzdem verborgen',
    visible_value($sm_minor_after, 'region') === 'Hamburg' &&
        visible_value($sm_minor_after, 'city') === '' &&
        visible_value($sm_minor_after, 'club') === ''
);

wp_set_current_user($sm_later);
$_GET['fokus'] = 'about';
ob_start();
render_profile($sm_later);
$sm_profile_html = ob_get_clean();
unset($_GET['fokus']);
check(
    'Zeig dich: „Im Profil ansehen“ markiert den Abschnitt',
    str_contains($sm_profile_html, 'id="abschnitt-about"') &&
        str_contains($sm_profile_html, 'is-focus') &&
        str_contains($sm_profile_html, 'Hier legst du fest, was andere sehen.')
);
check(
    'Zeig dich: Zeile im Verzeichnis unverändert',
    member_line_html(['team' => 'Damen', 'age_class' => '', 'phase' => 'Alumni', 'city' => 'Köln']) ===
        'Damen · Alumni · <b>Köln</b>'
);
// Umstiegsmail und erster Halt nach dem Passwort
$gr_fail = false;
$gr_mails = [];
send_welcome_mail('umstieg@example.net', 'Anna', 'anna', '', home_url('/'), '', 0, true);
$um_body = (string) ($gr_mails[0]['message'] ?? '');
check(
    'Umstiegsmail: neuer Text ohne Systemnamen',
    str_contains($um_body, 'EINTRIKOT ist umgezogen') &&
        str_contains($um_body, 'Was wir sparen, fließt in die Förderung') &&
        str_contains($um_body, 'Newsletter: nur mit deinem Ja') &&
        str_contains($um_body, 'direkt auf der Startseite des Portals') &&
        !str_contains($um_body, 'NDAlumni') &&
        !str_contains($um_body, 'MeinVerein')
);
update_user_meta($sm_later, 'eintrikot_review', 'pending');
check(
    'Anmeldung: übernommenes Profil landet auf Start, nicht im Profil',
    apply_filters('login_redirect', admin_url(), '', get_user_by('id', $sm_later)) === portal_url()
);
delete_user_meta($sm_later, 'eintrikot_review');
wp_set_current_user(0);

/* ---------- Benachrichtigungen zu Service-Anfragen ---------- */

$nf_member = make_user('eintrikot_member', ['birthday' => day('-40 years')]);
wp_update_user(['ID' => $nf_member, 'display_name' => 'Nora Nachricht']);
$nf_req = wp_insert_post([
    'post_type' => 'et_request',
    'post_status' => 'private',
    'post_author' => $nf_member,
    'post_title' => 'Vorstand kontaktieren',
    'post_content' => 'Geheimer Inhalt der Anfrage'
]);
update_post_meta($nf_req, 'et_kind', 'contact');
$gr_mails = [];
$gr_fail = false;
check(
    'Anfrage: Vorstand bekommt eine Mail',
    notify_board_new_request($nf_req) === true && count($gr_mails) === 1
);
$nf_board = $gr_mails[0] ?? ['to' => '', 'subject' => '', 'message' => ''];
check(
    'Anfrage: Vorstandsmail an „Neue Anfragen melden an“, mit Nummer und Link',
    $nf_board['to'] === request_notify_address() &&
        str_contains($nf_board['subject'], '#' . $nf_req) &&
        str_contains($nf_board['message'], 'request=' . $nf_req)
);
check(
    'Anfrage: Vorstandsmail ohne Namen und Inhalt',
    !str_contains($nf_board['message'], 'Nora') && !str_contains($nf_board['message'], 'Geheimer Inhalt')
);
check(
    'Anfrage: Vorstandsmail nur einmal',
    notify_board_new_request($nf_req) === false && count($gr_mails) === 1
);

$nf_old = ['status' => 'received', 'reply' => ''];
check(
    'Anfrage: „In Prüfung“ ohne Rückmeldung → keine Mail',
    !request_member_update_due($nf_old, ['status' => 'review', 'reply' => ''])
);
check(
    'Anfrage: neue Rückmeldung → Mail',
    request_member_update_due($nf_old, ['status' => 'review', 'reply' => 'Wir kümmern uns.'])
);
check(
    'Anfrage: unveränderte Rückmeldung → keine Mail',
    !request_member_update_due(
        ['status' => 'review', 'reply' => 'Wir kümmern uns.'],
        ['status' => 'review', 'reply' => 'Wir kümmern uns. ']
    )
);
check(
    'Anfrage: erledigt → Mail',
    request_member_update_due(['status' => 'review', 'reply' => 'x'], ['status' => 'adopted', 'reply' => 'x'])
);
check(
    'Anfrage: abgelehnt → Mail',
    request_member_update_due(
        ['status' => 'review', 'reply' => 'x'],
        ['status' => 'rejected', 'reply' => 'x']
    )
);

$gr_mails = [];
notify_member_request_update($nf_req, [
    'status' => 'adopted',
    'reply' => 'Vertrauliche Antwort des Vorstands'
]);
$nf_mail = $gr_mails[0] ?? ['to' => '', 'subject' => '', 'message' => ''];
check(
    'Anfrage: Mitglied bekommt Mail mit Link, ohne den Antworttext',
    $nf_mail['to'] === get_userdata($nf_member)->user_email &&
        str_contains($nf_mail['subject'], 'ist erledigt') &&
        str_contains($nf_mail['message'], 'request=' . $nf_req) &&
        str_contains($nf_mail['message'], 'Hallo Nora') &&
        !str_contains($nf_mail['message'], 'Vertrauliche Antwort')
);
update_post_meta($nf_req, 'et_workflow', [
    'status' => 'adopted',
    'reply' => 'Vertrauliche Antwort des Vorstands',
    'note' => ''
]);
wp_set_current_user($nf_member);
check(
    'Anfrage: erledigt, aber ungelesen → bleibt auf Start mit „Neue Rückmeldung“',
    in_array($nf_req, wp_list_pluck(open_member_requests(), 'ID'), true) && request_new_badge($nf_req) !== ''
);
ob_start();
render_request($nf_req);
ob_end_clean();
check(
    'Anfrage: nach dem Öffnen verschwindet „Neue Rückmeldung“',
    !request_unseen($nf_req) && !in_array($nf_req, wp_list_pluck(open_member_requests(), 'ID'), true)
);
wp_set_current_user(0);
wp_delete_post($nf_req, true);

/* ---------- Mitglieder-Hilfe ---------- */

$hw_dir = WP_PLUGIN_DIR . '/eintrikot-community-core/help/';
$hw_boxes = help_boxes();
$hw_problems = [];
foreach (help_articles() as $slug => $a) {
    if (!isset(help_topics()[$a['topic']])) {
        $hw_problems[] = "$slug: Thema";
    }
    if (count($a['steps']) > 5) {
        $hw_problems[] = "$slug: mehr als fünf Schritte";
    }
    foreach ($a['steps'] as $step) {
        if (!empty($step['shot']) && !is_file($hw_dir . $step['shot'] . '.webp')) {
            $hw_problems[] = "$slug: Bild {$step['shot']}";
        }
        foreach ($step['marks'] ?? [] as $mark) {
            if (!isset($hw_boxes[$step['shot']]['t'][$mark['el']])) {
                $hw_problems[] = "$slug: Markierung {$step['shot']}.{$mark['el']}";
            }
        }
    }
    if (!empty($a['video']) && !is_file($hw_dir . $a['video']['file'] . '.webm')) {
        $hw_problems[] = "$slug: Video";
    }
    if (!empty($a['phone']) && !is_file($hw_dir . $a['phone']['shot'] . '.webp')) {
        $hw_problems[] = "$slug: Handybild";
    }
    foreach ($a['related'] ?? [] as $r) {
        if (!isset(help_articles()[$r])) {
            $hw_problems[] = "$slug: Verweis $r";
        }
    }
}
foreach (['portal', 'members', 'member', 'events', 'infos', 'service', 'request', 'profile'] as $v) {
    if (!isset(help_articles()[help_context_article($v)])) {
        $hw_problems[] = "?-Knopf $v";
    }
}
check(
    'Hilfe: Bilder, Videos, Markierungen und Verweise vollständig (' . implode(', ', $hw_problems) . ')',
    !$hw_problems
);
check(
    'Hilfe: „?“ auf Termine führt zur Termin-Anleitung',
    help_context_article('aktuelles', 'termine') === 'termin-anmelden'
);
check(
    'Hilfe: „?“ auf Vereinsinfos führt zu Vereinsinfos',
    help_context_article('aktuelles') === 'vereinsinfos'
);

$hw_mark = help_mark_geometry('termine-liste', ['el' => 'anmelden', 'at' => 'right']);
check(
    'Hilfe: Nummer liegt im Bild und neben dem markierten Element',
    $hw_mark && $hw_mark['px'] > $hw_mark['x'] + $hw_mark['bw'] && $hw_mark['px'] <= 1280 - 28
);
check(
    'Hilfe: unbekanntes Element ergibt keine Markierung',
    help_mark_geometry('termine-liste', ['el' => 'gibtesnicht']) === null
);

// Ohne Anmeldung: nur die Anleitung zur Anmeldung.
wp_set_current_user(0);
check(
    'Hilfe ohne Anmeldung: nur öffentliche Anleitungen',
    array_keys(help_visible_articles()) === ['anmelden']
);
$_GET = ['view' => 'hilfe', 'artikel' => 'termin-anmelden'];
$hw_html = render_help();
check(
    'Hilfe ohne Anmeldung: Mitglieder-Anleitung bleibt verborgen',
    str_contains($hw_html, 'sobald du im Mitgliederportal angemeldet bist') &&
        !str_contains($hw_html, 'hw-schritt')
);
$_GET = ['view' => 'hilfe', 'artikel' => 'anmelden'];
check(
    'Hilfe ohne Anmeldung: Anleitung zur Anmeldung lesbar',
    str_contains(render_help(), 'Neues Passwort erhalten')
);

$hw_member = make_user('eintrikot_member', ['birthday' => day('-30 years')]);
wp_set_current_user($hw_member);
check('Hilfe: Suche „Passwort“ findet die Anmeldung', in_array('anmelden', help_search('Passwort'), true));
check('Hilfe: Suche ohne Umlaut findet „Prüfung“', in_array('anfrage-stand', help_search('pruefung'), true));
check('Hilfe: Suche nach Unsinn findet nichts', help_search('xyzqwv') === []);
$_GET = ['view' => 'hilfe', 'q' => '<script>alert(1)</script>'];
check('Hilfe: Suchbegriff wird maskiert', !str_contains(render_help(), '<script>alert(1)'));
$_GET = ['view' => 'hilfe', 'von' => 'https://example.com'];
check('Hilfe: „Zurück ins Portal“ nur zu Portalseiten', help_back_args() === []);
$_GET = ['view' => 'hilfe', 'von' => 'aktuelles', 'von_tab' => 'termine', 'artikel' => 'termin-anmelden'];
$hw_html = render_help();
check(
    'Hilfe: Anleitung mit Schritten, Markierungen, Video und Rückweg',
    str_contains($hw_html, 'hw-schritt') &&
        str_contains($hw_html, 'class="hw-anno"') &&
        str_contains($hw_html, 'video-termin.webm') &&
        str_contains($hw_html, esc_url(portal_url('aktuelles', ['tab' => 'termine'])))
);
$_GET = ['view' => 'hilfe', 'artikel' => 'anfrage-stand'];
check('Hilfe: Service-Anleitungen mit schwarzen Markierungen', str_contains(render_help(), 'hw-dunkel'));
$_GET = ['view' => 'aktuelles', 'tab' => 'termine'];
check('Hilfe: „?“-Knopf im Portal', str_contains(help_button('aktuelles'), 'artikel=termin-anmelden'));
$_GET = [];

/* ---------- Dokumente ---------- */

$dc_member = make_user('eintrikot_member', ['birthday' => '1990-01-01']);
$dc_editor = make_user('eintrikot_editor', ['birthday' => '1990-01-01']);
$dc_ids = [];
$dc_make = function ($kind, $date, $title, $file = null) use (&$dc_ids) {
    $file = $file ?? wp_generate_password(32, false) . '.pdf';
    if (preg_match('/^[a-zA-Z0-9]{32}\.pdf$/D', $file)) {
        file_put_contents(documents_dir() . '/' . $file, "%PDF-1.4\n% Test\n");
    }
    $id = wp_insert_post(['post_type' => 'et_document', 'post_status' => 'publish', 'post_title' => $title]);
    update_post_meta($id, 'et_doc_kind', $kind);
    update_post_meta($id, 'et_doc_date', $date);
    update_post_meta($id, 'et_doc_file', $file);
    update_post_meta($id, 'et_doc_size', 16);
    $dc_ids[] = $id;
    return $id;
};
// Bestehende Dokumente des lokalen Testportals nicht mitzählen.
$dc_before = array_column(document_items(), 'id');
$dc_old = $dc_make('satzung', '2001-06-02', 'Test-Satzung alt');
$dc_new = $dc_make('satzung', '2002-03-14', 'Test-Satzung neu');
$dc_prot = $dc_make('protokoll', '2002-04-18', 'Test-Protokoll');
$dc_bad = $dc_make('weitere', '2002-01-01', 'Test-Unterlage mit fremdem Pfad', '../../wp-config.php');
$dc_dir = documents_dir();
check(
    'Dokumente: Ordner per .htaccess gesperrt',
    str_contains((string) file_get_contents($dc_dir . '/.htaccess'), 'Require all denied') && is_file($dc_dir . '/index.php')
);
$dc_sat = current_satzung();
check('Dokumente: gültige Satzung = neuestes Datum', $dc_sat && ($dc_before || $dc_sat['id'] === $dc_new));
check('Dokumente: fremder Dateipfad wird nie ausgeliefert', document_path(document_item($dc_bad)) === '');
check('Dokumente: Pfad einer echten Datei liegt im gesperrten Ordner', str_starts_with(document_path(document_item($dc_prot)), $dc_dir . '/'));
check('Dokumente: Dateiname aus dem Titel', document_filename(document_item($dc_prot)) === 'Test-Protokoll.pdf');

wp_set_current_user($dc_member);
$_GET = ['view' => 'documents'];
ob_start();
render_documents();
$dc_html = ob_get_clean();
check(
    'Dokumente: Mitglied sieht Satzung, frühere Fassung und Protokoll',
    ($dc_before !== [] || str_contains($dc_html, 'Test-Satzung neu')) &&
        str_contains($dc_html, 'Frühere Fassungen') &&
        str_contains($dc_html, 'Test-Protokoll') &&
        str_contains($dc_html, 'view=document&#038;doc=' . $dc_prot)
);
check('Dokumente: Mitglied ohne Link zum Pflegen', !str_contains($dc_html, 'view=documents-edit'));
ob_start();
render_documents_edit();
check('Dokumente: Pflegen für Mitglied gesperrt', str_contains(ob_get_clean(), 'Kein Zugriff'));

$dc_die = function () {
    return function ($message, $title = '', $args = []) {
        throw new \RuntimeException('die:' . (is_array($args) ? $args['response'] ?? '' : ''));
    };
};
add_filter('wp_die_handler', $dc_die);
add_filter('wp_die_ajax_handler', $dc_die);
$dc_redirect = function ($location) {
    throw new \RuntimeException('redirect:' . $location);
};
add_filter('wp_redirect', $dc_redirect);
$dc_call = function ($action, $post) {
    $_POST = $post + ['_wpnonce' => wp_create_nonce($action)];
    $_REQUEST = $_POST;
    try {
        do_action('admin_post_' . $action);
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    } finally {
        $_POST = $_REQUEST = [];
    }
    return '';
};
check(
    'Dokumente: Mitglied darf nicht entfernen',
    $dc_call('et_document_delete', ['doc' => $dc_prot]) === 'die:403' && document_item($dc_prot)
);
check(
    'Dokumente: Mitglied darf nicht hochladen',
    $dc_call('et_document_save', ['kind' => 'protokoll', 'date' => '2002-01-01', 'title' => 'X']) === 'die:403'
);

wp_set_current_user($dc_editor);
ob_start();
render_documents_edit();
$dc_html = ob_get_clean();
check(
    'Dokumente: Redaktion sieht Formular und Liste',
    str_contains($dc_html, 'enctype="multipart/form-data"') && str_contains($dc_html, 'Test-Protokoll') && str_contains($dc_html, 'Satzung, früher')
);
$dc_result = $dc_call('et_document_save', ['kind' => 'protokoll', 'date' => '2002-05-01', 'title' => 'Ohne Datei']);
$dc_form = get_transient('et_doc_form_' . $dc_editor);
check(
    'Dokumente: ohne PDF kein neues Dokument',
    str_starts_with($dc_result, 'redirect:') && ($dc_form['error'] ?? '') === 'Bitte eine PDF-Datei auswählen.' && ($dc_form['values']['title'] ?? '') === 'Ohne Datei'
);
$dc_result = $dc_call('et_document_save', ['kind' => 'protokoll', 'date' => '2002-02-30', 'title' => 'X']);
check('Dokumente: ungültiges Datum abgelehnt', (get_transient('et_doc_form_' . $dc_editor)['error'] ?? '') === 'Bitte ein gültiges Datum angeben.');
$dc_result = $dc_call('et_document_save', ['doc' => $dc_prot, 'kind' => 'protokoll', 'date' => '2002-04-19', 'title' => 'Test-Protokoll geändert']);
check(
    'Dokumente: Titel und Datum ändern ohne neue Datei',
    str_contains($dc_result, 'dokument=changed') && document_item($dc_prot)['title'] === 'Test-Protokoll geändert' && document_path(document_item($dc_prot)) !== ''
);
$dc_path = document_path(document_item($dc_prot));
$dc_result = $dc_call('et_document_delete', ['doc' => $dc_prot]);
check(
    'Dokumente: Redaktion entfernt Dokument samt Datei',
    str_contains($dc_result, 'dokument=removed') && !document_item($dc_prot) && !is_file($dc_path)
);
global $wpdb;
check(
    'Dokumente: Entfernen steht im Änderungsprotokoll',
    (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}eintrikot_audit WHERE field = 'document' AND reason = 'Dokument entfernt' AND actor = " . (int) $dc_editor) === 1
);
remove_filter('wp_die_handler', $dc_die);
remove_filter('wp_die_ajax_handler', $dc_die);
remove_filter('wp_redirect', $dc_redirect);

// Öffentliche Satzung im Footer nur, wenn eine hinterlegt ist.
$dc_footer = function () {
    ob_start();
    include get_theme_file_path('patterns/mvp-footer.php');
    return ob_get_clean();
};
check('Dokumente: Footer verlinkt die Satzung', str_contains($dc_footer(), '"label":"Satzung","url":"/satzung/"'));
foreach ($dc_ids as $id) {
    $item = document_item($id);
    if ($item && document_path($item) !== '') {
        wp_delete_file(document_path($item));
    }
    wp_delete_post($id, true);
}
check(
    'Dokumente: ohne Satzung kein Footer-Link',
    $dc_before !== [] || !str_contains($dc_footer(), '/satzung/')
);
$_GET = [];
wp_set_current_user(0);

foreach ($created as $id) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user($id);
}
flush_caps_stats();

echo "\n$passed bestanden, $failed fehlgeschlagen.\n";
exit($failed ? 1 : 0);
