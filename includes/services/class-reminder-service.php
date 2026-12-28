<?php
/**
 * Reminder service - team-scoped CRUD and worker lifecycle.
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
 * Class Reminder_Service
 */
class Reminder_Service {

	/** Max delivery attempts before terminal completion. */
	const MAX_ATTEMPTS = 5;

	/**
	 * Singleton instance.
	 *
	 * @var Reminder_Service|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance.
	 *
	 * @return Reminder_Service
	 */
	public static function get_instance(): Reminder_Service {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Recurrence calculation service.
	 *
	 * @var Recurrence_Service
	 */
	private $recurrence_service;

	/**
	 * Private constructor.
	 */
	private function __construct() {
		$this->recurrence_service = Recurrence_Service::get_instance();
	}

	/**
	 * Create reminder in a team.
	 *
	 * @param array $data Reminder payload.
	 * @return int|false
	 */
	public function create( array $data ) {
		global $wpdb;

		$team_id      = absint( $data['team_id'] ?? 0 );
		$user_id      = absint( $data['user_id'] ?? get_current_user_id() );
		$member_email = sanitize_email( (string) ( $data['member_email'] ?? '' ) );
		if ( ! Team_Service::get_instance()->user_can_access_team( $team_id, $user_id, $member_email ) ) {
			return false;
		}

		$recurrence = $this->sanitize_recurrence_fields( $data );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'ncrw_reminders',
			array_merge(
				array(
					'team_id'         => $team_id,
					'user_id'         => $user_id,
					'member_email'    => $member_email,
					'title'           => self::sanitize_title( (string) ( $data['title'] ?? '' ) ),
					'remind_at'       => sanitize_text_field( $data['remind_at'] ?? '' ),
					'task_link'       => esc_url_raw( $data['task_link'] ?? '' ),
					'comments'        => sanitize_textarea_field( $data['comments'] ?? '' ),
					'status'          => 'pending',
					'attempts'        => 0,
					'next_attempt_at' => null,
				),
				$recurrence
			),
			array_merge( array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' ), $this->recurrence_field_formats() )
		);

		if ( false === $inserted ) {
			return false;
		}

		$new_id = (int) $wpdb->insert_id;
		$this->log( $team_id, $new_id, 'created', __( 'Reminder created.', 'notifycrew' ) );
		return $new_id;
	}

	/**
	 * Get reminder by ID.
	 *
	 * @param int $id Reminder id.
	 * @return Reminder|null
	 */
	public function get( int $id ): ?Reminder {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}ncrw_reminders WHERE id = %d LIMIT 1",
				$id
			)
		);

		return $row ? Reminder::from_row( $row ) : null;
	}

	/**
	 * List reminders with team scoping.
	 *
	 * @param array $args Filters.
	 * @return Reminder[]
	 */
	public function get_list( array $args = array() ): array {
		global $wpdb;

		$defaults = array(
			'team_id'  => 0,
			'user_id'  => 0,
			'status'   => '',
			'per_page' => 20,
			'page'     => 1,
			'orderby'  => 'remind_at',
			'order'    => 'DESC',
		);
		$args     = wp_parse_args( $args, $defaults );

		$actor_user  = isset( $args['_actor_user_id'] ) ? absint( $args['_actor_user_id'] ) : get_current_user_id();
		$actor_email = sanitize_email( (string) ( $args['_actor_email'] ?? '' ) );
		$team_filter = absint( $args['team_id'] );

		$where  = ' WHERE 1=1';
		$values = array();

		if ( $team_filter > 0 ) {
			if ( ! Team_Service::get_instance()->user_can_access_team( $team_filter, $actor_user, $actor_email ) ) {
				return array();
			}
			$where   .= ' AND team_id = %d';
			$values[] = $team_filter;
		} elseif ( ! Team_Service::get_instance()->is_super_admin( $actor_user ) ) {
			$teams = Team_Service::get_instance()->get_teams_for_identity( $actor_user, $actor_email );
			if ( empty( $teams ) ) {
				return array();
			}
			$team_ids     = wp_list_pluck( $teams, 'id' );
			$placeholders = implode( ',', array_fill( 0, count( $team_ids ), '%d' ) );
			$where       .= " AND team_id IN ({$placeholders})";
			$values       = array_merge( $values, array_map( 'intval', $team_ids ) );
		}

		if ( ! empty( $args['status'] ) ) {
			$where   .= ' AND status = %s';
			$values[] = sanitize_key( $args['status'] );
		}

		if ( ! empty( $args['user_id'] ) ) {
			$where   .= ' AND user_id = %d';
			$values[] = absint( $args['user_id'] );
		}

		$allowed_columns = array( 'id', 'team_id', 'user_id', 'title', 'remind_at', 'status', 'attempts', 'created_at' );
		$orderby         = in_array( $args['orderby'], $allowed_columns, true ) ? $args['orderby'] : 'remind_at';
		$order           = 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC';
		$per_page        = max( 1, (int) $args['per_page'] );
		$offset          = ( max( 1, (int) $args['page'] ) - 1 ) * $per_page;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = "SELECT * FROM {$wpdb->prefix}ncrw_reminders {$where} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
		// phpcs:enable

		$values[] = $per_page;
		$values[] = $offset;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $values ) );
		return array_map( array( Reminder::class, 'from_row' ), $rows ? $rows : array() );
	}

	/**
	 * Count reminders with team scoping.
	 *
	 * @param array $args Count filters.
	 * @return int
	 */
	public function count( array $args = array() ): int {
		global $wpdb;

		$list_args = wp_parse_args(
			$args,
			array(
				'team_id' => 0,
				'user_id' => 0,
				'status'  => '',
			)
		);

		$actor_user  = isset( $list_args['_actor_user_id'] ) ? absint( $list_args['_actor_user_id'] ) : get_current_user_id();
		$actor_email = sanitize_email( (string) ( $list_args['_actor_email'] ?? '' ) );
		$where       = ' WHERE 1=1';
		$values      = array();

		$team_filter = absint( $list_args['team_id'] );
		if ( $team_filter > 0 ) {
			if ( ! Team_Service::get_instance()->user_can_access_team( $team_filter, $actor_user, $actor_email ) ) {
				return 0;
			}
			$where   .= ' AND team_id = %d';
			$values[] = $team_filter;
		} elseif ( ! Team_Service::get_instance()->is_super_admin( $actor_user ) ) {
			$teams = Team_Service::get_instance()->get_teams_for_identity( $actor_user, $actor_email );
			if ( empty( $teams ) ) {
				return 0;
			}
			$team_ids     = wp_list_pluck( $teams, 'id' );
			$placeholders = implode( ',', array_fill( 0, count( $team_ids ), '%d' ) );
			$where       .= " AND team_id IN ({$placeholders})";
			$values       = array_merge( $values, array_map( 'intval', $team_ids ) );
		}

		if ( ! empty( $list_args['status'] ) ) {
			$where   .= ' AND status = %s';
			$values[] = sanitize_key( $list_args['status'] );
		}
		if ( ! empty( $list_args['user_id'] ) ) {
			$where   .= ' AND user_id = %d';
			$values[] = absint( $list_args['user_id'] );
		}

		$sql = "SELECT COUNT(*) FROM {$wpdb->prefix}ncrw_reminders {$where}";
		if ( empty( $values ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			return (int) $wpdb->get_var( $sql );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $values ) );
	}

	/**
	 * Update reminder.
	 *
	 * @param int   $id Reminder id.
	 * @param array $data Update payload.
	 * @return bool
	 */
	public function update( int $id, array $data ): bool {
		global $wpdb;

		$reminder = $this->get( $id );
		if ( ! $reminder ) {
			return false;
		}

		$actor_user  = isset( $data['_actor_user_id'] ) ? absint( $data['_actor_user_id'] ) : get_current_user_id();
		$actor_email = sanitize_email( (string) ( $data['_actor_email'] ?? '' ) );

		if ( ! Team_Service::get_instance()->user_can_access_team( $reminder->team_id, $actor_user, $actor_email ) ) {
			return false;
		}

		$update = array();
		$format = array();

		if ( isset( $data['team_id'] ) ) {
			$new_team_id = absint( $data['team_id'] );
			if ( ! Team_Service::get_instance()->user_can_access_team( $new_team_id, $actor_user, $actor_email ) ) {
				return false;
			}
			$update['team_id'] = $new_team_id;
			$format[]          = '%d';
		}
		if ( isset( $data['title'] ) ) {
			$update['title'] = self::sanitize_title( (string) $data['title'] );
			$format[]        = '%s';
		}
		if ( isset( $data['remind_at'] ) ) {
			$update['remind_at'] = sanitize_text_field( $data['remind_at'] );
			$format[]            = '%s';
		}
		if ( isset( $data['task_link'] ) ) {
			$update['task_link'] = esc_url_raw( $data['task_link'] );
			$format[]            = '%s';
		}
		if ( isset( $data['comments'] ) ) {
			$update['comments'] = sanitize_textarea_field( $data['comments'] );
			$format[]           = '%s';
		}
		if ( isset( $data['member_email'] ) ) {
			$update['member_email'] = sanitize_email( (string) $data['member_email'] );
			$format[]               = '%s';
		}
		if ( isset( $data['status'] ) ) {
			$allowed = array( 'pending', 'sent', 'completed', 'failed' );
			$status  = sanitize_key( $data['status'] );
			if ( ! in_array( $status, $allowed, true ) ) {
				return false;
			}
			$update['status'] = $status;
			$format[]         = '%s';
		}
		if ( isset( $data['recurrence'] ) ) {
			$recurrence = $this->sanitize_recurrence_fields( $data );
			$formats    = $this->recurrence_field_formats();
			$update     = array_merge( $update, $recurrence );
			$format     = array_merge( $format, $formats );
		}

		if ( empty( $update ) ) {
			return false;
		}

		// Editing a failed reminder tries it again with the new values; moving a pending one starts its retries over.
		$rescheduled = isset( $update['remind_at'] ) && $update['remind_at'] !== $reminder->remind_at;
		if ( ! isset( $update['status'] ) && ( 'failed' === $reminder->status || ( 'pending' === $reminder->status && $rescheduled ) ) ) {
			$update['status']          = 'pending';
			$update['attempts']        = 0;
			$update['next_attempt_at'] = null;
			array_push( $format, '%s', '%d', '%s' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$wpdb->prefix . 'ncrw_reminders',
			$update,
			array( 'id' => $id ),
			$format,
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Sanitize a reminder title and keep it within the 255-character column.
	 *
	 * A longer title made the database insert fail; it is now shortened instead.
	 *
	 * @param string $title Raw title.
	 * @return string
	 */
	private static function sanitize_title( string $title ): string {
		return trim( mb_substr( sanitize_text_field( $title ), 0, 255, 'UTF-8' ) );
	}

	/**
	 * Sanitize and validate the 5 recurrence fields from raw input.
	 *
	 * @param array $data Raw reminder payload.
	 * @return array
	 */
	private function sanitize_recurrence_fields( array $data ): array {
		$allowed_recurrence = array( 'none', 'daily', 'weekly', 'monthly', 'custom' );
		$allowed_end_type   = array( 'none', 'occurrences', 'date' );

		$recurrence = sanitize_key( $data['recurrence'] ?? 'none' );
		if ( ! in_array( $recurrence, $allowed_recurrence, true ) ) {
			$recurrence = 'none';
		}

		$interval = absint( $data['recurrence_interval'] ?? 1 );
		$interval = min( 365, max( 1, $interval ) );

		$end_type = sanitize_key( $data['recurrence_end_type'] ?? 'none' );
		if ( ! in_array( $end_type, $allowed_end_type, true ) ) {
			$end_type = 'none';
		}

		$end_occurrences = null;
		if ( 'occurrences' === $end_type && ! empty( $data['recurrence_end_occurrences'] ) ) {
			$end_occurrences = max( 1, absint( $data['recurrence_end_occurrences'] ) );
		}

		$end_date = null;
		if ( 'date' === $end_type && ! empty( $data['recurrence_end_date'] ) ) {
			$end_date = sanitize_text_field( (string) $data['recurrence_end_date'] );
		}

		return array(
			'recurrence'                 => $recurrence,
			'recurrence_interval'        => $interval,
			'recurrence_end_type'        => $end_type,
			'recurrence_end_occurrences' => $end_occurrences,
			'recurrence_end_date'        => $end_date,
		);
	}

	/**
	 * $wpdb format placeholders matching sanitize_recurrence_fields() key order.
	 *
	 * @return string[]
	 */
	private function recurrence_field_formats(): array {
		return array( '%s', '%d', '%s', '%d', '%s' );
	}

	/**
	 * Delete reminder.
	 *
	 * @param int $id Reminder id.
	 * @return bool
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		$reminder = $this->get( $id );
		if ( ! $reminder ) {
			return false;
		}

		$current_user = get_current_user_id();
		if ( ! Team_Service::get_instance()->user_can_admin_team( $reminder->team_id, $current_user ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'ncrw_logs', array( 'reminder_id' => $id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->delete( $wpdb->prefix . 'ncrw_reminders', array( 'id' => $id ), array( '%d' ) );
		return false !== $result;
	}

	/**
	 * Queue retry immediately.
	 *
	 * @param int $id Reminder id.
	 * @return bool
	 */
	public function queue_retry( int $id ): bool {
		global $wpdb;

		$reminder = $this->get( $id );
		if ( ! $reminder ) {
			return false;
		}
		$failed = 'failed' === $reminder->status;
		if ( ! $failed && ( 'pending' !== $reminder->status || $reminder->attempts >= self::MAX_ATTEMPTS ) ) {
			return false;
		}

		if ( ! Team_Service::get_instance()->user_can_admin_team( $reminder->team_id ) ) {
			return false;
		}

		// A failed reminder gets a fresh set of attempts; its series already moved on when it failed.
		$data = $failed
			? array(
				'status'          => 'pending',
				'attempts'        => 0,
				'next_attempt_at' => gmdate( 'Y-m-d H:i:s' ),
			)
			: array( 'next_attempt_at' => gmdate( 'Y-m-d H:i:s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$wpdb->prefix . 'ncrw_reminders',
			$data,
			array( 'id' => $id ),
			$failed ? array( '%s', '%d', '%s' ) : array( '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Retrieve reminders that should be processed now, oldest first.
	 *
	 * @param int $limit Most rows to return (one cron run sends a bounded batch).
	 * @return Reminder[]
	 */
	public function get_due_for_processing( int $limit = 25 ): array {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT *
				 FROM {$wpdb->prefix}ncrw_reminders
				 WHERE status = 'pending'
				   AND remind_at <= %s
				   AND attempts < %d
				   AND (next_attempt_at IS NULL OR next_attempt_at <= %s)
				 ORDER BY remind_at ASC
				 LIMIT %d",
				$now,
				self::MAX_ATTEMPTS,
				$now,
				max( 1, $limit )
			)
		);

		return array_map( array( Reminder::class, 'from_row' ), $rows ? $rows : array() );
	}

	/**
	 * Claim a due reminder for sending, atomically.
	 *
	 * Pushes next_attempt_at into the future only if the row is still due and untouched since it was read, so
	 * two overlapping runs can never both send it. If the run dies mid-send, the claim expires and the reminder
	 * is retried; mark_sent() and mark_failed_attempt() replace it as soon as the send returns.
	 *
	 * @param Reminder $reminder       Reminder as read by get_due_for_processing().
	 * @param int      $claim_seconds  How long the claim holds.
	 * @return bool True when this run owns the reminder.
	 */
	public function claim( Reminder $reminder, int $claim_seconds ): bool {
		global $wpdb;

		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}ncrw_reminders
				 SET next_attempt_at = %s
				 WHERE id = %d
				   AND status = 'pending'
				   AND attempts = %d
				   AND (next_attempt_at IS NULL OR next_attempt_at <= %s)",
				gmdate( 'Y-m-d H:i:s', $now + max( 60, $claim_seconds ) ),
				$reminder->id,
				$reminder->attempts,
				gmdate( 'Y-m-d H:i:s', $now )
			)
		);

		return 1 === (int) $claimed;
	}

	/**
	 * Put a claimed reminder back for later without counting an attempt (Discord asked us to slow down).
	 *
	 * @param int $id      Reminder id.
	 * @param int $seconds Wait before it is due again.
	 */
	public function defer( int $id, int $seconds ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'ncrw_reminders',
			array( 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + max( 1, $seconds ) ) ),
			array(
				'id'     => $id,
				'status' => 'pending',
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
	}

	/**
	 * Mark reminder sent.
	 *
	 * @param int $id Reminder id.
	 */
	public function mark_sent( int $id ): void {
		global $wpdb;

		$reminder = $this->get( $id );
		if ( ! $reminder ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'ncrw_reminders',
			array(
				'status'          => 'sent',
				'next_attempt_at' => null,
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		$this->log( $reminder->team_id, $id, 'sent', __( 'Reminder sent.', 'notifycrew' ) );

		if ( 'none' !== $reminder->recurrence ) {
			$this->schedule_next_occurrence( $reminder );
		}
	}

	/**
	 * Create the next occurrence of a recurring reminder after it fires.
	 *
	 * @param Reminder $reminder The reminder that just fired.
	 */
	private function schedule_next_occurrence( Reminder $reminder ): void {
		// Step through the calendar in the site timezone so a 10:00 reminder stays at 10:00 across DST changes.
		$current = Time::utc_to_site_datetime( (string) $reminder->remind_at );
		if ( null === $current ) {
			return;
		}

		$interval = max( 1, $reminder->recurrence_interval );
		$next     = $this->recurrence_service->get_next_remind_at( $current, $reminder->recurrence, $interval );
		if ( null === $next ) {
			return;
		}
		$next->setTimezone( new \DateTimeZone( 'UTC' ) );

		$occurrence_count = $this->count_series_occurrences( $reminder );
		$should_end       = $this->recurrence_service->should_end(
			$occurrence_count,
			$reminder->recurrence_end_type,
			$reminder->recurrence_end_occurrences,
			$reminder->recurrence_end_date
		);
		if ( $should_end ) {
			return;
		}

		// An occurrence that failed already queued its next one when it failed; once retried (Retry Now or an edit)
		// and sent, it must not queue it again, even if that next occurrence was edited or moved meanwhile.
		// ponytail: a reminder that was one-off when it failed and made recurring later won't start a series; recreate it instead.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$failed_before = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}ncrw_logs WHERE reminder_id = %d AND event = 'failed' LIMIT 1",
				$reminder->id
			)
		);
		if ( $failed_before ) {
			return;
		}

		$new_id = $this->create(
			array(
				'team_id'                    => $reminder->team_id,
				'user_id'                    => $reminder->user_id,
				'member_email'               => $reminder->member_email,
				'title'                      => $reminder->title,
				'remind_at'                  => $next->format( 'Y-m-d H:i:s' ),
				'task_link'                  => $reminder->task_link,
				'comments'                   => $reminder->comments,
				'recurrence'                 => $reminder->recurrence,
				'recurrence_interval'        => $reminder->recurrence_interval,
				'recurrence_end_type'        => $reminder->recurrence_end_type,
				'recurrence_end_occurrences' => $reminder->recurrence_end_occurrences,
				'recurrence_end_date'        => $reminder->recurrence_end_date,
			)
		);

		if ( false === $new_id ) {
			return;
		}

		$this->log(
			$reminder->team_id,
			(int) $new_id,
			'auto_created',
			sprintf(
				/* translators: %d: source reminder ID this occurrence was auto-created from */
				__( 'Auto-created next occurrence from reminder #%d.', 'notifycrew' ),
				$reminder->id
			)
		);
	}

	/**
	 * Count how many reminders already belong to the same recurring series.
	 *
	 * Reminders are matched by team, title, and recurrence settings, since the
	 * schema does not track a dedicated parent/series identifier.
	 *
	 * @param Reminder $reminder Reference reminder.
	 * @return int
	 */
	private function count_series_occurrences( Reminder $reminder ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}ncrw_reminders
				 WHERE team_id = %d AND title = %s AND recurrence = %s AND recurrence_interval = %d
				   AND status IN ('sent','completed','failed')",
				$reminder->team_id,
				$reminder->title,
				$reminder->recurrence,
				$reminder->recurrence_interval
			)
		);

		return (int) $count;
	}

	/**
	 * Register failed attempt with backoff.
	 *
	 * @param int    $id Reminder id.
	 * @param string $reason Failure reason.
	 */
	public function mark_failed_attempt( int $id, string $reason = '' ): void {
		global $wpdb;

		$reminder = $this->get( $id );
		if ( ! $reminder ) {
			return;
		}

		$new_attempts = $reminder->attempts + 1;
		if ( $new_attempts >= self::MAX_ATTEMPTS ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->prefix . 'ncrw_reminders',
				array(
					'attempts'        => $new_attempts,
					'status'          => 'failed',
					'next_attempt_at' => null,
				),
				array( 'id' => $id ),
				array( '%d', '%s', '%s' ),
				array( '%d' )
			);

			// A failed occurrence must not end a recurring series: queue the next one as if it had been sent.
			// Before the 'failed' log below: schedule_next_occurrence() skips reminders that already have one.
			if ( 'none' !== $reminder->recurrence ) {
				$this->schedule_next_occurrence( $reminder );
			}

			$this->log(
				$reminder->team_id,
				$id,
				'failed',
				sprintf(
					/* translators: 1: attempts, 2: reason */
					__( 'Attempt %1$d failed. No more automatic retries. Reason: %2$s', 'notifycrew' ),
					$new_attempts,
					sanitize_text_field( $reason )
				)
			);
			$this->notify_admin_of_failure( $reminder, $new_attempts, $reason );
			return;
		}

		$delay_minutes = (int) pow( 2, $new_attempts );
		$next_attempt  = gmdate( 'Y-m-d H:i:s', time() + ( $delay_minutes * MINUTE_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'ncrw_reminders',
			array(
				'attempts'        => $new_attempts,
				'next_attempt_at' => $next_attempt,
			),
			array( 'id' => $id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		$this->log(
			$reminder->team_id,
			$id,
			'retry_scheduled',
			sprintf(
				/* translators: 1: attempts, 2: minutes, 3: reason */
				__( 'Attempt %1$d failed. Next attempt in %2$d minutes. Reason: %3$s', 'notifycrew' ),
				$new_attempts,
				$delay_minutes,
				sanitize_text_field( $reason )
			)
		);
	}

	/**
	 * Email the site admin when a reminder has run out of retries: at most one email an hour, so a Slack outage
	 * across many reminders doesn't flood the inbox (the Reminders list shows every failed one).
	 *
	 * @param \Aditya\NotifyCrew\Models\Reminder $reminder    The failing reminder.
	 * @param int                                $attempts    Total attempts so far.
	 * @param string                             $reason      Latest error message.
	 */
	private function notify_admin_of_failure( $reminder, int $attempts, string $reason ): void {
		$admin_email = get_option( 'admin_email' );
		if ( ! is_email( $admin_email ) || get_transient( 'ncrw_failure_email_sent' ) ) {
			return;
		}
		set_transient( 'ncrw_failure_email_sent', 1, HOUR_IN_SECONDS );

		$site_name     = get_bloginfo( 'name' );
		$settings_url  = add_query_arg( 'page', 'ncrw-settings', admin_url( 'admin.php' ) );
		$reminders_url = add_query_arg( 'page', 'ncrw-reminders', admin_url( 'admin.php' ) );

		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] NotifyCrew: Slack delivery failing', 'notifycrew' ), $site_name );

		$body = sprintf(
			/* translators: 1: reminder title, 2: reminder id, 3: attempts, 4: max, 5: error, 6: reminders url, 7: settings url */
			__( "A reminder failed to deliver to Slack %2\$d times and won't be retried automatically. Fix the error below, then use Retry Now next to it in the Reminders list (filter by Failed to see all of them).\n\nReminder : %1\$s (ID #%3\$d)\nAttempts : %2\$d / %4\$d\nLast error: %5\$s\n\nView reminders : %6\$s\nCheck Slack settings: %7\$s", 'notifycrew' ),
			$reminder->title,
			$attempts,
			$reminder->id,
			self::MAX_ATTEMPTS,
			$reason,
			$reminders_url,
			$settings_url
		);

		wp_mail( $admin_email, $subject, $body );
	}

	/**
	 * Add reminder log.
	 *
	 * @param int    $team_id Team id.
	 * @param int    $reminder_id Reminder id.
	 * @param string $event Event key.
	 * @param string $message Message.
	 */
	public function log( int $team_id, int $reminder_id, string $event, string $message ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$wpdb->prefix . 'ncrw_logs',
			array(
				'team_id'     => $team_id,
				'reminder_id' => $reminder_id,
				'event'       => sanitize_key( $event ),
				'message'     => sanitize_textarea_field( $message ),
			),
			array( '%d', '%d', '%s', '%s' )
		);
	}

	/**
	 * Return the most recent failure reason for a reminder, or empty string if none.
	 *
	 * @param int $reminder_id Reminder id.
	 * @return string
	 */
	public function get_last_failure_reason( int $reminder_id ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$message = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT message FROM {$wpdb->prefix}ncrw_logs
				 WHERE reminder_id = %d AND event IN ('retry_scheduled','completed','failed')
				 ORDER BY created_at DESC LIMIT 1",
				$reminder_id
			)
		);
		return (string) ( $message ?? '' );
	}

	/**
	 * List reminder logs.
	 *
	 * @param int $reminder_id Reminder id.
	 * @return array
	 */
	public function get_logs( int $reminder_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$logs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}ncrw_logs WHERE reminder_id = %d ORDER BY created_at DESC",
				$reminder_id
			)
		);
		return $logs ? $logs : array();
	}
}
