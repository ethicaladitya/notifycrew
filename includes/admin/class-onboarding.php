<?php
/**
 * Onboarding: the setup checklist, the "Send test message" button, the one-time activation notice
 * and the Settings link on the Plugins screen.
 *
 * @package Aditya\NotifyCrew
 */

namespace Aditya\NotifyCrew\Admin;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aditya\NotifyCrew\Services\Slack_Service;
use Aditya\NotifyCrew\Services\Discord_Service;
use Aditya\NotifyCrew\Services\Reminder_Service;

/**
 * Class Onboarding
 */
class Onboarding {

	/** Saved onboarding state: test_ok (timestamp of the last successful test message), done (timestamp). */
	const OPTION = 'ncrw_onboarding';

	/** Last test-message error: array( 'message' => string, 'time' => int ). */
	const TEST_ERROR_OPTION = 'ncrw_test_message_error';

	/** Per-user meta: the checklist was hidden by this user. */
	const HIDDEN_META = 'ncrw_checklist_hidden';

	/** Transient set on activation; the Plugins screen shows the welcome notice once. */
	const ACTIVATION_TRANSIENT = 'ncrw_activation_notice';

	/** Screens the checklist and the return redirect may use. */
	const PAGES = array( 'ncrw-reminders', 'ncrw-add-reminder', 'ncrw-teams', 'ncrw-settings' );

	/**
	 * Singleton instance.
	 *
	 * @var Onboarding|null
	 */
	private static $instance = null;

	/** @return Onboarding */
	public static function get_instance(): Onboarding {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	/**
	 * Wire up hooks.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'maybe_mark_existing_install' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_activation_notice' ) );
		add_action( 'admin_post_ncrw_send_test_message', array( $this, 'handle_test_message' ) );
		add_action( 'admin_post_ncrw_hide_checklist', array( $this, 'handle_hide_checklist' ) );
		add_filter( 'plugin_action_links_' . NCRW_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Called from the activation hook: a fresh state for the checklist and the one-time notice.
	 */
	public static function on_activate(): void {
		add_option(
			self::OPTION,
			array(
				'test_ok' => 0,
				'done'    => 0,
			),
			'',
			false
		);
		set_transient( self::ACTIVATION_TRANSIENT, 1, HOUR_IN_SECONDS );
	}

	/**
	 * Sites updating from 1.2.x never ran on_activate(). If they are already set up, don't show them the checklist.
	 */
	public function maybe_mark_existing_install(): void {
		if ( false !== get_option( self::OPTION, false ) ) {
			return;
		}
		$set_up = $this->was_working_before() && ( $this->team_count() > 0 || $this->is_put_to_work() );
		add_option(
			self::OPTION,
			array(
				'test_ok' => 0,
				'done'    => $set_up ? time() : 0,
			),
			'',
			false
		);
	}

	/**
	 * Before 1.3.0 no screen saved a default channel, so a bot-token site worked through team channels or the
	 * site-alerts channel. Count those as connected when deciding whether an upgraded site is already set up.
	 *
	 * @return bool
	 */
	private function was_working_before(): bool {
		if ( $this->is_connected() ) {
			return true;
		}
		$slack = Slack_Service::get_instance();
		if ( Slack_Service::MODE_BOT !== $slack->get_mode() || ! $slack->has_bot_token() ) {
			return false;
		}
		$options = get_option( 'ncrw_options', array() );
		if ( is_array( $options ) && ! empty( $options['alerts_channel'] ) ) {
			return true;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one COUNT on our own table, once per site.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ncrw_teams WHERE slack_channel <> ''" ) > 0;
	}

	/**
	 * Saved state with defaults.
	 *
	 * @return array{test_ok:int,done:int}
	 */
	private function state(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'test_ok' => isset( $saved['test_ok'] ) ? (int) $saved['test_ok'] : 0,
			'done'    => isset( $saved['done'] ) ? (int) $saved['done'] : 0,
		);
	}

	/**
	 * Update saved state.
	 *
	 * @param array $changes Keys to change.
	 */
	private function save_state( array $changes ): void {
		update_option( self::OPTION, array_merge( $this->state(), $changes ), false );
	}

	/**
	 * Slack or Discord is connected.
	 *
	 * @return bool
	 */
	public function is_connected(): bool {
		return $this->slack_connected() || Discord_Service::get_instance()->has_webhook();
	}

	/**
	 * Slack is connected for the selected mode: a webhook, or a bot token plus a default channel.
	 *
	 * @return bool
	 */
	private function slack_connected(): bool {
		$slack = Slack_Service::get_instance();
		if ( Slack_Service::MODE_BOT === $slack->get_mode() ) {
			return $slack->has_bot_token() && '' !== trim( $slack->get_channel() );
		}
		return $slack->has_webhook();
	}

	/**
	 * Something is set up to send: any reminder, or any site alert switched on.
	 *
	 * @return bool
	 */
	public function is_put_to_work(): bool {
		$options = get_option( 'ncrw_options', array() );
		$options = is_array( $options ) ? $options : array();
		if ( ! empty( $options['alerts_updates'] ) || ! empty( $options['alerts_fatal'] )
			|| ( isset( $options['alerts_auto_updates'] ) && 'off' !== $options['alerts_auto_updates'] ) ) {
			return true;
		}
		return Reminder_Service::get_instance()->count() > 0;
	}

	/**
	 * Number of teams on the site.
	 *
	 * @return int
	 */
	public function team_count(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one COUNT on our own table, admin screens only.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ncrw_teams" );
	}

	/**
	 * The three checklist steps and whether each is done.
	 *
	 * @return array<string,bool> connect, test, work.
	 */
	public function steps(): array {
		$connected = $this->is_connected();
		return array(
			'connect' => $connected,
			'test'    => $connected && $this->state()['test_ok'] > 0,
			'work'    => $this->is_put_to_work(),
		);
	}

	/**
	 * Whether the checklist should show for the current user.
	 *
	 * @return bool
	 */
	public function should_show(): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		if ( $this->state()['done'] > 0 ) {
			return false;
		}
		return ! get_user_meta( get_current_user_id(), self::HIDDEN_META, true );
	}

	/**
	 * Whether the checklist test goes to Discord: the first team (by id) uses Discord, or Slack isn't connected.
	 *
	 * @return bool
	 */
	private function test_uses_discord(): bool {
		if ( ! Discord_Service::get_instance()->has_webhook() ) {
			return false;
		}
		if ( ! $this->slack_connected() ) {
			return true;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed read on our own table, on a button press.
		return 'discord' === $wpdb->get_var( "SELECT channel_type FROM {$wpdb->prefix}ncrw_teams ORDER BY id ASC LIMIT 1" );
	}

	/**
	 * Remember a successful test message (the checklist's test step), from either service.
	 */
	public function record_test_success(): void {
		$this->save_state( array( 'test_ok' => time() ) );
		delete_option( self::TEST_ERROR_OPTION );
	}

	/**
	 * Send the test message and remember the result.
	 *
	 * @return true|\WP_Error
	 */
	public function send_test_message() {
		$slack = Slack_Service::get_instance();
		if ( $this->test_uses_discord() ) {
			$result = Discord_Service::get_instance()->send_message(
				__( 'NotifyCrew test message', 'notifycrew' ),
				__( 'NotifyCrew is connected. Reminders and site alerts sent to Discord will arrive in this channel.', 'notifycrew' )
			);
		} elseif ( ! $this->slack_connected() ) {
			if ( Slack_Service::MODE_BOT === $slack->get_mode() && $slack->has_bot_token() ) {
				$result = new \WP_Error( 'ncrw_no_default_channel', __( 'Add a default channel next to the bot token first, for example #general. The bot must be invited to that channel.', 'notifycrew' ) );
			} else {
				$result = new \WP_Error( 'ncrw_not_connected', __( 'Connect Slack or Discord first: paste a Slack incoming webhook URL (or a bot token and a default channel), or a Discord webhook URL, and save.', 'notifycrew' ) );
			}
		} else {
			$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
			$site = '' !== trim( $site ) ? $site : wp_parse_url( home_url(), PHP_URL_HOST );
			$site = str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), (string) $site );
			/* translators: %s: site name */
			$text   = sprintf( __( 'NotifyCrew is connected to %s. Reminders and site alerts will arrive here.', 'notifycrew' ), $site );
			$result = $slack->send_message( ':white_check_mark: ' . $text );
		}

		if ( true === $result ) {
			$this->record_test_success();
			return true;
		}

		update_option(
			self::TEST_ERROR_OPTION,
			array(
				'message' => is_wp_error( $result ) ? $result->get_error_message() : __( 'Unknown error.', 'notifycrew' ),
				'time'    => time(),
			),
			false
		);
		return is_wp_error( $result ) ? $result : new \WP_Error( 'ncrw_test_failed', __( 'Unknown error.', 'notifycrew' ) );
	}

	/**
	 * The admin page to return to after a form post (one of ours, else Settings).
	 *
	 * @return string
	 */
	private function return_url(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the callers verify the nonce first.
		$page = isset( $_POST['ncrw_return'] ) ? sanitize_key( wp_unslash( $_POST['ncrw_return'] ) ) : 'ncrw-settings';
		$page = in_array( $page, self::PAGES, true ) ? $page : 'ncrw-settings';
		return add_query_arg( 'page', $page, admin_url( 'admin.php' ) );
	}

	/**
	 * Handle "Send test message".
	 */
	public function handle_test_message(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'notifycrew' ), 403 );
		}
		check_admin_referer( 'ncrw_send_test_message', 'ncrw_test_message_nonce' );

		$result = $this->send_test_message();
		wp_safe_redirect( add_query_arg( 'ncrw_test_message', true === $result ? 'sent' : 'failed', $this->return_url() ) );
		exit;
	}

	/**
	 * Handle "Hide checklist" (current user only).
	 */
	public function handle_hide_checklist(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'notifycrew' ), 403 );
		}
		check_admin_referer( 'ncrw_hide_checklist', 'ncrw_hide_checklist_nonce' );

		update_user_meta( get_current_user_id(), self::HIDDEN_META, 1 );
		wp_safe_redirect( $this->return_url() );
		exit;
	}

	/**
	 * "Settings" link on the Plugins screen row.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ): array {
		$links = (array) $links;
		if ( current_user_can( 'manage_options' ) ) {
			array_unshift(
				$links,
				sprintf(
					'<a href="%s">%s</a>',
					esc_url( add_query_arg( 'page', 'ncrw-settings', admin_url( 'admin.php' ) ) ),
					esc_html__( 'Settings', 'notifycrew' )
				)
			);
		}
		return $links;
	}

	/**
	 * One notice after activation, on the Plugins screen only, shown once.
	 */
	public function maybe_show_activation_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! get_transient( self::ACTIVATION_TRANSIENT ) ) {
			return;
		}
		delete_transient( self::ACTIVATION_TRANSIENT );
		if ( ! $this->should_show() ) {
			return;
		}
		printf(
			'<div class="notice notice-info is-dismissible"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
			esc_html__( 'NotifyCrew is active.', 'notifycrew' ),
			esc_html__( 'Connect Slack or Discord and send your first message in about two minutes.', 'notifycrew' ),
			esc_url( add_query_arg( 'page', 'ncrw-settings', admin_url( 'admin.php' ) ) . '#ncrw-slack' ),
			esc_html__( 'Set it up', 'notifycrew' )
		);
	}

	/**
	 * The "Send test message" button as its own form.
	 *
	 * @param string $return_page Page to come back to.
	 * @param string $label       Button label.
	 * @param string $css         Button classes.
	 */
	public function render_test_form( string $return_page, string $label = '', string $css = 'button' ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ncrw-inline-form">
			<input type="hidden" name="action" value="ncrw_send_test_message"/>
			<input type="hidden" name="ncrw_return" value="<?php echo esc_attr( $return_page ); ?>"/>
			<?php wp_nonce_field( 'ncrw_send_test_message', 'ncrw_test_message_nonce' ); ?>
			<button type="submit" class="<?php echo esc_attr( $css ); ?>"><?php echo esc_html( '' !== $label ? $label : __( 'Send test message', 'notifycrew' ) ); ?></button>
		</form>
		<?php
	}

	/**
	 * Result of the last test message (after the redirect).
	 */
	public function render_test_result(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$flag = isset( $_GET['ncrw_test_message'] ) ? sanitize_key( wp_unslash( $_GET['ncrw_test_message'] ) ) : '';
		if ( 'sent' === $flag ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Test message sent. Check your channel.', 'notifycrew' ) . '</p></div>';
		} elseif ( 'failed' === $flag ) {
			$error = get_option( self::TEST_ERROR_OPTION, array() );
			$msg   = is_array( $error ) && ! empty( $error['message'] ) ? (string) $error['message'] : __( 'Unknown error.', 'notifycrew' );
			/* translators: %s: the reason Slack or NotifyCrew gave */
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( sprintf( __( 'The test message was not sent: %s', 'notifycrew' ), $msg ) ) . '</p></div>';
		}
	}

	/**
	 * The setup checklist (NotifyCrew screens only).
	 *
	 * @param string $current_page The page it is shown on.
	 */
	public function render_checklist( string $current_page ): void {
		if ( ! $this->should_show() ) {
			return;
		}
		$steps = $this->steps();
		if ( ! in_array( false, $steps, true ) ) {
			$this->save_state( array( 'done' => time() ) );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'NotifyCrew is set up: your chat is connected and your first messages are on their way. This checklist won\'t show again.', 'notifycrew' ) . '</p></div>';
			return;
		}

		$settings = add_query_arg( 'page', 'ncrw-settings', admin_url( 'admin.php' ) );
		$teams    = $this->team_count();
		$labels   = array(
			'connect' => __( 'Connect Slack or Discord', 'notifycrew' ),
			'test'    => __( 'Send a test message', 'notifycrew' ),
			'work'    => __( 'Put it to work: add a reminder or turn on site alerts', 'notifycrew' ),
		);
		?>
		<div class="ncrw-checklist" role="region" aria-label="<?php esc_attr_e( 'NotifyCrew setup', 'notifycrew' ); ?>">
			<h2><?php esc_html_e( 'Get your first message in two minutes', 'notifycrew' ); ?></h2>
			<ol>
				<?php foreach ( $labels as $key => $label ) : ?>
					<li class="<?php echo esc_attr( $steps[ $key ] ? 'is-done' : 'is-todo' ); ?>">
						<span class="ncrw-checklist__mark" aria-hidden="true"><?php echo esc_html( $steps[ $key ] ? "\u{2713}" : "\u{25CB}" ); ?></span>
						<strong><?php echo esc_html( $label ); ?></strong>
						<span class="screen-reader-text"><?php echo esc_html( $steps[ $key ] ? __( '(done)', 'notifycrew' ) : __( '(to do)', 'notifycrew' ) ); ?></span>
						<?php if ( 'connect' === $key && ! $steps['connect'] ) : ?>
							<div class="ncrw-checklist__body">
								<p><?php esc_html_e( 'Create an incoming webhook in Slack and paste its URL into NotifyCrew:', 'notifycrew' ); ?></p>
								<ol class="ncrw-checklist__how">
									<li>
										<?php
										printf(
											/* translators: %s: link to api.slack.com/apps */
											esc_html__( 'Open %s, click Create New App, then From scratch. Name it and pick your workspace.', 'notifycrew' ),
											'<a href="https://api.slack.com/apps" target="_blank" rel="noopener noreferrer">api.slack.com/apps</a>'
										);
										?>
									</li>
									<li><?php esc_html_e( 'Open Incoming Webhooks, switch it on, and click Add New Webhook to Workspace.', 'notifycrew' ); ?></li>
									<li><?php esc_html_e( 'Pick the channel, click Allow, and copy the URL (it starts with https://hooks.slack.com/services/).', 'notifycrew' ); ?></li>
									<li><?php esc_html_e( 'Paste it into Slack Webhook URL under Slack Integration in NotifyCrew\'s Settings, and save.', 'notifycrew' ); ?></li>
								</ol>
								<p class="description">
									<?php esc_html_e( 'Some workspaces need an admin to approve new apps.', 'notifycrew' ); ?>
									<a href="https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Slack\'s guide to incoming webhooks', 'notifycrew' ); ?></a>
								</p>
								<p>
									<?php esc_html_e( 'Using Discord instead? In your server, open the channel\'s settings, then Integrations, Webhooks, New Webhook, and copy its URL. Paste it under Discord in NotifyCrew\'s Settings.', 'notifycrew' ); ?>
									<?php if ( 'ncrw-settings' !== $current_page ) : ?>
										<a href="<?php echo esc_url( $settings . '#ncrw-discord' ); ?>"><?php esc_html_e( 'Go to Discord settings', 'notifycrew' ); ?></a>
									<?php endif; ?>
								</p>
								<?php if ( 'ncrw-settings' !== $current_page ) : ?>
									<p><a class="button button-primary" href="<?php echo esc_url( $settings . '#ncrw-slack' ); ?>"><?php esc_html_e( 'Go to Slack settings', 'notifycrew' ); ?></a></p>
								<?php endif; ?>
							</div>
						<?php elseif ( 'test' === $key && $steps['connect'] && ! $steps['test'] ) : ?>
							<div class="ncrw-checklist__body">
								<?php $this->render_test_form( $current_page, '', 'button button-primary' ); ?>
							</div>
						<?php elseif ( 'work' === $key && $steps['test'] && ! $steps['work'] ) : ?>
							<div class="ncrw-checklist__body">
								<p>
									<?php if ( 0 === $teams && 'ncrw-teams' !== $current_page ) : ?>
										<a class="button button-primary" href="<?php echo esc_url( add_query_arg( 'page', 'ncrw-teams', admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Create a team for reminders', 'notifycrew' ); ?></a>
									<?php elseif ( $teams > 0 ) : ?>
										<a class="button button-primary" href="<?php echo esc_url( add_query_arg( 'page', 'ncrw-add-reminder', admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Add a reminder', 'notifycrew' ); ?></a>
									<?php endif; ?>
									<a class="button" href="<?php echo esc_url( $settings . '#ncrw-site-alerts' ); ?>"><?php esc_html_e( 'Turn on site alerts', 'notifycrew' ); ?></a>
								</p>
								<?php if ( 0 === $teams ) : ?>
									<p class="description"><?php esc_html_e( 'Reminders belong to a team: a name, a Slack channel and who gets mentioned. Site alerts need no team.', 'notifycrew' ); ?></p>
								<?php endif; ?>
							</div>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ol>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ncrw-checklist__hide">
				<input type="hidden" name="action" value="ncrw_hide_checklist"/>
				<input type="hidden" name="ncrw_return" value="<?php echo esc_attr( $current_page ); ?>"/>
				<?php wp_nonce_field( 'ncrw_hide_checklist', 'ncrw_hide_checklist_nonce' ); ?>
				<button type="submit" class="button-link"><?php esc_html_e( 'Hide this checklist', 'notifycrew' ); ?></button>
			</form>
		</div>
		<?php
	}
}
