<?php
// Test unitari di «Collega ai webhook»: regola, salvataggio della spunta e campo nel corpo, senza WordPress.
// Lancio: php services/wp-plugin/tests/unit/webhooks.test.php (esce con 1 se un controllo fallisce).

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
    function sanitize_text_field($str) { return (is_array($str) || is_object($str)) ? '' : trim(strip_tags((string) $str)); }
    function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
    function wp_slash($value) { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value); }
    require __DIR__ . '/../../src/Form.php';
    require __DIR__ . '/../../src/FormSubmission.php';
    require __DIR__ . '/../../src/ConsentFeatures.php';
    require __DIR__ . '/../../src/SendFormsToConsentSolution.php';
    require __DIR__ . '/../../src/SaasFeatures.php';
    require __DIR__ . '/../../src/PluginVersion.php';
    require __DIR__ . '/../../src/AddAdminInterface.php';
}

namespace Jumpgroup\Avacy\Tests {
    use Jumpgroup\Avacy\AddAdminInterface as A;
    use Jumpgroup\Avacy\ConsentFeatures as CF;
    use Jumpgroup\Avacy\Form;
    use Jumpgroup\Avacy\FormSubmission;
    use Jumpgroup\Avacy\SaasFeatures as F;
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
    const T = 'Contact Form 7';
    const WH = 'avacy_contact_form_7_5_webhooks';
    const ON = 'avacy_contact_form_7_5_radio_enabled';
    const IDENT = 'avacy_contact_form_7_5_form_user_identifier';

    // un form CF7 con un campo; la richiesta come la spacchetta formsTableRequest
    function cf7() : Form {
        return new Form('5', T, [['name' => 'email', 'type' => 'wpcf7']]);
    }
    // $editable: il marcatore che la pagina mette quando il piano non esclude i webhook
    function request(bool $on, ?string $webhooks, string $identifier = 'email', bool $editable = true) : array {
        $r = [IDENT => $identifier, 'avacy_form_field_wpcf7_5_email' => 'on'];
        if ($editable) $r[WH . '_editable'] = 'on';
        foreach (CF::active() as $feature) {
            $r[CF::optionName(T, '5', $feature['key'])] = CF::defaultChoice($feature);
        }
        if ($on) $r[ON] = 'on';
        if ($webhooks !== null) $r[WH] = $webhooks;
        return wp_slash($r);
    }
    function saveWith(array $options, array $request) : array {
        t_reset($options);
        A::saveForms([cf7()], $request);
        return $GLOBALS['t']['options'];
    }

    // --- nome e regola ---
    check('nome accanto a _radio_enabled', S::webhooksOptionName(T, 5), WH);
    check('nome Elementor per istanza', S::webhooksOptionName('Elementor Forms', '12_abc1234'), 'avacy_elementor_forms_12_abc1234_webhooks');
    check('nome WooCommerce (id vuoto)', S::webhooksOptionName('WooCommerce Checkout Form', ''), 'avacy_woocommerce_checkout_form__webhooks');
    t_reset([ON => 'on']);
    check('mai salvata: spenta', S::sendsToWebhooks(T, 5), false);
    t_reset([ON => 'on', WH => 'off']);
    check('salvata spenta', S::sendsToWebhooks(T, 5), false);
    t_reset([ON => 'on', WH => 'on']);
    check('accesa con archivio acceso', S::sendsToWebhooks(T, 5), true);
    t_reset([ON => 'off', WH => 'on']);
    check('accesa con archivio spento: non conta', S::sendsToWebhooks(T, 5), false);
    t_reset([WH => 'on']);
    check('accesa senza switch salvato: non conta', S::sendsToWebhooks(T, 5), false);
    t_reset([ON => 'on', WH => 'on', F::OPTION => ['webhooks' => false]]);
    check('piano senza webhook: il campo parte lo stesso, decide il SaaS', S::sendsToWebhooks(T, 5), true);
    t_reset([ON => 'on', WH => '1']);
    check('valore diverso da on: spenta', S::sendsToWebhooks(T, 5), false);

    // --- corpo ---
    $sub = function () { return new FormSubmission('1.2.3.4', 'form', 'accepted', '[]', 'a@b.it', 'plugin', ['privacy_policy'], '"<form>"'); };
    $base = $sub()->getPayload();
    check('senza scelta: corpo di prima', array_key_exists('send_to_webhooks', $base), false);
    check('spenta: corpo di prima', $sub()->setSendToWebhooks(false)->getPayload(), $base);
    check('accesa: solo il campo in piu\'', $sub()->setSendToWebhooks(true)->getPayload(), $base + ['send_to_webhooks' => 1]);
    $rejected = (new FormSubmission('1.2.3.4', 'form', 'accepted', '[]', null, 'plugin', [], '""'))->setSendToWebhooks(true)->getPayload();
    check('accesa e consenso respinto: il campo parte, decide il SaaS', [$rejected['optin'], $rejected['send_to_webhooks']], ['rejected', 1]);
    check('campo prima di uuid', array_slice(array_keys($sub()->setSendToWebhooks(true)->setUuid('u')->getPayload()), -2), ['send_to_webhooks', 'uuid']);

    // --- salvataggio ---
    $o = saveWith([], request(true, 'on'));
    check('archivio acceso e spunta: salvata on', $o[WH] ?? null, 'on');
    $o = saveWith([], request(true, null));
    check('mai collegato e spunta spenta: nessuna opzione', array_key_exists(WH, $o), false);
    $o = saveWith([WH => 'on', ON => 'on'], request(true, null));
    check('collegato e spunta tolta: off', $o[WH], 'off');
    $o = saveWith([WH => 'off', ON => 'on'], request(true, 'on'));
    check('spento e spunta messa: on', $o[WH], 'on');
    // archivio spento: la spunta e' disattivata e non arriva, il valore salvato resta
    $o = saveWith([WH => 'on', ON => 'on'], request(false, null));
    check('archivio spento: la spunta salvata resta', [$o[ON], $o[WH]], ['off', 'on']);
    $o = saveWith([ON => 'on'], request(false, 'on'));
    check('archivio spento e spunta forzata nel POST: non si scrive', array_key_exists(WH, $o), false);
    // piano senza webhook alla pagina: niente marcatore, valore salvato com'era, anche se il POST porta la spunta
    $o = saveWith([WH => 'on', ON => 'on', F::OPTION => ['webhooks' => false]], request(true, null, 'email', false));
    check('piano senza webhook: la spunta salvata resta', $o[WH], 'on');
    $o = saveWith([F::OPTION => ['webhooks' => false]], request(true, 'on', 'email', false));
    check('piano senza webhook e spunta forzata: non si scrive', array_key_exists(WH, $o), false);
    // il piano letto cambia fra la pagina e il salvataggio (altra scheda, SaaS giu'): decide la pagina
    $o = saveWith([WH => 'on', ON => 'on'], request(true, null, 'email', false));
    check('pagina con piano senza webhook, salvataggio a piano non noto: la spunta resta', $o[WH], 'on');
    $o = saveWith([WH => 'on', ON => 'on', F::OPTION => ['webhooks' => true]], request(true, null, 'email', false));
    check('pagina con piano senza webhook, salvataggio a piano con webhook: la spunta resta', $o[WH], 'on');
    $o = saveWith([WH => 'on', ON => 'on', F::OPTION => ['webhooks' => false]], request(true, null));
    check('pagina modificabile, piano tolto prima del salvataggio: vale la scelta della pagina', $o[WH], 'off');
    // pagina modificabile (marcatore), piano diventato non noto prima del salvataggio: decide la pagina
    $o = saveWith([WH => 'on', ON => 'on', F::OPTION => ['consent_archive' => true]], request(true, null));
    check('pagina modificabile, webhook non noti al salvataggio: vale la scelta della pagina', $o[WH], 'off');
    $o = saveWith([F::OPTION => ['webhooks' => true]], request(true, 'on'));
    check('piano con webhook: si salva', $o[WH], 'on');
    $o = saveWith([F::OPTION => ['webhooks' => true]], request(true, 'on', 'email', false));
    check('pacchetto di una pagina vecchia senza marcatore: non si scrive', array_key_exists(WH, $o), false);
    // Save acceso senza identificativo: del form non si salva niente
    $o = saveWith([WH => 'off', ON => 'off'], request(true, 'on', ''));
    check('senza identificativo: spunta non salvata', $o[WH], 'off');
    // form non nella pagina (nato dopo l'apertura): non si tocca
    t_reset([WH => 'on', ON => 'on']);
    A::saveForms([cf7()], wp_slash([ON => 'on']));
    check('form non nella pagina: intatto', [$GLOBALS['t']['options'][WH], in_array(WH, $GLOBALS['t']['writes'], true)], ['on', false]);
    // la spunta non conta come dato da salvare
    $o = saveWith([], request(true, 'on'));
    check('il marcatore non si salva', array_key_exists(WH . '_editable', $o), false);
    check('la spunta non diventa un campo dati', array_values(array_filter(array_keys($o), function ($k) { return strpos($k, 'avacy_form_field_') === 0 && strpos($k, 'webhooks') !== false; })), []);
    // un altro form nello stesso salvataggio non riceve la spunta
    t_reset([]);
    $other = new Form('6', T, [['name' => 'email', 'type' => 'wpcf7']]);
    $r = request(true, 'on');
    $r['avacy_contact_form_7_6_form_user_identifier'] = 'email';
    $r['avacy_contact_form_7_6_radio_enabled'] = 'on';
    $r['avacy_contact_form_7_6_webhooks_editable'] = 'on';
    A::saveForms([cf7(), $other], $r);
    check('altro form: nessuna spunta', array_key_exists('avacy_contact_form_7_6_webhooks', $GLOBALS['t']['options']), false);

    // --- tre stati della spunta ---
    t_reset([F::OPTION => ['consent_archive' => true, 'webhooks' => true]]);
    check('webhooks true: attivabile', F::webhooksCheckbox(), F::CHECKBOX_EDITABLE);
    t_reset([F::OPTION => ['consent_archive' => true, 'webhooks' => false]]);
    check('webhooks false: disattivata con la nota', F::webhooksCheckbox(), F::CHECKBOX_PLAN_OFF);
    t_reset([F::OPTION => ['consent_archive' => true]]);
    check('webhooks assente (interruttore spento): nascosta', F::webhooksCheckbox(), F::CHECKBOX_HIDDEN);
    t_reset([]);
    check('features assente (non so): nascosta', F::webhooksCheckbox(), F::CHECKBOX_HIDDEN);

    // nascosta: la pagina non manda ne' la spunta ne' il marcatore, il valore salvato resta e il campo parte
    $hiddenOn = [WH => 'on', ON => 'on', F::OPTION => ['consent_archive' => true]];
    t_reset($hiddenOn);
    A::saveForms([cf7()], request(true, null, 'email', false));
    check('nascosta: la spunta salvata resta', $GLOBALS['t']['options'][WH], 'on');
    check('nascosta: nessuna scrittura della spunta', in_array(WH, $GLOBALS['t']['writes'], true), false);
    check('nascosta: il form manda ancora send_to_webhooks', S::sendsToWebhooks(T, 5), true);
    $o = saveWith([WH => 'off', ON => 'on'], request(true, null, 'email', false));
    check('nascosta e spenta: resta spenta', $o[WH], 'off');
    $o = saveWith([ON => 'on'], request(true, null, 'email', false));
    check('nascosta e mai salvata: nessuna opzione', array_key_exists(WH, $o), false);
    $o = saveWith([WH => 'on', ON => 'on'], request(false, null, 'email', false));
    check('nascosta con archivio spento: la spunta resta', [$o[ON], $o[WH]], ['off', 'on']);

    // piu' schede: la scheda nascosta salva dopo quella modificabile e non tocca la spunta
    t_reset([ON => 'on', F::OPTION => ['consent_archive' => true, 'webhooks' => true]]);
    A::saveForms([cf7()], request(true, 'on'));
    $GLOBALS['t']['options'][F::OPTION] = ['consent_archive' => true];
    $GLOBALS['t']['writes'] = [];
    A::saveForms([cf7()], request(true, null, 'email', false));
    check('due schede: la nascosta lascia la spunta messa dall\'altra', $GLOBALS['t']['options'][WH], 'on');
    check('due schede: la nascosta non scrive la spunta', in_array(WH, $GLOBALS['t']['writes'], true), false);

    // pacchetto JSON con la sentinella da una pagina con la spunta nascosta: nessun campo, valore intatto
    $fields = [[ON, 'on'], [IDENT, 'email'], ['avacy_form_field_wpcf7_5_email', 'on']];
    foreach (CF::active() as $feature) {
        $fields[] = [CF::optionName(T, '5', $feature['key']), CF::defaultChoice($feature)];
    }
    $post = [A::FORMS_PAYLOAD_FIELD => wp_slash(json_encode(['v' => 1, 'fields' => $fields])), A::POST_END_FIELD => '1'];
    check('pacchetto nascosto: POST completo', A::postIsComplete($post, '', 1000), true);
    $packed = A::formsTableRequest($post);
    check('pacchetto nascosto: nessun campo della spunta', [array_key_exists(WH, $packed), array_key_exists(WH . '_editable', $packed)], [false, false]);
    t_reset($hiddenOn);
    A::saveForms([cf7()], $packed);
    check('pacchetto nascosto: la spunta salvata resta', [$GLOBALS['t']['options'][WH], in_array(WH, $GLOBALS['t']['writes'], true)], ['on', false]);
    check('pacchetto nascosto: il resto del form si salva', $GLOBALS['t']['options'][ON], 'on');

    // il pacchetto JSON della tabella porta la spunta come gli altri campi
    $post = [A::FORMS_PAYLOAD_FIELD => wp_slash(json_encode(['v' => 1, 'fields' => [[ON, 'on'], [IDENT, 'email'], [WH, 'on']]]))];
    check('pacchetto JSON: la spunta arriva', wp_unslash(A::formsTableRequest($post)[WH] ?? null), 'on');

    echo $failures === 0 ? "✔ webhooks: $count controlli\n" : "✘ webhooks: $failures su $count controlli falliti\n";
    exit($failures === 0 ? 0 : 1);
}
