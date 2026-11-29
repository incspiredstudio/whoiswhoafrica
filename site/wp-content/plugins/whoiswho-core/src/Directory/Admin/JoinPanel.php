<?php
/**
 * The "Sent through the Join form" panel on Edit profile (REQ-277, D-079). For a profile that came from /join it shows who sent
 * it (name, email, phone, whether it is them or someone they represent, their role), the city they typed, when it arrived,
 * the possible duplicates found then, and what happens next. While it is a draft the verifier can Publish it (the sender becomes
 * the owner, see Trust\JoinOwnership) or Decline it with a reason, which rejects the draft and emails the sender the reason.
 * Both need wiw_review_records. Staff only: nothing here is public.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Directory\Admin;

use WhoIsWho\Core\Directory\Join\JoinSubmission;
use WhoIsWho\Core\Import\Scan\ScanBlock;
use WhoIsWho\Core\Directory\State\PubState;
use WhoIsWho\Core\Platform\Admin\ActionGuard;
use WhoIsWho\Core\Platform\Admin\Request;
use WhoIsWho\Core\Platform\Admin\Ui\Form;
use WhoIsWho\Core\Platform\Mail\Events;
use WhoIsWho\Core\Platform\Mail\Notifier;
use WhoIsWho\Core\Review\Admin\PublishDraft;
use WhoIsWho\Core\Review\ReviewService;
use WhoIsWho\Core\Review\StateException;

/**
 * Join panel.
 */
final class JoinPanel {

	public const DECLINE    = 'wiw_join_decline';
	public const CAPABILITY = 'wiw_review_records';
	public const NOTICE_VAR = 'wiw_join';

	/**
	 * Register the Decline action, in the admin only.
	 */
	public static function hooks(): void {
		add_action(
			'init',
			static function (): void {
				if ( is_admin() ) {
					ActionGuard::register( self::DECLINE, self::CAPABILITY, array( self::class, 'handle_decline' ) );
				}
			},
			2
		);
	}

	/**
	 * Decline a Join form draft: reject it with the reason and email the sender. Back to the Profiles list with a notice.
	 *
	 * @param Request $request Request.
	 */
	public static function handle_decline( Request $request ): void {
		$code = self::decline( $request->int( 'profile_id' ), $request->text( 'reason' ), get_current_user_id() );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'           => ProfilesScreen::SCREEN,
					self::NOTICE_VAR => $code,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Decline one submission.
	 *
	 * @param int    $profile_id Profile.
	 * @param string $reason     Why; required, and sent to the sender.
	 * @param int    $actor      Verifier.
	 * @return string Notice code: declined, no_reason or refused.
	 */
	public static function decline( int $profile_id, string $reason, int $actor ): string {
		$reason     = trim( $reason );
		$submission = JoinSubmission::get( $profile_id );
		if ( '' === $reason ) {
			return 'no_reason';
		}
		if ( null === $submission || JoinSubmission::PENDING !== $submission['status'] ) {
			return 'refused';
		}
		try {
			( new ReviewService() )->reject( $profile_id, $reason, $actor );
		} catch ( StateException $e ) {
			unset( $e );
			return 'refused';
		}
		JoinSubmission::mark( $profile_id, JoinSubmission::DECLINED );
		Notifier::for_site()->send_to_record(
			Events::PROFILE_REJECTED,
			JoinSubmission::RECIPIENT_SOURCE,
			$profile_id,
			array(
				'id'     => $profile_id,
				'reason' => $reason,
			)
		);
		return 'declined';
	}

	/**
	 * The notice after a decline, for the Profiles screen.
	 */
	public static function notice(): string {
		$code  = Request::from_globals()->string( self::NOTICE_VAR );
		$words = array(
			'declined'  => array( 'success', __( 'Submission declined. The sender has been emailed the reason.', 'whoiswho' ) ),
			'no_reason' => array( 'error', __( 'Give a reason to decline. It is sent to the person.', 'whoiswho' ) ),
			'refused'   => array( 'error', __( 'That submission could not be declined. It may already be published or declined.', 'whoiswho' ) ),
		);
		if ( ! isset( $words[ $code ] ) ) {
			return '';
		}
		return '<div class="notice notice-' . esc_attr( $words[ $code ][0] ) . ' is-dismissible"><p>' . esc_html( $words[ $code ][1] ) . '</p></div>';
	}

	/**
	 * The panel, or an empty string for a profile that did not come from the Join form.
	 *
	 * @param int                  $id    Profile.
	 * @param array<string, mixed> $state State row.
	 */
	public static function html( int $id, array $state ): string {
		$sub = JoinSubmission::get( $id );
		if ( null === $sub ) {
			return '';
		}
		$who  = 'self' === $sub['relationship'] ? __( 'The person or organisation itself', 'whoiswho' ) : __( 'Someone who represents them', 'whoiswho' );
		$rows = array(
			__( 'Sent by', 'whoiswho' )       => $sub['name'],
			__( 'Email', 'whoiswho' )         => $sub['email'],
			__( 'Phone', 'whoiswho' )         => $sub['phone'],
			__( 'Who they are', 'whoiswho' )  => $who . ( '' !== $sub['role'] ? ' (' . $sub['role'] . ')' : '' ),
			__( 'City as typed', 'whoiswho' ) => $sub['city'],
			__( 'Sent on', 'whoiswho' )       => '' !== $sub['submitted_at'] ? get_date_from_gmt( $sub['submitted_at'], 'j M Y, H:i' ) : '',
			__( 'Status', 'whoiswho' )        => self::status( $sub['status'] ),
		);
		$body = '<table class="widefat striped wiw-kv"><tbody>';
		foreach ( $rows as $label => $value ) {
			if ( '' !== $value ) {
				$body .= '<tr><th scope="row">' . esc_html( (string) $label ) . '</th><td>' . esc_html( (string) $value ) . '</td></tr>';
			}
		}
		$body .= '</tbody></table>';
		$body .= self::matches( $sub['matches'], $id );
		$draft = in_array( (string) ( $state['pub_state'] ?? '' ), array( PubState::IMPORTED_NOT_PUBLIC, PubState::PUBLISHED_PENDING ), true );
		if ( $draft && JoinSubmission::PENDING === $sub['status'] && current_user_can( self::CAPABILITY ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- listed in config/capabilities.php.
			$body .= '<p class="wiw-help">' . esc_html__( 'Check the details and edit what is needed above. Publishing makes it live and makes the sender its owner: they get an email to set a password and can then suggest changes, which still come to a verifier.', 'whoiswho' ) . '</p>';
			$body .= '<p><a class="button button-primary" href="' . esc_url( PublishDraft::url( $id, ScanBlock::is_blocked( $id ) ) ) . '">' . esc_html__( 'Publish and make them the owner', 'whoiswho' ) . '</a></p>';
			$body .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wiw-form"><input type="hidden" name="action" value="' . esc_attr( self::DECLINE ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( ActionGuard::nonce_for( self::DECLINE ) ) . '" /><input type="hidden" name="profile_id" value="' . esc_attr( (string) $id ) . '" />';
			$body .= Form::textarea(
				'reason',
				__( 'Reason for declining', 'whoiswho' ),
				'',
				array(
					'id'       => 'wiw-join-reason',
					'rows'     => 2,
					'required' => true,
					'help'     => __( 'Sent to the person by email, so write it to them.', 'whoiswho' ),
				)
			);
			$body .= '<p><button class="button">' . esc_html__( 'Decline', 'whoiswho' ) . '</button></p></form>';
		}
		return Form::section(
			__( 'Sent through the Join form', 'whoiswho' ),
			$body,
			array(
				'level'       => 3,
				'class'       => 'wiw-card--panel',
				'description' => __( 'Private: only staff see who sent it.', 'whoiswho' ),
			)
		);
	}

	/**
	 * The status in words.
	 *
	 * @param string $status Status code.
	 */
	private static function status( string $status ): string {
		$words = array(
			JoinSubmission::PENDING      => __( 'Waiting for a verifier', 'whoiswho' ),
			JoinSubmission::OWNER        => __( 'Published; the sender owns it', 'whoiswho' ),
			JoinSubmission::CONTACT_ONLY => __( 'Published; the sender is kept as the contact (no owner account)', 'whoiswho' ),
			JoinSubmission::DECLINED     => __( 'Declined', 'whoiswho' ),
		);
		return $words[ $status ] ?? $status;
	}

	/**
	 * The possible duplicates found when it arrived, as links.
	 *
	 * @param int[] $matches Profile ids.
	 * @param int   $id      This profile.
	 */
	private static function matches( array $matches, int $id ): string {
		$links = array();
		foreach ( $matches as $match ) {
			if ( $match !== $id && false !== get_post_status( $match ) ) {
				$links[] = '<li><a href="' . esc_url( ProfileEditScreen::url( $match ) ) . '">' . esc_html( get_the_title( $match ) ) . '</a></li>';
			}
		}
		if ( array() === $links ) {
			return '<p class="wiw-help">' . esc_html__( 'No similar profile was found when it arrived.', 'whoiswho' ) . '</p>';
		}
		return '<div class="notice notice-warning inline"><p>' . esc_html__( 'Possible duplicates: these profiles have a similar name. If it is the same one, decline this and ask the person to claim the existing profile instead.', 'whoiswho' ) . '</p><ul>' . implode( '', $links ) . '</ul></div>';
	}
}
