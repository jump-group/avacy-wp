<?php
// Test unitari del checkout classico di WooCommerce (canale, voci, invio al clic, nuovi tentativi), senza WordPress.
// Lancio: php services/wp-plugin/tests/unit/woo.test.php (esce con 1 se un controllo fallisce).

namespace {
    define('ABSPATH', __DIR__);
    $GLOBALS['t'] = [];
    function t_reset() : void {
        $GLOBALS['t'] = [
            'options' => [],
            'actions' => [],        // azioni in corso (doing_action)
            'logged_in' => false,
            'reg_enabled' => true,
            'reg_required' => false,
            'needs_shipping' => true,
            'terms_enabled' => true,
            'fields' => [],         // campi del checkout per gruppo
            'responses' => [],      // risposte dell'archivio, in ordine; vuoto: 201
            'requests' => [],       // corpi inviati
            'scheduled' => [],      // nuovi tentativi programmati
            'unscheduled' => [],
            'orders' => [],         // ordini salvati: id => meta
            'next_id' => 100,
            'throw_in_send' => false,
        ];
    }
    t_reset();
    function __($text, $domain = null) { return $text; }
    function get_option($name, $default = false) { return $GLOBALS['t']['options'][$name] ?? $default; }
    function wp_salt($scheme = 'auth') { return $GLOBALS['t']['salt'] ?? 'sale-di-prova'; }
    function wp_load_alloptions() { return $GLOBALS['t']['options']; }
    function doing_action($name = null) { return in_array($name, $GLOBALS['t']['actions'], true); }
    function is_user_logged_in() { return $GLOBALS['t']['logged_in']; }
    function wp_unslash($v) { return $v; }
    function sanitize_text_field($v) { return trim((string) $v); }
    function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
    function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
    function wp_kses_post($v) { return (string) $v; }
    function apply_filters($tag, $value) { return $value; }
    function home_url() { return 'https://negozio.test'; }
    function is_wp_error($v) { return $v instanceof WP_Error; }
    function wp_remote_retrieve_response_code($r) { return $r['response']['code'] ?? ''; }
    function wp_remote_request($url, $args) {
        if ($GLOBALS['t']['throw_in_send']) {
            throw new RuntimeException('errore finto');
        }
        $GLOBALS['t']['requests'][] = ['url' => $url, 'args' => $args, 'meta' => json_encode(array_column($GLOBALS['t']['orders'], 'meta'))];
        $next = array_shift($GLOBALS['t']['responses']);
        if ($next === 'wp_error') {
            return new WP_Error();
        }
        return ['response' => ['code' => $next ?? 201]];
    }
    function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['hooks'][$hook][] = [$callback, $priority]; }
    function as_schedule_single_action($when, $hook, $args, $group) { $GLOBALS['t']['scheduled'][] = [$when - time(), $hook, $args]; return 1; }
    function as_unschedule_all_actions($hook, $args, $group) { $GLOBALS['t']['unscheduled'][] = $args; }
    // in coda solo se pianificata con lo stesso aggancio e gli stessi argomenti; as_lost simula un'azione persa
    function as_has_scheduled_action($hook, $args = null, $group = '') {
        return empty($GLOBALS['t']['as_lost']) && in_array([$hook, $args], array_map(function ($s) { return [$s[1], $s[2]]; }, $GLOBALS['t']['scheduled']), true);
    }
    function wp_clear_scheduled_hook($hook, $args) { return 0; }
    function wc_terms_and_conditions_checkbox_enabled() { return $GLOBALS['t']['terms_enabled']; }
    function wc_privacy_policy_page_id() { return $GLOBALS['t']['privacy_page'] ?? 0; }
    function wc_get_privacy_policy_text($type) { return 'Informativa [privacy_policy]'; }
    function wc_get_terms_and_conditions_checkbox_text() { return 'Accetto i [terms]'; }
    function wc_replace_policy_page_link_placeholders($text) { return str_replace(['[privacy_policy]', '[terms]'], ['privacy', 'termini'], $text); }
    function wc_get_order($id) {
        if (!isset($GLOBALS['t']['orders'][$id])) {
            return false;
        }
        $order = new WC_Order();
        $order->id = $id;
        $order->meta = $GLOBALS['t']['orders'][$id]['meta'];
        $order->billing = $GLOBALS['t']['orders'][$id]['billing'];
        $order->saved = $order->billing;
        $order->ip = $GLOBALS['t']['orders'][$id]['ip'];
        $order->notes = $GLOBALS['t']['orders'][$id]['notes'];
        foreach (['via', 'created', 'status', 'customer'] as $k) {
            if (array_key_exists($k, $GLOBALS['t']['orders'][$id])) {
                $order->$k = $GLOBALS['t']['orders'][$id][$k];
            }
        }
        if (!empty($GLOBALS['t']['throw_in_meta'])) {
            throw new RuntimeException('meta non leggibili');
        }
        return $order;
    }
    function add_option($name, $value) { if (!isset($GLOBALS['t']['options'][$name])) { $GLOBALS['t']['options'][$name] = $value; } return true; }
    function get_current_user_id() { return $GLOBALS['t']['user'] ?? 0; }
    function current_user_can($cap) { return !empty($GLOBALS['t']['staff']); }
    function wcs_order_contains_renewal($order) { return !empty($GLOBALS['t']['renewal']); }
    function sanitize_key($v) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $v)); }
    function get_file_data($file, $headers) { return ['Version' => '9.9.9']; }
    function wc_terms_and_conditions_page_id() { return $GLOBALS['t']['terms_page'] ?? 0; }
    function get_post_modified_time($format, $gmt, $id) { return $GLOBALS['t']['modified'][$id] ?? false; }
    class WP_Error {}
    class WC_Order {
        public $id = 0;
        public $meta = [];
        public $billing = [];
        public function get_id() { return $this->id; }
        public $saved = [];
        // come WooCommerce: l'IP si salva sull'ordine alla creazione, dalla richiesta del clic
        public $ip = null;
        public $notes = [];
        public function get_customer_ip_address() {
            if ($this->ip === null) {
                $this->ip = $_SERVER['REMOTE_ADDR'] ?? '';
            }
            return $this->ip;
        }
        public function add_order_note($note) {
            $this->notes[] = $note;
            $GLOBALS['t']['orders'][$this->id]['notes'] = $this->notes;
            return 1;
        }
        // come WooCommerce: get_data solo i dati salvati, get_address anche le modifiche non ancora salvate
        public function get_data() { return ['billing' => $this->saved]; }
        public function get_address($type) { return array_merge($this->saved, $this->billing); }
        // creazione: canale, data (null = adesso), stato, cliente
        public $via = 'checkout';
        public $created = null;
        public $status = 'processing';
        public $customer = 0;
        public function get_created_via() { return $this->via; }
        public function get_date_created() { return $this->created === false ? null : new DateTime('@' . ($this->created ?? time())); }
        public function has_status($s) { return $this->status === $s; }
        public function get_customer_id() { return $this->customer; }
        public function get_meta($key) { return $this->meta[$key] ?? ''; }
        public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
        public function delete_meta_data($key) { unset($this->meta[$key]); }
        public function save() {
            if (!$this->id) {
                $this->id = $GLOBALS['t']['next_id']++;
            }
            $GLOBALS['t']['orders'][$this->id] = ['meta' => $this->meta, 'billing' => $this->billing, 'ip' => $this->get_customer_ip_address(), 'notes' => $this->notes,
                'via' => $this->via, 'created' => $this->created, 'status' => $this->status, 'customer' => $this->customer];
            $this->saved = $this->billing;
            return $this->id;
        }
        public function save_meta_data() {
            $GLOBALS['t']['orders'][$this->id]['meta'] = $this->meta;
        }
    }
    class T_Checkout {
        public function get_checkout_fields() { return $GLOBALS['t']['fields']; }
        public function is_registration_enabled() { return $GLOBALS['t']['reg_enabled']; }
        public function is_registration_required() { return $GLOBALS['t']['reg_required']; }
    }
    class T_Cart {
        public function needs_shipping_address() { return $GLOBALS['t']['needs_shipping']; }
    }
    class T_WC {
        public $cart;
        public function __construct() { $this->cart = new T_Cart(); }
        public function checkout() { return new T_Checkout(); }
    }
    function WC() { return new T_WC(); }

    require __DIR__ . '/../../src/ConsentFeatures.php';
    require __DIR__ . '/../../src/FormSubmission.php';
    require __DIR__ . '/../../src/Hosts.php';
    require __DIR__ . '/../../src/PluginVersion.php';
    require __DIR__ . '/../../src/SendFormsToConsentSolution.php';
    require __DIR__ . '/../../src/Interfaces/Form.php';
    require __DIR__ . '/../../src/Integrations/WooCommerceCheckoutForm.php';
}

namespace Jumpgroup\Avacy\Tests {
    use Jumpgroup\Avacy\ConsentFeatures as CF;
    use Jumpgroup\Avacy\Integrations\WooCommerceCheckoutForm as Woo;

    const TYPE = 'WooCommerce Checkout Form';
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

    // Negozio A della specifica: privacy e cookie in presa visione (predefinita), Termini su `terms`,
    // newsletter in fatturazione, profilazione in spedizione, marketing nel gruppo account.
    function shop(bool $termsPage = true, array $choices = []) : void {
        t_reset();
        $o = &$GLOBALS['t']['options'];
        $o['avacy_woocommerce_checkout_form__radio_enabled'] = 'on';
        $o['avacy_api_token'] = 'tok';
        $o['avacy_tenant'] = 'ten';
        $o['avacy_webspace_id'] = '9';
        $o['avacy_form_field_wc_email'] = 'on';
        $choices += [
            'terms_and_conditions' => 'field:terms',
            'newsletter' => 'field:billing_newsletter',
            'profiling' => 'field:shipping_profiling',
            'marketing' => 'field:account_marketing',
        ];
        foreach ($choices as $key => $choice) {
            $o[CF::optionName(TYPE, '', $key)] = $choice;
        }
        $GLOBALS['t']['terms_enabled'] = $termsPage;
        $GLOBALS['t']['fields'] = [
            'billing' => ['billing_email' => ['type' => 'email'], 'billing_newsletter' => ['type' => 'checkbox', 'label' => 'Newsletter']],
            'shipping' => ['shipping_profiling' => ['type' => 'checkbox', 'label' => 'Profilazione']],
            'account' => ['account_marketing' => ['type' => 'checkbox', 'label' => 'Marketing']],
            'order' => [],
        ];
    }

    /**
     * Un clic su «Effettua ordine». $post: il modulo inviato. $orderId: un ordine da riprendere.
     * Restituisce [id dell'ordine, corpi inviati in questo clic].
     */
    function click(array $post, array $opts = []) : array {
        $opts += ['channel' => 'wc_ajax_checkout', 'ship_diff' => false, 'order' => null, 'email' => 'maria@example.com'];
        $GLOBALS['t']['actions'] = $opts['channel'] ? [$opts['channel']] : [];
        if ($opts['channel'] === 'wp_loaded') {
            $post['woocommerce_checkout_place_order'] = 'Effettua ordine';
        }
        if ($GLOBALS['t']['terms_enabled'] && !array_key_exists('no_terms_field', $opts)) {
            $post['terms-field'] = '1';
        }
        $_POST = $post;
        $data = [
            'ship_to_different_address' => $opts['ship_diff'],
            'createaccount' => (int) !empty($post['createaccount']),
            'terms-field' => (int) !empty($post['terms-field']),
        ];
        $order = $opts['order'] !== null ? wc_get_order($opts['order']) : new \WC_Order();
        $order->billing = ($opts['billing'] ?? []) + ['email' => $opts['email']];
        $before = count($GLOBALS['t']['requests']);
        Woo::captureClick($order, $data);
        $id = $order->save();
        Woo::sendAtClick($id, $data, $order);
        $bodies = array_map(function($r) { return $r['args']['body']; }, array_slice($GLOBALS['t']['requests'], $before));
        return [$id, $bodies];
    }
    function state(int $id) : array { return $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send'] ?? []; }
    function voices(array $body) : array {
        $f = function($v) { return $v === '[]' ? [] : $v; };
        return [$f($body['consent_features']), $f($body['features_shown'])];
    }
    const ACK = ['privacy_policy', 'cookie_policy'];
    // ritardi dei nuovi tentativi, con un margine di 2 s: l'orologio puo' avanzare tra la pianificazione e il controllo
    function delays() : array {
        return array_map(function ($d) {
            foreach ([60, 600, 3600] as $want) {
                if ($d >= $want - 2 && $d <= $want) {
                    return $want;
                }
            }
            return $d;
        }, array_column($GLOBALS['t']['scheduled'], 0));
    }

    // --- negozio A e B ---
    shop();
    [, $b] = click(['terms' => 'on', 'billing_newsletter' => '1']);
    check('Termini e newsletter', voices($b[0]), [[...ACK, 'newsletter', 'terms_and_conditions'], [...ACK, 'newsletter', 'terms_and_conditions']]);
    check('optin invariato', $b[0]['optin'], 'accepted');
    check('uuid nel corpo', (bool) preg_match('/^[\da-f]{8}-[\da-f]{4}-5[\da-f]{3}-[89ab][\da-f]{3}-[\da-f]{12}$/', $b[0]['uuid']), true);
    check('timeout ridotto', $GLOBALS['t']['requests'][0]['args']['timeout'], 3);

    shop();
    [, $b] = click(['terms' => 'on']);
    check('solo Termini, newsletter negata', voices($b[0]), [[...ACK, 'terms_and_conditions'], [...ACK, 'newsletter', 'terms_and_conditions']]);

    shop();
    [, $b] = click(['terms' => 'on', 'billing_newsletter' => '1', 'shipping_profiling' => '1'], ['ship_diff' => true]);
    check('tutto spuntato con spedizione diversa', voices($b[0]), [[...ACK, 'newsletter', 'profiling', 'terms_and_conditions'], [...ACK, 'newsletter', 'profiling', 'terms_and_conditions']]);

    shop();
    [, $b] = click(['terms' => 'on'], ['ship_diff' => true]);
    check('profilazione negata solo con spedizione diversa', voices($b[0]), [[...ACK, 'terms_and_conditions'], [...ACK, 'newsletter', 'profiling', 'terms_and_conditions']]);

    shop();
    $GLOBALS['t']['needs_shipping'] = false;
    [, $b] = click(['terms' => 'on'], ['ship_diff' => true]);
    check('carrello senza spedizione, profilazione non chiesta', voices($b[0])[1], [...ACK, 'newsletter', 'terms_and_conditions']);

    shop(true, ['terms_and_conditions' => 'none', 'newsletter' => 'none', 'profiling' => 'none', 'marketing' => 'none']);
    [, $b] = click(['terms' => 'on']);
    check('solo presa visione', voices($b[0]), [ACK, ACK]);

    shop(false);
    [, $b] = click(['billing_newsletter' => '1']);
    check('senza pagina Termini, newsletter spuntata: presa visione e newsletter', voices($b[0]), [[...ACK, 'newsletter'], [...ACK, 'newsletter']]);

    shop(false);
    [, $b] = click([]);
    check('senza pagina Termini, nulla spuntato: presa visione accettata, newsletter negata', voices($b[0]), [ACK, [...ACK, 'newsletter']]);
    check('optin accettato con la presa visione', $b[0]['optin'], 'accepted');

    // senza pagina Termini, solo presa visione: privacy e cookie partono, i Termini no
    shop(false, ['newsletter' => 'none', 'profiling' => 'none', 'marketing' => 'none']);
    [, $b] = click([]);
    check('senza pagina Termini, solo presa visione: un invio con privacy e cookie', [count($b), voices($b[0])], [1, [ACK, ACK]]);
    shop(true, ['newsletter' => 'none', 'profiling' => 'none', 'marketing' => 'none']);
    [, $b] = click(['terms' => 'on']);
    check('con terms-field: presa visione e Termini', voices($b[0]), [[...ACK, 'terms_and_conditions'], [...ACK, 'terms_and_conditions']]);
    // privacy su una casella non spuntata, cookie in presa visione
    shop(false, ['privacy_policy' => 'field:billing_newsletter', 'newsletter' => 'none', 'profiling' => 'none', 'marketing' => 'none']);
    [, $b] = click([]);
    check('privacy su casella non spuntata, cookie in presa visione', voices($b[0]), [['cookie_policy'], ['privacy_policy', 'cookie_policy']]);
    // lista vuota: privacy e cookie sulla stessa casella, non spuntata
    shop(false, ['privacy_policy' => 'field:billing_newsletter', 'cookie_policy' => 'field:billing_newsletter', 'newsletter' => 'none', 'profiling' => 'none', 'marketing' => 'none']);
    [, $b] = click([]);
    check('lista vuota: respinto con \'[]\'', [$b[0]['optin'], $b[0]['consent_features'], $b[0]['features_shown']], ['rejected', '[]', ACK]);
    // presa visione fuori dal canale classico: nessun invio
    shop(false, ['newsletter' => 'none', 'profiling' => 'none', 'marketing' => 'none']);
    [, $b] = click([], ['channel' => 'wc_ajax_wc_stripe_create_order']);
    check('solo presa visione fuori dal canale: nessun invio', count($b), 0);

    shop(false);
    [, $b] = click(['terms' => 'on']);
    check('Termini forzati senza terms-field non contano', voices($b[0]), [ACK, [...ACK, 'newsletter']]);

    // terms-field assente su un negozio con la pagina Termini (modulo manipolato): niente Termini, la presa visione resta
    shop();
    [, $b] = click(['terms' => 'on'], ['no_terms_field' => true]);
    check('senza terms-field niente Termini, presa visione si', voices($b[0]), [ACK, [...ACK, 'newsletter']]);

    // Termini collegati a un'altra casella: non valgono
    shop(true, ['terms_and_conditions' => 'field:billing_newsletter', 'newsletter' => 'none']);
    [, $b] = click(['terms' => 'on', 'billing_newsletter' => '1']);
    check('Termini su un\'altra casella: non partono', voices($b[0]), [ACK, ACK]);

    // --- Canali ---
    foreach (['wp_ajax_woocommerce_checkout', 'wp_ajax_nopriv_woocommerce_checkout', 'wp_loaded'] as $channel) {
        shop();
        [, $b] = click(['terms' => 'on'], ['channel' => $channel]);
        check("canale classico: $channel", count($b), 1);
    }
    foreach (['wc_ajax_wc_stripe_create_order', 'wc_ajax_wcpay_create_order', 'wp_ajax_nopriv_create_wc_order', null] as $channel) {
        shop();
        [$id, $b] = click(['terms' => 'on', 'billing_newsletter' => '1'], ['channel' => $channel]);
        check('nessun invio fuori dal canale: ' . ($channel ?? 'nessuno'), count($b), 0);
        check('canale salvato come no: ' . ($channel ?? 'nessuno'), $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_click'] ?? null, ['channel' => false]);
    }
    // pagamento rapido di Stripe (dalla 10.5) o WooPayments: stesso canale, ma con express_payment_type
    shop();
    [, $b] = click(['terms' => 'on', 'express_payment_type' => 'apple_pay']);
    check('pagamento rapido sul canale classico: nessun invio', count($b), 0);

    // casella spuntata in un gruppo poi nascosto: WooCommerce la scarta, non vale come accettata
    shop();
    [, $b] = click(['terms' => 'on', 'shipping_profiling' => '1'], ['ship_diff' => false]);
    check('spunta in spedizione nascosta: non accettata', voices($b[0]), [[...ACK, 'terms_and_conditions'], [...ACK, 'newsletter', 'terms_and_conditions']]);
    shop();
    [, $b] = click(['terms' => 'on', 'account_marketing' => '1']);
    check('spunta nel gruppo account senza creare l\'account: non accettata', voices($b[0])[0], [...ACK, 'terms_and_conditions']);

    // wp_loaded senza il pulsante del modulo (un altro plugin crea l'ordine in quel momento): nessun invio
    shop();
    $GLOBALS['t']['actions'] = ['wp_loaded'];
    $_POST = ['terms' => 'on', 'terms-field' => '1'];
    $o = new \WC_Order();
    Woo::captureClick($o, []);
    Woo::sendAtClick($o->save(), [], $o);
    check('wp_loaded senza pulsante del modulo: nessun invio', count($GLOBALS['t']['requests']), 0);

    // --- Riserva dalla pagina di ringraziamento ---
    // La pagina mette in coda (nessuna richiesta); il cron invia. Restituisce i corpi inviati dal cron.
    $thanks = function (int $id, bool $run = true) : array {
        $before = count($GLOBALS['t']['requests']);
        $scheduled = count($GLOBALS['t']['scheduled']);
        Woo::thankYou($id);
        $GLOBALS['t']['page_requests'] = count($GLOBALS['t']['requests']) - $before;
        foreach (array_slice($GLOBALS['t']['scheduled'], $scheduled) as [, $hook, $args]) {
            if ($run && $hook === Woo::FALLBACK_HOOK) {
                Woo::sendFallback(...$args);
            }
        }
        return array_map(function ($r) { return $r['args']['body']; }, array_slice($GLOBALS['t']['requests'], $before));
    };
    $fb = function (int $id) : array { return $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_fallback'] ?? []; };
    // un ordine nato fuori dal clic (blocchi, Store API, ...): dati inventati, IP salvato da WooCommerce
    $order = function (array $o = []) : int {
        $order = new \WC_Order();
        $order->via = $o['via'] ?? 'store-api';
        $order->billing = ['email' => 'luca@example.com'];
        $order->ip = '203.0.113.9';
        $order->created = $o['created'] ?? null;
        $order->status = $o['status'] ?? 'processing';
        $order->customer = $o['customer'] ?? 0;
        foreach ($o['meta'] ?? [] as $k => $v) {
            $order->meta[$k] = $v;
        }
        return $order->save();
    };
    $since = function (int $when) : void { $GLOBALS['t']['options'][Woo::SINCE_OPTION] = $when; };

    // agganci e data della prima attivazione
    $GLOBALS['hooks'] = [];
    shop();
    Woo::listen();
    check('riserva: aggancio alla pagina di ringraziamento', $GLOBALS['hooks']['woocommerce_thankyou'] ?? null, [[[Woo::class, 'thankYou'], 10]]);
    check('riserva: aggancio dell\'invio in differita', $GLOBALS['hooks'][Woo::FALLBACK_HOOK] ?? null, [[[Woo::class, 'sendFallback'], 10]]);
    $first = $GLOBALS['t']['options'][Woo::SINCE_OPTION] ?? null;
    $GLOBALS['t']['options'][Woo::SINCE_OPTION] = 12345;
    Woo::listen();
    check('riserva: la data della prima attivazione non cambia ai caricamenti dopo', [is_int($first), $GLOBALS['t']['options'][Woo::SINCE_OPTION]], [true, 12345]);

    // il clic classico ha agito: la riserva tace sempre
    shop(); [$id] = click(['terms' => 'on']);
    check('riserva: clic inviato, nulla', count($thanks($id)), 0);
    shop(); $GLOBALS['t']['responses'] = [503]; [$id] = click(['terms' => 'on']);
    check('riserva: clic in coda, nulla', [state($id)['status'], count($thanks($id))], ['queued', 0]);
    shop(); $GLOBALS['t']['responses'] = [422]; [$id] = click(['terms' => 'on']);
    check('riserva: clic non inviato per sempre, nulla', [state($id)['status'], count($thanks($id))], ['not_sent', 0]);
    shop(); unset($GLOBALS['t']['options']['avacy_api_token']); [$id] = click(['terms' => 'on']);
    $GLOBALS['t']['options']['avacy_api_token'] = 'tok';
    check('riserva: clic non configurato, nulla', [state($id)['status'], count($thanks($id))], ['not_configured', 0]);
    $noVoices = ['privacy_policy' => 'field:account_marketing', 'cookie_policy' => 'field:account_marketing', 'terms_and_conditions' => 'none', 'newsletter' => 'none', 'profiling' => 'none', 'marketing' => 'none'];
    shop(true, $noVoices); [$id, $b] = click([]);
    check('riserva: clic classico senza voci da inviare, nulla', [count($b), count($thanks($id))], [0, 0]);
    // solo il segno del clic, senza stato: il clic ha deciso
    // segno del clic senza le sue scelte (dato rovinato): il clic ha deciso, nessuna riserva
    shop(); $id = $order(['via' => 'checkout', 'meta' => ['_avacy_consent_click' => ['channel' => true]]]);
    check('riserva: segno del clic classico senza scelte, nulla', count($thanks($id)), 0);
    // clic calcolato ma mai partito (errore prima dello stato): parte il clic stesso, con il suo uuid e le sue voci
    shop(); [$id, $b0] = click(['terms' => 'on']);
    unset($GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send'], $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_sent']);
    $before = count($GLOBALS['t']['requests']);
    Woo::thankYou($id);
    check('ripresa del clic: la pagina non invia, mette in coda il clic', [count($GLOBALS['t']['requests']) - $before, array_slice(end($GLOBALS['t']['scheduled']), 1)], [0, [Woo::RETRY_HOOK, [$id, Woo::uuid($id, 1)]]]);
    Woo::retry($id, Woo::uuid($id, 1));
    $last = end($GLOBALS['t']['requests'])['args']['body'];
    check('ripresa del clic: stesso corpo del clic, con le voci mostrate e i Termini', $last, $b0[0]);
    check('ripresa del clic: poi inviato e niente riserva', [state($id)['status'], isset($GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_sent']), count($thanks($id))], ['sent', true, 0]);
    shop(); [$id] = click(['terms' => 'on']);
    unset($GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send'], $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_sent']);
    $GLOBALS['t']['orders'][$id]['created'] = time() - 86400 - 60;
    check('ripresa del clic: oltre 24 ore, nulla', [count($thanks($id)), isset($GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send'])], [0, false]);
    // rinnovo o copia con il segno del clic dell'ordine originale: mai il clic di un altro ordine
    shop(); [$first] = click(['terms' => 'on']);
    $copy = $order(['via' => 'subscription', 'meta' => ['_avacy_consent_click' => $GLOBALS['t']['orders'][$first]['meta']['_avacy_consent_click']]]);
    check('ripresa del clic: segno copiato su un rinnovo, nulla', [count($thanks($copy)), isset($GLOBALS['t']['orders'][$copy]['meta']['_avacy_consent_send'])], [0, false]);
    shop(); [$first] = click(['terms' => 'on']);
    $copy = $order(['via' => 'checkout', 'meta' => ['_avacy_consent_click' => $GLOBALS['t']['orders'][$first]['meta']['_avacy_consent_click']]]);
    $GLOBALS['t']['renewal'] = true;
    check('ripresa del clic: rinnovo riconosciuto da WooCommerce Subscriptions, nulla', [count($thanks($copy)), isset($GLOBALS['t']['orders'][$copy]['meta']['_avacy_consent_send'])], [0, false]);
    shop(true, $noVoices); [$id] = click([]);
    check('ripresa del clic: nessuna voce mostrata al clic, nulla', [isset($GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send']), count($thanks($id))], [false, 0]);
    // clic in coda senza azione (pianificazione non riuscita) o «in corso» interrotto: la pagina lo rimette in coda, stesso uuid.
    // Restituisce [nuove code (aggancio e argomenti), richieste della pagina, riserva segnata o in coda]
    $resume = function (int $id) : array {
        $n = count($GLOBALS['t']['scheduled']);
        $r = count($GLOBALS['t']['requests']);
        Woo::thankYou($id);
        $new = array_slice($GLOBALS['t']['scheduled'], $n);
        $fallback = isset($GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_fallback']) || in_array(Woo::FALLBACK_HOOK, array_column($new, 1), true);
        return [array_map(function ($s) { return array_slice($s, 1); }, $new), count($GLOBALS['t']['requests']) - $r, $fallback];
    };
    shop(); $GLOBALS['t']['responses'] = [503]; [$id] = click(['terms' => 'on']); $GLOBALS['t']['as_lost'] = true;
    $s0 = state($id);
    check('clic in coda senza azione: di nuovo in coda, stesso uuid, niente riserva', $resume($id), [[[Woo::RETRY_HOOK, [$id, Woo::uuid($id, 1)]]], 0, false]);
    check('clic in coda senza azione: subito, stato invariato salvo la coda', [end($GLOBALS['t']['scheduled'])[0] <= 0, state($id)], [true, $s0]);
    Woo::retry($id, Woo::uuid($id, 1));
    check('clic in coda senza azione: poi inviato con lo stesso uuid', [state($id)['status'], end($GLOBALS['t']['requests'])['args']['body']['uuid']], ['sent', Woo::uuid($id, 1)]);
    shop(); $GLOBALS['t']['responses'] = [503]; [$id] = click(['terms' => 'on']);
    $s0 = state($id);
    check('clic in coda con azione: nulla', [$resume($id), state($id)], [[[], 0, false], $s0]);
    shop(); $GLOBALS['t']['responses'] = [503]; [$id] = click(['terms' => 'on']);
    $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send']['status'] = 'sending';
    $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send']['until'] = time() + 60;
    $s0 = state($id);
    check('clic in corso non scaduto: nulla', [$resume($id), state($id)], [[[], 0, false], $s0]);
    $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send']['until'] = time() - 1;
    check('clic in corso scaduto: di nuovo in coda, stesso uuid, niente riserva', [$resume($id), state($id)['status'], state($id)['uuid'], state($id)['attempt']], [[[[Woo::RETRY_HOOK, [$id, Woo::uuid($id, 1)]]], 0, false], 'queued', Woo::uuid($id, 1), 1]);
    foreach (['sent', 'not_sent', 'not_configured', 'superseded'] as $status) {
        shop(); [$id] = click(['terms' => 'on']); $GLOBALS['t']['as_lost'] = true;
        $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send']['status'] = $status;
        $s0 = state($id);
        check("clic «{$status}», azione assente: nulla", [$resume($id), state($id)], [[[], 0, false], $s0]);
    }
    // stato del clic senza il segno (per esempio scritto da un nuovo tentativo): nulla
    shop(); $id = $order(['meta' => ['_avacy_consent_sent' => ['order' => 0]]]);
    $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_sent']['order'] = $id;
    check('riserva: solo l\'impronta dell\'invio riuscito, nulla', count($thanks($id)), 0);
    shop(); $id = $order(['meta' => ['_avacy_consent_send' => ['order' => 0, 'status' => 'queued']]]);
    $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send']['order'] = $id;
    check('riserva: solo lo stato dell\'invio al clic, nulla', count($thanks($id)), 0);
    // stato copiato da un altro ordine: non conta
    shop(); $id = $order(['meta' => ['_avacy_consent_sent' => ['order' => 1]]]);
    check('riserva: stato copiato da un altro ordine, la riserva parte', count($thanks($id)), 1);

    // pagamento rapido passato dal modulo (fuori dal canale classico): riserva con le spunte vere, mai i Termini
    shop(); [$id, $b0] = click(['terms' => 'on', 'billing_newsletter' => '1'], ['channel' => null]);
    $GLOBALS['hooks'] = [];
    Woo::listen();
    foreach ($GLOBALS['hooks']['woocommerce_checkout_create_order'] ?? [] as [$cb]) {
        if ($cb === [Woo::class, 'rememberTicks']) {
            $o = wc_get_order($id); $GLOBALS['t']['actions'] = []; $_POST = ['terms' => 'on', 'billing_newsletter' => '1', 'shipping_profiling' => '1'];
            $cb($o, ['ship_to_different_address' => false]); $o->save();
        }
    }
    check('riserva: spunte salvate fuori dal canale (spedizione nascosta esclusa, Termini esclusi)', $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_ticked'] ?? null, ['billing_newsletter']);
    $b = $thanks($id);
    check('riserva: la pagina non invia nulla, mette in coda', [$GLOBALS['t']['page_requests'], count($b)], [0, 1]);
    check('riserva: coda subito, sull\'aggancio della riserva', array_slice(end($GLOBALS['t']['scheduled']), 1), [Woo::FALLBACK_HOOK, [$id, Woo::fallbackUuid($id)]]);
    check('riserva: voci accettate con la spunta vera, nessun Termine', $b[0]['consent_features'], [...ACK, 'newsletter']);
    check('riserva: voci mostrate non inviate (non note)', array_key_exists('features_shown', $b[0]), false);
    check('riserva: optin e origine come sempre', [$b[0]['optin'], $b[0]['source'], $b[0]['consent_type']], ['accepted', 'plugin', 'form']);
    check('riserva: uuid suo, diverso da ogni uuid del clic', [$b[0]['uuid'] === Woo::fallbackUuid($id), in_array($b[0]['uuid'], [Woo::uuid($id, 1), Woo::uuid($id, 2)], true)], [true, false]);
    $html = json_decode($b[0]['html_form']);
    check('riserva: prova con la frase fissa e il canale', [strpos($html, 'Consent recorded from the order confirmation page. The customer may not have been shown the consent checkboxes.') !== false, strpos($html, 'data-avacy-recorded="order-confirmation" data-avacy-channel="checkout"') !== false], [true, true]);
    check('riserva: prova con versione e ora, senza dati della persona', [strpos($html, 'data-avacy-plugin="9.9.9"') !== false, (bool) preg_match('/data-avacy-time="\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ"/', $html), strpos($html, 'maria'), strpos($html, '<input')], [true, true, false, false]);
    check('riserva: inviata, stato sull\'ordine', [$fb($id)['status'], $fb($id)['code']], ['sent', 201]);
    check('riserva: mai stato, impronta o segno del clic', [isset($GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send']), isset($GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_sent']), $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_click']], [false, false, ['channel' => false]]);
    $n = count($GLOBALS['t']['scheduled']);
    check('riserva: ricarica, nulla e nessuna nuova coda', [count($thanks($id)), count($GLOBALS['t']['scheduled'])], [0, $n]);
    // in coda ma l'azione si e' persa: la ricarica la rimette in coda, con lo stesso uuid
    shop(); $id = $order(); $thanks($id, false); $GLOBALS['t']['as_lost'] = true;
    $b = $thanks($id);
    check('riserva: azione persa, la ricarica rimette in coda e invia', [count($b), $b[0]['uuid'] ?? null], [1, Woo::fallbackUuid($id)]);
    // ospite che crea l'account fuori dal canale: le spunte si leggono prima che captureClick dimentichi l'accesso iniziale
    $GLOBALS['hooks'] = [];
    Woo::listen();
    $prio = array_column(array_map(function ($h) { return ['cb' => $h[0][1], 'p' => $h[1]]; }, $GLOBALS['hooks']['woocommerce_checkout_create_order']), 'p', 'cb');
    check('riserva: spunte lette prima del calcolo del clic', $prio['rememberTicks'] < $prio['captureClick'], true);
    shop(); $GLOBALS['t']['logged_in'] = false; Woo::rememberLogin(); $GLOBALS['t']['logged_in'] = true;
    $GLOBALS['t']['actions'] = []; $_POST = ['createaccount' => '1', 'account_marketing' => '1'];
    $o = new \WC_Order(); $o->billing = ['email' => 'nuova@example.com'];
    $hooks = $GLOBALS['hooks']['woocommerce_checkout_create_order'];
    usort($hooks, function ($a, $b) { return $a[1] <=> $b[1]; });
    foreach ($hooks as [$cb]) { $cb($o, ['createaccount' => 1]); }
    $id = $o->save();
    check('riserva: ospite che crea l\'account, la spunta del gruppo account resta', $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_ticked'] ?? null, ['account_marketing']);

    // spunte sul canale classico: il clic le gestisce, la riserva non le salva
    shop(); [$id] = click(['terms' => 'on', 'billing_newsletter' => '1']);
    $o = wc_get_order($id); $_POST = ['terms' => 'on', 'billing_newsletter' => '1']; Woo::rememberTicks($o, []); $o->save();
    check('riserva: sul canale classico nessuna spunta salvata', isset($GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_ticked']), false);

    // blocchi o Store API: presa visione con IP e identificativo dall'ordine
    shop(); $id = $order();
    $b = $thanks($id);
    check('riserva: blocchi o Store API, un invio di sola presa visione', [count($b), $b[0]['consent_features'], $b[0]['ip_address'], $b[0]['identifier']], [1, ACK, '203.0.113.9', 'luca@example.com']);
    check('riserva: canale nella prova', strpos(json_decode($b[0]['html_form']), 'data-avacy-channel="store-api"') !== false, true);
    // ordini da REST API (app, negozi headless) e creati da codice senza canale: esclusi
    shop(); $id = $order(['via' => 'rest-api']);
    check('riserva: ordine da REST API, nulla', [count($thanks($id)), $fb($id)], [0, []]);
    shop(); $id = $order(['via' => 'pos-rest-api']);
    check('riserva: ordine dal punto vendita (REST API), nulla', count($thanks($id)), 0);
    shop(); $id = $order(['via' => '']);
    check('riserva: ordine creato da codice senza canale, nulla', [count($thanks($id)), $fb($id)], [0, []]);
    // solo i canali del checkout: un'app che passa un canale suo alla REST API, o un canale sconosciuto, e' escluso
    shop(); $id = $order(['via' => 'mia-app']);
    check('riserva: app con canale proprio, nulla', [count($thanks($id)), $fb($id)], [0, []]);
    foreach (['wc-quote', 'webhook', 'checkout-draft', 'store_api', 'unknown'] as $via) {
        shop(); $id = $order(['via' => $via]);
        check("riserva: canale sconosciuto «{$via}», nulla", count($thanks($id)), 0);
    }
    // il valore deve essere esattamente quello scritto da WooCommerce: maiuscole o spazi non sono il checkout
    foreach (['Checkout', 'CHECKOUT', ' checkout', 'checkout ', 'Store-API', ' store-api'] as $via) {
        shop(); $id = $order(['via' => $via]);
        check("riserva: canale «{$via}» (non scritto da WooCommerce), nulla", count($thanks($id)), 0);
    }
    // checkout a blocchi e pagamenti rapidi via Store API restano in riserva
    shop(); $id = $order(['via' => 'store-api']);
    check('riserva: Store API (blocchi, pagamenti rapidi), parte', count($thanks($id)), 1);
    // checkout classico senza clic registrato (per esempio un plugin che cambia il checkout), parte
    shop(); $id = $order(['via' => 'checkout']);
    check('riserva: canale checkout senza clic, parte', [count($thanks($id)), $fb($id)['status'] ?? null], [1, 'sent']);
    // data di creazione dell'ordine nella prova, in UTC, senza numero d'ordine
    shop(); $id = $order(['created' => time() - 3600]);
    $created = $GLOBALS['t']['orders'][$id]['created'];
    $html = json_decode($thanks($id)[0]['html_form']);
    check('riserva: data di creazione dell\'ordine nella prova', strpos($html, 'data-avacy-order-created="' . gmdate('Y-m-d\\TH:i:s\\Z', $created) . '"') !== false, true);
    check('riserva: nessun numero d\'ordine nella prova', strpos($html, '"' . $id . '"'), false);
    // switch spento al clic e acceso dopo: nessun segno del clic, parte
    shop(); $id = $order(['via' => 'checkout']);
    check('riserva: checkout senza segno del clic (switch acceso dopo), parte', count($thanks($id)), 1);

    // esclusioni
    shop(); $id = $order(['via' => 'admin']);
    check('riserva: ordine dall\'amministratore, nulla', count($thanks($id)), 0);
    shop(); $id = $order(['via' => 'admin', 'status' => 'processing', 'customer' => 7]); $GLOBALS['t']['user'] = 7;
    check('riserva: ordine dall\'amministratore pagato dal cliente da «Paga l\'ordine», nulla', count($thanks($id)), 0);
    shop(); $id = $order(['status' => 'failed']);
    check('riserva: pagamento fallito, nulla', count($thanks($id)), 0);
    $GLOBALS['t']['orders'][$id]['status'] = 'processing';
    check('riserva: pagamento fallito e poi riuscito, parte', count($thanks($id)), 1);
    shop(); $id = $order(); $GLOBALS['t']['renewal'] = true;
    check('riserva: rinnovo di un abbonamento, nulla', count($thanks($id)), 0);
    shop(); $id = $order(['via' => 'subscription']);
    check('riserva: ordine creato dagli abbonamenti, nulla', count($thanks($id)), 0);
    shop(); $id = $order(['customer' => 5]); $GLOBALS['t']['user'] = 9; $GLOBALS['t']['staff'] = true;
    check('riserva: pagina vista dal personale del negozio, nulla', count($thanks($id)), 0);
    $GLOBALS['t']['user'] = 5; $GLOBALS['t']['staff'] = false;
    check('riserva: poi vista dal cliente, parte', count($thanks($id)), 1);
    shop(); $id = $order(['customer' => 9]); $GLOBALS['t']['user'] = 9; $GLOBALS['t']['staff'] = true;
    check('riserva: il gestore che compra per se\', parte', count($thanks($id)), 1);
    shop(); $id = $order(['customer' => 5]); $GLOBALS['t']['user'] = 5;
    check('riserva: cliente registrato senza permessi, parte', count($thanks($id)), 1);
    shop(); $id = $order(['created' => time() - 86400 - 60]);
    check('riserva: ordine di piu\' di 24 ore, nulla', count($thanks($id)), 0);
    shop(); $id = $order(['created' => false]);
    check('riserva: ordine senza data di creazione, nulla', count($thanks($id)), 0);
    shop(); $id = $order(['created' => time() - 86400 + 60]);
    check('riserva: ordine di quasi 24 ore, parte', count($thanks($id)), 1);
    shop(); unset($GLOBALS['t']['options']['avacy_woocommerce_checkout_form__radio_enabled']); $id = $order();
    check('riserva: switch spento, nulla', [count($thanks($id)), $fb($id)], [0, []]);
    // privacy e cookie su una casella, nessuna spunta nota: una riga senza voci, mai un rifiuto
    shop(false, ['privacy_policy' => 'field:billing_newsletter', 'cookie_policy' => 'field:billing_newsletter']); $id = $order();
    $b = $thanks($id);
    check('riserva: privacy e cookie su una casella, nessuna spunta nota: una riga', count($b), 1);
    check('riserva senza voci: lista vuota, mai «rejected», voci mostrate non inviate', [$b[0]['consent_features'], $b[0]['optin'], array_key_exists('features_shown', $b[0])], ['[]', 'accepted', false]);
    $html = json_decode($b[0]['html_form']);
    check('riserva senza voci: prova minima (frase, canale, versione, ora, data dell\'ordine)', [strpos($html, 'The customer may not have been shown the consent checkboxes.') !== false, strpos($html, 'data-avacy-channel="store-api"') !== false, strpos($html, 'data-avacy-plugin="9.9.9"') !== false, (bool) preg_match('/data-avacy-time="[^"]+Z"/', $html), (bool) preg_match('/data-avacy-order-created="\\d{4}-\\d\\d-\\d\\dT\\d\\d:\\d\\d:\\d\\dZ"/', $html)], [true, true, true, true, true]);
    check('riserva senza voci: uuid suo, identificativo e IP dall\'ordine', [$b[0]['uuid'], $b[0]['identifier'], $b[0]['ip_address']], [Woo::fallbackUuid($id), 'luca@example.com', '203.0.113.9']);
    check('riserva senza voci: inviata, ricarica senza nuova riga', [$fb($id)['status'], count($thanks($id))], ['sent', 0]);
    // solo i Termini spuntati nella 1.5.x: i Termini restano fuori, riga senza voci
    shop(true, ['privacy_policy' => 'field:billing_newsletter', 'cookie_policy' => 'field:billing_newsletter']); $id = $order(['via' => 'checkout', 'meta' => ['_avacy_ticked_boxes' => ['terms']]]);
    check('riserva senza voci: solo Termini spuntati, lista vuota', $thanks($id)[0]['consent_features'] ?? null, '[]');
    // una spunta nota: riga con la voce, come sempre
    shop(false, ['privacy_policy' => 'field:billing_newsletter', 'cookie_policy' => 'field:billing_newsletter']); $id = $order(['meta' => ['_avacy_consent_ticked' => ['billing_newsletter']]]);
    check('riserva: privacy e cookie su una casella spuntata fuori canale', $thanks($id)[0]['consent_features'] ?? null, ['privacy_policy', 'cookie_policy', 'newsletter']);
    // esclusioni prima della riga senza voci
    shop(false, ['privacy_policy' => 'field:billing_newsletter', 'cookie_policy' => 'field:billing_newsletter']); $id = $order(['via' => 'admin']);
    check('riserva senza voci: ordine dall\'amministratore, nulla', count($thanks($id)), 0);
    shop(false, ['privacy_policy' => 'field:billing_newsletter', 'cookie_policy' => 'field:billing_newsletter']); $id = $order(['via' => '']);
    check('riserva senza voci: ordine da codice senza canale, nulla', count($thanks($id)), 0);
    shop(false, ['privacy_policy' => 'field:billing_newsletter', 'cookie_policy' => 'field:billing_newsletter']); $id = $order(['via' => 'mia-app']);
    check('riserva senza voci: app con canale proprio, nulla', count($thanks($id)), 0);

    // ordini nati prima di questa versione
    shop(); $since(time() - 600); $id = $order(['created' => time() - 1200]);
    check('riserva: nato prima, senza segni della 1.5.x (la 1.5.x lo ha registrato), nulla', count($thanks($id)), 0);
    shop(); $since(time() - 600); $id = $order(['via' => 'checkout', 'created' => time() - 1200, 'meta' => ['_avacy_ticked_boxes' => ['billing_newsletter', 'terms']]]);
    $b = $thanks($id);
    check('riserva: in volo dalla 1.5.x, spunte vere senza Termini', [count($b), $b[0]['consent_features'] ?? null], [1, [...ACK, 'newsletter']]);
    shop(); $since(time() - 600); $id = $order(['via' => 'checkout', 'created' => time() - 1200, 'meta' => ['_avacy_ticked_boxes' => []]]);
    check('riserva: in volo dalla 1.5.x senza spunte, presa visione', $thanks($id)[0]['consent_features'] ?? null, ACK);
    // il segno della 1.5.x non basta: anche l'ordine in volo deve venire dal checkout
    foreach (['', 'mia-app', 'rest-api'] as $via) {
        shop(); $since(time() - 600); $id = $order(['via' => $via, 'created' => time() - 1200, 'meta' => ['_avacy_ticked_boxes' => ['billing_newsletter']]]);
        check("riserva: in volo dalla 1.5.x con canale «{$via}», nulla", count($thanks($id)), 0);
    }
    shop(); $since(time() - 600); $id = $order(['created' => time() - 60]);
    check('riserva: nato dopo, parte', count($thanks($id)), 1);
    // Termini collegati a un'altra casella, spuntata nella 1.5.x: i Termini restano fuori, la casella no
    shop(true, ['terms_and_conditions' => 'field:billing_newsletter']); $id = $order(['via' => 'checkout', 'meta' => ['_avacy_ticked_boxes' => ['billing_newsletter']]]);
    check('riserva: Termini su un\'altra casella, mai i Termini', $thanks($id)[0]['consent_features'] ?? null, [...ACK, 'newsletter']);

    // archivio giu': nuovi tentativi con lo stesso uuid, poi la nota sull'ordine
    shop(); $GLOBALS['t']['responses'] = [503]; $id = $order(); $b = $thanks($id);
    check('riserva: archivio giu\', in coda a 1 minuto', [$fb($id)['status'], array_slice(end($GLOBALS['t']['scheduled']), 0, 2)], ['queued', [60, Woo::FALLBACK_HOOK]]);
    check('riserva: archivio giu\', la ricarica non rimette in coda', [count($thanks($id, false)), $GLOBALS['t']['page_requests']], [0, 0]);
    $GLOBALS['t']['responses'] = [500, 'wp_error', 500];
    foreach ([1, 2, 3] as $_) {
        Woo::sendFallback($id, Woo::fallbackUuid($id));
    }
    $uuids = array_unique(array_map(function ($r) { return $r['args']['body']['uuid']; }, $GLOBALS['t']['requests']));
    check('riserva: tentativi finiti, stesso uuid, non inviata e una nota', [array_values($uuids), $fb($id)['status'], $GLOBALS['t']['orders'][$id]['notes']], [[Woo::fallbackUuid($id)], 'not_sent', ['Avacy: consent not recorded (code 500).']]);
    check('riserva: subito, poi 1, 10, 60 minuti', delays(), [0, 60, 600, 3600]);
    shop(); $GLOBALS['t']['responses'] = [401]; $id = $order(); $thanks($id);
    check('riserva: 401, non inviata subito, nota', [$fb($id)['status'], $GLOBALS['t']['orders'][$id]['notes']], ['not_sent', ['Avacy: consent not recorded (code 401).']]);
    shop(); unset($GLOBALS['t']['options']['avacy_api_token']); $id = $order(); $thanks($id);
    check('riserva: non configurato, nessuna nota', [$fb($id)['status'], $GLOBALS['t']['orders'][$id]['notes']], ['not_configured', []]);
    shop(); $GLOBALS['t']['responses'] = [409]; $id = $order(); $thanks($id);
    check('riserva: 409 vale inviata', $fb($id)['status'], 'sent');
    // switch spento mentre e' in coda
    shop(); $id = $order(); $thanks($id, false);
    $GLOBALS['t']['options']['avacy_woocommerce_checkout_form__radio_enabled'] = 'off';
    Woo::sendFallback($id, Woo::fallbackUuid($id));
    check('riserva: switch spento prima dell\'invio, non parte', [count($GLOBALS['t']['requests']), $fb($id)['status']], [0, 'not_sent']);
    // un tentativo con un uuid diverso (vecchio o copiato) non parte
    shop(); $id = $order(); $thanks($id, false);
    Woo::sendFallback($id, Woo::uuid($id, 1));
    check('riserva: tentativo con un altro uuid, non parte', count($GLOBALS['t']['requests']), 0);
    // «in corso» interrotto: scaduto si riprende alla ricarica, non scaduto no
    shop(); $id = $order(); $thanks($id, false);
    $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_fallback']['status'] = 'sending';
    $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_fallback']['until'] = time() + 60;
    check('riserva: in corso non scaduto, la ricarica non invia', count($thanks($id)), 0);
    $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_fallback']['until'] = time() - 1;
    $b = $thanks($id);
    check('riserva: in corso scaduto, ripresa con lo stesso uuid', [count($b), $b[0]['uuid'] ?? null], [1, Woo::fallbackUuid($id)]);

    // errori: mai la pagina di ringraziamento rotta
    shop(); $id = $order(); $GLOBALS['t']['throw_in_meta'] = true; $threw = false;
    try { Woo::thankYou($id); Woo::sendFallback($id, Woo::fallbackUuid($id)); } catch (\Throwable $e) { $threw = true; }
    check('riserva: errore nel leggere l\'ordine, la pagina si apre', $threw, false);
    shop(); $id = $order(); $GLOBALS['t']['throw_in_send'] = true; $threw = false;
    try { $thanks($id); } catch (\Throwable $e) { $threw = true; }
    check('riserva: errore nell\'invio, in coda e nessun errore', [$threw, $fb($id)['status']], [false, 'queued']);
    shop(); $GLOBALS['t']['fields'] = null; $id = $order(); $threw = false;
    try { $b = $thanks($id); } catch (\Throwable $e) { $threw = true; }
    check('riserva: campi del checkout non leggibili, parte lo stesso', [$threw, count($b)], [false, 1]);
    $threw = false;
    try { Woo::thankYou(0); Woo::thankYou(null); } catch (\Throwable $e) { $threw = true; }
    check('riserva: ordine assente, nessun errore', $threw, false);

    // dati della persona: mai sull'ordine
    shop(); foreach (['first_name', 'phone'] as $f) { $GLOBALS['t']['options']['avacy_form_field_wc_' . $f] = 'on'; }
    $id = $order(); $GLOBALS['t']['orders'][$id]['billing'] += ['first_name' => 'Luca', 'phone' => '3330000000'];
    $GLOBALS['t']['responses'] = [503]; $b = $thanks($id);
    check('riserva: dati nel corpo, non sull\'ordine', [count($b[0]['consent_data']), array_values(array_filter(['luca@example.com', 'Luca', '3330000000', '203.0.113.9'], function ($v) use ($id) { return strpos(json_encode($GLOBALS['t']['orders'][$id]['meta']), $v) !== false; }))], [3, []]);

    // prova del clic: gli stessi extra, senza dati della persona
    shop(); $GLOBALS['t']['privacy_page'] = 3; $GLOBALS['t']['terms_page'] = 4; $GLOBALS['t']['modified'] = [3 => '2026-01-02T03:04:05Z', 4 => '2026-02-03T04:05:06Z'];
    [, $b] = click(['terms' => 'on']);
    $html = json_decode($b[0]['html_form']);
    check('prova del clic: versione, ora e date delle pagine', [strpos($html, 'data-avacy-plugin="9.9.9"') !== false, (bool) preg_match('/data-avacy-time="\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ"/', $html), strpos($html, 'data-avacy-privacy-modified="2026-01-02T03:04:05Z" data-avacy-terms-modified="2026-02-03T04:05:06Z"') !== false], [true, true, true]);
    check('prova del clic: nessun segno della riserva', strpos($html, 'order-confirmation'), false);
    shop(); [, $b] = click(['terms' => 'on']);
    check('prova del clic: senza pagine, nessuna data di modifica', strpos(json_decode($b[0]['html_form']), 'modified'), false);

    // --- doppio clic mentre il primo invio e' in corso ---
    shop();
    [$id] = click(['terms' => 'on'], ['channel' => 'wc_ajax_checkout']);
    $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send']['status'] = 'sending';
    $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send']['until'] = time() + 60;
    unset($GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_sent']);
    [, $b] = click(['terms' => 'on'], ['order' => $id]);
    check('doppio clic: doppio clic, un solo invio', count($b), 0);
    // invio in corso scaduto: il nuovo clic riprova con lo stesso uuid
    $uuid = state($id)['uuid'];
    $GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send']['until'] = time() - 1;
    [, $b] = click(['terms' => 'on'], ['order' => $id]);
    check('doppio clic: invio in corso scaduto, stesso uuid', $b[0]['uuid'] ?? null, $uuid);

    // --- ordine ripreso ---
    shop();
    [$id, $b1] = click(['terms' => 'on']);
    [, $b] = click(['terms' => 'on'], ['order' => $id]);
    check('ordine ripreso: nuovo clic uguale, nessun invio', count($b), 0);
    [, $b] = click(['terms' => 'on', 'billing_newsletter' => '1'], ['order' => $id]);
    check('ordine ripreso: spunte cambiate, secondo invio', voices($b[0])[0], [...ACK, 'newsletter', 'terms_and_conditions']);
    check('ordine ripreso: uuid nuovo', $b[0]['uuid'] !== $b1[0]['uuid'], true);
    check('ordine ripreso: numero progressivo', state($id)['seq'], 2);
    [, $b] = click(['terms' => 'on'], ['order' => $id]);
    check('ordine ripreso: A-B-A, terzo invio (vale il piu\' recente)', [count($b), state($id)['seq']], [1, 3]);
    [, $b] = click(['terms' => 'on'], ['order' => $id, 'email' => 'maria.rossi@example.com']);
    check('ordine ripreso: email corretta, nuovo invio', $b[0]['identifier'] ?? null, 'maria.rossi@example.com');

    // --- archivio giu', nuovi tentativi con lo stesso uuid ---
    shop();
    $GLOBALS['t']['responses'] = ['wp_error'];
    [$id, $b] = click(['terms' => 'on']);
    check('archivio giu\': in coda', state($id)['status'], 'queued');
    check('archivio giu\': primo tentativo a 1 minuto', delays(), [60]);
    $GLOBALS['t']['responses'] = [503];
    Woo::retry($id, $b[0]['uuid']);
    check('archivio giu\': secondo tentativo a 10 minuti', delays(), [60, 600]);
    $GLOBALS['t']['responses'] = [429];
    Woo::retry($id, $b[0]['uuid']);
    $GLOBALS['t']['responses'] = [201];
    Woo::retry($id, $b[0]['uuid']);
    check('archivio giu\': al primo 2xx inviato', state($id)['status'], 'sent');
    check('archivio giu\': stesso uuid in tutti i tentativi', array_unique(array_map(function($r) { return $r['args']['body']['uuid']; }, $GLOBALS['t']['requests'])), [$b[0]['uuid']]);
    check('archivio giu\': stesso corpo nei tentativi', $GLOBALS['t']['requests'][3]['args']['body'], $b[0]);
    Woo::retry($id, $b[0]['uuid']);
    check('archivio giu\': un tentativo in piu\' dopo l\'invio non parte', count($GLOBALS['t']['requests']), 4);
    [, $b] = click(['terms' => 'on'], ['order' => $id]);
    check('archivio giu\': dopo l\'invio, nuovo clic uguale non invia', count($b), 0);

    shop();
    $GLOBALS['t']['responses'] = [500, 500, 500, 500];
    [$id, $b] = click(['terms' => 'on']);
    foreach ([1, 2, 3] as $i) {
        Woo::retry($id, $b[0]['uuid']);
    }
    check('archivio giu\': tentativi finiti, non inviato', [state($id)['status'], count($GLOBALS['t']['requests'])], ['not_sent', 4]);
    $GLOBALS['t']['responses'] = [201];
    [, $b2] = click(['terms' => 'on'], ['order' => $id]);
    check('archivio giu\': nuovo clic dopo «non inviato», stesso uuid', $b2[0]['uuid'] ?? null, $b[0]['uuid']);

    // in coda e nuovo clic uguale: si riprova subito con lo stesso uuid e si annulla il tentativo programmato
    shop();
    $GLOBALS['t']['responses'] = ['wp_error'];
    [$id, $b] = click(['terms' => 'on']);
    [, $b2] = click(['terms' => 'on'], ['order' => $id]);
    check('in coda, nuovo clic uguale: subito, stesso uuid', $b2[0]['uuid'] ?? null, $b[0]['uuid']);
    check('in coda, nuovo clic uguale: tentativo annullato', $GLOBALS['t']['unscheduled'], [[$id, $b[0]['uuid']]]);
    // un tentativo vecchio di un invio superato non parte
    shop();
    $GLOBALS['t']['responses'] = ['wp_error'];
    [$id, $b] = click(['terms' => 'on']);
    click(['terms' => 'on', 'billing_newsletter' => '1'], ['order' => $id]);
    $n = count($GLOBALS['t']['requests']);
    Woo::retry($id, $b[0]['uuid']);
    check('tentativo di un invio superato: non parte', count($GLOBALS['t']['requests']), $n);
    // anche se il nuovo invio e' a sua volta in coda
    shop();
    $GLOBALS['t']['responses'] = ['wp_error', 'wp_error'];
    [$id, $b] = click(['terms' => 'on']);
    click(['terms' => 'on', 'billing_newsletter' => '1'], ['order' => $id]);
    $n = count($GLOBALS['t']['requests']);
    Woo::retry($id, $b[0]['uuid']);
    check('tentativo superato con il nuovo invio in coda: non parte', count($GLOBALS['t']['requests']), $n);

    // A inviato, B in coda, poi di nuovo A: B non deve piu' partire (vale l'ultima scelta)
    shop();
    [$id, $bA] = click(['terms' => 'on']);
    $GLOBALS['t']['responses'] = [503];
    [, $bB] = click(['terms' => 'on', 'billing_newsletter' => '1'], ['order' => $id]);
    [, $b] = click(['terms' => 'on'], ['order' => $id]);
    check('A-B(in coda)-A: nessun nuovo invio', count($b), 0);
    check('A-B(in coda)-A: coda di B annullata', $GLOBALS['t']['unscheduled'], [[$id, $bB[0]['uuid']]]);
    $n = count($GLOBALS['t']['requests']);
    Woo::retry($id, $bB[0]['uuid']);
    check('A-B(in coda)-A: il tentativo di B non parte', count($GLOBALS['t']['requests']), $n);
    [, $b] = click(['terms' => 'on', 'billing_newsletter' => '1'], ['order' => $id]);
    check('A-B-A-B: B riparte con lo stesso uuid, l archivio puo averlo gia', [count($b), $b[0]['uuid'] ?? null], [1, $bB[0]['uuid']]);

    // --- 409 (l'archivio ha gia' quel uuid) = inviato ---
    shop();
    $GLOBALS['t']['responses'] = [409];
    [$id] = click(['terms' => 'on']);
    check('409 vale inviato', state($id)['status'], 'sent');

    // --- chiave sbagliata ---
    shop();
    $GLOBALS['t']['responses'] = [401];
    [$id] = click(['terms' => 'on']);
    check('chiave sbagliata: 401 non inviato, nessun tentativo', [state($id)['status'], count($GLOBALS['t']['scheduled'])], ['not_sent', 0]);
    shop();
    $GLOBALS['t']['responses'] = [422];
    [$id] = click(['terms' => 'on']);
    check('422 non inviato', state($id)['status'], 'not_sent');

    // non configurato
    shop();
    unset($GLOBALS['t']['options']['avacy_api_token']);
    [$id, $b] = click(['terms' => 'on']);
    check('non configurato: nessuna richiesta', [count($GLOBALS['t']['requests']), state($id)['status']], [0, 'not_configured']);

    // switch spento al momento del nuovo tentativo
    shop();
    $GLOBALS['t']['responses'] = ['wp_error'];
    [$id, $b] = click(['terms' => 'on']);
    $GLOBALS['t']['options']['avacy_woocommerce_checkout_form__radio_enabled'] = 'off';
    Woo::retry($id, $b[0]['uuid']);
    check('switch spento al nuovo tentativo: stop', [count($GLOBALS['t']['requests']), state($id)['status']], [1, 'not_sent']);

    // --- gruppo account ---
    shop();
    $GLOBALS['t']['logged_in'] = true;
    [, $b] = click(['terms' => 'on']);
    check('gruppo account: accesso fatto, marketing non chiesto', voices($b[0])[1], [...ACK, 'newsletter', 'terms_and_conditions']);
    shop();
    $GLOBALS['t']['logged_in'] = true;
    $GLOBALS['t']['reg_required'] = true;
    [, $b] = click(['terms' => 'on', 'createaccount' => '1']);
    check('gruppo account: accesso fatto anche con createaccount e registrazione obbligatoria', voices($b[0])[1], [...ACK, 'newsletter', 'terms_and_conditions']);
    shop();
    [, $b] = click(['terms' => 'on', 'createaccount' => '1']);
    check('gruppo account: crea l\'account, marketing negato', voices($b[0])[1], [...ACK, 'newsletter', 'marketing', 'terms_and_conditions']);
    shop();
    [, $b] = click(['terms' => 'on']);
    check('gruppo account: non crea l\'account, marketing non chiesto', voices($b[0])[1], [...ACK, 'newsletter', 'terms_and_conditions']);
    shop();
    $GLOBALS['t']['reg_required'] = true;
    [, $b] = click(['terms' => 'on']);
    check('gruppo account: registrazione obbligatoria, marketing negato', voices($b[0])[1], [...ACK, 'newsletter', 'marketing', 'terms_and_conditions']);
    shop();
    $GLOBALS['t']['reg_enabled'] = false;
    $GLOBALS['t']['reg_required'] = true;
    [, $b] = click(['terms' => 'on']);
    check('gruppo account: registrazione spenta, campi account non stampati', voices($b[0])[1], [...ACK, 'newsletter', 'terms_and_conditions']);

    // --- rinnovo con i dati copiati dall'ordine iniziale ---
    shop();
    [$first] = click(['terms' => 'on']);
    $renewal = new \WC_Order();
    $renewal->meta = $GLOBALS['t']['orders'][$first]['meta'];
    $renewalId = $renewal->save();
    $GLOBALS['t']['actions'] = [];
    Woo::sendAtClick($renewalId, [], $renewal);
    check('rinnovo: rinnovo automatico, dati copiati: nessun invio', count($GLOBALS['t']['requests']), 1);
    [, $b] = click(['terms' => 'on'], ['order' => $renewalId]);
    check('rinnovo: rinnovo pagato a mano, stesso consenso del primo ordine: invio', count($b), 1);
    check('rinnovo: uuid diverso dal primo ordine', $b[0]['uuid'] !== $GLOBALS['t']['requests'][0]['args']['body']['uuid'], true);

    // --- switch spento ---
    shop();
    $GLOBALS['t']['options']['avacy_woocommerce_checkout_form__radio_enabled'] = 'off';
    [, $b] = click(['terms' => 'on', 'billing_newsletter' => '1']);
    check('switch spento', count($b), 0);

    // --- caselle di altri plugin ---
    define('MAILPOET_VERSION', '5.45.2');
    define('MC4WP_VERSION', '4.15.0');
    define('MAILCHIMP_WOOCOMMERCE_NEWSLETTER_VERSION', '1.0.0');
    shop(true, ['marketing' => 'field:mailpoet_woocommerce_checkout_optin']);
    [, $b] = click(['terms' => 'on', 'mailpoet_woocommerce_checkout_optin_present' => '1']);
    check('altri plugin: MailPoet stampata e non spuntata, marketing negato', voices($b[0]), [[...ACK, 'terms_and_conditions'], [...ACK, 'newsletter', 'marketing', 'terms_and_conditions']]);
    shop(true, ['marketing' => 'field:mailpoet_woocommerce_checkout_optin']);
    [, $b] = click(['terms' => 'on']);
    check('altri plugin: MailPoet non stampata, marketing non chiesto', voices($b[0])[1], [...ACK, 'newsletter', 'terms_and_conditions']);
    shop(true, ['marketing' => 'field:_mc4wp_subscribe_woocommerce']);
    [, $b] = click(['terms' => 'on', '_mc4wp_subscribe_woocommerce' => '0']);
    check('altri plugin: MC4WP stampata (campo 0) e non spuntata, marketing negato', voices($b[0]), [[...ACK, 'terms_and_conditions'], [...ACK, 'newsletter', 'marketing', 'terms_and_conditions']]);
    shop(true, ['marketing' => 'field:_mc4wp_subscribe_woocommerce']);
    [, $b] = click(['terms' => 'on', '_mc4wp_subscribe_woocommerce' => '1']);
    check('altri plugin: MC4WP spuntata, marketing accettato', voices($b[0])[0], [...ACK, 'marketing', 'terms_and_conditions']);
    shop(true, ['marketing' => 'field:mailchimp_woocommerce_newsletter']);
    [, $b] = click(['terms' => 'on']);
    check('altri plugin: Mailchimp for WC non spuntata, marketing non chiesto', voices($b[0])[1], [...ACK, 'newsletter', 'terms_and_conditions']);
    shop(true, ['marketing' => 'field:mailchimp_woocommerce_newsletter']);
    [, $b] = click(['terms' => 'on', 'mailchimp_woocommerce_newsletter' => '1']);
    check('altri plugin: Mailchimp for WC spuntata, marketing accettato', voices($b[0]), [[...ACK, 'marketing', 'terms_and_conditions'], [...ACK, 'newsletter', 'marketing', 'terms_and_conditions']]);

    // --- Nessuna voce mostrata: nessun invio ---
    // privacy e cookie su una casella di spedizione non mostrata, le altre su «nessun campo»
    shop(false, ['privacy_policy' => 'field:shipping_profiling', 'cookie_policy' => 'field:shipping_profiling', 'newsletter' => 'none', 'profiling' => 'none', 'marketing' => 'none']);
    [, $b] = click([]);
    check('nessuna voce mostrata: nessun invio', count($b), 0);

    // --- Prova html_form: solo la parte del consenso, senza dati personali ---
    shop();
    [, $b] = click(['terms' => 'on', 'billing_newsletter' => '1', 'billing_email' => 'maria@example.com']);
    $html = json_decode($b[0]['html_form']);
    check('html_form senza email', strpos($html, 'maria@example.com'), false);
    check('html_form con la newsletter spuntata', strpos($html, 'name="billing_newsletter" disabled checked') !== false, true);
    check('html_form con i Termini', strpos($html, 'Accetto i termini') !== false, true);
    check('html_form senza caselle non mostrate', strpos($html, 'shipping_profiling'), false);
    check('corpo: chiavi', array_keys($b[0]), ['ip_address', 'consent_type', 'optin', 'consent_data', 'identifier', 'source', 'consent_features', 'html_form', 'features_shown', 'uuid']);
    check('consent_data: solo i campi scelti', $b[0]['consent_data'], [['label' => 'email', 'value' => 'maria@example.com']]);

    // --- Un errore del plugin non blocca mai l'ordine ---
    shop();
    $GLOBALS['t']['throw_in_send'] = true;
    $threw = false;
    try {
        click(['terms' => 'on']);
    } catch (\Throwable $e) {
        $threw = true;
    }
    check('errore nell\'invio: l\'ordine prosegue', $threw, false);
    shop();
    $GLOBALS['t']['fields'] = null; // campi non leggibili
    $threw = false;
    try {
        [, $b] = click(['terms' => 'on']);
    } catch (\Throwable $e) {
        $threw = true;
    }
    check('campi del checkout non leggibili: l\'ordine prosegue', $threw, false);

    // --- dati della persona: mai sull'ordine dopo un esito definitivo ---
    $person = ['first_name' => 'Carla', 'last_name' => 'Bianchi', 'email' => 'carla.bianchi@example.com', 'phone' => '3331234567'];
    $leaks = function (int $id) use ($person) : array {
        $text = json_encode($GLOBALS['t']['orders'][$id]['meta'] ?? []);
        return array_values(array_filter(array_merge(array_values($person), ['203.0.113.7']), function ($v) use ($text) { return strpos($text, $v) !== false; }));
    };
    $personShop = function () : void {
        shop();
        foreach (['first_name', 'last_name', 'phone'] as $f) {
            $GLOBALS['t']['options']['avacy_form_field_wc_' . $f] = 'on';
        }
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    };
    $personClick = function (array $opts = []) use ($person) : array {
        return click(['terms' => 'on'], $opts + ['billing' => $person, 'email' => $person['email']]);
    };
    $personShop();
    [$id, $b] = $personClick();
    check('dati: il corpo inviato li contiene', [$b[0]['identifier'], $b[0]['ip_address'], count($b[0]['consent_data'])], [$person['email'], '203.0.113.7', 4]);
    check('dati: inviato, nessun dato della persona sull\'ordine', [state($id)['status'], $leaks($id)], ['sent', []]);
    check('dati: restano uuid, numero e impronta', [state($id)['uuid'], state($id)['seq'], strlen(state($id)['fingerprint'])], [$b[0]['uuid'], 1, 64]);
    $fp = state($id)['fingerprint'];
    check('dati: impronta non ricavabile dall\'email senza la chiave del sito', in_array($fp, [md5((string) json_encode([[...ACK, 'terms_and_conditions'], [...ACK, 'newsletter', 'terms_and_conditions'], $person['email']])), hash('sha256', (string) json_encode([[...ACK, 'terms_and_conditions'], [...ACK, 'newsletter', 'terms_and_conditions'], $person['email']]))], true), false);
    $personShop();
    $GLOBALS['t']['salt'] = 'altro-sito';
    [$id2] = $personClick();
    check('dati: con un\'altra chiave del sito l\'impronta cambia', state($id2)['fingerprint'] !== $fp, true);
    [, $b2] = $personClick(['order' => $id]);
    check('dati: ordine ripreso dopo l\'invio, nessun doppione', count($b2), 0);
    [, $b2] = click(['terms' => 'on', 'billing_newsletter' => '1'], ['order' => $id, 'billing' => $person, 'email' => $person['email']]);
    check('dati: spunte cambiate, nuovo invio con i dati e poi di nuovo nulla sull\'ordine', [count($b2), $b2[0]['identifier'] ?? null, $leaks($id)], [1, $person['email'], []]);
    foreach ([[401], [422], [500, 500, 500, 500]] as $codes) {
        $personShop();
        $GLOBALS['t']['responses'] = $codes;
        [$id, $b] = $personClick();
        foreach (array_slice($codes, 1) as $_) {
            Woo::retry($id, $b[0]['uuid']);
        }
        check('dati: non inviato (' . implode(',', $codes) . '), nulla sull\'ordine', [state($id)['status'], $leaks($id)], ['not_sent', []]);
    }
    $personShop();
    unset($GLOBALS['t']['options']['avacy_api_token']);
    [$id] = $personClick();
    check('dati: non configurato, nulla sull\'ordine', [state($id)['status'], $leaks($id)], ['not_configured', []]);
    // in coda: il corpo resta finche' serve ai nuovi tentativi, poi sparisce
    $personShop();
    $GLOBALS['t']['responses'] = ['wp_error'];
    [$id, $b] = $personClick();
    check('dati: in coda, nessun dato della persona sull\'ordine', [state($id)['status'], $leaks($id)], ['queued', []]);
    $during = $GLOBALS['t']['requests'][0]['meta'];
    check('dati: durante l\'invio («in corso»), nessun dato sull\'ordine', array_values(array_filter([$person['email'], $person['last_name'], $person['phone'], '203.0.113.7'], function ($v) use ($during) { return strpos($during, $v) !== false; })), []);
    $GLOBALS['t']['responses'] = [503];
    Woo::retry($id, $b[0]['uuid']);
    check('dati: ancora in coda dopo un 503', state($id)['status'], 'queued');
    Woo::retry($id, $b[0]['uuid']);
    $last = end($GLOBALS['t']['requests'])['args']['body'];
    check('dati: timeout e poi riuscito, stesso uuid e stesso corpo ricostruito dall\'ordine', $last, $b[0]);
    check('dati: dopo il nuovo tentativo riuscito, nulla sull\'ordine', [state($id)['status'], $leaks($id)], ['sent', []]);
    [, $b2] = $personClick(['order' => $id]);
    check('dati: ordine ripreso dopo il nuovo tentativo, nessun doppione', count($b2), 0);
    // A inviato, B in coda, di nuovo A: B superato, il suo corpo non resta
    $personShop();
    [$id] = $personClick();
    $GLOBALS['t']['responses'] = [503];
    click(['terms' => 'on', 'billing_newsletter' => '1'], ['order' => $id, 'billing' => $person, 'email' => $person['email']]);
    $personClick(['order' => $id]);
    check('dati: invio superato, nulla sull\'ordine', [state($id)['status'], $leaks($id)], ['superseded', []]);
    // switch spento mentre e' in coda
    $personShop();
    $GLOBALS['t']['responses'] = ['wp_error'];
    [$id, $b] = $personClick();
    $GLOBALS['t']['options']['avacy_woocommerce_checkout_form__radio_enabled'] = 'off';
    Woo::retry($id, $b[0]['uuid']);
    check('dati: switch spento in coda, nulla sull\'ordine', [state($id)['status'], $leaks($id)], ['not_sent', []]);
    // errore dentro l'invio: va in coda come un errore di rete, non resta «in corso»
    $personShop();
    $GLOBALS['t']['throw_in_send'] = true;
    [$id] = $personClick();
    check('dati: errore dentro l\'invio, in coda', state($id)['status'], 'queued');
    unset($_SERVER['REMOTE_ADDR']);

    // --- il nuovo tentativo ricostruisce dall'ordine ---
    $personShop();
    $GLOBALS['t']['responses'] = ['wp_error'];
    [$id, $b] = $personClick();
    check('ricostruito: primo invio con l\'IP dell\'ordine e timeout di 3 s', [$b[0]['ip_address'], $GLOBALS['t']['requests'][0]['args']['timeout']], ['203.0.113.7', 3]);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.9'; // il cron gira da un altro indirizzo
    $GLOBALS['t']['orders'][$id]['billing']['phone'] = '3339999999'; // l'amministratore corregge il telefono
    Woo::retry($id, $b[0]['uuid']);
    $r = end($GLOBALS['t']['requests']);
    check('ricostruito: timeout di 10 s nel nuovo tentativo', $r['args']['timeout'], 10);
    check('ricostruito: IP dell\'ordine, non quello del cron', $r['args']['body']['ip_address'], '203.0.113.7');
    $expected = $b[0];
    $expected['consent_data'] = array_map(function ($f) { return $f['label'] === 'phone' ? ['label' => 'phone', 'value' => '3339999999'] : $f; }, $b[0]['consent_data']);
    check('ricostruito: uguale al primo salvo il dato corretto sull\'ordine', $r['args']['body'], $expected);
    // il campo identificativo cambiato nel pannello dopo il clic: il nuovo tentativo usa quello del clic
    $personShop();
    $GLOBALS['t']['options'][\Jumpgroup\Avacy\SendFormsToConsentSolution::identifierOptionName(TYPE, '')] = 'phone';
    $GLOBALS['t']['responses'] = ['wp_error'];
    [$id, $b] = $personClick();
    $GLOBALS['t']['options'][\Jumpgroup\Avacy\SendFormsToConsentSolution::identifierOptionName(TYPE, '')] = 'last_name';
    unset($GLOBALS['t']['options']['avacy_form_field_wc_phone']);
    Woo::retry($id, $b[0]['uuid']);
    check('ricostruito: campi e identificativo scelti al clic', end($GLOBALS['t']['requests'])['args']['body'], $b[0]);
    check('identificativo scelto «telefono»: parte il telefono, al clic e nel nuovo tentativo', [$b[0]['identifier'], end($GLOBALS['t']['requests'])['args']['body']['identifier']], [$person['phone'], $person['phone']]);
    // stato senza le scelte del clic (dato rovinato): stop, senza errori
    $personShop();
    $GLOBALS['t']['responses'] = ['wp_error'];
    [$id, $b] = $personClick();
    unset($GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send']['consent']);
    Woo::retry($id, $b[0]['uuid']);
    check('ricostruito: senza scelte salvate, non inviato', [state($id)['status'], count($GLOBALS['t']['requests'])], ['not_sent', 1]);
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';

    // un altro plugin corregge la fatturazione dopo il nostro aggancio, prima del salvataggio: primo invio e nuovo tentativo uguali
    $personShop();
    $GLOBALS['t']['responses'] = ['wp_error'];
    $GLOBALS['t']['actions'] = ['wc_ajax_checkout'];
    $_POST = ['terms' => 'on', 'terms-field' => '1'];
    $o = new \WC_Order();
    $o->billing = $person;
    Woo::captureClick($o, ['ship_to_different_address' => false, 'createaccount' => 0, 'terms-field' => 1]);
    $o->billing['phone'] = '+39 333 1234567';
    $id = $o->save();
    Woo::sendAtClick($id, [], $o);
    $first = end($GLOBALS['t']['requests'])['args']['body'];
    Woo::retry($id, $first['uuid']);
    check('dato corretto da un altro plugin dopo il clic: primo invio dall\'ordine salvato, nuovo tentativo identico', [in_array(['label' => 'phone', 'value' => '+39 333 1234567'], $first['consent_data'], true), end($GLOBALS['t']['requests'])['args']['body']], [true, $first]);

    // l'account creato al clic: WooCommerce fa entrare la persona prima di creare l'ordine, il gruppo account era a video
    shop();
    $GLOBALS['t']['logged_in'] = false;
    Woo::rememberLogin();
    $GLOBALS['t']['logged_in'] = true;
    [, $b] = click(['terms' => 'on', 'createaccount' => '1']);
    check('account creato al clic: marketing mostrato e negato', voices($b[0]), [[...ACK, 'terms_and_conditions'], [...ACK, 'newsletter', 'marketing', 'terms_and_conditions']]);
    // clic successivo senza l'aggancio, persona gia' dentro e registrazione obbligatoria: il ricordo vecchio non deve valere
    $GLOBALS['t']['reg_required'] = true;
    [, $b] = click(['terms' => 'on'], ['order' => null]);
    check('il ricordo dell\'accesso vale una sola volta: dopo, accesso fatto', voices($b[0])[1], [...ACK, 'newsletter', 'terms_and_conditions']);
    // l'aggancio che ricorda l'accesso: su woocommerce_checkout_process, che WooCommerce lancia prima di creare l'account
    $GLOBALS['hooks'] = [];
    Woo::listen();
    check('accesso ricordato prima della lettura del modulo', $GLOBALS['hooks']['woocommerce_checkout_process'] ?? null, [[[Woo::class, 'rememberLogin'], 10]]);
    // lanciato davvero: senza aggancio l'account creato al clic nasconderebbe il gruppo
    shop();
    $GLOBALS['t']['logged_in'] = false;
    foreach ($GLOBALS['hooks']['woocommerce_checkout_process'] ?? [] as [$cb]) {
        $cb();
    }
    $GLOBALS['t']['logged_in'] = true;
    [, $b] = click(['terms' => 'on', 'createaccount' => '1']);
    check('aggancio lanciato: marketing mostrato all\'account creato al clic', voices($b[0])[1], [...ACK, 'newsletter', 'marketing', 'terms_and_conditions']);

    // --- si riprova ---
    shop();
    $GLOBALS['t']['responses'] = [408];
    [$id] = click(['terms' => 'on']);
    check('in coda, non definitivo', [state($id)['status'], state($id)['code'], count($GLOBALS['t']['scheduled'])], ['queued', 408, 1]);

    // --- nota sull'ordine quando il consenso non e' registrato ---
    $personShop();
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    $GLOBALS['t']['responses'] = [401];
    [$id] = $personClick();
    $notes = $GLOBALS['t']['orders'][$id]['notes'];
    check('nota: 401, codice nello stato e una nota', [state($id)['code'], $notes], [401, ['Avacy: consent not recorded (code 401).']]);
    check('nota: senza dati della persona', array_values(array_filter([$person['email'], $person['first_name'], $person['last_name'], $person['phone'], '203.0.113.7'], function ($v) use ($notes) { return strpos(json_encode($notes), $v) !== false; })), []);
    shop();
    [$id] = click(['terms' => 'on']);
    check('nota: invio riuscito, nessuna nota', $GLOBALS['t']['orders'][$id]['notes'], []);
    shop();
    $GLOBALS['t']['responses'] = [503];
    [$id, $b] = click(['terms' => 'on']);
    check('nota: in coda, ancora nessuna nota', $GLOBALS['t']['orders'][$id]['notes'], []);
    $GLOBALS['t']['responses'] = [500, 500, 500];
    foreach ([1, 2, 3] as $_) {
        Woo::retry($id, $b[0]['uuid']);
    }
    check('nota: tentativi finiti, una nota con l\'ultimo codice', [state($id)['status'], $GLOBALS['t']['orders'][$id]['notes']], ['not_sent', ['Avacy: consent not recorded (code 500).']]);
    shop();
    $GLOBALS['t']['responses'] = ['wp_error', 'wp_error', 'wp_error', 'wp_error'];
    [$id, $b] = click(['terms' => 'on']);
    foreach ([1, 2, 3] as $_) {
        Woo::retry($id, $b[0]['uuid']);
    }
    check('nota: archivio mai raggiungibile', $GLOBALS['t']['orders'][$id]['notes'], ['Avacy: consent not recorded (archive not reachable).']);
    shop();
    unset($GLOBALS['t']['options']['avacy_api_token']);
    [$id] = click(['terms' => 'on']);
    check('nota: plugin non collegato, nessuna nota', $GLOBALS['t']['orders'][$id]['notes'], []);

    // --- testo della privacy in html_form: solo con la pagina privacy, come WooCommerce ---
    shop(false);
    [, $b] = click([]);
    check('privacy: senza pagina privacy, niente testo', strpos(json_decode($b[0]['html_form']), 'Informativa'), false);
    shop(false);
    $GLOBALS['t']['privacy_page'] = 3;
    [, $b] = click([]);
    check('privacy: con la pagina privacy, il testo anche senza pagina Termini', strpos(json_decode($b[0]['html_form']), '<p>Informativa privacy</p>') !== false, true);

    // --- azienda e provincia: le chiavi dell'indirizzo di WooCommerce ---
    $names = array_column((new \ReflectionClassConstant(Woo::class, 'WC_CHECKOUT_DEFAULT_FIELDS'))->getValue(), 'name');
    check('campi: company e state al posto di company_name e province', [in_array('company', $names, true), in_array('state', $names, true), in_array('company_name', $names, true), in_array('province', $names, true)], [true, true, false, false]);
    shop();
    $GLOBALS['t']['options']['avacy_form_field_wc_company'] = 'on';
    $GLOBALS['t']['options']['avacy_form_field_wc_state'] = 'on';
    [, $b] = click(['terms' => 'on'], ['billing' => ['company' => 'Rossi srl', 'state' => 'RM']]);
    check('campi: azienda e provincia partono', $b[0]['consent_data'], [['label' => 'email', 'value' => 'maria@example.com'], ['label' => 'company', 'value' => 'Rossi srl'], ['label' => 'state', 'value' => 'RM']]);
    shop();
    $GLOBALS['t']['options']['avacy_form_field_wc_company_name'] = 'on';
    $GLOBALS['t']['options']['avacy_form_field_wc_province'] = 'on';
    [, $b] = click(['terms' => 'on'], ['billing' => ['company' => 'Rossi srl', 'state' => 'RM']]);
    check('campi: vecchie opzioni salvate, non partono e nessun errore', [count($b), $b[0]['consent_data']], [1, [['label' => 'email', 'value' => 'maria@example.com']]]);

    // --- uuid ---
    check('uuid stabile', Woo::uuid(7, 1), Woo::uuid(7, 1));
    check('uuid diverso per invio', Woo::uuid(7, 1) !== Woo::uuid(7, 2), true);
    check('uuid diverso per ordine', Woo::uuid(7, 1) !== Woo::uuid(8, 1), true);
    $ok = true;
    for ($i = 1; $i < 2000; $i++) {
        $ok = $ok && preg_match('/^[\da-f]{8}-[\da-f]{4}-[\da-f]{4}-[\da-f]{4}-[\da-f]{12}$/i', Woo::uuid($i, $i % 5 + 1)) === 1;
    }
    check('uuid accettato dalla regola del SaaS (2000 valori)', $ok, true);

    // --- esito della risposta ---
    $cases = [[201, 'sent'], [200, 'sent'], [409, 'sent'], [429, 'retry'], [500, 'retry'], [503, 'retry'], [401, 'failed'], [403, 'failed'], [404, 'failed'], [422, 'failed'], [302, 'failed']];
    foreach ($cases as [$code, $want]) {
        check("esito $code", Woo::outcome(['response' => ['code' => $code]]), $want);
    }
    check('esito WP_Error', Woo::outcome(new \WP_Error()), 'retry');
    check('esito non configurato', Woo::outcome(\Jumpgroup\Avacy\SendFormsToConsentSolution::NOT_CONFIGURED), 'not_configured');

    // --- «Collega ai webhook» ---
    $hook = 'avacy_woocommerce_checkout_form__webhooks';
    shop();
    [, $b] = click(['terms' => 'on']);
    check('webhook mai salvati: nessun campo, come prima', array_key_exists('send_to_webhooks', $b[0]), false);
    shop(); $GLOBALS['t']['options'][$hook] = 'off';
    [, $b] = click(['terms' => 'on']);
    check('webhook spenti: nessun campo', array_key_exists('send_to_webhooks', $b[0]), false);
    shop(); $GLOBALS['t']['options'][$hook] = 'on';
    [, $b] = click(['terms' => 'on']);
    check('webhook accesi: il campo parte', $b[0]['send_to_webhooks'] ?? null, 1);
    // nuovo tentativo dopo aver spento la spunta: stesso corpo del clic
    shop(); $GLOBALS['t']['options'][$hook] = 'on'; $GLOBALS['t']['responses'] = ['wp_error'];
    [$id, $b] = click(['terms' => 'on']);
    $GLOBALS['t']['options'][$hook] = 'off';
    Woo::retry($id, $b[0]['uuid']);
    check('webhook: il nuovo tentativo manda la scelta del clic', end($GLOBALS['t']['requests'])['args']['body'], $b[0]);
    // un invio in coda salvato prima di questa versione: senza la scelta, solo archivio
    shop(); $GLOBALS['t']['options'][$hook] = 'on'; $GLOBALS['t']['responses'] = ['wp_error'];
    [$id, $b] = click(['terms' => 'on']);
    unset($GLOBALS['t']['orders'][$id]['meta']['_avacy_consent_send']['consent']['webhooks']);
    Woo::retry($id, $b[0]['uuid']);
    check('webhook: invio in coda di prima, nessun campo', array_key_exists('send_to_webhooks', end($GLOBALS['t']['requests'])['args']['body']), false);
    // riserva: la scelta del form, come il clic
    shop(); $GLOBALS['t']['options'][$hook] = 'on'; $id = $order();
    check('webhook: la riserva manda il campo', $thanks($id)[0]['send_to_webhooks'] ?? null, 1);
    shop(); $id = $order();
    check('webhook: riserva senza spunta, nessun campo', array_key_exists('send_to_webhooks', $thanks($id)[0]), false);

    echo $failures ? "\n✘ $failures falliti su $count controlli\n" : "✔ tutti verdi su $count controlli\n";
    exit($failures ? 1 : 0);
}
