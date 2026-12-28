<?php
/**
 * Delivery: sends a reminder to its team's one destination (Slack or Discord).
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

/**
 * Class Delivery
 *
 * One destination per team, never both: a reminder that reached Slack but failed on Discord would be retried and
 * arrive in Slack twice.
 */
class Delivery {

	/**
	 * Send a reminder to its team's destination.
	 *
	 * @param Reminder $reminder Reminder.
	 * @return true|\WP_Error A Discord 429 carries 'retry_after' (seconds) in the error data.
	 */
	public static function send( Reminder $reminder ) {
		$team = Team_Service::get_instance()->get( $reminder->team_id );
		if ( ! $team || 'discord' !== $team->channel_type ) {
			return Slack_Service::get_instance()->send( $reminder );
		}

		$own = '';
		if ( '' !== $team->discord_webhook ) {
			$own = Crypto::decrypt( $team->discord_webhook );
			// Never fall back to the global webhook here: that would post this team's reminders into another channel.
			if ( '' === $own ) {
				return new \WP_Error(
					'ncrw_credential_unreadable',
					/* translators: %s: team name */
					sprintf( __( 'NotifyCrew can no longer read the Discord webhook URL saved for the team "%s", usually because the site\'s security keys (AUTH_KEY in wp-config.php) changed. Paste it again under Reminders > Teams.', 'notifycrew' ), $team->name )
				);
			}
		}
		return Discord_Service::get_instance()->send( $reminder, $own );
	}

	/**
	 * Which rate limit a reminder's send counts against: one per Discord webhook, '' for Slack.
	 *
	 * @param Reminder $reminder Reminder.
	 * @return string
	 */
	public static function throttle_key( Reminder $reminder ): string {
		$team = Team_Service::get_instance()->get( $reminder->team_id );
		if ( ! $team || 'discord' !== $team->channel_type ) {
			return '';
		}
		return '' !== $team->discord_webhook ? 'discord:team:' . $team->id : 'discord:global';
	}

	/**
	 * Seconds Discord asked to wait, when the error is a rate limit; null otherwise.
	 *
	 * @param mixed $result A send result.
	 * @return float|null
	 */
	public static function retry_after( $result ): ?float {
		if ( ! is_wp_error( $result ) || 'discord_rate_limited' !== $result->get_error_code() ) {
			return null;
		}
		$data = $result->get_error_data();
		return is_array( $data ) && isset( $data['retry_after'] ) ? (float) $data['retry_after'] : null;
	}
}
