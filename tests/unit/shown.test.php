<?php
// Test unitari di ConsentFeatures::shown() e del campo features_shown, senza WordPress.
// Lancio: php services/wp-plugin/tests/unit/shown.test.php (esce con 1 se un controllo fallisce).

namespace {
    define('ABSPATH', __DIR__);
    $GLOBALS['avacy_test_options'] = [];
    function __($text, $domain = null) { return $text; }
    function get_option($name, $default = false) { return $GLOBALS['avacy_test_options'][$name] ?? $default; }
    require __DIR__ . '/../../src/ConsentFeatures.php';
    require __DIR__ . '/../../src/FormSubmission.php';
}

namespace Jumpgroup\Avacy\Tests {
    use Jumpgroup\Avacy\ConsentFeatures as CF;
    use Jumpgroup\Avacy\FormSubmission;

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
    // le scelte salvate del form, come le salva la dashboard
    function choices(array $byKey, string $type = 'HTML Forms', $id = 7) : void {
        $GLOBALS['avacy_test_options'] = [];
        foreach ($byKey as $key => $choice) {
            $GLOBALS['avacy_test_options'][CF::optionName($type, $id, $key)] = $choice;
        }
    }
    function shown(array $ticked, array $visible, string $type = 'HTML Forms', $id = 7) : array {
        return CF::shown($type, $id, $ticked, $visible);
    }
    // accepted() di prima della modifica, per il confronto
    function acceptedBefore(string $type, $id, array $tickedSlugs) : array {
        $keys = [];
        foreach (CF::active() as $feature) {
            $choice = CF::choice($type, $id, $feature);
            if ($choice === CF::ACKNOWLEDGED) {
                $keys[] = $feature['key'];
            } elseif ($choice !== CF::NONE && in_array(substr($choice, strlen('field:')), $tickedSlugs, true)) {
                $keys[] = $feature['key'];
            }
        }
        return $keys;
    }

    $ack = ['privacy_policy', 'cookie_policy'];

    // form mai salvato: privacy e cookie in presa visione, le altre «nessun campo»
    choices([]);
    check('mai salvato', shown(['NEWS'], ['NEWS']), ['accepted' => $ack, 'shown' => $ack]);

    // casella collegata
    choices(['newsletter' => 'field:NEWS']);
    check('spuntata', shown(['NEWS'], ['NEWS']), ['accepted' => [...$ack, 'newsletter'], 'shown' => [...$ack, 'newsletter']]);
    check('visibile, non spuntata', shown([], ['NEWS']), ['accepted' => $ack, 'shown' => [...$ack, 'newsletter']]);
    check('spuntata ma non tra le visibili: e\' mostrata lo stesso', shown(['NEWS'], []), ['accepted' => [...$ack, 'newsletter'], 'shown' => [...$ack, 'newsletter']]);
    check('casella assente dal form', shown([], ['ALTRA']), ['accepted' => $ack, 'shown' => $ack]);
    check('nomi normalizzati: «NEWS LETTER» e\' la casella NEWS_LETTER', (function () { choices(['newsletter' => 'field:NEWS_LETTER']); return shown([], ['NEWS LETTER']); })(), ['accepted' => ['privacy_policy', 'cookie_policy'], 'shown' => ['privacy_policy', 'cookie_policy', 'newsletter']]);
    check('nomi normalizzati anche per le spunte', shown(['NEWS LETTER'], []), ['accepted' => ['privacy_policy', 'cookie_policy', 'newsletter'], 'shown' => ['privacy_policy', 'cookie_policy', 'newsletter']]);

    // «nessun campo» esplicito: mai mostrata, anche se una casella con lo stesso nome c'e'
    choices(['newsletter' => 'none', 'marketing' => 'field:none']);
    check('nessun campo', shown(['none'], ['none']), ['accepted' => [...$ack, 'marketing'], 'shown' => [...$ack, 'marketing']]);

    // privacy su casella: niente presa visione per lei
    choices(['privacy_policy' => 'field:PRIV']);
    check('privacy su casella non spuntata', shown([], ['PRIV']), ['accepted' => ['cookie_policy'], 'shown' => $ack]);
    check('privacy su casella spuntata', shown(['PRIV'], ['PRIV']), ['accepted' => $ack, 'shown' => $ack]);
    check('privacy su casella assente', shown([], []), ['accepted' => ['cookie_policy'], 'shown' => ['cookie_policy']]);

    // lista vuota: privacy e cookie sulla stessa casella non spuntata
    choices(['privacy_policy' => 'field:NEWS', 'cookie_policy' => 'field:NEWS']);
    check('lista vuota con casella visibile', shown([], ['NEWS']), ['accepted' => [], 'shown' => $ack]);

    // una casella su piu' voci, ordine della mappa qualunque sia l'ordine in ingresso
    choices(['terms_and_conditions' => 'field:A', 'newsletter' => 'field:B', 'marketing' => 'field:A']);
    check('ordine della mappa', shown(['A'], ['B', 'A']), ['accepted' => [...$ack, 'marketing', 'terms_and_conditions'], 'shown' => [...$ack, 'newsletter', 'marketing', 'terms_and_conditions']]);

    // WPForms: la chiave della casella e' id:<N>
    choices(['newsletter' => 'field:id:3'], 'WP Forms', 12);
    check('chiave id:3', shown([], ['id:3'], 'WP Forms', 12), ['accepted' => $ack, 'shown' => [...$ack, 'newsletter']]);
    check('scelta di un altro form', shown([], ['id:3'], 'WP Forms', 13), ['accepted' => $ack, 'shown' => $ack]);

    // valore salvato non riconosciuto: vale la scelta di partenza, come in accepted()
    choices(['privacy_policy' => 'field:', 'newsletter' => 'acknowledged']);
    check('valori non riconosciuti', shown([''], ['']), ['accepted' => $ack, 'shown' => $ack]);

    // a caso: accepted() identica a prima, e ogni accettata e' anche mostrata
    mt_srand(42);
    $pool = ['A', 'B', 'C', 'id:3', 'NEWS'];
    $options = ['acknowledged', 'none', 'field:A', 'field:B', 'field:C', 'field:id:3', 'field:NEWS', 'field:', 'boh'];
    $sameBefore = true;
    $subset = true;
    for ($i = 0; $i < 3000; $i++) {
        $byKey = [];
        foreach (CF::all() as $feature) {
            if (mt_rand(0, 3)) {
                $byKey[$feature['key']] = $options[mt_rand(0, count($options) - 1)];
            }
        }
        choices($byKey);
        $ticked = array_values(array_filter($pool, function () { return mt_rand(0, 1); }));
        $visible = array_values(array_filter($pool, function () { return mt_rand(0, 1); }));
        $r = shown($ticked, $visible);
        $sameBefore = $sameBefore && CF::accepted('HTML Forms', 7, $ticked) === acceptedBefore('HTML Forms', 7, $ticked) && $r['accepted'] === acceptedBefore('HTML Forms', 7, $ticked);
        $subset = $subset && array_diff($r['accepted'], $r['shown']) === [];
    }
    check('a caso: accepted() come prima', $sameBefore, true);
    check('a caso: accettate dentro le mostrate', $subset, true);

    // FormSubmission: senza voci mostrate il corpo e' quello di oggi; con, il campo in fondo
    $sub = function (array $features) { return new FormSubmission('1.2.3.4', 'form', 'accepted', '[]', 'a@b.it', 'plugin', $features, '<form>'); };
    $keysToday = ['ip_address', 'consent_type', 'optin', 'consent_data', 'identifier', 'source', 'consent_features', 'html_form'];
    check('corpo senza voci mostrate', array_keys($sub($ack)->getPayload()), $keysToday);
    $p = $sub($ack)->setFeaturesShown([...$ack, 'newsletter'])->getPayload();
    check('chiavi con voci mostrate', array_keys($p), [...$keysToday, 'features_shown']);
    check('voci mostrate', $p['features_shown'], [...$ack, 'newsletter']);
    check('optin invariato', $p['optin'], 'accepted');
    $p = $sub([])->setFeaturesShown([])->getPayload();
    check('mostrate vuote: \'[]\'', $p['features_shown'], '[]');
    check('respinto come oggi', [$p['optin'], $p['consent_features']], ['rejected', '[]']);
    $p = $sub([])->setFeaturesShown($ack)->getPayload();
    check('respinto con voci mostrate: optin invariato', [$p['optin'], $p['consent_features'], $p['features_shown']], ['rejected', '[]', $ack]);
    check('chiavi rinumerate', $sub($ack)->setFeaturesShown([3 => 'newsletter'])->getPayload()['features_shown'], ['newsletter']);

    echo ($failures ? "✘ $failures falliti" : '✔ tutti verdi') . " su $count controlli\n";
    exit($failures ? 1 : 0);
}
