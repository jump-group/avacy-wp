<?php
// Test unitari di «Collega ai webhook»: il piano letto dalla validazione della chiave, senza WordPress.
// Lancio: php services/wp-plugin/tests/unit/saas-features.test.php (esce con 1 se un controllo fallisce).

namespace {
    define('ABSPATH', __DIR__);
    define('AVACY_API_URL', 'https://api.test');
    $GLOBALS['t'] = ['options' => [], 'response' => null, 'urls' => []];
    function t_reset(array $options = [], $response = null) : void {
        $GLOBALS['t'] = ['options' => $options, 'response' => $response, 'urls' => []];
    }
    function __($text, $domain = null) { return $text; }
    function esc_attr($text) { return $text; }
    function get_option($name, $default = false) { return $GLOBALS['t']['options'][$name] ?? $default; }
    function update_option($name, $value) { $GLOBALS['t']['options'][$name] = $value; return true; }
    function delete_option($name) { unset($GLOBALS['t']['options'][$name]); return true; }
    class WP_Error {}
    function is_wp_error($thing) { return $thing instanceof WP_Error; }
    function wp_remote_get($url) { $GLOBALS['t']['urls'][] = $url; return $GLOBALS['t']['response']; }
    function wp_remote_retrieve_response_code($r) { return $r['code']; }
    function wp_remote_retrieve_body($r) { return $r['body']; }
    // per formsNotice
    $GLOBALS['screen'] = 'toplevel_page_avacy-plugin-settings';
    function get_current_screen() { return (object) ['id' => $GLOBALS['screen']]; }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
    function esc_html__($text, $domain = null) { return esc_html($text); }
    function esc_url($v) { return (string) $v; }
    require __DIR__ . '/../../src/Interfaces/Form.php';
    require __DIR__ . '/../../src/FormSubmission.php';
    require __DIR__ . '/../../src/Hosts.php';
    require __DIR__ . '/../../src/Form.php';
    require __DIR__ . '/../../src/ConsentFeatures.php';
    require __DIR__ . '/../../src/SendFormsToConsentSolution.php';
    require __DIR__ . '/../../src/SaasFeatures.php';
    require __DIR__ . '/../../src/PluginVersion.php';
    require __DIR__ . '/../../src/Integrations/ElementorForms.php';
    require __DIR__ . '/../../src/AddAdminInterface.php';
}

namespace Jumpgroup\Avacy\Tests {
    use Jumpgroup\Avacy\AddAdminInterface as A;
    use Jumpgroup\Avacy\SaasFeatures as F;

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
    function reply(int $code, $body) : array {
        return ['code' => $code, 'body' => is_string($body) ? $body : json_encode($body)];
    }
    const SAVED = ['avacy_tenant' => 'team', 'avacy_webspace_key' => 'team|ws', 'avacy_api_token' => '1|abc'];

    // --- store: cosa si ricorda di una risposta ---
    t_reset();
    F::store(200, ['message' => 'valid_token', 'features' => ['consent_archive' => true, 'webhooks' => false]]);
    check('200 con features: archivio', F::consentArchive(), true);
    check('200 con features: webhook', F::webhooks(), false);

    // retrocompatibilita': il SaaS di oggi non manda features
    t_reset([F::OPTION => ['consent_archive' => false, 'webhooks' => false]]);
    F::store(200, ['message' => 'valid_token']);
    check('200 senza features: archivio non so', F::consentArchive(), null);
    check('200 senza features: webhook non so', F::webhooks(), null);
    check('200 senza features: opzione tolta', array_key_exists(F::OPTION, $GLOBALS['t']['options']), false);

    t_reset([F::OPTION => ['consent_archive' => false, 'webhooks' => true]]);
    F::store(503, ['message' => 'tenant_database_missing', 'features' => ['consent_archive' => false]]);
    check('errore: non so, anche con features nel corpo', F::consentArchive(), null);

    t_reset();
    F::store(200, null);
    check('200 non JSON: non so', F::webhooks(), null);

    t_reset();
    F::store(200, ['features' => ['consent_archive' => 'false', 'webhooks' => 0]]);
    check('valori non booleani: archivio non so', F::consentArchive(), null);
    check('valori non booleani: webhook non so', F::webhooks(), null);

    t_reset();
    F::store(200, ['features' => ['webhooks' => true]]);
    check('solo webhook: archivio non so', F::consentArchive(), null);
    check('solo webhook: webhook si', F::webhooks(), true);

    t_reset([F::OPTION => 'rotto']);
    check('opzione rovinata: non so', F::webhooks(), null);

    // --- checkConsentSolutionToken: la validazione aggiorna l'opzione a ogni chiamata ---
    t_reset(SAVED, reply(200, ['message' => 'valid_token', 'features' => ['consent_archive' => true, 'webhooks' => true]]));
    $result = A::checkConsentSolutionToken('1|abc');
    check('chiave gia\' salvata: nessun avviso, come prima', $result, []);
    check('chiave gia\' salvata: webhook letti', F::webhooks(), true);
    check('la rotta e\' quella con la chiave', $GLOBALS['t']['urls'], ['https://api.test/wp/validate/team/ws/1|abc']);

    t_reset(SAVED + [F::OPTION => ['consent_archive' => true, 'webhooks' => true]], reply(200, ['message' => 'valid_token']));
    $result = A::checkConsentSolutionToken('1|abc');
    check('SaaS di oggi: nessun avviso', $result, []);
    check('SaaS di oggi: webhook non so', F::webhooks(), null);
    check('SaaS di oggi: archivio non so', F::consentArchive(), null);

    t_reset(SAVED + [F::OPTION => ['consent_archive' => true, 'webhooks' => true]], reply(404, ['message' => 'token_not_found_or_expired', 'error' => 'token_not_found_or_expired']));
    $result = A::checkConsentSolutionToken('1|abc');
    check('chiave rifiutata: stesso esito di prima', $result['error'], 'token_not_found_or_expired');
    check('chiave rifiutata: non so', F::webhooks(), null);

    t_reset(SAVED + [F::OPTION => ['consent_archive' => false]], new \WP_Error());
    $result = A::checkConsentSolutionToken('1|abc');
    check('SaaS irraggiungibile: stesso esito di prima', $result['status'], 0);
    check('SaaS irraggiungibile: non so', F::consentArchive(), null);

    t_reset(SAVED + [F::OPTION => ['consent_archive' => false]]);
    $result = A::checkConsentSolutionToken('');
    check('chiave tolta: avviso come prima', $result['notice'][1], 'remove_token');
    check('chiave tolta: non so', F::consentArchive(), null);

    t_reset(['avacy_tenant' => 'team', 'avacy_webspace_key' => 'team|ws', 'avacy_api_token' => ''], reply(200, ['message' => 'valid_token', 'features' => ['consent_archive' => false, 'webhooks' => false]]));
    $result = A::checkConsentSolutionToken('2|new');
    check('chiave nuova: salvata come prima', $GLOBALS['t']['options']['avacy_api_token'], '2|new');
    check('chiave nuova: archivio letto', F::consentArchive(), false);

    // --- avviso «archivio non incluso nel piano», solo nella pagina Avacy ---
    $p = new \ReflectionProperty(A::class, 'detectedForms');
    $p->setAccessible(true);
    $p->setValue(null, []);
    $notice = function (array $options, string $screen = 'toplevel_page_avacy-plugin-settings') : string {
        t_reset($options);
        $GLOBALS['screen'] = $screen;
        ob_start();
        A::formsNotice();
        return ob_get_clean();
    };
    $text = 'Avacy: the consent archive is not included in your plan. Form consents are not saved.';
    $html = $notice(SAVED + [F::OPTION => ['consent_archive' => false, 'webhooks' => false]]);
    check('archivio fuori piano: avviso rosso', [strpos($html, 'notice-error') !== false, strpos($html, $text) !== false], [true, true]);
    check('archivio nel piano: nessun avviso', $notice(SAVED + [F::OPTION => ['consent_archive' => true, 'webhooks' => false]]), '');
    check('non so (SaaS di oggi): nessun avviso', $notice(SAVED), '');
    check('solo webhook noti: nessun avviso', $notice(SAVED + [F::OPTION => ['webhooks' => false]]), '');
    check('altra pagina admin: nessun avviso', $notice(SAVED + [F::OPTION => ['consent_archive' => false]], 'dashboard'), '');
    check('senza chiave: nessun avviso', $notice(['avacy_api_token' => ''] + [F::OPTION => ['consent_archive' => false]]), '');
    // l'avviso non cambia nulla: nessuna opzione scritta
    t_reset(SAVED + [F::OPTION => ['consent_archive' => false]]);
    $before = $GLOBALS['t']['options'];
    ob_start(); A::formsNotice(); ob_end_clean();
    check('avviso: nessuna opzione cambiata', $GLOBALS['t']['options'], $before);

    echo $failures === 0 ? "✔ saas-features: $count controlli\n" : "✘ saas-features: $failures su $count controlli falliti\n";
    exit($failures === 0 ? 0 : 1);
}
