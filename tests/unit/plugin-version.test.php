<?php
// Test unitari di PluginVersion: header, pianificazione dopo l'aggiornamento, esiti dell'invio. Senza WordPress.
// Lancio: php services/wp-plugin/tests/unit/plugin-version.test.php (esce con 1 se un controllo fallisce).

namespace {
    define('ABSPATH', __DIR__);
    class WP_Error {}
    $GLOBALS['o'] = [];      // opzioni
    $GLOBALS['cron'] = [];   // [timestamp, hook]
    $GLOBALS['calls'] = [];  // [url, args]
    $GLOBALS['reply'] = 200; // codice della risposta, 0 = rete giu'
    $GLOBALS['reads'] = [];    // opzioni lette
    $GLOBALS['autoload'] = []; // autoload chiesto a ogni scrittura
    $GLOBALS['during'] = null; // cosa succede mentre il SaaS risponde (una visita)
    function get_option($name, $default = false) { $GLOBALS['reads'][] = $name; return $GLOBALS['o'][$name] ?? $default; }
    $GLOBALS['hooks'] = [];    // add_action registrate
    // come WordPress: add_option_{nome} alla creazione, update_option_{nome} solo se il valore cambia
    function update_option($name, $value, $autoload = null) {
        $existed = array_key_exists($name, $GLOBALS['o']);
        $old = $GLOBALS['o'][$name] ?? null;
        $GLOBALS['o'][$name] = $value;
        $GLOBALS['autoload'][$name] = $autoload;
        $hook = $existed ? ($old === $value ? null : 'update_option_' . $name) : 'add_option_' . $name;
        foreach ($GLOBALS['hooks'][$hook] ?? [] as $cb) { $cb(); }
        return true;
    }
    function get_file_data($file, $headers) { return ['Version' => $GLOBALS['file_version'] ?? '1.7.0']; }
    function home_url() { return 'https://www.sito.example'; }
    function add_action($hook, $cb) { $GLOBALS['hooks'][$hook][] = $cb; }
    function wp_next_scheduled($hook) { foreach ($GLOBALS['cron'] as $e) { if ($e[1] === $hook) return $e[0]; } return false; }
    function wp_schedule_single_event($ts, $hook) { $GLOBALS['cron'][] = [$ts, $hook]; return true; }
    function wp_clear_scheduled_hook($hook) { $GLOBALS['cron'] = []; }
    $GLOBALS['body'] = '';
    function wp_remote_get($url, $args = []) {
        $GLOBALS['calls'][] = [$url, $args];
        if ($GLOBALS['during']) { ($GLOBALS['during'])(); }
        return $GLOBALS['reply'] === 0 ? new WP_Error() : ['response' => ['code' => $GLOBALS['reply']], 'body' => $GLOBALS['body']];
    }
    function wp_remote_retrieve_body($r) { return $r['body']; }
    function is_wp_error($r) { return $r instanceof WP_Error; }
    function wp_remote_retrieve_response_code($r) { return $r['response']['code']; }
    require __DIR__ . '/../../src/Hosts.php';
    require __DIR__ . '/../../src/PluginVersion.php';
}

namespace Jumpgroup\Avacy\Tests {
    use Jumpgroup\Avacy\PluginVersion as PV;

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
    function site(array $options = []) : void {
        $GLOBALS['o'] = $options + ['avacy_webspace_key' => 'acme|11111111-1111-1111-1111-111111111111'];
        $GLOBALS['cron'] = [];
        $GLOBALS['calls'] = [];
        $GLOBALS['reply'] = 200;
        $GLOBALS['body'] = '';
        $GLOBALS['reads'] = [];
        $GLOBALS['autoload'] = [];
        $GLOBALS['during'] = null;
    }
    // esegue gli eventi in coda come wp-cron.php: tolti dalla coda, poi eseguiti
    function runCron() : void {
        $events = $GLOBALS['cron'];
        $GLOBALS['cron'] = [];
        foreach ($events as $e) { PV::report(); }
    }

    // ── header ──
    $args = PV::requestArgs(['timeout' => 3, 'headers' => ['Accept' => 'application/json']]);
    check('header versione', $args['headers']['X-Avacy-Plugin-Version'] ?? null, '1.7.0');
    check('header indirizzo del sito', $args['headers']['X-Avacy-Site-Url'] ?? null, 'https://www.sito.example');
    check('gli altri header restano', $args['headers']['Accept'] ?? null, 'application/json');
    check('gli altri argomenti restano', $args['timeout'] ?? null, 3);

    // ── pianificazione ──
    site();
    PV::maybeSchedule();
    check('versione mai inviata: un evento', count($GLOBALS['cron']), 1);
    PV::maybeSchedule();
    check('gia\' pianificato: non se ne aggiunge un altro', count($GLOBALS['cron']), 1);

    site([PV::OPTION_SENT => '1.7.0']);
    PV::maybeSchedule();
    check('versione gia\' inviata: niente', count($GLOBALS['cron']), 0);

    site([PV::OPTION_SENT => '1.6.1']);
    PV::maybeSchedule();
    check('aggiornamento (1.6.1 -> 1.7.0): un evento', count($GLOBALS['cron']), 1);

    site(['avacy_webspace_key' => '']);
    PV::maybeSchedule();
    check('senza credenziali: niente', count($GLOBALS['cron']), 0);
    check('senza credenziali: versione segnata, in autoload', [$GLOBALS['o'][PV::OPTION_SENT] ?? null, $GLOBALS['autoload'][PV::OPTION_SENT] ?? null], ['1.7.0', true]);
    $GLOBALS['reads'] = [];
    PV::maybeSchedule();
    check('visita dopo: una sola opzione letta, quella gia\' in memoria', $GLOBALS['reads'], [PV::OPTION_SENT]);

    // ── invio ──
    site([PV::OPTION_SENT => '1.6.1']);
    PV::report();
    check('una sola chiamata', count($GLOBALS['calls']), 1);
    check('rotta pubblica', $GLOBALS['calls'][0][0], 'https://api.avacy.eu/wp/validate/acme/11111111-1111-1111-1111-111111111111');
    check('con la versione', $GLOBALS['calls'][0][1]['headers']['X-Avacy-Plugin-Version'] ?? null, '1.7.0');
    check('200: segnata come inviata', $GLOBALS['o'][PV::OPTION_SENT], '1.7.0');
    check('200: nessun nuovo tentativo', count($GLOBALS['cron']), 0);

    foreach (['team_not_found', 'webspace_not_found'] as $error) {
        site();
        $GLOBALS['reply'] = 404;
        $GLOBALS['body'] = json_encode(['message' => $error, 'error' => $error]);
        PV::report();
        check("404 $error (verdetto del SaaS): chiusa, niente nuovi tentativi", [$GLOBALS['o'][PV::OPTION_SENT] ?? null, count($GLOBALS['cron'])], ['1.7.0', 0]);
        check("404 $error: credenziali intatte", $GLOBALS['o']['avacy_webspace_key'], 'acme|11111111-1111-1111-1111-111111111111');
    }

    $failuresByReply = [
        'rete giu\'' => [0, ''],
        '503' => [503, '{"error":"service_unavailable"}'],
        '502' => [502, '<html>Bad Gateway</html>'],
        '404 senza codice (un proxy)' => [404, '404 page not found'],
    ];
    foreach ($failuresByReply as $label => [$code, $body]) {
        site([PV::OPTION_SENT => '1.6.1']);
        $GLOBALS['reply'] = $code;
        $GLOBALS['body'] = $body;
        $before = time();
        PV::report();
        check("$label: opzione invariata", $GLOBALS['o'][PV::OPTION_SENT], '1.6.1');
        check("$label: un nuovo tentativo", count($GLOBALS['cron']), 1);
        check("$label: fra 3 ore", ($GLOBALS['cron'][0][0] ?? 0) - $before >= 3 * 3600, true);
    }

    site(['avacy_webspace_key' => '']);
    PV::report();
    check('senza credenziali: nessuna chiamata', count($GLOBALS['calls']), 0);

    site([PV::OPTION_SENT => '1.7.0']);
    PV::report();
    check('versione gia\' inviata: report() non chiama', count($GLOBALS['calls']), 0);

    // la visita arriva mentre report() aspetta il SaaS: l'evento e' gia' fuori dalla coda e l'opzione e' vecchia
    site([PV::OPTION_SENT => '1.6.1']);
    PV::maybeSchedule();
    $GLOBALS['during'] = function () { PV::maybeSchedule(); };
    runCron();
    $GLOBALS['during'] = null;
    check('visita durante l\'invio: ripianifica un evento', count($GLOBALS['cron']), 1);
    runCron();
    check('visita durante l\'invio: una sola chiamata in tutto', count($GLOBALS['calls']), 1);
    check('200: in autoload', $GLOBALS['autoload'][PV::OPTION_SENT] ?? null, true);

    site(['avacy_webspace_key' => '22222222-2222-2222-2222-222222222222', 'avacy_tenant' => 'vecchio']);
    PV::report();
    check('chiave nel formato vecchio: tenant dall\'opzione', $GLOBALS['calls'][0][0] ?? null, 'https://api.avacy.eu/wp/validate/vecchio/22222222-2222-2222-2222-222222222222');

    // ── primo collegamento col SaaS giu' (regressione della revisione) ──
    site(['avacy_webspace_key' => '']);
    PV::registerHooks();
    PV::maybeSchedule();
    check('scollegato: versione corrente, niente in coda', [$GLOBALS['o'][PV::OPTION_SENT] ?? null, count($GLOBALS['cron'])], ['1.7.0', 0]);
    // il Salva scrive le credenziali anche quando /wp/validate fallisce
    update_option('avacy_webspace_key', 'acme|11111111-1111-1111-1111-111111111111');
    check('Salva: versione da inviare, in autoload', [$GLOBALS['o'][PV::OPTION_SENT] ?? null, $GLOBALS['autoload'][PV::OPTION_SENT] ?? null], [PV::PENDING, true]);
    PV::maybeSchedule();
    check('visita dopo il Salva: un evento', count($GLOBALS['cron']), 1);
    $GLOBALS['reply'] = 503;
    runCron();
    check('SaaS giu\': nuovo tentativo, ancora da inviare', [count($GLOBALS['cron']), $GLOBALS['o'][PV::OPTION_SENT]], [1, PV::PENDING]);
    $GLOBALS['reply'] = 200;
    runCron();
    check('SaaS su: inviata', [count($GLOBALS['calls']), $GLOBALS['o'][PV::OPTION_SENT]], [2, '1.7.0']);

    // chiave salvata uguale: nessun nuovo invio
    update_option('avacy_webspace_key', 'acme|11111111-1111-1111-1111-111111111111');
    PV::maybeSchedule();
    check('stessa chiave: niente in coda', count($GLOBALS['cron']), 0);
    // spazio web cambiato: di nuovo da inviare
    update_option('avacy_webspace_key', 'acme|22222222-2222-2222-2222-222222222222');
    PV::maybeSchedule();
    check('chiave cambiata: un evento', count($GLOBALS['cron']), 1);
    $GLOBALS['hooks'] = [];

    // collegato e aggiornato da una versione senza opzione: l'opzione nasce subito (niente query per visita)
    site();
    PV::maybeSchedule();
    check('opzione mancante: nasce da inviare, in autoload', [$GLOBALS['o'][PV::OPTION_SENT] ?? null, $GLOBALS['autoload'][PV::OPTION_SENT] ?? null, count($GLOBALS['cron'])], [PV::PENDING, true, 1]);

    echo ($failures === 0 ? "✔" : "✘") . " plugin-version: " . ($count - $failures) . "/$count\n";
    exit($failures === 0 ? 0 : 1);
}
