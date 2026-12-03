<?php
/**
 * Solo per il banco di prova differenziale (tests/woo-differential): comandi sul negozio, gateway di prova
 * e cambio di versione del plugin WP Avacy. Inerte altrove: parte solo con avacy_test_woo_diff = 'on'.
 * Dati inventati, nessuna rete: l'archivio e' la mu-plugin di prova del repo.
 */
if ( get_option( 'avacy_test_woo_diff' ) !== 'on' ) {
	return;
}

function avacy_diff_json( $data ) {
	header( 'Content-Type: application/json' );
	echo wp_json_encode( $data );
	exit;
}

// Due gateway offline di prova: uno segna l'ordine fallito, uno passa da una «pagina di pagamento esterna».
add_filter( 'woocommerce_payment_gateways', function ( $gateways ) {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		return $gateways;
	}
	if ( ! class_exists( 'Avacy_Diff_Failed_Gateway' ) ) {
		class Avacy_Diff_Failed_Gateway extends WC_Payment_Gateway {
			public function __construct() {
				$this->id = 'avacy_failed';
				$this->method_title = $this->title = 'Pagamento rifiutato dalla banca';
				$this->enabled = 'yes';
				$this->supports = [ 'products' ];
			}
			public function process_payment( $order_id ) {
				$order = wc_get_order( $order_id );
				$order->update_status( 'failed', 'Prova: pagamento rifiutato' );
				return [ 'result' => 'success', 'redirect' => $order->get_checkout_order_received_url() ];
			}
		}
		class Avacy_Diff_Redirect_Gateway extends WC_Payment_Gateway {
			public function __construct() {
				$this->id = 'avacy_redirect';
				$this->method_title = $this->title = 'Pagamento su pagina esterna';
				$this->enabled = 'yes';
				$this->supports = [ 'products' ];
			}
			public function process_payment( $order_id ) {
				$order = wc_get_order( $order_id );
				return [ 'result' => 'success', 'redirect' => home_url( '/avacy-diff/external-pay/?id=' . $order_id . '&key=' . $order->get_order_key() ) ];
			}
		}
	}
	$gateways[] = 'Avacy_Diff_Failed_Gateway';
	$gateways[] = 'Avacy_Diff_Redirect_Gateway';
	return $gateways;
} );

// Checkout a blocchi: una casella aggiuntiva (API dei campi aggiuntivi, WooCommerce 8.9 e successive).
add_action( 'woocommerce_init', function () {
	if ( get_option( 'avacy_diff_blocks_field' ) === 'on' && function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
		woocommerce_register_additional_checkout_field( [ 'id' => 'avacy-diff/newsletter', 'label' => 'Iscrivimi alla newsletter (blocchi)', 'location' => 'order', 'type' => 'checkbox' ] );
	}
} );

add_action( 'wp_loaded', function () {
	$uri = $_SERVER['REQUEST_URI'] ?? '';
	if ( strpos( $uri, '/avacy-diff/' ) === false ) {
		return;
	}
	$get = wp_unslash( $_GET );

	// la pagina di pagamento esterna: segna pagato e torna alla pagina di ringraziamento
	if ( strpos( $uri, '/avacy-diff/external-pay/' ) !== false ) {
		$order = wc_get_order( (int) ( $get['id'] ?? 0 ) );
		if ( ! $order || ! hash_equals( $order->get_order_key(), (string) ( $get['key'] ?? '' ) ) ) {
			wp_die( 'ordine sconosciuto' );
		}
		if ( ( $get['pay'] ?? '' ) === '1' ) {
			$order->payment_complete();
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}
		echo '<!doctype html><title>Banca di prova</title><a id="avacy-pay" href="' . esc_url( add_query_arg( 'pay', '1' ) ) . '">Paga</a>';
		exit;
	}

	// la versione del plugin attiva: main = cartella avacy, alt = cartella avacy-alt. Tornare a una versione
	// vecchia cancella la data di attivazione: come un sito che la versione nuova non l'ha mai avuta.
	if ( strpos( $uri, '/avacy-diff/switch/' ) !== false ) {
		$to = ( $get['to'] ?? '' ) === 'alt' ? 'avacy-alt/avacy.php' : 'avacy/avacy.php';
		$active = array_values( array_diff( (array) get_option( 'active_plugins', [] ), [ 'avacy/avacy.php', 'avacy-alt/avacy.php' ] ) );
		$active[] = $to;
		update_option( 'active_plugins', $active );
		if ( ! empty( $get['forget_since'] ) ) {
			delete_option( 'avacy_wc_fallback_since' );
		}
		avacy_diff_json( [ 'active' => $active ] );
	}

	// plugin di terze parti accesi o spenti, con i loro agganci di attivazione
	if ( strpos( $uri, '/avacy-diff/plugins/' ) !== false ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! empty( $get['off'] ) ) {
			deactivate_plugins( explode( ',', $get['off'] ), true );
		}
		$errors = [];
		foreach ( array_filter( explode( ',', (string) ( $get['on'] ?? '' ) ) ) as $plugin ) {
			$result = activate_plugin( $plugin, '', false, true );
			if ( is_wp_error( $result ) ) {
				$errors[ $plugin ] = $result->get_error_message();
			}
		}
		avacy_diff_json( [ 'active' => get_option( 'active_plugins' ), 'errors' => $errors ] );
	}

	// opzioni del banco (solo con il prefisso avacy_diff_ o di plugin di terze parti scelti qui)
	if ( strpos( $uri, '/avacy-diff/set/' ) !== false ) {
		$allowed = '/^(avacy_diff_[a-z_]+|mc4wp_integrations|woocommerce_(bacs|cheque|cod)_settings|_fc_[a-z_]+|fc_[a-z_]+)$/';
		foreach ( (array) json_decode( (string) file_get_contents( 'php://input' ), true ) as $k => $v ) {
			if ( preg_match( $allowed, $k ) ) {
				$v === null ? delete_option( $k ) : update_option( $k, $v );
			}
		}
		avacy_diff_json( [ 'ok' => true ] );
	}

	// esegue la coda di Action Scheduler come farebbe il cron (riserva e nuovi tentativi)
	if ( strpos( $uri, '/avacy-diff/queue/' ) !== false ) {
		$done = 0;
		if ( class_exists( 'ActionScheduler_QueueRunner' ) ) {
			$done = ActionScheduler_QueueRunner::instance()->run( 'Avacy bench' );
		}
		avacy_diff_json( [ 'done' => $done ] );
	}

	// un ordine creato dall'amministratore dal pannello (senza gli agganci del checkout)
	if ( strpos( $uri, '/avacy-diff/admin-order/' ) !== false ) {
		$order = wc_create_order( [ 'status' => 'pending', 'created_via' => 'admin' ] );
		$order->add_product( wc_get_product( (int) get_option( 'avacy_test_woo_product' ) ), 1 );
		$order->set_address( [ 'first_name' => 'Anna', 'last_name' => 'Verdi', 'address_1' => 'Via Finta 3', 'postcode' => '00100', 'city' => 'Roma', 'state' => 'RM', 'country' => 'IT', 'email' => 'anna.admin@example.test' ], 'billing' );
		$order->set_created_via( 'admin' );
		$order->calculate_totals();
		if ( ( $get['status'] ?? '' ) === 'processing' ) {
			$order->set_status( 'processing' );
		}
		$order->save();
		avacy_diff_json( [ 'id' => $order->get_id(), 'pay_url' => $order->get_checkout_payment_url(), 'received_url' => $order->get_checkout_order_received_url() ] );
	}

	// un ordine creato da codice (wc_create_order), gia' pagato. via: il canale scritto dal codice (senza: vuoto),
	// tenuto com'e' (maiuscole comprese) per provare che conta solo il valore esatto scritto da WooCommerce
	if ( strpos( $uri, '/avacy-diff/code-order/' ) !== false ) {
		$order = wc_create_order( [ 'status' => 'pending' ] );
		if ( isset( $get['via'] ) && preg_match( '/^[A-Za-z_-]{1,20}$/', (string) $get['via'] ) ) {
			$order->set_created_via( (string) $get['via'] );
		}
		$order->add_product( wc_get_product( (int) get_option( 'avacy_test_woo_product' ) ), 1 );
		$order->set_address( [ 'first_name' => 'Bruno', 'last_name' => 'Inventato', 'address_1' => 'Via Finta 5', 'postcode' => '00100', 'city' => 'Roma', 'state' => 'RM', 'country' => 'IT', 'email' => 'bruno.codice@example.test' ], 'billing' );
		$order->calculate_totals();
		$order->set_status( 'processing' );
		$order->save();
		avacy_diff_json( [ 'id' => $order->get_id(), 'created_via' => $order->get_created_via(), 'received_url' => $order->get_checkout_order_received_url() ] );
	}

	// un ordine dalla REST API vera di WooCommerce (POST /wc/v3/orders, come un'app o un negozio headless), gia' pagato.
	// via: il canale passato dall'app (WooCommerce 9.x e successive lo accettano; senza, WooCommerce scrive rest-api)
	if ( strpos( $uri, '/avacy-diff/rest-order/' ) !== false ) {
		$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
		wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$params = [
			'payment_method' => 'cod',
			'set_paid' => true,
			'billing' => [ 'first_name' => 'Carla', 'last_name' => 'Inventata', 'address_1' => 'Via Finta 9', 'postcode' => '00100', 'city' => 'Roma', 'state' => 'RM', 'country' => 'IT', 'email' => 'carla.rest@example.test' ],
			'line_items' => [ [ 'product_id' => (int) get_option( 'avacy_test_woo_product' ), 'quantity' => 1 ] ],
		];
		if ( ! empty( $get['via'] ) ) {
			$params['created_via'] = sanitize_key( $get['via'] );
		}
		$request->set_body_params( $params );
		$response = rest_do_request( $request );
		wp_set_current_user( 0 );
		$data = $response->get_data();
		$order = wc_get_order( (int) ( $data['id'] ?? 0 ) );
		if ( ! $order ) {
			avacy_diff_json( [ 'error' => 'REST API', 'status' => $response->get_status(), 'data' => $data ] );
		}
		avacy_diff_json( [ 'id' => $order->get_id(), 'created_via' => $order->get_created_via(), 'received_url' => $order->get_checkout_order_received_url() ] );
	}

	// un ordine piu' vecchio: data di creazione spostata indietro
	if ( strpos( $uri, '/avacy-diff/age/' ) !== false ) {
		$order = wc_get_order( (int) ( $get['id'] ?? 0 ) );
		$order->set_date_created( time() - 3600 * (int) ( $get['hours'] ?? 0 ) );
		$order->save();
		avacy_diff_json( [ 'created' => $order->get_date_created()->getTimestamp() ] );
	}

	// lo stato di un ordine: canale, stato, meta del plugin, note
	if ( strpos( $uri, '/avacy-diff/order/' ) !== false ) {
		$id = (int) ( $get['id'] ?? 0 );
		if ( ! $id ) {
			$orders = wc_get_orders( [ 'limit' => 1, 'orderby' => 'id', 'order' => 'DESC' ] );
			$id = $orders ? $orders[0]->get_id() : 0;
		}
		$order = wc_get_order( $id );
		if ( ! $order ) {
			avacy_diff_json( [ 'id' => 0 ] );
		}
		$meta = [];
		foreach ( $order->get_meta_data() as $m ) {
			if ( strpos( $m->key, '_avacy' ) === 0 ) {
				$meta[ $m->key ] = $m->value;
			}
		}
		avacy_diff_json( [
			'id' => $id,
			'status' => $order->get_status(),
			'created_via' => $order->get_created_via(),
			'created_gmt' => $order->get_date_created() ? gmdate( 'Y-m-d\TH:i:s\Z', $order->get_date_created()->getTimestamp() ) : null,
			'received_url' => $order->get_checkout_order_received_url(),
			'pay_url' => $order->get_checkout_payment_url(),
			'meta' => (object) $meta,
			'notes' => array_map( function ( $n ) { return $n->content; }, wc_get_order_notes( [ 'order_id' => $id ] ) ),
			'since' => get_option( 'avacy_wc_fallback_since', null ),
			'wc' => defined( 'WC_VERSION' ) ? WC_VERSION : null,
			'wp' => get_bloginfo( 'version' ),
			'php' => PHP_VERSION,
			'plugins' => get_option( 'active_plugins' ),
		] );
	}

	// Checkout Field Editor (ThemeHigh): una casella di marketing aggiunta come dal suo pannello
	if ( strpos( $uri, '/avacy-diff/setup-cfe/' ) !== false && class_exists( 'THWCFD_Utils' ) ) {
		$billing = THWCFD_Utils::get_fields( 'billing' );
		$billing['billing_marketing_cfe'] = [ 'type' => 'checkbox', 'name' => 'billing_marketing_cfe', 'label' => 'Voglio ricevere offerte (CFE)', 'required' => 0, 'priority' => 119, 'default' => '', 'custom' => 1, 'enabled' => 1, 'show_in_email' => 1, 'show_in_order' => 1, 'class' => [ 'form-row-wide' ], 'label_class' => [], 'validate' => [] ];
		THWCFD_Utils::update_fields( 'billing', $billing );
		avacy_diff_json( [ 'ok' => true ] );
	}

	// CartFlows: un flusso con il solo passo di checkout (layout predefinito o instant)
	if ( strpos( $uri, '/avacy-diff/setup-cartflows/' ) !== false && defined( 'CARTFLOWS_STEP_POST_TYPE' ) ) {
		$pid = (int) get_option( 'avacy_test_woo_product' );
		$flow = wp_insert_post( [ 'post_type' => CARTFLOWS_FLOW_POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Flusso di prova' ] );
		$step = wp_insert_post( [ 'post_type' => CARTFLOWS_STEP_POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Checkout di prova', 'post_name' => 'checkout-prova-' . $flow, 'post_content' => '[cartflows_checkout]' ] );
		update_post_meta( $step, 'wcf-flow-id', $flow );
		update_post_meta( $step, 'wcf-step-type', 'checkout' );
		update_post_meta( $step, 'wcf-checkout-products', [ [ 'product' => $pid, 'quantity' => 1, 'discount_type' => '', 'discount_value' => '', 'unique_id' => 'd1', 'add_to_cart' => 'yes' ] ] );
		if ( ! empty( $get['layout'] ) ) {
			update_post_meta( $step, 'wcf-checkout-layout', sanitize_key( $get['layout'] ) );
		}
		update_post_meta( $flow, 'wcf-steps', [ [ 'id' => $step, 'title' => 'Checkout di prova', 'type' => 'checkout' ] ] );
		if ( taxonomy_exists( 'cartflows_step_type' ) ) {
			wp_set_object_terms( $step, 'checkout', 'cartflows_step_type' );
		}
		if ( taxonomy_exists( 'cartflows_step_flow' ) ) {
			wp_set_object_terms( $step, 'flow-' . $flow, 'cartflows_step_flow' );
		}
		flush_rewrite_rules();
		avacy_diff_json( [ 'flow' => $flow, 'step' => $step, 'url' => get_permalink( $step ) ] );
	}

	avacy_diff_json( [ 'error' => 'comando sconosciuto' ] );
}, 5 );
