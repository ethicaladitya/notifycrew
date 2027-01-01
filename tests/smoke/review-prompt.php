<?php
// Run against a disposable WordPress with NotifyCrew active (it deletes all logs and the admin's review choice):
//   wp eval-file tests/smoke/review-prompt.php
// Smoke test: the review prompt shows only after real success (5+ reminders sent, the first 14+ days ago), never to
// non-admins or on top of the setup checklist; "Maybe later" snoozes 30 days once, a second "later", "Don't ask
// again" and "Leave a review" stop it for good; the handler refuses a missing nonce and non-admins.
use Aditya\NotifyCrew\Admin\{Onboarding, Review_Prompt};
use Aditya\NotifyCrew\Services\Slack_Service;
global $wpdb;

$fail  = 0;
$check = function ( $label, $ok, $got = '' ) use ( &$fail ) {
	echo ( $ok ? '  ok   ' : '  FAIL ' ) . $label . ( '' !== $got ? " ($got)" : '' ) . "\n";
	if ( ! $ok ) { $fail++; }
};
wp_set_current_user( 1 );
$p = Review_Prompt::get_instance();

$old_onboarding = get_option( Onboarding::OPTION, false );
$slack          = Slack_Service::get_instance();
$old_slack      = array();
foreach ( array( Slack_Service::WEBHOOK_OPTION, Slack_Service::BOT_TOKEN_OPTION ) as $opt ) {
	$old_slack[ $opt ] = get_option( $opt, null );
}
$old_mode = $slack->get_mode();
delete_option( 'ncrw_discord_webhook' ); // Slack-only cases below; tests/smoke/discord-onboarding.php covers Discord.
$slack->save_mode( Slack_Service::MODE_WEBHOOK );
$slack->save_webhook( 'https://hooks.slack.com/services/T000/B000/review' );
$reset          = function () use ( $wpdb, $p ) {
	$wpdb->query( "DELETE FROM {$wpdb->prefix}ncrw_logs" );
	delete_user_meta( 1, Review_Prompt::META );
	// Setup finished, so the checklist is out of the way.
	update_option( Onboarding::OPTION, array( 'test_ok' => time(), 'done' => time() ), false );
	$p->reset_cache();
};
$sent = function ( int $n, int $days_ago ) use ( $wpdb, $p ) {
	for ( $i = 0; $i < $n; $i++ ) {
		$wpdb->insert( $wpdb->prefix . 'ncrw_logs', array( 'team_id' => 1, 'reminder_id' => 1, 'event' => 'sent', 'message' => 'Reminder sent to Slack.', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS - $i ) ) );
	}
	$p->reset_cache();
};
$html = function () use ( $p ) {
	ob_start();
	$p->render( 'ncrw-reminders' );
	return ob_get_clean();
};
add_filter( 'wp_redirect', function ( $location ) { throw new RuntimeException( 'redirect:' . $location ); }, 1 );
add_filter( 'wp_die_handler', function () { return function () { throw new RuntimeException( 'die' ); }; }, 999 );
$choose = function ( $choice, $nonce = true ) use ( $p ) {
	$_POST    = array( 'ncrw_choice' => $choice, 'ncrw_return' => 'ncrw-teams' );
	$_REQUEST = $nonce ? array( 'ncrw_review_prompt_nonce' => wp_create_nonce( 'ncrw_review_prompt' ) ) : array();
	try {
		$p->handle_choice();
		$out = 'returned';
	} catch ( RuntimeException $e ) {
		$out = $e->getMessage();
	}
	$_POST    = array();
	$_REQUEST = array();
	$p->reset_cache();
	return $out;
};

// Not before real success.
$reset();
$check( 'no sends: hidden', '' === $html() );
$sent( 4, 20 );
$check( '4 sends, 20 days: hidden', '' === $html() );
$reset();
$sent( 10, 3 );
$check( '10 sends, first 3 days ago: hidden', '' === $html() );
$wpdb->insert( $wpdb->prefix . 'ncrw_logs', array( 'team_id' => 1, 'reminder_id' => 1, 'event' => 'retry_scheduled', 'message' => 'x', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
$p->reset_cache();
$check( 'an old failure does not count as the first send', '' === $html() );

// Real success.
$reset();
$sent( 5, 15 );
$out = $html();
$check( '5 sends, first 15 days ago: shown', false !== strpos( $out, 'Is NotifyCrew saving you time?' ) );
$check( 'counts the sends', false !== strpos( $out, 'sent 5 reminders' ) );
$check( 'has nonce and all three choices', false !== strpos( $out, 'ncrw_review_prompt_nonce' ) && 3 === substr_count( $out, 'name="ncrw_choice"' ) );
$check( 'review opens in a new tab', 1 === substr_count( $out, 'target="_blank"' ) );

// Not on top of the setup checklist.
update_option( Onboarding::OPTION, array( 'test_ok' => 0, 'done' => 0 ), false );
delete_user_meta( 1, Onboarding::HIDDEN_META );
$check( 'hidden while the setup checklist shows', '' === $html() );
update_option( Onboarding::OPTION, array( 'test_ok' => time(), 'done' => time() ), false );

// Not while Slack is broken (Opus review): unreadable credential, not connected, a failure in the last 24 h.
update_option( Slack_Service::WEBHOOK_OPTION, '%%%not-base64%%%', false );
$check( 'hidden while the saved webhook cannot be read', '' === $html() );
delete_option( Slack_Service::WEBHOOK_OPTION );
$check( 'hidden while Slack is not connected', '' === $html() );
$slack->save_webhook( 'https://hooks.slack.com/services/T000/B000/review' );
$wpdb->insert( $wpdb->prefix . 'ncrw_logs', array( 'team_id' => 1, 'reminder_id' => 1, 'event' => 'retry_scheduled', 'message' => 'x', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
$p->reset_cache();
$check( 'hidden after a delivery failure in the last 24 h', '' === $html() );
$wpdb->query( "DELETE FROM {$wpdb->prefix}ncrw_logs WHERE event = 'retry_scheduled'" );
$check( 'shown again once Slack works', '' !== $html() );

// Not for non-admins.
$editor = wp_insert_user( array( 'user_login' => 'ncrw_review_editor_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
wp_set_current_user( $editor );
$check( 'hidden for an editor', '' === $html() );
$check( 'editor cannot choose', 'die' === $choose( 'never' ) );
wp_set_current_user( 1 );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $editor );

// Missing nonce.
$check( 'missing nonce refused', 'die' === $choose( 'never', false ) && '' === get_user_meta( 1, Review_Prompt::META, true ) );

// Maybe later: 30 days, once.
$out   = $choose( 'later' );
$saved = get_user_meta( 1, Review_Prompt::META, true );
$check( 'later: back to the page it came from', 0 === strpos( $out, 'redirect:' ) && false !== strpos( $out, 'page=ncrw-teams' ), $out );
$check( 'later: snoozed about 30 days', is_array( $saved ) && abs( $saved['later'] - ( time() + 30 * DAY_IN_SECONDS ) ) < 60 && 0 === $saved['never'] );
$check( 'later: hidden while snoozed', '' === $html() );
$choose( 'later' ); // A stale "Maybe later" from a second tab, while the snooze runs.
$again = get_user_meta( 1, Review_Prompt::META, true );
$check( 'later twice during the snooze: still snoozed, not never', is_array( $again ) && 0 === (int) $again['never'] && $again['later'] === $saved['later'] );
update_user_meta( 1, Review_Prompt::META, array( 'later' => time() - 1, 'never' => 0 ) );
$check( 'later: shown again after the snooze', '' !== $html() );
$choose( 'later' );
$saved = get_user_meta( 1, Review_Prompt::META, true );
$check( 'a second later means never', 1 === $saved['never'] && '' === $html() );

// Don't ask again.
delete_user_meta( 1, Review_Prompt::META );
$choose( 'never' );
$check( 'never: hidden for good', 1 === get_user_meta( 1, Review_Prompt::META, true )['never'] && '' === $html() );

// Leave a review.
delete_user_meta( 1, Review_Prompt::META );
$out = $choose( 'review' );
$check( 'review: goes to the wordpress.org review form', 'redirect:' . Review_Prompt::REVIEW_URL === $out, $out );
$check( 'review: never asked again', '' === $html() );

// Unknown choice changes nothing.
delete_user_meta( 1, Review_Prompt::META );
$choose( 'bogus' );
$check( 'unknown choice: still shown', '' !== $html() );

$reset();
foreach ( $old_slack as $opt => $val ) {
	null === $val ? delete_option( $opt ) : update_option( $opt, $val, false );
}
$slack->save_mode( $old_mode );
if ( false === $old_onboarding ) {
	delete_option( Onboarding::OPTION );
} else {
	update_option( Onboarding::OPTION, $old_onboarding, false );
}
echo $fail ? "FAIL: $fail check(s)\n" : "PASS: review-prompt\n";
exit( $fail ? 1 : 0 );
