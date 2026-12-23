<?php
namespace Jumpgroup\Avacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use Jumpgroup\Avacy\Integrations\AvadaForms;
use Jumpgroup\Avacy\Integrations\ContactForm7;
use Jumpgroup\Avacy\Integrations\HtmlForms;
use Jumpgroup\Avacy\Integrations\ElementorForms;
use Jumpgroup\Avacy\Integrations\WooCommerceCheckoutForm;
use Jumpgroup\Avacy\Integrations\WpForms;

class AddAdminInterface
{
  /**
   * I soli verdetti che autorizzano a cancellare quello che l'utente ha salvato.
   * Tutto il resto - un silenzio, un 503, un 404 che non porta un codice noto -
   * non e' un verdetto sulle credenziali, e lascia le opzioni dove sono.
   */
  const SAAS_DENIALS = ['team_not_found', 'webspace_not_found'];
  const TOKEN_DENIALS = ['invalid_token', 'token_not_found_or_expired'];
  // Il nonce del form della pagina Avacy: nasce nella vista, si controlla al salvataggio (#747)
  const SETTINGS_NONCE = 'avacy-plugin-settings-group-options';
  // Campo nascosto che la vista mette solo insieme alla tabella dei form
  const FORMS_TABLE_FIELD = 'avacy_forms_table_rendered';
  // I valori della tabella dei form in un solo campo JSON: PHP scarta in silenzio le variabili oltre max_input_vars
  const FORMS_PAYLOAD_FIELD = 'avacy_forms_payload';

  // Lo script della pagina lo aggiunge per ultimo al POST: se arriva, PHP non ha tagliato niente
  const POST_END_FIELD = 'avacy_post_end';

  // La tabella dei form c'era ma il suo campo JSON no: saveFields non l'ha salvata, AvacyAdminSave lo dice
  private static $formsNotSaved = false;

  // L'esito di requestIsComplete() (null = non ancora calcolato)
  private static $postComplete = null;

  private static function isDenial($result, array $denials) {
    return !empty($result)
      && (int) ($result['status'] ?? 0) === 404
      && in_array($result['error'] ?? '', $denials, true);
  }

  /** Il codice d'errore come lo scrive il SaaS, o null se la risposta non ne porta uno. */
  private static function errorCodeOf($data) {
    if (!is_array($data)) {
      return null;
    }

    if (isset($data['error']) && is_string($data['error'])) {
      return $data['error'];
    }

    if (isset($data['message']['error']) && is_string($data['message']['error'])) {
      return $data['message']['error'];
    }

    return null;
  }

  /**
   * Dal punto di vista di chi guarda la pagina, un silenzio e un guasto del
   * SaaS sono lo stesso fatto: non lo sappiamo, e non abbiamo toccato niente.
   */
  private static function unreachableNotice() {
    return [
      'avacy_saas',
      'saas_unreachable',
      __('Avacy could not be reached, so nothing was removed. Please try again later.', 'avacy'),
      'warning'
    ];
  }

  /** Il team c'e' ma il suo database no: lo sistema solo il supporto (#586). */
  private static function tenantMissingNotice() {
    return [
      'avacy_saas',
      'tenant_database_missing',
      __("Avacy can't load the data of this account. Please contact Avacy support.", 'avacy'),
      'warning'
    ];
  }

  /** La chiamata non e' partita o non e' tornata: non sappiamo niente. */
  private static function unreachable() {
    return [
      'status' => 0,
      'error' => null,
      'notice' => self::unreachableNotice(),
    ];
  }

  public static function init()
  {
    add_action( 'admin_post_avacy_admin_save', [static::class, 'AvacyAdminSave'] );
    add_action('admin_enqueue_scripts', [static::class, 'enqueueShoelace']);
    add_action('admin_menu', [static::class, 'registerAvacyDashicon']);
    add_action('admin_menu', [static::class, 'addMenuPage']);
    add_action('admin_init', [static::class, 'registerSettings']);
    add_action('admin_init', [static::class, 'saveFields']);
    add_action('admin_notices', [static::class, 'formsNotice']);

    // add action on plugin page load
    add_action('load-toplevel_page_avacy-plugin-settings', [static::class, 'checkDataOnPageLoad']);
  }

  public static function checkDataOnPageLoad() {
    $redirect_to = esc_url(admin_url('admin.php?page=avacy-plugin-settings'));
    $tenant = get_option('avacy_tenant');
    $webspaceKey = get_option('avacy_webspace_key');
    $webspaceId = get_option('avacy_webspace_id');
    $apiToken = get_option('avacy_api_token');
    $checkSaasAccount = self::checkSaasAccount($tenant, $webspaceKey);

    if(empty($webspaceId) ){
      return;
    }

    $notices = [];
    // Il redirect in coda ricarica questa stessa pagina, e l'hook riparte da
    // capo: si puo' fare solo dopo aver cambiato qualcosa che al giro dopo
    // ferma il giro. Un avviso da solo non lo cambia.
    $credentialsCleared = false;

    if (empty($checkSaasAccount) || $checkSaasAccount['status'] === 200) {
      // if tenant and webspace key are not empty, concat them with a pipe
      if (strpos($webspaceKey, '|') === false) {
        $webspaceKey = $tenant . '|' . $webspaceKey;
        update_option('avacy_webspace_key', $webspaceKey);
      }

      if(empty($apiToken)){
        return;
      }
      $checkConsentSolutionToken = self::checkConsentSolutionToken($apiToken);
      if (empty($checkConsentSolutionToken) || $checkConsentSolutionToken['status'] === 200) {
        return;
      }

      $notices[] = $checkConsentSolutionToken['notice'];

      if (self::isDenial($checkConsentSolutionToken, self::TOKEN_DENIALS)) {
        update_option('avacy_api_token', '');
        set_transient('avacy_active_tab', 'consent-archive', 30);
        $credentialsCleared = true;
      }
    } elseif (self::isDenial($checkSaasAccount, self::SAAS_DENIALS)) {
      $notices[] = $checkSaasAccount['notice'];
      update_option('avacy_tenant', '');
      update_option('avacy_webspace_key', '');
      update_option('avacy_webspace_id', '');
      update_option('avacy_api_token', '');
      $credentialsCleared = true;
    } else {
      // Il SaaS non ha detto che queste credenziali sono sbagliate: non lo ha
      // detto affatto. Si avvisa e si tiene tutto.
      $notices[] = $checkSaasAccount['notice'];
    }

    foreach ($notices as $notice) {
      if (!empty($notice)) {
        add_settings_error($notice[0], $notice[1], $notice[2], $notice[3]);
      }
    }

    set_transient('settings_errors', get_settings_errors(), 30);

    if (!$credentialsCleared) {
      return;
    }

    wp_safe_redirect($redirect_to);
    exit;
  }
  
  public static function AvacyAdminSave() {
    if (!current_user_can('manage_options')) {
      wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'avacy'));
    }

    if ( !isset($_REQUEST['_wpnonce']) || !wp_verify_nonce( sanitize_text_field($_REQUEST['_wpnonce']), self::SETTINGS_NONCE ) ) {
      die( 'Security check' ); 
    } 

    // POST tagliato da max_input_vars: banner, blocco e Access Key potrebbero mancare. Non si scrive niente.
    if (!self::requestIsComplete()) {
      add_settings_error('avacy_settings', 'nothing_saved', __('No changes were saved, because the page did not send all the settings. Reload the page and try again.', 'avacy'), 'danger');
      set_transient('settings_errors', get_settings_errors(), 30);
      set_transient('avacy_active_tab', isset($_POST['avacy_active_tab']) ? sanitize_text_field($_POST['avacy_active_tab']) : '', 30);
      wp_safe_redirect(isset($_POST['redirectToUrl']) ? esc_url(sanitize_text_field($_POST['redirectToUrl'])) : '');
      exit;
    }

    // Ripuliti appena letti, come i campi qui sotto: lo stesso valore finisce
    // in explode(), nella chiamata al SaaS e nel database.
    $webspaceKeyField = isset($_POST['avacy_webspace_key']) ? sanitize_text_field($_POST['avacy_webspace_key']) : '';
    $tenantField = isset($_POST['avacy_tenant']) ? sanitize_text_field($_POST['avacy_tenant']) : '';

    $isKeyInOldFormat = strpos($webspaceKeyField, '|') === false;
    if( $isKeyInOldFormat) {
      $webspaceKey = $webspaceKeyField;
      $saveAccountToken = $webspaceKeyField;
    } else {
      $accountToken = explode('|', $webspaceKeyField);
      $webspaceKey = $accountToken[1];
      $saveAccountToken = $webspaceKeyField;
    }
    
    if( $isKeyInOldFormat ) {
      $tenant = $tenantField;
    } else {
      $accountToken = explode('|', $webspaceKeyField);
      $tenant = $accountToken[0];
    }
    
    $redirect_to = isset($_POST['redirectToUrl']) ? esc_url(sanitize_text_field($_POST['redirectToUrl'])) : '';
    $apiToken = isset($_POST['avacy_api_token']) ? sanitize_text_field($_POST['avacy_api_token']) : '';
    $showBanner = isset($_POST['avacy_show_banner']) ? sanitize_text_field($_POST['avacy_show_banner']) : '';
    $enablePreemptiveBlock = isset($_POST['avacy_enable_preemptive_block']) ? sanitize_text_field($_POST['avacy_enable_preemptive_block']) : '';
    $activeTab = isset($_POST['avacy_active_tab']) ? sanitize_text_field($_POST['avacy_active_tab']) : '';
    $notices = [];

    if (empty($tenant) || empty($webspaceKey)) {
      foreach (self::saveNotices(false) as $notice) {
        add_settings_error($notice[0], $notice[1], $notice[2], $notice[3]);
      }
      set_transient('settings_errors', get_settings_errors(), 30);
      wp_safe_redirect($redirect_to);
      exit;
    }

    $checkSaasAccount = self::checkSaasAccount($tenant, $webspaceKeyField);
    if (!empty($checkSaasAccount)) {
      $notices[] = $checkSaasAccount['notice'];
    }

    $checkConsentSolutionToken = self::checkConsentSolutionToken($apiToken);
    if (!empty($checkConsentSolutionToken)) {
      $notices[] = $checkConsentSolutionToken['notice'];
    }

    // Una risposta non vuota e' un rilievo del SaaS: si avvisa e non si scrive.
    if (empty($checkSaasAccount)) {
      update_option('avacy_show_banner', esc_attr($showBanner));
      update_option('avacy_enable_preemptive_block', esc_attr($enablePreemptiveBlock));

      // Finche' non e' mai riuscita non c'e' una copia locale, e qui aspettare
      // la rete e' accettabile (10b). Si guarda la riuscita, non il tentativo:
      // cosi' un Salva dopo aver corretto le credenziali riprova sempre.
      // A blocco spento refreshRules() esce da se'.
      if (empty(get_option(PreemptiveBlock::OPTION_LAST_SUCCESS))) {
        PreemptiveBlock::refreshRules();
      }

    }
    $notices = array_merge($notices, self::saveNotices(empty($checkSaasAccount)));

    // if current avacy_webspace_key and avacy_tenant are not the same as the new ones, update them
    if (get_option('avacy_tenant') !== $tenant || get_option('avacy_webspace_key') !== $webspaceKey) {
      update_option('avacy_tenant', esc_attr($tenant));
      update_option('avacy_webspace_key', esc_attr($saveAccountToken));
    }

    // For each notice, add a settings error
    foreach ($notices as $notice) {
      if (!empty($notice)) {
        add_settings_error(
          $notice[0],
          $notice[1],
          $notice[2],
          $notice[3]
        );
      }
    }
    set_transient('settings_errors', get_settings_errors(), 30);
    set_transient('avacy_active_tab', $activeTab, 30);
    wp_safe_redirect($redirect_to);
    exit;
  }

  private static function checkSaasAccount($tenant, $webspaceKey) {
    $api_base_url = Hosts::api();

    $option_account_token = get_option('avacy_webspace_key');
    
    if( empty($option_account_token) ) {   
      $option_account_token = $webspaceKey;
    } 

    if (strpos($option_account_token, '|') === false) {
      $option_tenant = get_option('avacy_tenant');
      $option_webspace_key = $option_account_token;
      $save_account_token = $option_webspace_key;
    } else {
      $option_tenant = explode('|', $option_account_token)[0] ?? '';
      $option_webspace_key = explode('|', $option_account_token)[1] ?? '';
      $save_account_token = $option_account_token;
    }
    
    $endpoint = $api_base_url . '/wp/validate/' . $option_tenant . '/' . $option_webspace_key;    
    $response = wp_remote_get($endpoint, PluginVersion::requestArgs());

    if (is_wp_error($response)) {
      return self::unreachable();
    }

    $status_code = (int) wp_remote_retrieve_response_code($response);
    $body = wp_remote_retrieve_body($response);
    $data = json_decode($body, true);
    $error_code = self::errorCodeOf($data);

    $setting = '';
    $code = '';
    $message = '';
    $type = '';

    if ($status_code !== 200) {
      switch ($error_code ?: ($status_code === 404 ? 'team_not_found' : '')) {
        case 'team_not_found':
          $setting = 'avacy_team';
          $code = 'team_not_found';
          $message = __('Team not found. Please check the entered data.', 'avacy');
          $type = 'danger';
          break;
        
        case 'webspace_not_found':
          $setting = 'avacy_webspace';
          $code = 'webspace_not_found';
          $message = __('Webspace not found. Please check the entered data.', 'avacy');
          $type = 'danger';
          break;

        case 'tenant_database_missing':
          [$setting, $code, $message, $type] = self::tenantMissingNotice();
          break;

        default:
          // Non e' un verdetto sulle credenziali: un 503, un 502 di un proxy,
          // un codice che non sappiamo leggere. Mandare l'utente a ricontrollare
          // dati che sono giusti e' il modo peggiore di dirgli che la rete e' giu'.
          [$setting, $code, $message, $type] = self::unreachableNotice();
          break;
      }
    } else {
      // La risposta porta anche la versione del banner (14), e questa e' l'unica
      // chiamata che la porta: il gate si aggiorna qui, senza una richiesta in
      // piu'. Prima del `return []` sotto, che e' il caso normale.
      // Solo se il campo c'e' davvero. Una 200 che non porta il JSON atteso — un
      // firewall, un proxy di mezzo — altrimenti riscriverebbe «v2» su un
      // webspace che sappiamo essere v3, e quel sito passerebbe a OIL. Il
      // default verso v2 vale quando non si sa niente, non per cancellare
      // quello che si sapeva.
      if (is_array($data) && array_key_exists('banner_config_version', $data)) {
        BannerVersionGate::store($data['banner_config_version']);
      }

      // Stessa risposta, stessa regola: si raccoglie solo se c'e'. Finche' il
      // SaaS non lo manda, il plugin resta sul dominio che ha gia'.
      if (is_array($data) && array_key_exists('cdn_url', $data)) {
        Hosts::storeCdn($data['cdn_url']);
      }

      if ( ($tenant === $option_tenant && $webspaceKey === $option_webspace_key) || (isset($_POST['avacy_webspace_key']) && $option_account_token === sanitize_text_field($_POST['avacy_webspace_key']))) {
        return [];
      }

      $webspaceId = $data['id'];
      if (!empty($tenant)) {
        update_option('avacy_tenant', esc_attr($tenant));
      }
      if (!empty($webspaceKey)) {
        update_option('avacy_webspace_key', esc_attr($save_account_token));
      }
      if (!empty($webspaceId)) {
        update_option('avacy_webspace_id', esc_attr($webspaceId));
      }
      
      $setting = 'avacy_tenant';
      $code = 'tenant_found';
      $message = __('The entered credentials are valid.', 'avacy');
      $type = 'success';

    }

    return [
      'status' => $status_code,
      'error' => $error_code,
      'notice' => [
        $setting,
        $code,
        $message,
        $type
      ]
    ];
  }

  public static function checkConsentSolutionToken($apiToken) {
    $api_base_url = Hosts::api();
    $option_api_token = get_option('avacy_api_token');

    $setting = '';
    $code = '';
    $message = '';
    $type = '';
    
    if (!empty($apiToken)) {
      $option_tenant = get_option('avacy_tenant');
      $option_webspace_key = get_option('avacy_webspace_key');

      if( strpos($option_webspace_key, '|') === false ) {
        $option_webspace_key = $option_webspace_key;
      } else {
        $option_tenant = explode('|', $option_webspace_key)[0] ?? '';
        $option_webspace_key = explode('|', $option_webspace_key)[1] ?? '';
      }

      $endpoint = $api_base_url . '/wp/validate/' . $option_tenant . '/' . $option_webspace_key . '/' . $apiToken;
      // $endpoint = $api_base_url . '/wp/validate/' . $apiToken;

      $response = wp_remote_get($endpoint, PluginVersion::requestArgs());

      if (is_wp_error($response)) {
        SaasFeatures::forget();
        return self::unreachable();
      }

      $status_code = (int) wp_remote_retrieve_response_code($response);
      $body = wp_remote_retrieve_body($response);
      $data = json_decode($body, true);
      $error_code = self::errorCodeOf($data);
      // il piano del team a ogni validazione; senza `features` (SaaS di prima, errore) non si sa
      SaasFeatures::store($status_code, $data);
  
      if ($status_code !== 200) {
        switch ($error_code ?: ($status_code === 404 ? 'token_not_found_or_expired' : '')) {
          case 'invalid_token':
            $setting = 'avacy_api_token';
            $code = 'invalid_token';
            $message = __('The entered Access Key has an incorrect format.', 'avacy');
            $type = 'warning';
            break;

          case 'token_not_found_or_expired':
            $setting = 'avacy_api_token';
            $code = 'token_not_found_or_expired';
            $message = __('Access Key not found or expired. Please check the entered data.', 'avacy');
            $type = 'danger';
            break;

          case 'tenant_database_missing':
            [$setting, $code, $message, $type] = self::tenantMissingNotice();
            break;

          default:
            [$setting, $code, $message, $type] = self::unreachableNotice();
            break;
        }
      } else {
        if ($apiToken === $option_api_token) {
          return [];
        }
        update_option('avacy_api_token', esc_attr($apiToken));
        
        $setting = 'avacy_api_token';
        $code = 'valid_token';
        $message = __('The Access Key has been saved successfully.', 'avacy');
        $type = 'success';
      }
    } else {
      if (!empty($option_api_token)) {
        update_option('avacy_api_token', '');
        SaasFeatures::forget();
  
        $setting = 'avacy_api';
        $code = 'remove_token';
        $message = __('The Access Key has been removed successfully.', 'avacy');
        $type = 'success';
        $status_code = 200;
      } else {
        return [];
      }
    }

    return [
      'status' => $status_code,
      'error' => $error_code ?? null,
      'notice' => [
        $setting,
        $code,
        $message,
        $type
      ]
    ];
  }

  public static function registerAvacyDashicon()
  {
    wp_enqueue_style( 'avacy-dashicon', plugins_url( '/../styles/avacy-dashicon.css', __FILE__ ), array('dashicons'), '1.0', 'screen');
  }

  public static function enqueueShoelace() {
    // register cdn for shoelace
    wp_register_script(
      'shoelace-autoloader',
      plugins_url( '/../assets/libraries/@shoelace-style/shoelace/cdn/shoelace-autoloader.js', __FILE__ ),
      array(),
      '2.15.0',
  );
  
    // register css shoelace cdn
    wp_register_style(
        'shoelace-light',
        plugins_url( '/../assets/libraries/@shoelace-style/shoelace/cdn/themes/light.css', __FILE__ ),
        array(),
        '2.15.0',
        'screen'
    );
    wp_enqueue_script('shoelace-autoloader');
    wp_enqueue_style('shoelace-light');

    //add_filter to add type module to script tag shoelace-autoloader
    add_filter('script_loader_tag', function($tag, $handle) {
      if ('shoelace-autoloader' !== $handle) {
        return $tag;
      }
      return str_replace(' src', ' type="module" src', $tag);
    }, 10, 2);
  }

  public static function registerSettingsPage() {
    wp_register_style(
        'avacy-dashboard',
        plugins_url( '/../styles/avacy-dashboard.css', __FILE__ ),
        array(),
        '1.0',
        'screen'
    );
    wp_register_script(
      'avacy-dashboard',
      plugins_url( '/../styles/avacy-dashboard.js', __FILE__ ),
      array(),
      // la data del file: dopo un aggiornamento il browser non usa lo script vecchio, che non manda la tabella dei form
      (string) filemtime( __DIR__ . '/../styles/avacy-dashboard.js' ),
      true
    );

    wp_enqueue_script( 'avacy-dashboard' );
    wp_enqueue_style( 'avacy-dashboard' );

    require_once(__DIR__ . '/views/avacy-dashboard.php');
  }

  public static function registerSettings()
  {
    register_setting('avacy-plugin-settings-group', 'avacy_tenant', 'sanitize_text_field');
    register_setting('avacy-plugin-settings-group', 'avacy_webspace_key', 'sanitize_text_field');
    register_setting('avacy-plugin-settings-group', 'avacy_webspace_id', 'sanitize_text_field');
    register_setting('avacy-plugin-settings-group', 'avacy_api_token', 'sanitize_text_field');
    register_setting('avacy-plugin-settings-group', 'avacy_show_banner', 'sanitize_text_field');
    register_setting('avacy-plugin-settings-group', 'avacy_enable_preemptive_block', 'sanitize_text_field');
  }

  public static function saveFields() {
    // admin_init gira su ogni richiesta admin (anche ajax e upload, anche da
    // anonimi): si esce in silenzio, senza wp_die, se non e' il nostro salvataggio.
    // Il form posta su admin-post.php, dove AvacyAdminSave controlla di nuovo.
    if (!isset($_REQUEST['option_page']) || $_REQUEST['option_page'] !== 'avacy-plugin-settings-group') {
      return;
    }

    if (!current_user_can('manage_options')) {
      return;
    }

    if (!isset($_REQUEST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_wpnonce'])), self::SETTINGS_NONCE)) {
      return;
    }

    // POST tagliato: AvacyAdminSave non salva niente e lo dice
    if (!self::requestIsComplete()) {
      return;
    }

    // Senza Access Key la tabella dei form non c'e': un campo assente non vuol dire «spento».
    if (!isset($_REQUEST[self::FORMS_TABLE_FIELD])) {
      return;
    }

    // Senza il pacchetto completo non si tocca nessun form: meglio non salvare che spegnere.
    $request = self::formsTableRequest($_POST);
    if ($request === null) {
      self::$formsNotSaved = true;
      return;
    }

    self::saveForms(self::detectAllForms(), $request);
  }

  /**
   * L'esito del salvataggio. Se la tabella dei form non si e' salvata c'e' un solo avviso rosso,
   * senza il verde «modifiche salvate»: niente segnali contraddittori.
   */
  public static function saveNotices(bool $settingsSaved) : array {
    if (!self::$formsNotSaved) {
      return $settingsSaved
        ? [['avacy_settings', 'settings_saved', __('The changes have been saved successfully.', 'avacy'), 'success']]
        : [];
    }
    $message = $settingsSaved
      ? __('The cookie banner and preemptive block settings were saved. The forms in the Consent Archive tab were not saved, because the page did not send them correctly. Reload the page and try again.', 'avacy')
      : __('The forms in the Consent Archive tab were not saved, because the page did not send them correctly. Reload the page and try again.', 'avacy');
    return [['avacy_settings', 'forms_not_saved', $message, 'danger']];
  }

  /**
   * Il POST e' arrivato intero? Oltre max_input_vars PHP scarta in silenzio le ultime variabili.
   * La sentinella dello script basta; senza (pagina aperta con lo script di prima) si contano le coppie del corpo.
   * Corpo non leggibile (multipart): non si sa, quindi no.
   */
  public static function postIsComplete(array $post, string $rawBody, int $maxVars) : bool {
    if (isset($post[self::POST_END_FIELD])) {
      return true;
    }
    // PHP conta ogni coppia separata da &, anche vuota
    return $rawBody !== '' && substr_count($rawBody, '&') + 1 <= $maxVars;
  }

  // postIsComplete() sulla richiesta in corso, calcolato una volta: serve a saveFields e ad AvacyAdminSave
  private static function requestIsComplete() : bool {
    if (self::$postComplete === null) {
      self::$postComplete = self::postIsComplete($_POST, (string) file_get_contents('php://input'), (int) ini_get('max_input_vars'));
    }
    return self::$postComplete;
  }

  /**
   * Spacchetta il campo JSON della tabella dei form in un array come $_REQUEST (stessi nomi, valori con gli slash).
   * Null se manca o non e' valido.
   */
  public static function formsTableRequest(array $post) : ?array {
    $raw = $post[self::FORMS_PAYLOAD_FIELD] ?? null;
    if (!is_string($raw) || $raw === '') {
      return null;
    }

    $data = json_decode(wp_unslash($raw), true);
    if (!is_array($data) || ($data['v'] ?? null) !== 1 || !isset($data['fields']) || !is_array($data['fields'])) {
      return null;
    }

    $request = [];
    foreach ($data['fields'] as $pair) {
      if (!is_array($pair) || array_keys($pair) !== [0, 1] || !is_string($pair[0]) || !is_string($pair[1])) {
        return null;
      }
      // una coppia alla volta: parse_str trasforma il nome come PHP fa col POST (spazi e punti in _, parentesi quadre)
      parse_str(rawurlencode($pair[0]) . '=' . rawurlencode($pair[1]), $parsed);
      $request = array_replace_recursive($request, $parsed);
    }

    // WordPress aggiunge gli slash a $_REQUEST, e saveForms li toglie come prima
    return wp_slash($request);
  }

  /** Salva la tabella dei form da $request (come $_REQUEST). */
  public static function saveForms(array $forms, array $request) : void {
    // get all id from $forms
    $formValues = [];

    // create an array of fields that you have to search in $request
    foreach($forms as $form) {
      $type = str_replace(' ', '_',$form->getType());
      $fields = $form->getFields();
      $id = $form->getId();

      // Save acceso senza identificativo: di questo form non si salva niente, resta com'era. Gli altri si salvano.
      $enabledName = SendFormsToConsentSolution::enabledOptionName($form->getType(), $id);
      $identifierName = SendFormsToConsentSolution::identifierOptionName($form->getType(), $id);

      // Il menu dell'identificativo arriva sempre, anche vuoto: se manca il form non era nella pagina
      // (nato dopo l'apertura) e resta com'era.
      if (!array_key_exists($identifierName, $request)) {
        continue;
      }

      $enabledPosted = isset($request[$enabledName]) ? sanitize_text_field(wp_unslash($request[$enabledName])) : '';
      $identifierPosted = isset($request[$identifierName]) ? sanitize_text_field(wp_unslash($request[$identifierName])) : '';
      if ($enabledPosted === 'on' && ($identifierPosted === '' || $identifierPosted === 'off')) {
        add_settings_error(
          'avacy_settings',
          'form_not_saved_' . $type . '_' . $id,
          /* translators: %s: name of the form. */
          sprintf(__('Form "%s" was not saved: choose the user identifier field.', 'avacy'), self::formLabel($form)),
          'danger'
        );
        continue;
      }
      
      // «Collega ai webhook» si scrive solo se la spunta si poteva cambiare: archivio acceso e, quando la pagina e' stata
      // disegnata, webhook non esclusi dal piano (il marcatore). Disattivata non arriva nel POST e il valore resta com'era,
      // anche se nel frattempo il piano letto e' cambiato (un'altra scheda, il SaaS che non risponde).
      $webhooksName = SendFormsToConsentSolution::webhooksOptionName($form->getType(), $id);
      $webhooksEditable = isset($request[$webhooksName . '_editable']) && sanitize_text_field(wp_unslash($request[$webhooksName . '_editable'])) === 'on';
      if ($enabledPosted === 'on' && $webhooksEditable) {
        $webhooksPosted = isset($request[$webhooksName]) ? sanitize_text_field(wp_unslash($request[$webhooksName])) : '';
        $webhooks = $webhooksPosted === 'on' ? 'on' : 'off';
        // spenta su un form mai collegato (anche un'istanza Elementor che eredita): niente opzione, come prima
        if ($webhooks === 'on' || get_option($webhooksName) !== false) {
          update_option($webhooksName, $webhooks);
        }
      }

      foreach($fields as $field) {
        $fieldName = str_replace(' ', '_', $field['name']);
        $formFieldOpt = 'avacy_form_field_' . $field['type'] . '_' . $form->getId() . '_' . $fieldName;
        $formValues[$id]['fields'][$formFieldOpt] = get_option($formFieldOpt) ?? 'off';
      }

      $enabledOption = SendFormsToConsentSolution::enabledOptionName($form->getType(), $id);
      $enabled = get_option($enabledOption) ?? 'off';
      
      $identifierOption = 'avacy_' . $type . '_' . $id . '_form_user_identifier';
      $identifier = get_option($identifierOption) ?? null;

      // la casella che accetta ogni caratteristica: una scelta non valida o assente lascia quella salvata
      foreach(ConsentFeatures::active() as $feature) {
        $featureOption = ConsentFeatures::optionName($form->getType(), $id, $feature['key']);
        // istanza che eredita: la scelta salvata e' quella della chiave vecchia
        $savedChoice = get_option(ConsentFeatures::optionName($form->getType(), $form->getSettingsId(), $feature['key']));
        $written = false;
        if(isset($request[$featureOption])) {
          $featureChoice = sanitize_text_field(wp_unslash($request[$featureOption]));
          // il predefinito non si scrive se non c'e' gia' una scelta: un form mai toccato resta com'e'
          $isUntouchedDefault = $featureChoice === ConsentFeatures::defaultChoice($feature) && $savedChoice === false;
          if(!$isUntouchedDefault && ConsentFeatures::isValidChoice($featureChoice, $feature, $form->getCheckboxes())) {
            update_option($featureOption, $featureChoice);
            $written = true;
          }
        }
        // istanza che eredita: senza una scelta valida (il menu azzera quella su una casella sparita) si copia quella ereditata
        if(!$written && $form->getSettingsId() !== $id && is_string($savedChoice)) {
          update_option($featureOption, $savedChoice);
        }
      }

      $formValues[$id][$enabledOption] = $enabled;
      $formValues[$id][$identifierOption] = $identifier;
    }

    // for each field in $fields check if it exists in $request
    foreach($formValues as $key => $value) {

      // update fields
      // un form senza campi di dati (per esempio un form Avada vuoto) non ha 'fields'
      foreach($value['fields'] ?? [] as $k => $option) {
        if(isset($request[$k])) {
          $sanitized_value = sanitize_text_field(wp_unslash($request[$k]));

          // save the field name in the database then update option
          update_option($k, $sanitized_value);
        } else {
          update_option($k, 'off');
        }
      }

      // take the remaining keys in the array to update
      foreach($value as $k => $v) {
        if($k !== 'fields') {
          if(isset($request[$k])) {
            $sanitized_value = sanitize_text_field(wp_unslash($request[$k]));

            // save the field name in the database
            update_option($k, $sanitized_value);
          } else {
            update_option($k, 'off');
          }
        }
      }
    }
  }

  // L'identificativo salvato che non c'e' piu' tra i campi del form (rinominato o cancellato nel suo builder).
  public static function hasMissingIdentifier(Form $form) : bool {
    $saved = get_option(SendFormsToConsentSolution::identifierOptionName($form->getType(), $form->getSettingsId()));
    if (!is_string($saved) || $saved === '' || $saved === 'off') {
      return false;
    }
    // il menu salva i nomi con gli spazi gia' trasformati in trattini bassi (WPForms usa le label)
    $names = array_map(function($name) { return str_replace(' ', '_', $name); }, array_column($form->getFields(), 'name'));
    return !in_array(str_replace(' ', '_', $saved), $names, true);
  }

  // Gli avvisi, solo nella pagina Avacy: i form con una casella incoerente con la caratteristica scelta
  // o con l'identificativo che non esiste piu', e le copie Elementor nuove da configurare.
  // Informativo: non blocca niente.
  public static function formsNotice() {
    $screen = get_current_screen();
    if (!$screen || $screen->id !== 'toplevel_page_avacy-plugin-settings' || empty(get_option('avacy_api_token'))) {
      return;
    }

    // Archivio fuori dal piano (validazione della chiave): solo un avviso, il plugin non spegne nulla. Non so: nessun avviso
    if (SaasFeatures::consentArchive() === false) {
      echo '<div class="notice notice-error"><p><strong>'
        . esc_html__('Avacy: the consent archive is not included in your plan. Form consents are not saved.', 'avacy')
        . '</strong></p></div>';
    }

    $forms = self::detectAllForms();
    $items = [];
    foreach ($forms as $form) {
      $labels = array_unique(array_column(ConsentFeatures::warnings($form), 'label'));
      if (self::hasMissingIdentifier($form)) {
        $labels[] = __('User identification field', 'avacy');
      }
      if (!empty($labels)) {
        $items[] = '<li>' . self::formLink($form) . ' (' . esc_html(implode(', ', $labels)) . ')</li>';
      }
    }
    if (!empty($items)) {
      echo '<div class="notice notice-warning"><p><strong>'
        . esc_html__('Avacy: some forms need your attention.', 'avacy')
        . '</strong></p><ul>' . implode('', $items) . '</ul></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- items escaped above
    }

    // Le copie Elementor nate dopo l'aggiornamento partono spente: si segnalano se il form e' acceso altrove.
    $copies = array_map(function($form) { return '<li>' . self::formLink($form) . '</li>'; }, ElementorForms::newCopiesToConfigure($forms));
    if (!empty($copies)) {
      echo '<div class="notice notice-warning"><p><strong>'
        . esc_html__('Avacy: new forms to configure.', 'avacy')
        . '</strong></p><ul>' . implode('', $copies) . '</ul></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- items escaped in formLink
    }
  }

  // Il nome del form e, se c'e', dove sta (Elementor: la pagina), per distinguere le copie.
  private static function formLabel(Form $form) : string {
    return $form->getName() . ($form->getLocation() !== '' ? ' · ' . $form->getLocation() : '');
  }

  // Il collegamento alla riga del form nella tabella.
  private static function formLink(Form $form) : string {
    $type = str_replace(' ', '_', $form->getType());
    return '<a href="' . esc_url('#avacy-form-' . $type . '_' . $form->getId()) . '" class="AvacyNoticeLink">'
      . esc_html(self::formLabel($form)) . '</a>';
  }

  public static function addMenuPage() {
    add_menu_page('Avacy CMP', 'Avacy CMP', 'manage_options', 'avacy-plugin-settings', [static::class, 'registerSettingsPage'], 'dashicons-avacy');
  }

  private static $detectedForms = null;

  public static function detectAllForms()
  {
    // la pagina e la notice la chiedono nella stessa richiesta: si rileva una volta
    if (self::$detectedForms !== null) {
      return self::$detectedForms;
    }
    $cf7Forms = ContactForm7::detectAllForms();
    $wcForms = WooCommerceCheckoutForm::detectAllForms();
    $wpForms = WpForms::detectAllForms();
    $elForms = ElementorForms::detectAllForms();
    $htmlForms = HtmlForms::detectAllForms();
    $avadaForms = AvadaForms::detectAllForms();

    // etc. etc.
    self::$detectedForms = array_merge($cf7Forms, $wcForms, $wpForms, $elForms, $htmlForms, $avadaForms);
    return self::$detectedForms;
  }

}
