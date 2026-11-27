<?php
/**
 * The profile picker of the "Add profile to nominations" form (REQ-267): a search by name over existing profiles that are
 * reviewed, pending review or still in the review queue (Imported not public, for example one just created from the "Create
 * profile" shortcut), nothing else. An unpublished, rejected or removed profile is never offered, and there is no way to type a
 * new name. A nomination of a profile that is not reviewed stays Not live (REQ-226).
 *
 * The type-ahead search returns suggest(): at most ten profiles, each with only its id, name, type label, review state
 * label, country and a thumbnail address. Nothing else about the profile leaves the server.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Awards\Admin;

use WhoIsWho\Core\Awards\WinnersQuery;
use WhoIsWho\Core\Directory\ProfileType;
use WhoIsWho\Core\Directory\PublicProfile;
use WhoIsWho\Core\Directory\State\PubState;
use WhoIsWho\Core\Directory\State\StateRepository;

/**
 * Profile picker.
 */
final class ProfilePicker {

	public const LIMIT         = 20;
	public const SUGGEST_LIMIT = 10;

	/**
	 * The fields one suggestion carries, and nothing else.
	 */
	public const SUGGEST_FIELDS = array( 'id', 'name', 'type', 'state', 'country', 'thumb' );

	/**
	 * Existing profiles whose name contains the text.
	 *
	 * @param string $query Search text.
	 * @param int    $limit Most profiles to return.
	 * @return array<int, array{id: int, name: string, state: string, type: string}>
	 */
	public function search( string $query, int $limit = self::LIMIT ): array {
		global $wpdb;
		$query = trim( $query );
		if ( mb_strlen( $query ) < 2 ) {
			return array();
		}
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT p.ID, p.post_title, s.pub_state, s.entity_type FROM ' . $wpdb->posts . ' p INNER JOIN ' . StateRepository::table() . ' s ON s.profile_id = p.ID WHERE p.post_type = %s AND s.pub_state IN ( %s, %s, %s ) AND p.post_title LIKE %s ORDER BY p.post_title ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table names.
				ProfileType::POST_TYPE,
				PubState::PUBLISHED_REVIEWED,
				PubState::PUBLISHED_PENDING,
				PubState::IMPORTED_NOT_PUBLIC,
				'%' . $wpdb->esc_like( $query ) . '%',
				max( 1, min( self::LIMIT, $limit ) )
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'id'    => (int) $row['ID'],
				'name'  => (string) $row['post_title'],
				'state' => (string) $row['pub_state'],
				'type'  => (string) $row['entity_type'],
			);
		}
		return $out;
	}

	/**
	 * The type-ahead suggestions: at most ten, with the whitelisted fields only.
	 *
	 * @param string $query Search text (two characters or more).
	 * @return array<int, array{id: int, name: string, type: string, state: string, country: string, thumb: string}>
	 */
	public function suggest( string $query ): array {
		$out = array();
		foreach ( $this->search( $query, self::SUGGEST_LIMIT ) as $profile ) {
			$out[] = self::card( $profile );
		}
		return $out;
	}

	/**
	 * One profile as the form shows it: id, name, type label, review state label, country and thumbnail address.
	 *
	 * @param array{id: int, name: string, state: string, type: string} $profile A search row.
	 * @return array{id: int, name: string, type: string, state: string, country: string, thumb: string}
	 */
	public static function card( array $profile ): array {
		$image = (int) get_post_meta( $profile['id'], PublicProfile::IMAGE_META, true );
		$thumb = $image > 0 ? wp_get_attachment_image_url( $image, 'thumbnail' ) : false;
		return array(
			'id'      => $profile['id'],
			'name'    => $profile['name'],
			'type'    => self::type_label( $profile['type'] ),
			'state'   => self::state_label( $profile['state'] ),
			'country' => WinnersQuery::country_of( $profile['id'] )['name'],
			'thumb'   => is_string( $thumb ) ? $thumb : '',
		);
	}

	/**
	 * One profile by id, as card() gives it, when it may be nominated.
	 *
	 * @param int $id Profile.
	 * @return array{id: int, name: string, type: string, state: string, country: string, thumb: string}|null
	 */
	public static function card_for( int $id ): ?array {
		if ( $id < 1 ) {
			return null;
		}
		$state = ( new StateRepository() )->get( $id );
		if ( null === $state || ! in_array( (string) $state['pub_state'], array( PubState::PUBLISHED_REVIEWED, PubState::PUBLISHED_PENDING, PubState::IMPORTED_NOT_PUBLIC ), true ) || ProfileType::POST_TYPE !== get_post_type( $id ) ) {
			return null;
		}
		return self::card(
			array(
				'id'    => $id,
				'name'  => (string) get_the_title( $id ),
				'state' => (string) $state['pub_state'],
				'type'  => (string) $state['entity_type'],
			)
		);
	}

	/**
	 * A profile type in words.
	 *
	 * @param string $type Entity type.
	 */
	public static function type_label( string $type ): string {
		$labels = array(
			'individual'   => __( 'Person', 'whoiswho' ),
			'entrepreneur' => __( 'Entrepreneur', 'whoiswho' ),
			'organisation' => __( 'Organisation', 'whoiswho' ),
			'institution'  => __( 'Institution', 'whoiswho' ),
		);
		return $labels[ $type ] ?? $type;
	}

	/**
	 * The review state in words: Public (reviewed) or Not reviewed.
	 *
	 * @param string $state Publication state.
	 */
	public static function state_label( string $state ): string {
		return PubState::PUBLISHED_REVIEWED === $state ? self::reviewed_label() : self::not_reviewed_label();
	}

	/**
	 * The label of a reviewed profile.
	 */
	public static function reviewed_label(): string {
		return __( 'Public', 'whoiswho' );
	}

	/**
	 * The label of a profile that is not reviewed yet.
	 */
	public static function not_reviewed_label(): string {
		return __( 'Not reviewed', 'whoiswho' );
	}
}
