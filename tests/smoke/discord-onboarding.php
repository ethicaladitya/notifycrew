<?php
// Run against a disposable WordPress with NotifyCrew active (it deletes all teams and logs and replaces the saved
// Slack and Discord webhooks):
//   wp eval-file tests/smoke/discord-onboarding.php
// Smoke test for 1.4.0 step 1c part 2: the setup checklist counts Discord as connected and tests Discord when the
// first team uses it (or Slack isn't connected); the Settings Discord test also ticks the checklist's test step;
// unreadable Discord webhooks (global or a team's) are reported and keep the review prompt away; the failure
// notice and email no longer say "Slack". No request leaves the sandbox (pre_http_request).
use Aditya\NotifyCrew\Admin\{Admin, Onboarding, Review_Prompt};
use Aditya\NotifyCrew\Admin\Pages\Settings_Page;
use Aditya\NotifyCrew\Crypto;
use Aditya\NotifyCrew\Services\{Discord_Service, Slack_Service};
global $wpdb;
require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

$fail  = 0;
$check = function ( $label, $ok, $got = '' ) use ( &$fail ) {
	echo ( $ok ? '  ok   ' : '  FAIL ' ) . $label . ( $ok || '' === $got ? '' : " ($got)" ) . "\n";
	$fail += $ok ? 0 : 1;
};
wp_set_current_user( 1 );
$o       = Onboarding::get_instance();
$slack   = Slack_Service::get_instance();
$discord = Discord_Service::get_instance();
$valid   = 'https://discord.com/api/webhooks/123456789012345678/AbC-def_123';

$requests = array();
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$requests ) {
	$service = false !== strpos( $url, 'slack.com' ) ? 'slack' : ( false !== strpos( $url, 'discord.com' ) ? 'discord' : '' );
	if ( '' === $service ) {
		return $pre;
	}
	$requests[] = $service;
	return array( 'headers' => array(), 'body' => 'slack' === $service ? 'ok' : '', 'response' => array( 'code' => 'slack' === $service ? 200 : 204, 'message' => '' ), 'cookies' => array() );
}, 10, 3 );

$reset = function () use ( $wpdb, &$requests ) {
	$wpdb->query( "DELETE FROM {$wpdb->prefix}ncrw_teams" );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}ncrw_logs" );
	foreach ( array( Onboarding::OPTION, Onboarding::TEST_ERROR_OPTION, Slack_Service::WEBHOOK_OPTION, Slack_Service::BOT_TOKEN_OPTION, 'ncrw_slack_channel', Discord_Service::WEBHOOK_OPTION ) as $opt ) {
		delete_option( $opt );
	}
	Slack_Service::get_instance()->save_mode( 'webhook' );
	$requests = array();
};
$team = function ( $name, $type, $hook = '' ) use ( $wpdb ) {
	$wpdb->insert( $wpdb->prefix . 'ncrw_teams', array( 'name' => $name, 'slug' => sanitize_title( $name ), 'channel_type' => $type, 'discord_webhook' => $hook ) );
};

// Nothing connected.
$reset();
$check( 'nothing saved: not connected', ! $o->is_connected() );
$r = $o->send_test_message();
$check( 'test with nothing connected: error names both services, no request', is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'Discord' ) && array() === $requests );

// Discord only.
$discord->save_webhook( $valid );
$check( 'Discord webhook alone counts as connected', $o->is_connected() && $o->steps()['connect'] );
$check( 'Discord-only test goes to Discord', true === $o->send_test_message() && array( 'discord' ) === $requests, implode( ',', $requests ) );
$check( 'test step done after a Discord test', $o->steps()['test'] );

// Both connected: the first team decides.
$reset();
$slack->save_webhook( 'https://hooks.slack.com/services/T000/B000/XXXX' );
$discord->save_webhook( $valid );
$o->send_test_message();
$check( 'both, no team: Slack first', array( 'slack' ) === $requests, implode( ',', $requests ) );
$team( 'Ops', 'discord' );
$team( 'Dev', 'slack' );
$requests = array();
$o->send_test_message();
$check( 'both, first team on Discord: Discord', array( 'discord' ) === $requests, implode( ',', $requests ) );
$wpdb->query( "DELETE FROM {$wpdb->prefix}ncrw_teams" );
$team( 'Dev', 'slack' );
$team( 'Ops', 'discord' );
$requests = array();
$o->send_test_message();
$check( 'both, first team on Slack: Slack', array( 'slack' ) === $requests, implode( ',', $requests ) );

// The Settings Discord test ticks the checklist's test step too.
$reset();
$discord->save_webhook( $valid );
remove_all_filters( 'wp_redirect' );
add_filter( 'wp_redirect', function () {
	throw new RuntimeException( 'redirect' );
} );
$_POST    = array();
$_REQUEST = array( 'ncrw_test_discord_nonce' => wp_create_nonce( 'ncrw_test_discord' ) );
try {
	Settings_Page::get_instance()->handle_discord_test();
} catch ( RuntimeException $e ) {
	unset( $e );
}
$_REQUEST = array();
$check( 'Settings Discord test marks the checklist test step', $o->steps()['test'], wp_json_encode( get_option( Onboarding::OPTION ) ) );

// Unreadable credentials: global Discord webhook, then a team's own.
$reset();
$check( 'nothing saved: no unreadable credential', array() === Admin::unreadable_credentials() );
update_option( Discord_Service::WEBHOOK_OPTION, '%%%not-base64%%%', false );
$msgs = Admin::unreadable_credentials();
$check( 'unreadable Discord webhook reported', 1 === count( $msgs ) && false !== strpos( $msgs[0], 'Discord' ), wp_json_encode( $msgs ) );
delete_option( Discord_Service::WEBHOOK_OPTION );
$team( 'Ops', 'discord', '%%%not-base64%%%' );
$team( 'Fine', 'discord', Crypto::encrypt( $valid ) );
$team( 'Old', 'slack', '%%%not-base64%%%' );
$msgs = Admin::unreadable_credentials();
$check( 'only the Discord team with an unreadable webhook is reported', 1 === count( $msgs ) && false !== strpos( $msgs[0], '"Ops"' ), wp_json_encode( $msgs ) );

set_current_screen( 'dashboard' );
ob_start();
Admin::get_instance()->maybe_show_unreadable_credential_notice();
$notice = (string) ob_get_clean();
$check( 'notice shows the team message, escaped', false !== strpos( $notice, 'ncrw-credential-notice' ) && false !== strpos( $notice, '&quot;Ops&quot;' ), $notice );

// Review prompt stays away while a Discord webhook can't be read.
$reset();
$discord->save_webhook( $valid );
update_option( Onboarding::OPTION, array( 'test_ok' => time(), 'done' => time() ), false );
delete_user_meta( 1, Review_Prompt::META );
for ( $i = 0; $i < 6; $i++ ) {
	$wpdb->insert( $wpdb->prefix . 'ncrw_logs', array( 'team_id' => 1, 'reminder_id' => 1, 'event' => 'sent', 'message' => 'x', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS - $i ) ) );
}
$p = Review_Prompt::get_instance();
$p->reset_cache();
$check( 'review prompt shows on a Discord-only site that works', $p->should_show() );
$team( 'Ops', 'discord', '%%%not-base64%%%' );
$check( 'review prompt hidden while a team Discord webhook cannot be read', ! $p->should_show() );

// Wording: the failure email no longer says Slack.
$mail = array();
add_filter( 'pre_wp_mail', function ( $null, $atts ) use ( &$mail ) {
	$mail = $atts;
	return true;
}, 10, 2 );
delete_transient( 'ncrw_failure_email_sent' );
$rs = \Aditya\NotifyCrew\Services\Reminder_Service::get_instance();
$m  = new ReflectionMethod( $rs, 'notify_admin_of_failure' );
$m->setAccessible( true );
$m->invoke( $rs, (object) array( 'title' => 'Standup', 'id' => 7 ), 5, 'Discord says: Unknown Webhook' );
$check( 'failure email sent without "Slack"', isset( $mail['subject'] ) && false === stripos( $mail['subject'] . $mail['message'], 'slack' ), $mail['subject'] ?? 'no mail' );
delete_transient( 'ncrw_failure_email_sent' );

$reset();
delete_user_meta( 1, Review_Prompt::META );
exit( $fail ? 1 : 0 );
