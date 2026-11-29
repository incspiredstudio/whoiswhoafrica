<?php
/**
 * Where a nomination's emails should go by default (owner, 2026-11-29; REQ-267, REQ-268): the email of the profile's claimed
 * owner (the approved claimant's owner account, assigned to the profile), else the profile's own private contact email, else none.
 * The claim form's work email is not used: it is kept only while the claim is open and only to answer it (PII catalogue). The
 * answer pre-fills the Contact email on Add to nominations, where staff can still change it; it is never public.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Awards\Admin;

use WhoIsWho\Core\Directory\Contact\ContactSwitches;
use WhoIsWho\Core\Trust\Account\OwnerRole;
use WhoIsWho\Core\Trust\ProfileManager;

/**
 * Default contact of a nominee.
 */
final class NomineeContact {

	public const SOURCE_OWNER   = 'owner';
	public const SOURCE_PROFILE = 'profile';

	/**
	 * The default contact email and where it comes from (owner, profile, or empty when there is none).
	 *
	 * @param int $profile_id Profile.
	 * @return array{email: string, source: string}
	 */
	public function for_profile( int $profile_id ): array {
		$owner = ( new ProfileManager() )->assigned( $profile_id );
		if ( null !== $owner && OwnerRole::is_owner_only( $owner ) ) {
			$user  = get_userdata( $owner );
			$email = $user instanceof \WP_User ? sanitize_email( (string) $user->user_email ) : '';
			if ( '' !== $email ) {
				return array(
					'email'  => $email,
					'source' => self::SOURCE_OWNER,
				);
			}
		}
		$details = ( new ContactSwitches() )->all( $profile_id );
		$email   = sanitize_email( (string) ( $details['email']['value'] ?? '' ) );
		return array(
			'email'  => $email,
			'source' => '' === $email ? '' : self::SOURCE_PROFILE,
		);
	}

	/**
	 * The note under the Contact email box for a source.
	 *
	 * @param string $source owner, profile or empty.
	 */
	public static function note( string $source ): string {
		if ( self::SOURCE_OWNER === $source ) {
			return __( 'Filled in from the profile\'s claimed owner. You can change it.', 'whoiswho' );
		}
		if ( self::SOURCE_PROFILE === $source ) {
			return __( 'Filled in from the profile\'s contact details. You can change it.', 'whoiswho' );
		}
		return '';
	}
}
