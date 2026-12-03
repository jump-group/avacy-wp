<?php
/**
 * Solo per i test Playwright: una casella di consenso facoltativa nel checkout, come la aggiunge un tema o un
 * plugin, e l'id del prodotto di prova. Inerte su ogni altro blueprint: parte solo se avacy_test_woo_enabled e' 'on'.
 */
if ( get_option( 'avacy_test_woo_enabled' ) !== 'on' ) {
	return;
}
add_filter( 'woocommerce_checkout_fields', function ( $fields ) {
	$fields['billing']['billing_privacy'] = [ 'type' => 'checkbox', 'label' => 'Accetto la privacy (facoltativo)', 'required' => false, 'class' => [ 'form-row-wide' ], 'priority' => 999 ];
	return $fields;
} );
// Caselle nei gruppi che si aprono solo a richiesta (spedizione, account): solo se la prova le attiva con ?set=hidden.
if ( get_option( 'avacy_test_woo_hidden_boxes' ) === 'on' ) {
	add_filter( 'woocommerce_checkout_fields', function ( $fields ) {
		$fields['shipping']['shipping_privacy'] = [ 'type' => 'checkbox', 'label' => 'Spedizione: accetto (facoltativo)', 'required' => false, 'class' => [ 'form-row-wide' ], 'priority' => 999 ];
		$fields['account']['account_privacy'] = [ 'type' => 'checkbox', 'label' => 'Account: accetto (facoltativo)', 'required' => false, 'class' => [ 'form-row-wide' ], 'priority' => 999 ];
		return $fields;
	} );
	// registrazione facoltativa al checkout, con la password generata
	add_filter( 'pre_option_woocommerce_enable_signup_and_login_from_checkout', function () { return 'yes'; } );
	add_filter( 'pre_option_woocommerce_registration_generate_password', function () { return 'yes'; } );
}
// Il playground collega ogni richiesta come amministratore: chi porta il cookie avacy_test_guest e' un ospite.
add_filter( 'determine_current_user', function ( $user_id ) {
	return isset( $_COOKIE['avacy_test_guest'] ) ? 0 : $user_id;
}, 100 );
// Il link «paga l'ordine» si apre da ospite senza la verifica dell'email.
add_filter( 'woocommerce_order_email_verification_required', '__return_false' );

add_action( 'init', function () {
	if ( strpos( $_SERVER['REQUEST_URI'] ?? '', '/avacy-test-woo-info/' ) === false ) {
		return;
	}
	header( 'Content-Type: application/json' );
	echo wp_json_encode( [ 'product' => (int) get_option( 'avacy_test_woo_product' ) ] );
	exit;
}, 0 );

// Un metodo di pagamento che rifiuta sempre, senza svuotare il carrello: l'ordine resta in sessione e il cliente riprova.
add_filter( 'woocommerce_payment_gateways', function ( $gateways ) {
	if ( ! class_exists( 'Avacy_Test_Failing_Gateway' ) && class_exists( 'WC_Payment_Gateway' ) ) {
		class Avacy_Test_Failing_Gateway extends WC_Payment_Gateway {
			public function __construct() {
				$this->id = 'avacy_fail';
				$this->method_title = 'Pagamento che fallisce';
				$this->title = 'Pagamento che fallisce';
				$this->enabled = 'yes';
			}
			public function process_payment( $order_id ) {
				wc_add_notice( 'Pagamento di prova rifiutato', 'error' );
				return [ 'result' => 'failure' ];
			}
		}
	}
	if ( class_exists( 'Avacy_Test_Failing_Gateway' ) ) {
		$gateways[] = 'Avacy_Test_Failing_Gateway';
	}
	return $gateways;
} );

// Un pagamento rapido simulato: un'azione wc-ajax propria che fa passare il modulo (nonce e termini validi)
// da process_checkout(), senza il canale del checkout classico.
add_action( 'wc_ajax_avacy_test_express', function () {
	WC()->checkout()->process_checkout();
	wp_send_json( [ 'result' => 'failure' ] );
} );

// Comandi del test sul negozio: ?set=reset|no_terms, ?run=retry. Risposta: l'ultimo ordine e la coda dei nuovi tentativi.
add_action( 'wp_loaded', function () {
	if ( strpos( $_SERVER['REQUEST_URI'] ?? '', '/avacy-test-woo-order/' ) === false ) {
		return;
	}
	$set = $_GET['set'] ?? '';
	// le caselle nei gruppi nascosti si attivano solo con ?set=hidden, ogni altro ?set le spegne
	if ( $set !== '' ) {
		update_option( 'avacy_test_woo_hidden_boxes', $set === 'hidden' ? 'on' : 'off' );
	}
	// con le caselle nascoste serve una zona di spedizione, senza la quale WooCommerce non chiede l'indirizzo di spedizione
	$zone_id = (int) get_option( 'avacy_test_woo_zone' );
	if ( $set === 'hidden' && ! $zone_id ) {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'Prova' );
		$zone->add_location( 'IT', 'country' );
		$zone->save();
		$zone->add_shipping_method( 'flat_rate' );
		update_option( 'avacy_test_woo_zone', $zone->get_id() );
	} elseif ( $set !== '' && $set !== 'hidden' && $zone_id ) {
		( new WC_Shipping_Zone( $zone_id ) )->delete();
		delete_option( 'avacy_test_woo_zone' );
	}
	if ( $set === 'hidden' ) {
		$set = 'reset';
	}
	if ( $set === 'reset' || $set === 'no_terms' ) {
		$page = get_page_by_path( 'termini' );
		if ( $set === 'no_terms' ) {
			delete_option( 'woocommerce_terms_page_id' );
		} elseif ( $page ) {
			update_option( 'woocommerce_terms_page_id', $page->ID );
		}
	}
	// ?run=admin_order: un ordine creato dall'amministratore, non pagato; risponde con il link «paga l'ordine»
	if ( ( $_GET['run'] ?? '' ) === 'admin_order' ) {
		// created_via «admin», come lo scrive WooCommerce per gli ordini creati dal pannello
		$new = wc_create_order( [ 'status' => 'pending', 'created_via' => 'admin' ] );
		$new->add_product( wc_get_product( (int) get_option( 'avacy_test_woo_product' ) ), 1 );
		$new->set_address( [ 'first_name' => 'Mario', 'last_name' => 'Rossi', 'address_1' => 'Via Roma 1', 'postcode' => '00100', 'city' => 'Roma', 'state' => 'RM', 'country' => 'IT', 'email' => 'mario@example.com', 'phone' => '3331234567' ], 'billing' );
		$new->calculate_totals();
		$new->save();
		// come uno strumento per gli ordini dal pannello che passa dagli agganci del checkout, fuori dal suo modulo
		do_action( 'woocommerce_checkout_create_order', $new, [] );
		$new->save();
		do_action( 'woocommerce_checkout_order_processed', $new->get_id(), [], $new );
		header( 'Content-Type: application/json' );
		echo wp_json_encode( [ 'id' => $new->get_id(), 'pay_url' => $new->get_checkout_payment_url() ] );
		exit;
	}
	$orders = wc_get_orders( [ 'limit' => 1, 'orderby' => 'id', 'order' => 'DESC' ] );
	$order = $orders ? $orders[0] : null;
	// i nomi degli agganci per esteso: il banco differenziale usa questo file anche con la 1.5.2, che non li ha
	if ( ( $_GET['run'] ?? '' ) === 'retry' && $order ) {
		$state = $order->get_meta( '_avacy_consent_send' );
		do_action( 'avacy_wc_consent_retry', $order->get_id(), $state['uuid'] ?? '' );
		$order = wc_get_order( $order->get_id() );
	}
	// ?run=fallback: l'invio della riserva messo in coda dalla pagina di ringraziamento, come dal cron
	if ( ( $_GET['run'] ?? '' ) === 'fallback' && $order ) {
		$fallback = $order->get_meta( '_avacy_consent_fallback' );
		do_action( 'avacy_wc_consent_fallback', $order->get_id(), $fallback['uuid'] ?? '' );
		$order = wc_get_order( $order->get_id() );
	}
	// solo i nuovi tentativi di questo ordine (clic e riserva): quelli di altri ordini restano in coda
	$queued = 0;
	$queued_fallback = 0;
	if ( $order && function_exists( 'as_get_scheduled_actions' ) ) {
		foreach ( [ 'avacy_wc_consent_retry', 'avacy_wc_consent_fallback' ] as $hook ) {
			foreach ( as_get_scheduled_actions( [ 'hook' => $hook, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 100 ] ) as $action ) {
				$args = $action->get_args();
				if ( (int) ( $args[0] ?? 0 ) === $order->get_id() ) {
					$hook === 'avacy_wc_consent_retry' ? $queued++ : $queued_fallback++;
				}
			}
		}
	}
	$send = $order ? $order->get_meta( '_avacy_consent_send' ) : null;
	$fallback = $order ? $order->get_meta( '_avacy_consent_fallback' ) : null;
	header( 'Content-Type: application/json' );
	echo wp_json_encode( [
		'id' => $order ? $order->get_id() : 0,
		'status' => $order ? $order->get_status() : '',
		'send' => is_array( $send ) ? [ 'status' => $send['status'], 'uuid' => $send['uuid'], 'attempt' => $send['attempt'], 'seq' => $send['seq'] ] : null,
		'sent' => $order ? is_array( $order->get_meta( '_avacy_consent_sent' ) ) : false,
		'fallback' => is_array( $fallback ) ? [ 'status' => $fallback['status'], 'uuid' => $fallback['uuid'], 'attempt' => $fallback['attempt'] ] : null,
		'queued' => $queued,
		'queued_fallback' => $queued_fallback,
		// le note dell'ordine (testo), per controllare la nota «consenso non registrato»
		'notes' => $order ? array_map( function ( $n ) { return $n->content; }, wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) ) : [],
		// tutti i meta dell'ordine, per controllare che non restino dati della persona
		'meta' => $order ? array_map( function ( $m ) { return [ 'key' => $m->key, 'value' => $m->value ]; }, $order->get_meta_data() ) : [],
	] );
	exit;
} );
