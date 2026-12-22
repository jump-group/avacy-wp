<?php
// Test unitari del salvataggio della tabella dei form in un solo campo JSON (max_input_vars), senza WordPress.
// Lancio: php services/wp-plugin/tests/unit/forms-payload.test.php (esce con 1 se un controllo fallisce).

namespace {
    define('ABSPATH', __DIR__);
    $GLOBALS['t'] = ['options' => [], 'writes' => [], 'errors' => []];
    function t_reset(array $options = []) : void {
        $GLOBALS['t'] = ['options' => $options, 'writes' => [], 'errors' => []];
    }
    function __($text, $domain = null) { return $text; }
    function get_option($name, $default = false) { return $GLOBALS['t']['options'][$name] ?? $default; }
    function update_option($name, $value) { $GLOBALS['t']['options'][$name] = $value; $GLOBALS['t']['writes'][] = $name; return true; }
    function add_settings_error($setting, $code, $message, $type = 'error') { $GLOBALS['t']['errors'][] = $code; }
    // come in WordPress: un array non e' testo
    function sanitize_text_field($str) { return (is_array($str) || is_object($str)) ? '' : trim(strip_tags((string) $str)); }
    function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
    function wp_slash($value) { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value); }
    function current_user_can($cap) { return true; }
    function wp_verify_nonce($nonce, $action) { return $nonce === 'nonce-ok' ? 1 : false; }
    require __DIR__ . '/../../src/Form.php';
    require __DIR__ . '/../../src/ConsentFeatures.php';
    require __DIR__ . '/../../src/SendFormsToConsentSolution.php';
    require __DIR__ . '/../../src/AddAdminInterface.php';
}

namespace Jumpgroup\Avacy\Tests {
    use Jumpgroup\Avacy\AddAdminInterface as A;
    use Jumpgroup\Avacy\ConsentFeatures as CF;
    use Jumpgroup\Avacy\Form;
    use Jumpgroup\Avacy\SendFormsToConsentSolution as S;

    $failures = 0;
    $count = 0;
    function check(string $name, $got, $want) : void {
        global $failures, $count;
        $count++;
        if ($got !== $want) {
            $failures++;
            echo "✘ $name\n  atteso:   " . json_encode($want) . "\n  ottenuto: " . json_encode($got) . "\n";
        }
    }

    // come PHP e WordPress riempiono $_REQUEST da un corpo POST (senza limite di variabili)
    function phpRequest(array $pairs) : array {
        $body = implode('&', array_map(function($p) { return rawurlencode($p[0]) . '=' . rawurlencode($p[1]); }, $pairs));
        parse_str($body, $out);
        return wp_slash($out);
    }
    // il campo come lo manda il browser, con gli slash che WordPress aggiunge a $_POST
    function payloadPost(array $pairs) : array {
        return [A::FORMS_PAYLOAD_FIELD => wp_slash(json_encode(['v' => 1, 'fields' => $pairs]))];
    }
    function form(string $type, $id, array $fieldNames, array $boxes = []) : Form {
        return new Form($id, $type, array_map(function($n) { return ['name' => $n, 'type' => 'text']; }, $fieldNames), $boxes);
    }
    // le coppie che il browser manda per un form, nell'ordine della pagina
    function formPairs(Form $form, bool $on, string $identifier, array $ticked, array $features = []) : array {
        $pairs = [];
        if ($on) $pairs[] = [S::enabledOptionName($form->getType(), $form->getId()), 'on'];
        $pairs[] = [S::identifierOptionName($form->getType(), $form->getId()), $identifier];
        foreach ($form->getFields() as $field) {
            if (in_array($field['name'], $ticked, true)) {
                $pairs[] = ['avacy_form_field_' . $field['type'] . '_' . $form->getId() . '_' . str_replace(' ', '_', $field['name']), 'on'];
            }
        }
        foreach (CF::active() as $feature) {
            $pairs[] = [CF::optionName($form->getType(), $form->getId(), $feature['key']), $features[$feature['key']] ?? CF::defaultChoice($feature)];
        }
        return $pairs;
    }
    function setForms(array $forms) : void {
        $p = new \ReflectionProperty(A::class, 'detectedForms');
        $p->setAccessible(true);
        $p->setValue(null, $forms);
    }
    function setFormsNotSaved(bool $value) : void {
        $p = new \ReflectionProperty(A::class, 'formsNotSaved');
        $p->setAccessible(true);
        $p->setValue(null, $value);
    }
    // saveFields() con un POST costruito: $_REQUEST = $_POST, come admin-post.php.
    // Torna gli avvisi che AvacyAdminSave mostrerebbe con banner e blocco salvati.
    function runSaveFields(array $post) : array {
        setFormsNotSaved(false);
        $_POST = $post;
        $_REQUEST = $post;
        A::saveFields();
        return array_column(A::saveNotices(true), 3, 1);
    }
    function base() : array {
        return ['option_page' => 'avacy-plugin-settings-group', '_wpnonce' => 'nonce-ok', A::FORMS_TABLE_FIELD => '1'];
    }

    // 1. Lo spacchettamento da' lo stesso array del parser di PHP: nomi con spazi e punti, valori con apici, barre, &, =, accenti
    $pairs = [
        ['avacy_html_forms_46_radio_enabled', 'on'],
        ['avacy_html_forms_46_form_user_identifier', 'Indirizzo email'],
        ['avacy_form_field_text_46_Nome e cognome', 'on'],
        ['avacy_form_field_text_46_e.mail', 'on'],
        ['avacy_wpforms_31_form_user_identifier', "l'utente \"vero\" \\ a&b=c àè"],
        ['avacy_contact_form_7_5_consent_feature_newsletter', 'field:Iscriviti alla newsletter'],
        ['avacy_contact_form_7_5_consent_feature_newsletter', 'field:ultimo vince'],
        ['avacy_form_field_checkbox_5_scelte[]', 'on'],
    ];
    check('spacchettamento = parser di PHP', A::formsTableRequest(payloadPost($pairs)), phpRequest($pairs));
    check('pacchetto vuoto di campi', A::formsTableRequest(payloadPost([])), []);

    // 2. Pacchetto assente o rovinato: null, cioe' la tabella non si salva
    $json = json_encode(['v' => 1, 'fields' => $pairs]);
    $bad = [
        'assente' => [],
        'vuoto' => [A::FORMS_PAYLOAD_FIELD => ''],
        'array' => [A::FORMS_PAYLOAD_FIELD => ['x']],
        'non JSON' => [A::FORMS_PAYLOAD_FIELD => 'avacy=on'],
        'troncato' => [A::FORMS_PAYLOAD_FIELD => substr($json, 0, (int) (strlen($json) / 2))],
        'senza versione' => [A::FORMS_PAYLOAD_FIELD => json_encode(['fields' => $pairs])],
        'versione diversa' => [A::FORMS_PAYLOAD_FIELD => json_encode(['v' => 2, 'fields' => $pairs])],
        'fields non lista' => [A::FORMS_PAYLOAD_FIELD => json_encode(['v' => 1, 'fields' => 'x'])],
        'coppia di tre' => [A::FORMS_PAYLOAD_FIELD => json_encode(['v' => 1, 'fields' => [['a', 'b', 'c']]])],
        'valore numero' => [A::FORMS_PAYLOAD_FIELD => json_encode(['v' => 1, 'fields' => [['a', 1]]])],
        'valore array' => [A::FORMS_PAYLOAD_FIELD => json_encode(['v' => 1, 'fields' => [['a', ['on']]]])],
        'nome null' => [A::FORMS_PAYLOAD_FIELD => json_encode(['v' => 1, 'fields' => [[null, 'on']]])],
        'coppia con chiavi' => [A::FORMS_PAYLOAD_FIELD => json_encode(['v' => 1, 'fields' => [['name' => 'a', 'value' => 'on']]])],
    ];
    foreach ($bad as $label => $post) {
        check("pacchetto $label", A::formsTableRequest($post), null);
    }

    // 3. Parita': salvare dal pacchetto = salvare dal $_REQUEST completo di oggi
    $html = form('HTML Forms', 46, ['email', 'Nome e cognome'], [['name' => 'privacy', 'required' => true]]);
    $cf7 = form('Contact Form 7', 5, ['your-email', 'your-name'], [['name' => 'news', 'required' => false]]);
    $el = form('Elementor Forms', '52_d4d4d4d', ['email', 'name']);
    $forms = [$html, $cf7, $el];
    $saved = [
        S::enabledOptionName('HTML Forms', 46) => 'on',
        S::identifierOptionName('HTML Forms', 46) => 'email',
        'avacy_form_field_text_46_email' => 'on',
        S::enabledOptionName('Elementor Forms', '52_d4d4d4d') => 'on',
        S::identifierOptionName('Elementor Forms', '52_d4d4d4d') => 'email',
        'avacy_form_field_text_52_d4d4d4d_email' => 'on',
    ];
    $all = array_merge(
        formPairs($html, true, 'email', ['email', 'Nome e cognome'], ['privacy_policy' => 'field:privacy']),
        formPairs($cf7, false, '', []),
        formPairs($el, true, 'email', ['email'], ['newsletter' => 'none'])
    );
    t_reset($saved);
    A::saveForms($forms, phpRequest($all));
    $fromRequest = $GLOBALS['t'];
    t_reset($saved);
    A::saveForms($forms, A::formsTableRequest(payloadPost($all)));
    check('parita\' opzioni', $GLOBALS['t']['options'], $fromRequest['options']);
    check('parita\' scritture', $GLOBALS['t']['writes'], $fromRequest['writes']);
    check('parita\' avvisi', $GLOBALS['t']['errors'], $fromRequest['errors']);
    check('campo con spazi salvato', $GLOBALS['t']['options']['avacy_form_field_text_46_Nome_e_cognome'] ?? null, 'on');
    check('HTML Forms resta acceso', $GLOBALS['t']['options'][S::enabledOptionName('HTML Forms', 46)], 'on');
    check('CF7 resta spento', $GLOBALS['t']['options'][S::enabledOptionName('Contact Form 7', 5)], 'off');
    check('caratteristica scelta', $GLOBALS['t']['options'][CF::optionName('HTML Forms', 46, 'privacy_policy')], 'field:privacy');

    // 4. Un form che non era nella pagina (nato dopo l'apertura) resta com'era
    t_reset($saved);
    A::saveForms($forms, A::formsTableRequest(payloadPost(formPairs($cf7, false, '', []))));
    check('form assente: nessuna scrittura sui suoi nomi', array_values(array_filter($GLOBALS['t']['writes'], function($w) {
        return strpos($w, '_46_') !== false || strpos($w, '52_d4d4d4d') !== false;
    })), []);
    check('form assente: resta acceso', $GLOBALS['t']['options'][S::enabledOptionName('HTML Forms', 46)], 'on');

    // 5. Rete di sicurezza in saveFields(): pacchetto assente o rovinato, nessun form toccato e un avviso
    setForms($forms);
    t_reset($saved);
    $notices = runSaveFields(base());
    check('senza pacchetto: nessuna scrittura', $GLOBALS['t']['writes'], []);
    check('senza pacchetto: un solo avviso rosso, niente verde', $notices, ['forms_not_saved' => 'danger']);

    t_reset($saved);
    $notices = runSaveFields(base() + [A::FORMS_PAYLOAD_FIELD => '{"v":1,"fields":[["avacy_']);
    check('pacchetto rovinato: nessuna scrittura', $GLOBALS['t']['writes'], []);
    check('pacchetto rovinato: un solo avviso rosso', $notices, ['forms_not_saved' => 'danger']);

    // il caso del bug: script vecchio (niente pacchetto), 1200 variabili e PHP che tiene le prime 1000
    $many = [];
    for ($i = 1; $i <= 100; $i++) {
        $many[] = form('Elementor Forms', 'x_' . $i, ['email', 'name']);
    }
    $bigForms = array_merge($many, $forms);
    setForms($bigForms);
    $browser = [];
    foreach ($many as $f) {
        $browser = array_merge($browser, formPairs($f, false, '', []));
    }
    $browser = array_merge($browser, $all);
    $truncated = array_slice($browser, 0, 1000 - count(base()));
    t_reset($saved);
    $notices = runSaveFields(base() + phpRequest($truncated));
    check('POST troncato senza pacchetto: nessuna scrittura', $GLOBALS['t']['writes'], []);
    check('POST troncato senza pacchetto: un solo avviso rosso', $notices, ['forms_not_saved' => 'danger']);

    // lo stesso salvataggio col pacchetto: tutto come il $_REQUEST completo, anche i form in fondo
    t_reset($saved);
    A::saveForms($bigForms, phpRequest($browser));
    $fullRequest = $GLOBALS['t']['options'];
    t_reset($saved);
    $notices = runSaveFields(base() + payloadPost($browser));
    check('col pacchetto: come il POST completo', $GLOBALS['t']['options'], $fullRequest);
    check('col pacchetto: HTML Forms in fondo resta acceso', $GLOBALS['t']['options'][S::enabledOptionName('HTML Forms', 46)], 'on');
    check('col pacchetto: nessun avviso dei form', $GLOBALS['t']['errors'], []);
    check('col pacchetto: solo il verde', $notices, ['settings_saved' => 'success']);

    // campi singoli rimasti nel POST insieme al pacchetto: contano solo i valori del pacchetto
    t_reset($saved);
    $leftover = phpRequest([[S::enabledOptionName('HTML Forms', 46), 'off-dal-post']]);
    runSaveFields(base() + $leftover + payloadPost($all));
    check('campi singoli ignorati', $GLOBALS['t']['options'][S::enabledOptionName('HTML Forms', 46)], 'on');

    // 6. Senza nonce valido o senza tabella nella pagina non si fa niente, neanche l'avviso
    t_reset($saved);
    $notices = runSaveFields(['_wpnonce' => 'sbagliato'] + base() + payloadPost($all));
    check('nonce sbagliato', [$GLOBALS['t']['writes'], $GLOBALS['t']['errors'], $notices], [[], [], ['settings_saved' => 'success']]);
    t_reset($saved);
    $noTable = base();
    unset($noTable[A::FORMS_TABLE_FIELD]);
    $notices = runSaveFields($noTable);
    check('tabella non nella pagina', [$GLOBALS['t']['writes'], $GLOBALS['t']['errors'], $notices], [[], [], ['settings_saved' => 'success']]);

    // 7. Gli avvisi di AvacyAdminSave: mai il verde insieme al rosso dei form
    $texts = function(bool $saved) { return array_map(function($n) { return [$n[1], $n[3], $n[2]]; }, A::saveNotices($saved)); };
    setFormsNotSaved(false);
    check('normale, salvato: solo il verde', $texts(true), [['settings_saved', 'success', 'The changes have been saved successfully.']]);
    check('normale, rilievo del SaaS: nessun avviso di esito', $texts(false), []);
    setFormsNotSaved(true);
    check('form non salvati, resto salvato: un rosso che dice tutte e due le cose', $texts(true), [['forms_not_saved', 'danger',
        'The cookie banner and preemptive block settings were saved. The forms in the Consent Archive tab were not saved, because the page did not send them correctly. Reload the page and try again.']]);
    check('form non salvati, resto non salvato: il rosso dei soli form', $texts(false), [['forms_not_saved', 'danger',
        'The forms in the Consent Archive tab were not saved, because the page did not send them correctly. Reload the page and try again.']]);

    echo $failures === 0 ? "✔ $count controlli\n" : "✘ $failures su $count controlli falliti\n";
    exit($failures === 0 ? 0 : 1);
}
