<?php
/**
 * The place tree, Country > State > City (REQ-009 as amended 2026-11-27): one place to ask a place term's kind, its country and
 * its state. A state is the first-level division of a country (state, region, province, governorate or county) and sits under
 * its country; a city sits under its state or, because states are optional, directly under its country. Every reader that needs
 * "the country of this place" walks up to the country-kind ancestor here, so a city filed under a state still belongs to its
 * country. Read-only; no personal data.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Directory;

/**
 * Place tree helpers.
 */
final class Places {

	/**
	 * Deepest walk up the tree (Country > State > City is three levels; the margin covers a damaged tree).
	 */
	private const MAX_DEPTH = 6;

	/**
	 * A place term's kind (country, state, city or body); a term with no kind counts as a city.
	 *
	 * @param int $term_id Place term.
	 */
	public static function kind( int $term_id ): string {
		$kind = (string) get_term_meta( $term_id, Taxonomies::META_KIND, true );
		return '' === $kind ? Taxonomies::KIND_CITY : $kind;
	}

	/**
	 * Whether a kind is a top-level one: a country or the Pan-African body.
	 *
	 * @param string $kind Kind.
	 */
	public static function is_top_kind( string $kind ): bool {
		return in_array( $kind, array( Taxonomies::KIND_COUNTRY, Taxonomies::KIND_BODY ), true );
	}

	/**
	 * The country (or the Pan-African body) a place belongs to: itself when it is one, else the first country-kind ancestor. A
	 * tree with no country kind on the way up falls back to the top-level ancestor, as before states existed. Null for an unknown
	 * term.
	 *
	 * @param int $term_id Place term.
	 */
	public static function country_of( int $term_id ): ?int {
		$term = $term_id > 0 ? get_term( $term_id, Taxonomies::PLACE ) : null;
		$seen = 0;
		while ( $term instanceof \WP_Term && $seen < self::MAX_DEPTH ) {
			if ( self::is_top_kind( self::kind( (int) $term->term_id ) ) ) {
				return (int) $term->term_id;
			}
			if ( 0 === (int) $term->parent ) {
				return (int) $term->term_id;
			}
			$term = get_term( (int) $term->parent, Taxonomies::PLACE );
			++$seen;
		}
		return null;
	}

	/**
	 * The state a place sits in: itself when it is a state, else the first state-kind ancestor below its country. Null when the
	 * place has no state (a city filed directly under its country, a country, or an unknown term).
	 *
	 * @param int $term_id Place term.
	 */
	public static function state_of( int $term_id ): ?int {
		$term = $term_id > 0 ? get_term( $term_id, Taxonomies::PLACE ) : null;
		$seen = 0;
		while ( $term instanceof \WP_Term && $seen < self::MAX_DEPTH ) {
			$kind = self::kind( (int) $term->term_id );
			if ( Taxonomies::KIND_STATE === $kind ) {
				return (int) $term->term_id;
			}
			if ( self::is_top_kind( $kind ) || 0 === (int) $term->parent ) {
				return null;
			}
			$term = get_term( (int) $term->parent, Taxonomies::PLACE );
			++$seen;
		}
		return null;
	}

	/**
	 * Whether a place belongs to a country (directly or through its state).
	 *
	 * @param int $term_id Place term.
	 * @param int $country Country term.
	 */
	public static function in_country( int $term_id, int $country ): bool {
		return $country > 0 && self::country_of( $term_id ) === $country;
	}

	/**
	 * A free slug for a new state: the name's slug when no place uses it, else "<slug>-state" (Lagos State and Lagos city would
	 * otherwise collide), else "<slug>-<country code>", else a number. State slugs are unique in the whole place list.
	 *
	 * @param string $name    State name.
	 * @param int    $country Country term (for the code suffix).
	 */
	public static function state_slug( string $name, int $country ): string {
		$base = sanitize_title( $name );
		if ( '' === $base ) {
			$base = 'state';
		}
		$code       = strtolower( (string) get_term_meta( $country, Taxonomies::META_ISO, true ) );
		$candidates = array( $base );
		if ( 1 !== preg_match( '/-(state|region|province|governorate|county)$/', $base ) ) {
			$candidates[] = $base . '-state';
		}
		if ( '' !== $code ) {
			$candidates[] = $base . '-' . $code;
		}
		foreach ( $candidates as $slug ) {
			if ( ! get_term_by( 'slug', $slug, Taxonomies::PLACE ) instanceof \WP_Term ) {
				return $slug;
			}
		}
		$n = 2;
		while ( get_term_by( 'slug', $base . '-' . $n, Taxonomies::PLACE ) instanceof \WP_Term ) {
			++$n;
		}
		return $base . '-' . $n;
	}
}
