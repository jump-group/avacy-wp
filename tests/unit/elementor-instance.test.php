<?php
// Test unitari delle impostazioni per istanza dei form Elementor (istanza -> chiave vecchia -> spento), senza WordPress.
// Lancio: php services/wp-plugin/tests/unit/elementor-instance.test.php (esce con 1 se un controllo fallisce).

namespace {
    define('ABSPATH', __DIR__);
    define('AVACY_API_URL', 'https://api.test');
    $GLOBALS['o'] = [];
    $GLOBALS['sent'] = [];
    function __($text, $domain = null) { return $text; }
    function get_option($name, $default = false) { return array_key_exists($name, $GLOBALS['o']) ? $GLOBALS['o'][$name] : $default; }
    function wp_load_alloptions() { return $GLOBALS['o']; }
    function sanitize_text_field($v) { return trim((string) $v); }
    function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
    function home_url() { return 'https://sito.test'; }
    function add_action(...$args) {}
    // tipo di richiesta: pagina admin salvo diversa indicazione
    $GLOBALS['ajax'] = false; $GLOBALS['cron'] = false; $GLOBALS['pagenow'] = 'admin.php';
    function wp_doing_ajax() { return $GLOBALS['ajax']; }
    function wp_doing_cron() { return $GLOBALS['cron']; }
    function maybe_unserialize($v) { return is_string($v) && preg_match('/^a:\d+:\{/', $v) ? unserialize($v) : $v; }
    function add_option($name, $value = '', $deprecated = '', $autoload = null) { if (array_key_exists($name, $GLOBALS['o'])) { return false; } $GLOBALS['o'][$name] = $value; $GLOBALS['autoload'][$name] = $autoload; return true; }
    // le righe di _elementor_data che la fotografia legge
    $GLOBALS['wpdb'] = new class {
        public $postmeta = 'wp_postmeta';
        public $posts = 'wp_posts';
        public $rows = [];
        public $queries = 0;
        public $last_error = '';
        public $failAt = 0;
        // a lotti come la query vera: meta_id > ultimo letto, al massimo LIMIT righe
        public function prepare($sql, ...$args) { return [$sql, $args]; }
        // detectAllForms: titolo e _elementor_data per gli id del lotto
        public $postRows = [];
        public $batches = [];
        public function get_results($q) {
            $this->queries++;
            if ($this->failAt === $this->queries) { $this->last_error = 'MySQL server has gone away'; return null; }
            [$sql, $args] = $q;
            if (strpos($sql, 'p.ID IN') !== false) {
                $this->batches[] = $args;
                return array_values(array_filter($this->postRows, function ($r) use ($args) { return in_array((int) $r->ID, $args, true); }));
            }
            $after = array_values(array_filter($this->rows, function ($r) use ($args) { return $r->meta_id > $args[1]; }));
            return array_slice($after, 0, $args[2]);
        }
    };
    // WP_Query: restituisce gli id preparati dal test e ricorda gli argomenti
    class WP_Query {
        public static $args = null;
        public static $ids = [];
        public function query($args) { self::$args = $args; return self::$ids; }
    }
    function get_post_types() { return ['post' => 'post', 'page' => 'page', 'revision' => 'revision', 'attachment' => 'attachment', 'nav_menu_item' => 'nav_menu_item', 'product' => 'product']; }
    function wp_remote_request($url, $args) { $GLOBALS['sent'][] = $args['body']; return ['response' => ['code' => 201]]; }
    // per saveForms e formsNotice
    $GLOBALS['writes'] = [];
    function update_option($name, $value) { $GLOBALS['o'][$name] = $value; $GLOBALS['writes'][] = $name; return true; }
    function add_settings_error($setting, $code, $message, $type = 'error') { $GLOBALS['errors'][] = $message; }
    function wp_unslash($v) { return is_array($v) ? array_map('wp_unslash', $v) : (is_string($v) ? stripslashes($v) : $v); }
    function wp_slash($v) { return is_array($v) ? array_map('wp_slash', $v) : (is_string($v) ? addslashes($v) : $v); }
    function get_current_screen() { return (object) ['id' => 'toplevel_page_avacy-plugin-settings']; }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
    function esc_url($v) { return (string) $v; }
    function esc_html__($text, $domain = null) { return esc_html($text); }
    foreach (['Interfaces/Form', 'Form', 'FormSubmission', 'ConsentFeatures', 'Hosts', 'SendFormsToConsentSolution', 'SaasFeatures', 'Integrations/ElementorForms', 'AddAdminInterface'] as $f) {
        require __DIR__ . '/../../src/' . $f . '.php';
    }
}

namespace ElementorPro {
    class Plugin {}
}

namespace ElementorPro\Modules\Forms {
    class Module {
        // come Elementor Pro: il primo elemento con quell'id, a ogni profondita'
        public static function find_element_recursive($elements, $id) {
            foreach ($elements as $element) {
                if (($element['id'] ?? null) === $id) return $element;
                if (!empty($element['elements'])) { $found = self::find_element_recursive($element['elements'], $id); if ($found) return $found; }
            }
            return false;
        }
    }
}

namespace Jumpgroup\Avacy\Tests {
    use Jumpgroup\Avacy\AddAdminInterface as A;
    use Jumpgroup\Avacy\ConsentFeatures as CF;
    use Jumpgroup\Avacy\Form;
    use Jumpgroup\Avacy\Integrations\ElementorForms as EF;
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
    const T = 'Elementor Forms';
    // le opzioni di un form come le scrive la dashboard
    function saved(string $id, string $enabled, string $identifier, array $fields, array $features = []) : void {
        $GLOBALS['o'][S::enabledOptionName(T, $id)] = $enabled;
        $GLOBALS['o'][S::identifierOptionName(T, $id)] = $identifier;
        foreach ($fields as $name => $value) {
            $GLOBALS['o']['avacy_form_field_elementorforms_' . $id . '_' . $name] = $value;
        }
        foreach ($features as $key => $choice) {
            $GLOBALS['o'][CF::optionName(T, $id, $key)] = $choice;
        }
    }
    function reset_all() : void {
        $GLOBALS['o'] = ['avacy_api_token' => 'tok', 'avacy_tenant' => 'ten', 'avacy_webspace_id' => '9'];
        $GLOBALS['sent'] = [];
    }
    // il gestore di Elementor Pro: get_current_form() porta l'id del widget nel documento form_post_id
    function handler(string $currentId) {
        return new class($currentId) {
            private $id;
            public function __construct($id) { $this->id = $id; }
            public function get_current_form() { return ['id' => $this->id, 'settings' => []]; }
        };
    }
    // un invio dal widget $widget nel documento $post, come lo passa Elementor Pro (senza gestore: id della pagina)
    function submit($post, string $widget, $handler = null) : ?array {
        $GLOBALS['sent'] = [];
        $record = new class($post, $widget) {
            private $post; private $widget;
            public function __construct($post, $widget) { $this->post = $post; $this->widget = $widget; }
            public function get($what) {
                if ($what === 'form_settings') {
                    return ['id' => $this->widget, 'form_post_id' => $this->post];
                }
                return [
                    'email' => ['type' => 'email', 'value' => 'a@b.it'],
                    'name' => ['type' => 'text', 'value' => 'Ada'],
                    'news' => ['type' => 'acceptance', 'value' => 'on'],
                ];
            }
        };
        $_SERVER['REMOTE_ADDR'] = '1.2.3.4';
        EF::elementorFormSubmitted($record, $handler);
        return $GLOBALS['sent'][0] ?? null;
    }

    // una riga della dashboard come la costruisce detectAllForms
    function row($post, string $widget, string $title = 'Contatti', string $page = '') : Form {
        $f = new Form(EF::instanceId($post, $widget), T, [['name' => 'email', 'type' => 'elementorforms']], [], $title);
        $f->setSettingsId(EF::settingsId($post, $widget));
        $f->setLocation($page !== '' ? $page : 'Pagina ' . $post);
        return $f;
    }
    function ids(array $forms) : array { return array_map(function ($f) { return $f->getId(); }, $forms); }

    // chiave e risoluzione
    reset_all();
    check('chiave per istanza', EF::instanceId(12, 'abc1234'), '12_abc1234');
    check('mai salvato: si legge la chiave vecchia', EF::settingsId(12, 'abc1234'), 'abc1234');
    check('senza documento: chiave vecchia', EF::settingsId(0, 'abc1234'), 'abc1234');
    check('documento non numerico: chiave vecchia', EF::settingsId('', 'abc1234'), 'abc1234');
    check('mai salvato da nessuna parte: spento', S::isEnabled(T, EF::settingsId(12, 'abc1234')), false);
    check('mai salvato: nessun invio', submit(12, 'abc1234'), null);

    // chiave vecchia sola: tutte le copie ereditano
    saved('abc1234', 'on', 'email', ['email' => 'on', 'name' => 'off'], ['newsletter' => 'field:news']);
    check('copia 1 eredita', EF::settingsId(12, 'abc1234'), 'abc1234');
    check('copia 2 eredita', EF::settingsId(13, 'abc1234'), 'abc1234');
    $legacyBody = submit(12, 'abc1234');
    check('invio con la chiave vecchia', $legacyBody['identifier'] ?? null, 'a@b.it');
    check('voci dalla chiave vecchia', $legacyBody['consent_features'] ?? null, ['privacy_policy', 'cookie_policy', 'newsletter']);
    check('copia 2 manda lo stesso corpo', submit(13, 'abc1234'), $legacyBody);

    // copia 2 salvata: possiede tutto, anche l'interruttore spento; copia 1 resta sulla chiave vecchia
    saved('13_abc1234', 'on', 'name', ['email' => 'on', 'name' => 'on']);
    check('copia 2 possiede', EF::settingsId(13, 'abc1234'), '13_abc1234');
    check('copia 1 eredita ancora', EF::settingsId(12, 'abc1234'), 'abc1234');
    $b2 = submit(13, 'abc1234');
    check('copia 2: identificativo suo', $b2['identifier'] ?? null, 'Ada');
    check('copia 2: campi suoi', $b2['consent_data'] ?? null, [['label' => 'email', 'value' => 'a@b.it'], ['label' => 'name', 'value' => 'Ada']]);
    // per gruppo: la voce mancante sull'istanza e' la predefinita, non quella della chiave vecchia
    check('copia 2: voce non presa dalla chiave vecchia', $b2['consent_features'] ?? null, ['privacy_policy', 'cookie_policy']);
    check('copia 1 invariata', submit(12, 'abc1234'), $legacyBody);

    // istanza salvata spenta: nessun invio, anche se la chiave vecchia e' accesa
    saved('14_abc1234', 'off', 'off', ['email' => 'off', 'name' => 'off']);
    check('istanza spenta: niente stato misto', submit(14, 'abc1234'), null);
    // interruttore salvato vuoto: possiede lo stesso
    $GLOBALS['o'][S::enabledOptionName(T, '15_abc1234')] = '';
    check('interruttore vuoto: possiede', EF::settingsId(15, 'abc1234'), '15_abc1234');

    // le chiavi vecchie non si toccano
    check('chiave vecchia intatta', [get_option('avacy_elementor_forms_abc1234_radio_enabled'), get_option('avacy_elementor_forms_abc1234_form_user_identifier')], ['on', 'email']);

    // nessuna collisione di prefisso tra i campi della chiave vecchia e quelli dell'istanza
    reset_all();
    saved('abc1234', 'on', 'email', ['email' => 'on']);
    saved('12_abc1234', 'on', 'email', ['name' => 'on', 'email' => 'off']);
    $b = submit(12, 'abc1234');
    check('campi solo dell\'istanza', $b['consent_data'] ?? null, [['label' => 'name', 'value' => 'Ada']]);

    // Form: legge dall'id salvato, altrimenti dal suo
    $f = new Form('12_abc1234', T, []);
    check('Form senza id di lettura', $f->getSettingsId(), '12_abc1234');
    $f->setSettingsId('abc1234');
    $f->setLocation('Contatti');
    check('Form con id di lettura', [$f->getId(), $f->getSettingsId(), $f->getLocation()], ['12_abc1234', 'abc1234', 'Contatti']);

    // fotografia: i quattro rami di settingsId
    reset_all();
    saved('abc1234', 'on', 'email', ['email' => 'on']);
    $legacy = EF::LEGACY_INSTANCES_OPTION;
    // 2) fotografia assente: tutte le copie ereditano, come prima
    check('ramo 2: fotografia assente, eredita', EF::settingsId(99, 'abc1234'), 'abc1234');
    $GLOBALS['o'][$legacy] = ['12_abc1234'];
    // 3) nell'elenco: eredita
    check('ramo 3: istanza nell\'elenco, eredita', EF::settingsId(12, 'abc1234'), 'abc1234');
    check('ramo 3: invia con la chiave vecchia', submit(12, 'abc1234')['identifier'] ?? null, 'a@b.it');
    // 4) non nell'elenco: istanza, spenta e vuota
    check('ramo 4: copia nuova, istanza', EF::settingsId(99, 'abc1234'), '99_abc1234');
    check('ramo 4: copia nuova spenta', S::isEnabled(T, EF::settingsId(99, 'abc1234')), false);
    check('ramo 4: copia nuova non invia', submit(99, 'abc1234'), null);
    $news = array_values(array_filter(CF::all(), function ($f) { return $f['key'] === 'newsletter'; }))[0];
    $GLOBALS['o'][CF::optionName(T, 'abc1234', 'newsletter')] = 'field:news';
    check('ramo 4: nessuna voce ereditata', CF::choice(T, EF::settingsId(99, 'abc1234'), $news), CF::defaultChoice($news));
    // 1) istanza salvata: vince su tutto, anche se e' nell'elenco
    saved('12_abc1234', 'on', 'name', ['name' => 'on']);
    check('ramo 1: istanza salvata vince sull\'elenco', EF::settingsId(12, 'abc1234'), '12_abc1234');
    saved('99_abc1234', 'on', 'name', ['name' => 'on']);
    check('ramo 1: copia nuova configurata invia', submit(99, 'abc1234')['identifier'] ?? null, 'Ada');
    // elenco vuoto (sito senza form all'aggiornamento): ogni copia e' nuova
    $GLOBALS['o'][$legacy] = [];
    check('elenco vuoto: copia nuova', EF::settingsId(50, 'abc1234'), '50_abc1234');
    // opzione rovinata (non un elenco): si comporta come assente, mai spegnere
    $GLOBALS['o'][$legacy] = 'x';
    check('opzione non elenco: eredita', EF::settingsId(50, 'abc1234'), 'abc1234');

    // lo scatto: ogni widget form a ogni profondita', una volta sola, non caricato a ogni pagina
    reset_all();
    $GLOBALS['wpdb']->queries = 0;
    $GLOBALS['wpdb']->rows = [
        (object) ['meta_id' => 1, 'post_id' => '12', 'meta_value' => json_encode([['elType' => 'container', 'elements' => [['elType' => 'widget', 'widgetType' => 'form', 'id' => 'abc1234'], ['elType' => 'container', 'elements' => [['elType' => 'widget', 'widgetType' => 'form', 'id' => 'def5678']]]]]])],
        (object) ['meta_id' => 2, 'post_id' => '13', 'meta_value' => json_encode([['elType' => 'widget', 'widgetType' => 'form', 'id' => 'abc1234'], ['elType' => 'widget', 'widgetType' => 'text-editor', 'id' => 'zzz']])],
        (object) ['meta_id' => 3, 'post_id' => '14', 'meta_value' => 'non json'],
    ];
    EF::snapshotLegacyInstances();
    check('scatto: istanze trovate', get_option($legacy), ['12_abc1234', '12_def5678', '13_abc1234']);
    check('scatto: non caricata a ogni pagina', $GLOBALS['autoload'][$legacy], false);
    $GLOBALS['wpdb']->rows = [(object) ['meta_id' => 9, 'post_id' => '20', 'meta_value' => json_encode([['elType' => 'widget', 'widgetType' => 'form', 'id' => 'abc1234']])]];
    EF::snapshotLegacyInstances();
    check('scatto una volta sola', [get_option($legacy), $GLOBALS['wpdb']->queries], [['12_abc1234', '12_def5678', '13_abc1234'], 1]);
    reset_all();
    $GLOBALS['wpdb']->rows = [];
    EF::snapshotLegacyInstances();
    check('scatto senza form: elenco vuoto, non assente', get_option($legacy), []);
    // piu' lotti: nessuna riga persa al confine
    reset_all();
    $GLOBALS['wpdb']->queries = 0;
    $GLOBALS['wpdb']->rows = [];
    for ($i = 1; $i <= 120; $i++) {
        $GLOBALS['wpdb']->rows[] = (object) ['meta_id' => $i * 3, 'post_id' => (string) (1000 + $i), 'meta_value' => json_encode([['elType' => 'widget', 'widgetType' => 'form', 'id' => 'abc1234']])];
    }
    EF::snapshotLegacyInstances();
    $all = get_option($legacy);
    check('lotti: tutte le 120 istanze', [count($all), $all[0], $all[49], $all[50], $all[119]], [120, '1001_abc1234', '1050_abc1234', '1051_abc1234', '1120_abc1234']);
    check('lotti: tre query da 50', $GLOBALS['wpdb']->queries, 3);
    // query fallita (prima o a meta'): nessuna fotografia, le copie continuano a ereditare
    foreach ([1, 2] as $failAt) {
        reset_all();
        saved('abc1234', 'on', 'email', ['email' => 'on']);
        $GLOBALS['wpdb']->queries = 0;
        $GLOBALS['wpdb']->failAt = $failAt;
        EF::snapshotLegacyInstances();
        check("query fallita al lotto $failAt: nessuna fotografia", get_option($legacy), false);
        check("query fallita al lotto $failAt: si eredita", EF::settingsId(1001, 'abc1234'), 'abc1234');
        $GLOBALS['wpdb']->failAt = 0;
        $GLOBALS['wpdb']->last_error = '';
    }
    EF::snapshotLegacyInstances();
    check('alla richiesta dopo si scatta', count(get_option($legacy)), 120);
    // solo all'apertura di una pagina admin: ajax (invii Elementor), admin-post e cron non scattano
    foreach (['ajax' => ['ajax', true], 'admin-post' => ['pagenow', 'admin-post.php'], 'cron' => ['cron', true]] as $kind => [$var, $value]) {
        reset_all();
        saved('abc1234', 'on', 'email', ['email' => 'on']);
        $GLOBALS['wpdb']->queries = 0;
        $before = $GLOBALS[$var];
        $GLOBALS[$var] = $value;
        EF::snapshotLegacyInstances();
        check("$kind: nessuna fotografia, nessuna query", [get_option($legacy), $GLOBALS['wpdb']->queries], [false, 0]);
        check("$kind: si legge la chiave vecchia", EF::settingsId(1001, 'abc1234'), 'abc1234');
        $GLOBALS[$var] = $before;
    }
    // prova al contrario: la pagina admin dopo scatta
    EF::snapshotLegacyInstances();
    check('pagina admin: fotografia scattata', count(get_option($legacy)), 120);
    check('pagina admin: copia nata dopo, spenta', EF::settingsId(5000, 'abc1234'), '5000_abc1234');

    // _elementor_data serializzato come array (importatori): letto lo stesso
    reset_all();
    $GLOBALS['wpdb']->rows = [(object) ['meta_id' => 1, 'post_id' => '30', 'meta_value' => serialize([['elType' => 'widget', 'widgetType' => 'form', 'id' => 'ser1234']])]];
    EF::snapshotLegacyInstances();
    check('dati serializzati letti', get_option($legacy), ['30_ser1234']);


    // widget globale: form_settings['id'] e' il segnaposto della pagina, form_post_id il template, l'id vero viene dal gestore
    reset_all();
    saved('g9g9g9g', 'on', 'email', ['email' => 'on']);
    $GLOBALS['o'][$legacy] = ['27_g9g9g9g'];
    check('globale: invia con la chiave del widget vero', submit(27, 'gp00001', handler('g9g9g9g'))['identifier'] ?? null, 'a@b.it');
    check('globale: seconda pagina, stesso widget', submit(27, 'gq00001', handler('g9g9g9g'))['identifier'] ?? null, 'a@b.it');
    // prova al contrario: con l'id della pagina (come la 1.6.1) non parte niente
    check('globale: col segnaposto della pagina nessun invio', submit(27, 'gp00001'), null);
    // pagina normale: gestore e form_settings coincidono, stesso corpo di prima
    saved('d4d4d4d', 'on', 'email', ['email' => 'on', 'name' => 'on']);
    $GLOBALS['o'][$legacy] = ['52_d4d4d4d', '27_g9g9g9g'];
    check('pagina normale: stesso corpo col gestore', submit(52, 'd4d4d4d', handler('d4d4d4d')), submit(52, 'd4d4d4d'));
    // gestore senza id o diverso dall'atteso: si torna a form_settings
    $odd = new class { public function get_current_form() { return null; } };
    check('gestore senza form: id di form_settings', submit(52, 'd4d4d4d', $odd)['identifier'] ?? null, 'a@b.it');
    $noMethod = new class {};
    check('gestore senza metodo: id di form_settings', submit(52, 'd4d4d4d', $noMethod)['identifier'] ?? null, 'a@b.it');

    // avviso: solo le copie nuove (senza chiavi proprie, fuori dalla fotografia) di un form acceso altrove
    reset_all();
    saved('d4d4d4d', 'on', 'email', ['email' => 'on']);
    $GLOBALS['o'][$legacy] = ['52_d4d4d4d', '53_d4d4d4d', '60_e5e5e5e'];
    $rows = [row(52, 'd4d4d4d'), row(53, 'd4d4d4d'), row(166, 'd4d4d4d'), row(60, 'e5e5e5e'), row(170, 'e5e5e5e')];
    check('avviso: solo la copia nuova del form acceso', ids(EF::newCopiesToConfigure($rows)), ['166_d4d4d4d']);
    // prova al contrario: chiave vecchia spenta e nessuna istanza accesa, niente avviso
    $GLOBALS['o'][S::enabledOptionName(T, 'd4d4d4d')] = 'off';
    check('avviso: form spento ovunque, niente', ids(EF::newCopiesToConfigure([row(52, 'd4d4d4d'), row(166, 'd4d4d4d')])), []);
    // acceso su un'altra istanza (chiave vecchia spenta)
    saved('53_d4d4d4d', 'on', 'email', ['email' => 'on']);
    check('avviso: acceso su un\'altra istanza', ids(EF::newCopiesToConfigure([row(52, 'd4d4d4d'), row(53, 'd4d4d4d'), row(166, 'd4d4d4d')])), ['166_d4d4d4d']);
    // la copia salvata (anche spenta) ha chiavi proprie: niente avviso
    saved('166_d4d4d4d', 'off', 'off', ['email' => 'off']);
    check('avviso: copia gia\' salvata, niente', ids(EF::newCopiesToConfigure([row(53, 'd4d4d4d'), row(166, 'd4d4d4d')])), []);
    // fotografia assente: nessuna copia e' nuova
    reset_all();
    saved('d4d4d4d', 'on', 'email', ['email' => 'on']);
    check('avviso: fotografia assente, niente', ids(EF::newCopiesToConfigure([row(52, 'd4d4d4d'), row(166, 'd4d4d4d')])), []);
    // un form Elementor mai configurato da nessuna parte: niente avviso (si trova gia' nella tabella)
    $GLOBALS['o'][$legacy] = ['52_d4d4d4d'];
    check('avviso: form nuovo mai configurato, niente', ids(EF::newCopiesToConfigure([row(71, 'n1n1n1n')])), []);

    // l'HTML dell'avviso nella pagina Avacy: nome · pagina, link alla riga
    function setDetected(array $forms) : void {
        $p = new \ReflectionProperty(A::class, 'detectedForms');
        $p->setAccessible(true);
        $p->setValue(null, $forms);
    }
    setDetected([row(52, 'd4d4d4d', 'Contatti', 'Chi siamo'), row(166, 'd4d4d4d', 'Contatti', 'Chi siamo (copia) <b>')]);
    ob_start();
    A::formsNotice();
    $html = ob_get_clean();
    check('avviso: titolo', strpos($html, 'Avacy: new forms to configure.') !== false, true);
    check('avviso: voce con nome, pagina e link, escapata', strpos($html, '<li><a href="#avacy-form-elementor_forms_166_d4d4d4d" class="AvacyNoticeLink">Contatti · Chi siamo (copia) &lt;b&gt;</a></li>') !== false, true);
    check('avviso: l\'istanza che eredita non c\'e\'', strpos($html, '52_d4d4d4d'), false);
    // prova al contrario: senza copie nuove nessun avviso
    setDetected([row(52, 'd4d4d4d', 'Contatti', 'Chi siamo')]);
    ob_start();
    A::formsNotice();
    check('avviso: senza copie nuove niente HTML', ob_get_clean(), '');

    // salvataggio dal pacchetto (saveForms): solo chiavi d'istanza, la chiave vecchia non si tocca
    reset_all();
    $GLOBALS['writes'] = [];
    saved('d4d4d4d', 'on', 'email', ['email' => 'on', 'news' => 'off'], ['newsletter' => 'field:old_box']);
    $GLOBALS['o'][$legacy] = ['52_d4d4d4d'];
    $before = $GLOBALS['o'];
    $inherit = row(52, 'd4d4d4d');
    $copy = row(166, 'd4d4d4d');
    $later = row(180, 'd4d4d4d');
    // la pagina mostra 52 (eredita) e 166 (copia nuova); 180 nasce dopo l'apertura e non e' nel pacchetto
    $request = [
        S::enabledOptionName(T, '52_d4d4d4d') => 'on',
        S::identifierOptionName(T, '52_d4d4d4d') => 'email',
        'avacy_form_field_elementorforms_52_d4d4d4d_email' => 'on',
        // il menu di Shoelace azzera una scelta che non trova tra le opzioni (casella sparita): il browser manda ''
        CF::optionName(T, '52_d4d4d4d', 'newsletter') => '',
        S::identifierOptionName(T, '166_d4d4d4d') => '',
    ];
    $inheritedFeatures = submit(52, 'd4d4d4d')['consent_features'] ?? null;
    A::saveForms([$inherit, $copy, $later], wp_slash($request));
    $legacyKeys = array_filter(array_keys($before), function ($k) { return strpos($k, 'd4d4d4d') !== false && strpos($k, '_52_') === false && strpos($k, '_166_') === false && strpos($k, '_180_') === false; });
    check('salvataggio: chiavi vecchie intatte', array_map(function ($k) { return $GLOBALS['o'][$k]; }, array_values($legacyKeys)), array_map(function ($k) use ($before) { return $before[$k]; }, array_values($legacyKeys)));
    check('salvataggio: nessuna scrittura sulle chiavi vecchie', array_values(array_filter($GLOBALS['writes'], function ($k) { return preg_match('/_d4d4d4d_/', $k) && !preg_match('/_(52|166|180)_d4d4d4d/', $k); })), []);
    check('salvataggio: l\'istanza che eredita ora possiede', EF::settingsId(52, 'd4d4d4d'), '52_d4d4d4d');
    // la scelta ereditata su una casella che nel form non c'e' piu' si copia com'e'
    check('salvataggio: scelta ereditata copiata', get_option(CF::optionName(T, '52_d4d4d4d', 'newsletter')), 'field:old_box');
    check('salvataggio: copia nuova salvata spenta', [get_option(S::enabledOptionName(T, '166_d4d4d4d')), EF::settingsId(166, 'd4d4d4d')], ['off', '166_d4d4d4d']);
    check('salvataggio: istanza nata dopo l\'apertura non toccata', array_values(array_filter($GLOBALS['writes'], function ($k) { return strpos($k, '180_d4d4d4d') !== false; })), []);
    check('salvataggio: stesso invio di prima per l\'istanza che eredita', submit(52, 'd4d4d4d')['identifier'] ?? null, 'a@b.it');
    check('salvataggio: stesse voci di prima per l\'istanza che eredita', submit(52, 'd4d4d4d')['consent_features'] ?? null, $inheritedFeatures);
    // l'istanza che eredita cambia davvero la scelta (anche verso il predefinito): vince quella inviata
    reset_all();
    saved('d4d4d4d', 'on', 'email', ['email' => 'on'], ['newsletter' => 'field:news']);
    $GLOBALS['o'][$legacy] = ['52_d4d4d4d'];
    $box = new Form('52_d4d4d4d', T, [['name' => 'email', 'type' => 'elementorforms']], [['name' => 'news', 'required' => false]], 'Contatti');
    $box->setSettingsId(EF::settingsId(52, 'd4d4d4d'));
    $news = array_values(array_filter(CF::all(), function ($f) { return $f['key'] === 'newsletter'; }))[0];
    A::saveForms([$box], wp_slash([S::enabledOptionName(T, '52_d4d4d4d') => 'on', S::identifierOptionName(T, '52_d4d4d4d') => 'email', CF::optionName(T, '52_d4d4d4d', 'newsletter') => CF::defaultChoice($news)]));
    check('eredita e torna al predefinito: scritto', get_option(CF::optionName(T, '52_d4d4d4d', 'newsletter')), CF::defaultChoice($news));
    check('eredita e torna al predefinito: chiave vecchia intatta', get_option(CF::optionName(T, 'd4d4d4d', 'newsletter')), 'field:news');
    // prova al contrario: senza la regola della scelta ereditata la casella sparita non si scriverebbe
    reset_all();
    saved('d4d4d4d', 'on', 'email', ['email' => 'on'], ['newsletter' => 'field:old_box']);
    $GLOBALS['o'][$legacy] = [];
    $fresh = row(52, 'd4d4d4d');
    A::saveForms([$fresh], wp_slash([S::identifierOptionName(T, '52_d4d4d4d') => '', CF::optionName(T, '52_d4d4d4d', 'newsletter') => 'field:old_box']));
    check('copia nuova: una scelta su casella assente non si scrive', get_option(CF::optionName(T, '52_d4d4d4d', 'newsletter')), false);

    // «Collega ai webhook»: mai ereditato dalla chiave vecchia, una copia nuova parte spenta
    $wh = function (string $id) { return S::webhooksOptionName(T, $id); };
    $sends = function ($body) { return is_array($body) && array_key_exists('send_to_webhooks', $body); };
    reset_all();
    saved('d4d4d4d', 'on', 'email', ['email' => 'on']);
    $GLOBALS['o'][$legacy] = ['52_d4d4d4d'];
    check('webhook: istanza che eredita, nessun campo', $sends(submit(52, 'd4d4d4d')), false);
    check('webhook: copia nuova spenta, nessun invio', submit(166, 'd4d4d4d'), null);
    // un'altra istanza dello stesso widget collegata non accende le altre
    saved('180_d4d4d4d', 'on', 'email', ['email' => 'on']);
    $GLOBALS['o'][$wh('180_d4d4d4d')] = 'on';
    check('webhook: l\'istanza collegata manda il campo', submit(180, 'd4d4d4d')['send_to_webhooks'] ?? null, 1);
    check('webhook: l\'istanza che eredita resta senza', $sends(submit(52, 'd4d4d4d')), false);
    saved('166_d4d4d4d', 'on', 'email', ['email' => 'on']);
    check('webhook: la copia configurata senza spunta resta senza', $sends(submit(166, 'd4d4d4d')), false);
    // salvataggio dell'istanza che eredita: spunta spenta, nessuna opzione nuova; accesa, solo sulla chiave d'istanza
    $GLOBALS['writes'] = [];
    $inherit = row(52, 'd4d4d4d');
    A::saveForms([$inherit], wp_slash([S::enabledOptionName(T, '52_d4d4d4d') => 'on', S::identifierOptionName(T, '52_d4d4d4d') => 'email', 'avacy_form_field_elementorforms_52_d4d4d4d_email' => 'on', $wh('52_d4d4d4d') . '_editable' => 'on']));
    check('webhook: eredita e salva senza spunta, nessuna opzione', [get_option($wh('52_d4d4d4d')), get_option($wh('d4d4d4d'))], [false, false]);
    check('webhook: dopo il salvataggio ancora nessun campo', $sends(submit(52, 'd4d4d4d')), false);
    reset_all();
    saved('d4d4d4d', 'on', 'email', ['email' => 'on']);
    $GLOBALS['o'][$legacy] = ['52_d4d4d4d'];
    $GLOBALS['writes'] = [];
    A::saveForms([row(52, 'd4d4d4d')], wp_slash([S::enabledOptionName(T, '52_d4d4d4d') => 'on', S::identifierOptionName(T, '52_d4d4d4d') => 'email', 'avacy_form_field_elementorforms_52_d4d4d4d_email' => 'on', $wh('52_d4d4d4d') => 'on', $wh('52_d4d4d4d') . '_editable' => 'on']));
    check('webhook: eredita e salva con spunta, solo l\'istanza', [get_option($wh('52_d4d4d4d')), get_option($wh('d4d4d4d'))], ['on', false]);
    check('webhook: nessuna scrittura sulla chiave vecchia', in_array($wh('d4d4d4d'), $GLOBALS['writes'], true), false);
    check('webhook: l\'istanza ora manda il campo', submit(52, 'd4d4d4d')['send_to_webhooks'] ?? null, 1);
    check('webhook: una copia nuova dello stesso widget no', submit(166, 'd4d4d4d'), null);

    // detectAllForms: solo id dalla query (niente post e meta in memoria), dati Elementor a lotti in SQL, tutte le lingue
    function formEl(string $id, string $name) : array {
        return ['id' => $id, 'elType' => 'widget', 'widgetType' => 'form', 'settings' => ['form_name' => $name, 'form_fields' => [['custom_id' => 'email', 'field_type' => 'email'], ['custom_id' => 'ok', 'field_type' => 'acceptance', 'required' => 'true']]], 'elements' => []];
    }
    function postRow(int $id, string $title, $data, int $metaId = 0) {
        return (object) ['ID' => (string) $id, 'post_title' => $title, 'meta_value' => is_string($data) ? $data : json_encode($data), 'meta_id' => $metaId ?: $id];
    }
    reset_all();
    $GLOBALS['o'][$legacy] = [];
    $db = $GLOBALS['wpdb'];
    $db->queries = 0; $db->batches = [];
    \WP_Query::$ids = [];
    $db->postRows = [];
    for ($i = 1; $i <= 120; $i++) {
        \WP_Query::$ids[] = 1000 + $i;
        // solo uno su 40 ha un form; gli altri passano il LIKE 'form' (text_transform) ma non hanno widget form
        $els = [['id' => 'h' . $i, 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => ['typography_text_transform' => 'uppercase'], 'elements' => []]];
        if ($i % 40 === 0) $els[] = ['id' => 'c' . $i, 'elType' => 'container', 'elements' => [formEl('f' . $i, 'Form ' . $i)]];
        $db->postRows[] = postRow(1000 + $i, $i === 80 ? '' : 'Prodotto ' . $i, $els);
    }
    // un post con _elementor_data serializzato (importatori) e uno con due righe di meta: vale la prima, come get_post_meta
    \WP_Query::$ids[] = 2001;
    $db->postRows[] = postRow(2001, 'Importato', serialize([formEl('s1', 'Serializzato')]));
    \WP_Query::$ids[] = 2002;
    $db->postRows[] = postRow(2002, 'Doppio', [formEl('d1', 'Primo')], 5000);
    $db->postRows[] = postRow(2002, 'Doppio', [formEl('d2', 'Secondo')], 5001);
    // un id senza _elementor_data (cancellato nel frattempo): nessuna riga
    \WP_Query::$ids[] = 2003;
    $rows = EF::detectAllForms();
    $a = \WP_Query::$args;
    check('query: solo id, senza meta e conteggio', [$a['fields'], $a['update_post_meta_cache'], $a['update_post_term_cache'], $a['no_found_rows'], $a['posts_per_page']], ['ids', false, false, true, -1]);
    check('query: tutte le lingue (WPML suppress_filters, Polylang lang vuoto)', [$a['suppress_filters'], $a['lang']], [true, '']);
    check('query: tipi personalizzati, non revisioni/allegati/menu', $a['post_type'], ['post', 'page', 'product']);
    check('query: stesso filtro di prima su _elementor_data', $a['meta_query'][0], ['key' => '_elementor_data', 'value' => 'form', 'compare' => 'LIKE']);
    check('lotti da 50: 123 id in tre lotti', array_map('count', $db->batches), [50, 50, 23]);
    check('righe: solo i form, nell\'ordine della query', ids($rows), ['1040_f40', '1080_f80', '1120_f120', '2001_s1', '2002_d1']);
    check('riga: nome, pagina, campi', [$rows[0]->getName(), $rows[0]->getLocation(), array_column($rows[0]->getFields(), 'name'), array_column($rows[0]->getCheckboxes(), 'name')], ['Form 40', 'Prodotto 40', ['email', 'ok'], ['ok']]);
    check('riga senza titolo: #id', $rows[1]->getLocation(), '#1080');
    // la riga legge dalla chiave giusta (settingsId) come prima
    $GLOBALS['o'][$legacy] = ['1040_f40'];
    check('riga nella fotografia: chiave vecchia', EF::detectAllForms()[0]->getSettingsId(), 'f40');
    // nessun id: nessuna query sui meta
    $db->batches = [];
    \WP_Query::$ids = [];
    check('nessun post: nessuna riga, nessun lotto', [EF::detectAllForms(), $db->batches], [[], []]);

    echo ($failures ? "✘ $failures falliti" : '✔ tutti verdi') . " su $count controlli\n";
    exit($failures ? 1 : 0);
}
