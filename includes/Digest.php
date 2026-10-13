<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Weekly plain-text email digest of pages that need review.
 */
final class Digest {
	/**
	 * WP-Cron hook for the weekly digest.
	 *
	 * @var string
	 */
	const HOOK = 'aipluginfactory_cr_digest';

	/**
	 * Option holding the last digest run status.
	 *
	 * @var string
	 */
	const STATUS_OPTION = 'aipluginfactory_cr_digest_status';

	/**
	 * Register the cron callback and the schedule guard.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'admin_init', array( self::class, 'ensure_scheduled' ) );
	}

	/**
	 * Timestamp of the next configured weekday and hour in site time.
	 *
	 * @return int UTC timestamp of the next run.
	 */
	public static function next_timestamp(): int {
		$settings = Settings::get();
		$day = isset( $settings['digest_day'] ) ? (int) $settings['digest_day'] : 1;
		$hour = isset( $settings['digest_hour'] ) ? (int) $settings['digest_hour'] : 8;
		$zone = wp_timezone();
		$now = new \DateTimeImmutable( 'now', $zone );
		$candidate = $now->setTime( $hour, 0, 0 );
		while ( self::needs_later_day( $candidate, $now, $day ) ) {
			$advanced = $candidate->modify( '+1 day' );
			$candidate = $advanced->setTime( $hour, 0, 0 );
		}
		return $candidate->getTimestamp();
	}

	/**
	 * Whether a candidate run time is not a future configured slot.
	 *
	 * @param \DateTimeImmutable $candidate Candidate run time.
	 * @param \DateTimeImmutable $now Current time.
	 * @param int                $day Configured weekday number.
	 * @return bool True when another day must be tried.
	 */
	private static function needs_later_day( \DateTimeImmutable $candidate, \DateTimeImmutable $now, int $day ): bool {
		if ( (int) $candidate->format( 'w' ) !== $day ) {
			return true;
		}
		return $candidate <= $now;
	}

	/**
	 * Rebuild the weekly schedule from the current settings.
	 *
	 * @return void
	 */
	public static function reschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		$settings = Settings::get();
		if ( empty( $settings['digest_enabled'] ) ) {
			return;
		}
		wp_schedule_event( self::next_timestamp(), 'weekly', self::HOOK );
	}

	/**
	 * Make sure the digest is scheduled exactly when enabled.
	 *
	 * @return void
	 */
	public static function ensure_scheduled(): void {
		if ( ! is_admin() ) {
			return;
		}
		$settings = Settings::get();
		$enabled = ! empty( $settings['digest_enabled'] );
		$next = wp_next_scheduled( self::HOOK );
		if ( $enabled ) {
			if ( $next === false ) {
				wp_schedule_event( self::next_timestamp(), 'weekly', self::HOOK );
			}
			return;
		}
		if ( $next !== false ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * Remove every scheduled digest run.
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Send one digest email per recipient and store the run status.
	 *
	 * @return array Last-run status with sent, failed and item counts.
	 */
	public static function run(): array {
		$rows = Queue::digest_items( 7, 500 );
		$grouped = self::group_rows( $rows );
		$sent = 0;
		$failed = 0;
		foreach ( $grouped as $email => $items ) {
			if ( ! is_array( $items ) ) {
				continue;
			}
			if ( $items === array() ) {
				continue;
			}
			$ok = self::send_digest( (string) $email, $items );
			if ( $ok ) {
				$sent = $sent + 1;
			} else {
				$failed = $failed + 1;
			}
		}
		$status = array(
			'last_run' => gmdate( 'Y-m-d H:i:s' ),
			'sent' => (int) $sent,
			'failed' => (int) $failed,
			'items' => count( $rows ),
		);
		update_option( self::STATUS_OPTION, $status, false );
		return $status;
	}

	/**
	 * Stored digest status plus the next scheduled run.
	 *
	 * @return array Status with last_run, sent, failed, items and next_run.
	 */
	public static function status(): array {
		$stored = get_option( self::STATUS_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$result = array();
		$result['last_run'] = self::stored_text( $stored, 'last_run' );
		$result['sent'] = self::stored_count( $stored, 'sent' );
		$result['failed'] = self::stored_count( $stored, 'failed' );
		$result['items'] = self::stored_count( $stored, 'items' );
		$next = wp_next_scheduled( self::HOOK );
		if ( $next === false ) {
			$result['next_run'] = 0;
		} else {
			$result['next_run'] = (int) $next;
		}
		return $result;
	}

	/**
	 * Stored text value with an empty default.
	 *
	 * @param array  $stored Stored status option.
	 * @param string $key Value key.
	 * @return string Stored text or empty string.
	 */
	private static function stored_text( array $stored, string $key ): string {
		if ( ! isset( $stored[ $key ] ) ) {
			return '';
		}
		return (string) $stored[ $key ];
	}

	/**
	 * Stored count value with a zero default.
	 *
	 * @param array  $stored Stored status option.
	 * @param string $key Value key.
	 * @return int Stored count or zero.
	 */
	private static function stored_count( array $stored, string $key ): int {
		if ( ! isset( $stored[ $key ] ) ) {
			return 0;
		}
		return (int) $stored[ $key ];
	}

	/**
	 * Send the digest preview to one user without touching the status.
	 *
	 * @param int $user_id Recipient user id.
	 * @return array Sent flag and human message.
	 */
	public static function send_test( int $user_id ): array {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return self::test_result( 0, __( 'That user does not exist.', 'evosolve-content-review' ) );
		}
		$email = isset( $user->user_email ) ? (string) $user->user_email : '';
		if ( $email === '' ) {
			return self::test_result( 0, __( 'That user has no email address.', 'evosolve-content-review' ) );
		}
		$rows = Queue::digest_items( 7, 500 );
		$items = self::owned_rows( $rows, $user_id );
		if ( $items === array() ) {
			$items = self::authored_rows( $rows, $user_id );
		}
		if ( $items === array() ) {
			return self::send_sample( $email );
		}
		$subject = self::subject_for( count( $items ) );
		$body = self::body_for( $items );
		$ok = wp_mail( self::strip_newlines( $email ), $subject, $body );
		if ( ! $ok ) {
			return self::test_result( 0, __( 'The test digest could not be sent.', 'evosolve-content-review' ) );
		}
		$message = sprintf(
			/* translators: %s: recipient email address. */
			__( 'Test digest sent to %s.', 'evosolve-content-review' ),
			$email
		);
		return self::test_result( 1, $message );
	}

	/**
	 * Build the send_test return array.
	 *
	 * @param int    $sent 0 or 1.
	 * @param string $message Translated human message.
	 * @return array Result array.
	 */
	private static function test_result( int $sent, string $message ): array {
		$value = 0;
		if ( $sent === 1 ) {
			$value = 1;
		}
		return array(
			'sent' => $value,
			'message' => $message,
		);
	}

	/**
	 * Group due rows by recipient email address.
	 *
	 * @param array $rows Digest rows with post, record and status info.
	 * @return array Email address to rows map.
	 */
	private static function group_rows( array $rows ): array {
		$fallback = self::fallback_email();
		$grouped = array();
		foreach ( $rows as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			if ( ! isset( $entry['post'] ) ) {
				continue;
			}
			$post = $entry['post'];
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			if ( ! self::is_due( $entry ) ) {
				continue;
			}
			$email = self::recipient_for( $entry, $post, $fallback );
			if ( $email === '' ) {
				continue;
			}
			if ( ! isset( $grouped[ $email ] ) ) {
				$grouped[ $email ] = array();
			}
			$grouped[ $email ][] = $entry;
		}
		return $grouped;
	}

	/**
	 * Whether a digest row still has a due date.
	 *
	 * @param array $entry Digest row.
	 * @return bool True when the row is due.
	 */
	private static function is_due( array $entry ): bool {
		if ( ! isset( $entry['status_info'] ) ) {
			return false;
		}
		if ( ! is_array( $entry['status_info'] ) ) {
			return false;
		}
		$due = isset( $entry['status_info']['due'] ) ? (string) $entry['status_info']['due'] : '';
		return $due !== '';
	}

	/**
	 * Recipient email for one row: owner or fallback contact.
	 *
	 * @param array    $entry Digest row.
	 * @param \WP_Post $post Row post.
	 * @param string   $fallback Fallback email address.
	 * @return string Recipient email or empty string.
	 */
	private static function recipient_for( array $entry, \WP_Post $post, string $fallback ): string {
		$owner = self::owner_of( $entry );
		if ( $owner > 0 ) {
			$address = self::owner_address( $owner, $post );
			if ( $address !== '' ) {
				return $address;
			}
		}
		return $fallback;
	}

	/**
	 * Owner id from a digest row.
	 *
	 * @param array $entry Digest row.
	 * @return int Owner user id.
	 */
	private static function owner_of( array $entry ): int {
		if ( ! isset( $entry['record'] ) ) {
			return 0;
		}
		if ( ! is_array( $entry['record'] ) ) {
			return 0;
		}
		if ( ! isset( $entry['record']['owner_id'] ) ) {
			return 0;
		}
		return (int) $entry['record']['owner_id'];
	}

	/**
	 * Email address of an owner who may still edit the post.
	 *
	 * @param int      $owner Owner user id.
	 * @param \WP_Post $post Row post.
	 * @return string Owner email or empty string.
	 */
	private static function owner_address( int $owner, \WP_Post $post ): string {
		$user = get_userdata( $owner );
		if ( ! $user instanceof \WP_User ) {
			return '';
		}
		if ( ! user_can( $owner, 'edit_post', $post->ID ) ) {
			return '';
		}
		$address = isset( $user->user_email ) ? (string) $user->user_email : '';
		return $address;
	}

	/**
	 * Fallback digest recipient from settings or the admin email.
	 *
	 * @return string Fallback email address.
	 */
	private static function fallback_email(): string {
		$settings = Settings::get();
		$custom = isset( $settings['digest_fallback'] ) ? (string) $settings['digest_fallback'] : '';
		if ( $custom !== '' ) {
			return $custom;
		}
		$admin = get_option( 'admin_email' );
		if ( is_string( $admin ) ) {
			return $admin;
		}
		return '';
	}

	/**
	 * Digest rows owned by one user.
	 *
	 * @param array $rows Digest rows.
	 * @param int   $user_id User id.
	 * @return array Owned rows.
	 */
	private static function owned_rows( array $rows, int $user_id ): array {
		$found = array();
		foreach ( $rows as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			if ( self::owner_of( $entry ) !== $user_id ) {
				continue;
			}
			$found[] = $entry;
		}
		return $found;
	}

	/**
	 * Due digest rows authored by one user.
	 *
	 * @param array $rows Digest rows.
	 * @param int   $user_id User id.
	 * @return array Authored rows.
	 */
	private static function authored_rows( array $rows, int $user_id ): array {
		$found = array();
		foreach ( $rows as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			if ( ! isset( $entry['post'] ) ) {
				continue;
			}
			$post = $entry['post'];
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			if ( (int) $post->post_author !== $user_id ) {
				continue;
			}
			$found[] = $entry;
		}
		return $found;
	}

	/**
	 * Send one digest email to a recipient.
	 *
	 * @param string $email Recipient email address.
	 * @param array  $items Digest rows for this recipient.
	 * @return bool True when wp_mail accepted the message.
	 */
	private static function send_digest( string $email, array $items ): bool {
		$to = self::strip_newlines( $email );
		if ( $to === '' ) {
			return false;
		}
		$subject = self::subject_for( count( $items ) );
		$body = self::body_for( $items );
		return (bool) wp_mail( $to, $subject, $body );
	}

	/**
	 * Send the "nothing due" sample message to one address.
	 *
	 * @param string $email Recipient email address.
	 * @return array Sent flag and human message.
	 */
	private static function send_sample( string $email ): array {
		$site = self::site_name();
		$raw_subject = sprintf(
			/* translators: %s: site name. */
			__( '[%s] Content review test', 'evosolve-content-review' ),
			$site
		);
		$subject = self::strip_newlines( $raw_subject );
		$lines = array();
		$lines[] = __( 'This is a test of the Content Review digest.', 'evosolve-content-review' );
		$lines[] = '';
		$lines[] = __( 'Nothing needs attention right now.', 'evosolve-content-review' );
		foreach ( self::footer_lines() as $line ) {
			$lines[] = $line;
		}
		$body = implode( "\n", $lines );
		$ok = wp_mail( self::strip_newlines( $email ), $subject, $body );
		if ( ! $ok ) {
			return self::test_result( 0, __( 'The test digest could not be sent.', 'evosolve-content-review' ) );
		}
		$message = sprintf(
			/* translators: %s: recipient email address. */
			__( 'Test digest sent to %s.', 'evosolve-content-review' ),
			$email
		);
		return self::test_result( 1, $message );
	}

	/**
	 * Decoded site name for email subjects and footers.
	 *
	 * @return string Site name.
	 */
	private static function site_name(): string {
		$raw = get_option( 'blogname' );
		if ( ! is_string( $raw ) ) {
			$raw = '';
		}
		return wp_specialchars_decode( $raw, ENT_QUOTES );
	}

	/**
	 * Digest subject with the item count.
	 *
	 * @param int $count Items for this recipient.
	 * @return string Plain-text subject.
	 */
	private static function subject_for( int $count ): string {
		$site = self::site_name();
		$text = sprintf(
			/* translators: 1: site name, 2: item count. */
			_n( '[%1$s] %2$d page needs review', '[%1$s] %2$d pages need review', $count, 'evosolve-content-review' ),
			$site,
			$count
		);
		return self::strip_newlines( $text );
	}

	/**
	 * Remove line breaks from email header values.
	 *
	 * @param string $value Raw header value.
	 * @return string Single-line value.
	 */
	private static function strip_newlines( string $value ): string {
		$clean = str_replace( array( "\r", "\n" ), '', $value );
		return trim( $clean );
	}

	/**
	 * Plain-text title for email bodies.
	 *
	 * @param string $title Raw post title.
	 * @return string Clean single-line title.
	 */
	private static function clean_title( string $title ): string {
		$stripped = wp_strip_all_tags( $title );
		$decoded = html_entity_decode( $stripped, ENT_QUOTES, 'UTF-8' );
		$flat = str_replace( array( "\r", "\n" ), ' ', $decoded );
		return trim( $flat );
	}

	/**
	 * Plain-text status words for one digest item.
	 *
	 * @param array $info Status summary from Reviews::status_for().
	 * @return string Status with due date.
	 */
	private static function status_text( array $info ): string {
		$status = isset( $info['status'] ) ? (string) $info['status'] : 'none';
		$due = isset( $info['due'] ) ? (string) $info['due'] : '';
		$days = isset( $info['days'] ) ? (int) $info['days'] : 0;
		if ( $status === 'overdue' ) {
			return self::overdue_text( $days, $due );
		}
		if ( $status === 'due_soon' ) {
			return self::due_soon_text( $days, $due );
		}
		if ( $due !== '' ) {
			return sprintf(
				/* translators: %s: due date. */
				__( 'Due %s', 'evosolve-content-review' ),
				$due
			);
		}
		return __( 'No schedule', 'evosolve-content-review' );
	}

	/**
	 * Plain-text words for an overdue item.
	 *
	 * @param int    $days Signed days until due.
	 * @param string $due Due Y-m-d date.
	 * @return string Status text.
	 */
	private static function overdue_text( int $days, string $due ): string {
		$count = abs( $days );
		if ( $count < 1 ) {
			$count = 1;
		}
		return sprintf(
			/* translators: 1: days overdue, 2: due date. */
			_n( 'Overdue by %1$d day (due %2$s)', 'Overdue by %1$d days (due %2$s)', $count, 'evosolve-content-review' ),
			$count,
			$due
		);
	}

	/**
	 * Plain-text words for an item due soon.
	 *
	 * @param int    $days Signed days until due.
	 * @param string $due Due Y-m-d date.
	 * @return string Status text.
	 */
	private static function due_soon_text( int $days, string $due ): string {
		if ( $days <= 0 ) {
			return sprintf(
				/* translators: %s: due date. */
				__( 'Due today (%s)', 'evosolve-content-review' ),
				$due
			);
		}
		return sprintf(
			/* translators: 1: days until due, 2: due date. */
			_n( 'Due in %1$d day (%2$s)', 'Due in %1$d days (%2$s)', $days, 'evosolve-content-review' ),
			$days,
			$due
		);
	}

	/**
	 * Plain-text digest body for one recipient.
	 *
	 * @param array $items Digest rows for this recipient.
	 * @return string Email body.
	 */
	private static function body_for( array $items ): string {
		$lines = array();
		foreach ( $items as $entry ) {
			foreach ( self::item_lines( $entry ) as $line ) {
				$lines[] = $line;
			}
		}
		foreach ( self::footer_lines() as $line ) {
			$lines[] = $line;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Body lines for one digest item.
	 *
	 * @param mixed $entry Digest row.
	 * @return array Status, title and URL lines.
	 */
	private static function item_lines( $entry ): array {
		if ( ! is_array( $entry ) ) {
			return array();
		}
		if ( ! isset( $entry['post'] ) ) {
			return array();
		}
		$post = $entry['post'];
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}
		$info = self::row_info( $entry );
		$title = self::clean_title( (string) $post->post_title );
		if ( $title === '' ) {
			$title = __( '(no title)', 'evosolve-content-review' );
		}
		$url = Admin::record_url( (int) $post->ID );
		$lines = array();
		$lines[] = self::status_text( $info ) . ': ' . $title;
		$lines[] = $url;
		$lines[] = '';
		return $lines;
	}

	/**
	 * Status info from a digest row.
	 *
	 * @param array $entry Digest row.
	 * @return array Status summary.
	 */
	private static function row_info( array $entry ): array {
		if ( ! isset( $entry['status_info'] ) ) {
			return array();
		}
		if ( ! is_array( $entry['status_info'] ) ) {
			return array();
		}
		return $entry['status_info'];
	}

	/**
	 * Footer lines explaining the digest and linking to settings.
	 *
	 * @return array Footer lines.
	 */
	private static function footer_lines(): array {
		$site = self::site_name();
		$url = Admin::url( array( 'tab' => 'settings' ) );
		$lines = array();
		$lines[] = '';
		$lines[] = sprintf(
			/* translators: %s: site name. */
			__( 'You are receiving this because you own these pages or are the fallback contact for Content Review on %s.', 'evosolve-content-review' ),
			$site
		);
		$lines[] = sprintf(
			/* translators: %s: settings URL. */
			__( 'Change reminder settings: %s', 'evosolve-content-review' ),
			$url
		);
		return $lines;
	}
}
