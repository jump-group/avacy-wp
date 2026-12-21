<?php
/**
 * Solo per i Playground dei test: niente view transition di WordPress (admin dalla 7.1, front-end col tema
 * predefinito della 7.2). Col Chromium headless di Playwright 1.61 una navigazione da clic con la transizione
 * ferma il disegno della pagina: requestAnimationFrame non scatta più e i clic restano in attesa.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_enqueue_scripts', function () {
	wp_dequeue_style( 'wp-view-transitions-admin' );
}, PHP_INT_MAX );

// Il tema la dichiara nel suo stile inline, stampato prima in wp_head: questa regola, successiva, la spegne.
add_action( 'wp_head', function () {
	echo "<style id=\"avacy-test-no-view-transitions\">@view-transition{navigation:none}</style>\n";
}, PHP_INT_MAX );
