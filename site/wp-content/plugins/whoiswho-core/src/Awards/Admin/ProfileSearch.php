<?php
/**
 * The two admin AJAX answers behind "Add profile to nominations" (REQ-267): the type-ahead profile search and the "already
 * nominated in this category" check. Each needs wiw_manage_awards and its own nonce (ActionGuard refuses with a 403 otherwise).
 * The search returns at most ten profiles with only id, name, type label, review state label, country and thumbnail address;
 * the check returns one yes or no. Neither logs the search text or anything about a profile.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Awards\Admin;

use WhoIsWho\Core\Awards\NominationService;
use WhoIsWho\Core\Platform\Admin\ActionGuard;
use WhoIsWho\Core\Platform\Admin\Request;

/**
 * Profile search endpoints.
 */
final class ProfileSearch {

	public const SEARCH_ACTION = 'wiw_nomination_profile_search';
	public const CHECK_ACTION  = 'wiw_nomination_profile_check';
	public const CAP           = 'wiw_manage_awards';

	/**
	 * Picker.
	 *
	 * @var ProfilePicker
	 */
	private ProfilePicker $picker;

	/**
	 * Nomination service.
	 *
	 * @var NominationService
	 */
	private NominationService $service;

	/**
	 * Constructor.
	 *
	 * @param ProfilePicker|null     $picker  Picker.
	 * @param NominationService|null $service Nomination service; this site's by default.
	 */
	public function __construct( ?ProfilePicker $picker = null, ?NominationService $service = null ) {
		$this->picker  = $picker ?? new ProfilePicker();
		$this->service = $service ?? NominationService::for_site();
	}

	/**
	 * Register both answers for admin AJAX, guarded by the capability and a nonce.
	 */
	public static function hooks(): void {
		add_action(
			'init',
			static function (): void {
				if ( ! is_admin() ) {
					return;
				}
				ActionGuard::register(
					self::SEARCH_ACTION,
					self::CAP,
					static function ( Request $request ): void {
						wp_send_json( ( new self() )->search( $request ) );
					},
					true
				);
				ActionGuard::register(
					self::CHECK_ACTION,
					self::CAP,
					static function ( Request $request ): void {
						wp_send_json( ( new self() )->check( $request ) );
					},
					true
				);
			},
			1
		);
	}

	/**
	 * The search answer: the whitelisted fields of at most ten matching profiles, and their number.
	 *
	 * @param Request $request Request with q.
	 * @return array{results: array<int, array{id: int, name: string, type: string, state: string, country: string, thumb: string}>, count: int}
	 */
	public function search( Request $request ): array {
		if ( ! current_user_can( self::CAP ) ) {
			return array(
				'results' => array(),
				'count'   => 0,
			);
		}
		$query   = mb_substr( $request->string( 'q' ), 0, 100 );
		$results = array();
		foreach ( $this->picker->suggest( $query ) as $card ) {
			$results[] = array_intersect_key( $card, array_flip( ProfilePicker::SUGGEST_FIELDS ) );
		}
		return array(
			'results' => $results,
			'count'   => count( $results ),
		);
	}

	/**
	 * Whether the profile already has a nomination in the category, and its default contact email (the claimed owner's, else the
	 * profile's contact email; NomineeContact) with a note saying where it came from. Staff with wiw_manage_awards only; the
	 * address is never public and never logged.
	 *
	 * @param Request $request Request with profile_id and, optionally, category_id.
	 * @return array{nominated: bool, contact: string, contact_note: string}
	 */
	public function check( Request $request ): array {
		$none = array(
			'nominated'    => false,
			'contact'      => '',
			'contact_note' => '',
		);
		if ( ! current_user_can( self::CAP ) || $request->int( 'profile_id' ) <= 0 ) {
			return $none;
		}
		$contact = ( new NomineeContact() )->for_profile( $request->int( 'profile_id' ) );
		return array(
			'nominated'    => $request->int( 'category_id' ) > 0 && $this->service->is_nominated( $request->int( 'profile_id' ), $request->int( 'category_id' ) ),
			'contact'      => $contact['email'],
			'contact_note' => NomineeContact::note( $contact['source'] ),
		);
	}
}
