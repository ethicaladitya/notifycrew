<?php
/**
 * Discord delivery service (incoming webhooks).
 *
 * @package Aditya\NotifyCrew
 */

namespace Aditya\NotifyCrew\Services;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aditya\NotifyCrew\Crypto;
use Aditya\NotifyCrew\Models\Reminder;
use Aditya\NotifyCrew\Time;

/**
 * Class Discord_Service
 */
class Discord_Service {

	/** Encrypted webhook option key. */
	const WEBHOOK_OPTION = 'ncrw_discord_webhook';

	/** Last "Send test message" error, shown once on the settings page. */
	const TEST_ERROR_OPTION = 'ncrw_discord_test_error';

	/** Discord embed limits (characters). */
	const MAX_TITLE       = 256;
	const MAX_DESCRIPTION = 4096;
	const MAX_FIELD       = 1024;
	const MAX_EMBED       = 6000;

	/** A 429 asking to wait this long or less is waited out and retried once in the same run. */
	const MAX_INLINE_WAIT = 5;

	/** Hosts Discord serves webhooks from. */
	const HOSTS = array( 'discord.com', 'discordapp.com', 'canary.discord.com', 'ptb.discord.com' );

	/**
	 * Singleton instance.
	 *
	 * @var Discord_Service|null
	 */
	private static $instance = null;

	/** @return Discord_Service */
	public static function get_instance(): Discord_Service {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	/**
	 * Whether a URL is a Discord webhook URL: https, a Discord host, /api[/vN]/webhooks/<id>/<token>, nothing else.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_valid_webhook( string $url ): bool {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) ) {
			return false;
		}
		foreach ( array( 'user', 'pass', 'port', 'query', 'fragment' ) as $extra ) {
			if ( isset( $parts[ $extra ] ) ) {
				return false;
			}
		}
		return in_array( strtolower( $parts['host'] ?? '' ), self::HOSTS, true )
			&& 1 === preg_match( '#^/api(/v\d+)?/webhooks/\d+/[A-Za-z0-9_-]+$#', $parts['path'] ?? '' );
	}

	/**
	 * Save the webhook URL encrypted; an empty URL removes it.
	 *
	 * @param string $url Webhook URL.
	 * @return true|\WP_Error
	 */
	public function save_webhook( string $url ) {
		$url = trim( $url );
		if ( '' === $url ) {
			delete_option( self::WEBHOOK_OPTION );
			return true;
		}
		if ( ! self::is_valid_webhook( $url ) ) {
			return new \WP_Error( 'discord_bad_webhook', __( 'That is not a Discord webhook URL. In Discord, open the channel settings > Integrations > Webhooks, then copy the webhook URL (it starts with https://discord.com/api/webhooks/).', 'notifycrew' ) );
		}
		update_option( self::WEBHOOK_OPTION, Crypto::encrypt( $url ), false );
		return true;
	}

	/**
	 * Decrypted webhook URL, or '' when none is saved or it can't be read.
	 *
	 * @return string
	 */
	public function get_webhook(): string {
		$encrypted = (string) get_option( self::WEBHOOK_OPTION, '' );
		return '' === $encrypted ? '' : Crypto::decrypt( $encrypted );
	}

	/** @return bool */
	public function has_webhook(): bool {
		return '' !== $this->get_webhook();
	}

	/**
	 * Whether a webhook is saved but can't be decrypted (the site's security keys changed).
	 *
	 * @return bool
	 */
	public function is_unreadable(): bool {
		$stored = (string) get_option( self::WEBHOOK_OPTION, '' );
		return '' !== $stored && '' === Crypto::decrypt( $stored );
	}

	/**
	 * Plain-language message for an unreadable saved webhook.
	 *
	 * @return string
	 */
	public static function unreadable_message(): string {
		return __( 'NotifyCrew can no longer read the saved Discord webhook URL, usually because the site\'s security keys (AUTH_KEY in wp-config.php) changed. Paste the webhook URL again under Reminders > Settings.', 'notifycrew' );
	}

	/**
	 * Send a reminder to Discord.
	 *
	 * @param Reminder $reminder         Reminder.
	 * @param string   $webhook_override A team's own webhook URL; '' uses the saved one.
	 * @return true|\WP_Error On a 429 the error data holds 'retry_after' (seconds).
	 */
	public function send( Reminder $reminder, string $webhook_override = '' ) {
		$team    = Team_Service::get_instance()->get( $reminder->team_id );
		$mention = $team ? (string) $team->slack_mention_tag : '';
		return $this->post( $this->build_payload( $reminder, $mention ), $webhook_override );
	}

	/**
	 * Send a free-form message (site alerts, test messages).
	 *
	 * @param string $title    Embed title.
	 * @param string $markdown Embed text in Discord markdown.
	 * @param int    $timeout  Seconds to wait for Discord.
	 * @return true|\WP_Error
	 */
	public function send_message( string $title, string $markdown, int $timeout = 15 ) {
		$embed = array( 'title' => Slack_Service::fit_text( $title, self::MAX_TITLE ) );
		if ( '' !== $markdown ) {
			$embed['description'] = Slack_Service::fit_text( $markdown, self::MAX_DESCRIPTION );
		}
		return $this->post( $this->wrap( $embed, '' ), '', $timeout );
	}

	/**
	 * Build the webhook payload for a reminder.
	 *
	 * @param Reminder $reminder Reminder.
	 * @param string   $mention  Team mention as stored ('@channel', '@here', or a Slack-only value that is dropped).
	 * @return array
	 */
	public function build_payload( Reminder $reminder, string $mention = '' ): array {
		// Discord renders <t:…:f> in each reader's own timezone, like Slack's <!date^…>.
		$timestamp = Time::utc_to_timestamp( (string) $reminder->remind_at );
		$fields    = array(
			array(
				'name'  => __( 'Scheduled', 'notifycrew' ),
				'value' => null !== $timestamp ? sprintf( '<t:%d:f>', $timestamp ) : Time::display( (string) $reminder->remind_at ),
			),
		);

		$link = self::http_url( $reminder->task_link );
		if ( '' !== $link ) {
			$fields[] = array(
				'name'  => __( 'Task/Ticket Link', 'notifycrew' ),
				'value' => Slack_Service::fit_text( $link, self::MAX_FIELD ),
			);
		}

		// Name only: Discord servers are often public, so a submitter's email never goes there.
		$user = $reminder->user_id > 0 ? get_userdata( $reminder->user_id ) : false;
		if ( $user && '' !== $user->display_name ) {
			$fields[] = array(
				'name'  => __( 'Added by', 'notifycrew' ),
				'value' => Slack_Service::fit_text( $user->display_name, self::MAX_FIELD ),
			);
		}

		$embed = array(
			'title'  => Slack_Service::fit_text( '🔔 ' . $reminder->title, self::MAX_TITLE ),
			'fields' => $fields,
		);
		if ( '' !== $link && strlen( $link ) <= 2000 ) {
			$embed['url'] = $link;
		}
		if ( null !== $timestamp ) {
			$embed['timestamp'] = gmdate( 'c', $timestamp );
		}

		// Notes get whatever room the 6000-character embed cap leaves.
		if ( '' !== trim( $reminder->comments ) ) {
			$used = Slack_Service::text_length( $embed['title'] );
			foreach ( $fields as $field ) {
				$used += Slack_Service::text_length( $field['name'] ) + Slack_Service::text_length( $field['value'] );
			}
			$room = min( self::MAX_DESCRIPTION, self::MAX_EMBED - $used );
			if ( $room > 1 ) {
				$embed['description'] = Slack_Service::fit_text( $reminder->comments, $room );
			}
		}

		$map = array(
			'@channel' => '@everyone',
			'@here'    => '@here',
		);
		return $this->wrap( $embed, $map[ $mention ] ?? '' );
	}

	/**
	 * Wrap one embed into a payload: mention line, no pings except the chosen one, username.
	 *
	 * @param array  $embed   Embed.
	 * @param string $mention '@everyone', '@here' or ''.
	 * @return array
	 */
	private function wrap( array $embed, string $mention ): array {
		$payload = array(
			'content'          => $mention,
			'embeds'           => array( $embed ),
			// An "@everyone" typed into a title or a crash message never pings anyone; only the team's own choice does.
			'allowed_mentions' => array( 'parse' => '' !== $mention ? array( 'everyone' ) : array() ),
		);
		$username = trim( Slack_Service::get_instance()->get_username() );
		if ( '' !== $username && mb_strlen( $username, 'UTF-8' ) <= 80 && ! preg_match( '/discord|clyde/i', $username ) ) {
			$payload['username'] = $username;
		}
		return $payload;
	}

	/**
	 * POST a payload to the webhook.
	 *
	 * @param array  $payload          Payload.
	 * @param string $webhook_override Webhook URL to use instead of the saved one.
	 * @param int    $timeout          Seconds to wait for Discord.
	 * @return true|\WP_Error
	 */
	private function post( array $payload, string $webhook_override = '', int $timeout = 15 ) {
		$webhook = '' !== $webhook_override ? $webhook_override : $this->get_webhook();
		if ( '' === $webhook ) {
			if ( '' === $webhook_override && $this->is_unreadable() ) {
				return new \WP_Error( 'ncrw_credential_unreadable', self::unreadable_message() );
			}
			return new \WP_Error( 'no_discord_webhook', __( 'Discord webhook URL is not configured.', 'notifycrew' ) );
		}
		// Checked again at send time, so a value written straight into the database can't point anywhere else.
		if ( ! self::is_valid_webhook( $webhook ) ) {
			return new \WP_Error( 'discord_bad_webhook', __( 'The saved Discord webhook URL is not valid. Paste it again under Reminders > Settings.', 'notifycrew' ) );
		}

		$args = array(
			'headers'     => array( 'Content-Type' => 'application/json' ),
			'body'        => wp_json_encode( $payload ),
			'timeout'     => $timeout,
			'redirection' => 0,
			'sslverify'   => true,
		);

		$retried = false;
		while ( true ) {
			$response = wp_remote_post( $webhook, $args );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 204 === $code || 200 === $code ) {
				return true;
			}
			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( 429 === $code ) {
				$wait = is_array( $body ) && isset( $body['retry_after'] ) ? (float) $body['retry_after'] : (float) wp_remote_retrieve_header( $response, 'retry-after' );
				$wait = max( 0.0, $wait );
				if ( ! $retried && $wait <= self::MAX_INLINE_WAIT ) {
					$retried = true;
					usleep( (int) ceil( $wait * 1000000 ) );
					continue;
				}
				return new \WP_Error(
					'discord_rate_limited',
					/* translators: %s: seconds */
					sprintf( __( 'Discord asked to wait %s seconds before the next message (rate limit).', 'notifycrew' ), number_format_i18n( $wait, 1 ) ),
					array( 'retry_after' => $wait )
				);
			}
			if ( 401 === $code || 404 === $code ) {
				return new \WP_Error( 'discord_webhook_gone', __( 'Discord says this webhook no longer exists: create a new one in Discord and paste it under Reminders > Settings.', 'notifycrew' ) );
			}
			$message = is_array( $body ) && ! empty( $body['message'] ) ? sanitize_text_field( (string) $body['message'] ) : '';
			return new \WP_Error(
				'discord_error',
				/* translators: 1: status code, 2: Discord's error message */
				sprintf( __( 'Discord returned HTTP %1$d: %2$s', 'notifycrew' ), $code, $message )
			);
		}
	}

	/**
	 * A link fit for an embed: http(s) only, else ''.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function http_url( string $url ): string {
		$url = esc_url_raw( trim( $url ), array( 'http', 'https' ) );
		return (string) $url;
	}
}
