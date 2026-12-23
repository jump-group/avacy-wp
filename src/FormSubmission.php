<?php
namespace Jumpgroup\Avacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class FormSubmission
{
    private $ipAddress;
    private $consentType;
    private $optin;
    private $consentData;
    private $identifier;
    private $source;
    private $consentFeatures;
    private $proof;
    // null: il campo non parte (integrazione non ancora aggiornata)
    private $featuresShown = null;
    // null: il campo non parte e il SaaS ne crea uno (integrazioni che non riprovano l'invio)
    private $uuid = null;
    // «Collega ai webhook» acceso sul form: il SaaS manda il consenso anche agli indirizzi «Invia a…»
    private $sendToWebhooks = false;

    public function __construct(
        $ipAddress,
        $consentType,
        $optin,
        $consentData,
        $identifier,
        $source,
        $consentFeatures,
        $proof
    ) {
        $this->ipAddress = $ipAddress ?: '0.0.0.0';
        $this->consentType = $consentType;
        $this->optin = $optin;
        $this->consentData = $consentData;
        // Senza identificativo (campo assente o vuoto) il consenso parte con null, per ogni integrazione.
        $this->identifier = ($identifier === '' || $identifier === false) ? null : $identifier;
        $this->source = $source;
        $this->consentFeatures = $consentFeatures;
        $this->proof = $proof;
    }

    // Le voci mostrate, da ConsentFeatures::shown(). Metodo e non parametro: il costruttore resta a 8 parametri.
    public function setFeaturesShown(array $featuresShown): self
    {
        $this->featuresShown = array_values($featuresShown);
        return $this;
    }

    // Identificativo stabile dell'invio: un nuovo tentativo lo riusa, cosi' l'archivio puo' riconoscere il doppione.
    public function setUuid(string $uuid): self
    {
        $this->uuid = $uuid;
        return $this;
    }

    // Da SendFormsToConsentSolution::sendsToWebhooks(): spento, il campo non parte e il consenso va solo in archivio.
    public function setSendToWebhooks(bool $send): self
    {
        $this->sendToWebhooks = $send;
        return $this;
    }

    public function getPayload(): array
    {
        // Nessuna caratteristica accettata: consenso respinto, con la lista vuota.
        // Un array vuoto non passa nel corpo form-encoded: il SaaS legge '[]' come lista vuota.
        $rejected = empty($this->consentFeatures);

        $payload = [
            'ip_address' => $this->ipAddress,
            'consent_type' => $this->consentType,
            'optin' => $rejected ? 'rejected' : $this->optin,
            'consent_data' => json_decode($this->consentData, true),
            'identifier' => $this->identifier,
            'source' => $this->source,
            'consent_features' => $rejected ? '[]' : $this->consentFeatures,
            'html_form' => $this->proof,
        ];
        // Anche vuoto: come consent_features, '[]' perche' un array vuoto sparirebbe dal corpo.
        if ($this->featuresShown !== null) {
            $payload['features_shown'] = empty($this->featuresShown) ? '[]' : $this->featuresShown;
        }
        if ($this->sendToWebhooks) {
            $payload['send_to_webhooks'] = 1;
        }
        // uuid per ultimo: il checkout lo aggiunge dopo al primo invio, e i nuovi tentativi restano identici
        if ($this->uuid !== null) {
            $payload['uuid'] = $this->uuid;
        }
        return $payload;
    }

    private function sanitizeFields($fields): array
    {
        // Sanitize fields using WordPress sanitize_text_field() or other appropriate functions
        // Example: return array_map('sanitize_text_field', $fields);
        return $fields;
    }

    private function sanitizeLegalNotices($legalNotices): array
    {
        // Sanitize legal notices using WordPress sanitize_text_field() or other appropriate functions
        // Example: return array_map('sanitize_text_field', $legalNotices);
        return $legalNotices;
    }

    private function sanitizePreferences($preferences): array
    {
        // Sanitize preferences using WordPress sanitize_text_field() or other appropriate functions
        // Example: return array_map('sanitize_text_field', $preferences);
        return $preferences;
    }
}
