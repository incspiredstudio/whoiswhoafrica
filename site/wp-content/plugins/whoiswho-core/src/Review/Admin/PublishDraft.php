<?php
/**
 * Publish a draft from the Profiles list, the way a post is published (owner, 2026-11-29; D-076, REQ-148, REQ-210). Drafts live
 * in the Profiles list with the other profiles; the status says what they are. A user with wiw_review_records publishes one with
 * the row action, or several with the bulk action: each goes to Published and reviewed through ReviewService::publish(), which
 * writes the state through the state machine and the decision log. A profile whose text the free-text scan flagged shows the
 * flag in the list; publishing that one row clears the flag with a recorded reason. The bulk action skips flagged profiles, so
 * each is published on its own, after someone has seen it.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Review\Admin;

use WhoIsWho\Core\Directory\Admin\ProfilesScreen;
use WhoIsWho\Core\Directory\State\PubState;
use WhoIsWho\Core\Platform\Admin\ActionGuard;
use WhoIsWho\Core\Platform\Admin\Request;
use WhoIsWho\Core\Review\ReviewService;
use WhoIsWho\Core\Review\StateException;

/**
 * Publish a draft.
 */
final class PublishDraft {

	public const ACTION     = 'wiw_profile_publish';
	public const CAPABILITY = 'wiw_review_records';
	public const NOTICE_VAR = 'wiw_published';

	/**
	 * States a profile can be published from.
	 */
	public const FROM = array( PubState::IMPORTED_NOT_PUBLIC, PubState::PUBLISHED_PENDING, PubState::UNPUBLISHED );

	/**
	 * Register the guarded action, in the admin only.
	 */
	public static function hooks(): void {
		add_action(
			'init',
			static function (): void {
				if ( ! is_admin() ) {
					return;
				}
				ActionGuard::register(
					self::ACTION,
					self::CAPABILITY,
					static function ( Request $request ): void {
						$code = self::publish_one( $request->int( 'profile_id' ), get_current_user_id(), '1' === $request->string( 'flagged' ) );
						wp_safe_redirect(
							add_query_arg(
								array_merge(
									self::back_filters( $request ),
									array(
										'page'           => ProfilesScreen::SCREEN,
										self::NOTICE_VAR => $code,
									)
								),
								admin_url( 'admin.php' )
							)
						);
						exit;
					}
				);
			},
			2
		);
	}

	/**
	 * Publish one profile; a flagged one only when the row said so (the person saw the flag).
	 *
	 * @param int  $profile_id Profile.
	 * @param int  $actor      Acting user.
	 * @param bool $flagged    Whether the row action was the flagged one, which clears the flag.
	 * @return string Notice code: published or refused.
	 */
	public static function publish_one( int $profile_id, int $actor, bool $flagged ): string {
		try {
			( new ReviewService() )->publish( $profile_id, $actor, $flagged ? __( 'Published from the Profiles list after the flagged text was shown (D-076)', 'whoiswho' ) : '' );
		} catch ( StateException $e ) {
			unset( $e );
			return 'refused';
		}
		return 'published';
	}

	/**
	 * The bulk handler: publish one profile of the selection; a flagged one is skipped with its reason.
	 *
	 * @param int $profile_id Profile.
	 * @return true|\WP_Error
	 */
	public static function bulk_one( int $profile_id ) {
		try {
			( new ReviewService() )->publish( $profile_id, get_current_user_id() );
		} catch ( StateException $e ) {
			return new \WP_Error( 'wiw_publish_refused', $e->getMessage() );
		}
		return true;
	}

	/**
	 * The address of the row action.
	 *
	 * @param int  $profile_id Profile.
	 * @param bool $flagged    Whether the profile is flagged.
	 */
	public static function url( int $profile_id, bool $flagged ): string {
		return add_query_arg(
			array(
				'action'     => self::ACTION,
				'profile_id' => $profile_id,
				'flagged'    => $flagged ? '1' : '0',
				'_wpnonce'   => ActionGuard::nonce_for( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The notice after a publish, for the Profiles screen.
	 */
	public static function notice(): string {
		$code  = Request::from_globals()->string( self::NOTICE_VAR );
		$words = array(
			'published' => array( 'success', __( 'Profile published. It is live.', 'whoiswho' ) ),
			'refused'   => array( 'error', __( 'That profile could not be published. Open it to see why.', 'whoiswho' ) ),
		);
		if ( ! isset( $words[ $code ] ) ) {
			return '';
		}
		return '<div class="notice notice-' . esc_attr( $words[ $code ][0] ) . ' is-dismissible"><p>' . esc_html( $words[ $code ][1] ) . '</p></div>';
	}

	/**
	 * The list view to go back to (its state filter), so the person stays on Drafts.
	 *
	 * @param Request $request Request.
	 * @return array<string, string>
	 */
	private static function back_filters( Request $request ): array {
		$state = $request->string( 'back_state' );
		return PubState::is_valid( $state ) ? array( 'state' => $state ) : array();
	}
}
