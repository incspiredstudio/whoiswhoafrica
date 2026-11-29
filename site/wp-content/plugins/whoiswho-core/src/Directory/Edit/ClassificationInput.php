<?php
/**
 * The classification controls of Edit profile and Add profile, as term ids (REQ-009, REQ-125): read a profile's current choice,
 * check a wanted one (one primary industry under a sector or Unclassified, extra industries, one organisation type for
 * organisations and institutions, a country or the Pan-African body, an optional state in that country and an optional city in that
 * country and state; REQ-009 as amended 2026-11-27), list the choices for
 * the pickers, and hand a checked choice to Directory\ProfileClassifier::assign(), the only writer of _wiw_primary_industry and
 * _wiw_primary_country. ProfileEditor and AddProfileService call it, so every save keeps a version and an audit row.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Directory\Edit;

use WhoIsWho\Core\Directory\Classification;
use WhoIsWho\Core\Directory\Places;
use WhoIsWho\Core\Directory\ProfileClassifier;
use WhoIsWho\Core\Directory\Taxonomies;

/**
 * Classification input: read, check and hand over.
 */
final class ClassificationInput {

	/**
	 * Entity types that carry an organisation type.
	 */
	public const ORG_ENTITY_TYPES = ProfileClassifier::ORG_ENTITY_TYPES;

	/**
	 * The empty classification.
	 *
	 * @return array{primary_industry: int, industries: int[], org_type: int, country: int, state: int, city: int}
	 */
	public static function blank(): array {
		return array(
			'primary_industry' => 0,
			'industries'       => array(),
			'org_type'         => 0,
			'country'          => 0,
			'state'            => 0,
			'city'             => 0,
		);
	}

	/**
	 * The term id of the "unclassified" industry, or 0 when it does not exist.
	 */
	public static function unclassified_id(): int {
		return (int) Classification::unclassified_id();
	}

	/**
	 * A profile's current classification. Extras are its other industry terms that are industries (never sectors).
	 *
	 * @param int $profile_id Profile.
	 * @return array{primary_industry: int, industries: int[], org_type: int, country: int, state: int, city: int}
	 */
	public function current( int $profile_id ): array {
		$out                     = self::blank();
		$out['primary_industry'] = (int) get_post_meta( $profile_id, Classification::PRIMARY_INDUSTRY_META, true );
		$out['country']          = (int) get_post_meta( $profile_id, Classification::PRIMARY_COUNTRY_META, true );
		foreach ( $this->terms_of( $profile_id, Taxonomies::INDUSTRY ) as $term ) {
			if ( (int) $term->term_id !== $out['primary_industry'] && $term->parent > 0 ) {
				$out['industries'][] = (int) $term->term_id;
			}
		}
		sort( $out['industries'] );
		$org             = $this->terms_of( $profile_id, Taxonomies::ORG_TYPE );
		$out['org_type'] = array() === $org ? 0 : (int) $org[0]->term_id;
		$state           = 0;
		foreach ( $this->terms_of( $profile_id, Taxonomies::PLACE ) as $term ) {
			$id   = (int) $term->term_id;
			$kind = self::place_kind( $id );
			$mine = 0 === $out['country'] || Places::in_country( $id, $out['country'] );
			if ( Taxonomies::KIND_CITY === $kind && $mine && 0 === $out['city'] ) {
				$out['city'] = $id;
			} elseif ( Taxonomies::KIND_STATE === $kind && $mine && 0 === $state ) {
				$state = $id;
			}
		}
		// A city implies its state; a state term on the profile counts only when there is no city.
		$out['state'] = $out['city'] > 0 ? (int) Places::state_of( $out['city'] ) : $state;
		return $out;
	}

	/**
	 * Check and clean a wanted classification.
	 *
	 * @param array<string, mixed> $wanted      primary_industry, industries, org_type, country, state, city (term ids).
	 * @param string               $entity_type Entity type of the profile.
	 * @return array{primary_industry: int, industries: int[], org_type: int, country: int, state: int, city: int}
	 * @throws EditRefused With a message fit to show.
	 */
	public function normalise( array $wanted, string $entity_type ): array {
		$out     = self::blank();
		$primary = (int) ( $wanted['primary_industry'] ?? 0 );
		if ( $primary > 0 ) {
			if ( ! $this->is_industry( $primary ) && self::unclassified_id() !== $primary ) {
				throw EditRefused::because( 'Choose an industry under a sector, or Unclassified, as the main industry.', 'primary_industry' );
			}
			$out['primary_industry'] = $primary;
		}
		$extras = array();
		foreach ( (array) ( $wanted['industries'] ?? array() ) as $id ) {
			$id = (int) $id;
			if ( $id <= 0 || $id === $primary ) {
				continue;
			}
			if ( ! $this->is_industry( $id ) ) {
				throw EditRefused::because( 'Other industries must be industries under a sector.', 'industries' );
			}
			$extras[] = $id;
		}
		$extras = array_values( array_unique( $extras ) );
		sort( $extras );
		$out['industries'] = $extras;
		$org               = (int) ( $wanted['org_type'] ?? 0 );
		if ( $org > 0 && in_array( $entity_type, self::ORG_ENTITY_TYPES, true ) ) {
			if ( ! self::term_in( $org, Taxonomies::ORG_TYPE ) ) {
				throw EditRefused::because( 'Choose an organisation type from the list.', 'org_type' );
			}
			$out['org_type'] = $org;
		}
		$country = (int) ( $wanted['country'] ?? 0 );
		if ( $country > 0 ) {
			if ( ! self::term_in( $country, Taxonomies::PLACE ) || ! in_array( self::place_kind( $country ), array( Taxonomies::KIND_COUNTRY, Taxonomies::KIND_BODY ), true ) ) {
				throw EditRefused::because( 'Choose a country, or Pan-African, as the main country.', 'country' );
			}
			$out['country'] = $country;
		}
		$state = (int) ( $wanted['state'] ?? 0 );
		if ( $state > 0 ) {
			if ( ! self::term_in( $state, Taxonomies::PLACE ) || Taxonomies::KIND_STATE !== self::place_kind( $state ) ) {
				throw EditRefused::because( 'Choose a state from the list.', 'state' );
			}
			if ( ! Places::in_country( $state, $country ) ) {
				throw EditRefused::because( 'The state must be in the chosen country.', 'state' );
			}
			$out['state'] = $state;
		}
		$city = (int) ( $wanted['city'] ?? 0 );
		if ( $city > 0 ) {
			if ( ! self::term_in( $city, Taxonomies::PLACE ) || Taxonomies::KIND_CITY !== self::place_kind( $city ) ) {
				throw EditRefused::because( 'Choose a city from the list.', 'city' );
			}
			if ( ! Places::in_country( $city, $country ) ) {
				throw EditRefused::because( 'The city must be in the chosen country.', 'city' );
			}
			$city_state = (int) Places::state_of( $city );
			if ( $state > 0 && $city_state !== $state ) {
				throw EditRefused::because( 'The city must be in the chosen state. Choose another city, or leave State empty.', 'city' );
			}
			$out['city'] = $city;
			// Saving a city implies its state (and its country).
			$out['state'] = $city_state;
		}
		return $out;
	}

	/**
	 * Write a checked classification through Directory\ProfileClassifier::assign() (the meta keys and the industry, place and
	 * organisation type terms), recording that staff chose it.
	 *
	 * @param int                                                                                                  $profile_id     Profile.
	 * @param string                                                                                               $entity_type    Entity type.
	 * @param array{primary_industry: int, industries: int[], org_type: int, country: int, state?: int, city: int} $classification Output of normalise(); a
	 *                                                                                                             revision saved before states existed has no state.
	 */
	public function assign( int $profile_id, string $entity_type, array $classification ): void {
		$slug = static function ( int $term_id, string $taxonomy ): string {
			$term = $term_id > 0 ? get_term( $term_id, $taxonomy ) : null;
			return $term instanceof \WP_Term ? $term->slug : '';
		};
		( new ProfileClassifier() )->assign(
			$profile_id,
			$entity_type,
			array(
				'primary_industry' => $slug( $classification['primary_industry'], Taxonomies::INDUSTRY ),
				'industries'       => array_values( array_filter( array_map( static fn ( int $id ): string => $slug( $id, Taxonomies::INDUSTRY ), $classification['industries'] ) ) ),
				'country_id'       => $classification['country'],
				'state_id'         => (int) ( $classification['state'] ?? 0 ),
				'city_id'          => $classification['city'],
				'org_type'         => $slug( $classification['org_type'], Taxonomies::ORG_TYPE ),
				'provenance'       => array(
					'method'         => 'manual',
					'model'          => null,
					'prompt_version' => null,
					'confidence'     => 'medium',
				),
			)
		);
	}

	/**
	 * The industry tree for a picker: sector id => name and its industries (id => name), by name. The unclassified term is left out.
	 *
	 * @return array<int, array{name: string, industries: array<int, string>}>
	 */
	public static function industry_tree(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => Taxonomies::INDUSTRY,
				'hide_empty' => false,
				'orderby'    => 'name',
				'number'     => 2000,
			)
		);
		$tree  = array();
		$kids  = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( ! $term instanceof \WP_Term || Classification::unclassified_slug() === $term->slug ) {
				continue;
			}
			if ( 0 === (int) $term->parent ) {
				$tree[ (int) $term->term_id ] = array(
					'name'       => $term->name,
					'industries' => array(),
				);
			} else {
				$kids[] = $term;
			}
		}
		foreach ( $kids as $term ) {
			if ( isset( $tree[ (int) $term->parent ] ) ) {
				$tree[ (int) $term->parent ]['industries'][ (int) $term->term_id ] = $term->name;
			}
		}
		return $tree;
	}

	/**
	 * Organisation types: id => name, by name.
	 *
	 * @return array<int, string>
	 */
	public static function org_types(): array {
		$out   = array();
		$terms = get_terms(
			array(
				'taxonomy'   => Taxonomies::ORG_TYPE,
				'hide_empty' => false,
				'orderby'    => 'name',
				'number'     => 500,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof \WP_Term ) {
				$out[ (int) $term->term_id ] = $term->name;
			}
		}
		return $out;
	}

	/**
	 * Places for the pickers, each by name: countries and the Pan-African body (id => name), states grouped by their country id,
	 * cities grouped by their country id (whether filed under a state or directly under the country), and each city's state id
	 * (0 for none).
	 *
	 * @return array{countries: array<int, string>, states: array<int, array<int, string>>, cities: array<int, array<int, string>>, city_state: array<int, int>}
	 */
	public static function places(): array {
		$terms      = get_terms(
			array(
				'taxonomy'   => Taxonomies::PLACE,
				'hide_empty' => false,
				'orderby'    => 'name',
				'number'     => 5000,
			)
		);
		$countries  = array();
		$states     = array();
		$cities     = array();
		$city_state = array();
		$all        = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof \WP_Term ) {
				$all[ (int) $term->term_id ] = $term;
			}
		}
		$kinds = array();
		foreach ( $all as $id => $term ) {
			$kinds[ $id ] = self::place_kind( $id );
		}
		// Walk up in memory: the parent of a city is its state or its country; a state's parent is its country.
		$country_of = static function ( int $id ) use ( $all, $kinds ): int {
			for ( $seen = 0; $seen < 6 && isset( $all[ $id ] ); ++$seen ) {
				if ( Places::is_top_kind( $kinds[ $id ] ) ) {
					return $id;
				}
				$id = (int) $all[ $id ]->parent;
			}
			return 0;
		};
		foreach ( $all as $id => $term ) {
			$kind = $kinds[ $id ];
			if ( Places::is_top_kind( $kind ) ) {
				$countries[ $id ] = $term->name;
				continue;
			}
			$country = $term->parent > 0 ? $country_of( (int) $term->parent ) : 0;
			if ( 0 === $country ) {
				continue;
			}
			if ( Taxonomies::KIND_STATE === $kind ) {
				$states[ $country ][ $id ] = $term->name;
			} elseif ( Taxonomies::KIND_CITY === $kind ) {
				$cities[ $country ][ $id ] = $term->name;
				$parent                    = (int) $term->parent;
				$city_state[ $id ]         = isset( $kinds[ $parent ] ) && Taxonomies::KIND_STATE === $kinds[ $parent ] ? $parent : 0;
			}
		}
		return array(
			'countries'  => $countries,
			'states'     => $states,
			'cities'     => $cities,
			'city_state' => $city_state,
		);
	}

	/**
	 * A place term's kind (country, state, city or body); a term with no kind counts as a city. See Directory\Places.
	 *
	 * @param int $term_id Place term.
	 */
	public static function place_kind( int $term_id ): string {
		return Places::kind( $term_id );
	}

	/**
	 * Whether a term is an industry: an industry term whose parent is a top-level term (a sector) other than unclassified.
	 *
	 * @param int $term_id Term.
	 */
	public function is_industry( int $term_id ): bool {
		$term = get_term( $term_id, Taxonomies::INDUSTRY );
		if ( ! $term instanceof \WP_Term || $term->parent <= 0 ) {
			return false;
		}
		$sector = get_term( (int) $term->parent, Taxonomies::INDUSTRY );
		return $sector instanceof \WP_Term && 0 === (int) $sector->parent && Classification::unclassified_slug() !== $sector->slug;
	}

	/**
	 * Whether a term id exists in a taxonomy.
	 *
	 * @param int    $term_id  Term.
	 * @param string $taxonomy Taxonomy.
	 */
	private static function term_in( int $term_id, string $taxonomy ): bool {
		return get_term( $term_id, $taxonomy ) instanceof \WP_Term;
	}

	/**
	 * A profile's terms in one taxonomy.
	 *
	 * @param int    $profile_id Profile.
	 * @param string $taxonomy   Taxonomy.
	 * @return \WP_Term[]
	 */
	private function terms_of( int $profile_id, string $taxonomy ): array {
		$terms = wp_get_object_terms( $profile_id, $taxonomy );
		return is_array( $terms ) ? array_values( array_filter( $terms, static fn ( $term ): bool => $term instanceof \WP_Term ) ) : array();
	}
}
