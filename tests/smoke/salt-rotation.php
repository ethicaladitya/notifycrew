<?php
// Run against a disposable WordPress with NotifyCrew active (it replaces the saved Slack credentials):
//   wp eval-file tests/smoke/salt-rotation.php
// Smoke test: when the site's security keys change, a saved webhook or bot token can't be decrypted. NotifyCrew must
// then say so (Settings badge, admin notice on its screens and the Dashboard, a clear send error) instead of showing
// "configured" while every message fails, never call Slack with an empty URL, and recover once it's saved again.
use Aditya\NotifyCrew\Admin\{Admin, Onboarding};
use Aditya\NotifyCrew\Services\Slack_Service;
require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

$fail  = 0;
$check = function ( $label, $ok, $got = '' ) use ( &$fail ) {
	echo ( $ok ? '  ok   ' : '  FAIL ' ) . $label . ( '' !== $got ? " ($got)" : '' ) . "\n";
	if ( ! $ok ) { $fail++; }
};
wp_set_current_user( 1 );
$slack = Slack_Service::get_instance();
$saved = array();
foreach ( array( Slack_Service::WEBHOOK_OPTION, Slack_Service::BOT_TOKEN_OPTION, 'ncrw_slack_channel' ) as $opt ) {
	$saved[ $opt ] = get_option( $opt, null );
}
$saved_mode = $slack->get_mode();

$http = 0;
add_filter( 'pre_http_request', function () use ( &$http ) {
	$http++;
	return array( 'headers' => array(), 'body' => 'ok', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
}, 10, 3 );

// A value encrypted with keys this site no longer has (what a salt rotation leaves behind).
$foreign = function ( $plain ) {
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	$key   = substr( hash( 'sha256', 'old-auth-key-' . wp_generate_password( 20, false ), true ), 0, SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $key ) );
};
$notice = function ( $screen ) {
	$GLOBALS['current_screen'] = WP_Screen::get( $screen );
	ob_start();
	Admin::get_instance()->maybe_show_unreadable_credential_notice();
	return ob_get_clean();
};

// Readable webhook: nothing to report.
$slack->save_mode( 'webhook' );
$slack->save_webhook( 'https://hooks.slack.com/services/T000/B000/smoketest' );
$check( 'readable webhook: has_webhook', $slack->has_webhook() );
$check( 'readable webhook: not flagged', '' === $slack->unreadable_credential() );
$check( 'readable webhook: no notice', '' === $notice( 'dashboard' ) );

// Keys changed: the stored webhook can't be read.
update_option( Slack_Service::WEBHOOK_OPTION, $foreign( 'https://hooks.slack.com/services/T000/B000/old' ), false );
$check( 'rotated webhook: has_webhook is false', ! $slack->has_webhook() );
$check( 'rotated webhook: flagged', 'webhook' === $slack->unreadable_credential() );
$check( 'rotated webhook: not "connected"', ! Onboarding::get_instance()->is_connected() );
$http0  = $http;
$result = $slack->send_message( 'smoke' );
$check( 'rotated webhook: send fails with a clear error', is_wp_error( $result ) && 'ncrw_credential_unreadable' === $result->get_error_code(), is_wp_error( $result ) ? $result->get_error_code() : 'no error' );
$check( 'rotated webhook: error says paste it again', is_wp_error( $result ) && false !== strpos( $result->get_error_message(), 'Paste the webhook URL again' ) );
$check( 'rotated webhook: Slack not called', $http0 === $http );
$check( 'rotated webhook: notice on the Dashboard', false !== strpos( $notice( 'dashboard' ), 'can no longer read the saved Slack webhook URL' ) );
$check( 'rotated webhook: notice on NotifyCrew screens', false !== strpos( $notice( 'toplevel_page_ncrw-reminders' ), 'ncrw-credential-notice' ) );
$check( 'rotated webhook: no notice on Posts', '' === $notice( 'edit-post' ) );
wp_set_current_user( 0 );
$check( 'rotated webhook: no notice for non-admins', '' === $notice( 'dashboard' ) );
wp_set_current_user( 1 );

// Garbage (not base64) is flagged the same way.
update_option( Slack_Service::WEBHOOK_OPTION, '%%%not-base64%%%', false );
$check( 'garbage webhook: flagged', 'webhook' === $slack->unreadable_credential() );

// Saving it again recovers.
$slack->save_webhook( 'https://hooks.slack.com/services/T000/B000/smoketest' );
$check( 'saved again: readable', $slack->has_webhook() && '' === $slack->unreadable_credential() );
$check( 'saved again: no notice', '' === $notice( 'dashboard' ) );
$check( 'saved again: sends', true === $slack->send_message( 'smoke' ) );

// Bot token mode.
$slack->save_mode( 'bot' );
update_option( 'ncrw_slack_channel', '#general', false );
update_option( Slack_Service::BOT_TOKEN_OPTION, $foreign( 'xoxb-old' ), false );
$check( 'rotated bot token: flagged', 'bot_token' === $slack->unreadable_credential() );
$check( 'rotated bot token: has_bot_token is false', ! $slack->has_bot_token() );
$http0  = $http;
$result = $slack->send_message( 'smoke' );
$check( 'rotated bot token: clear error', is_wp_error( $result ) && 'ncrw_credential_unreadable' === $result->get_error_code() && false !== strpos( $result->get_error_message(), 'bot token again' ) );
$check( 'rotated bot token: Slack not called', $http0 === $http );
// The webhook is readable, but the bot token is the credential in use: still flagged.
$check( 'bot mode ignores a readable webhook', 'bot_token' === $slack->unreadable_credential() );
// Nothing saved at all: "not configured", not "unreadable".
delete_option( Slack_Service::BOT_TOKEN_OPTION );
$check( 'no bot token saved: not flagged', '' === $slack->unreadable_credential() );
$result = $slack->send_message( 'smoke' );
$check( 'no bot token saved: not-configured error', is_wp_error( $result ) && 'no_bot_token' === $result->get_error_code() );

// Restore.
unset( $GLOBALS['current_screen'] );
foreach ( $saved as $opt => $val ) {
	null === $val ? delete_option( $opt ) : update_option( $opt, $val, false );
}
$slack->save_mode( $saved_mode );
echo $fail ? "FAIL: $fail check(s)\n" : "PASS: salt-rotation\n";
exit( $fail ? 1 : 0 );
