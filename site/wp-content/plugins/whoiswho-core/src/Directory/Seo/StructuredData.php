<?php
/**
 * Schema.org JSON-LD for a profile page (REQ-006, REQ-139, REQ-140, REQ-217): Person for individuals and entrepreneurs,
 * Organization for businesses and institutions. It is built only from the allowlisted, sourced facts of the public read model,
 * never carries an email, phone, street or home address, age or any forbidden attribute, and is not output at all for a page whose state policy
 * has no schema (pending review, unpublished, anything not public). Schema another plugin tries to add to such a page is
 * emptied through the filters of the common SEO plugins. An organisation's head-office place (the public place line: city, state
 * and country; REQ-009 as amended 2026-11-27) is given as a PostalAddress with addressLocality, addressRegion (the state, when
 * there is one) and addressCountry, and nothing finer. A person gets no address of any kind (REQ-140).
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Directory\Seo;

use WhoIsWho\Core\Directory\PublicProfile;
use WhoIsWho\Core\Directory\Url\ProfileRoute;

/**
 * Structured data.
 */
final class StructuredData {

	/**
	 * Hook the output and the filters.
	 */
	public function register(): void {
		add_action( 'wp_head', array( $this, 'print_schema' ), 2 );
		add_filter( 'wpseo_json_ld_output', array( $this, 'block_foreign_output' ), 99 );
		add_filter( 'wpseo_schema_graph', array( $this, 'block_foreign_graph' ), 99 );
		add_filter( 'rank_math/json_ld', array( $this, 'block_foreign_graph' ), 99 );
		add_filter( 'aioseo_schema_output', array( $this, 'block_foreign_graph' ), 99 );
	}

	/**
	 * Print the markup for the profile page being served.
	 */
	public function print_schema(): void {
		$profile = $this->current_profile();
		if ( null !== $profile ) {
			echo $this->render( $profile ) . $this->render_breadcrumb( $profile ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON encoded with the hex flags; no markup can break out of the script element.
		}
	}

	/**
	 * The data for a profile, or null when its state allows none.
	 *
	 * @param PublicProfile $profile Profile (from the read model).
	 * @return array<string, mixed>|null
	 */
	public function for_profile( PublicProfile $profile ): ?array {
		if ( ! $profile->policy->has_schema ) {
			return null;
		}
		$person = in_array( $profile->entity_type, array( 'individual', 'entrepreneur' ), true );
		$data   = array(
			'@context' => 'https://schema.org',
			'@type'    => $person ? 'Person' : 'Organization',
			'name'     => $profile->name,
			'url'      => $profile->url,
		);
		if ( $person ) {
			$this->put( $data, 'jobTitle', $this->text( $profile, 'current_title' ) );
			$org = $this->text( $profile, 'current_organisation' );
			if ( '' !== $org ) {
				$data['worksFor'] = array(
					'@type' => 'Organization',
					'name'  => $org,
				);
			}
			$industry = $profile->classification()['industry'];
			$this->put( $data, 'knowsAbout', null === $industry ? '' : $industry['name'] );
			$this->put( $data, 'award', $this->items( $profile, 'published_awards' ) );
			$roles = $this->items( $profile, 'public_record_roles' );
			if ( array() !== $roles ) {
				$data['hasOccupation'] = array_map(
					static fn ( string $role ): array => array(
						'@type' => 'Occupation',
						'name'  => $role,
					),
					$roles
				);
			}
			$this->put( $data, 'sameAs', $this->urls( $this->text( $profile, 'official_website' ) ) );
		} else {
			$this->put( $data, 'description', $this->text( $profile, 'summary' ) );
			$this->put( $data, 'foundingDate', $this->text( $profile, 'year_founded' ) );
			$this->put( $data, 'sameAs', $this->urls( $this->text( $profile, 'website' ) ) );
			$address = $this->address( $profile );
			if ( null !== $address ) {
				$data['address'] = $address;
			}
		}//end if
		return $data;
	}

	/**
	 * The BreadcrumbList for a profile, matching the breadcrumb on the page: Country, Sector, Industry, then the profile. An
	 * unclassified profile gives Country, then the profile; one with no country gives the directory, then the profile. Null when
	 * the state allows no schema.
	 *
	 * @param PublicProfile $profile Profile (from the read model).
	 * @return array<string, mixed>|null
	 */
	public function breadcrumb_for( PublicProfile $profile ): ?array {
		if ( ! $profile->policy->has_schema ) {
			return null;
		}
		$tree   = $profile->classification();
		$crumbs = array();
		if ( null === $tree['country'] ) {
			$crumbs[] = array( 'Directory', home_url( '/directory/' ) );
		} else {
			$crumbs[] = array( $tree['country']['name'], $tree['country']['url'] );
			if ( null !== $tree['sector'] && null !== $tree['industry'] ) {
				$crumbs[] = array( $tree['sector']['name'], $tree['sector']['url'] );
				$crumbs[] = array( $tree['industry']['name'], $tree['industry']['url'] );
			}
		}
		$crumbs[] = array( $profile->name, $profile->url );
		$items    = array();
		foreach ( $crumbs as $i => list( $name, $url ) ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'name'     => $name,
				'item'     => $url,
			);
		}
		return array(
			'@context'        => 'https://schema.org',
			'@type'           => 'BreadcrumbList',
			'itemListElement' => $items,
		);
	}

	/**
	 * An organisation's head-office place as a PostalAddress: the city (addressLocality), its state (addressRegion) and the
	 * country's two-letter code (addressCountry; the name when it has no code, nothing for Pan-African). Null with none of them.
	 *
	 * @param PublicProfile $profile Profile.
	 * @return array<string, string>|null
	 */
	private function address( PublicProfile $profile ): ?array {
		$place   = $profile->place();
		$country = $profile->classification()['country'];
		$out     = array( '@type' => 'PostalAddress' );
		$this->put_text( $out, 'addressLocality', (string) ( $place['city'] ?? '' ) );
		$this->put_text( $out, 'addressRegion', (string) ( $place['state'] ?? '' ) );
		if ( null !== $country ) {
			$code = strtoupper( (string) $country['code'] );
			$name = 'PAN' === $code ? '' : (string) $country['name'];
			$iso  = 1 === preg_match( '/^[A-Z]{2}$/', $code );
			$this->put_text( $out, 'addressCountry', $iso ? $code : $name );
		}
		return count( $out ) > 1 ? $out : null;
	}

	/**
	 * Set a text key when the value is not empty.
	 *
	 * @param array<string, string> $data  Data.
	 * @param string                $key   Key.
	 * @param string                $value Value.
	 */
	private function put_text( array &$data, string $key, string $value ): void {
		$value = trim( $value );
		if ( '' !== $value ) {
			$data[ $key ] = $value;
		}
	}

	/**
	 * The profile's script element, or an empty string when the profile has no schema.
	 *
	 * @param PublicProfile $profile Profile.
	 */
	public function render( PublicProfile $profile ): string {
		return $this->script( $this->for_profile( $profile ) );
	}

	/**
	 * The BreadcrumbList script element, or an empty string when the profile has no schema.
	 *
	 * @param PublicProfile $profile Profile.
	 */
	public function render_breadcrumb( PublicProfile $profile ): string {
		return $this->script( $this->breadcrumb_for( $profile ) );
	}

	/**
	 * One JSON-LD script element, or an empty string for no data.
	 *
	 * @param array<string, mixed>|null $data Data.
	 */
	private function script( ?array $data ): string {
		if ( null === $data ) {
			return '';
		}
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		return false === $json ? '' : '<script type="application/ld+json">' . $json . "</script>\n";
	}

	/**
	 * Switch off another plugin's on/off schema filter on a profile page that carries none.
	 *
	 * @param mixed $output Value so far.
	 * @return mixed
	 */
	public function block_foreign_output( $output ) {
		return $this->foreign_blocked() ? false : $output;
	}

	/**
	 * Empty another plugin's schema graph on a profile page that carries none.
	 *
	 * @param mixed $graph Value so far.
	 * @return mixed
	 */
	public function block_foreign_graph( $graph ) {
		return $this->foreign_blocked() ? array() : $graph;
	}

	/**
	 * Whether the page being served is a profile page whose state allows no schema.
	 */
	private function foreign_blocked(): bool {
		$id   = (int) get_query_var( ProfileRoute::ID_VAR );
		$slug = get_query_var( ProfileRoute::QUERY_VAR );
		if ( $id < 1 ) {
			return is_string( $slug ) && '' !== $slug;
		}
		$profile = PublicProfile::find_by_id( $id );
		return null === $profile || ! $profile->policy->has_schema;
	}

	/**
	 * The profile of the page being served, when it is one.
	 */
	private function current_profile(): ?PublicProfile {
		$id = (int) get_query_var( ProfileRoute::ID_VAR );
		return $id > 0 ? PublicProfile::find_by_id( $id ) : null;
	}

	/**
	 * A sourced fact as text.
	 *
	 * @param PublicProfile $profile Profile.
	 * @param string        $key     Field.
	 */
	private function text( PublicProfile $profile, string $key ): string {
		$value = $profile->facts[ $key ]['value'] ?? '';
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * A sourced list fact as strings.
	 *
	 * @param PublicProfile $profile Profile.
	 * @param string        $key     Field.
	 * @return string[]
	 */
	private function items( PublicProfile $profile, string $key ): array {
		$value = $profile->facts[ $key ]['value'] ?? array();
		$items = is_array( $value ) ? $value : ( is_string( $value ) && '' !== $value ? array( $value ) : array() );
		return array_values( array_filter( array_map( static fn ( $item ): string => is_scalar( $item ) ? trim( (string) $item ) : '', $items ), static fn ( string $item ): bool => '' !== $item ) );
	}

	/**
	 * An address as a one-item list when it is a web address.
	 *
	 * @param string $url Address.
	 * @return string[]
	 */
	private function urls( string $url ): array {
		return 1 === preg_match( '#^https?://#i', $url ) ? array( esc_url_raw( $url ) ) : array();
	}

	/**
	 * Set a key when the value is not empty.
	 *
	 * @param array<string, mixed>     $data  Data.
	 * @param string                   $key   Key.
	 * @param string|array<int, mixed> $value Value.
	 */
	private function put( array &$data, string $key, $value ): void {
		if ( '' !== $value && array() !== $value ) {
			$data[ $key ] = $value;
		}
	}
}
