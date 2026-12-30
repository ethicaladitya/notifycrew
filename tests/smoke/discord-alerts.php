<?php
// Run against a disposable WordPress with NotifyCrew active (it replaces the saved Slack and Discord webhooks):
//   wp eval-file tests/smoke/discord-alerts.php
// Smoke test for 1.4.0 step 1c: site alerts go to Slack, Discord or both; Slack mrkdwn becomes Discord markdown;
// an update counts as announced when either destination got it, and a failure on one is shown per destination;
// "@everyone" in an alert never pings; the Settings page Discord section saves, refuses, removes and tests the
// webhook without ever printing it. No request leaves the sandbox (pre_http_request).
use Aditya\NotifyCrew\Admin\Pages\Settings_Page;
use Aditya\NotifyCrew\Services\{Discord_Service, Slack_Service, Site_Alerts_Service};

$fail  = 0;
$check = function ( $label, $ok, $got = '' ) use ( &$fail ) {
	echo ( $ok ? '  ok   ' : '  FAIL ' ) . $label . ( $ok || '' === $got ? '' : " ($got)" ) . "\n";
	$fail += $ok ? 0 : 1;
};
wp_set_current_user( 1 );
$old_opts    = get_option( 'ncrw_options', array() );
$old_plugins = get_site_transient( 'update_plugins' );
$valid       = 'https://discord.com/api/webhooks/123456789012345678/AbC-def_123';
$discord     = Discord_Service::get_instance();
Slack_Service::get_instance()->save_mode( 'webhook' );
Slack_Service::get_instance()->save_webhook( 'https://hooks.slack.com/services/T000/B000/XXXX' );
$discord->save_webhook( $valid );
delete_option( Site_Alerts_Service::NOTIFIED_OPTION );
delete_option( Site_Alerts_Service::LAST_ERROR_OPTION );

// Fake Slack and Discord: per-service status codes, every request recorded.
$requests = array();
$codes    = array( 'slack' => 200, 'discord' => 204 );
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$requests, &$codes ) {
	$service    = false !== strpos( $url, 'hooks.slack.com' ) ? 'slack' : ( false !== strpos( $url, 'discord.com' ) ? 'discord' : '' );
	if ( '' === $service ) {
		return $pre;
	}
	$requests[] = array( 'service' => $service, 'body' => json_decode( (string) $args['body'], true ) );
	$code       = $codes[ $service ];
	$body       = 'slack' === $service ? ( 200 === $code ? 'ok' : 'invalid_token' ) : ( 204 === $code ? '' : '{"message":"Server error"}' );
	return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array() );
}, 10, 3 );
$count = function ( $service ) use ( &$requests ) {
	return count( array_filter( $requests, function ( $r ) use ( $service ) { return $service === $r['service']; } ) );
};
$last_discord = function () use ( &$requests ) {
	foreach ( array_reverse( $requests ) as $r ) {
		if ( 'discord' === $r['service'] ) {
			return $r['body'];
		}
	}
	return array();
};
$set = function ( array $opts ) use ( $old_opts ) {
	update_option( 'ncrw_options', array_merge( (array) $old_opts, $opts ) );
};
$alerts = Site_Alerts_Service::get_instance();

// Converter.
$md = Site_Alerts_Service::to_discord( "*Title &amp; more*\n• A &lt;b&gt; 2*3*4\n<https://example.test/a?x=1&amp;y=2|Open Dashboard &gt; Updates>\n<https://example.test/b>" );
$check( 'bold converted', 0 === strpos( $md, '**Title & more**' ), $md );
$check( 'entities decoded', false !== strpos( $md, 'A <b> 2*3*4' ), $md );
$check( 'labelled link converted', false !== strpos( $md, '[Open Dashboard > Updates](https://example.test/a?x=1&y=2)' ), $md );
$check( 'bare link converted', false !== strpos( $md, "\nhttps://example.test/b" ) && false === strpos( $md, '<https' ), $md );

// Default (no setting): Slack only, as before.
$set( array( 'alerts_destination' => null ) );
$requests = array();
$alerts->send_test();
$check( 'default destination: Slack only', 1 === $count( 'slack' ) && 0 === $count( 'discord' ), wp_json_encode( $requests ) );

// Discord only.
$set( array( 'alerts_destination' => 'discord' ) );
$requests = array();
$check( 'Discord test alert succeeds', true === $alerts->send_test() );
$body  = $last_discord();
$embed = $body['embeds'][0] ?? array();
$check( 'Discord only: no Slack request', 0 === $count( 'slack' ) && 1 === $count( 'discord' ) );
$check( 'embed title has no Slack emoji code', isset( $embed['title'] ) && 0 === strpos( $embed['title'], 'Test alert from' ), $embed['title'] ?? '' );
$check( 'embed text in Discord markdown', false !== strpos( $embed['description'] ?? '', '**Test alert from' ), $embed['description'] ?? '' );

// Both, with an update whose name says "@everyone": announced once, nobody pinged.
$fake               = new stdClass();
$fake->response     = array( 'hello.php' => (object) array( 'slug' => 'hello-dolly', 'new_version' => '9.9.9', 'package' => '' ) );
$fake->checked      = array();
$fake->last_checked = time();
set_site_transient( 'update_plugins', $fake );
wp_clear_scheduled_hook( Site_Alerts_Service::CHECK_HOOK );
$set( array( 'alerts_destination' => 'both', 'alerts_updates' => 1 ) );
// get_plugins() reads this cache first: rename the plugin for this request only.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$installed                      = get_plugins();
$installed['hello.php']         = array_merge( $installed['hello.php'] ?? array( 'Version' => '1.0' ), array( 'Name' => 'Hello @everyone' ) );
wp_cache_set( 'plugins', array( '' => $installed ), 'plugins' );
$requests = array();
$alerts->check_updates();
$body = $last_discord();
$check( 'both: one Slack and one Discord request', 1 === $count( 'slack' ) && 1 === $count( 'discord' ), wp_json_encode( array_column( $requests, 'service' ) ) );
$check( 'Discord update alert has the version and a markdown link', false !== strpos( $body['embeds'][0]['description'] ?? '', '9.9.9' ) && false !== strpos( $body['embeds'][0]['description'] ?? '', '](' ), $body['embeds'][0]['description'] ?? '' );
$check( '"@everyone" in an alert pings nobody', array() === ( $body['allowed_mentions']['parse'] ?? null ) && '' === ( $body['content'] ?? null ), wp_json_encode( $body['allowed_mentions'] ?? null ) );

// Partial failure: Discord down, Slack fine -> announced, error shown for Discord only, not sent again.
$fake->response['hello.php']->new_version = '10.0.0';
set_site_transient( 'update_plugins', $fake );
wp_clear_scheduled_hook( Site_Alerts_Service::CHECK_HOOK );
$codes['discord'] = 500;
$requests         = array();
$alerts->check_updates();
$last = get_option( Site_Alerts_Service::LAST_ERROR_OPTION );
$check( 'partial failure recorded for Discord', is_array( $last ) && 0 === strpos( $last['message'], 'Discord: ' ) && false === strpos( $last['message'], 'Slack:' ), wp_json_encode( $last ) );
$notified = (array) get_option( Site_Alerts_Service::NOTIFIED_OPTION, array() );
$check( 'partial failure still counts as announced', in_array( 'plugin:hello.php:10.0.0', $notified, true ), wp_json_encode( $notified ) );
$requests = array();
$alerts->check_updates();
$check( 'announced version not sent again', 0 === count( $requests ), count( $requests ) );

// Mirror case: Slack down, Discord fine -> still announced.
$fake->response['hello.php']->new_version = '10.5.0';
set_site_transient( 'update_plugins', $fake );
wp_clear_scheduled_hook( Site_Alerts_Service::CHECK_HOOK );
$codes = array( 'slack' => 403, 'discord' => 204 );
$alerts->check_updates();
$last     = get_option( Site_Alerts_Service::LAST_ERROR_OPTION );
$notified = (array) get_option( Site_Alerts_Service::NOTIFIED_OPTION, array() );
$check( 'Slack down, Discord fine: announced', in_array( 'plugin:hello.php:10.5.0', $notified, true ), wp_json_encode( $notified ) );
$check( 'Slack down, Discord fine: error shown for Slack only', is_array( $last ) && 0 === strpos( $last['message'], 'Slack: ' ) && false === strpos( $last['message'], 'Discord:' ), wp_json_encode( $last ) );
$codes = array( 'slack' => 200, 'discord' => 500 );

// Both down -> not announced, both errors shown, retried next time.
$fake->response['hello.php']->new_version = '11.0.0';
set_site_transient( 'update_plugins', $fake );
wp_clear_scheduled_hook( Site_Alerts_Service::CHECK_HOOK );
$codes['slack'] = 403;
$alerts->check_updates();
$last     = get_option( Site_Alerts_Service::LAST_ERROR_OPTION );
$notified = (array) get_option( Site_Alerts_Service::NOTIFIED_OPTION, array() );
$check( 'both failed: both errors shown', is_array( $last ) && false !== strpos( $last['message'], 'Slack: ' ) && false !== strpos( $last['message'], 'Discord: ' ), wp_json_encode( $last ) );
$check( 'both failed: not announced', ! in_array( 'plugin:hello.php:11.0.0', $notified, true ) );
$codes    = array( 'slack' => 200, 'discord' => 204 );
$requests = array();
$alerts->check_updates();
$check( 'retried and announced once both are back', 2 === count( $requests ) && false === get_option( Site_Alerts_Service::LAST_ERROR_OPTION, false ), count( $requests ) );
wp_cache_delete( 'plugins', 'plugins' );

// Settings: the destination is sanitized.
$page = Settings_Page::get_instance();
$out  = $page->sanitize_options( array( 'alerts_destination' => 'telegram' ) );
$check( 'unknown destination falls back to Slack', 'slack' === $out['alerts_destination'] );
$out = $page->sanitize_options( array( 'alerts_destination' => 'both' ) );
$check( 'both kept', 'both' === $out['alerts_destination'] );

// Settings handlers: stop at the redirect instead of exiting.
$redirect = '';
remove_all_filters( 'wp_redirect' ); // WP-CLI's own handler only prints a warning.
add_filter( 'wp_redirect', function ( $location ) use ( &$redirect ) {
	$redirect = $location;
	throw new RuntimeException( 'redirect' );
} );
$post = function ( $handler, array $fields, $action, $nonce_field ) use ( $page, &$redirect ) {
	$redirect                = '';
	$_POST                   = wp_slash( $fields );
	$_REQUEST                = $_POST;
	$_REQUEST[ $nonce_field ] = wp_create_nonce( $action );
	try {
		$page->$handler();
	} catch ( RuntimeException $e ) {
		unset( $e );
	}
	$_POST    = array();
	$_REQUEST = array();
	wp_parse_str( (string) wp_parse_url( $redirect, PHP_URL_QUERY ), $q );
	return $q['ncrw_discord'] ?? '';
};
$check( 'save: a Slack URL is refused', 'invalid' === $post( 'handle_discord_save', array( 'ncrw_discord_webhook' => 'https://hooks.slack.com/services/T/B/X' ), 'ncrw_save_discord', 'ncrw_discord_nonce' ) && $valid === $discord->get_webhook() );
$check( 'save: empty keeps the saved webhook', 'kept' === $post( 'handle_discord_save', array( 'ncrw_discord_webhook' => '' ), 'ncrw_save_discord', 'ncrw_discord_nonce' ) && $valid === $discord->get_webhook() );
$other = 'https://discord.com/api/webhooks/987654321098765432/Other_Token-1';
$check( 'save: a new webhook replaces it', 'saved' === $post( 'handle_discord_save', array( 'ncrw_discord_webhook' => $other ), 'ncrw_save_discord', 'ncrw_discord_nonce' ) && $other === $discord->get_webhook() );
$check( 'stored encrypted', false === strpos( (string) get_option( Discord_Service::WEBHOOK_OPTION ), 'discord.com' ) );
$codes['discord'] = 404;
$check( 'test: failure reported with Discord\'s reason', 'failed' === $post( 'handle_discord_test', array(), 'ncrw_test_discord', 'ncrw_test_discord_nonce' ) && false !== strpos( (string) get_option( Discord_Service::TEST_ERROR_OPTION ), 'no longer exists' ) );
$codes['discord'] = 204;
$check( 'test: success clears the error', 'sent' === $post( 'handle_discord_test', array(), 'ncrw_test_discord', 'ncrw_test_discord_nonce' ) && false === get_option( Discord_Service::TEST_ERROR_OPTION, false ) );
$check( 'redirect lands on the Discord section', false !== strpos( $redirect, '#ncrw-discord' ), $redirect );

// Settings page: the Discord section renders, the webhook never appears, the result notice shows.
set_current_screen( 'dashboard' );
$page->register_settings(); // admin_init doesn't run under WP-CLI.
$_GET['ncrw_discord'] = 'saved';
ob_start();
$page->render();
$html = (string) ob_get_clean();
unset( $_GET['ncrw_discord'] );
$check( 'Discord section rendered', false !== strpos( $html, 'id="ncrw-discord"' ) && false !== strpos( $html, 'name="ncrw_discord_webhook"' ) );
$check( 'test button and remove box shown when a webhook is saved', false !== strpos( $html, 'value="ncrw_test_discord"' ) && false !== strpos( $html, 'name="ncrw_discord_remove"' ) );
$check( 'saved webhook never printed', false === strpos( $html, 'Other_Token-1' ) && false === strpos( $html, '987654321098765432' ) );
$check( 'alert destination field rendered', false !== strpos( $html, 'id="ncrw_alerts_destination"' ) );
$check( 'saved notice shown', false !== strpos( $html, 'Discord webhook saved.' ) );

$check( 'save: remove deletes it', 'removed' === $post( 'handle_discord_save', array( 'ncrw_discord_remove' => '1', 'ncrw_discord_webhook' => '' ), 'ncrw_save_discord', 'ncrw_discord_nonce' ) && ! $discord->has_webhook() );

update_option( 'ncrw_options', $old_opts );
set_site_transient( 'update_plugins', $old_plugins );
delete_option( Site_Alerts_Service::NOTIFIED_OPTION );
delete_option( Site_Alerts_Service::LAST_ERROR_OPTION );
wp_clear_scheduled_hook( Site_Alerts_Service::CHECK_HOOK );
exit( $fail ? 1 : 0 );
