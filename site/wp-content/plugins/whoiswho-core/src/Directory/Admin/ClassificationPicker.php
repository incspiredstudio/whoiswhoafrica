<?php
/**
 * The classification controls of Edit profile and Add profile (REQ-009, REQ-125, REQ-209): an Industry picker (the main industry
 * as a select grouped by sector with a filter box, plus the profile's other industries as removable chips and a select to add
 * one), an Organisation type dropdown (organisations and institutions only), and the place cascade Country > State (optional) >
 * City (REQ-009 as amended 2026-11-27): the State row shows once a country with states is chosen, and the City row once a state
 * is chosen (or at once for a country with no states); choosing a state narrows the cities to that state, and choosing a city
 * fills in its state. Without JavaScript every list is offered in full (states and
 * cities grouped by country, each city labelled with its state), and the server works out the state from the city.
 * classification.js adds the filter box behaviour, the chips and the narrowing. Markup only: values are read back by
 * from_request() and checked by ClassificationInput.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Directory\Admin;

use WhoIsWho\Core\Directory\Edit\ClassificationInput;
use WhoIsWho\Core\Platform\Admin\Request;

/**
 * Classification picker.
 */
final class ClassificationPicker {

	/**
	 * Field names used on Edit profile.
	 */
	public const EDIT_NAMES = array(
		'present'          => 'cls_present',
		'primary_industry' => 'cls_primary_industry',
		'industries'       => 'cls_industries',
		'org_type'         => 'cls_org_type',
		'country'          => 'cls_country',
		'state'            => 'cls_state',
		'city'             => 'cls_city',
	);

	/**
	 * Field names used on Add profile (the country keeps its earlier name). The form always carries the picker, so it has no
	 * "present" marker.
	 */
	public const ADD_NAMES = array(
		'present'          => '',
		'primary_industry' => 'primary_industry',
		'industries'       => 'industries',
		'org_type'         => 'org_type',
		'country'          => 'country',
		'state'            => 'state',
		'city'             => 'city',
	);

	/**
	 * Field names.
	 *
	 * @var array<string, string>
	 */
	private array $names;

	/**
	 * Constructor.
	 *
	 * @param array<string, string> $names EDIT_NAMES or ADD_NAMES.
	 */
	public function __construct( array $names = self::EDIT_NAMES ) {
		$this->names = $names;
	}

	/**
	 * Enqueue the script on a screen.
	 */
	public static function enqueue(): void {
		wp_enqueue_script( 'wiw-classification', plugins_url( 'assets/admin/directory/classification.js', WIW_CORE_FILE ), array(), WIW_CORE_VERSION, true );
		wp_add_inline_style( 'common', '.wiw-chips{display:flex;flex-wrap:wrap;gap:.25rem .5rem;margin:0 0 .5rem;padding:0;list-style:none}.wiw-chip{display:inline-flex;align-items:center;gap:.25rem;border:1px solid currentColor;border-radius:1rem;padding:.125rem .625rem}.wiw-filter{display:block;margin:0 0 .25rem}' );
	}

	/**
	 * The classification a request sends, or null when the form had no picker.
	 *
	 * @param Request $request Request.
	 * @return array{primary_industry: int, industries: int[], org_type: int, country: int, state: int, city: int}|null
	 */
	public function from_request( Request $request ): ?array {
		if ( '' !== $this->names['present'] && ! $request->has( $this->names['present'] ) ) {
			return null;
		}
		return array(
			'primary_industry' => $request->int( $this->names['primary_industry'] ),
			'industries'       => array_values( array_filter( $request->ints( $this->names['industries'] ), static fn ( int $id ): bool => $id > 0 ) ),
			'org_type'         => $request->int( $this->names['org_type'] ),
			'country'          => $request->int( $this->names['country'] ),
			// "Not in a state" is sent as the negative country id: no state.
			'state'            => max( 0, $request->int( $this->names['state'] ) ),
			'city'             => $request->int( $this->names['city'] ),
		);
	}

	/**
	 * The rows of the picker: name (for the label's for= and an error key), label and the input markup (escaped).
	 *
	 * @param array{primary_industry: int, industries: int[], org_type: int, country: int, state?: int, city: int} $current     Current values (no state: none).
	 * @param string                                                                                               $entity_type Entity type.
	 * @param bool                                                                                                 $required    Whether the country and, for organisations, the type are required.
	 * @return array<int, array{name: string, label: string, html: string}>
	 */
	public function rows( array $current, string $entity_type, bool $required = false ): array {
		$tree   = ClassificationInput::industry_tree();
		$places = ClassificationInput::places();
		$rows   = array();
		$rows[] = array(
			'name'  => $this->names['primary_industry'],
			'label' => __( 'Industry', 'whoiswho' ),
			'html'  => ( '' === $this->names['present'] ? '' : '<input type="hidden" name="' . esc_attr( $this->names['present'] ) . '" value="1" />' ) . $this->industry( $tree, $current ),
		);
		$rows[] = array(
			'name'  => $this->names['industries'] . '_add',
			'label' => __( 'Other industries', 'whoiswho' ),
			'html'  => $this->extras( $tree, $current['industries'] ),
		);
		if ( in_array( $entity_type, ClassificationInput::ORG_ENTITY_TYPES, true ) ) {
			$rows[] = array(
				'name'  => $this->names['org_type'],
				'label' => __( 'Organisation type', 'whoiswho' ) . ( $required ? ' *' : '' ),
				'html'  => $this->select( $this->names['org_type'], ClassificationInput::org_types(), $current['org_type'], $required, __( 'Choose a type', 'whoiswho' ) ) . $this->help( __( 'The kind of body, for example Company, University or NGO / non-profit. Add a type on Directory > Organisation types.', 'whoiswho' ) ),
			);
		}
		$rows[] = array(
			'name'  => $this->names['country'],
			'label' => __( 'Country', 'whoiswho' ) . ( $required ? ' *' : '' ),
			'html'  => $this->select( $this->names['country'], $places['countries'], $current['country'], $required, __( 'Choose a country', 'whoiswho' ) ) . $this->help( __( 'The head-office country of an organisation, or the main country of a person. Choose Pan-African for a body that covers the continent.', 'whoiswho' ) ),
		);
		$rows[] = array(
			'name'  => $this->names['state'],
			'label' => __( 'State or region (optional)', 'whoiswho' ),
			'html'  => $this->states( $places, (int) ( $current['state'] ?? 0 ) ),
		);
		$rows[] = array(
			'name'  => $this->names['city'],
			'label' => __( 'City (optional)', 'whoiswho' ),
			'html'  => $this->cities( $places, $current['city'] ),
		);
		return $rows;
	}

	/**
	 * The main industry: a filter box and a select grouped by sector, with Unclassified first.
	 *
	 * @param array<int, array{name: string, industries: array<int, string>}>                                     $tree    Industry tree.
	 * @param array{primary_industry: int, industries: int[], org_type: int, country: int, state: int, city: int} $current Current values.
	 */
	private function industry( array $tree, array $current ): string {
		$name   = $this->names['primary_industry'];
		$filter = 'wiw-f-' . $name . '-filter';
		$out    = '<label class="screen-reader-text" for="' . esc_attr( $filter ) . '">' . esc_html__( 'Filter the industries', 'whoiswho' ) . '</label>';
		$out   .= '<input type="search" id="' . esc_attr( $filter ) . '" class="wiw-filter regular-text" data-wiw-filter-for="wiw-f-' . esc_attr( $name ) . '" placeholder="' . esc_attr__( 'Type to filter the list', 'whoiswho' ) . '" hidden="hidden" />';
		$out   .= '<select id="wiw-f-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '"><option value="0">' . esc_html__( 'Not chosen', 'whoiswho' ) . '</option>';
		$unc    = ClassificationInput::unclassified_id();
		if ( $unc > 0 ) {
			$out .= '<option value="' . esc_attr( (string) $unc ) . '"' . selected( $current['primary_industry'], $unc, false ) . '>' . esc_html__( 'Unclassified (needs classification)', 'whoiswho' ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() returns a fixed attribute.
		}
		$out .= $this->grouped_options( $tree, array( $current['primary_industry'] ) ) . '</select>';
		return $out . $this->help( __( 'The main industry decides the profile\'s breadcrumb (Country, Sector, Industry). Add an industry under its sector on Directory > Industries.', 'whoiswho' ) );
	}

	/**
	 * Other industries: the profile's own as chips (untick to remove), and a select to add one.
	 *
	 * @param array<int, array{name: string, industries: array<int, string>}> $tree   Industry tree.
	 * @param int[]                                                           $extras Current extra industry ids.
	 */
	private function extras( array $tree, array $extras ): string {
		$name   = $this->names['industries'];
		$labels = array();
		foreach ( $tree as $sector ) {
			foreach ( $sector['industries'] as $id => $label ) {
				$labels[ $id ] = $label . ' (' . $sector['name'] . ')';
			}
		}
		$out = '<ul class="wiw-chips" data-wiw-chips="' . esc_attr( $name ) . '" aria-label="' . esc_attr__( 'Other industries of this profile', 'whoiswho' ) . '">';
		foreach ( $extras as $id ) {
			$out .= '<li><label class="wiw-chip"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $id ) . '" checked="checked" /> ' . esc_html( $labels[ $id ] ?? (string) $id ) . '</label></li>';
		}
		$out .= '</ul>';
		$out .= '<select id="wiw-f-' . esc_attr( $name ) . '_add" name="' . esc_attr( $name ) . '[]" data-wiw-chip-add="' . esc_attr( $name ) . '"><option value="0">' . esc_html__( 'Add another industry', 'whoiswho' ) . '</option>' . $this->grouped_options( $tree, array() ) . '</select>';
		// The script swaps the hint as chips are added or unticked, so it never says "None yet" beside a chip.
		$none = __( 'None yet. Extra industries list the profile on those pages too; they do not change its breadcrumb.', 'whoiswho' );
		$some = __( 'Untick an industry to remove it. Extra industries list the profile on those pages too; they do not change its breadcrumb.', 'whoiswho' );
		return $out . '<p class="description" data-wiw-chips-hint="' . esc_attr( $name ) . '" data-hint-none="' . esc_attr( $none ) . '" data-hint-some="' . esc_attr( $some ) . '">' . esc_html( array() === $extras ? $none : $some ) . '</p>';
	}

	/**
	 * Options grouped by sector.
	 *
	 * @param array<int, array{name: string, industries: array<int, string>}> $tree     Industry tree.
	 * @param int[]                                                           $selected Selected ids.
	 */
	private function grouped_options( array $tree, array $selected ): string {
		$out = '';
		foreach ( $tree as $sector ) {
			if ( array() === $sector['industries'] ) {
				continue;
			}
			$out .= '<optgroup label="' . esc_attr( $sector['name'] ) . '">';
			foreach ( $sector['industries'] as $id => $label ) {
				$out .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( in_array( $id, $selected, true ), true, false ) . '>' . esc_html( $label ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() returns a fixed attribute.
			}
			$out .= '</optgroup>';
		}
		return $out;
	}

	/**
	 * States grouped by country; the script shows only the chosen country's group, and shows the State row only once a country
	 * with states is chosen. A country that also has cities in no state gets a last "Not in a state" choice (value: the negative
	 * country id, read as no state), which offers those cities.
	 *
	 * @param array{countries: array<int, string>, states: array<int, array<int, string>>, cities: array<int, array<int, string>>, city_state: array<int, int>} $places Places.
	 * @param int                                                                                                                                               $state  Current state.
	 */
	private function states( array $places, int $state ): string {
		$name = $this->names['state'];
		$out  = '<select id="wiw-f-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" data-wiw-state-for="wiw-f-' . esc_attr( $this->names['country'] ) . '" aria-describedby="wiw-f-' . esc_attr( $name ) . '-hint"><option value="0">' . esc_html__( 'Choose a state', 'whoiswho' ) . '</option>';
		foreach ( $places['states'] as $country_id => $states ) {
			$label = $places['countries'][ $country_id ] ?? '';
			if ( '' === $label || array() === $states ) {
				continue;
			}
			$out .= '<optgroup label="' . esc_attr( $label ) . '" data-wiw-country="' . esc_attr( (string) $country_id ) . '">';
			foreach ( $states as $id => $state_name ) {
				$out .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( $state, $id, false ) . '>' . esc_html( $state_name ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() returns a fixed attribute.
			}
			if ( $this->has_stateless_cities( $places, (int) $country_id ) ) {
				$out .= '<option value="' . esc_attr( (string) ( 0 - (int) $country_id ) ) . '" data-wiw-no-state="1">' . esc_html__( 'Not in a state', 'whoiswho' ) . '</option>';
			}
			$out .= '</optgroup>';
		}
		$out .= '</select>';
		return $out . '<p class="description" id="wiw-f-' . esc_attr( $name ) . '-hint">' . esc_html__( 'The state, region or province in the chosen country. The cities of that state are offered next. Choose "Not in a state" for a city that sits in none.', 'whoiswho' ) . '</p>';
	}

	/**
	 * Whether a country has cities filed directly under it, in no state.
	 *
	 * @param array{countries: array<int, string>, states: array<int, array<int, string>>, cities: array<int, array<int, string>>, city_state: array<int, int>} $places     Places.
	 * @param int                                                                                                                                               $country_id Country.
	 */
	private function has_stateless_cities( array $places, int $country_id ): bool {
		foreach ( array_keys( $places['cities'][ $country_id ] ?? array() ) as $city_id ) {
			if ( 0 === (int) ( $places['city_state'][ $city_id ] ?? 0 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Cities grouped by country, each option carrying its state (data-wiw-state, 0 for none) and, without the script, labelled
	 * with it. The script shows only the chosen country's group and, when a state is chosen, only that state's cities.
	 *
	 * @param array{countries: array<int, string>, states: array<int, array<int, string>>, cities: array<int, array<int, string>>, city_state: array<int, int>} $places Places.
	 * @param int                                                                                                                                               $city   Current city.
	 */
	private function cities( array $places, int $city ): string {
		$name = $this->names['city'];
		$out  = '<select id="wiw-f-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" data-wiw-city-for="wiw-f-' . esc_attr( $this->names['country'] ) . '" data-wiw-city-state="wiw-f-' . esc_attr( $this->names['state'] ) . '" aria-describedby="wiw-f-' . esc_attr( $name ) . '-hint"><option value="0">' . esc_html__( 'Choose a city', 'whoiswho' ) . '</option>';
		foreach ( $places['cities'] as $country_id => $cities ) {
			$label = $places['countries'][ $country_id ] ?? '';
			if ( '' === $label ) {
				continue;
			}
			$out .= '<optgroup label="' . esc_attr( $label ) . '" data-wiw-country="' . esc_attr( (string) $country_id ) . '">';
			foreach ( $cities as $id => $city_name ) {
				$state      = (int) ( $places['city_state'][ $id ] ?? 0 );
				$state_name = $state > 0 ? (string) ( $places['states'][ $country_id ][ $state ] ?? '' ) : '';
				$text       = '' === $state_name ? $city_name : sprintf( /* translators: 1: city, 2: its state. */ __( '%1$s (%2$s)', 'whoiswho' ), $city_name, $state_name );
				$out       .= '<option value="' . esc_attr( (string) $id ) . '" data-wiw-state="' . esc_attr( (string) $state ) . '" data-wiw-name="' . esc_attr( $city_name ) . '"' . selected( $city, $id, false ) . '>' . esc_html( $text ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() returns a fixed attribute.
			}
			$out .= '</optgroup>';
		}
		$out .= '</select>';
		return $out . '<p class="description" id="wiw-f-' . esc_attr( $name ) . '-hint">' . esc_html__( 'Only the cities of the chosen state (or country) are offered. Add a city on Directory > Countries, states & cities, with its state or country as Parent.', 'whoiswho' ) . '</p>';
	}

	/**
	 * A plain select with an empty first option.
	 *
	 * @param string             $name        Name and id suffix.
	 * @param array<int, string> $options     Id => label.
	 * @param int                $value       Selected id.
	 * @param bool               $required    Required.
	 * @param string             $placeholder First option text.
	 */
	private function select( string $name, array $options, int $value, bool $required, string $placeholder ): string {
		$out = '<select id="wiw-f-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '"' . ( $required ? ' required="required"' : '' ) . '><option value="">' . esc_html( $placeholder ) . '</option>';
		foreach ( $options as $id => $label ) {
			$out .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( $value, $id, false ) . '>' . esc_html( $label ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() returns a fixed attribute.
		}
		return $out . '</select>';
	}

	/**
	 * The "Missing an option?" line under the classification fields: links to the Industries, Countries, states & cities and
	 * Organisation types lists for a user who may manage them (manage_terms), or who to ask otherwise.
	 */
	public static function manage_links(): string {
		if ( ! current_user_can( TermMenus::CAPABILITY ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- listed in config/capabilities.php.
			return '<p class="description wiw-manage-lists">' . esc_html__( 'Missing an industry, organisation type or place? Ask an Editor or the Administrator to add it to the lists.', 'whoiswho' ) . '</p>';
		}
		$links = array();
		foreach ( TermMenus::labels() as $taxonomy => $label ) {
			$links[] = '<a href="' . esc_url( admin_url( TermMenus::url( $taxonomy ) ) ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'whoiswho' ) . '</span></a>';
		}
		return '<p class="description wiw-manage-lists">' . esc_html__( 'Missing an option? Add it to its list, then reload this page:', 'whoiswho' ) . ' ' . implode( ' · ', $links ) . '</p>';
	}

	/**
	 * A line of help text.
	 *
	 * @param string $text Text.
	 */
	private function help( string $text ): string {
		return '<p class="description">' . esc_html( $text ) . '</p>';
	}
}
