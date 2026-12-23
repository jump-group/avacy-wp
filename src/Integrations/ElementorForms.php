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
use WP_Query;

class ElementorForms implements FormInterface {
    
    public static function listen() : void {
        add_action('elementor_pro/forms/new_record', [__CLASS__, 'elementorFormSubmitted'], 10, 2);
        // prima di tutto il resto della pagina admin (un clone nasce in admin.php?action=...)
        add_action('admin_init', [__CLASS__, 'snapshotLegacyInstances'], 1);
    }

    public static function convertToFormSubmission($contact_form) : FormSubmission {
        $form_id = sanitize_text_field($contact_form['id']);
        $identifierKey = get_option('avacy_elementor_forms_' . $form_id . '_form_user_identifier');
        $identifier = $contact_form[$identifierKey] ?? null;
        $remoteAddr = sanitize_text_field( $_SERVER['REMOTE_ADDR'] );
        $ipAddress = $remoteAddr ?: '0.0.0.0';
        $submittedData = $contact_form;

        $fields = self::getFields($form_id);
        $selectedFields = [];
        foreach($fields as $field) {
            if(!empty($field)) {
                $selectedFields[] = [
                    'label' => $field,
                    'value' => $contact_form[$field] ?? null
                ];
            }
        }

        $proof = sanitize_text_field($contact_form['source']);
        $consentData = wp_json_encode($selectedFields);

        $features = ConsentFeatures::shown('Elementor Forms', $form_id, $contact_form['avacy_ticked'] ?? [], $contact_form['avacy_visible'] ?? []);
        $consentFeatures = $features['accepted'];

        $sub = new FormSubmission(
            $ipAddress,
            'form',
            'accepted',
            $consentData,
            $identifier,
            'plugin',
            $consentFeatures,
            $proof
        );
        $sub->setFeaturesShown($features['shown']);
        // $form_id e' gia' quello delle impostazioni (istanza o chiave vecchia): la chiave vecchia non ha mai la spunta
        $sub->setSendToWebhooks(SendFormsToConsentSolution::sendsToWebhooks('Elementor Forms', $form_id));

        return $sub;
    }

    public static function elementorFormSubmitted($record, $handler) {
        $formData = [];

        // i valori per id del campo, come li salva la dashboard: get_formatted_data() e' indicizzato per etichetta
        foreach($record->get('fields') as $id => $field) {
            $formData[(string) $id] = sanitize_text_field($field['value'] ?? '');
        }

        // le caselle nel record (visibili, anche se vuote) e quelle spuntate, lette per id del campo
        $formData['avacy_visible'] = [];
        $formData['avacy_ticked'] = [];
        foreach($record->get('fields') as $id => $field) {
            if(!in_array($field['type'] ?? '', self::CHECKBOX_TYPES, true)) {
                continue;
            }
            $formData['avacy_visible'][] = ConsentFeatures::slug((string) $id);
            if(ConsentFeatures::isTicked($field['value'] ?? '')) {
                $formData['avacy_ticked'][] = ConsentFeatures::slug((string) $id);
            }
        }

        // l'id con cui leggere le impostazioni: quelle dell'istanza (documento + widget) o, finche' non e' salvata, la chiave vecchia
        $formSettings = $record->get('form_settings');
        $formData['id'] = self::settingsId($formSettings['form_post_id'] ?? 0, self::widgetId($formSettings, $handler));
        $formData['source'] = sanitize_text_field(wp_json_encode($record->get('fields')));

        self::sendFormData($formData);
    }

    public static function sendFormData($contact_form) : void {
        if (!SendFormsToConsentSolution::isEnabled('Elementor Forms', $contact_form['id'])) {
            return;
        }
        $form = self::convertToFormSubmission($contact_form);
        SendFormsToConsentSolution::send($form);
    }

    public const TYPE = 'Elementor Forms';

    /**
     * L'id del widget nel documento form_post_id. Widget globale: form_settings['id'] e' quello della pagina
     * che lo incorpora, mentre form_post_id e' il template; l'id vero lo da' il form corrente del gestore.
     */
    private static function widgetId(array $formSettings, $handler) : string {
        $current = is_object($handler) && method_exists($handler, 'get_current_form') ? $handler->get_current_form() : null;
        $id = is_array($current) && isset($current['id']) && is_scalar($current['id']) ? (string) $current['id'] : '';
        return sanitize_text_field($id !== '' ? $id : (string) ($formSettings['id'] ?? ''));
    }

    /**
     * Le copie nate dopo l'aggiornamento (spente, senza impostazioni proprie) di un form acceso altrove:
     * chiave vecchia del widget accesa, o un'altra istanza dello stesso widget accesa.
     */
    public static function newCopiesToConfigure(array $forms) : array {
        $instances = array_filter($forms, function ($form) {
            return $form->getTypeLabel() === self::TYPE;
        });
        $enabledWidgets = [];
        foreach ($instances as $form) {
            if (SendFormsToConsentSolution::isEnabled(self::TYPE, $form->getSettingsId())) {
                $enabledWidgets[self::widgetOf($form->getId())] = true;
            }
        }
        $copies = [];
        foreach ($instances as $form) {
            $widget = self::widgetOf($form->getId());
            $isNewCopy = $form->getSettingsId() === $form->getId()
                && get_option(SendFormsToConsentSolution::enabledOptionName(self::TYPE, $form->getId())) === false;
            if ($isNewCopy && (isset($enabledWidgets[$widget]) || SendFormsToConsentSolution::isEnabled(self::TYPE, $widget))) {
                $copies[] = $form;
            }
        }
        return $copies;
    }

    // L'id del widget da quello dell'istanza (<post>_<widget>).
    private static function widgetOf(string $instanceId) : string {
        $parts = explode('_', $instanceId, 2);
        return $parts[1] ?? $instanceId;
    }

    // Un form Elementor e' il widget dentro un documento: le copie di una pagina hanno lo stesso id del widget.
    public static function instanceId($postId, string $widgetId) : string {
        return (int) $postId . '_' . $widgetId;
    }

    /**
     * L'id da cui leggere tutte le impostazioni. L'istanza le possiede dal primo salvataggio
     * (l'interruttore esiste, il salvataggio lo scrive sempre); prima eredita la chiave vecchia per solo id,
     * ma solo se esisteva gia' all'aggiornamento (fotografia).
     * Per gruppo, non per singola opzione: niente interruttore da una chiave e campi dall'altra.
     */
    public static function settingsId($postId, string $widgetId) : string {
        if ((int) $postId <= 0) {
            return $widgetId;
        }
        $instance = self::instanceId($postId, $widgetId);
        if (get_option(SendFormsToConsentSolution::enabledOptionName(self::TYPE, $instance)) !== false) {
            return $instance;
        }
        // fotografia non ancora scattata, o istanza che esisteva gia': eredita come prima
        $legacy = get_option(self::LEGACY_INSTANCES_OPTION);
        if (!is_array($legacy) || in_array($instance, $legacy, true)) {
            return $widgetId;
        }
        // copia nata dopo l'aggiornamento: parte spenta e vuota
        return $instance;
    }

    // Le istanze presenti al primo admin dopo l'aggiornamento: solo loro ereditano la chiave vecchia.
    public const LEGACY_INSTANCES_OPTION = 'avacy_elementor_legacy_instances';
    private const SNAPSHOT_BATCH = 50;

    /**
     * Si scatta una volta sola. Legge _elementor_data di ogni post (ogni tipo e stato, cestino compreso),
     * non solo quelli della dashboard: un'istanza dimenticata smetterebbe di inviare.
     * Solo all'apertura di una pagina admin: finche' manca, tutte le istanze leggono la chiave vecchia.
     */
    public static function snapshotLegacyInstances() : void {
        if (!self::isAdminPageRequest() || get_option(self::LEGACY_INSTANCES_OPTION) !== false) {
            return;
        }
        global $wpdb;
        $instances = [];
        $lastMetaId = 0;
        // a lotti: le pagine Elementor pesano anche centinaia di KB, tutte insieme esauriscono la memoria
        do {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT m.meta_id, m.post_id, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id"
                . " WHERE m.meta_key = '_elementor_data' AND m.meta_value LIKE %s AND p.post_type <> 'revision' AND m.meta_id > %d"
                . " ORDER BY m.meta_id LIMIT %d",
                '%form%', $lastMetaId, self::SNAPSHOT_BATCH
            ));
            // query fallita: niente fotografia (si riprova alla prossima richiesta), un elenco monco spegnerebbe form configurati
            if (!is_array($rows) || $wpdb->last_error !== '') {
                return;
            }
            foreach ($rows as $row) {
                $lastMetaId = (int) $row->meta_id;
                // come detectAllForms: JSON, o array serializzato da importatori e migrazioni
                $data = maybe_unserialize($row->meta_value);
                $data = is_array($data) ? $data : json_decode((string) $data, true);
                $widgetIds = [];
                self::collectFormWidgets(is_array($data) ? $data : [], $widgetIds);
                foreach ($widgetIds as $widgetId) {
                    $instances[] = self::instanceId($row->post_id, $widgetId);
                }
            }
        } while (count($rows) === self::SNAPSHOT_BATCH);
        // non caricata a ogni pagina: serve solo agli invii e alla dashboard
        add_option(self::LEGACY_INSTANCES_OPTION, array_values(array_unique($instances)), '', false);
    }

    /**
     * admin_init parte anche in admin-ajax (dove arrivano gli invii Elementor) e in admin-post (salvataggi):
     * li' la fotografia non si scatta, una scansione lunga rallenterebbe o farebbe fallire la richiesta.
     * Cron e REST non lanciano admin_init; si escludono lo stesso, se un altro codice lo lanciasse.
     */
    private static function isAdminPageRequest() : bool {
        if (wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return false;
        }
        return ($GLOBALS['pagenow'] ?? '') !== 'admin-post.php';
    }

    // Tutti i widget form, a ogni profondita'.
    private static function collectFormWidgets(array $elements, array &$ids) : void {
        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }
            if (($element['elType'] ?? '') === 'widget' && ($element['widgetType'] ?? '') === 'form' && isset($element['id'])) {
                $ids[] = sanitize_text_field((string) $element['id']);
            }
            if (!empty($element['elements']) && is_array($element['elements'])) {
                self::collectFormWidgets($element['elements'], $ids);
            }
        }
    }

    public static function detectAllForms() : array {
        $forms = [];
        if (!class_exists('\ElementorPro\Plugin')) {
            return $forms;
        }
        $args = array(
            // ogni tipo registrato, come la fotografia (landing, prodotti, eventi...), non solo post/page/template
            'post_type'              => array_values( array_diff( get_post_types(), array( 'revision', 'attachment', 'nav_menu_item' ) ) ),
            'posts_per_page'         => - 1,
            // solo gli id: i dati Elementor si leggono a lotti qui sotto, senza caricare post e meta di tutti
            'fields'                 => 'ids',
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            // tutte le lingue anche con l'admin filtrato (WPML filtra la query SQL, Polylang legge 'lang'):
            // una riga sparita non si salva e continua a leggere la chiave vecchia
            'suppress_filters'       => true,
            'lang'                   => '',
            'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                array(
                    'key'     => '_elementor_data',
                    'value'   => 'form',
                    'compare' => 'LIKE',
                ),
            ),
        );

        $ids = array_map('intval', (new WP_Query())->query($args));
        foreach (array_chunk($ids, self::SNAPSHOT_BATCH) as $batch) {
            foreach (self::elementorData($batch) as $postId => $row) {
                // come Document::get_elements_data() in pubblicazione: JSON, o array serializzato da importatori e migrazioni
                $elementor_data = maybe_unserialize($row['data']);
                $elementor_data = is_array($elementor_data) ? $elementor_data : json_decode((string) $elementor_data, true);
                if (!is_array($elementor_data)) {
                    continue;
                }
                $form_ids = array();
                self::find_elementor_form_id( $elementor_data, $form_ids );

                foreach ( $form_ids as $form_id ) {
                    $elementor_form = \ElementorPro\Modules\Forms\Module::find_element_recursive( $elementor_data, $form_id );
                    if ( ! empty( $elementor_form ) ) {
                        // Set the form name as in Elementor builder.
                        $id = sanitize_text_field($elementor_form['id']);
                        $fields = self::parseFields($elementor_form['settings']['form_fields']);
                        $checkboxes = self::parseCheckboxes($elementor_form['settings']['form_fields']);

                        // una riga per istanza: nomi distinti nella dashboard, valori ereditati finche' non si salva
                        $form = new Form(self::instanceId($postId, $id), self::TYPE, $fields, $checkboxes, $elementor_form['settings']['form_name'] ?? '');
                        $form->setSettingsId(self::settingsId($postId, $id));
                        $form->setLocation($row['title'] !== '' ? $row['title'] : '#' . $postId);
                        $forms[] = $form;
                    }
                }
            }
        }

        return $forms;
    }

    /**
     * Titolo e _elementor_data di un lotto di post, nell'ordine degli id ricevuti.
     * SQL diretto: get_post_meta terrebbe in cache tutti i meta di ogni post fino alla fine della richiesta.
     */
    private static function elementorData(array $ids) : array {
        global $wpdb;
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_title, m.meta_value FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID"
            . " WHERE m.meta_key = '_elementor_data' AND p.ID IN ($placeholders) ORDER BY m.meta_id",
            ...$ids
        ));
        $byId = [];
        foreach ((array) $rows as $row) {
            // come get_post_meta(..., true): il primo valore
            if (!isset($byId[(int) $row->ID])) {
                $byId[(int) $row->ID] = ['title' => (string) $row->post_title, 'data' => $row->meta_value];
            }
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[$id] = $byId[$id];
            }
        }
        return $ordered;
    }

    private const CHECKBOX_TYPES = ['acceptance', 'checkbox'];

    // Le caselle del form (acceptance e checkbox): obbligatorie col suo interruttore Required.
    private static function parseCheckboxes($fields) : array {
        $boxes = [];
        foreach($fields as $field) {
            if(in_array($field['field_type'] ?? '', self::CHECKBOX_TYPES, true) && ($field['custom_id'] ?? '') !== '') {
                $boxes[] = [
                    'name' => sanitize_text_field($field['custom_id']),
                    'required' => !empty($field['required'])
                ];
            }
        }
        return $boxes;
    }

    private static function parseFields($fields) {
        $parsedFields = [];
        foreach($fields as $field) {
            if($field['custom_id'] !== '') {
                $parsedFields[] = [
                    'name' => sanitize_text_field($field['custom_id']),
                    'type' => 'elementorforms'
                ];
            }
        }

        return $parsedFields;
    }

    private static function getFields($form_id) {
        $options = wp_load_alloptions();
        $formFields = array_filter($options, function($key) use ($form_id) {
            return strpos($key, 'avacy_form_field_elementorforms_' . $form_id . '_') === 0;
        }, ARRAY_FILTER_USE_KEY);
    
        $fieldNames = array_keys($formFields);
        return array_map( function($field) use($form_id) {
            $field = sanitize_text_field($field);
			if(get_option($field) === 'on') {
                return str_replace('avacy_form_field_elementorforms_' . $form_id . '_', '', $field);
            }
        }, $fieldNames);
    }

    private static function find_elementor_form_id( $data, &$form_ids ) {
		if ( is_array( $data ) ) {
			foreach ( $data as $item ) {
				if ( isset( $item['elType'] ) && 'widget' === $item['elType'] && 'form' === $item['widgetType'] ) {
					$form_ids[] = sanitize_text_field($item['id']);
				} elseif ( isset( $item['elements'] ) && is_array( $item['elements'] ) ) {
					self::find_elementor_form_id( $item['elements'], $form_ids );
				}
			}
		}
	}

    public static function getHTMLForm($id) : string
    {
        return '';
    }
}