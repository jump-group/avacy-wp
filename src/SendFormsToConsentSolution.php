<?php
namespace Jumpgroup\Avacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use Jumpgroup\Avacy\Integrations\AvadaForms;
use Jumpgroup\Avacy\Integrations\ContactForm7;
use Jumpgroup\Avacy\Integrations\ElementorForms;
use Jumpgroup\Avacy\Integrations\HtmlForms;
use Jumpgroup\Avacy\Integrations\WooCommerceCheckoutForm;
use Jumpgroup\Avacy\Integrations\WpForms;

class SendFormsToConsentSolution
{
  public static function init()
  {
    self::registerFormListeners();
  }

  private static function registerFormListeners()
  {
    ContactForm7::listen();
    WooCommerceCheckoutForm::listen();
    WpForms::listen();
    ElementorForms::listen();
    HtmlForms::listen();
    AvadaForms::listen();
  }

  // Name of the option behind the "Save" switch of a form: shared by dashboard, save and send.
  public static function enabledOptionName(string $type, $id): string
  {
    return 'avacy_' . strtolower(str_replace(' ', '_', $type)) . '_' . $id . '_radio_enabled';
  }

  // Name of the option with the user identification field of a form, as the dashboard saves it.
  public static function identifierOptionName(string $type, $id): string
  {
    return 'avacy_' . strtolower(str_replace(' ', '_', $type)) . '_' . $id . '_form_user_identifier';
  }

  // The "Save" switch of the form in the dashboard: off or never saved means nothing is sent.
  public static function isEnabled(string $type, $id): bool
  {
    return get_option(self::enabledOptionName($type, $id)) === 'on';
  }

  // Name of the option behind "Connect to webhooks" of a form: same convention as the switch.
  public static function webhooksOptionName(string $type, $id): string
  {
    return 'avacy_' . strtolower(str_replace(' ', '_', $type)) . '_' . $id . '_webhooks';
  }

  // "Connect to webhooks" ticked on a form sent to the archive: never saved means off.
  // The plan is not checked here: the SaaS decides whether the webhooks fire.
  public static function sendsToWebhooks(string $type, $id): bool
  {
    return self::isEnabled($type, $id) && get_option(self::webhooksOptionName($type, $id)) === 'on';
  }

  // Esito di send(): senza chiave, tenant o spazio web non parte nulla.
  public const NOT_CONFIGURED = 'not_configured';

  /**
   * Invia il consenso. Restituisce la risposta di wp_remote_request (array o WP_Error),
   * oppure NOT_CONFIGURED. Le integrazioni che non leggono l'esito restano come prima.
   * @param int|null $timeout secondi; null: quello predefinito di WordPress
   */
  public static function send(FormSubmission $form, ?int $timeout = null)
  {
    return self::sendPayload($form->getPayload(), $timeout);
  }

  // Il corpo gia' pronto: serve ai nuovi tentativi, che rimandano quello salvato al primo invio.
  public static function sendPayload(array $payload, ?int $timeout = null)
  {
    $api_base_url = Hosts::api();

    $apiToken = get_option('avacy_api_token');
    $tenant = get_option('avacy_tenant');
    if( empty($tenant) && strpos(get_option('avacy_webspace_key'), '|') !== false ) {
      $tenant = explode('|', get_option('avacy_webspace_key'))[0];
    }

    $webspaceId = get_option('avacy_webspace_id');

    // Sanitize and escape the API token, tenant, and webspace ID
    $apiToken = sanitize_text_field($apiToken);
    $tenant = sanitize_text_field($tenant);
    $webspaceId = sanitize_text_field($webspaceId);

    // Validate the API token, tenant, and webspace ID
    if (empty($apiToken) || empty($tenant) || empty($webspaceId)) {
      return self::NOT_CONFIGURED;
    }

    // Headers for the request
    $headers = array(
      'Accept'        => 'application/json',
      'Authorization' => 'Bearer ' . $apiToken,
      // il SaaS ricava il dominio del consenso da Origin o Referer: home_url() e' quello del sito corrente (anche in multisite)
      'Referer'       => home_url(),
    );

    // API endpoint URL
    $url = $api_base_url . '/' . $tenant . '/v4/webspaces/' . $webspaceId . '/consents';

    // Set the arguments for the POST request
    $args = array(
      'method'      => 'POST',
      'headers'     => $headers,
      'body'        => $payload,
    );
    if ($timeout !== null) {
      $args['timeout'] = $timeout;
    }

    return wp_remote_request($url, $args);
  }
}
