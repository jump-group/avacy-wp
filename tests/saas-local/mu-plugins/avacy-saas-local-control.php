<?php
/**
 * Test plugin → SaaS locale: canale di controllo del test, senza finto SaaS.
 * Inerte senza la costante AVACY_SAAS_LOCAL (la mette il blueprint saas-local).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'AVACY_SAAS_LOCAL' ) ) {
	return;
}

const AVACY_SAAS_LOCAL_FORMS = [ 'cf7-saas-local', 'cf7-solo-email' ];

function avacy_saas_local_log( $file, $line ) {
	@file_put_contents( WP_CONTENT_DIR . '/avacy-guard-log/' . $file, gmdate( 'c' ) . "\t" . $line . "\n", FILE_APPEND );
}

// senza la riga in /etc/hosts: indirizzo numerico e Host scritto a mano, Traefik instrada sull'Host
if ( defined( 'AVACY_SAAS_HOST_HEADER' ) ) {
	add_filter( 'http_request_args', function ( $args, $url ) {
		if ( strpos( $url, \Jumpgroup\Avacy\Hosts::api() . '/' ) === 0 ) {
			$args['headers']['Host'] = AVACY_SAAS_HOST_HEADER;
		}
		return $args;
	}, 10, 2 );
}

// il corpo del POST dei consensi come lo codifica Requests, senza html_form
add_filter( 'pre_http_request', function ( $preempt, $args, $url ) {
	if ( strpos( $url, '/consents' ) === false || ( $args['method'] ?? '' ) !== 'POST' ) {
		return $preempt;
	}
	$body = is_array( $args['body'] ) ? $args['body'] : [];
	unset( $body['html_form'] );
	avacy_saas_local_log( 'bodies.log', wp_json_encode( [ 'url' => $url, 'keys' => array_keys( $body ), 'encoded' => http_build_query( $body, '', '&' ) ] ) );
	return $preempt;
}, 10, 3 );

// le risposte del SaaS locale: stato e inizio del corpo
add_action( 'http_api_debug', function ( $response, $context, $class, $args, $url ) {
	$status = is_wp_error( $response ) ? $response->get_error_message() : wp_remote_retrieve_response_code( $response );
	$body = is_wp_error( $response ) ? '' : substr( wp_remote_retrieve_body( $response ), 0, 300 );
	avacy_saas_local_log( 'responses.log', ( $args['method'] ?? 'GET' ) . "\t" . $url . "\t" . $status . "\t" . $body );
}, 10, 5 );

// le chiamate a /wp/validate con gli header della versione del plugin: la prova le conta
add_action( 'http_api_debug', function ( $response, $context, $class, $args, $url ) {
	if ( strpos( $url, '/wp/validate/' ) === false ) {
		return;
	}
	$h = $args['headers'] ?? [];
	$status = is_wp_error( $response ) ? 'error' : wp_remote_retrieve_response_code( $response );
	avacy_saas_local_log( 'validate.log', wp_json_encode( [
		'url' => $url,
		'status' => (string) $status,
		'version' => $h[ \Jumpgroup\Avacy\PluginVersion::HEADER_VERSION ] ?? null,
		'site' => $h[ \Jumpgroup\Avacy\PluginVersion::HEADER_SITE_URL ] ?? null,
		'cron' => wp_doing_cron(),
	] ) );
}, 10, 5 );

function avacy_saas_local_post_id( $slug, $type ) {
	$post = get_page_by_path( $slug, OBJECT, $type );
	return $post ? $post->ID : 0;
}

function avacy_saas_local_form_id( $slug ) {
	return avacy_saas_local_post_id( $slug, 'wpcf7_contact_form' );
}

// l'id del widget del form Elementor simulato (Elementor Pro e' a pagamento: non c'e' nel sito)
const AVACY_SAAS_LOCAL_ELEMENTOR_FORM = 'elsaas1';

// il prefisso delle option dei campi dati, come lo scrive la dashboard per ogni integrazione
const AVACY_SAAS_LOCAL_FIELD_PREFIX = [
	'Contact Form 7' => 'wpcf7',
	'HTML Forms' => 'htmlforms',
	'WP Forms' => 'wpforms',
	'Avada Forms' => 'avadaforms',
	'Elementor Forms' => 'elementorforms',
	'WooCommerce Checkout Form' => 'wc',
];

// Avada simulata: il tipo di post del form, senza il suo codice
add_action( 'init', function () {
	register_post_type( 'fusion_form', [ 'public' => false, 'label' => 'Avada Forms' ] );
} );

// WooCommerce: una casella facoltativa nel checkout, come la aggiunge un tema o un plugin
add_filter( 'woocommerce_checkout_fields', function ( $fields ) {
	$fields['billing']['billing_privacy'] = [ 'type' => 'checkbox', 'label' => 'Newsletter (facoltativa)', 'required' => false, 'class' => [ 'form-row-wide' ], 'priority' => 999 ];
	return $fields;
} );

// WooCommerce: un metodo di pagamento di prova che fallisce dopo la creazione dell'ordine (l'ordine resta in attesa e si puo' riprendere)
add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		return;
	}
	class Avacy_Saas_Local_Fail_Gateway extends WC_Payment_Gateway {
		public function __construct() {
			$this->id = 'avacy_fail';
			$this->method_title = 'Pagamento che fallisce';
			$this->title = 'Pagamento che fallisce';
			$this->enabled = 'yes';
			$this->has_fields = false;
		}
		public function process_payment( $order_id ) {
			wc_add_notice( 'Pagamento rifiutato dalla prova.', 'error' );
			return [ 'result' => 'failure' ];
		}
	}
	add_filter( 'woocommerce_payment_gateways', function ( $gateways ) {
		$gateways[] = 'Avacy_Saas_Local_Fail_Gateway';
		return $gateways;
	} );
}, 20 );

// WooCommerce: un pagamento rapido simulato (stile Apple Pay). Crea l'ordine con la stessa funzione del checkout,
// ma da un'azione propria: non e' il canale del modulo classico. Il nonce lo verifica WooCommerce.
add_action( 'wc_ajax_avacy_express', function () {
	wc_maybe_define_constant( 'WOOCOMMERCE_CHECKOUT', true );
	WC()->checkout()->process_checkout();
	exit;
} );

// Il record di Elementor Pro ridotto ai due metodi che il plugin usa
class Avacy_Saas_Local_Elementor_Record {
	private $fields;
	private $id;
	private $post;
	// $post: il documento del widget (form_post_id); 0 = assente, come prima
	public function __construct( array $fields, $id, $post = 0 ) {
		$this->fields = $fields;
		$this->id = $id;
		$this->post = (int) $post;
	}
	public function get( $key ) {
		$settings = [ 'id' => $this->id ] + ( $this->post > 0 ? [ 'form_post_id' => $this->post ] : [] );
		return $key === 'fields' ? $this->fields : ( $key === 'form_settings' ? $settings : null );
	}
}

// Stato di un form scritto come lo salva la dashboard: Save, identificativo, campi dati, caratteristiche.
// Nomi delle option scritti qui, non presi dal plugin: sono il formato salvato nei siti esistenti.
// Prima azzera campi e caratteristiche del form: le caratteristiche non indicate tornano al valore predefinito.
// $webhooks: «Collega ai webhook»; null = mai salvato (opzione tolta), come prima della spunta.
function avacy_saas_local_set_form( $type, $id, $ident, array $fields, array $features, $enabled, $webhooks = null ) {
	$form = 'avacy_' . strtolower( str_replace( ' ', '_', $type ) ) . '_' . $id . '_';
	$prefix = 'avacy_form_field_' . AVACY_SAAS_LOCAL_FIELD_PREFIX[ $type ] . '_' . ( $id === '' ? '' : $id . '_' );
	foreach ( array_keys( wp_load_alloptions() ) as $k ) {
		if ( strpos( $k, $prefix ) === 0 || strpos( $k, $form . 'consent_feature_' ) === 0 ) {
			delete_option( $k );
		}
	}
	foreach ( $fields as $f ) {
		update_option( $prefix . $f, 'on' );
	}
	foreach ( $features as $key => $choice ) {
		update_option( $form . 'consent_feature_' . $key, $choice );
	}
	update_option( $form . 'radio_enabled', $enabled ? 'on' : 'off' );
	update_option( $form . 'form_user_identifier', $ident );
	if ( $webhooks === null ) {
		delete_option( $form . 'webhooks' );
	} else {
		update_option( $form . 'webhooks', $webhooks ? 'on' : 'off' );
	}
}

function avacy_saas_local_input() {
	return json_decode( (string) file_get_contents( 'php://input' ), true ) ?: [];
}

add_action( 'init', function () {
	$uri = $_SERVER['REQUEST_URI'] ?? '';
	if ( strpos( $uri, '/avacy-saas-local/' ) === false ) {
		return;
	}
	header( 'Content-Type: application/json' );

	// un redirect verso la produzione: serve a provare che il blocco vede anche i salti
	if ( strpos( $uri, '/avacy-saas-local/redirect' ) !== false ) {
		header( 'Location: ' . \Jumpgroup\Avacy\Hosts::DEFAULT_API . '/' );
		status_header( 302 );
		exit;
	}

	// il resto solo con il segreto del giro (run.sh): REMOTE_ADDR in Playground vale sempre 127.0.0.1
	$secret = defined( 'AVACY_SAAS_LOCAL_SECRET' ) ? (string) AVACY_SAAS_LOCAL_SECRET : '';
	if ( $secret === '' || ! hash_equals( $secret, (string) ( $_SERVER['HTTP_X_AVACY_SAAS_LOCAL'] ?? '' ) ) ) {
		status_header( 403 );
		echo wp_json_encode( [ 'error' => 'forbidden' ] );
		exit;
	}

	// gli indirizzi che il plugin usa davvero, le credenziali salvate e gli id dei form
	if ( strpos( $uri, '/avacy-saas-local/state' ) !== false ) {
		$forms = [];
		foreach ( AVACY_SAAS_LOCAL_FORMS as $slug ) {
			$forms[ $slug ] = avacy_saas_local_form_id( $slug );
		}
		echo wp_json_encode( [
			'api' => \Jumpgroup\Avacy\Hosts::api(),
			'cdn' => \Jumpgroup\Avacy\Hosts::cdn(),
			'blockExternal' => defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL,
			'webspaceId' => get_option( 'avacy_webspace_id', '' ),
			'apiToken' => get_option( 'avacy_api_token', '' ),
			// il piano letto dalla validazione della chiave («Collega ai webhook»); null = non so
			'saasFeatures' => get_option( 'avacy_saas_features', null ),
			'forms' => $forms,
			// l'ultimo passo del blueprint crea questa pagina: finche' manca, Playground sta ancora preparando il sito
			'integrations' => [
				'html_forms' => avacy_saas_local_post_id( 'hf-saas', 'html-form' ),
				'wpforms' => avacy_saas_local_post_id( 'wpf-saas', 'wpforms' ),
				'avada' => avacy_saas_local_post_id( 'avada-saas', 'fusion_form' ),
				'elementor' => AVACY_SAAS_LOCAL_ELEMENTOR_FORM,
				'woo_product' => (int) get_option( 'avacy_saas_local_woo_product' ),
			],
			'ready' => (bool) get_page_by_path( 'avacy-saas-local-ready' ),
		] );
		exit;
	}

	// chiamate verso la produzione: devono tornare tutte errore del blocco
	if ( strpos( $uri, '/avacy-saas-local/probe' ) !== false ) {
		$GLOBALS['avacy_guard_probe'] = true;
		$out = [];
		$urls = [
			\Jumpgroup\Avacy\Hosts::DEFAULT_API . '/wp/validate/wpspike/x',
			'https://' . \Jumpgroup\Avacy\Hosts::DEFAULT_CDN . '/',
			'https://api.avacy.eu/',
			home_url( '/avacy-saas-local/redirect' ),
		];
		foreach ( $urls as $url ) {
			$r = wp_remote_get( $url, [ 'timeout' => 10 ] );
			$out[] = [
				'url' => $url,
				'error' => is_wp_error( $r ) ? $r->get_error_code() . ': ' . $r->get_error_message() : null,
				'status' => is_wp_error( $r ) ? null : wp_remote_retrieve_response_code( $r ),
			];
		}
		$GLOBALS['avacy_guard_probe'] = false;
		echo wp_json_encode( $out );
		exit;
	}

	// stato di un form CF7 scritto a mano (Save, identificativo, campi dati), come un form salvato prima della 1.5.0
	if ( strpos( $uri, '/avacy-saas-local/set-form' ) !== false ) {
		$id = avacy_saas_local_form_id( sanitize_key( $_GET['form'] ?? '' ) );
		foreach ( array_keys( wp_load_alloptions() ) as $k ) {
			if ( strpos( $k, 'avacy_form_field_wpcf7_' . $id . '_' ) === 0 ) {
				update_option( $k, 'off' );
			}
		}
		foreach ( array_filter( explode( ',', (string) ( $_GET['fields'] ?? '' ) ) ) as $f ) {
			update_option( 'avacy_form_field_wpcf7_' . $id . '_' . sanitize_key( $f ), 'on' );
		}
		update_option( \Jumpgroup\Avacy\SendFormsToConsentSolution::enabledOptionName( 'Contact Form 7', $id ), 'on' );
		update_option( \Jumpgroup\Avacy\SendFormsToConsentSolution::identifierOptionName( 'Contact Form 7', $id ), sanitize_key( $_GET['ident'] ?? '' ) );
		echo wp_json_encode( [ 'formId' => $id ] );
		exit;
	}

	// POST {type, id, ident, fields[], features{chiave: scelta}, enabled?, webhooks?}: un form di qualunque integrazione
	if ( strpos( $uri, '/avacy-saas-local/configure' ) !== false ) {
		$in = avacy_saas_local_input();
		if ( ! isset( AVACY_SAAS_LOCAL_FIELD_PREFIX[ $in['type'] ?? '' ] ) ) {
			status_header( 400 );
			echo wp_json_encode( [ 'error' => 'tipo sconosciuto' ] );
			exit;
		}
		avacy_saas_local_set_form( $in['type'], (string) ( $in['id'] ?? '' ), (string) ( $in['ident'] ?? '' ), $in['fields'] ?? [], $in['features'] ?? [], $in['enabled'] ?? true, $in['webhooks'] ?? null );
		echo wp_json_encode( [ 'ok' => true ] );
		exit;
	}

	// POST {name, value|null}: un'option di WooCommerce tra quelle ammesse; risponde con il valore di prima
	if ( strpos( $uri, '/avacy-saas-local/option' ) !== false ) {
		$in = avacy_saas_local_input();
		$name = (string) ( $in['name'] ?? '' );
		if ( ! in_array( $name, [ 'woocommerce_terms_page_id' ], true ) ) {
			status_header( 400 );
			echo wp_json_encode( [ 'error' => 'option non ammessa' ] );
			exit;
		}
		$before = get_option( $name, '' );
		if ( ( $in['value'] ?? null ) === null ) {
			delete_option( $name );
		} else {
			update_option( $name, (string) $in['value'] );
		}
		echo wp_json_encode( [ 'before' => $before ] );
		exit;
	}

	// POST: la coda di Action Scheduler come dal cron (riserva della pagina di ringraziamento e nuovi tentativi di WooCommerce).
	// Dopo init: prima Action Scheduler non e' pronto
	if ( strpos( $uri, '/avacy-saas-local/woo-queue' ) !== false ) {
		add_action( 'wp_loaded', function () {
			$done = class_exists( 'ActionScheduler_QueueRunner' ) ? ActionScheduler_QueueRunner::instance()->run( 'Avacy saas-local' ) : 0;
			echo wp_json_encode( [ 'done' => $done ] );
			exit;
		} );
		return;
	}

	// POST {webspaceKey, webspaceId, apiToken}: il sito collegato al SaaS locale, come dopo il salvataggio della dashboard
	if ( strpos( $uri, '/avacy-saas-local/credentials' ) !== false ) {
		$in = avacy_saas_local_input();
		update_option( 'avacy_webspace_key', (string) $in['webspaceKey'] );
		update_option( 'avacy_webspace_id', (string) $in['webspaceId'] );
		update_option( 'avacy_api_token', (string) $in['apiToken'] );
		echo wp_json_encode( [ 'ok' => true ] );
		exit;
	}

	// POST {data, hidden?, status?, version?}: un invio di Avada Forms, con gli hook veri e i dati nella loro forma
	// (come ajax_form_submit(): i dati, poi da Builder 3.11.6 il messaggio finale con l'esito delle azioni)
	if ( strpos( $uri, '/avacy-saas-local/avada' ) !== false ) {
		$in = avacy_saas_local_input();
		$form_id = avacy_saas_local_post_id( 'avada-saas', 'fusion_form' );
		$version = $in['version'] ?? '3.16.4';
		define( 'FUSION_BUILDER_VERSION', $version );
		do_action( 'fusion_form_submission_data', [
			'submission' => [ 'form_id' => 1, 'time' => gmdate( 'Y-m-d H:i:s' ), 'source_url' => home_url( '/' ), 'post_id' => 0, 'user_id' => 0, 'ip' => $_SERVER['REMOTE_ADDR'] ?? '' ],
			'data' => $in['data'] ?? [],
			'field_labels' => [],
			'field_types' => [],
			'hidden_field_names' => $in['hidden'] ?? [],
			'fields_holding_privacy_data' => [],
		], $form_id );
		if ( version_compare( $version, '3.11.6', '>=' ) ) {
			apply_filters( 'awb_form_return_message', [ 'status' => $in['status'] ?? 'success', 'info' => 'form_submitted' ], $form_id, [] );
		}
		echo wp_json_encode( [ 'ok' => true ] );
		exit;
	}

	// versione del plugin. ?do=state | updated (la versione inviata e' una vecchia, come dopo un aggiornamento)
	// | run (esegue gli eventi dovuti come wp-cron.php; &all=1 anche quelli futuri, cioe' i nuovi tentativi)
	if ( strpos( $uri, '/avacy-saas-local/plugin-version' ) !== false ) {
		$pv = \Jumpgroup\Avacy\PluginVersion::class;
		$do = sanitize_key( $_GET['do'] ?? 'state' );
		$ran = 0;
		if ( $do === 'updated' ) {
			update_option( $pv::OPTION_SENT, '1.0.0' );
			wp_clear_scheduled_hook( $pv::CRON_HOOK );
		}
		if ( $do === 'run' ) {
			foreach ( (array) _get_cron_array() as $ts => $hooks ) {
				foreach ( $hooks[ $pv::CRON_HOOK ] ?? [] as $event ) {
					if ( $ts <= time() || ! empty( $_GET['all'] ) ) {
						wp_unschedule_event( $ts, $pv::CRON_HOOK, $event['args'] );
						do_action_ref_array( $pv::CRON_HOOK, $event['args'] );
						$ran++;
					}
				}
			}
		}
		$next = wp_next_scheduled( $pv::CRON_HOOK );
		echo wp_json_encode( [
			'current' => $pv::current(),
			'sent' => get_option( $pv::OPTION_SENT, null ),
			'nextIn' => $next ? $next - time() : null,
			'ran' => $ran,
			'webspaceKey' => get_option( 'avacy_webspace_key', '' ),
			'homeUrl' => home_url(),
		] );
		exit;
	}

	// POST {fields: {custom_id: {type, value}}, post?}: un invio di Elementor Pro, con l'hook vero e un record finto
	if ( strpos( $uri, '/avacy-saas-local/elementor' ) !== false ) {
		$in = avacy_saas_local_input();
		$fields = [];
		foreach ( ( $in['fields'] ?? [] ) as $cid => $f ) {
			$fields[ $cid ] = [ 'id' => $cid, 'type' => $f['type'], 'title' => $cid, 'value' => $f['value'], 'raw_value' => $f['value'], 'required' => '' ];
		}
		do_action( 'elementor_pro/forms/new_record', new Avacy_Saas_Local_Elementor_Record( $fields, AVACY_SAAS_LOCAL_ELEMENTOR_FORM, $in['post'] ?? 0 ), new stdClass() );
		echo wp_json_encode( [ 'ok' => true ] );
		exit;
	}
}, 0 );
