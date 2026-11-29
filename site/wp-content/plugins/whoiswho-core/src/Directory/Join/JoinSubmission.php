<?php
/**
 * What a Join form submission keeps about its sender (REQ-277, D-079): name, email, phone, whether it is them or someone they
 * represent, their role, the city as typed, when it arrived, the possible duplicate profiles found then, and the status
 * (pending, owner, contact_only or declined). It is held in one private meta key on the draft profile, listed in the PII
 * catalogue, never shown publicly. The recipient lookup lets public emails be queued with only the profile id in the job.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Directory\Join;

/**
 * Join submission record.
 */
final class JoinSubmission {

	public const META             = '_wiw_join_submission';
	public const RECIPIENT_SOURCE = 'profile_join';
	public const ORIGIN           = 'join';

	public const PENDING      = 'pending';
	public const OWNER        = 'owner';
	public const CONTACT_ONLY = 'contact_only';
	public const DECLINED     = 'declined';

	/**
	 * Hook the recipient and name lookups the queued emails use.
	 */
	public static function register(): void {
		add_filter(
			'wiw_mail_recipient_resolvers',
			static function ( $resolvers ): array {
				$resolvers                           = is_array( $resolvers ) ? $resolvers : array();
				$resolvers[ self::RECIPIENT_SOURCE ] = static fn ( int $id ): string => (string) ( self::get( $id )['email'] ?? '' );
				return $resolvers;
			}
		);
		add_filter(
			'wiw_mail_name_resolvers',
			static function ( $resolvers ): array {
				$resolvers                           = is_array( $resolvers ) ? $resolvers : array();
				$resolvers[ self::RECIPIENT_SOURCE ] = static fn ( int $id ): string => (string) ( self::get( $id )['name'] ?? '' );
				return $resolvers;
			}
		);
	}

	/**
	 * The submission kept on a profile, or null when it did not come from the Join form.
	 *
	 * @param int $profile_id Profile.
	 * @return array{name: string, email: string, phone: string, relationship: string, role: string, city: string, submitted_at: string, matches: int[], status: string, owner_id: int}|null
	 */
	public static function get( int $profile_id ): ?array {
		$raw  = (string) get_post_meta( $profile_id, self::META, true );
		$data = '' !== $raw ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || ! isset( $data['email'] ) ) {
			return null;
		}
		return array(
			'name'         => (string) ( $data['name'] ?? '' ),
			'email'        => (string) $data['email'],
			'phone'        => (string) ( $data['phone'] ?? '' ),
			'relationship' => (string) ( $data['relationship'] ?? '' ),
			'role'         => (string) ( $data['role'] ?? '' ),
			'city'         => (string) ( $data['city'] ?? '' ),
			'submitted_at' => (string) ( $data['submitted_at'] ?? '' ),
			'matches'      => array_values( array_map( 'intval', (array) ( $data['matches'] ?? array() ) ) ),
			'status'       => (string) ( $data['status'] ?? self::PENDING ),
			'owner_id'     => (int) ( $data['owner_id'] ?? 0 ),
		);
	}

	/**
	 * Store a new submission.
	 *
	 * @param int                  $profile_id Profile.
	 * @param array<string, mixed> $data       Fields as get() returns them.
	 */
	public static function save( int $profile_id, array $data ): void {
		update_post_meta( $profile_id, self::META, wp_slash( (string) wp_json_encode( $data ) ) );
	}

	/**
	 * Change the status (and the owner account, when one was given).
	 *
	 * @param int    $profile_id Profile.
	 * @param string $status     New status.
	 * @param int    $owner_id   Owner account, or 0.
	 */
	public static function mark( int $profile_id, string $status, int $owner_id = 0 ): void {
		$data = self::get( $profile_id );
		if ( null === $data ) {
			return;
		}
		$data['status'] = $status;
		if ( $owner_id > 0 ) {
			$data['owner_id'] = $owner_id;
		}
		self::save( $profile_id, $data );
	}
}
