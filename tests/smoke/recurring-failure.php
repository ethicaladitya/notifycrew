<?php
// Run against a disposable WordPress with NotifyCrew active (it deletes all reminders): wp eval-file tests/smoke/recurring-failure.php
// Smoke test: a daily reminder whose every Slack delivery fails must still produce tomorrow's occurrence.
use Aditya\NotifyCrew\Services\{Slack_Service, Team_Service, Reminder_Service, Cron_Service};
global $wpdb;
wp_set_current_user( 1 );
$wpdb->query( "DELETE FROM {$wpdb->prefix}ncrw_reminders" );
Slack_Service::get_instance()->save_mode( 'webhook' );
Slack_Service::get_instance()->save_webhook( 'https://hooks.slack.com/services/T000/B000/XXXX' );
$team = Team_Service::get_instance()->create_team( 'QA ' . wp_generate_password( 4, false ) );
$team_id = is_object( $team ) ? $team->id : (int) $team;
$id = Reminder_Service::get_instance()->create( array(
	'team_id' => $team_id, 'title' => 'Daily standup', 'remind_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ),
	'recurrence' => 'daily', 'recurrence_interval' => 1, 'recurrence_end_type' => 'never',
) );
if ( ! $id ) { echo "FAIL: could not create reminder\n"; exit( 1 ); }
$http = 0;
add_filter( 'pre_http_request', function () use ( &$http ) { $http++;
	return array( 'response' => array( 'code' => 500, 'message' => 'Server Error' ), 'body' => 'slack down', 'headers' => array(), 'cookies' => array() ); } );
$mails = 0;
delete_transient( 'ncrw_failure_email_sent' );
add_filter( 'pre_wp_mail', function () use ( &$mails ) { $mails++; return false; } );
for ( $i = 0; $i < 6; $i++ ) {
	$wpdb->query( "UPDATE {$wpdb->prefix}ncrw_reminders SET next_attempt_at = NULL WHERE next_attempt_at IS NOT NULL" );
	Cron_Service::get_instance()->process();
}
$rows = $wpdb->get_results( "SELECT id, status, attempts, remind_at FROM {$wpdb->prefix}ncrw_reminders ORDER BY id" );
foreach ( $rows as $r ) { echo "  #{$r->id} {$r->status} attempts={$r->attempts} remind_at={$r->remind_at}\n"; }
echo "  slack calls: $http\n";
$next = count( $rows ) === 2 && 'pending' === $rows[1]->status
	&& abs( strtotime( $rows[1]->remind_at . ' UTC' ) - strtotime( $rows[0]->remind_at . ' UTC' ) - DAY_IN_SECONDS ) < 5;
echo $next ? "PASS: series continues after 5 failed attempts\n" : "FAIL: no next occurrence\n";
$failed = 'failed' === $rows[0]->status;
echo $failed ? "PASS: out of retries shows as failed, not completed\n" : "FAIL: status {$rows[0]->status}\n";
echo 1 === $mails ? "PASS: one admin email for the whole failure\n" : "FAIL: $mails admin emails\n";
$retry = Reminder_Service::get_instance()->queue_retry( (int) $rows[0]->id );
$r     = Reminder_Service::get_instance()->get( (int) $rows[0]->id );
$reset = $retry && 'pending' === $r->status && 0 === (int) $r->attempts;
echo $reset ? "PASS: Retry Now on a failed reminder resets it to pending with fresh attempts\n" : "FAIL: retry of failed reminder\n";
// A second reminder failing within the hour sends no second email.
$id2 = Reminder_Service::get_instance()->create( array( 'team_id' => $team_id, 'title' => 'Other', 'remind_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ) );
for ( $i = 0; $i < 6; $i++ ) {
	$wpdb->query( "UPDATE {$wpdb->prefix}ncrw_reminders SET next_attempt_at = NULL WHERE next_attempt_at IS NOT NULL" );
	Cron_Service::get_instance()->process();
}
$throttled = 'failed' === Reminder_Service::get_instance()->get( (int) $id2 )->status && 1 === $mails;
echo $throttled ? "PASS: at most one failure email an hour\n" : "FAIL: throttle ($mails emails)\n";
$dupes = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ncrw_reminders WHERE title = 'Daily standup' AND remind_at = %s", $rows[1]->remind_at ) );
echo 1 === $dupes ? "PASS: retrying a failed occurrence doesn't queue tomorrow twice\n" : "FAIL: $dupes copies of tomorrow\n";
// Two members' daily series with the same title and time (differ only by user) both keep going after a send.
remove_all_filters( 'pre_http_request' );
add_filter( 'pre_http_request', function () { return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => 'ok', 'headers' => array(), 'cookies' => array() ); } );
$svc = Reminder_Service::get_instance();
// Moving tomorrow's occurrence before the retried one sends must not queue tomorrow a second time.
$svc->update( (int) $rows[1]->id, array( 'remind_at' => gmdate( 'Y-m-d H:i:s', strtotime( $rows[1]->remind_at . ' UTC' ) + HOUR_IN_SECONDS ) ) );
$svc->queue_retry( (int) $rows[0]->id ); // The failure loop above failed it again; retry it once more, now Slack is up.
Cron_Service::get_instance()->process();
$series = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ncrw_reminders WHERE title = 'Daily standup'" );
$moved  = 'sent' === $svc->get( (int) $rows[0]->id )->status && 2 === $series;
echo $moved ? "PASS: a retried occurrence that sends doesn't requeue a moved next occurrence\n" : "FAIL: $series rows in the series after retry\n";
// Editing a failed reminder tries it again: pending, fresh attempts, no backoff.
$svc->update( (int) $id2, array( 'title' => 'Other, fixed' ) );
$e      = $svc->get( (int) $id2 );
$edited = 'pending' === $e->status && 0 === (int) $e->attempts && empty( $e->next_attempt_at ) && 'Other, fixed' === $e->title;
echo $edited ? "PASS: editing a failed reminder resets it to pending with fresh attempts\n" : "FAIL: edit of failed reminder: {$e->status} attempts={$e->attempts}\n";
// Moving a pending reminder that is mid-retry starts its retries over.
$id3 = $svc->create( array( 'team_id' => $team_id, 'title' => 'Mid-retry', 'remind_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}ncrw_reminders SET attempts = 2, next_attempt_at = %s WHERE id = %d", gmdate( 'Y-m-d H:i:s', time() + 600 ), $id3 ) );
$svc->update( (int) $id3, array( 'remind_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
$p      = $svc->get( (int) $id3 );
$moved3 = 'pending' === $p->status && 0 === (int) $p->attempts && empty( $p->next_attempt_at );
echo $moved3 ? "PASS: rescheduling a pending reminder starts its retries over\n" : "FAIL: reschedule kept attempts={$p->attempts}\n";
$wpdb->query( "DELETE FROM {$wpdb->prefix}ncrw_reminders" );
$at  = gmdate( 'Y-m-d H:i:s', time() - 60 );
$u2  = wp_insert_user( array( 'user_login' => 'nc' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'user_email' => wp_generate_password( 6, false ) . '@example.test' ) );
Team_Service::get_instance()->upsert_team_user( $team_id, (int) $u2, 'user' );
foreach ( array( 1, $u2 ) as $uid ) {
	Reminder_Service::get_instance()->create( array( 'team_id' => $team_id, 'user_id' => $uid, 'title' => 'Shared standup', 'remind_at' => $at, 'recurrence' => 'daily', 'recurrence_interval' => 1, 'recurrence_end_type' => 'never' ) );
}
Cron_Service::get_instance()->process();
$both = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ncrw_reminders WHERE title = 'Shared standup' AND status = 'pending'" );
echo 2 === $both ? "PASS: two members' same-time series both get a next occurrence\n" : "FAIL: $both next occurrences for two series\n";
$ok = $next && $failed && $reset && $throttled && 1 === $dupes && 2 === $both && $moved && $edited && $moved3;
exit( $ok ? 0 : 1 );
