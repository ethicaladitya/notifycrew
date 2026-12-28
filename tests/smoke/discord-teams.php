<?php
// Run against a disposable WordPress with NotifyCrew active (it deletes all reminders): wp eval-file tests/smoke/discord-teams.php
// Smoke test for 1.4.0 step 1b: a 1.3.2 database upgrades with every team still on Slack; each team sends to exactly one
// place (Slack, the global Discord webhook, or its own); a team's own webhook is stored encrypted and only a real Discord
// URL is accepted; an unreadable team webhook fails loudly instead of posting to the global channel; a short Discord
// rate limit defers without using up an attempt and holds that webhook's other reminders, a long one counts as a failed
// attempt. No request leaves the sandbox (pre_http_request).
use Aditya\NotifyCrew\Database\Database;
use Aditya\NotifyCrew\Services\{Cron_Service, Delivery, Discord_Service, Reminder_Service, Slack_Service, Team_Service};
global $wpdb;
wp_set_current_user( 1 );
$fail  = 0;
$check = function ( $label, $ok, $got = '' ) use ( &$fail ) {
	echo ( $ok ? '  ok   ' : '  FAIL ' ) . $label . ( '' !== $got ? " ($got)" : '' ) . "\n";
	if ( ! $ok ) { $fail++; }
};
$teams_t = $wpdb->prefix . 'ncrw_teams';
$rem_t   = $wpdb->prefix . 'ncrw_reminders';
$ts      = Team_Service::get_instance();
$rs      = Reminder_Service::get_instance();
$cron    = Cron_Service::get_instance();
$saved_d = get_option( Discord_Service::WEBHOOK_OPTION, null );
$global  = 'https://discord.com/api/webhooks/111/global-token';
$own     = 'https://discord.com/api/webhooks/222/team-token';

$wpdb->query( "DELETE FROM $rem_t" );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", Cron_Service::LOCK_OPTION ) );
wp_clear_scheduled_hook( Cron_Service::HOOK . '_more' );
add_filter( 'pre_wp_mail', '__return_false' );

// 1. Upgrade from the 1.3.2 schema (no channel columns): existing teams stay on Slack.
$columns = function () use ( $wpdb, $teams_t ) {
	return $wpdb->get_col( "SHOW COLUMNS FROM $teams_t" );
};
$old_team = $ts->create_team( 'Old ' . wp_generate_password( 4, false ) );
$wpdb->query( "ALTER TABLE $teams_t DROP COLUMN discord_webhook" );
$wpdb->query( "ALTER TABLE $teams_t DROP COLUMN channel_type" );
$check( 'test setup: 1.3.2 schema has no channel columns', ! in_array( 'channel_type', $columns(), true ) && ! in_array( 'discord_webhook', $columns(), true ) );
$check( 'old schema still loads the team as Slack', 'slack' === $ts->get( $old_team )->channel_type );
update_option( Database::DB_VERSION_OPTION, '2.6.0' );
Database::get_instance()->maybe_upgrade();
$check( 'upgrade adds channel_type and discord_webhook', in_array( 'channel_type', $columns(), true ) && in_array( 'discord_webhook', $columns(), true ) );
$check( 'db version is current', NCRW_DB_VERSION === get_option( Database::DB_VERSION_OPTION ) );
$check( 'existing team is Slack after the upgrade', 'slack' === $ts->get( $old_team )->channel_type && '' === $ts->get( $old_team )->discord_webhook );

// 2. Team settings: only slack/discord, only real Discord URLs, stored encrypted.
$check( 'unknown channel refused', false === $ts->update_team( $old_team, array( 'channel_type' => 'telegram' ) ) && 'slack' === $ts->get( $old_team )->channel_type );
$check( 'non-Discord webhook refused', false === $ts->update_team( $old_team, array( 'discord_webhook' => 'https://hooks.slack.com/services/T/B/X' ) ) && '' === $ts->get( $old_team )->discord_webhook );
$d_team = $ts->create_team( 'Disc ' . wp_generate_password( 4, false ) );
$o_team = $ts->create_team( 'Own ' . wp_generate_password( 4, false ) );
$ts->update_team( $d_team, array( 'channel_type' => 'discord', 'slack_mention_tag' => '@here' ) );
$check( 'own webhook saved', true === $ts->update_team( $o_team, array( 'channel_type' => 'discord', 'discord_webhook' => $own ) ) );
$raw = (string) $wpdb->get_var( $wpdb->prepare( "SELECT discord_webhook FROM $teams_t WHERE id = %d", $o_team ) );
$check( 'own webhook is encrypted at rest', '' !== $raw && false === strpos( $raw, 'discord.com' ) );
Discord_Service::get_instance()->save_webhook( $global );
Slack_Service::get_instance()->save_mode( 'webhook' );
Slack_Service::get_instance()->save_webhook( 'https://hooks.slack.com/services/T000/B000/XXXX' );

// Fake Slack and Discord: answers from a queue (default: success), records every request.
$requests = array();
$answers  = array();
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$requests, &$answers ) {
	$requests[] = array( 'url' => $url, 'body' => json_decode( (string) $args['body'], true ) );
	$a = array_shift( $answers ) ?: ( false !== strpos( $url, 'slack.com' ) ? array( 200, 'ok' ) : array( 204, '' ) );
	return array( 'headers' => array(), 'body' => $a[1], 'response' => array( 'code' => $a[0], 'message' => '' ), 'cookies' => array() );
}, 10, 3 );
$make = function ( $team_id, $title, $age = 60 ) use ( $rs ) {
	return (int) $rs->create( array( 'team_id' => $team_id, 'title' => $title, 'remind_at' => gmdate( 'Y-m-d H:i:s', time() - $age ) ) );
};
$row = function ( $id ) use ( $wpdb, $rem_t ) {
	return $wpdb->get_row( $wpdb->prepare( "SELECT status, attempts, next_attempt_at FROM $rem_t WHERE id = %d", $id ) );
};
$urls = function () use ( &$requests ) {
	return implode( ' ', array_map( function ( $r ) { return wp_parse_url( $r['url'], PHP_URL_HOST ) . wp_parse_url( $r['url'], PHP_URL_PATH ); }, $requests ) );
};

// 3. Routing: each team's reminder goes to exactly one place.
$s = $make( $old_team, 'To Slack', 63 );
$g = $make( $d_team, 'To global Discord', 62 );
$o = $make( $o_team, 'To team Discord', 61 );
$cron->process();
$check( 'three reminders, three requests', 3 === count( $requests ), $urls() );
$check( 'Slack team -> Slack only', 0 === strpos( $requests[0]['url'] ?? '', 'https://hooks.slack.com/' ) );
$check( 'Discord team -> global webhook', $global === ( $requests[1]['url'] ?? '' ) && '@here' === ( $requests[1]['body']['content'] ?? '' ) );
$check( 'Discord team with its own webhook -> that webhook', $own === ( $requests[2]['url'] ?? '' ) );
$check( 'all three marked sent', 'sent' === $row( $s )->status && 'sent' === $row( $g )->status && 'sent' === $row( $o )->status );
$check( 'throttle keys', '' === Delivery::throttle_key( $rs->get( $s ) ) && 'discord:global' === Delivery::throttle_key( $rs->get( $g ) ) && "discord:team:$o_team" === Delivery::throttle_key( $rs->get( $o ) ) );

// 4. Unreadable team webhook (security keys changed): a clear error, nothing posted to the global channel.
$wpdb->query( "DELETE FROM $rem_t" ); $requests = array();
$wpdb->update( $teams_t, array( 'discord_webhook' => 'not-decryptable' ), array( 'id' => $o_team ) );
$u = $make( $o_team, 'Unreadable' );
$r = Delivery::send( $rs->get( $u ) );
$check( 'unreadable team webhook -> credential error', is_wp_error( $r ) && 'ncrw_credential_unreadable' === $r->get_error_code() );
$check( 'unreadable team webhook -> no request at all', 0 === count( $requests ), $urls() );
$ts->update_team( $o_team, array( 'discord_webhook' => $own ) );

// 5. Short rate limit (20 s): the first reminder is deferred without an attempt, the other five on that webhook wait
// unclaimed, a reminder on another webhook still goes, and a follow-up run is scheduled for when Discord allows.
$wpdb->query( "DELETE FROM $rem_t" ); $requests = array();
$burst = array();
for ( $i = 0; $i < 6; $i++ ) {
	$burst[] = $make( $d_team, "Burst $i", 120 - $i );
}
$other   = $make( $o_team, 'Other webhook', 10 );
$answers = array( array( 429, '{"message":"You are being rate limited.","retry_after":20,"global":false}' ) );
$before  = time();
$cron->process();
$check( 'rate limit: one request to the limited webhook, one to the other', 2 === count( $requests ) && $global === $requests[0]['url'] && $own === $requests[1]['url'], $urls() );
$first = $row( $burst[0] );
$wait  = strtotime( $first->next_attempt_at . ' UTC' ) - $before;
$check( 'rate limit: deferred reminder keeps its attempts', 'pending' === $first->status && 0 === (int) $first->attempts );
$check( 'rate limit: deferred by retry_after', $wait >= 20 && $wait <= 22, "$wait s" );
$untouched = true;
foreach ( array_slice( $burst, 1 ) as $id ) {
	$untouched = $untouched && 'pending' === $row( $id )->status && 0 === (int) $row( $id )->attempts && null === $row( $id )->next_attempt_at;
}
$check( 'rate limit: the other five stay due, unclaimed', $untouched );
$check( 'rate limit: other webhook unaffected', 'sent' === $row( $other )->status );
$next = wp_next_scheduled( Cron_Service::HOOK . '_more' );
$check( 'rate limit: follow-up run when Discord allows', false !== $next && $next - $before >= 20 && $next - $before <= 22, false === $next ? 'none' : ( $next - $before ) . ' s' );
wp_clear_scheduled_hook( Cron_Service::HOOK . '_more' );
$requests = array();
$cron->process();
$check( 'next run sends the five still due', 5 === count( $requests ) && 5 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $rem_t WHERE status = 'sent' AND title LIKE 'Burst %'" ), $urls() );

// 6. Long rate limit (120 s): a normal failed attempt, so a blocked webhook still reaches Failed and the email.
$wpdb->query( "DELETE FROM $rem_t" ); $requests = array();
$l       = $make( $d_team, 'Long limit' );
$answers = array( array( 429, '{"message":"You are being rate limited.","retry_after":120,"global":false}' ) );
$cron->process();
$check( 'long rate limit counts as a failed attempt', 1 === (int) $row( $l )->attempts && 'pending' === $row( $l )->status );

// 7. Defer never touches a reminder that is no longer pending.
$wpdb->update( $rem_t, array( 'status' => 'sent', 'next_attempt_at' => null ), array( 'id' => $l ) );
$rs->defer( $l, 30 );
$check( 'defer leaves a sent reminder alone', null === $row( $l )->next_attempt_at );

// Clean up.
wp_clear_scheduled_hook( Cron_Service::HOOK . '_more' );
$wpdb->query( "DELETE FROM $rem_t" );
foreach ( array( $old_team, $d_team, $o_team ) as $t ) {
	$ts->delete_team( $t );
}
null === $saved_d ? delete_option( Discord_Service::WEBHOOK_OPTION ) : update_option( Discord_Service::WEBHOOK_OPTION, $saved_d, false );
echo $fail ? "FAIL: $fail check(s)\n" : "PASS: Discord teams route, defer and upgrade\n";
exit( $fail ? 1 : 0 );
