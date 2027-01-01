<?php
/**
 * Admin orchestrator — registers all admin menus and sub-pages.
 *
 * @package Aditya\NotifyCrew
 */

namespace Aditya\NotifyCrew\Admin;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aditya\NotifyCrew\Admin\Pages\Settings_Page;
use Aditya\NotifyCrew\Admin\Pages\Reminders_Page;
use Aditya\NotifyCrew\Admin\Pages\Teams_Page;
use Aditya\NotifyCrew\Services\Slack_Service;
use Aditya\NotifyCrew\Services\Discord_Service;
use Aditya\NotifyCrew\Crypto;

/**
 * Class Admin
 */
class Admin {

	/**
	 * Singleton instance.
	 *
	 * @var Admin|null
	 */
	private static $instance = null;

	/** @return Admin */
	public static function get_instance(): Admin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	/**
	 * Wire up admin hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu_pages' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_slack_failure_notice' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_unreadable_credential_notice' ) );
		add_action( 'admin_post_ncrw_dismiss_failure_notice', array( $this, 'handle_dismiss_failure_notice' ) );

		// Setup checklist, test message, activation notice, Plugins-screen link.
		Onboarding::get_instance()->register();

		// Review prompt after real success (NotifyCrew screens only).
		Review_Prompt::get_instance()->register();

		// Register sub-page handlers.
		Settings_Page::get_instance()->register();
		Reminders_Page::get_instance()->register();
		Teams_Page::get_instance()->register();
	}

	/** Per-user meta: created_at of the newest failure the user dismissed. */
	const FAILURE_DISMISSED_META = 'ncrw_failure_notice_dismissed';

	/**
	 * Whether the current screen is one of NotifyCrew's own admin pages.
	 *
	 * @return bool
	 */
	public static function is_plugin_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && (bool) preg_match( '/_page_ncrw-(reminders|add-reminder|teams|settings)$/', (string) $screen->id );
	}

	/**
	 * Newest Slack delivery failure in the last 24 hours, or null.
	 *
	 * @return object|null
	 */
	private function recent_failure() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_row(
			"SELECT reminder_id, message, created_at
			 FROM {$wpdb->prefix}ncrw_logs
			 WHERE event IN ('retry_scheduled','completed','failed')
			   AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
			 ORDER BY created_at DESC LIMIT 1"
		);
	}

	/**
	 * Show a notice if Slack sends have been failing in the last 24 hours: on NotifyCrew screens and the Dashboard
	 * only, until the user dismisses it; a newer failure shows it again.
	 */
	public function maybe_show_slack_failure_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! self::is_plugin_screen() && ! ( $screen && 'dashboard' === $screen->id ) ) {
			return;
		}

		$recent_failure = $this->recent_failure();
		if ( ! $recent_failure ) {
			return;
		}
		$dismissed = (string) get_user_meta( get_current_user_id(), self::FAILURE_DISMISSED_META, true );
		if ( '' !== $dismissed && strcmp( (string) $recent_failure->created_at, $dismissed ) <= 0 ) {
			return;
		}

		$settings_url = add_query_arg( 'page', 'ncrw-settings', admin_url( 'admin.php' ) );
		?>
		<div class="notice notice-error ncrw-failure-notice">
			<p>
				<strong><?php esc_html_e( 'NotifyCrew:', 'notifycrew' ); ?></strong>
				<?php esc_html_e( 'Recent delivery failures detected.', 'notifycrew' ); ?>
				&mdash; <em><?php echo esc_html( $recent_failure->message ); ?></em>
				&mdash; <a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Check Settings', 'notifycrew' ); ?></a>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ncrw_dismiss_failure_notice"/>
				<?php wp_nonce_field( 'ncrw_dismiss_failure_notice', 'ncrw_failure_nonce' ); ?>
				<p><button type="submit" class="button-link"><?php esc_html_e( 'Dismiss until the next failure', 'notifycrew' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Saved credentials that can no longer be decrypted (the site's security keys changed), as plain-language
	 * messages: Slack, the Discord webhook, and any team's own Discord webhook.
	 *
	 * @return string[]
	 */
	public static function unreadable_credentials(): array {
		$messages = array();
		$which    = Slack_Service::get_instance()->unreadable_credential();
		if ( '' !== $which ) {
			$messages[] = Slack_Service::unreadable_message( $which );
		}
		if ( Discord_Service::get_instance()->is_unreadable() ) {
			$messages[] = Discord_Service::unreadable_message();
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- small read on our own table, admin screens only.
		$teams = $wpdb->get_results( "SELECT name, discord_webhook FROM {$wpdb->prefix}ncrw_teams WHERE channel_type = 'discord' AND discord_webhook <> ''" );
		foreach ( (array) $teams as $team ) {
			if ( '' === Crypto::decrypt( (string) $team->discord_webhook ) ) {
				/* translators: %s: team name */
				$messages[] = sprintf( __( 'NotifyCrew can no longer read the Discord webhook URL saved for the team "%s", usually because the site\'s security keys changed. Paste it again on the Teams screen.', 'notifycrew' ), $team->name );
			}
		}
		return $messages;
	}

	/**
	 * Show a notice when a saved credential can no longer be decrypted (the site's security keys changed):
	 * on NotifyCrew screens and the Dashboard, until the credential is saved again.
	 */
	public function maybe_show_unreadable_credential_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! self::is_plugin_screen() && ! ( $screen && 'dashboard' === $screen->id ) ) {
			return;
		}
		$messages = self::unreadable_credentials();
		if ( array() === $messages ) {
			return;
		}
		$settings_url = add_query_arg( 'page', 'ncrw-settings', admin_url( 'admin.php' ) );
		?>
		<div class="notice notice-error ncrw-credential-notice">
			<?php foreach ( $messages as $message ) : ?>
				<p><strong><?php esc_html_e( 'NotifyCrew:', 'notifycrew' ); ?></strong> <?php echo esc_html( $message ); ?></p>
			<?php endforeach; ?>
			<p><a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Open Settings', 'notifycrew' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Dismiss the failure notice for the current user, up to the newest failure logged now.
	 */
	public function handle_dismiss_failure_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'notifycrew' ), 403 );
		}
		check_admin_referer( 'ncrw_dismiss_failure_notice', 'ncrw_failure_nonce' );

		$failure = $this->recent_failure();
		if ( $failure ) {
			update_user_meta( get_current_user_id(), self::FAILURE_DISMISSED_META, (string) $failure->created_at );
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	/**
	 * Register WordPress admin menu structure.
	 */
	public function add_menu_pages(): void {
		add_menu_page(
			__( 'NotifyCrew', 'notifycrew' ),
			__( 'Reminders', 'notifycrew' ),
			'manage_options',
			'ncrw-reminders',
			array( Reminders_Page::get_instance(), 'render' ),
			'dashicons-bell',
			56
		);

		add_submenu_page(
			'ncrw-reminders',
			__( 'All Reminders', 'notifycrew' ),
			__( 'All Reminders', 'notifycrew' ),
			'manage_options',
			'ncrw-reminders',
			array( Reminders_Page::get_instance(), 'render' )
		);

		add_submenu_page(
			'ncrw-reminders',
			__( 'Add Reminder', 'notifycrew' ),
			__( 'Add Reminder', 'notifycrew' ),
			'manage_options',
			'ncrw-add-reminder',
			array( Reminders_Page::get_instance(), 'render_add' )
		);

		add_submenu_page(
			'ncrw-reminders',
			__( 'Teams', 'notifycrew' ),
			__( 'Teams', 'notifycrew' ),
			'manage_options',
			'ncrw-teams',
			array( Teams_Page::get_instance(), 'render' )
		);

		add_submenu_page(
			'ncrw-reminders',
			__( 'Settings', 'notifycrew' ),
			__( 'Settings', 'notifycrew' ),
			'manage_options',
			'ncrw-settings',
			array( Settings_Page::get_instance(), 'render' )
		);
	}

	/**
	 * Enqueue admin-only CSS and JS on plugin pages.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		$plugin_pages = array(
			'toplevel_page_ncrw-reminders',
			'reminders_page_ncrw-add-reminder',
			'reminders_page_ncrw-teams',
			'reminders_page_ncrw-settings',
		);

		if ( ! in_array( $hook_suffix, $plugin_pages, true ) ) {
			return;
		}

		wp_enqueue_style(
			'ncrw-admin',
			NCRW_URL . 'assets/css/admin.css',
			array(),
			NCRW_VERSION
		);

		wp_enqueue_script(
			'ncrw-admin',
			NCRW_URL . 'assets/js/admin.js',
			array( 'jquery' ),
			NCRW_VERSION,
			true
		);

		wp_localize_script(
			'ncrw-admin',
			'ncrwAdmin',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'ncrw_admin_nonce' ),
				'restUrl'   => rest_url( 'ncrw/v1' ),
				'restNonce' => wp_create_nonce( 'wp_rest' ),
				'i18n'      => array(
					'confirmDelete' => __( 'Are you sure you want to delete this?', 'notifycrew' ),
					'confirmRetry'  => __( 'Queue this reminder for immediate retry?', 'notifycrew' ),
					'processing'    => __( 'Processing…', 'notifycrew' ),
					'success'       => __( 'Done!', 'notifycrew' ),
					'error'         => __( 'An error occurred. Please try again.', 'notifycrew' ),
				),
			)
		);
	}
}
