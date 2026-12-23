<?php
namespace Jumpgroup\Avacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Archivio consensi e webhook nel piano del team, come li dice la validazione della chiave.
 * Solo per l'interfaccia: a decidere cosa si salva e cosa parte resta il SaaS.
 * Ogni valore e' true, false o null (= non so: SaaS che non lo manda, chiamata non riuscita; per i webhook
 * anche interruttore del team spento, che il SaaS segnala togliendo la chiave).
 */
class SaasFeatures
{
  const OPTION = 'avacy_saas_features';

  // La risposta di una validazione della chiave: con 200 si legge `features`, altrimenti non si sa.
  public static function store(int $status, $data) : void {
    $features = $status === 200 && is_array($data) && isset($data['features']) && is_array($data['features'])
      ? $data['features']
      : null;
    if ($features === null) {
      delete_option(self::OPTION);
      return;
    }
    $known = [];
    foreach (['consent_archive', 'webhooks'] as $key) {
      if (isset($features[$key]) && is_bool($features[$key])) {
        $known[$key] = $features[$key];
      }
    }
    update_option(self::OPTION, $known);
  }

  public static function forget() : void {
    delete_option(self::OPTION);
  }

  public static function webhooks() : ?bool {
    return self::get('webhooks');
  }

  // Come si mostra «Collega ai webhook»: true attivabile, false disattivata con la nota del piano,
  // non so (anche funzione non ancora aperta al team) nascosta. Il valore salvato resta in ogni caso.
  const CHECKBOX_EDITABLE = 'editable';
  const CHECKBOX_PLAN_OFF = 'plan_off';
  const CHECKBOX_HIDDEN = 'hidden';

  public static function webhooksCheckbox() : string {
    $webhooks = self::webhooks();
    if ($webhooks === null) {
      return self::CHECKBOX_HIDDEN;
    }
    return $webhooks ? self::CHECKBOX_EDITABLE : self::CHECKBOX_PLAN_OFF;
  }

  public static function consentArchive() : ?bool {
    return self::get('consent_archive');
  }

  private static function get(string $key) : ?bool {
    $features = get_option(self::OPTION);
    return is_array($features) && isset($features[$key]) && is_bool($features[$key]) ? $features[$key] : null;
  }
}
