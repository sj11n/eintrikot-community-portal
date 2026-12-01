<?php
namespace Eintrikot\Community;
if (!defined('ABSPATH')) {
    exit();
}
/** Main navigation (desktop sidebar). Role areas follow the member items. */
function portal_nav_items() {
    $items = [
        'portal' => 'Start',
        'members' => 'Mitglieder',
        'aktuelles' => 'Aktuelles',
        'service' => 'Service'
    ];
    if (view_can_edit_infos()) {
        $items['editorial'] = 'Redaktion';
    }
    if (view_manager()) {
        $items['admin'] = 'Verwaltung';
    }
    return $items;
}

/** Mobile bottom bar. The own profile and the role areas sit in the account menu. */
function portal_mobile_items() {
    return [
        'portal' => 'Start',
        'members' => 'Mitglieder',
        'aktuelles' => 'Aktuelles',
        'service' => 'Service'
    ];
}

/** Which navigation entry a view belongs to. The own profile belongs to the account menu. */
function portal_nav_section($view) {
    $map = [
        'infos' => 'aktuelles',
        'events' => 'aktuelles',
        'member' => 'members',
        'edit-member' => 'members',
        'more' => 'service',
        'request' => 'service',
        'documents' => 'service',
        'documents-edit' => 'editorial',
        'requests' => 'admin',
        'preview' => 'admin',
        'audit' => 'admin',
        'onboarding' => 'admin',
        'maillist' => 'admin',
        'greetings' => 'admin',
        'profile' => 'account'
    ];
    // Add-ons such as the newsletter plugin place their own views in a section.
    return (string) apply_filters('eintrikot_portal_nav_section', $map[$view] ?? $view, $view);
}

/** CI colour of an area: orientation through colour, while forms and lists stay calm and white. */
function portal_tone($section) {
    $tones = [
        'portal' => 'start',
        'members' => 'blue',
        'aktuelles' => 'green',
        'service' => 'gold',
        'editorial' => 'rose',
        'admin' => 'blue',
        'account' => 'start'
    ];
    return $tones[$section] ?? 'blue';
}

/** Coloured head of a portal page: short title, one line of context, optional extra markup. */
function page_head($title, $lead = '', $extra = '', $section = '') {
    $section = $section !== '' ? $section : portal_nav_section(current_view());
    return '<header class="page-head tone-' .
        esc_attr(portal_tone($section)) .
        '"><span class="page-band" aria-hidden="true"></span><div class="page-head-inner"><h1>' .
        esc_html($title) .
        '</h1>' .
        ($lead !== '' ? '<p class="page-lead">' . $lead . '</p>' : '') .
        $extra .
        '</div></header>';
}

function current_view() {
    return isset($_GET['view']) && is_string($_GET['view']) ? sanitize_key($_GET['view']) : 'portal';
}

function portal_nav_links($items, $selected) {
    $html = '';
    foreach ($items as $key => $label) {
        $classes = array_filter([
            'tone-' . portal_tone($key),
            in_array($key, ['editorial', 'admin'], true) ? 'role-nav' : '',
            $selected === $key ? 'active' : ''
        ]);
        $html .=
            '<a href="' .
            esc_url(portal_url($key)) .
            '" class="' .
            esc_attr(implode(' ', $classes)) .
            '"' .
            ($selected === $key ? ' aria-current="page"' : '') .
            '>' .
            esc_html($label) .
            '</a>';
    }
    return $html;
}
function portal_brand() {
    return '<a href="' .
        esc_url(home_url('/')) .
        '" aria-label="EINTRIKOT Startseite"><img class="logo" src="' .
        esc_url(get_theme_file_uri('assets/logo.svg')) .
        '" alt="EINTRIKOT"></a>';
}

/** Account menu: own profile, role areas (for mobile) and sign-out. */
function portal_account_menu($user, $view = 'portal') {
    $links = [
        [portal_url('member', ['member' => $user->ID]), 'Mein Profil ansehen'],
        [portal_url('profile'), 'Profil bearbeiten'],
        [portal_url('hilfe', in_array($view, HELP_BACK_VIEWS, true) ? ['von' => $view] : []), 'Hilfe']
    ];
    if (view_can_edit_infos()) {
        $links[] = [portal_url('editorial'), 'Redaktion', 'role'];
    }
    if (view_manager()) {
        $links[] = [portal_url('admin'), 'Verwaltung', 'role'];
    }
    $links[] = [home_url('/'), 'Zur öffentlichen Website'];
    $links[] = [wp_logout_url(home_url('/')), 'Abmelden'];
    $html =
        '<header class="account-header">' .
        help_button($view) .
        '<details class="account-menu"><summary aria-label="Mein Konto">' .
        member_avatar($user->ID, $user->display_name) .
        '<span class="account-name">' .
        esc_html($user->display_name) .
        '</span><span class="account-caret" aria-hidden="true">⌄</span></summary><nav aria-label="Mein Konto">';
    foreach ($links as $link) {
        $html .=
            '<a href="' .
            esc_url($link[0]) .
            '"' .
            (isset($link[2]) ? ' class="account-role"' : '') .
            '>' .
            esc_html($link[1]) .
            '</a>';
    }
    return $html . '</nav></details></header>';
}

/** A row link used on service, admin and editorial pages. */
function service_link($url, $label, $hint = '') {
    return '<a class="service-link" href="' .
        esc_url($url) .
        '"><span><strong>' .
        esc_html($label) .
        '</strong>' .
        ($hint !== '' ? '<small>' . esc_html($hint) . '</small>' : '') .
        '</span><span aria-hidden="true">→</span></a>';
}

function portal_shell($content, $view) {
    $user = wp_get_current_user();
    $selected = portal_nav_section($view);
    // The administration opens requests from "Verwaltung", members from "Service".
    if ($view === 'request' && view_manager()) {
        $selected = 'admin';
    }
    return '<div class="et-app shell tone-' .
        esc_attr(portal_tone($selected)) .
        '"><a class="skip-link" href="#main">Zum Inhalt springen</a><aside class="sidebar">' .
        portal_brand() .
        '<nav class="side-nav" aria-label="Mitgliederbereich">' .
        portal_nav_links(portal_nav_items(), $selected) .
        '</nav><div class="side-bottom"><a href="' .
        esc_url(home_url('/')) .
        '">Zur öffentlichen Website →</a></div></aside><div class="portal-workspace"><div class="mobile-brand">' .
        portal_brand() .
        '</div>' .
        portal_account_menu($user, $view) .
        '<main class="portal-main" id="main" tabindex="-1">' .
        testphase_bar() .
        preview_bar() .
        // Questions only on "Start", so they never push a profile or the directory down. One at a time:
        // first "Zeig dich", then the newsletter.
        ($view === 'portal' ? (showme_card() ?: newsletter_prompt_bar()) : '') .
        $content .
        '</main></div><nav class="bottom-nav" aria-label="Mobile Mitgliedernavigation">' .
        portal_nav_links(portal_mobile_items(), $selected) .
        '</nav></div>';
}

add_shortcode('eintrikot_portal', function () {
    // Parental consent pages work without an account (see consent.php).
    if (current_view() === 'consent') {
        return render_consent();
    }
    // The help has its own page head; the sign-in articles are readable before sign-in (help.php).
    if (current_view() === 'hilfe') {
        return render_help();
    }
    if (!member_access()) {
        $form = is_user_logged_in()
            ? '<p>Dein Konto ist noch nicht für das Mitgliederportal freigeschaltet.</p>'
            : // E-mail keyboard on phones, no capital first letter and no spell check in the address field.
                str_replace(
                    'name="log"',
                    'name="log" inputmode="email" autocapitalize="none" spellcheck="false"',
                    wp_login_form([
                        'echo' => false,
                        'redirect' => portal_url(),
                        'label_username' => 'E-Mail-Adresse',
                        'label_password' => 'Passwort',
                        'label_log_in' => 'Anmelden',
                        'label_remember' => 'Angemeldet bleiben',
                        'value_remember' => false
                    ])
                ) .
                '<p class="auth-remember-hint">Mit Haken bleibst du auf diesem Gerät ' .
                REMEMBER_DAYS_MEMBER .
                ' Tage angemeldet. Nur auf eigenen Geräten anhaken, nie auf fremden oder gemeinsam genutzten.</p>';
        return '<div class="et-app"><header class="header">' .
            portal_brand() .
            '</header><main class="auth"><div class="auth-inner"><h1>Willkommen zurück.</h1><p>Dein Zugang zum EINTRIKOT-Mitgliederbereich.</p>' .
            $form .
            '<a class="text-link" href="' .
            esc_url(wp_lostpassword_url(portal_url())) .
            '">Passwort vergessen?</a>' .
            '<a class="text-link auth-help" href="' .
            esc_url(portal_url('hilfe', ['artikel' => 'anmelden'])) .
            '">Hilfe zur Anmeldung</a>' .
            (is_user_logged_in()
                ? ''
                : '<aside class="auth-first"><h2>Zum ersten Mal hier?</h2><p>Sobald deine Mitgliedschaft bestätigt ist, bekommst du per E-Mail einen persönlichen Link. Damit legst du dein Passwort selbst fest.</p><p>Link nicht erhalten oder abgelaufen? Unter „Passwort vergessen?“ deine E-Mail-Adresse eingeben – du bekommst sofort einen neuen Link.</p></aside>') .
            (testphase_active()
                ? '<aside class="auth-first"><h2>Testumgebung</h2><p>Hier werden keine E-Mails verschickt. Passwort vergessen? Dann schreib kurz an die Person, die dir den Zugang geschickt hat.</p></aside>'
                : '') .
            '</div></main></div>';
    }
    $view = current_view();
    // A member account without a birthday sees only the page that asks for it (birthday.php).
    if (birthday_needed(get_current_user_id())) {
        $view = 'birthday';
    }
    $member = isset($_GET['member']) && is_scalar($_GET['member']) ? absint($_GET['member']) : 0;
    $denied =
        '<div class="portal-empty"><h1>Kein Zugriff</h1><p>Dieser Bereich ist für deine Rolle nicht freigeschaltet.</p></div>';
    ob_start();
    if (isset($_GET['saved']) && $view !== 'request') {
        echo '<p role="status" class="portal-success" tabindex="-1">Gespeichert. Deine Änderungen sind jetzt sichtbar.</p>';
    }
    switch ($view) {
        case 'birthday':
            render_birthday_page();
            break;
        case 'profile':
            render_profile(get_current_user_id());
            break;
        case 'members':
            render_directory();
            break;
        case 'member':
            render_member($member);
            break;
        case 'edit-member':
            if (view_manager()) {
                render_profile($member);
            } else {
                echo '<div class="portal-empty"><h1>Kein Zugriff</h1><p>Du kannst nur dein eigenes Profil bearbeiten.</p></div>';
            }
            break;
        case 'aktuelles':
        case 'infos':
        case 'events':
            render_news();
            break;
        case 'more':
        case 'service':
            render_service();
            break;
        case 'request':
            render_request(absint(directory_param('request')));
            break;
        case 'requests':
            echo view_manager() ? '' : wp_kses_post($denied);
            if (view_manager()) {
                render_requests(true);
            }
            break;
        case 'onboarding':
            render_onboarding();
            break;
        case 'maillist':
            render_mail_list();
            break;
        case 'greetings':
            render_greetings();
            break;
        case 'audit':
            echo view_manager() ? '' : wp_kses_post($denied);
            if (view_manager()) {
                render_audit();
            }
            break;
        case 'preview':
            render_preview_page();
            break;
        case 'admin':
            if (!view_manager()) {
                echo wp_kses_post($denied);
                break;
            }
            echo page_head('Verwaltung', 'Anfragen bearbeiten, Profile pflegen, Änderungen nachvollziehen.') .
                '<section class="portal-section"><h2>Mitgliederservice</h2>' .
                service_link(portal_url('requests'), 'Service-Anfragen bearbeiten', open_requests_hint()) .
                service_link(
                    portal_url('onboarding'),
                    'Neue Mitglieder aufnehmen',
                    'Aus MeinVerein übernehmen, Begrüßung und Urkunde senden'
                ) .
                service_link(portal_url('members'), 'Mitgliederprofile pflegen') .
                service_link(
                    portal_url('maillist'),
                    'E-Mail-Verteiler',
                    'Alle Mitgliederadressen für das BCC-Feld kopieren'
                ) .
                service_link(
                    portal_url('greetings'),
                    'Geburtstagsgrüße',
                    greeting_enabled() ? 'Eingeschaltet, täglich ab 8 Uhr' : 'Ausgeschaltet'
                ) .
                service_link(audit_url(), 'Änderungsprotokoll öffnen') .
                '</section>';
            if (view_admin()) {
                echo '<section class="portal-section"><h2>Website</h2>' .
                    service_link(
                        portal_url('preview'),
                        'Ansicht wechseln',
                        'Das Portal als Mitglied, Redakteur oder Vorstand sehen'
                    ) .
                    service_link(admin_url('admin.php?page=eintrikot-metrics'), 'Kennzahlen bearbeiten') .
                    '</section>';
            }
            break;
        case 'editorial':
            if (!view_can_edit_infos()) {
                echo wp_kses_post($denied);
                break;
            }
            echo page_head('Redaktion', 'Geschichten teilen. Den Verein verbinden.') .
                '<section class="portal-section"><h2>Schreiben</h2>' .
                service_link(
                    admin_url('post-new.php'),
                    'Öffentliche Stories schreiben',
                    'Erscheint auf der Website'
                ) .
                service_link(
                    admin_url('post-new.php?post_type=et_info'),
                    'Vereinsinfo schreiben',
                    'Nur für Mitglieder im Portal'
                ) .
                service_link(
                    admin_url('edit.php?post_type=et_calendar'),
                    'Termine pflegen',
                    'Termine im Portal'
                ) .
                '</section><section class="portal-section"><h2>Unterlagen</h2>' .
                service_link(
                    portal_url('documents-edit'),
                    'Dokumente pflegen',
                    'Satzung, Protokolle und Unterlagen für Mitglieder'
                ) .
                '</section>' .
                wp_kses_post(
                    apply_filters(
                        'eintrikot_editorial_newsletter',
                        '<section class="portal-section"><h2>Newsletter</h2><p>Der Newsletter kommt mit dem Plugin „EINTRIKOT Newsletter“. Es ist auf dieser Seite noch nicht aktiviert.</p></section>'
                    )
                );
            break;
        case 'documents':
            render_documents();
            break;
        case 'documents-edit':
            render_documents_edit();
            break;
        default:
            // Views of add-ons (e.g. the newsletter plugin); they check access and escape their own output.
            $addon = apply_filters('eintrikot_portal_view', null, $view);
            if (is_string($addon)) {
                echo $addon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- add-on views escape their own output
                break;
            }
            render_home();
    }
    return portal_shell(ob_get_clean(), $view);
});

add_filter('show_admin_bar', function ($show) {
    return ((int) get_option('eintrikot_portal_page') > 0 &&
        is_page((int) get_option('eintrikot_portal_page'))) ||
        ((int) get_option('eintrikot_audit_page') > 0 && is_page((int) get_option('eintrikot_audit_page')))
        ? false
        : $show;
});
