<?php
namespace Jumpgroup\Avacy\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use Jumpgroup\Avacy\ConsentFeatures;
use Jumpgroup\Avacy\Form;
use Jumpgroup\Avacy\Interfaces\Form as FormInterface;
use Jumpgroup\Avacy\SendFormsToConsentSolution;
use Jumpgroup\Avacy\FormSubmission;

/**
 * Checkout classico di WooCommerce. Il consenso parte al clic su «Effettua ordine», solo per gli ordini
 * nati dal canale del checkout classico (il modulo intero arriva al server).
 * Riserva: un ordine che arriva alla pagina di ringraziamento senza un clic registrato invia la sola presa
 * visione (mai un rifiuto, mai i Termini), in differita; senza voci note, una riga senza voci. Solo ordini del
 * checkout classico o a blocchi (canale «checkout» o «store-api»). Esclusi anche: pagamenti falliti, rinnovi,
 * personale del negozio, ordini oltre 24 ore e ordini nati prima di questa versione senza i segni della 1.5.x.
 */
class WooCommerceCheckoutForm implements FormInterface
{

    private const WC_CHECKOUT_DEFAULT_FIELDS = [
        [
            'name' => 'first_name',
            'type' => 'wc',
        ],
        [
            'name' => 'last_name',
            'type' => 'wc',
        ],
        [
            'name' => 'company',
            'type' => 'wc',
        ],
        [
            'name' => 'country',
            'type' => 'wc',
        ],
        [
            'name' => 'postcode',
            'type' => 'wc',
        ],
        [
            'name' => 'city',
            'type' => 'wc',
        ],
        [
            'name' => 'state',
            'type' => 'wc',
        ],
        [
            'name' => 'email',
            'type' => 'wc',
        ],
        [
            'name' => 'phone',
            'type' => 'wc',
        ]
    ];

    // Fixed id of the checkout in the dashboard: the option names (switch, fields) depend on it.
    // Keep it empty: sites that already saved the switch use it, and the fields need it empty
    // (the field names are read with only the leading underscores stripped).
    public const FORM_ID = '';

    private const TYPE = 'WooCommerce Checkout Form';

    // Sull'ordine: i dati calcolati al clic, lo stato dell'invio, l'impronta dell'ultimo invio riuscito (a parte,
    // cosi' una ripresa dell'ordine non la sovrascrive). Stato e impronta portano l'id dell'ordine: i dati
    // copiati su un altro ordine (per esempio un rinnovo) non contano.
    private const CLICK_META = '_avacy_consent_click';
    private const SEND_META = '_avacy_consent_send';
    private const SENT_META = '_avacy_consent_sent';

    public const RETRY_HOOK = 'avacy_wc_consent_retry';
    // Nuovi tentativi dopo un errore temporaneo, in secondi; poi stop.
    private const RETRY_DELAYS = [60, 600, 3600];
    // «Invio in corso» scade da solo: un invio interrotto non blocca l'ordine per sempre.
    private const LOCK_SECONDS = 120;
    // L'ordine aspetta l'archivio al massimo questo tempo; i nuovi tentativi girano dal cron e possono aspettare di piu'.
    private const TIMEOUT = 3;
    private const RETRY_TIMEOUT = 10;

    // Riserva: lo stato sull'ordine (con l'id dell'ordine, come lo stato del clic) e le spunte fuori dal canale classico.
    private const FALLBACK_META = '_avacy_consent_fallback';
    private const FALLBACK_TICKED_META = '_avacy_consent_ticked';
    // Il segno della 1.5.x: gli slug spuntati, salvati alla creazione dell'ordine.
    private const LEGACY_TICKED_META = '_avacy_ticked_boxes';
    public const FALLBACK_HOOK = 'avacy_wc_consent_fallback';
    // Il primo caricamento di questa versione: gli ordini nati prima senza i segni della 1.5.x li ha gia' gestiti la 1.5.x.
    public const SINCE_OPTION = 'avacy_wc_fallback_since';
    private const FALLBACK_WINDOW = 86400;
    private const FALLBACK_TEXT = 'Consent recorded from the order confirmation page. The customer may not have been shown the consent checkboxes.';

    /**
     * Caselle di altri plugin newsletter, stampate fuori dai campi del checkout.
     * `present`: il campo che il plugin manda solo se ha stampato la casella (prova che era visibile).
     * Senza `present` conta solo la spunta.
     */
    private const PLUGIN_BOXES = [
        ['name' => 'mailpoet_woocommerce_checkout_optin', 'present' => 'mailpoet_woocommerce_checkout_optin_present', 'label' => 'MailPoet'],
        // MC4WP stampa un campo nascosto con lo stesso nome e valore 0 prima della casella
        ['name' => '_mc4wp_subscribe_woocommerce', 'present' => '_mc4wp_subscribe_woocommerce', 'label' => 'MC4WP'],
        ['name' => 'mailchimp_woocommerce_newsletter', 'present' => null, 'label' => 'Mailchimp for WooCommerce'],
    ];

    // I dati calcolati al clic in questa richiesta: solo questi partono, mai quelli letti da un ordine.
    private static $click = null;
    // L'accesso della persona all'inizio del checkout: se crea l'account, WooCommerce la fa entrare prima di creare l'ordine.
    private static $loggedInAtStart = null;

    public static function listen() : void
    {
        add_action('woocommerce_checkout_process', [__CLASS__, 'rememberLogin']);
        add_action('woocommerce_checkout_create_order', [__CLASS__, 'captureClick'], 10, 2);
        add_action('woocommerce_checkout_order_processed', [__CLASS__, 'sendAtClick'], 10, 3);
        add_action(self::RETRY_HOOK, [__CLASS__, 'retry'], 10, 2);
        // prima di captureClick, che dimentica l'accesso iniziale (gruppo account dell'ospite che crea l'account)
        add_action('woocommerce_checkout_create_order', [__CLASS__, 'rememberTicks'], 9, 2);
        add_action('woocommerce_thankyou', [__CLASS__, 'thankYou']);
        add_action(self::FALLBACK_HOOK, [__CLASS__, 'sendFallback'], 10, 2);
        self::rememberSince();
    }

    // Una volta sola: l'opzione resta finche' il plugin non viene eliminato.
    private static function rememberSince() : void
    {
        try {
            if (get_option(self::SINCE_OPTION) === false) {
                add_option(self::SINCE_OPTION, time());
            }
        } catch (\Throwable $e) {
            // senza la data la riserva tratta tutti gli ordini come nuovi
        }
    }

    // L'ordine nasce dal modulo del checkout classico: la sua azione ajax, la stessa su admin-ajax, o l'invio senza JavaScript.
    public static function classicChannel() : bool
    {
        // Difesa in piu': i pagamenti rapidi di Stripe e WooPayments usano un loro endpoint o la Store API, ma portano questo campo
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- solo lettura della presenza
        if (isset($_POST['express_payment_type']) || isset($_POST['payment_request_type'])) {
            return false;
        }
        if (doing_action('wc_ajax_checkout')
            || doing_action('wp_ajax_woocommerce_checkout')
            || doing_action('wp_ajax_nopriv_woocommerce_checkout')) {
            return true;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- il nonce lo verifica WooCommerce prima di creare l'ordine
        return doing_action('wp_loaded') && isset($_POST['woocommerce_checkout_place_order']);
    }

    // Prima che WooCommerce legga il modulo (e crei l'account): come lui, decide se il gruppo account era a video.
    public static function rememberLogin() : void
    {
        self::$loggedInAtStart = is_user_logged_in();
    }

    /**
     * Al clic, quando WooCommerce crea (o riprende) l'ordine: calcola le voci e le salva sull'ordine.
     * Un errore qui non deve mai fermare l'ordine.
     */
    public static function captureClick($order, $data) : void
    {
        self::$click = null;
        try {
            if (!SendFormsToConsentSolution::isEnabled(self::TYPE, self::FORM_ID)) {
                return;
            }
            if (!self::classicChannel()) {
                $order->update_meta_data(self::CLICK_META, ['channel' => false]);
                return;
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- il nonce lo verifica WooCommerce prima di creare l'ordine
            $post = wp_unslash($_POST);
            $click = self::computeClick($order, is_array($data) ? $data : [], is_array($post) ? $post : []);
            // sull'ordine solo le scelte del clic, senza dati della persona
            $order->update_meta_data(self::CLICK_META, $click);
            self::$click = $click;
        } catch (\Throwable $e) {
            self::$click = null;
        } finally {
            self::$loggedInAtStart = null;
        }
    }

    /**
     * Fuori dal canale classico (per esempio un pagamento rapido che passa dal modulo): le caselle spuntate, per la riserva.
     * Solo gli slug, come la 1.5.x; i Termini non contano.
     */
    public static function rememberTicks($order, $data) : void
    {
        try {
            if (!SendFormsToConsentSolution::isEnabled(self::TYPE, self::FORM_ID) || self::classicChannel()) {
                return;
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- il nonce lo verifica WooCommerce prima di creare l'ordine
            $post = wp_unslash($_POST);
            $ticked = [];
            foreach (self::clickBoxes(is_array($data) ? $data : [], is_array($post) ? $post : [], false) as $box) {
                if ($box['ticked']) {
                    $ticked[] = $box['slug'];
                }
            }
            $order->update_meta_data(self::FALLBACK_TICKED_META, $ticked);
        } catch (\Throwable $e) {
            // l'ordine prosegue
        }
    }

    /**
     * Le scelte del clic: voci, prova html, campi da inviare. Nessun dato della persona: il corpo si costruisce
     * dall'ordine salvato, al primo invio e nei nuovi tentativi.
     */
    private static function computeClick($order, array $data, array $post) : array
    {
        $termsField = !empty($post['terms-field']);
        $boxes = self::clickBoxes($data, $post, $termsField);
        $ticked = [];
        $visible = [];
        foreach ($boxes as $box) {
            if ($box['ticked']) {
                $ticked[] = $box['slug'];
            }
            if ($box['visible']) {
                $visible[] = $box['slug'];
            }
        }
        $voices = self::voices($ticked, $visible, $termsField);
        $fields = [];
        foreach (self::getFields() as $field) {
            $field = ltrim((string) $field, '_');
            if ($field) {
                $fields[] = $field;
            }
        }
        $identifierKey = get_option(SendFormsToConsentSolution::identifierOptionName(self::TYPE, self::FORM_ID));
        $consent = [
            'accepted' => $voices['accepted'],
            'shown' => $voices['shown'],
            'html' => self::consentHtml($boxes, $voices['shown']),
            'fields' => $fields,
            'identifier_field' => is_string($identifierKey) ? $identifierKey : null,
            // la scelta al clic: un nuovo tentativo manda lo stesso corpo
            'webhooks' => SendFormsToConsentSolution::sendsToWebhooks(self::TYPE, self::FORM_ID),
        ];

        return [
            'channel' => true,
            'terms_field' => $termsField,
            'ticked' => $ticked,
            'accepted' => $voices['accepted'],
            'shown' => $voices['shown'],
            'consent' => $consent,
        ];
    }

    /**
     * Il corpo da inviare: le scelte del clic piu' i dati della persona letti dall'ordine salvato. Primo invio e nuovi
     * tentativi lo costruiscono allo stesso modo, cosi' un tentativo ripetuto e' identico al primo (l'archivio riconosce il doppione).
     */
    private static function body($order, array $consent, ?string $uuid = null) : array
    {
        $billing = (array) $order->get_address('billing');
        $selectedFields = [];
        foreach ($consent['fields'] as $field) {
            if (isset($billing[$field])) {
                $selectedFields[] = [
                    'label' => $field,
                    'value' => sanitize_text_field($billing[$field]),
                ];
            }
        }
        $key = $consent['identifier_field'];
        // il campo scelto; se manca o e' vuoto, l'email
        $identifier = is_string($key) && !empty($billing[$key]) ? $billing[$key] : ($billing['email'] ?? null);
        // l'IP salvato da WooCommerce sull'ordine al clic: lo stesso anche quando il nuovo tentativo gira dal cron
        $ip = sanitize_text_field((string) $order->get_customer_ip_address());
        $submission = new FormSubmission(
            $ip ?: '0.0.0.0',
            'form',
            'accepted',
            wp_json_encode($selectedFields),
            $identifier,
            'plugin',
            $consent['accepted'],
            $consent['html']
        );
        // la riserva non sa cosa era a video: niente voci mostrate (null = non noto)
        if (is_array($consent['shown'])) {
            $submission->setFeaturesShown($consent['shown']);
        }
        if ($uuid !== null) {
            $submission->setUuid($uuid);
        }
        // un clic salvato prima di questa versione non ha la scelta: solo archivio
        $submission->setSendToWebhooks(($consent['webhooks'] ?? false) === true);
        $payload = $submission->getPayload();
        // la riserva senza voci non e' un rifiuto: niente «rejected» (la lista resta vuota)
        if (!empty($consent['fallback'])) {
            $payload['optin'] = 'accepted';
        }
        return $payload;
    }

    /**
     * Le voci dalla mappa del checkout. Senza `terms-field` (negozio senza pagina Termini) la casella dei Termini non conta;
     * la presa visione vale comunque: e' una dichiarazione del negozio, il plugin non vede se il testo e' a video.
     * @return array{accepted: string[], shown: string[]}
     */
    public static function voices(array $tickedSlugs, array $visibleSlugs, bool $termsField) : array
    {
        if (!$termsField) {
            $tickedSlugs = array_values(array_diff($tickedSlugs, ['terms']));
            $visibleSlugs = array_values(array_diff($visibleSlugs, ['terms']));
        }
        $voices = ConsentFeatures::shown(self::TYPE, self::FORM_ID, $tickedSlugs, $visibleSlugs);
        // i Termini valgono solo dalla casella dei Termini di WooCommerce, non da un'altra casella collegata
        $excluded = [];
        foreach (ConsentFeatures::active() as $feature) {
            if ($feature['key'] === 'terms_and_conditions'
                && ConsentFeatures::choice(self::TYPE, self::FORM_ID, $feature) !== ConsentFeatures::fieldChoice('terms')) {
                $excluded[] = $feature['key'];
            }
        }
        if (empty($excluded)) {
            return $voices;
        }
        return [
            'accepted' => array_values(array_diff($voices['accepted'], $excluded)),
            'shown' => array_values(array_diff($voices['shown'], $excluded)),
        ];
    }

    /**
     * Le caselle conosciute al clic, con spunta e visibilita'. In dubbio una casella non e' visibile:
     * meglio non registrare un rifiuto che registrarne uno falso. Una spunta prova comunque che c'era.
     * @return array<int, array{name: string, slug: string, label: string, ticked: bool, visible: bool}>
     */
    private static function clickBoxes(array $data, array $post, bool $termsField) : array
    {
        $groups = [
            'billing' => true,
            'order' => true,
            // il valore gia' elaborato da WooCommerce (tiene conto di «spedisci solo all'indirizzo di fatturazione»)
            'shipping' => !empty($data['ship_to_different_address']) && self::needsShippingAddress(),
            'account' => self::accountFieldsVisible($data),
        ];
        $boxes = [];
        foreach (self::checkoutCheckboxes() as $box) {
            // gruppo nascosto (spedizione o account): il campo resta nel modulo e arriva, ma WooCommerce lo scarta e la spunta non vale
            $visible = $groups[$box['group']] ?? null;
            $boxes[] = [
                'name' => $box['name'],
                'label' => $box['label'],
                'ticked' => $visible !== false && ConsentFeatures::isTicked($post[$box['name']] ?? ''),
                'visible' => $visible === true,
            ];
        }
        if (self::termsEnabled()) {
            $boxes[] = [
                'name' => 'terms',
                'label' => 'terms',
                'ticked' => $termsField && ConsentFeatures::isTicked($post['terms'] ?? ''),
                'visible' => $termsField,
            ];
        }
        foreach (self::activePluginBoxes() as $box) {
            $boxes[] = [
                'name' => $box['name'],
                'label' => $box['label'],
                'ticked' => ConsentFeatures::isTicked($post[$box['name']] ?? ''),
                'visible' => $box['present'] !== null && array_key_exists($box['present'], $post),
            ];
        }
        foreach ($boxes as $i => $box) {
            $boxes[$i]['slug'] = ConsentFeatures::slug($box['name']);
        }
        return $boxes;
    }

    // I campi dell'account si vedono solo a chi non ha fatto l'accesso e crea l'account: spunta «crea un account»,
    // oppure registrazione obbligatoria (allora la spunta non c'e' e `createaccount` vale 0).
    private static function accountFieldsVisible(array $data) : bool
    {
        if ((self::$loggedInAtStart ?? is_user_logged_in()) || !function_exists('WC')) {
            return false;
        }
        $checkout = WC()->checkout();
        return $checkout->is_registration_enabled()
            && (!empty($data['createaccount']) || $checkout->is_registration_required());
    }

    private static function needsShippingAddress() : bool
    {
        return function_exists('WC') && WC()->cart && WC()->cart->needs_shipping_address();
    }

    private static function termsEnabled() : bool
    {
        return function_exists('wc_terms_and_conditions_checkbox_enabled') && wc_terms_and_conditions_checkbox_enabled();
    }

    /**
     * La prova del consenso: solo la parte del consenso, senza dati personali. Il testo della privacy quando WooCommerce
     * lo stampa, e le caselle collegate a una voce mostrata, spuntate o no (la casella dei Termini con il suo testo).
     */
    private static function consentHtml(array $boxes, array $shown) : string
    {
        $linked = [];
        foreach (ConsentFeatures::active() as $feature) {
            if (!in_array($feature['key'], $shown, true)) {
                continue;
            }
            $choice = ConsentFeatures::choice(self::TYPE, self::FORM_ID, $feature);
            if ($choice !== ConsentFeatures::ACKNOWLEDGED && $choice !== ConsentFeatures::NONE) {
                $linked[] = $choice;
            }
        }
        $html = '<div class="avacy-woocommerce-consent"' . self::proofAttributes() . '>';
        // il testo della privacy, come lo stampa WooCommerce: solo con la pagina privacy impostata
        if (function_exists('wc_privacy_policy_page_id') && wc_privacy_policy_page_id() && function_exists('wc_get_privacy_policy_text')) {
            $html .= '<p>' . wp_kses_post(wc_replace_policy_page_link_placeholders(wc_get_privacy_policy_text('checkout'))) . '</p>';
        }
        foreach ($boxes as $box) {
            if (!in_array(ConsentFeatures::fieldChoice($box['name']), $linked, true)) {
                continue;
            }
            $label = $box['name'] === 'terms' && function_exists('wc_get_terms_and_conditions_checkbox_text')
                ? wc_replace_policy_page_link_placeholders(wc_get_terms_and_conditions_checkbox_text())
                : $box['label'];
            $html .= '<p><label><input type="checkbox" name="' . esc_attr($box['name']) . '" disabled' . ($box['ticked'] ? ' checked' : '') . '> '
                . wp_kses_post($label) . '</label></p>';
        }
        $html .= '</div>';
        return wp_json_encode($html);
    }

    // Senza dati personali: versione del plugin, data e ora (UTC) e data di modifica delle pagine privacy e Termini.
    private static function proofAttributes() : string
    {
        $attributes = ['plugin' => self::pluginVersion(), 'time' => gmdate('Y-m-d\TH:i:s\Z')];
        try {
            $pages = [
                'privacy-modified' => function_exists('wc_privacy_policy_page_id') ? (int) wc_privacy_policy_page_id() : 0,
                'terms-modified' => function_exists('wc_terms_and_conditions_page_id') ? (int) wc_terms_and_conditions_page_id() : 0,
            ];
            foreach ($pages as $name => $pageId) {
                $modified = $pageId > 0 ? get_post_modified_time('Y-m-d\TH:i:s\Z', true, $pageId) : false;
                if (is_string($modified) && $modified !== '') {
                    $attributes[$name] = $modified;
                }
            }
        } catch (\Throwable $e) {
            // la prova parte lo stesso, senza le date delle pagine
        }
        $html = '';
        foreach ($attributes as $name => $value) {
            $html .= ' data-avacy-' . $name . '="' . esc_attr($value) . '"';
        }
        return $html;
    }

    private static function pluginVersion() : string
    {
        static $version = null;
        if ($version === null) {
            $version = '';
            try {
                $data = function_exists('get_file_data') ? get_file_data(dirname(__DIR__, 2) . '/avacy.php', ['Version' => 'Version']) : [];
                $version = (string) ($data['Version'] ?? '');
            } catch (\Throwable $e) {
                // senza versione
            }
        }
        return $version;
    }

    /**
     * Dopo il salvataggio dell'ordine e prima del pagamento: invia i dati calcolati al clic in questa richiesta.
     * Un errore qui non deve mai fermare l'ordine.
     */
    public static function sendAtClick($orderId, $postedData = [], $order = null) : void
    {
        $click = self::$click;
        self::$click = null;
        try {
            if ($click === null || empty($click['shown']) || !SendFormsToConsentSolution::isEnabled(self::TYPE, self::FORM_ID)) {
                return;
            }
            if (!$order instanceof \WC_Order) {
                $order = wc_get_order($orderId);
            }
            if (!$order) {
                return;
            }
            self::dispatch($order, $click);
        } catch (\Throwable $e) {
            // il checkout prosegue
        }
    }

    // L'impronta di un invio: stesse voci e stesso identificativo = stesso consenso. Con la chiave del sito, per non poter risalire all'email.
    private static function fingerprint(array $click) : string
    {
        return hash_hmac('sha256', (string) wp_json_encode([$click['accepted'], $click['shown'], $click['identifier'] ?? null]), wp_salt('auth'));
    }

    // Il dato salvato su questo ordine, o null se manca o e' stato copiato da un altro ordine.
    private static function own($value, int $orderId) : ?array
    {
        return is_array($value) && (int) ($value['order'] ?? 0) === $orderId ? $value : null;
    }

    private static function dispatch($order, array $click) : void
    {
        $orderId = (int) $order->get_id();
        // il corpo dall'ordine gia' salvato: lo stesso che ricostruira' un nuovo tentativo
        $payload = self::body($order, $click['consent']);
        $click['identifier'] = $payload['identifier'];
        $fingerprint = self::fingerprint($click);
        $sent = self::own($order->get_meta(self::SENT_META), $orderId);
        $state = self::own($order->get_meta(self::SEND_META), $orderId);
        $now = time();
        if ($state !== null && $state['status'] === 'sending' && $state['until'] > $now) {
            return;
        }
        if ($sent !== null && $sent['fingerprint'] === $fingerprint) {
            // la persona e' tornata al consenso gia' inviato: un invio diverso ancora in coda non deve piu' partire
            if ($state !== null && $state['status'] === 'queued' && $state['fingerprint'] !== $fingerprint) {
                self::unschedule($orderId, $state['uuid']);
                $state['status'] = 'superseded';
                self::saveState($order, $state);
            }
            return;
        }
        if ($state !== null && $state['fingerprint'] === $fingerprint && $state['status'] !== 'sent') {
            // stesso consenso di un invio non riuscito o in coda: lo stesso uuid, cosi' l'archivio riconosce il doppione
            self::unschedule($orderId, $state['uuid']);
            $seq = (int) $state['seq'];
            $uuid = $state['uuid'];
        } else {
            $seq = (int) ($state['seq'] ?? 0) + 1;
            $uuid = self::uuid($orderId, $seq);
        }
        $payload['uuid'] = $uuid;
        // nessun dato della persona nello stato: il nuovo tentativo ricostruisce il corpo dall'ordine e da queste scelte
        $state = [
            'order' => $orderId,
            'seq' => $seq,
            'uuid' => $uuid,
            'fingerprint' => $fingerprint,
            'status' => 'sending',
            'until' => $now + self::LOCK_SECONDS,
            'attempt' => 0,
            'code' => null,
            'consent' => $click['consent'],
        ];
        self::saveState($order, $state);
        self::attempt($order, $state, $payload, self::TIMEOUT);
    }

    // Un tentativo: legge la risposta e decide se e' inviato, da riprovare o fermo. $fallback: lo stato della riserva.
    private static function attempt($order, array $state, array $payload, int $timeout, bool $fallback = false) : void
    {
        $code = 0;
        try {
            $response = SendFormsToConsentSolution::sendPayload($payload, $timeout);
            $outcome = self::outcome($response);
            if (is_array($response)) {
                $code = (int) wp_remote_retrieve_response_code($response);
            }
        } catch (\Throwable $e) {
            $outcome = 'retry';
        }
        $state['until'] = 0;
        $state['code'] = $code ?: null;
        if ($outcome === 'sent') {
            $state['status'] = 'sent';
            if (!$fallback) {
                $order->update_meta_data(self::SENT_META, [
                    'order' => $state['order'],
                    'fingerprint' => $state['fingerprint'],
                    'uuid' => $state['uuid'],
                ]);
            }
        } elseif ($outcome === 'retry' && $state['attempt'] < count(self::RETRY_DELAYS)) {
            $state['status'] = 'queued';
            self::schedule(time() + self::RETRY_DELAYS[$state['attempt']], $state['order'], $state['uuid'], $fallback ? self::FALLBACK_HOOK : self::RETRY_HOOK);
            $state['attempt']++;
        } else {
            // errore permanente, tentativi finiti o plugin non collegato
            $state['status'] = $outcome === 'not_configured' ? 'not_configured' : 'not_sent';
            if ($state['status'] === 'not_sent') {
                self::noteNotSent($order, $code);
            }
        }
        if ($fallback) {
            self::saveFallback($order, $state);
        } else {
            self::saveState($order, $state);
        }
    }

    // Una nota sull'ordine per l'amministratore quando il consenso non e' stato registrato. Solo il codice, nessun dato.
    private static function noteNotSent($order, int $code) : void
    {
        try {
            $order->add_order_note($code > 0
                /* translators: %d: HTTP status code returned by the Avacy consent archive. */
                ? sprintf(__('Avacy: consent not recorded (code %d).', 'avacy'), $code)
                : __('Avacy: consent not recorded (archive not reachable).', 'avacy'));
        } catch (\Throwable $e) {
            // la nota e' un aiuto: senza, l'ordine prosegue
        }
    }

    /**
     * 'sent': 2xx, o 409 (l'archivio ha gia' quel uuid). 'retry': archivio non raggiungibile, timeout, 408, 429 o 5xx.
     * 'not_configured': mancano chiave, tenant o spazio web. 'failed': ogni altra risposta.
     */
    public static function outcome($response) : string
    {
        if ($response === SendFormsToConsentSolution::NOT_CONFIGURED) {
            return 'not_configured';
        }
        if (is_wp_error($response) || !is_array($response)) {
            return 'retry';
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if (($code >= 200 && $code < 300) || $code === 409) {
            return 'sent';
        }
        if ($code === 0 || $code === 408 || $code === 429 || $code >= 500) {
            return 'retry';
        }
        return 'failed';
    }

    // Il nuovo tentativo dal cron, se l'invio e' ancora in coda: ricostruisce il corpo dall'ordine, con lo stesso uuid.
    public static function retry($orderId, $uuid) : void
    {
        try {
            $order = wc_get_order($orderId);
            if (!$order) {
                return;
            }
            $state = self::own($order->get_meta(self::SEND_META), (int) $order->get_id());
            if ($state === null || $state['uuid'] !== $uuid || $state['status'] !== 'queued') {
                return;
            }
            if (!SendFormsToConsentSolution::isEnabled(self::TYPE, self::FORM_ID) || !is_array($state['consent'] ?? null)) {
                $state['status'] = 'not_sent';
                self::saveState($order, $state);
                return;
            }
            $payload = self::body($order, $state['consent'], $state['uuid']);
            $state['status'] = 'sending';
            $state['until'] = time() + self::LOCK_SECONDS;
            self::saveState($order, $state);
            self::attempt($order, $state, $payload, self::RETRY_TIMEOUT);
        } catch (\Throwable $e) {
            // il cron prosegue
        }
    }

    /**
     * Riserva, alla pagina di ringraziamento: se l'ordine non ha un clic registrato, segna l'ordine e mette in coda l'invio.
     * L'invio parte dal cron: la pagina non aspetta l'archivio. Un errore qui non deve mai rompere la pagina.
     */
    public static function thankYou($orderId) : void
    {
        try {
            if (!SendFormsToConsentSolution::isEnabled(self::TYPE, self::FORM_ID)) {
                return;
            }
            $order = wc_get_order($orderId);
            if (!$order) {
                return;
            }
            $id = (int) $order->get_id();
            if (self::resumeClick($order)) {
                return;
            }
            $send = self::own($order->get_meta(self::SEND_META), $id);
            // il clic in coda senza azione (pianificazione non riuscita) o «in corso» scaduto: di nuovo in coda, stesso uuid
            if ($send !== null && isset($send['uuid']) && self::stalled($send, $id, self::RETRY_HOOK)) {
                $send['status'] = 'queued';
                self::saveState($order, $send);
                self::schedule(time(), $id, $send['uuid']);
            }
            $state = self::own($order->get_meta(self::FALLBACK_META), $id);
            if ($state !== null) {
                // gia' segnata: una ricarica non invia; si riprende solo un invio interrotto («in corso» scaduto) o un'azione persa
                if (self::stalled($state, $id, self::FALLBACK_HOOK)) {
                    $state['status'] = 'queued';
                    self::saveFallback($order, $state);
                    self::schedule(time(), $id, $state['uuid'], self::FALLBACK_HOOK);
                }
                return;
            }
            $consent = self::fallbackConsent($order);
            if ($consent === null) {
                return;
            }
            $state = [
                'order' => $id,
                'uuid' => self::fallbackUuid($id),
                'status' => 'queued',
                'until' => 0,
                'attempt' => 0,
                'code' => null,
                'consent' => $consent,
            ];
            // il segno prima dell'invio: una ricarica o una seconda scheda non mettono in coda di nuovo
            self::saveFallback($order, $state);
            self::schedule(time(), $id, $state['uuid'], self::FALLBACK_HOOK);
        } catch (\Throwable $e) {
            // la pagina di ringraziamento si apre lo stesso
        }
    }

    // In coda senza azione pianificata, o «in corso» scaduto: un invio da rimettere in coda.
    private static function stalled(array $state, int $id, string $hook) : bool
    {
        $lost = $state['status'] === 'queued' && function_exists('as_has_scheduled_action')
            && !as_has_scheduled_action($hook, [$id, $state['uuid']], 'avacy');
        return $lost || ($state['status'] === 'sending' && (int) $state['until'] < time());
    }

    /**
     * Il clic classico c'e' ma non e' mai partito (per esempio un errore prima dello stato dell'invio): mette in coda
     * il clic stesso, con il suo uuid e le sue scelte. True se il clic ha deciso: allora la riserva tace.
     */
    private static function resumeClick($order) : bool
    {
        $id = (int) $order->get_id();
        $click = $order->get_meta(self::CLICK_META);
        if (!is_array($click) || ($click['channel'] ?? null) !== true
            || self::own($order->get_meta(self::SEND_META), $id) !== null
            || self::own($order->get_meta(self::SENT_META), $id) !== null) {
            return false;
        }
        $created = $order->get_date_created();
        // solo un ordine nato dal checkout: un rinnovo o una copia porta il segno del clic dell'ordine originale
        if (empty($click['shown']) || !is_array($click['consent'] ?? null) || !$created
            || (string) $order->get_created_via() !== 'checkout' || self::fallbackExcluded($order)
            || time() - (int) $created->getTimestamp() > self::FALLBACK_WINDOW) {
            return true;
        }
        $payload = self::body($order, $click['consent']);
        $click['identifier'] = $payload['identifier'];
        $state = [
            'order' => $id,
            'seq' => 1,
            'uuid' => self::uuid($id, 1),
            'fingerprint' => self::fingerprint($click),
            'status' => 'queued',
            'until' => 0,
            'attempt' => 0,
            'code' => null,
            'consent' => $click['consent'],
        ];
        self::saveState($order, $state);
        self::schedule(time(), $id, $state['uuid']);
        return true;
    }

    /**
     * Le scelte della riserva, o null se la riserva non deve partire. Nessun dato della persona: il corpo si costruisce
     * dall'ordine al momento dell'invio, come per il clic.
     */
    public static function fallbackConsent($order) : ?array
    {
        $id = (int) $order->get_id();
        // il clic classico ha agito (inviato, in coda, fallito, non configurato, o senza voci da inviare)
        $click = $order->get_meta(self::CLICK_META);
        if ((is_array($click) && ($click['channel'] ?? null) === true)
            || self::own($order->get_meta(self::SEND_META), $id) !== null
            || self::own($order->get_meta(self::SENT_META), $id) !== null) {
            return null;
        }
        if (self::fallbackExcluded($order)) {
            return null;
        }
        $legacy = $order->get_meta(self::LEGACY_TICKED_META);
        $created = $order->get_date_created();
        $createdAt = $created ? (int) $created->getTimestamp() : 0;
        if ($createdAt <= 0 || time() - $createdAt > self::FALLBACK_WINDOW) {
            return null;
        }
        // nato prima di questa versione senza il segno della 1.5.x: la 1.5.x lo ha gia' registrato alla sua pagina di ringraziamento
        if (!is_array($legacy) && $createdAt < (int) get_option(self::SINCE_OPTION, 0)) {
            return null;
        }
        $ticked = is_array($legacy) ? $legacy : $order->get_meta(self::FALLBACK_TICKED_META);
        $ticked = array_values(array_diff(is_array($ticked) ? array_map('strval', $ticked) : [], ['terms']));
        // mai i Termini, qualunque casella li attivi. Senza voci accettate (privacy e cookie su una casella, nessuna
        // spunta nota) parte una riga senza voci: traccia dell'ordine, mai un rifiuto
        $accepted = array_values(array_diff(ConsentFeatures::accepted(self::TYPE, self::FORM_ID, $ticked), ['terms_and_conditions']));
        $fields = [];
        foreach (self::getFields() as $field) {
            $field = ltrim((string) $field, '_');
            if ($field) {
                $fields[] = $field;
            }
        }
        $identifierKey = get_option(SendFormsToConsentSolution::identifierOptionName(self::TYPE, self::FORM_ID));
        $channel = sanitize_key((string) $order->get_created_via());
        $html = '<div class="avacy-woocommerce-consent" data-avacy-recorded="order-confirmation"'
            . ($channel !== '' ? ' data-avacy-channel="' . esc_attr($channel) . '"' : '')
            . ' data-avacy-order-created="' . esc_attr(gmdate('Y-m-d\TH:i:s\Z', $createdAt)) . '"'
            . self::proofAttributes() . '><p>' . self::FALLBACK_TEXT . '</p></div>';
        return [
            'fallback' => true,
            'accepted' => $accepted,
            'shown' => null,
            'html' => wp_json_encode($html),
            'fields' => $fields,
            'identifier_field' => is_string($identifierKey) ? $identifierKey : null,
            'webhooks' => SendFormsToConsentSolution::sendsToWebhooks(self::TYPE, self::FORM_ID),
        ];
    }

    // Ordini che la riserva non registra mai: fuori dal checkout, pagamento fallito, abbonamenti, pagina vista dal personale.
    private static function fallbackExcluded($order) : bool
    {
        // Solo i canali scritti dal checkout di WooCommerce: «checkout» (classico) e «store-api» (blocchi, pagamenti
        // rapidi). Tutto il resto (amministratore, REST API, app, codice, abbonamenti) e' un'integrazione: usa l'API.
        if (!in_array((string) $order->get_created_via(), ['checkout', 'store-api'], true)
            || $order->has_status('failed')) {
            return true;
        }
        if ((function_exists('wcs_order_contains_renewal') && wcs_order_contains_renewal($order))
            || (function_exists('wcs_order_contains_resubscribe') && wcs_order_contains_resubscribe($order))
            || (function_exists('wcs_order_contains_switch') && wcs_order_contains_switch($order))) {
            return true;
        }
        // il personale che apre la pagina di un ordine altrui; chi compra per se' resta un cliente
        $user = get_current_user_id();
        return $user > 0 && $user !== (int) $order->get_customer_id()
            && (current_user_can('edit_shop_orders') || current_user_can('manage_woocommerce'));
    }

    // L'invio della riserva, dal cron. Stesse regole del clic: nuovi tentativi a 1, 10, 60 minuti, nota se non registrato.
    public static function sendFallback($orderId, $uuid) : void
    {
        try {
            $order = wc_get_order($orderId);
            if (!$order) {
                return;
            }
            $state = self::own($order->get_meta(self::FALLBACK_META), (int) $order->get_id());
            if ($state === null || $state['uuid'] !== $uuid || $state['status'] !== 'queued') {
                return;
            }
            if (!SendFormsToConsentSolution::isEnabled(self::TYPE, self::FORM_ID) || !is_array($state['consent'] ?? null)) {
                $state['status'] = 'not_sent';
                self::saveFallback($order, $state);
                return;
            }
            $payload = self::body($order, $state['consent'], $state['uuid']);
            $state['status'] = 'sending';
            $state['until'] = time() + self::LOCK_SECONDS;
            self::saveFallback($order, $state);
            self::attempt($order, $state, $payload, self::RETRY_TIMEOUT, true);
        } catch (\Throwable $e) {
            // il cron prosegue
        }
    }

    // Un uuid separato da quelli del clic: con lo stesso uuid e meno voci l'archivio leggerebbe una revoca.
    public static function fallbackUuid(int $orderId) : string
    {
        return self::uuidFrom(sha1(home_url() . '|woocommerce-order-confirmation|' . $orderId));
    }

    private static function saveFallback($order, array $state) : void
    {
        $order->update_meta_data(self::FALLBACK_META, $state);
        $order->save_meta_data();
    }


    private static function saveState($order, array $state) : void
    {
        $order->update_meta_data(self::SEND_META, $state);
        $order->save_meta_data();
    }

    private static function schedule(int $when, int $orderId, string $uuid, string $hook = self::RETRY_HOOK) : void
    {
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action($when, $hook, [$orderId, $uuid], 'avacy');
            return;
        }
        wp_schedule_single_event($when, $hook, [$orderId, $uuid]);
    }

    private static function unschedule(int $orderId, string $uuid) : void
    {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::RETRY_HOOK, [$orderId, $uuid], 'avacy');
        }
        wp_clear_scheduled_hook(self::RETRY_HOOK, [$orderId, $uuid]);
    }

    // Un uuid stabile per ordine e numero dell'invio (versione 5, dal sito, dall'ordine e dal numero).
    public static function uuid(int $orderId, int $seq) : string
    {
        return self::uuidFrom(sha1(home_url() . '|woocommerce-order|' . $orderId . '|' . $seq));
    }

    private static function uuidFrom(string $hash) : string
    {
        return sprintf(
            '%s-%s-5%s-%x%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            (hexdec($hash[16]) & 0x3) | 0x8,
            substr($hash, 17, 3),
            substr($hash, 20, 12)
        );
    }

    // Le caselle dei campi del checkout, con il gruppo (fatturazione, spedizione, account, note).
    private static function checkoutCheckboxes() : array
    {
        $boxes = [];
        try {
            foreach ((array) WC()->checkout()->get_checkout_fields() as $group => $fields) {
                foreach ((array) $fields as $key => $field) {
                    if (($field['type'] ?? '') === 'checkbox') {
                        $boxes[] = [
                            'name' => (string) $key,
                            'group' => (string) $group,
                            'label' => (string) ($field['label'] ?? $key),
                            'required' => !empty($field['required']),
                            'default' => !empty($field['default']),
                        ];
                    }
                }
            }
        } catch (\Throwable $e) {
            // campi non leggibili in questo contesto
        }
        return $boxes;
    }

    // Le caselle dei plugin newsletter attivi.
    private static function activePluginBoxes() : array
    {
        $active = [
            'mailpoet_woocommerce_checkout_optin' => defined('MAILPOET_VERSION'),
            '_mc4wp_subscribe_woocommerce' => defined('MC4WP_VERSION'),
            'mailchimp_woocommerce_newsletter' => defined('MAILCHIMP_WOOCOMMERCE_NEWSLETTER_VERSION'),
        ];
        return array_values(array_filter(self::PLUGIN_BOXES, function($box) use ($active) {
            return !empty($active[$box['name']]);
        }));
    }

    // Le caselle che il pannello puo' collegare: quelle dei campi del checkout, i Termini (se attivi) e quelle dei plugin newsletter attivi.
    private static function checkboxes() : array
    {
        $boxes = [];
        foreach (self::checkoutCheckboxes() as $box) {
            $boxes[] = ['name' => $box['name'], 'required' => $box['required']];
        }
        if (self::termsEnabled()) {
            $boxes[] = ['name' => 'terms', 'required' => true];
        }
        foreach (self::activePluginBoxes() as $box) {
            $boxes[] = ['name' => $box['name'], 'required' => false];
        }
        return $boxes;
    }

    // La pagina di checkout di WooCommerce usa il blocco del checkout: il plugin registra solo la riserva.
    public static function usesBlocks() : bool
    {
        if (!function_exists('wc_get_page_id')) {
            return false;
        }
        $pageId = wc_get_page_id('checkout');
        return $pageId > 0 && has_block('woocommerce/checkout', $pageId);
    }

    // Gli avvisi del pannello sul checkout: a blocchi (solo la riserva) e caselle preselezionate (risulterebbero accettate).
    public static function panelNotices() : array
    {
        $notices = [];
        try {
            if (self::usesBlocks()) {
                $notices[] = __('The checkout page uses the Checkout block: the plugin records a fallback consent from the order confirmation page. It records privacy and cookie policy only if they are set as acknowledged. Consents linked to a checkbox are not recorded. For a more accurate proof of consent, send it with the Avacy API.', 'avacy');
            }
            $preselected = [];
            foreach (self::checkoutCheckboxes() as $box) {
                if ($box['default']) {
                    $preselected[] = $box['name'];
                }
            }
            if (self::termsEnabled() && apply_filters('woocommerce_terms_is_checked_default', false)) {
                $preselected[] = 'terms';
            }
            if (!empty($preselected)) {
                /* translators: %s: names of the checkboxes. */
                $notices[] = sprintf(__('Pre-ticked checkboxes are recorded as accepted: %s. Leave consent checkboxes unticked.', 'avacy'), implode(', ', $preselected));
            }
        } catch (\Throwable $e) {
            // il pannello si apre lo stesso
        }
        return $notices;
    }

    public static function detectAllForms(): array {
        if (!class_exists('WooCommerce') || !function_exists('wc_get_page_id') || wc_get_page_id('checkout') <= 0) {
            return [];
        }
        return [new Form(self::FORM_ID, self::TYPE, self::WC_CHECKOUT_DEFAULT_FIELDS, self::checkboxes(), 'WooCommerce checkout')];
    }

    // Per Woo l'invio passa da dispatch() e dalla riserva: il metodo c'e' solo per l'interfaccia comune.
    public static function convertToFormSubmission($order_id) : FormSubmission
    {
        return new FormSubmission('', 'form', 'accepted', wp_json_encode([]), null, 'plugin', [], wp_json_encode(''));
    }

    // Non piu' agganciata: il consenso parte solo al clic (sendAtClick). Resta per l'interfaccia comune e non invia nulla.
    public static function sendFormData($order_id) : void
    {
    }

    // La prova si calcola al clic (consentHtml): qui resta solo per l'interfaccia comune.
    public static function getHTMLForm($id) : string {
        return wp_json_encode('');
    }

    private static function getFields() {
        $options = wp_load_alloptions();
        $formFields = array_filter($options, function($key) {
            return strpos($key, 'avacy_form_field_wc_') === 0;
        }, ARRAY_FILTER_USE_KEY);

        $fieldNames = array_keys($formFields);
        return array_map( function($field) {
            $field = sanitize_text_field($field);
			if(get_option($field) === 'on') {
                return str_replace('avacy_form_field_wc_', '', $field);
            }
        }, $fieldNames);
    }
}
