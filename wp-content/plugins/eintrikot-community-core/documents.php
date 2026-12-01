<?php
namespace Eintrikot\Community;
if (!defined('ABSPATH')) {
    exit();
}
/*
 * Dokumente für Mitglieder: Satzung, Protokolle und weitere Unterlagen als PDF.
 * Gepflegt von allen mit Redaktionszugang (Redaktion → Dokumente pflegen), zu sehen unter Service → Dokumente.
 * Die Dateien liegen in einem gesperrten Ordner und werden nur über das Portal ausgeliefert, an angemeldete Mitglieder.
 * Einzige Ausnahme: die gültige Satzung steht öffentlich unter /satzung/ (Link im Footer der Website).
 */

const DOCUMENT_KINDS = ['satzung' => 'Satzung', 'protokoll' => 'Protokoll', 'weitere' => 'Weitere Unterlage'];
const DOCUMENT_MAX_BYTES = 10 * 1024 * 1024;

add_action('init', function () {
    register_post_type('et_document', [
        'label' => 'Dokumente',
        'public' => false,
        'publicly_queryable' => false,
        'exclude_from_search' => true,
        'show_ui' => false,
        'show_in_rest' => false,
        'query_var' => false,
        'rewrite' => false,
        'supports' => ['title']
    ]);
});

/** Folder for the PDFs. Web access is blocked; the portal reads the files and sends them itself. */
function documents_dir() {
    $dir = trailingslashit(wp_upload_dir(null, false)['basedir']) . 'eintrikot-dokumente';
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    if (!is_file($dir . '/.htaccess')) {
        file_put_contents(
            $dir . '/.htaccess',
            "# EINTRIKOT: Dokumente nur über das Mitgliederportal\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"
        );
    }
    if (!is_file($dir . '/index.php')) {
        file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
    }
    return $dir;
}

/** One document as plain values, or null. */
function document_item($post) {
    $post = get_post($post);
    if (!$post || $post->post_type !== 'et_document' || $post->post_status !== 'publish') {
        return null;
    }
    $kind = (string) get_post_meta($post->ID, 'et_doc_kind', true);
    return [
        'id' => $post->ID,
        'title' => $post->post_title,
        'kind' => isset(DOCUMENT_KINDS[$kind]) ? $kind : 'weitere',
        'date' => (string) get_post_meta($post->ID, 'et_doc_date', true),
        'file' => (string) get_post_meta($post->ID, 'et_doc_file', true),
        'size' => (int) get_post_meta($post->ID, 'et_doc_size', true),
        'by' => (int) $post->post_author
    ];
}

/** All documents, newest date first (same date: last uploaded first). */
function document_items() {
    $items = array_filter(
        array_map(
            __NAMESPACE__ . '\document_item',
            get_posts([
                'post_type' => 'et_document',
                'post_status' => 'publish',
                'numberposts' => -1,
                'orderby' => 'ID',
                'order' => 'DESC',
                'suppress_filters' => false
            ])
        )
    );
    usort($items, fn($a, $b) => [$b['date'], $b['id']] <=> [$a['date'], $a['id']]);
    return $items; // usort() numbers the list anew
}

/** The valid statute: the Satzung with the latest date. Older ones are earlier versions. */
function current_satzung() {
    foreach (document_items() as $item) {
        if ($item['kind'] === 'satzung') {
            return $item;
        }
    }
    return null;
}

function document_path($item) {
    // Only names this module created: no folders, no other extensions.
    if (!$item || !preg_match('/^[a-zA-Z0-9]{32}\.pdf$/D', $item['file'])) {
        return '';
    }
    $path = documents_dir() . '/' . $item['file'];
    return is_file($path) ? $path : '';
}

function document_url($item) {
    return portal_url('document', ['doc' => $item['id']]);
}

function public_satzung_url() {
    return home_url('/satzung/');
}

function document_date_text($date) {
    $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $date, wp_timezone());
    return $d ? wp_date('j. F Y', $d->getTimestamp()) : '';
}

function document_filename($item) {
    $name = sanitize_file_name(remove_accents($item['title']));
    return ($name !== '' ? preg_replace('/\.pdf$/i', '', $name) : 'Dokument') . '.pdf';
}

/** Sends a stored PDF and ends the request. */
function send_document($item, $public = false) {
    $path = document_path($item);
    if ($path === '') {
        wp_die('Dieses Dokument ist nicht mehr vorhanden.', '', ['response' => 404]);
    }
    if ($public) {
        header('Cache-Control: public, max-age=3600');
    } else {
        nocache_headers();
        header('X-Robots-Tag: noindex');
    }
    header('Content-Type: application/pdf');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="' . document_filename($item) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- binary PDF from the locked folder
    exit();
}

/** Members open a document through the portal. */
add_action('template_redirect', function () {
    if (
        !(
            (int) get_option('eintrikot_portal_page') > 0 &&
            is_page((int) get_option('eintrikot_portal_page'))
        ) ||
        current_view() !== 'document'
    ) {
        return;
    }
    if (!member_access()) {
        wp_safe_redirect(portal_url('documents'));
        exit();
    }
    $item = document_item(isset($_GET['doc']) && is_scalar($_GET['doc']) ? absint($_GET['doc']) : 0);
    if (!$item) {
        wp_die('Dieses Dokument gibt es nicht.', '', ['response' => 404]);
    }
    send_document($item);
});

/** The valid statute is public: /satzung/ (footer of the website). Without one the address stays a normal 404. */
add_action('parse_request', function ($wp) {
    if (trim((string) $wp->request, '/') !== 'satzung') {
        return;
    }
    $item = current_satzung();
    if ($item && document_path($item) !== '') {
        send_document($item, true);
    }
});

/* ---------- Saving and removing (everyone with editorial access) ---------- */

function document_editor() {
    return current_user_can('eintrikot_edit_infos');
}

function document_fail($message, $doc = 0) {
    $keep = [];
    foreach (['kind', 'date', 'title'] as $key) {
        // Called after the nonce check of the save handler; the handler already read these fields with the same limit.
        $keep[$key] = post_text($key, '', 200);
    }
    set_transient('et_doc_form_' . get_current_user_id(), ['error' => $message, 'values' => $keep], 600);
    wp_safe_redirect(portal_url('documents-edit', $doc ? ['doc' => $doc] : []) . '#dokument-formular');
    exit();
}

/** Checks an uploaded PDF. Returns the temporary path, '' when no file was chosen, or a WP_Error. */
function document_upload($field) {
    $file = $_FILES[$field] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- upload: size, type and is_uploaded_file() are checked below
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return '';
    }
    if (
        in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ||
        $file['size'] > DOCUMENT_MAX_BYTES
    ) {
        return new \WP_Error('document', 'Die Datei ist zu groß. Höchstens 10 MB.');
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        return new \WP_Error(
            'document',
            'Die Datei konnte nicht hochgeladen werden. Bitte noch einmal versuchen.'
        );
    }
    $head = (string) file_get_contents($file['tmp_name'], false, null, 0, 5); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temp file
    if ($head !== '%PDF-') {
        return new \WP_Error('document', 'Bitte eine PDF-Datei hochladen.');
    }
    return $file['tmp_name'];
}

add_action('admin_post_et_document_save', function () {
    if (!document_editor()) {
        wp_die('Keine Berechtigung.', '', ['response' => 403]);
    }
    check_admin_referer('et_document_save');
    $doc = absint(post_text('doc', '0', 12));
    $before = $doc ? document_item($doc) : null;
    if ($doc && !$before) {
        wp_die('Dieses Dokument gibt es nicht.', '', ['response' => 404]);
    }
    $kind = post_choice('kind', array_keys(DOCUMENT_KINDS));
    $title = trim(post_text('title', '', 200));
    $date = post_text('date', '', 10);
    $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, wp_timezone());
    if ($kind === '') {
        document_fail('Bitte die Art des Dokuments wählen.', $doc);
    }
    if (
        !$d ||
        $d->format('Y-m-d') !== $date ||
        $date < '1990-01-01' ||
        $date > wp_date('Y-m-d', strtotime('+1 year'))
    ) {
        document_fail('Bitte ein gültiges Datum angeben.', $doc);
    }
    if ($title === '') {
        document_fail('Bitte einen Titel angeben.', $doc);
    }
    $tmp = document_upload('pdf');
    if (is_wp_error($tmp)) {
        document_fail($tmp->get_error_message(), $doc);
    }
    if ($tmp === '' && !$before) {
        document_fail('Bitte eine PDF-Datei auswählen.', $doc);
    }
    $file = $before['file'] ?? '';
    $size = $before['size'] ?? 0;
    if ($tmp !== '') {
        $file = wp_generate_password(32, false) . '.pdf';
        if (!move_uploaded_file($tmp, documents_dir() . '/' . $file)) {
            document_fail('Die Datei konnte nicht gespeichert werden. Bitte noch einmal versuchen.', $doc);
        }
        $size = (int) filesize(documents_dir() . '/' . $file);
    }
    $id = wp_insert_post(
        [
            'ID' => $doc,
            'post_type' => 'et_document',
            'post_status' => 'publish',
            'post_title' => $title,
            'post_author' => $before ? $before['by'] : get_current_user_id()
        ],
        true
    );
    if (is_wp_error($id)) {
        if ($tmp !== '') {
            wp_delete_file(documents_dir() . '/' . $file);
        }
        document_fail('Das Dokument konnte nicht gespeichert werden.', $doc);
    }
    update_post_meta($id, 'et_doc_kind', $kind);
    update_post_meta($id, 'et_doc_date', $date);
    update_post_meta($id, 'et_doc_file', $file);
    update_post_meta($id, 'et_doc_size', $size);
    if ($before && $before['file'] !== $file) {
        $old = document_path($before);
        if ($old !== '') {
            wp_delete_file($old);
        }
    }
    $summary = fn($i) => DOCUMENT_KINDS[$i['kind']] . ' · ' . $i['date'] . ' · ' . $i['title'];
    log_change(
        0,
        'document',
        $before ? $summary($before) : null,
        $summary(['kind' => $kind, 'date' => $date, 'title' => $title]),
        $before ? ($tmp !== '' ? 'Dokument ersetzt' : 'Dokument geändert') : 'Dokument hinzugefügt'
    );
    delete_transient('et_doc_form_' . get_current_user_id());
    wp_safe_redirect(
        portal_url('documents-edit', ['dokument' => $before ? 'changed' : 'added', 'doc' => $id])
    );
    exit();
});

add_action('admin_post_et_document_delete', function () {
    if (!document_editor()) {
        wp_die('Keine Berechtigung.', '', ['response' => 403]);
    }
    check_admin_referer('et_document_delete');
    $item = document_item(absint(post_text('doc', '0', 12)));
    if (!$item) {
        wp_die('Dieses Dokument gibt es nicht.', '', ['response' => 404]);
    }
    $path = document_path($item);
    if ($path !== '') {
        wp_delete_file($path);
    }
    wp_delete_post($item['id'], true);
    log_change(
        0,
        'document',
        DOCUMENT_KINDS[$item['kind']] . ' · ' . $item['date'] . ' · ' . $item['title'],
        null,
        'Dokument entfernt'
    );
    wp_safe_redirect(portal_url('documents-edit', ['dokument' => 'removed']));
    exit();
});

/* ---------- Views ---------- */

function document_link($item, $meta, $class = '') {
    return '<a class="service-link doc-link' .
        ($class !== '' ? ' ' . esc_attr($class) : '') .
        '" href="' .
        esc_url(document_url($item)) .
        '"><span class="doc-badge" aria-hidden="true">PDF</span><span><strong>' .
        esc_html($item['title']) .
        '</strong><small>' .
        esc_html($meta) .
        '</small></span><span aria-hidden="true">→</span></a>';
}

function document_meta($item) {
    return implode(
        ' · ',
        array_filter([document_date_text($item['date']), 'PDF, ' . size_format($item['size'], 1)])
    );
}

/** Service → Dokumente (all members). */
function render_documents() {
    echo '<a class="text-link service-back" href="' .
        esc_url(portal_url('service')) .
        '">← Service</a>' .
        page_head('Dokumente', 'Satzung, Protokolle und Unterlagen für Mitglieder.');
    if (view_can_edit_infos()) {
        echo '<p><a class="text-link" href="' .
            esc_url(portal_url('documents-edit')) .
            '">Dokumente pflegen →</a></p>';
    }
    $items = document_items();
    if (!$items) {
        echo '<p class="portal-empty">Noch keine Dokumente hinterlegt. Sobald der Vorstand Unterlagen bereitstellt, findest du sie hier.</p>';
        return;
    }
    $by_kind = ['satzung' => [], 'protokoll' => [], 'weitere' => []];
    foreach ($items as $item) {
        $by_kind[$item['kind']][] = $item;
    }
    if ($by_kind['satzung']) {
        $current = array_shift($by_kind['satzung']);
        echo '<section class="portal-section"><h2>Satzung</h2>' .
            document_link(
                $current,
                'Gültige Fassung vom ' .
                    document_date_text($current['date']) .
                    ' · PDF, ' .
                    size_format($current['size'], 1),
                'doc-satzung'
            );
        if ($by_kind['satzung']) {
            echo '<details class="doc-older"><summary>Frühere Fassungen (' .
                count($by_kind['satzung']) .
                ')</summary><ul>';
            foreach ($by_kind['satzung'] as $old) {
                echo '<li><a href="' .
                    esc_url(document_url($old)) .
                    '">Fassung vom ' .
                    esc_html(document_date_text($old['date'])) .
                    '</a></li>';
            }
            echo '</ul></details>';
        }
        echo '</section>';
    }
    foreach (['protokoll' => 'Protokolle', 'weitere' => 'Weitere Unterlagen'] as $kind => $heading) {
        if (!$by_kind[$kind]) {
            continue;
        }
        echo '<section class="portal-section"><h2>' . esc_html($heading) . '</h2>';
        foreach ($by_kind[$kind] as $item) {
            echo document_link($item, document_meta($item));
        }
        echo '</section>';
    }
    echo '<p class="doc-lock"><span aria-hidden="true">🔒</span><span>Die Dateien öffnen sich nur für angemeldete Mitglieder. Fragen zu den Unterlagen? <a href="' .
        esc_url(portal_url('service', ['service' => 'contact'])) .
        '">Vorstand kontaktieren</a></span></p>';
}

/** Redaktion → Dokumente pflegen. */
function render_documents_edit() {
    if (!view_can_edit_infos()) {
        echo '<div class="portal-empty"><h1>Kein Zugriff</h1><p>Dieser Bereich ist für deine Rolle nicht freigeschaltet.</p></div>';
        return;
    }
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only: ids and keys of fixed lists
    $doc = isset($_GET['doc']) && is_scalar($_GET['doc']) ? absint($_GET['doc']) : 0;
    $remove = isset($_GET['remove']) && is_scalar($_GET['remove']) ? absint($_GET['remove']) : 0;
    $notice =
        isset($_GET['dokument']) && is_scalar($_GET['dokument'])
            ? sanitize_key(wp_unslash($_GET['dokument']))
            : '';
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    echo '<a class="text-link service-back" href="' .
        esc_url(portal_url('editorial')) .
        '">← Redaktion</a>' .
        page_head(
            'Dokumente pflegen',
            'Satzung, Protokolle und Unterlagen für alle Mitglieder bereitstellen.'
        );

    $saved = $doc ? document_item($doc) : null;
    $notices = [
        'added' => $saved ? '„' . $saved['title'] . '“ ist jetzt für Mitglieder sichtbar.' : '',
        'changed' => $saved ? '„' . $saved['title'] . '“ ist gespeichert.' : '',
        'removed' => 'Das Dokument ist entfernt.'
    ];
    if (($notices[$notice] ?? '') !== '') {
        echo '<p role="status" class="portal-success" tabindex="-1">' . esc_html($notices[$notice]) . '</p>';
        $doc = 0; // after saving the form is empty again
    }

    $removing = $remove ? document_item($remove) : null;
    if ($removing) {
        echo '<section class="portal-section doc-confirm" role="alert" tabindex="-1"><h2>„' .
            esc_html($removing['title']) .
            '“ entfernen?</h2><p>Das Dokument ist danach für Mitglieder nicht mehr sichtbar und wird gelöscht. Das lässt sich nicht rückgängig machen.</p><form method="post" action="' .
            esc_url(admin_url('admin-post.php')) .
            '"><input type="hidden" name="action" value="et_document_delete"><input type="hidden" name="doc" value="' .
            (int) $removing['id'] .
            '">' .
            wp_nonce_field('et_document_delete', '_wpnonce', true, false) . // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress core builds the hidden nonce field
            '<div class="doc-actions"><button class="button solid">Ja, entfernen</button><a class="button" href="' .
            esc_url(portal_url('documents-edit')) .
            '">Abbrechen</a></div></form></section>';
    }

    $editing = $doc ? document_item($doc) : null;
    $form = get_transient('et_doc_form_' . get_current_user_id());
    delete_transient('et_doc_form_' . get_current_user_id());
    $values = is_array($form) ? $form['values'] : [];
    $value = fn($key, $default) => $values[$key] ?? $default;
    $kind = $value('kind', $editing['kind'] ?? 'protokoll');
    echo '<section class="portal-section" id="dokument-formular"><h2>' .
        ($editing ? 'Dokument ändern' : 'Dokument hinzufügen') .
        '</h2>';
    if (is_array($form) && ($form['error'] ?? '') !== '') {
        echo '<div class="form-error" role="alert" tabindex="-1"><p>' .
            esc_html($form['error']) .
            '</p></div>';
    }
    echo '<form class="et-form" method="post" enctype="multipart/form-data" action="' .
        esc_url(admin_url('admin-post.php')) .
        '"><input type="hidden" name="action" value="et_document_save"><input type="hidden" name="doc" value="' .
        (int) ($editing['id'] ?? 0) .
        '">' .
        wp_nonce_field('et_document_save', '_wpnonce', true, false) . // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress core builds the hidden nonce field
        '<div class="form-grid doc-form-row"><label>Art<select name="kind" required>';
    foreach (DOCUMENT_KINDS as $key => $label) {
        echo '<option value="' .
            esc_attr($key) .
            '"' .
            selected($kind, $key, false) .
            '>' .
            esc_html($label) .
            '</option>';
    }
    echo '</select></label><label>Datum<input type="date" name="date" required value="' .
        esc_attr($value('date', $editing['date'] ?? '')) .
        '"></label></div><label>Titel<input type="text" name="title" maxlength="200" required value="' .
        esc_attr($value('title', $editing['title'] ?? '')) .
        '" placeholder="Zum Beispiel: Protokoll der Mitgliederversammlung ' .
        esc_attr(wp_date('Y')) .
        '"></label><label>' .
        ($editing ? 'Neue PDF-Datei (nur wenn du die Datei ersetzen willst)' : 'PDF-Datei') .
        '<input type="file" name="pdf" accept="application/pdf,.pdf"' .
        ($editing ? '' : ' required') .
        '></label><p class="form-note">Nur PDF, höchstens 10 MB. Das Dokument ist sofort für alle angemeldeten Mitglieder sichtbar. Bei der Satzung gilt die Fassung mit dem neuesten Datum. Sie steht auch öffentlich auf der Website, ältere Fassungen erscheinen für Mitglieder unter „Frühere Fassungen“.</p><div class="doc-actions"><button class="button solid">' .
        ($editing ? 'Änderungen speichern' : 'Hochladen und freigeben') .
        '</button>' .
        ($editing
            ? '<a class="button" href="' . esc_url(portal_url('documents-edit')) . '">Abbrechen</a>'
            : '') .
        '</div></form></section>';

    $items = document_items();
    $current = current_satzung();
    echo '<section class="portal-section"><h2>Hinterlegt (' . count($items) . ')</h2>';
    if (!$items) {
        echo '<p class="portal-empty">Noch keine Dokumente hinterlegt.</p>';
    }
    foreach ($items as $item) {
        $label = DOCUMENT_KINDS[$item['kind']];
        if ($item['kind'] === 'satzung') {
            $label = $current && $current['id'] === $item['id'] ? 'Satzung, gültig' : 'Satzung, früher';
        }
        $author = get_userdata($item['by']);
        echo '<div class="doc-row"><div><small>' .
            esc_html(
                implode(
                    ' · ',
                    array_filter([
                        document_date_text($item['date']),
                        size_format($item['size'], 1),
                        $author ? 'hochgeladen von ' . $author->display_name : ''
                    ])
                )
            ) .
            '</small><h3><a href="' .
            esc_url(document_url($item)) .
            '">' .
            esc_html($item['title']) .
            '</a></h3></div><span class="doc-kind">' .
            esc_html($label) .
            '</span><span class="doc-actions"><a class="text-link" href="' .
            esc_url(portal_url('documents-edit', ['doc' => $item['id']]) . '#dokument-formular') .
            '">Ändern</a><a class="text-link" href="' .
            esc_url(portal_url('documents-edit', ['remove' => $item['id']])) .
            '">Entfernen</a></span></div>';
    }
    echo '</section>';
}
