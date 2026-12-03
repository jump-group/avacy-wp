<?php
// Form di prova per le integrazioni oltre a CF7 (spec saas-integrations). Lo esegue il blueprint, una volta.
kses_remove_filters();

function avacy_saas_local_page( $slug, $content ) {
	wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $slug, 'post_name' => $slug, 'post_content' => $content ] );
}

// HTML Forms: email, nome, newsletter; OPTIN ha un campo nascosto a 0 prima della casella con lo stesso nome
$hf = wp_insert_post( [ 'post_type' => 'html-form', 'post_status' => 'publish', 'post_title' => 'hf-saas', 'post_name' => 'hf-saas',
	'post_content' => '<p><input type="email" name="EMAIL" required></p><p><input type="text" name="NOME"></p>'
		. '<p><label><input type="checkbox" name="NEWS" value="1"> Newsletter</label></p>'
		. '<input type="hidden" name="OPTIN" value="0"><p><label><input type="checkbox" name="OPTIN" value="1"> Offerte</label></p>'
		. '<p><input type="submit" value="Send"></p>' ] );
avacy_saas_local_page( 'hf-saas', '[hf_form id="' . $hf . '"]' );

// WPForms Lite: email, nome, casella newsletter facoltativa (id 3), gdpr-checkbox obbligatoria (id 4); invio non AJAX, niente mail
update_option( 'wpforms_settings', [ 'gdpr' => '1' ] );
$wpf = wp_insert_post( [ 'post_type' => 'wpforms', 'post_status' => 'publish', 'post_title' => 'wpf-saas', 'post_name' => 'wpf-saas', 'post_content' => '{}' ] );
$data = [
	'id' => (string) $wpf,
	'field_id' => 5,
	'fields' => [
		'1' => [ 'id' => '1', 'type' => 'email', 'label' => 'Email', 'required' => '1', 'size' => 'medium' ],
		'2' => [ 'id' => '2', 'type' => 'text', 'label' => 'Nome', 'required' => '0', 'size' => 'medium' ],
		'3' => [ 'id' => '3', 'type' => 'checkbox', 'label' => 'Newsletter', 'required' => '0', 'choices' => [ '1' => [ 'label' => 'Voglio la newsletter', 'value' => '', 'image' => '' ] ] ],
		'4' => [ 'id' => '4', 'type' => 'gdpr-checkbox', 'label' => 'Privacy', 'required' => '1', 'choices' => [ '1' => [ 'label' => 'Accetto la privacy', 'value' => '', 'image' => '' ] ] ],
	],
	'settings' => [ 'form_title' => 'wpf-saas', 'submit_text' => 'Invia', 'ajax_submit' => '0', 'notification_enable' => '0',
		'confirmations' => [ '1' => [ 'type' => 'message', 'message' => 'Grazie', 'message_scroll' => '1' ] ] ],
];
wp_update_post( [ 'ID' => $wpf, 'post_content' => wp_slash( wp_json_encode( $data ) ) ] );
avacy_saas_local_page( 'wpf-saas', '[wpforms id="' . $wpf . '"]' );
// niente procedura guidata di WPForms al primo accesso a wp-admin
update_option( 'wpforms_setup_wizard_disabled', 1 );
delete_transient( 'wpforms_activation_redirect' );
delete_transient( 'wpforms_just_activated' );
update_option( 'wpforms_activation_redirect', true );

// Avada (simulata): il form esiste come post fusion_form, l'invio lo fa la mu-plugin con l'hook vero
register_post_type( 'fusion_form' );
wp_insert_post( [ 'post_type' => 'fusion_form', 'post_status' => 'publish', 'post_title' => 'avada-saas', 'post_name' => 'avada-saas',
	'post_content' => '[fusion_form_text label="Nome" name="your_name" /][fusion_form_email label="Email" name="your_email" required="yes" /][fusion_form_checkbox label="Newsletter" name="newsletter" /][fusion_form_consent label="Privacy" name="privacy" /][fusion_form_submit /]' ] );

// WooCommerce: negozio minimo, checkout classico, pagamento alla consegna, termini attivi
$product = new WC_Product_Simple();
$product->set_name( 'Prodotto di prova' );
$product->set_regular_price( '10' );
$product->set_status( 'publish' );
update_option( 'avacy_saas_local_woo_product', $product->save() );
update_option( 'woocommerce_cod_settings', [ 'enabled' => 'yes', 'title' => 'COD' ] );
update_option( 'woocommerce_default_country', 'IT' );
update_option( 'woocommerce_enable_guest_checkout', 'yes' );
update_option( 'woocommerce_coming_soon', 'no' );
update_option( 'woocommerce_store_pages_only', 'no' );
foreach ( [ 'checkout' => '[woocommerce_checkout]', 'cart' => '[woocommerce_cart]' ] as $page => $shortcode ) {
	if ( wc_get_page_id( $page ) > 0 ) {
		wp_update_post( [ 'ID' => wc_get_page_id( $page ), 'post_content' => $shortcode ] );
	}
}
update_option( 'woocommerce_terms_page_id', wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Termini', 'post_name' => 'termini', 'post_content' => 'Termini' ] ) );
// niente procedura guidata di WooCommerce al primo accesso a wp-admin
delete_transient( '_wc_activation_redirect' );

// ultimo passo: la mu-plugin dichiara pronto il sito quando c'e' questa pagina
avacy_saas_local_page( 'avacy-saas-local-ready', '' );
