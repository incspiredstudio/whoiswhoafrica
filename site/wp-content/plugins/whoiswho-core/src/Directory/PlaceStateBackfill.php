<?php
/**
 * Files existing cities under their state (REQ-009 as amended 2026-11-27, Country > State > City). It reads a list of entries,
 * each naming a country by its ISO code, a city by slug (falling back to its name) and the city's state with an optional ISO
 * 3166-2 code. For each entry it finds the country (a top-level place with that code), finds the city among the country's
 * places (a city-kind term, directly under the country or already under a state), creates the state once per country and state
 * name (kind state, parent the country, the code when given, a slug no other place uses) and moves the city under it.
 *
 * Safe to run again: a state that exists is reused, a city already under its state is left alone. An entry whose country or city
 * is not found, or that is malformed, is skipped. Profiles keep their city term, and their primary country does not change (a
 * city's country is its country-kind ancestor). Only counts are returned; place names are not personal data, but nothing is
 * logged per entry. The list ships in config/place-states.json:
 *
 *     [{"country_iso":"NG","city_slug":"ikeja","city":"Ikeja","state":"Lagos State","state_iso":"NG-LA"}, ...]
 *
 * state_iso may be "".
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Directory;

/**
 * Place state backfill.
 */
final class PlaceStateBackfill {

	/**
	 * The data file shipped in the plugin.
	 */
	public static function data_file(): string {
		return dirname( __DIR__, 2 ) . '/config/place-states.json';
	}

	/**
	 * The entries of a data file: a list of arrays; an unreadable or malformed file gives none.
	 *
	 * @param string $path File path.
	 * @return array<int, array<string, mixed>>
	 */
	public static function read( string $path ): array {
		if ( ! is_readable( $path ) ) {
			return array();
		}
		$raw  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file shipped in the plugin.
		$data = false === $raw ? null : json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		return array_values( array_filter( $data, 'is_array' ) );
	}

	/**
	 * File the cities under their states.
	 *
	 * @param array<int, array<string, mixed>> $entries Entries (see the file header).
	 * @return array{entries: int, states_created: int, states_found: int, cities_moved: int, cities_in_place: int, skipped: int}
	 */
	public function run( array $entries ): array {
		$counts    = array(
			'entries'         => count( $entries ),
			'states_created'  => 0,
			'states_found'    => 0,
			'cities_moved'    => 0,
			'cities_in_place' => 0,
			'skipped'         => 0,
		);
		$countries = array();
		$states    = array();
		foreach ( $entries as $entry ) {
			$iso       = strtoupper( trim( (string) ( $entry['country_iso'] ?? '' ) ) );
			$state     = trim( (string) ( $entry['state'] ?? '' ) );
			$state_iso = strtoupper( trim( (string) ( $entry['state_iso'] ?? '' ) ) );
			if ( 1 !== preg_match( '/^[A-Z]{2}$/', $iso ) || '' === $state ) {
				++$counts['skipped'];
				continue;
			}
			if ( ! array_key_exists( $iso, $countries ) ) {
				$countries[ $iso ] = Classification::country_id( $iso );
			}
			$country = $countries[ $iso ];
			if ( null === $country || Taxonomies::KIND_COUNTRY !== Places::kind( $country ) ) {
				++$counts['skipped'];
				continue;
			}
			$city = $this->city( $country, (string) ( $entry['city_slug'] ?? '' ), (string) ( $entry['city'] ?? '' ) );
			if ( null === $city ) {
				++$counts['skipped'];
				continue;
			}
			$key = $country . '|' . mb_strtolower( $state );
			if ( ! isset( $states[ $key ] ) ) {
				$found = $this->find_state( $country, $state );
				if ( null === $found ) {
					$valid = 1 === preg_match( '/^[A-Z]{2}-[A-Z0-9]{1,3}$/', $state_iso );
					$found = $this->make_state( $country, $state, $valid ? $state_iso : '' );
					if ( null === $found ) {
						++$counts['skipped'];
						continue;
					}
					++$counts['states_created'];
				} else {
					++$counts['states_found'];
				}
				$states[ $key ] = $found;
			}
			$target = $states[ $key ];
			if ( (int) $city->parent === $target ) {
				++$counts['cities_in_place'];
				continue;
			}
			$moved = wp_update_term( (int) $city->term_id, Taxonomies::PLACE, array( 'parent' => $target ) );
			if ( is_wp_error( $moved ) ) {
				++$counts['skipped'];
				continue;
			}
			++$counts['cities_moved'];
		}//end foreach
		clean_term_cache( array(), Taxonomies::PLACE );
		return $counts;
	}

	/**
	 * A city of a country: a city-kind term under it (directly or under one of its states) with that slug, else with that name.
	 *
	 * @param int    $country Country term.
	 * @param string $slug    City slug.
	 * @param string $name    City name.
	 */
	private function city( int $country, string $slug, string $name ): ?\WP_Term {
		$slug = sanitize_title( $slug );
		$name = trim( $name );
		if ( '' !== $slug ) {
			$term = get_term_by( 'slug', $slug, Taxonomies::PLACE );
			if ( $term instanceof \WP_Term && $this->is_city_of( $term, $country ) ) {
				return $term;
			}
		}
		if ( '' === $name ) {
			return null;
		}
		// Every place under the country (a name filter would lose cities under a state: child_of walks the filtered list).
		$under = get_terms(
			array(
				'taxonomy'   => Taxonomies::PLACE,
				'hide_empty' => false,
				'child_of'   => $country,
			)
		);
		$want  = mb_strtolower( $name );
		foreach ( is_array( $under ) ? $under : array() as $term ) {
			if ( $term instanceof \WP_Term && mb_strtolower( html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) ) === $want && $this->is_city_of( $term, $country ) ) {
				return $term;
			}
		}
		return null;
	}

	/**
	 * Whether a term is a city of a country.
	 *
	 * @param \WP_Term $term    Term.
	 * @param int      $country Country term.
	 */
	private function is_city_of( \WP_Term $term, int $country ): bool {
		return Taxonomies::KIND_CITY === Places::kind( (int) $term->term_id ) && 0 !== (int) $term->parent && Places::in_country( (int) $term->term_id, $country );
	}

	/**
	 * A state of a country by name (case and entities ignored).
	 *
	 * @param int    $country Country term.
	 * @param string $name    State name.
	 */
	private function find_state( int $country, string $name ): ?int {
		$children = get_terms(
			array(
				'taxonomy'   => Taxonomies::PLACE,
				'hide_empty' => false,
				'parent'     => $country,
			)
		);
		$want     = mb_strtolower( $name );
		foreach ( is_array( $children ) ? $children : array() as $term ) {
			if ( $term instanceof \WP_Term && Taxonomies::KIND_STATE === Places::kind( (int) $term->term_id ) && mb_strtolower( html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) ) === $want ) {
				return (int) $term->term_id;
			}
		}
		return null;
	}

	/**
	 * Create a state under a country.
	 *
	 * @param int    $country Country term.
	 * @param string $name    State name.
	 * @param string $code    ISO 3166-2 code, or empty.
	 */
	private function make_state( int $country, string $name, string $code ): ?int {
		$made = wp_insert_term(
			mb_substr( $name, 0, 190 ),
			Taxonomies::PLACE,
			array(
				'parent' => $country,
				'slug'   => Places::state_slug( $name, $country ),
			)
		);
		if ( is_wp_error( $made ) ) {
			return null;
		}
		$id = (int) $made['term_id'];
		update_term_meta( $id, Taxonomies::META_KIND, Taxonomies::KIND_STATE );
		if ( '' !== $code ) {
			update_term_meta( $id, Taxonomies::META_ISO, $code );
		}
		return $id;
	}
}
