<?php
/**
 * Admin settings page.
 *
 * @package Aditya\NotifyCrew
 */

namespace Aditya\NotifyCrew\Admin\Pages;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aditya\NotifyCrew\Admin\Onboarding;
use Aditya\NotifyCrew\Admin\Review_Prompt;
use Aditya\NotifyCrew\Services\Discord_Service;
use Aditya\NotifyCrew\Services\Slack_Service;
use Aditya\NotifyCrew\Services\Site_Alerts_Service;
use Aditya\NotifyCrew\Time;

/**
 * Class Settings_Page
 */
class Settings_Page {

	/** Settings group identifier. */
	const OPTION_GROUP = 'ncrw_settings';

	/** Option name for general settings. */
	const OPTION_NAME = 'ncrw_options';

	/**
	 * Singleton instance.
	 *
	 * @var Settings_Page|null
	 */
	private static $instance = null;

	/** @return Settings_Page */
	public static function get_instance(): Settings_Page {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_ncrw_save_slack_credentials', array( $this, 'handle_slack_save' ) );
		add_action( 'admin_post_ncrw_send_test_alert', array( $this, 'handle_test_alert' ) );
		add_action( 'admin_post_ncrw_save_discord', array( $this, 'handle_discord_save' ) );
		add_action( 'admin_post_ncrw_test_discord', array( $this, 'handle_discord_test' ) );
	}

	/**
	 * Register settings.
	 */
	public function register_settings(): void {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_NAME,
			array(
				'sanitize_callback' => array( $this, 'sanitize_options' ),
				'default'           => array(),
			)
		);

		add_settings_section( 'ncrw_general', __( 'General', 'notifycrew' ), '__return_false', 'ncrw-settings' );
		add_settings_field( 'timezone', __( 'Timezone', 'notifycrew' ), array( $this, 'field_timezone' ), 'ncrw-settings', 'ncrw_general', array( 'label_for' => 'ncrw_timezone' ) );
		add_settings_field( 'visibility', __( 'Reminder Visibility', 'notifycrew' ), array( $this, 'field_visibility' ), 'ncrw-settings', 'ncrw_general' );
		add_settings_field( 'allow_uninstall_cleanup', __( 'Data Cleanup', 'notifycrew' ), array( $this, 'field_allow_uninstall_cleanup' ), 'ncrw-settings', 'ncrw_general' );

		add_settings_section( 'ncrw_alerts', __( 'Site alerts', 'notifycrew' ), array( $this, 'section_alerts' ), 'ncrw-settings' );
		add_settings_field( 'alerts_destination', __( 'Send alerts to', 'notifycrew' ), array( $this, 'field_alerts_destination' ), 'ncrw-settings', 'ncrw_alerts', array( 'label_for' => 'ncrw_alerts_destination' ) );
		add_settings_field( 'alerts_updates', __( 'Updates available', 'notifycrew' ), array( $this, 'field_alerts_updates' ), 'ncrw-settings', 'ncrw_alerts' );
		add_settings_field( 'alerts_auto_updates', __( 'Automatic updates', 'notifycrew' ), array( $this, 'field_alerts_auto_updates' ), 'ncrw-settings', 'ncrw_alerts', array( 'label_for' => 'ncrw_alerts_auto_updates' ) );
		add_settings_field( 'alerts_fatal', __( 'Crashes', 'notifycrew' ), array( $this, 'field_alerts_fatal' ), 'ncrw-settings', 'ncrw_alerts' );
		add_settings_field( 'alerts_channel', __( 'Alert channel', 'notifycrew' ), array( $this, 'field_alerts_channel' ), 'ncrw-settings', 'ncrw_alerts', array( 'label_for' => 'ncrw_alerts_channel' ) );

		add_settings_section( 'ncrw_frontend', __( 'Frontend Reminder Intake', 'notifycrew' ), '__return_false', 'ncrw-settings' );
		add_settings_field( 'frontend_enabled', __( 'Enable Frontend Form', 'notifycrew' ), array( $this, 'field_frontend_enabled' ), 'ncrw-settings', 'ncrw_frontend' );
		add_settings_field( 'frontend_google_client_id', __( 'Google OAuth Client ID', 'notifycrew' ), array( $this, 'field_frontend_google_client_id' ), 'ncrw-settings', 'ncrw_frontend' );
		add_settings_field( 'frontend_allowed_domains', __( 'Allowed Email Domains', 'notifycrew' ), array( $this, 'field_frontend_allowed_domains' ), 'ncrw-settings', 'ncrw_frontend' );
		add_settings_field( 'frontend_api_key', __( 'Headless API Key', 'notifycrew' ), array( $this, 'field_frontend_api_key' ), 'ncrw-settings', 'ncrw_frontend' );
	}

	/**
	 * Sanitize options.
	 *
	 * @param mixed $input Raw settings.
	 * @return array
	 */
	public function sanitize_options( $input ): array {
		$output = array();

		if ( isset( $input['visibility'] ) ) {
			$allowed              = array( 'all', 'admin_only' );
			$output['visibility'] = in_array( $input['visibility'], $allowed, true ) ? $input['visibility'] : 'all';
		}

		$output['allow_uninstall_cleanup'] = ! empty( $input['allow_uninstall_cleanup'] ) ? 1 : 0;

		$output['timezone'] = Time::sanitize_setting( isset( $input['timezone'] ) ? (string) $input['timezone'] : '' );

		$output['alerts_updates']      = ! empty( $input['alerts_updates'] ) ? 1 : 0;
		$auto                          = isset( $input['alerts_auto_updates'] ) ? sanitize_key( (string) $input['alerts_auto_updates'] ) : 'off';
		$output['alerts_auto_updates'] = in_array( $auto, array( 'off', 'failures', 'all' ), true ) ? $auto : 'off';
		$output['alerts_fatal']        = ! is_multisite() && ! empty( $input['alerts_fatal'] ) ? 1 : 0;
		$destination                   = isset( $input['alerts_destination'] ) ? sanitize_key( (string) $input['alerts_destination'] ) : 'slack';
		$output['alerts_destination']  = in_array( $destination, array( 'slack', 'discord', 'both' ), true ) ? $destination : 'slack';
		$output['alerts_channel']      = isset( $input['alerts_channel'] ) ? sanitize_text_field( (string) $input['alerts_channel'] ) : '';

		$output['frontend_enabled'] = ! empty( $input['frontend_enabled'] ) ? 1 : 0;

		if ( isset( $input['frontend_google_client_id'] ) ) {
			$output['frontend_google_client_id'] = sanitize_text_field( $input['frontend_google_client_id'] );
		}

		$raw_domains                        = isset( $input['frontend_allowed_domains'] ) ? (string) $input['frontend_allowed_domains'] : 'example.com';
		$output['frontend_allowed_domains'] = $this->normalize_domain_list( $raw_domains );

		if ( isset( $input['frontend_api_key'] ) ) {
			$output['frontend_api_key'] = sanitize_text_field( (string) $input['frontend_api_key'] );
		}

		return $output;
	}

	/**
	 * Normalize domain list.
	 *
	 * @param string $raw Raw value.
	 * @return string
	 */
	private function normalize_domain_list( string $raw ): string {
		$parts   = preg_split( '/[\s,]+/', strtolower( $raw ) );
		$domains = array();

		foreach ( $parts as $part ) {
			$domain = trim( (string) $part );
			if ( '' === $domain ) {
				continue;
			}
			$domain = ltrim( $domain, '@' );
			$domain = preg_replace( '/[^a-z0-9.-]/', '', $domain );
			if ( '' === $domain || false === strpos( $domain, '.' ) ) {
				continue;
			}
			$domains[] = $domain;
		}

		if ( empty( $domains ) ) {
			$domains = array( 'example.com' );
		}

		return implode( ', ', array_values( array_unique( $domains ) ) );
	}

	/**
	 * Field renderer.
	 */
	public function field_visibility(): void {
		$options = get_option( self::OPTION_NAME, array() );
		$current = $options['visibility'] ?? 'all';
		?>
		<select name="<?php echo esc_attr( self::OPTION_NAME . '[visibility]' ); ?>">
			<option value="all" <?php selected( $current, 'all' ); ?>><?php esc_html_e( 'All Users', 'notifycrew' ); ?></option>
			<option value="admin_only" <?php selected( $current, 'admin_only' ); ?>><?php esc_html_e( 'Admins Only', 'notifycrew' ); ?></option>
		</select>
		<p class="description"><?php esc_html_e( 'Control who can see the reminders front-end.', 'notifycrew' ); ?></p>
		<?php
	}

	/**
	 * Field renderer.
	 */
	public function field_allow_uninstall_cleanup(): void {
		$options = get_option( self::OPTION_NAME, array() );
		$enabled = ! empty( $options['allow_uninstall_cleanup'] );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME . '[allow_uninstall_cleanup]' ); ?>" value="1" <?php checked( $enabled ); ?>/>
			<?php esc_html_e( 'Delete all plugin data when the plugin is uninstalled.', 'notifycrew' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Disabled by default. Enable this only if you explicitly want reminders, teams, logs, and plugin settings to be permanently removed on uninstall.', 'notifycrew' ); ?></p>
		<?php
	}

	/**
	 * Field renderer.
	 */
	public function field_frontend_enabled(): void {
		$options = get_option( self::OPTION_NAME, array() );
		$enabled = ! empty( $options['frontend_enabled'] );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME . '[frontend_enabled]' ); ?>" value="1" <?php checked( $enabled ); ?>/>
			<?php esc_html_e( 'Allow reminder submissions from frontend pages using Google Sign-In.', 'notifycrew' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Use shortcode [ncrw_frontend_reminder_form] on any page to render the portal.', 'notifycrew' ); ?></p>
		<?php
	}

	/**
	 * Field renderer.
	 */
	public function field_frontend_google_client_id(): void {
		$options   = get_option( self::OPTION_NAME, array() );
		$client_id = isset( $options['frontend_google_client_id'] ) ? (string) $options['frontend_google_client_id'] : '';
		?>
		<input type="text" class="regular-text" name="<?php echo esc_attr( self::OPTION_NAME . '[frontend_google_client_id]' ); ?>" value="<?php echo esc_attr( $client_id ); ?>" placeholder="paste-your-google-client-id"/>
		<p class="description"><?php esc_html_e( 'Required for Google Sign-In token validation.', 'notifycrew' ); ?></p>
		<?php
	}

	/**
	 * Field renderer.
	 */
	public function field_frontend_allowed_domains(): void {
		$options = get_option( self::OPTION_NAME, array() );
		$domains = isset( $options['frontend_allowed_domains'] ) ? (string) $options['frontend_allowed_domains'] : 'example.com';
		?>
		<input type="text" class="regular-text" name="<?php echo esc_attr( self::OPTION_NAME . '[frontend_allowed_domains]' ); ?>" value="<?php echo esc_attr( $domains ); ?>" placeholder="example.com"/>
		<p class="description"><?php esc_html_e( 'Comma-separated domains allowed to sign in.', 'notifycrew' ); ?></p>
		<?php
	}

	/**
	 * Field renderer.
	 */
	public function field_frontend_api_key(): void {
		$options = get_option( self::OPTION_NAME, array() );
		$api_key = isset( $options['frontend_api_key'] ) ? (string) $options['frontend_api_key'] : '';
		?>
		<input type="text" class="regular-text" name="<?php echo esc_attr( self::OPTION_NAME . '[frontend_api_key]' ); ?>" value="<?php echo esc_attr( $api_key ); ?>" placeholder="ncrw_live_xxxxxxxxx" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false"/>
		<p class="description"><?php esc_html_e( 'Required for external frontend proxy requests. Keep this secret and only store it in server-side environment variables.', 'notifycrew' ); ?></p>
		<?php
	}

	/**
	 * Field renderer: NotifyCrew's own timezone ('' = same as the site).
	 */
	public function field_timezone(): void {
		$current = Time::setting();
		$allowed = array(
			'optgroup' => array( 'label' => true ),
			'option'   => array(
				'value'    => true,
				'selected' => true,
			),
		);
		// A non-empty value that matches nothing stops wp_timezone_choice() adding its own "Select a city" placeholder.
		$choices = wp_timezone_choice( '' === $current ? 'ncrw-same-as-site' : $current, get_user_locale() );
		?>
		<select id="ncrw_timezone" name="<?php echo esc_attr( self::OPTION_NAME . '[timezone]' ); ?>">
			<option value="" <?php selected( $current, '' ); ?>>
				<?php
				/* translators: %s: the site's timezone, e.g. Asia/Kolkata */
				echo esc_html( sprintf( __( 'Same as site (%s)', 'notifycrew' ), wp_timezone_string() ) );
				?>
			</option>
			<?php echo wp_kses( $choices, $allowed ); ?>
		</select>
		<p class="description"><?php esc_html_e( 'The timezone reminder times are typed and shown in, on the admin screens and the team portal. Changing it does not move existing reminders: they still go out at the same moment. Slack always shows each reader their own local time.', 'notifycrew' ); ?></p>
		<?php
	}

	/**
	 * Section intro for Site alerts, with the test button and the last delivery error.
	 */
	public function section_alerts(): void {
		$last = get_option( Site_Alerts_Service::LAST_ERROR_OPTION, false );
		?>
		<span id="ncrw-site-alerts"></span>
		<p><?php esc_html_e( 'Get a message in Slack or Discord when this site needs updates, when automatic updates run or fail, and when a plugin or theme crashes the site. Alerts use the Slack and Discord connections on this page.', 'notifycrew' ); ?></p>
		<p>
			<button type="submit" class="button" form="ncrw-test-alert-form"><?php esc_html_e( 'Send test alert', 'notifycrew' ); ?></button>
		</p>
		<?php if ( is_array( $last ) && ! empty( $last['message'] ) ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: date and time, 2: the error message from Slack or Discord */
						__( 'The last alert could not be sent (%1$s): %2$s', 'notifycrew' ),
						wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['time'], Time::timezone() ),
						(string) $last['message']
					)
				);
				?>
			</p></div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Field renderer.
	 */
	public function field_alerts_updates(): void {
		$options = get_option( self::OPTION_NAME, array() );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME . '[alerts_updates]' ); ?>" value="1" <?php checked( ! empty( $options['alerts_updates'] ) ); ?>/>
			<?php esc_html_e( 'Send an alert when WordPress, a plugin or a theme has an update.', 'notifycrew' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Checked after WordPress looks for updates (twice a day). Each new version is announced once.', 'notifycrew' ); ?></p>
		<?php
	}

	/**
	 * Field renderer.
	 */
	public function field_alerts_auto_updates(): void {
		$options = get_option( self::OPTION_NAME, array() );
		$current = isset( $options['alerts_auto_updates'] ) ? (string) $options['alerts_auto_updates'] : 'off';
		?>
		<select id="ncrw_alerts_auto_updates" name="<?php echo esc_attr( self::OPTION_NAME . '[alerts_auto_updates]' ); ?>">
			<option value="off" <?php selected( $current, 'off' ); ?>><?php esc_html_e( 'Off', 'notifycrew' ); ?></option>
			<option value="failures" <?php selected( $current, 'failures' ); ?>><?php esc_html_e( 'Only when an update fails', 'notifycrew' ); ?></option>
			<option value="all" <?php selected( $current, 'all' ); ?>><?php esc_html_e( 'Every automatic update', 'notifycrew' ); ?></option>
		</select>
		<p class="description"><?php esc_html_e( 'Sent when WordPress finishes its background updates.', 'notifycrew' ); ?></p>
		<?php
	}

	/**
	 * Field renderer.
	 */
	public function field_alerts_fatal(): void {
		$options = get_option( self::OPTION_NAME, array() );
		if ( is_multisite() ) {
			?>
			<p class="description"><?php esc_html_e( 'Not available on multisite: WordPress turns off recovery mode there, so there is no crash notice to forward.', 'notifycrew' ); ?></p>
			<?php
			return;
		}
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME . '[alerts_fatal]' ); ?>" value="1" <?php checked( ! empty( $options['alerts_fatal'] ) ); ?>/>
			<?php esc_html_e( 'Send an alert when a plugin or theme causes a fatal error.', 'notifycrew' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Sent when WordPress emails the admin about the crash (at most once a day). The message includes the error, never the recovery-mode login link.', 'notifycrew' ); ?></p>
		<?php
	}

	/**
	 * Field renderer.
	 */
	public function field_alerts_channel(): void {
		$options = get_option( self::OPTION_NAME, array() );
		$channel = isset( $options['alerts_channel'] ) ? (string) $options['alerts_channel'] : '';
		?>
		<input type="text" id="ncrw_alerts_channel" class="regular-text" name="<?php echo esc_attr( self::OPTION_NAME . '[alerts_channel]' ); ?>" value="<?php echo esc_attr( $channel ); ?>" placeholder="#site-alerts"/>
		<p class="description"><?php esc_html_e( 'Slack only, used with a bot token. An incoming webhook always posts to the channel it was created for.', 'notifycrew' ); ?></p>
		<?php
	}

	/**
	 * Field renderer: where site alerts go.
	 */
	public function field_alerts_destination(): void {
		$options = get_option( self::OPTION_NAME, array() );
		$current = isset( $options['alerts_destination'] ) ? (string) $options['alerts_destination'] : 'slack';
		?>
		<select id="ncrw_alerts_destination" name="<?php echo esc_attr( self::OPTION_NAME . '[alerts_destination]' ); ?>">
			<option value="slack" <?php selected( $current, 'slack' ); ?>><?php esc_html_e( 'Slack', 'notifycrew' ); ?></option>
			<option value="discord" <?php selected( $current, 'discord' ); ?>><?php esc_html_e( 'Discord', 'notifycrew' ); ?></option>
			<option value="both" <?php selected( $current, 'both' ); ?>><?php esc_html_e( 'Slack and Discord', 'notifycrew' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Handle the Discord section: save, replace or remove the webhook URL.
	 */
	public function handle_discord_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'notifycrew' ), 403 );
		}
		check_admin_referer( 'ncrw_save_discord', 'ncrw_discord_nonce' );

		$discord = Discord_Service::get_instance();
		$webhook = sanitize_text_field( wp_unslash( $_POST['ncrw_discord_webhook'] ?? '' ) );
		if ( ! empty( $_POST['ncrw_discord_remove'] ) ) {
			$discord->save_webhook( '' );
			$flag = 'removed';
		} elseif ( '' === $webhook ) {
			$flag = 'kept';
		} else {
			$flag = true === $discord->save_webhook( $webhook ) ? 'saved' : 'invalid';
		}
		$this->redirect_discord( $flag );
	}

	/**
	 * Handle the Discord "Send test message" button.
	 */
	public function handle_discord_test(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'notifycrew' ), 403 );
		}
		check_admin_referer( 'ncrw_test_discord', 'ncrw_test_discord_nonce' );

		$result = Discord_Service::get_instance()->send_message(
			__( 'NotifyCrew test message', 'notifycrew' ),
			__( 'NotifyCrew is connected. Reminders and site alerts sent to Discord will arrive in this channel.', 'notifycrew' )
		);
		if ( is_wp_error( $result ) ) {
			update_option( Discord_Service::TEST_ERROR_OPTION, $result->get_error_message(), false );
			$this->redirect_discord( 'failed' );
		}
		delete_option( Discord_Service::TEST_ERROR_OPTION );
		\Aditya\NotifyCrew\Admin\Onboarding::get_instance()->record_test_success();
		$this->redirect_discord( 'sent' );
	}

	/**
	 * Back to the Discord section with a result flag.
	 *
	 * @param string $flag Result.
	 */
	private function redirect_discord( string $flag ): void {
		$url = add_query_arg(
			array(
				'page'         => 'ncrw-settings',
				'ncrw_discord' => $flag,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url . '#ncrw-discord' );
		exit;
	}

	/**
	 * Notice for the last Discord action.
	 */
	private function render_discord_result(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$flag     = isset( $_GET['ncrw_discord'] ) ? sanitize_key( wp_unslash( $_GET['ncrw_discord'] ) ) : '';
		$messages = array(
			'saved'   => array( 'success', __( 'Discord webhook saved.', 'notifycrew' ) ),
			'removed' => array( 'success', __( 'Discord webhook removed.', 'notifycrew' ) ),
			'kept'    => array( 'info', __( 'No new webhook URL was entered, so the saved one was kept.', 'notifycrew' ) ),
			'invalid' => array( 'error', __( 'That is not a Discord webhook URL. In Discord, open the channel settings > Integrations > Webhooks, then copy the webhook URL (it starts with https://discord.com/api/webhooks/).', 'notifycrew' ) ),
			'sent'    => array( 'success', __( 'Test message sent. Check your Discord channel.', 'notifycrew' ) ),
		);
		if ( 'failed' === $flag ) {
			$messages['failed'] = array(
				'error',
				/* translators: %s: Discord's error message */
				sprintf( __( 'The Discord test message could not be sent: %s', 'notifycrew' ), (string) get_option( Discord_Service::TEST_ERROR_OPTION, '' ) ),
			);
		}
		if ( ! isset( $messages[ $flag ] ) ) {
			return;
		}
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $messages[ $flag ][0] ), esc_html( $messages[ $flag ][1] ) );
	}

	/**
	 * The Discord connection form, with "Send test message".
	 */
	private function render_discord_section(): void {
		$discord    = Discord_Service::get_instance();
		$has_hook   = $discord->has_webhook();
		$unreadable = $discord->is_unreadable();
		?>
			<h2 id="ncrw-discord"><?php esc_html_e( 'Discord', 'notifycrew' ); ?></h2>
			<p>
				<?php if ( $unreadable ) : ?>
					<span class="ncrw-badge ncrw-badge--error"><?php esc_html_e( 'Saved webhook URL can no longer be read: paste it again', 'notifycrew' ); ?></span>
				<?php elseif ( $has_hook ) : ?>
					<span class="ncrw-badge ncrw-badge--success"><?php esc_html_e( 'Discord webhook configured', 'notifycrew' ); ?></span>
				<?php else : ?>
					<span class="ncrw-badge ncrw-badge--warning"><?php esc_html_e( 'No Discord webhook configured', 'notifycrew' ); ?></span>
				<?php endif; ?>
			</p>
			<p><?php esc_html_e( 'Send reminders and site alerts to a Discord channel. Each team chooses Slack or Discord on the Teams screen, and a team can have its own Discord webhook.', 'notifycrew' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ncrw_save_discord"/>
				<?php wp_nonce_field( 'ncrw_save_discord', 'ncrw_discord_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ncrw_discord_webhook"><?php esc_html_e( 'Discord Webhook URL', 'notifycrew' ); ?></label></th>
						<td>
							<input type="url" id="ncrw_discord_webhook" name="ncrw_discord_webhook" class="regular-text" placeholder="https://discord.com/api/webhooks/..." autocomplete="new-password" autocapitalize="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true"/>
							<p class="description"><?php esc_html_e( 'In Discord: channel settings > Integrations > Webhooks > New Webhook > Copy Webhook URL. Stored encrypted and never shown again. Leave empty to keep the current value.', 'notifycrew' ); ?></p>
							<?php if ( $has_hook || $unreadable ) : ?>
								<p><label><input type="checkbox" name="ncrw_discord_remove" value="1"/> <?php esc_html_e( 'Remove the saved Discord webhook', 'notifycrew' ); ?></label></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Discord Webhook', 'notifycrew' ) ); ?>
			</form>
			<?php if ( $has_hook ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="ncrw_test_discord"/>
					<?php wp_nonce_field( 'ncrw_test_discord', 'ncrw_test_discord_nonce' ); ?>
					<p><?php esc_html_e( 'Check the connection: NotifyCrew posts a short message to your Discord channel.', 'notifycrew' ); ?></p>
					<?php submit_button( __( 'Send test message', 'notifycrew' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		<?php
	}

	/**
	 * Handle the "Send test alert" button.
	 */
	public function handle_test_alert(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'notifycrew' ), 403 );
		}
		check_admin_referer( 'ncrw_send_test_alert', 'ncrw_test_alert_nonce' );

		$result = Site_Alerts_Service::get_instance()->send_test();
		$args   = array(
			'page'      => 'ncrw-settings',
			'ncrw_test' => true === $result ? 'sent' : 'failed',
		);
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Handle Slack credential save.
	 */
	public function handle_slack_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'notifycrew' ), 403 );
		}
		check_admin_referer( 'ncrw_save_slack_credentials', 'ncrw_slack_nonce' );

		$mode      = sanitize_key( wp_unslash( $_POST['ncrw_slack_mode'] ?? Slack_Service::MODE_WEBHOOK ) );
		$webhook   = sanitize_text_field( wp_unslash( $_POST['ncrw_slack_webhook'] ?? '' ) );
		$bot_token = sanitize_text_field( wp_unslash( $_POST['ncrw_slack_bot_token'] ?? '' ) );
		$username  = sanitize_text_field( wp_unslash( $_POST['ncrw_slack_username'] ?? '' ) );
		$channel   = sanitize_text_field( wp_unslash( $_POST['ncrw_slack_channel'] ?? '' ) );

		$slack = Slack_Service::get_instance();
		$slack->save_mode( $mode );
		if ( '' !== $webhook ) {
			if ( ! filter_var( $webhook, FILTER_VALIDATE_URL ) ) {
				add_settings_error( 'ncrw_slack', 'invalid_webhook', __( 'Please enter a valid Slack webhook URL.', 'notifycrew' ), 'error' );
				set_transient( 'settings_errors', get_settings_errors(), 30 );
				wp_safe_redirect(
					add_query_arg(
						array(
							'page'       => 'ncrw-settings',
							'ncrw_error' => '1',
						),
						admin_url( 'admin.php' )
					)
				);
				exit;
			}
			$slack->save_webhook( $webhook );
		}
		if ( '' !== $bot_token ) {
			$slack->save_bot_token( $bot_token );
		}
		$slack->save_username( $username );
		$slack->save_channel( $channel );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'ncrw-settings',
					'updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Render page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'notifycrew' ) );
		}

		$onboarding = Onboarding::get_instance();
		$connected  = $onboarding->is_connected();
		?>
		<div class="wrap ncrw-wrap">
			<h1><?php esc_html_e( 'NotifyCrew - Settings', 'notifycrew' ); ?></h1>

			<?php if ( isset( $_GET['updated'] ) && '1' === $_GET['updated'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'notifycrew' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['ncrw_error'] ) && '1' === $_GET['ncrw_error'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<?php settings_errors( 'ncrw_slack' ); ?>
			<?php endif; ?>

			<?php if ( isset( $_GET['ncrw_test'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only. ?>
				<?php if ( 'sent' === $_GET['ncrw_test'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only. ?>
					<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Test alert sent. Check the channel your alerts go to.', 'notifycrew' ); ?></p></div>
				<?php else : ?>
					<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The test alert could not be sent. The reason is shown under Site alerts.', 'notifycrew' ); ?></p></div>
				<?php endif; ?>
			<?php endif; ?>
			<?php $onboarding->render_test_result(); ?>
			<?php $this->render_discord_result(); ?>
			<?php $onboarding->render_checklist( 'ncrw-settings' ); ?>
			<?php Review_Prompt::get_instance()->render( 'ncrw-settings' ); ?>

			<?php
			if ( ! $connected ) {
				$this->render_slack_section();
				echo '<hr/>';
				$this->render_discord_section();
				echo '<hr/>';
			}
			?>

			<form method="post" action="options.php">
				<?php
				settings_fields( self::OPTION_GROUP );
				do_settings_sections( 'ncrw-settings' );
				submit_button( __( 'Save Settings', 'notifycrew' ) );
				?>
			</form>
			<form id="ncrw-test-alert-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ncrw_send_test_alert"/>
				<?php wp_nonce_field( 'ncrw_send_test_alert', 'ncrw_test_alert_nonce' ); ?>
			</form>

			<?php
			if ( $connected ) {
				echo '<hr/>';
				$this->render_slack_section();
				echo '<hr/>';
				$this->render_discord_section();
			}
			?>
		</div>
		<?php
	}

	/**
	 * The Slack connection form, with the default channel and the "Send test message" button.
	 */
	private function render_slack_section(): void {
		$slack      = Slack_Service::get_instance();
		$mode       = $slack->get_mode();
		$has_hook   = $slack->has_webhook();
		$has_token  = $slack->has_bot_token();
		$connected  = Onboarding::get_instance()->is_connected();
		$unreadable = $slack->unreadable_credential();
		?>
			<h2 id="ncrw-slack"><?php esc_html_e( 'Slack Integration', 'notifycrew' ); ?></h2>
			<p>
				<?php if ( '' !== $unreadable ) : ?>
					<span class="ncrw-badge ncrw-badge--error"><?php echo esc_html( 'bot_token' === $unreadable ? __( 'Saved bot token can no longer be read: paste it again', 'notifycrew' ) : __( 'Saved webhook URL can no longer be read: paste it again', 'notifycrew' ) ); ?></span>
				<?php elseif ( $connected ) : ?>
					<span class="ncrw-badge ncrw-badge--success"><?php esc_html_e( 'Slack credentials configured', 'notifycrew' ); ?></span>
				<?php elseif ( Slack_Service::MODE_BOT === $mode && $has_token ) : ?>
					<span class="ncrw-badge ncrw-badge--warning"><?php esc_html_e( 'Bot token saved: add a default channel', 'notifycrew' ); ?></span>
				<?php else : ?>
					<span class="ncrw-badge ncrw-badge--warning"><?php esc_html_e( 'No Slack credentials configured', 'notifycrew' ); ?></span>
				<?php endif; ?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ncrw_save_slack_credentials"/>
				<?php wp_nonce_field( 'ncrw_save_slack_credentials', 'ncrw_slack_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ncrw_slack_mode"><?php esc_html_e( 'Auth Mode', 'notifycrew' ); ?></label></th>
						<td>
							<select id="ncrw_slack_mode" name="ncrw_slack_mode">
								<option value="webhook" <?php selected( $mode, Slack_Service::MODE_WEBHOOK ); ?>><?php esc_html_e( 'Incoming Webhook', 'notifycrew' ); ?></option>
								<option value="bot" <?php selected( $mode, Slack_Service::MODE_BOT ); ?>><?php esc_html_e( 'Bot Token (chat.postMessage)', 'notifycrew' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Choose global Slack authentication mode.', 'notifycrew' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ncrw_slack_webhook"><?php esc_html_e( 'Slack Webhook URL', 'notifycrew' ); ?></label></th>
						<td>
							<input type="url" id="ncrw_slack_webhook" name="ncrw_slack_webhook" class="regular-text" placeholder="https://hooks.slack.com/services/..." autocomplete="new-password" autocapitalize="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true"/>
							<p class="description"><?php esc_html_e( 'Stored encrypted. Leave empty to keep current value.', 'notifycrew' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ncrw_slack_bot_token"><?php esc_html_e( 'Slack Bot Token', 'notifycrew' ); ?></label></th>
						<td>
							<input type="password" id="ncrw_slack_bot_token" name="ncrw_slack_bot_token" class="regular-text" placeholder="xoxb-..." autocomplete="new-password"/>
							<p class="description"><?php esc_html_e( 'Stored encrypted. Leave empty to keep current value.', 'notifycrew' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ncrw_slack_channel"><?php esc_html_e( 'Default channel', 'notifycrew' ); ?></label></th>
						<td>
							<input type="text" id="ncrw_slack_channel" name="ncrw_slack_channel" class="regular-text" value="<?php echo esc_attr( $slack->get_channel() ); ?>" placeholder="#general"/>
							<p class="description"><?php esc_html_e( 'Needed with a bot token: test messages and teams without their own channel post here. Invite the bot to the channel. An incoming webhook always posts to the channel it was created for.', 'notifycrew' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ncrw_slack_username"><?php esc_html_e( 'Bot Username', 'notifycrew' ); ?></label></th>
						<td>
							<input type="text" id="ncrw_slack_username" name="ncrw_slack_username" class="regular-text" value="<?php echo esc_attr( $slack->get_username() ); ?>" placeholder="reminder_bot"/>
							<p class="description"><?php esc_html_e( 'Optional display name override.', 'notifycrew' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Slack Credentials', 'notifycrew' ) ); ?>
			</form>
			<?php if ( $has_hook || $has_token ) : ?>
				<p><?php esc_html_e( 'Check the connection: NotifyCrew posts a short message to your channel.', 'notifycrew' ); ?></p>
				<?php Onboarding::get_instance()->render_test_form( 'ncrw-settings' ); ?>
			<?php endif; ?>
		<?php
	}
}
