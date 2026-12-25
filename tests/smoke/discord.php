<?php
// Run against a disposable WordPress with NotifyCrew active (it replaces the saved Discord webhook):
//   wp eval-file tests/smoke/discord.php
// Smoke test for Discord_Service (1.4.0 step 1a): only real Discord webhook URLs are saved, encrypted; a reminder goes
// out as one embed that fits Discord's limits, shows each reader's own time, never pings @everyone unless the team chose
// it, and never carries an email; 429/404 answers become clear errors; the Slack credentials still decrypt after the
// encryption moved to Crypto. No request leaves the sandbox (pre_http_request).
use Aditya\NotifyCrew\Crypto;
use Aditya\NotifyCrew\Models\Reminder;
use Aditya\NotifyCrew\Services\{Discord_Service, Slack_Service, Team_Service};

$fail  = 0;
$check = function ( $label, $ok, $got = '' ) use ( &$fail ) {
	echo ( $ok ? '  ok   ' : '  FAIL ' ) . $label . ( '' !== $got ? " ($got)" : '' ) . "\n";
	if ( ! $ok ) { $fail++; }
};
wp_set_current_user( 1 );
$discord  = Discord_Service::get_instance();
$saved    = get_option( Discord_Service::WEBHOOK_OPTION, null );
$username = get_option( Slack_Service::USERNAME_OPTION, null );
$slack_wh = get_option( Slack_Service::WEBHOOK_OPTION, null );
$valid    = 'https://discord.com/api/webhooks/123456789012345678/AbC-def_123';

// Fake Discord: answers from a queue (default 204), records every request.
$requests = array();
$answers  = array();
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$requests, &$answers ) {
	$requests[] = array( 'url' => $url, 'args' => $args, 'body' => json_decode( $args['body'], true ) );
	$a = array_shift( $answers ) ?: array( 204, '' );
	return array( 'headers' => array(), 'body' => $a[1], 'response' => array( 'code' => $a[0], 'message' => '' ), 'cookies' => array() );
}, 10, 3 );

// Crypto: Slack's saved values still round-trip after the move.
$slack = Slack_Service::get_instance();
$slack->save_webhook( 'https://hooks.slack.com/services/T000/B000/smoketest' );
$check( 'Slack webhook still decrypts through Crypto', 'https://hooks.slack.com/services/T000/B000/smoketest' === $slack->get_webhook() );
$check( 'Crypto round trip', 'x y z' === Crypto::decrypt( Crypto::encrypt( 'x y z' ) ) );
$check( 'Crypto: garbage decrypts to empty', '' === Crypto::decrypt( '%%%' ) );

// URL check.
$bad = array(
	'https://hooks.slack.com/services/T000/B000/XXX',
	'http://discord.com/api/webhooks/1/abc',
	'https://discord.com.evil.test/api/webhooks/1/abc',
	'https://discord.com/api/webhooks/abc/x',
	'https://user:pw@discord.com/api/webhooks/1/abc',
	'https://discord.com:8443/api/webhooks/1/abc',
	'https://discord.com/api/webhooks/1/abc?wait=true',
	'https://discord.com/api/webhooks/1/abc#x',
	'https://discord.com/api/webhooks/1/abc/slack',
	'javascript:alert(1)',
);
foreach ( $bad as $url ) {
	$check( "refused: $url", ! Discord_Service::is_valid_webhook( $url ) );
}
foreach ( array( $valid, 'https://discordapp.com/api/webhooks/1/abc', 'https://ptb.discord.com/api/v10/webhooks/1/abc', 'https://canary.discord.com/api/webhooks/1/abc' ) as $url ) {
	$check( "accepted: $url", Discord_Service::is_valid_webhook( $url ) );
}
delete_option( Discord_Service::WEBHOOK_OPTION );
$r = $discord->save_webhook( 'https://discord.com.evil.test/api/webhooks/1/abc' );
$check( 'save refuses a bad URL with a clear error', is_wp_error( $r ) && 'discord_bad_webhook' === $r->get_error_code() );
$check( 'nothing saved after a refused URL', ! $discord->has_webhook() && false === get_option( Discord_Service::WEBHOOK_OPTION ) );
$check( 'save accepts a valid URL', true === $discord->save_webhook( $valid ) );
$check( 'stored encrypted (option is not the URL)', false === strpos( (string) get_option( Discord_Service::WEBHOOK_OPTION ), 'discord.com' ) );
$check( 'reads back', $valid === $discord->get_webhook() );

// A reminder for a team with no mention, "@everyone" typed in the title, an email-only submitter.
$team    = Team_Service::get_instance()->create_team( 'Discord QA ' . wp_generate_password( 4, false ) );
$team_id = is_object( $team ) ? $team->id : (int) $team;
$rem               = new Reminder();
$rem->team_id      = $team_id;
$rem->user_id      = 1;
$rem->member_email = 'someone@example.test';
$rem->title        = 'Ship it @everyone';
$rem->remind_at    = '2026-12-31 09:30:00';
$rem->task_link    = 'https://example.test/ticket/1';
$rem->comments     = 'Check **the** list';
$slack->save_username( 'Crew Bot' );
$requests = array();
$check( '204 counts as sent', true === $discord->send( $rem ) );
$req = $requests[0] ?? null;
$p   = $req['body'] ?? array();
$e   = $p['embeds'][0] ?? array();
$check( 'exactly one request, to the saved webhook', 1 === count( $requests ) && $valid === $req['url'] );
$check( 'no redirects followed', 0 === ( $req['args']['redirection'] ?? -1 ) );
$check( 'one embed with the title', 1 === count( $p['embeds'] ?? array() ) && '🔔 Ship it @everyone' === ( $e['title'] ?? '' ) );
$check( 'Scheduled shows each reader\'s own time', '<t:' . strtotime( '2026-12-31 09:30:00 UTC' ) . ':f>' === ( $e['fields'][0]['value'] ?? '' ) );
$check( 'embed links the task', 'https://example.test/ticket/1' === ( $e['url'] ?? '' ) );
$check( 'notes in the description', 'Check **the** list' === ( $e['description'] ?? '' ) );
$check( '"@everyone" in a title pings nobody', array() === ( $p['allowed_mentions']['parse'] ?? null ) && '' === $p['content'] );
$check( 'no email anywhere in the payload', false === strpos( wp_json_encode( $p ), '@example' ) && false === strpos( wp_json_encode( $p ), get_userdata( 1 )->user_email ) );
$check( 'Added by shows the name', in_array( get_userdata( 1 )->display_name, wp_list_pluck( $e['fields'], 'value' ), true ) );
$check( 'username passed through', 'Crew Bot' === ( $p['username'] ?? '' ) );

// Team mentions.
Team_Service::get_instance()->update_team( $team_id, array( 'slack_mention_tag' => '@channel' ) );
$requests = array();
$discord->send( $rem );
$p = $requests[0]['body'];
$check( 'team @channel -> @everyone, allowed', '@everyone' === $p['content'] && array( 'everyone' ) === $p['allowed_mentions']['parse'] );
Team_Service::get_instance()->update_team( $team_id, array( 'slack_mention_tag' => '@here' ) );
$requests = array();
$discord->send( $rem );
$check( 'team @here -> @here', '@here' === $requests[0]['body']['content'] );
Team_Service::get_instance()->update_team( $team_id, array( 'slack_mention_tag' => '@devs' ) );
$requests = array();
$discord->send( $rem );
$check( 'Slack-only mention dropped', '' === $requests[0]['body']['content'] && array() === $requests[0]['body']['allowed_mentions']['parse'] );

// Usernames Discord rejects are left out.
foreach ( array( 'My Discord Bot', 'clyde', str_repeat( 'a', 81 ) ) as $name ) {
	$slack->save_username( $name );
	$requests = array();
	$discord->send( $rem );
	$check( 'username left out: ' . mb_substr( $name, 0, 20 ), ! isset( $requests[0]['body']['username'] ) );
}

// Limits: long title, link and notes still fit one embed.
$big            = clone $rem;
$big->title     = str_repeat( 'Long 🚀 title ', 40 );
$big->task_link = 'https://example.test/' . str_repeat( 'a', 3000 );
$big->comments  = str_repeat( 'Notes & more <b>. ', 400 );
$requests       = array();
$discord->send( $big );
$e     = $requests[0]['body']['embeds'][0];
$total = Slack_Service::text_length( $e['title'] ) + Slack_Service::text_length( $e['description'] ?? '' );
foreach ( $e['fields'] as $f ) {
	$total += Slack_Service::text_length( $f['name'] ) + Slack_Service::text_length( $f['value'] );
	$check( 'field within 1024: ' . $f['name'], Slack_Service::text_length( $f['value'] ) <= 1024 );
}
$check( 'title within 256', Slack_Service::text_length( $e['title'] ) <= 256 );
$check( 'description within 4096', Slack_Service::text_length( $e['description'] ?? '' ) <= 4096 );
$check( 'whole embed within 6000', $total <= 6000, (string) $total );
$check( 'an over-long link is not the embed url', ! isset( $e['url'] ) );

// Answers.
$answers  = array( array( 429, '{"retry_after":0.05,"global":false}' ) );
$requests = array();
$check( 'short 429 is waited out and retried once', true === $discord->send( $rem ) && 2 === count( $requests ) );
$answers  = array( array( 429, '{"retry_after":0.05}' ), array( 429, '{"retry_after":0.05}' ) );
$requests = array();
$r        = $discord->send( $rem );
$check( 'second 429 in a row is an error with retry_after', is_wp_error( $r ) && 'discord_rate_limited' === $r->get_error_code() && isset( $r->get_error_data()['retry_after'] ) && 2 === count( $requests ) );
$answers  = array( array( 429, '{"retry_after":30}' ) );
$requests = array();
$r        = $discord->send( $rem );
$check( 'long 429 is not waited out', is_wp_error( $r ) && 30.0 === (float) $r->get_error_data()['retry_after'] && 1 === count( $requests ) );
$answers = array( array( 404, '{"message":"Unknown Webhook","code":10015}' ) );
$r       = $discord->send( $rem );
$check( '404 says the webhook no longer exists', is_wp_error( $r ) && 'discord_webhook_gone' === $r->get_error_code() );
$answers = array( array( 400, '{"message":"Invalid Form Body","code":50035}' ) );
$r       = $discord->send( $rem );
$check( 'other errors carry Discord\'s message', is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'Invalid Form Body' ) );

// send_message: no pings even when the text says @everyone.
$requests = array();
$check( 'send_message sends', true === $discord->send_message( 'Crash on example.test', 'Plugin **x** said @everyone' ) );
$check( 'send_message pings nobody', array() === $requests[0]['body']['allowed_mentions']['parse'] );

// Team override and a value planted straight in the database.
$requests = array();
$other    = 'https://discord.com/api/webhooks/42/other';
$discord->send( $rem, $other );
$check( 'team webhook override is used', $other === $requests[0]['url'] );
update_option( Discord_Service::WEBHOOK_OPTION, Crypto::encrypt( 'https://evil.test/api/webhooks/1/abc' ), false );
$requests = array();
$r        = $discord->send( $rem );
$check( 'planted non-Discord URL refused at send time', is_wp_error( $r ) && 0 === count( $requests ) );

// Keys changed: flagged, clear error, Discord not called.
$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
$old   = substr( hash( 'sha256', 'old-key', true ), 0, SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
update_option( Discord_Service::WEBHOOK_OPTION, base64_encode( $nonce . sodium_crypto_secretbox( $valid, $nonce, $old ) ), false );
$requests = array();
$r        = $discord->send( $rem );
$check( 'rotated keys: flagged', $discord->is_unreadable() && ! $discord->has_webhook() );
$check( 'rotated keys: clear error, Discord not called', is_wp_error( $r ) && 'ncrw_credential_unreadable' === $r->get_error_code() && 0 === count( $requests ) );
$check( 'empty save removes the webhook', true === $discord->save_webhook( '' ) && ! $discord->is_unreadable() );
$r = $discord->send( $rem );
$check( 'nothing saved: not-configured error', is_wp_error( $r ) && 'no_discord_webhook' === $r->get_error_code() );

// Restore.
Team_Service::get_instance()->delete_team( $team_id );
foreach ( array( Discord_Service::WEBHOOK_OPTION => $saved, Slack_Service::USERNAME_OPTION => $username, Slack_Service::WEBHOOK_OPTION => $slack_wh ) as $opt => $val ) {
	null === $val ? delete_option( $opt ) : update_option( $opt, $val, false );
}
echo $fail ? "FAIL: $fail check(s)\n" : "PASS: discord\n";
exit( $fail ? 1 : 0 );
