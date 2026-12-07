<?php
/**
 * Slack delivery service.
 *
 * @package Aditya\NotifyCrew
 */

namespace Aditya\NotifyCrew\Services;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aditya\NotifyCrew\Models\Reminder;
use Aditya\NotifyCrew\Time;

/**
 * Class Slack_Service
 */
class Slack_Service {

	/** Auth mode option key. */
	const MODE_OPTION = 'ncrw_slack_mode';

	/** Encrypted webhook option key. */
	const WEBHOOK_OPTION = 'ncrw_slack_webhook';

	/** Encrypted bot token option key. */
	const BOT_TOKEN_OPTION = 'ncrw_slack_bot_token';

	/** Optional username override. */
	const USERNAME_OPTION = 'ncrw_slack_username';

	/** Supported auth modes. */
	const MODE_WEBHOOK = 'webhook';
	const MODE_BOT     = 'bot';

	/** Slack Block Kit limits (characters, counted the way Slack counts them). */
	const MAX_HEADER  = 150;
	const MAX_FIELD   = 2000;
	const MAX_SECTION = 3000;

	/**
	 * Singleton instance.
	 *
	 * @var Slack_Service|null
	 */
	private static $instance = null;

	/** @return Slack_Service */
	public static function get_instance(): Slack_Service {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	/**
	 * Send a reminder notification to Slack using global credentials
	 * and team-specific channel configuration.
	 *
	 * @param Reminder $reminder Reminder instance.
	 * @return true|\WP_Error
	 */
	public function send( Reminder $reminder ) {
		$team           = Team_Service::get_instance()->get( $reminder->team_id );
		$team_channel   = $team ? trim( (string) $team->slack_channel ) : '';
		$global_channel = trim( $this->get_channel() );
		$channel        = '' !== $team_channel ? $team_channel : $global_channel;
		$mode           = $this->get_mode();
		$mention_tag    = $team ? Team_Service::get_instance()->get_team_mention_tag( (int) $reminder->team_id ) : '';

		if ( '' === $channel && self::MODE_WEBHOOK !== $mode ) {
			return new \WP_Error( 'missing_team_channel', __( 'No Slack channel configured. Set a Team Slack Channel or a global fallback channel.', 'notifycrew' ) );
		}

		if ( self::MODE_BOT === $mode ) {
			return $this->send_via_bot_token( $reminder, $channel, $mention_tag );
		}

		return $this->send_via_webhook( $reminder, $channel, $mention_tag );
	}

	/**
	 * Send a free-form message (site alerts, test messages) with the saved Slack credentials.
	 *
	 * @param string $text    Plain-text fallback, used for notifications.
	 * @param array  $blocks  Block Kit blocks.
	 * @param string $channel Channel for bot-token mode; falls back to the global channel. Ignored by webhooks.
	 * @param int    $timeout Seconds to wait for Slack.
	 * @return true|\WP_Error
	 */
	public function send_message( string $text, array $blocks = array(), string $channel = '', int $timeout = 15 ) {
		$payload = array( 'text' => $text );
		if ( ! empty( $blocks ) ) {
			$payload['blocks'] = $blocks;
		}
		$username = $this->get_username();
		if ( '' !== $username ) {
			$payload['username'] = $username;
		}

		if ( self::MODE_BOT === $this->get_mode() ) {
			$channel = '' !== trim( $channel ) ? trim( $channel ) : trim( $this->get_channel() );
			if ( '' === $channel ) {
				return new \WP_Error( 'missing_alert_channel', __( 'No Slack channel set for site alerts. Add one under Site alerts, or use an incoming webhook.', 'notifycrew' ) );
			}
			$payload['channel'] = $channel;
			return $this->post_to_bot( $payload, $timeout );
		}

		return $this->post_to_webhook( $payload, $timeout );
	}

	/**
	 * Save the selected Slack auth mode.
	 *
	 * @param string $mode Mode value.
	 */
	public function save_mode( string $mode ): void {
		$allowed = array( self::MODE_WEBHOOK, self::MODE_BOT );
		$mode    = in_array( $mode, $allowed, true ) ? $mode : self::MODE_WEBHOOK;
		update_option( self::MODE_OPTION, $mode, false );
	}

	/**
	 * Get current auth mode.
	 *
	 * @return string
	 */
	public function get_mode(): string {
		$mode = (string) get_option( self::MODE_OPTION, self::MODE_WEBHOOK );
		if ( in_array( $mode, array( self::MODE_WEBHOOK, self::MODE_BOT ), true ) ) {
			return $mode;
		}

		return self::MODE_WEBHOOK;
	}

	/**
	 * Remove deprecated relay options from previous versions.
	 *
	 * This is idempotent and safe to run on every bootstrap.
	 */
	public function cleanup_legacy_relay_options(): void {
		$legacy_mode = (string) get_option( self::MODE_OPTION, '' );
		if ( 'relay' === $legacy_mode ) {
			update_option( self::MODE_OPTION, self::MODE_WEBHOOK, false );
		}

		delete_option( 'ncrw_slack_relay_url' );
		delete_option( 'ncrw_slack_relay_key' );
	}

	/**
	 * Save webhook URL encrypted.
	 *
	 * @param string $url Webhook URL.
	 */
	public function save_webhook( string $url ): void {
		$sanitized = esc_url_raw( $url );
		update_option( self::WEBHOOK_OPTION, $this->encrypt( $sanitized ), false );
	}

	/**
	 * Retrieve decrypted webhook URL.
	 *
	 * @return string
	 */
	public function get_webhook(): string {
		$encrypted = (string) get_option( self::WEBHOOK_OPTION, '' );
		if ( '' === $encrypted ) {
			return '';
		}
		return $this->decrypt( $encrypted );
	}

	/**
	 * Save bot token encrypted.
	 *
	 * @param string $token Bot token.
	 */
	public function save_bot_token( string $token ): void {
		$sanitized = sanitize_text_field( $token );
		update_option( self::BOT_TOKEN_OPTION, $this->encrypt( $sanitized ), false );
	}


	/**
	 * Retrieve decrypted bot token.
	 *
	 * @return string
	 */
	public function get_bot_token(): string {
		$encrypted = (string) get_option( self::BOT_TOKEN_OPTION, '' );
		if ( '' === $encrypted ) {
			return '';
		}
		return $this->decrypt( $encrypted );
	}

	/**
	 * Save optional bot username override.
	 *
	 * @param string $username Username value.
	 */
	public function save_username( string $username ): void {
		update_option( self::USERNAME_OPTION, sanitize_text_field( $username ), false );
	}

	/**
	 * @return string
	 */
	public function get_username(): string {
		return (string) get_option( self::USERNAME_OPTION, '' );
	}

	/**
	 * @return bool
	 */
	public function has_webhook(): bool {
		return '' !== $this->get_webhook();
	}

	/**
	 * @return bool
	 */
	public function has_bot_token(): bool {
		return '' !== $this->get_bot_token();
	}

	/**
	 * The saved credential of the current mode that can no longer be decrypted, usually because the site's
	 * security keys (AUTH_KEY in wp-config.php) changed after it was saved.
	 *
	 * @return string 'webhook', 'bot_token' or '' when the current credential is readable or not saved.
	 */
	public function unreadable_credential(): string {
		if ( self::MODE_BOT === $this->get_mode() ) {
			$stored = (string) get_option( self::BOT_TOKEN_OPTION, '' );
			return ( '' !== $stored && '' === $this->decrypt( $stored ) ) ? 'bot_token' : '';
		}
		$stored = (string) get_option( self::WEBHOOK_OPTION, '' );
		return ( '' !== $stored && '' === $this->decrypt( $stored ) ) ? 'webhook' : '';
	}

	/**
	 * Plain-language message for an unreadable saved credential.
	 *
	 * @param string $which 'webhook' or 'bot_token'.
	 * @return string
	 */
	public static function unreadable_message( string $which ): string {
		return 'bot_token' === $which
			? __( 'NotifyCrew can no longer read the saved Slack bot token, usually because the site\'s security keys (AUTH_KEY in wp-config.php) changed. Paste the bot token again under Reminders > Settings.', 'notifycrew' )
			: __( 'NotifyCrew can no longer read the saved Slack webhook URL, usually because the site\'s security keys (AUTH_KEY in wp-config.php) changed. Paste the webhook URL again under Reminders > Settings.', 'notifycrew' );
	}

	/**
	 * Backward-compatible channel saver; no-op in team mode.
	 *
	 * @param string $channel Channel.
	 */
	public function save_channel( string $channel ): void {
		update_option( 'ncrw_slack_channel', sanitize_text_field( $channel ), false );
	}

	/**
	 * Backward-compatible getter.
	 *
	 * @return string
	 */
	public function get_channel(): string {
		return (string) get_option( 'ncrw_slack_channel', '' );
	}

	/**
	 * Send via incoming webhook.
	 *
	 * @param Reminder $reminder Reminder.
	 * @param string   $channel Team channel.
	 * @param string   $mention_tag Slack mention tag (e.g. '<!channel>').
	 * @return true|\WP_Error
	 */
	private function send_via_webhook( Reminder $reminder, string $channel, string $mention_tag = '' ) {
		return $this->post_to_webhook( $this->build_payload( $reminder, $channel, $mention_tag ) );
	}

	/**
	 * Post a ready payload to the incoming webhook.
	 *
	 * @param array $payload Slack message payload.
	 * @param int   $timeout Seconds to wait for Slack.
	 * @return true|\WP_Error
	 */
	private function post_to_webhook( array $payload, int $timeout = 15 ) {
		$webhook = $this->get_webhook();
		if ( '' === $webhook ) {
			if ( '' !== (string) get_option( self::WEBHOOK_OPTION, '' ) ) {
				return new \WP_Error( 'ncrw_credential_unreadable', self::unreadable_message( 'webhook' ) );
			}
			return new \WP_Error( 'no_webhook', __( 'Slack webhook URL is not configured.', 'notifycrew' ) );
		}

		$response = wp_remote_post(
			$webhook,
			array(
				'headers'   => array( 'Content-Type' => 'application/json' ),
				'body'      => wp_json_encode( $payload ),
				'timeout'   => $timeout,
				'sslverify' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( 200 !== $code || 'ok' !== trim( strtolower( $body ) ) ) {
			return new \WP_Error(
				'slack_error',
				sprintf(
					/* translators: 1: status code, 2: body */
					__( 'Slack returned HTTP %1$d: %2$s', 'notifycrew' ),
					$code,
					sanitize_text_field( $body )
				)
			);
		}

		return true;
	}

	/**
	 * Send via Slack bot token and chat.postMessage.
	 *
	 * @param Reminder $reminder Reminder.
	 * @param string   $channel Team channel.
	 * @param string   $mention_tag Slack mention tag (e.g. '<!channel>').
	 * @return true|\WP_Error
	 */
	private function send_via_bot_token( Reminder $reminder, string $channel, string $mention_tag = '' ) {
		return $this->post_to_bot( $this->build_payload( $reminder, $channel, $mention_tag ) );
	}

	/**
	 * Post a ready payload with the bot token (chat.postMessage).
	 *
	 * @param array $payload Slack message payload; must include 'channel'.
	 * @param int   $timeout Seconds to wait for Slack.
	 * @return true|\WP_Error
	 */
	private function post_to_bot( array $payload, int $timeout = 15 ) {
		$token = $this->get_bot_token();
		if ( '' === $token ) {
			if ( '' !== (string) get_option( self::BOT_TOKEN_OPTION, '' ) ) {
				return new \WP_Error( 'ncrw_credential_unreadable', self::unreadable_message( 'bot_token' ) );
			}
			return new \WP_Error( 'no_bot_token', __( 'Slack bot token is not configured.', 'notifycrew' ) );
		}

		$response = wp_remote_post(
			'https://slack.com/api/chat.postMessage',
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json; charset=utf-8',
				),
				'body'    => wp_json_encode( $payload ),
				'timeout' => $timeout,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || empty( $body['ok'] ) ) {
			$error = is_array( $body ) && ! empty( $body['error'] ) ? sanitize_text_field( $body['error'] ) : __( 'Unknown Slack API error', 'notifycrew' );
			return new \WP_Error( 'slack_api_error', $error );
		}

		return true;
	}

	/**
	 * Build message payload.
	 *
	 * @param Reminder $reminder Reminder.
	 * @param string   $channel Team channel.
	 * @param string   $mention_tag Slack-formatted mention tag (e.g. '<!channel>').
	 * @return array
	 */
	private function build_payload( Reminder $reminder, string $channel, string $mention_tag = '' ): array {
		// Slack renders <!date^…> in each reader's own timezone; the fallback shows the site timezone.
		$timestamp   = Time::utc_to_timestamp( (string) $reminder->remind_at );
		$fallback    = str_replace( array( '|', '<', '>' ), ' ', Time::display( (string) $reminder->remind_at ) );
		$date        = null !== $timestamp ? sprintf( '<!date^%d^{date_short_pretty} at {time}|%s>', $timestamp, $fallback ) : $fallback;
		$text_prefix = '' !== $mention_tag ? $mention_tag . ' ' : '';

		$fields = array(
			array(
				'type' => 'mrkdwn',
				'text' => sprintf( "*%s*\n%s", __( 'Scheduled', 'notifycrew' ), $date ),
			),
		);

		// A long link is shown shortened; one too long for a field gets its own section below.
		$link_block = '';
		if ( ! empty( $reminder->task_link ) ) {
			$url       = esc_url_raw( $reminder->task_link );
			$link_text = sprintf( "*%s*\n<%s|%s>", __( 'Task/Ticket/Slack Link', 'notifycrew' ), $url, str_replace( array( '|', '>' ), '', self::fit_text( $url, 80 ) ) );
			if ( self::text_length( $link_text ) <= self::MAX_FIELD ) {
				$fields[] = array(
					'type' => 'mrkdwn',
					'text' => $link_text,
				);
			} elseif ( self::text_length( $link_text ) <= self::MAX_SECTION ) {
				$link_block = $link_text;
			}
		}

		if ( $reminder->user_id > 0 ) {
			$user = get_userdata( $reminder->user_id );
			if ( $user ) {
				$email    = '' !== $reminder->member_email ? $reminder->member_email : $user->user_email;
				$fields[] = array(
					'type' => 'mrkdwn',
					'text' => self::fit_text( sprintf( "*%s*\n%s (%s)", __( 'Added by', 'notifycrew' ), $user->display_name, $email ), self::MAX_FIELD ),
				);
			} elseif ( '' !== $reminder->member_email ) {
				$fields[] = array(
					'type' => 'mrkdwn',
					'text' => sprintf( "*%s*\n%s", __( 'Added by', 'notifycrew' ), $reminder->member_email ),
				);
			}
		} elseif ( '' !== $reminder->member_email ) {
			$fields[] = array(
				'type' => 'mrkdwn',
				'text' => sprintf( "*%s*\n%s", __( 'Added by', 'notifycrew' ), $reminder->member_email ),
			);
		}

		$payload = array(
			'text'   => sprintf( '%s:bell: %s', $text_prefix, $reminder->title ),
			'blocks' => array(
				array(
					'type' => 'header',
					'text' => array(
						'type'  => 'plain_text',
						'text'  => self::fit_text( sprintf( ':bell: %s', $reminder->title ), self::MAX_HEADER ),
						'emoji' => true,
					),
				),
				array(
					'type'   => 'section',
					'fields' => $fields,
				),
			),
		);

		if ( '' !== $channel ) {
			$payload['channel'] = $channel;
		}

		if ( '' !== $link_block ) {
			$payload['blocks'][] = array(
				'type' => 'section',
				'text' => array(
					'type' => 'mrkdwn',
					'text' => $link_block,
				),
			);
		}

		if ( '' !== $mention_tag ) {
			$payload['blocks'][] = array(
				'type' => 'section',
				'text' => array(
					'type' => 'mrkdwn',
					'text' => $mention_tag,
				),
			);
		}

		if ( ! empty( $reminder->comments ) ) {
			$payload['blocks'][] = array(
				'type' => 'section',
				'text' => array(
					'type' => 'mrkdwn',
					'text' => self::fit_text( sprintf( "*%s*\n%s", __( 'Notes', 'notifycrew' ), $reminder->comments ), self::MAX_SECTION ),
				),
			);
		}

		$username = $this->get_username();
		if ( '' !== $username ) {
			$payload['username'] = $username;
		}

		return $payload;
	}

	/**
	 * Length of a text the way Slack measures it (UTF-16 code units: an emoji counts as two).
	 *
	 * @param string $text Text.
	 * @return int
	 */
	public static function text_length( string $text ): int {
		return mb_strlen( $text, 'UTF-8' ) + (int) preg_match_all( '/[\x{10000}-\x{10FFFF}]/u', $text );
	}

	/**
	 * Shorten a text to fit a Slack limit, ending it with an ellipsis when cut.
	 *
	 * Slack rejects the whole message when one block is over its limit, so every
	 * user-written text is fitted before it goes into a block.
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum length (see text_length()).
	 * @return string
	 */
	public static function fit_text( string $text, int $max ): string {
		if ( self::text_length( $text ) <= $max ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, $max - 1, 'UTF-8' );
		while ( '' !== $cut && self::text_length( $cut ) > $max - 1 ) {
			$cut = mb_substr( $cut, 0, -1, 'UTF-8' );
		}
		return rtrim( $cut ) . '…';
	}

	/**
	 * Encrypt a setting value.
	 *
	 * @param string $value Plain text value.
	 * @return string
	 */
	private function encrypt( string $value ): string {
		$key    = defined( 'AUTH_KEY' ) ? AUTH_KEY : wp_salt();
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$key32  = substr( hash( 'sha256', $key, true ), 0, SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
		$cipher = sodium_crypto_secretbox( $value, $nonce, $key32 );
		return base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a setting value.
	 *
	 * @param string $encoded Encrypted value.
	 * @return string
	 */
	private function decrypt( string $encoded ): string {
		try {
			$key     = defined( 'AUTH_KEY' ) ? AUTH_KEY : wp_salt();
			$key32   = substr( hash( 'sha256', $key, true ), 0, SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
			$decoded = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $decoded ) {
				return '';
			}
			$nonce  = substr( $decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = substr( $decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, $key32 );
			return false !== $plain ? $plain : '';
		} catch ( \Exception $e ) {
			return '';
		}
	}
}
