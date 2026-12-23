<?php
namespace Jumpgroup\Avacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * La versione del plugin, che viaggia verso il SaaS negli header delle chiamate
 * a /wp/validate gia' esistenti. In piu', una sola chiamata in background dopo
 * ogni aggiornamento: un SaaS che non legge gli header li ignora.
 */
class PluginVersion {

    const HEADER_VERSION = 'X-Avacy-Plugin-Version';
    const HEADER_SITE_URL = 'X-Avacy-Site-Url';
    /** L'ultima versione che il SaaS ha ricevuto da questo sito, o PENDING. */
    const OPTION_SENT = 'avacy_plugin_version_sent';
    /** Da inviare: non e' mai una versione, quindi non coincide con current(). */
    const PENDING = 'pending';
    const CRON_HOOK = 'avacy_plugin_version_report';
    const RETRY_DELAY = 3 * 3600; // 3 ore
    const HTTP_TIMEOUT = 5;

    private static $current = null;

    /**
     * Dall'intestazione di avacy.php, la stessa che legge WordPress: al rilascio non c'e' un secondo
     * punto da aggiornare. Letta una volta per richiesta. Vuota se illeggibile.
     */
    public static function current() : string {
        if (self::$current === null) {
            self::$current = '';
            try {
                $data = function_exists('get_file_data') ? get_file_data(dirname(__DIR__) . '/avacy.php', ['Version' => 'Version']) : [];
                self::$current = trim((string) ($data['Version'] ?? ''));
            } catch (\Throwable $e) {
                // senza versione
            }
        }
        return self::$current;
    }

    /** Gli argomenti di wp_remote_get con i due header aggiunti. */
    public static function requestArgs(array $args = []) : array {
        $headers = [];
        if (self::current() !== '') {
            $headers[self::HEADER_VERSION] = self::current();
        }
        $siteUrl = function_exists('home_url') ? (string) home_url() : '';
        if ($siteUrl !== '') {
            $headers[self::HEADER_SITE_URL] = $siteUrl;
        }
        $args['headers'] = array_merge($args['headers'] ?? [], $headers);
        return $args;
    }

    public static function registerHooks() {
        add_action(self::CRON_HOOK, [static::class, 'report']);
        add_action('init', [static::class, 'maybeSchedule']);
        // Credenziali nuove o cambiate (al Salva, anche se il SaaS non ha risposto): la versione va inviata.
        foreach (['avacy_webspace_key', 'avacy_tenant'] as $option) {
            add_action('add_option_' . $option, [static::class, 'markPending']);
            add_action('update_option_' . $option, [static::class, 'markPending']);
        }
    }

    public static function markPending() {
        update_option(self::OPTION_SENT, self::PENDING, true);
    }

    /**
     * A ogni caricamento, non su upgrader_process_complete: quell'hook gira col
     * codice vecchio e non scatta con un aggiornamento via FTP. A regime l'opzione
     * esiste ed e' in autoload: nessuna query per visita.
     */
    public static function maybeSchedule() {
        $sent = get_option(self::OPTION_SENT);
        if (self::current() === '' || $sent === self::current()) {
            return;
        }
        [$tenant, $webSpaceKey] = self::credentials();
        if ($tenant === '' || $webSpaceKey === '') {
            // Sito non collegato: niente da inviare. Al collegamento markPending() lo rimette in coda.
            update_option(self::OPTION_SENT, self::current(), true);
            return;
        }
        if ($sent === false) {
            // Opzione mancante (aggiornamento da una versione vecchia): in autoload anche finche' il SaaS non risponde.
            self::markPending();
        }
        if (wp_next_scheduled(self::CRON_HOOK)) {
            return;
        }
        wp_schedule_single_event(time(), self::CRON_HOOK);
    }

    /**
     * La rotta pubblica, non checkSaasAccount(): su un 404 quella cancella le
     * credenziali. Chiudono il giro una 200 e un 404 col codice del SaaS (team o
     * spazio web inesistente); rete giu', 5xx o un 404 senza codice (un proxy)
     * riprovano piu' tardi.
     */
    public static function report() {
        // Gia' inviata: un evento ripianificato da una visita mentre il primo aspettava il SaaS.
        if (get_option(self::OPTION_SENT) === self::current()) {
            return;
        }
        [$tenant, $webSpaceKey] = self::credentials();
        if ($tenant === '' || $webSpaceKey === '' || self::current() === '') {
            return;
        }

        $url = Hosts::api() . '/wp/validate/' . rawurlencode($tenant) . '/' . rawurlencode($webSpaceKey);
        $response = wp_remote_get($url, self::requestArgs(['timeout' => self::HTTP_TIMEOUT]));
        $status = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $data = $status === 404 ? json_decode((string) wp_remote_retrieve_body($response), true) : null;
        $verdict = $status === 200
            || ($status === 404 && in_array($data['error'] ?? null, ['team_not_found', 'webspace_not_found'], true));

        if ($verdict) {
            update_option(self::OPTION_SENT, self::current(), true);
            return;
        }
        wp_schedule_single_event(time() + self::RETRY_DELAY, self::CRON_HOOK);
    }

    public static function clearScheduled() {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    // Come PreemptiveBlock::resolveCredentials: col `|` il tenant sta nella chiave.
    private static function credentials() : array {
        $key = (string) get_option('avacy_webspace_key', '');
        if ($key === '') {
            return ['', ''];
        }
        if (strpos($key, '|') === false) {
            return [(string) get_option('avacy_tenant', ''), $key];
        }
        $parts = explode('|', $key, 2);
        return [(string) $parts[0], (string) $parts[1]];
    }
}
