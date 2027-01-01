<?php
// Run against a disposable WordPress with NotifyCrew active (it deletes all reminders, teams and logs):
//   wp eval-file tests/smoke/onboarding.php
// Smoke test: the setup checklist's steps follow saved state, the test message records success only when Slack
// accepts it, the handlers refuse a missing nonce and non-admins, the activation notice shows once on the Plugins
// screen only, 1.2.x sites already set up never see the checklist, and the failure notice stays off other screens
// and stays dismissed until a newer failure.
use Aditya\NotifyCrew\Admin\{Admin, Onboarding};
use Aditya\NotifyCrew\Services\{Slack_Service, Team_Service, Reminder_Service};
global $wpdb;
require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

$fail  = 0;
$check = function ( $label, $ok, $got = '' ) use ( &$fail ) {
	echo ( $ok ? '  ok   ' : '  FAIL ' ) . $label . ( '' !== $got ? " ($got)" : '' ) . "\n";
	if ( ! $ok ) { $fail++; }
};
$admin_id = 1;
wp_set_current_user( $admin_id );
$o     = Onboarding::get_instance();
$slack = Slack_Service::get_instance();

$old_opts = get_option( 'ncrw_options', array() );
$reset    = function () use ( $wpdb, $old_opts ) {
	$wpdb->query( "DELETE FROM {$wpdb->prefix}ncrw_reminders" );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}ncrw_teams" );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}ncrw_logs" );
	foreach ( array( Onboarding::OPTION, Onboarding::TEST_ERROR_OPTION, Slack_Service::WEBHOOK_OPTION, Slack_Service::BOT_TOKEN_OPTION, 'ncrw_slack_channel', 'ncrw_discord_webhook' ) as $opt ) {
		delete_option( $opt );
	}
	delete_transient( Onboarding::ACTIVATION_TRANSIENT );
	update_option( 'ncrw_options', array_merge( (array) $old_opts, array( 'alerts_updates' => 0, 'alerts_auto_updates' => 'off', 'alerts_fatal' => 0 ) ) );
	Slack_Service::get_instance()->save_mode( 'webhook' );
	delete_user_meta( 1, Onboarding::HIDDEN_META );
	delete_user_meta( 1, Admin::FAILURE_DISMISSED_META );
};
$reset();

// Slack is mocked: count calls, choose the response.
$http = 0;
$code = 200;
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$http, &$code ) {
	if ( false === strpos( $url, 'slack.com' ) ) {
		return $pre;
	}
	$http++;
	return array( 'response' => array( 'code' => $code, 'message' => 'x' ), 'body' => 200 === $code ? 'ok' : 'invalid_token', 'headers' => array(), 'cookies' => array() );
}, 10, 3 );
// Redirects and wp_die stop the handler with an exception instead of exiting.
add_filter( 'wp_redirect', function ( $location ) { throw new RuntimeException( 'redirect:' . $location ); }, 1 );
add_filter( 'wp_die_handler', function () { return function ( $message ) { throw new RuntimeException( 'die' ); }; }, 999 );
$run = function ( callable $fn ) {
	try {
		$fn();
		return 'returned';
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
};

// Fresh install.
Onboarding::on_activate();
$check( 'activation saves a fresh state', array( 'test_ok' => 0, 'done' => 0 ) === get_option( Onboarding::OPTION ) );
$check( 'fresh install: no step done', array( 'connect' => false, 'test' => false, 'work' => false ) === $o->steps(), wp_json_encode( $o->steps() ) );
$check( 'checklist shows to an admin', $o->should_show() );

// Not connected: the test message explains and calls nothing.
$r = $o->send_test_message();
$check( 'test before connecting: error, no Slack call', is_wp_error( $r ) && 'ncrw_not_connected' === $r->get_error_code() && 0 === $http, is_wp_error( $r ) ? $r->get_error_code() : 'true' );

// Webhook saved: step 1 done.
$slack->save_webhook( 'https://hooks.slack.com/services/T000/B000/XXXX' );
$check( 'webhook saved: connect done, test not', $o->steps()['connect'] && ! $o->steps()['test'] );

// Slack refuses: error remembered, step 2 not done.
$code = 500;
$r    = $o->send_test_message();
$err  = get_option( Onboarding::TEST_ERROR_OPTION );
$check( 'failed test: WP_Error and error saved', is_wp_error( $r ) && is_array( $err ) && '' !== $err['message'] && 1 === $http, $http );
$check( 'failed test: step 2 not done', ! $o->steps()['test'] );

// Slack accepts: step 2 done, error cleared, the message names the site.
$code = 200;
$r    = $o->send_test_message();
$check( 'test ok: true, step 2 done, error cleared', true === $r && $o->steps()['test'] && false === get_option( Onboarding::TEST_ERROR_OPTION ) );

// Bot mode needs a default channel.
$slack->save_mode( 'bot' );
$slack->save_bot_token( 'xoxb-test' );
$check( 'bot token without channel: not connected', ! $o->is_connected() );
$before = $http;
$r      = $o->send_test_message();
$check( 'bot without channel: asks for a channel, no call', is_wp_error( $r ) && 'ncrw_no_default_channel' === $r->get_error_code() && $before === $http, is_wp_error( $r ) ? $r->get_error_code() : 'true' );
$slack->save_channel( '#general' );
$check( 'bot token + channel: connected', $o->is_connected() );
$slack->save_mode( 'webhook' );

// Step 3: site alerts on, or a reminder.
$check( 'nothing set up: step 3 not done', ! $o->steps()['work'] );
update_option( 'ncrw_options', array_merge( (array) get_option( 'ncrw_options', array() ), array( 'alerts_updates' => 1 ) ) );
$check( 'site alerts on: step 3 done', $o->steps()['work'] );
update_option( 'ncrw_options', array_merge( (array) get_option( 'ncrw_options', array() ), array( 'alerts_updates' => 0 ) ) );
$team    = Team_Service::get_instance()->create_team( 'Onboarding QA' );
$team_id = is_object( $team ) ? $team->id : (int) $team;
Reminder_Service::get_instance()->create( array( 'team_id' => $team_id, 'title' => 'Hello', 'remind_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
$check( 'a reminder: step 3 done', $o->steps()['work'] && 1 === $o->team_count() );

// All done: the checklist says so once, then hides for good.
ob_start();
$o->render_checklist( 'ncrw-reminders' );
$html = ob_get_clean();
$check( 'all done: success line, state marked done', false !== strpos( $html, 'is set up' ) && get_option( Onboarding::OPTION )['done'] > 0 );
$check( 'all done: checklist hidden afterwards', ! $o->should_show() );

// Handlers: capability and nonce.
$reset();
Onboarding::on_activate();
$slack->save_webhook( 'https://hooks.slack.com/services/T000/B000/XXXX' );
$_POST = $_REQUEST = array();
$check( 'test handler: missing nonce dies', 'die' === $run( array( $o, 'handle_test_message' ) ) );
$editor = wp_insert_user( array( 'user_login' => 'ncrw_editor_' . wp_generate_password( 4, false ), 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
wp_set_current_user( $editor );
$_REQUEST['ncrw_test_message_nonce'] = wp_create_nonce( 'ncrw_send_test_message' );
$check( 'test handler: non-admin dies', 'die' === $run( array( $o, 'handle_test_message' ) ) );
$check( 'checklist never shows to a non-admin', ! $o->should_show() );
wp_set_current_user( $admin_id );
$_REQUEST['ncrw_test_message_nonce'] = wp_create_nonce( 'ncrw_send_test_message' );
$_POST['ncrw_return']                = 'ncrw-teams';
$out = $run( array( $o, 'handle_test_message' ) );
$check( 'test handler: redirects back with sent, step 2 done', false !== strpos( $out, 'page=ncrw-teams' ) && false !== strpos( $out, 'ncrw_test_message=sent' ) && $o->steps()['test'], $out );
$_POST['ncrw_return'] = 'https://evil.example/';
$_REQUEST['ncrw_test_message_nonce'] = wp_create_nonce( 'ncrw_send_test_message' );
$out = $run( array( $o, 'handle_test_message' ) );
$check( 'test handler: unknown return page falls back to Settings', false !== strpos( $out, 'page=ncrw-settings' ) && false === strpos( $out, 'evil' ), $out );
$_REQUEST = array( 'ncrw_hide_checklist_nonce' => wp_create_nonce( 'ncrw_hide_checklist' ) );
$_POST    = array();
$out      = $run( array( $o, 'handle_hide_checklist' ) );
$check( 'hide: redirects and hides for this user only', 0 === strpos( $out, 'redirect:' ) && ! $o->should_show() && '' === get_user_meta( $editor, Onboarding::HIDDEN_META, true ) );
$_POST = $_REQUEST = array();
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $editor );

// Activation notice: Plugins screen only, once.
$reset();
Onboarding::on_activate();
$GLOBALS['current_screen'] = WP_Screen::get( 'edit-post' );
ob_start();
$o->maybe_show_activation_notice();
$check( 'activation notice: not on other screens', '' === ob_get_clean() && false !== get_transient( Onboarding::ACTIVATION_TRANSIENT ) );
$GLOBALS['current_screen'] = WP_Screen::get( 'plugins' );
ob_start();
$o->maybe_show_activation_notice();
$first = ob_get_clean();
ob_start();
$o->maybe_show_activation_notice();
$second = ob_get_clean();
$check( 'activation notice: on Plugins, once', false !== strpos( $first, 'NotifyCrew is active' ) && '' === $second );
$links = $o->action_links( array( 'deactivate' => 'x' ) );
$check( 'Plugins row gets a Settings link first', false !== strpos( (string) reset( $links ), 'page=ncrw-settings' ) );

// Updating from 1.2.x (no saved state): set-up sites skip the checklist, others get it.
$reset();
$o->maybe_mark_existing_install();
$check( 'upgrade, not set up: checklist shows', 0 === get_option( Onboarding::OPTION )['done'] && $o->should_show() );
$reset();
$slack->save_webhook( 'https://hooks.slack.com/services/T000/B000/XXXX' );
Team_Service::get_instance()->create_team( 'Existing team' );
$o->maybe_mark_existing_install();
$check( 'upgrade, already set up: no checklist', get_option( Onboarding::OPTION )['done'] > 0 && ! $o->should_show() );
// A 1.2.x bot-token site that worked through a team channel (no default channel existed before 1.3.0).
$reset();
$slack->save_mode( 'bot' );
$slack->save_bot_token( 'xoxb-test' );
$t2 = Team_Service::get_instance()->create_team( 'Bot team' );
Team_Service::get_instance()->update_team( is_object( $t2 ) ? $t2->id : (int) $t2, array( 'slack_channel' => '#eng' ) );
$o->maybe_mark_existing_install();
$check( 'upgrade, bot token + team channel: no checklist', get_option( Onboarding::OPTION )['done'] > 0 && ! $o->should_show() );
$reset();
$slack->save_mode( 'bot' );
$slack->save_bot_token( 'xoxb-test' );
Team_Service::get_instance()->create_team( 'Bot team, no channel' );
$o->maybe_mark_existing_install();
$check( 'upgrade, bot token without any channel: checklist shows', 0 === get_option( Onboarding::OPTION )['done'] );

// Failure notice: NotifyCrew screens and the Dashboard only, dismissed until a newer failure.
$reset();
$wpdb->insert( $wpdb->prefix . 'ncrw_logs', array( 'team_id' => 0, 'reminder_id' => 1, 'event' => 'retry_scheduled', 'message' => 'invalid_token', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 120 ) ) );
$admin  = Admin::get_instance();
$notice = function ( $screen ) use ( $admin ) {
	$GLOBALS['current_screen'] = WP_Screen::get( $screen );
	ob_start();
	$admin->maybe_show_slack_failure_notice();
	return ob_get_clean();
};
$check( 'failure notice: not on Posts', '' === $notice( 'edit-post' ) );
$check( 'failure notice: on the Dashboard', false !== strpos( $notice( 'dashboard' ), 'delivery failures' ) );
$check( 'failure notice: on NotifyCrew screens', false !== strpos( $notice( 'toplevel_page_ncrw-reminders' ), 'delivery failures' ) );
$_REQUEST = array( 'ncrw_failure_nonce' => wp_create_nonce( 'ncrw_dismiss_failure_notice' ) );
$out      = $run( array( $admin, 'handle_dismiss_failure_notice' ) );
$check( 'failure notice: dismissed', 0 === strpos( $out, 'redirect:' ) && '' === $notice( 'dashboard' ), $out );
$wpdb->insert( $wpdb->prefix . 'ncrw_logs', array( 'team_id' => 0, 'reminder_id' => 1, 'event' => 'completed', 'message' => 'channel_not_found', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ) );
$check( 'failure notice: back after a newer failure', false !== strpos( $notice( 'dashboard' ), 'channel_not_found' ) );
$_REQUEST = array();
unset( $GLOBALS['current_screen'] );

$reset();
echo $fail ? "FAIL: $fail check(s)\n" : "PASS: onboarding\n";
exit( $fail ? 1 : 0 );
