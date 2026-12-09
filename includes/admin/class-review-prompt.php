<?php
/**
 * Review prompt: after real success only (at least 5 reminders sent, the first at least 14 days ago), one
 * dismissible notice on NotifyCrew screens asks for a wordpress.org review. "Maybe later" works once (30 days),
 * "Don't ask again" and "Leave a review" stop it for good. Per user, never on other admin screens, never tied
 * to features.
 *
 * @package Aditya\NotifyCrew
 */

namespace Aditya\NotifyCrew\Admin;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Review_Prompt
 */
class Review_Prompt {

	/** Per-user meta: array( 'later' => timestamp the snooze ends, 'never' => 1 ). */
	const META = 'ncrw_review_prompt';

	/** Reminder sends needed before asking. */
	const MIN_SENT = 5;

	/** Days since the first send before asking. */
	const MIN_DAYS = 14;

	/** "Maybe later" length in days. */
	const LATER_DAYS = 30;

	/** Where "Leave a review" goes. */
	const REVIEW_URL = 'https://wordpress.org/support/plugin/notifycrew/reviews/#new-post';

	/**
	 * Singleton instance.
	 *
	 * @var Review_Prompt|null
	 */
	private static $instance = null;

	/**
	 * Cached usage for this request: array( 'sent' => int, 'first' => int timestamp or 0 ).
	 *
	 * @var array|null
	 */
	private $usage = null;

	/** @return Review_Prompt */
	public static function get_instance(): Review_Prompt {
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
		add_action( 'admin_post_ncrw_review_prompt', array( $this, 'handle_choice' ) );
	}

	/**
	 * Forget the cached usage (tests).
	 */
	public function reset_cache(): void {
		$this->usage = null;
	}

	/**
	 * How many reminders were sent, and when the first one was (UTC timestamp, 0 when none).
	 *
	 * @return array{sent:int,first:int}
	 */
	public function usage(): array {
		if ( null !== $this->usage ) {
			return $this->usage;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed query on our own table, NotifyCrew screens only.
		$row = $wpdb->get_row( "SELECT COUNT(*) AS sent, MIN(created_at) AS first_at FROM {$wpdb->prefix}ncrw_logs WHERE event = 'sent'" );

		$sent  = $row ? (int) $row->sent : 0;
		$first = ( $row && ! empty( $row->first_at ) ) ? strtotime( $row->first_at . ' UTC' ) : 0;

		$this->usage = array(
			'sent'  => $sent,
			'first' => false === $first ? 0 : (int) $first,
		);
		return $this->usage;
	}

	/**
	 * A delivery failed in the last 24 hours (the same window as the failure notice).
	 *
	 * @return bool
	 */
	private function recent_failure(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed query on our own table, NotifyCrew screens only.
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ncrw_logs WHERE event IN ('retry_scheduled','completed','failed') AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)" );
		return (int) $count > 0;
	}

	/**
	 * NotifyCrew has done real work on this site: enough sends, over enough time.
	 *
	 * @return bool
	 */
	public function has_real_success(): bool {
		$usage = $this->usage();
		return $usage['sent'] >= self::MIN_SENT
			&& $usage['first'] > 0
			&& $usage['first'] <= time() - self::MIN_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * The current user's choice so far.
	 *
	 * @return array{later:int,never:int}
	 */
	private function choice(): array {
		$saved = get_user_meta( get_current_user_id(), self::META, true );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'later' => isset( $saved['later'] ) ? (int) $saved['later'] : 0,
			'never' => ! empty( $saved['never'] ) ? 1 : 0,
		);
	}

	/**
	 * Whether to ask the current user now.
	 *
	 * @return bool
	 */
	public function should_show(): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		$choice = $this->choice();
		if ( $choice['never'] || $choice['later'] > time() ) {
			return false;
		}
		// Never on top of the setup checklist.
		if ( Onboarding::get_instance()->should_show() ) {
			return false;
		}
		// Never while Slack isn't working: not connected, a saved credential that can't be read, or a recent failure.
		if ( ! Onboarding::get_instance()->is_connected()
			|| '' !== \Aditya\NotifyCrew\Services\Slack_Service::get_instance()->unreadable_credential()
			|| $this->recent_failure() ) {
			return false;
		}
		return $this->has_real_success();
	}

	/**
	 * Handle "Leave a review", "Maybe later" and "Don't ask again" (current user only).
	 */
	public function handle_choice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'notifycrew' ), 403 );
		}
		check_admin_referer( 'ncrw_review_prompt', 'ncrw_review_prompt_nonce' );

		$choice = isset( $_POST['ncrw_choice'] ) ? sanitize_key( wp_unslash( $_POST['ncrw_choice'] ) ) : '';
		$saved  = $this->choice();

		// "Maybe later" works once: a second "later" (after the first snooze ended) means never. A stale "later" from
		// another tab while the snooze still runs changes nothing.
		if ( 'later' === $choice ) {
			if ( 0 === $saved['later'] ) {
				$saved['later'] = time() + self::LATER_DAYS * DAY_IN_SECONDS;
			} elseif ( $saved['later'] <= time() ) {
				$saved['never'] = 1;
			}
		} elseif ( in_array( $choice, array( 'never', 'review' ), true ) ) {
			$saved['never'] = 1;
		}
		update_user_meta( get_current_user_id(), self::META, $saved );

		if ( 'review' === $choice ) {
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- a fixed wordpress.org URL, never user input.
			wp_redirect( self::REVIEW_URL );
			exit;
		}

		$page = isset( $_POST['ncrw_return'] ) ? sanitize_key( wp_unslash( $_POST['ncrw_return'] ) ) : 'ncrw-reminders';
		$page = in_array( $page, Onboarding::PAGES, true ) ? $page : 'ncrw-reminders';
		wp_safe_redirect( add_query_arg( 'page', $page, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * The notice (NotifyCrew screens only).
	 *
	 * @param string $current_page The page it is shown on.
	 */
	public function render( string $current_page ): void {
		if ( ! $this->should_show() ) {
			return;
		}
		$sent   = $this->usage()['sent'];
		$button = function ( string $choice, string $label, string $css, bool $new_tab = false ) use ( $current_page ) {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ncrw-inline-form"<?php echo $new_tab ? ' target="_blank"' : ''; ?>>
				<input type="hidden" name="action" value="ncrw_review_prompt"/>
				<input type="hidden" name="ncrw_choice" value="<?php echo esc_attr( $choice ); ?>"/>
				<input type="hidden" name="ncrw_return" value="<?php echo esc_attr( $current_page ); ?>"/>
				<?php wp_nonce_field( 'ncrw_review_prompt', 'ncrw_review_prompt_nonce' ); ?>
				<button type="submit" class="<?php echo esc_attr( $css ); ?>"><?php echo esc_html( $label ); ?></button>
			</form>
			<?php
		};
		?>
		<div class="notice notice-info ncrw-review-prompt">
			<p>
				<strong><?php esc_html_e( 'Is NotifyCrew saving you time?', 'notifycrew' ); ?></strong>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of reminders sent, already formatted */
						_n( 'It has sent %s reminder to Slack for your team. A short review on wordpress.org helps other teams find it.', 'It has sent %s reminders to Slack for your team. A short review on wordpress.org helps other teams find it.', $sent, 'notifycrew' ),
						number_format_i18n( $sent )
					)
				);
				?>
			</p>
			<p class="ncrw-review-prompt__actions">
				<?php
				$button( 'review', __( 'Leave a review', 'notifycrew' ), 'button button-primary', true );
				$button( 'later', __( 'Maybe later', 'notifycrew' ), 'button' );
				$button( 'never', __( 'Don\'t ask again', 'notifycrew' ), 'button-link' );
				?>
			</p>
		</div>
		<?php
	}
}
