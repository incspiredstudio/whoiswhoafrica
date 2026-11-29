<?php
/**
 * Country > State > City (REQ-009 as amended 2026-11-27): the state kind and its rules on the term screens, cities under a state
 * or directly under their country, the walk up to the country-kind ancestor that every reader uses (classification input, the
 * classifier, the public read model, the place line, structured data, the directory's country filter, the import's cities), the
 * picker's Country > State > City cascade, and the backfill migration that files cities under their states. Plain TestCase on
 * the real tables; cleans up after itself.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Tests\Integration\Directory;

use WhoIsWho\Core\Directory\Admin\ClassificationPicker;
use WhoIsWho\Core\Directory\Admin\TermFields;
use WhoIsWho\Core\Directory\Classification;
use WhoIsWho\Core\Directory\Edit\ClassificationInput;
use WhoIsWho\Core\Directory\Edit\EditRefused;
use WhoIsWho\Core\Directory\PlaceStateBackfill;
use WhoIsWho\Core\Directory\Places;
use WhoIsWho\Core\Directory\ProfileClassifier;
use WhoIsWho\Core\Directory\ProfileList;
use WhoIsWho\Core\Directory\ProfileType;
use WhoIsWho\Core\Directory\PublicProfile;
use WhoIsWho\Core\Directory\Seo\StructuredData;
use WhoIsWho\Core\Directory\State\ProvenanceRepository;
use WhoIsWho\Core\Directory\State\PubState;
use WhoIsWho\Core\Directory\State\StateRepository;
use WhoIsWho\Core\Directory\Taxonomies;
use WhoIsWho\Core\Directory\Url\OldTermSlugRedirect;
use WhoIsWho\Core\Import\Mapping\TermMapper;
use WhoIsWho\Core\Platform\Admin\Request;
use WhoIsWho\Core\Platform\Capabilities\CapabilityCatalogue;
use WhoIsWho\Core\Platform\Capabilities\RoleSync;
use WhoIsWho\Core\Platform\Migrations\MigrationInterface;
use WhoIsWho\Core\Platform\Migrations\Runner;
use WhoIsWho\Core\Review\StateMachine;
use WhoIsWho\Tests\TestCase;

final class PlaceStatesTest extends TestCase {

	/**
	 * Posts to remove.
	 *
	 * @var int[]
	 */
	private array $posts = array();

	/**
	 * Terms to remove, last made first.
	 *
	 * @var int[]
	 */
	private array $terms = array();

	/**
	 * Users to remove.
	 *
	 * @var int[]
	 */
	private array $users = array();

	/**
	 * Request globals before the test.
	 *
	 * @var array<string, mixed>
	 */
	private array $post_before = array();

	private int $audit_floor = 0;

	private string $suffix = '';

	private string $iso = '';

	private int $country = 0;

	private int $state = 0;

	private int $city = 0;

	private int $loose = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->requireWordPress();
		( new Runner( dirname( __DIR__, 3 ) . '/wp-content/plugins/whoiswho-core/migrations', false, false ) )->run();
		if ( ! post_type_exists( ProfileType::POST_TYPE ) ) {
			( new ProfileType() )->register();
		}
		( new Taxonomies() )->register();
		remove_role( 'wiw_reviewer' );
		remove_role( 'wiw_editor' );
		delete_option( RoleSync::OPTION_SYNCED );
		( new RoleSync( new CapabilityCatalogue() ) )->sync();
		wp_set_current_user( 0 );
		$this->post_before = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- test restores the globals.
		global $wpdb;
		$this->audit_floor = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$wpdb->prefix}wiw_audit_log" ); // phpcs:ignore WordPress.DB
		$this->suffix      = strtolower( wp_generate_password( 6, false, false ) );
		$this->iso         = $this->free_iso();
		$this->country     = $this->place( 'Qwvstateland ' . $this->suffix, 0, Taxonomies::KIND_COUNTRY, $this->iso );
		$this->state       = $this->place( 'Qwv Coast State ' . $this->suffix, $this->country, Taxonomies::KIND_STATE, $this->iso . '-CO' );
		$this->city        = $this->place( 'Qwvport ' . $this->suffix, $this->state, Taxonomies::KIND_CITY );
		$this->loose       = $this->place( 'Qwvhill ' . $this->suffix, $this->country, Taxonomies::KIND_CITY );
	}

	protected function tearDown(): void {
		global $wpdb;
		$_POST = $this->post_before;
		foreach ( $this->posts as $id ) {
			wp_delete_post( $id, true );
			$wpdb->delete( StateRepository::table(), array( 'profile_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( ProvenanceRepository::table(), array( 'profile_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		foreach ( array_reverse( $this->terms ) as $term ) {
			wp_delete_term( $term, Taxonomies::PLACE );
		}
		foreach ( $this->users as $user_id ) {
			wp_delete_user( $user_id );
		}
		$this->posts = array();
		$this->terms = array();
		$this->users = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * A two-letter code no place uses yet.
	 */
	private function free_iso(): string {
		for ( $i = 0; $i < 200; $i++ ) {
			$code = 'Q' . chr( 65 + random_int( 0, 25 ) );
			if ( null === Classification::country_id( $code ) ) {
				return $code;
			}
		}
		$this->fail( 'No free test country code.' );
	}

	private function place( string $name, int $parent_id, string $kind, string $iso = '', string $slug = '' ): int {
		$args = array( 'parent' => $parent_id );
		if ( '' !== $slug ) {
			$args['slug'] = $slug;
		}
		$made = wp_insert_term( $name, Taxonomies::PLACE, $args );
		$this->assertIsArray( $made, $name );
		$id = (int) $made['term_id'];
		update_term_meta( $id, Taxonomies::META_KIND, $kind );
		if ( '' !== $iso ) {
			update_term_meta( $id, Taxonomies::META_ISO, $iso );
		}
		$this->terms[] = $id;
		return $id;
	}

	private function profile( string $name, string $type, array $places, bool $reviewed = true ): int {
		$id            = (int) wp_insert_post(
			array(
				'post_type'  => ProfileType::POST_TYPE,
				'post_title' => $name,
			)
		);
		$this->posts[] = $id;
		$machine       = new StateMachine();
		$machine->enter( $id, PubState::PUBLISHED_PENDING, array( 'entity_type' => $type ) );
		if ( $reviewed ) {
			$machine->transition( $id, PubState::PUBLISHED_REVIEWED, '', 1 );
		}
		( new ProfileClassifier() )->assign( $id, $type, $places );
		return $id;
	}

	private function editor(): int {
		$id            = (int) wp_insert_user(
			array(
				'user_login' => 'plc_' . bin2hex( random_bytes( 4 ) ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'wiw_editor',
			)
		);
		$this->users[] = $id;
		wp_set_current_user( $id );
		return $id;
	}

	public function test_REQ_009_a_state_needs_a_country_as_parent_and_a_city_a_state_or_a_country(): void {
		$fields = new TermFields();
		$state  = static fn ( array $data, int $id = 0 ): ?string => $fields->refusal( Taxonomies::PLACE, $data + array( 'kind' => Taxonomies::KIND_STATE ), $id );
		$this->assertNull( $state( array( 'parent' => $this->country ) ), 'a state under its country' );
		$this->assertNull(
			$state(
				array(
					'parent' => $this->country,
					'code'   => 'NG-LA',
				)
			),
			'with an ISO 3166-2 code'
		);
		$this->assertSame( 'state_parent', $state( array() ), 'a state needs a parent' );
		$this->assertSame( 'state_parent', $state( array( 'parent' => $this->state ) ), 'no state under a state' );
		$this->assertSame( 'state_parent', $state( array( 'parent' => $this->loose ) ), 'no state under a city' );
		$this->assertSame(
			'state_code',
			$state(
				array(
					'parent' => $this->country,
					'code'   => 'LAGOS',
				)
			)
		);
		$city = static fn ( int $parent_id, int $id = 0 ): ?string => $fields->refusal(
			Taxonomies::PLACE,
			array(
				'kind'   => Taxonomies::KIND_CITY,
				'parent' => $parent_id,
			),
			$id
		);
		$this->assertNull( $city( $this->state ), 'a city under its state' );
		$this->assertNull( $city( $this->country ), 'a city directly under its country: states are optional' );
		$this->assertSame( 'city_parent', $city( $this->loose ), 'not under another city' );
		$this->assertSame( 'city_parent', $city( 0 ) );
		$this->assertSame( 'city_children', $city( $this->country, $this->state ), 'a state with cities under it cannot become a city' );
		$this->assertSame( 'kind', $fields->refusal( Taxonomies::PLACE, array( 'kind' => 'region' ) ) );
		foreach ( array( 'state_parent', 'state_code', 'city_parent', 'city_children', 'state_children' ) as $code ) {
			$this->assertNotSame( TermFields::message( 'unknown' ), TermFields::message( $code ), $code . ' has its own words' );
		}
		$this->assertArrayHasKey( Taxonomies::KIND_STATE, TermFields::kinds() );
	}

	public function test_REQ_009_the_term_screen_explains_each_kind_and_saves_a_state_code(): void {
		$fields = new TermFields();
		ob_start();
		$fields->add_fields( Taxonomies::PLACE );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<option value="state">State or region</option>', $html );
		$this->assertStringContainsString( 'id="wiw_place_kind-help"', $html, 'the kind select has its help' );
		$this->assertStringContainsString( 'A state (also a region, province, governorate or county) needs its country as Parent', $html );
		$this->assertStringContainsString( 'NG-LA', $html, 'the code help gives a state example' );

		$this->editor();
		$_POST = array(
			TermFields::NONCE_FIELD => wp_create_nonce( TermFields::NONCE ),
			'wiw_place_kind'        => Taxonomies::KIND_STATE,
			'wiw_iso_code'          => ' ng-la ',
		);
		$made  = $this->place( 'Qwv Saved State ' . $this->suffix, $this->country, Taxonomies::KIND_CITY );
		$fields->saved( $made );
		$this->assertSame( Taxonomies::KIND_STATE, get_term_meta( $made, Taxonomies::META_KIND, true ) );
		$this->assertSame( 'NG-LA', get_term_meta( $made, Taxonomies::META_ISO, true ) );
		$this->assertSame( 'NG-LA', Taxonomies::sanitize_code( 'ng-la' ) );
		$this->assertSame( 'NGA', Taxonomies::sanitize_code( 'n.g.a.x' ), 'other values keep their first three letters' );
	}

	public function test_REQ_009_state_slugs_never_collide_with_a_city_and_renaming_keeps_the_old_one(): void {
		$base = 'qwvlagos-' . $this->suffix;
		$this->place( 'Qwvlagos ' . $this->suffix, $this->country, Taxonomies::KIND_CITY, '', $base );
		$this->assertSame( $base . '-state', Places::state_slug( 'Qwvlagos ' . $this->suffix, $this->country ), 'Lagos State and Lagos city do not collide' );
		$this->assertSame( 'qwvnew-' . $this->suffix, Places::state_slug( 'Qwvnew ' . $this->suffix, $this->country ), 'a free name keeps its slug' );
		$this->place( 'Qwvlagos State ' . $this->suffix, $this->country, Taxonomies::KIND_STATE, '', $base . '-state' );
		$this->assertSame( $base . '-' . strtolower( $this->iso ), Places::state_slug( 'Qwvlagos ' . $this->suffix, $this->country ), 'then the country code' );

		// On the term screen, a new state whose slug is taken gets the "-state" form.
		$this->editor();
		$_POST = array(
			TermFields::NONCE_FIELD => wp_create_nonce( TermFields::NONCE ),
			'wiw_place_kind'        => Taxonomies::KIND_STATE,
		);
		$this->assertSame(
			'qwvport-' . $this->suffix . '-state',
			( new TermFields() )->state_slug(
				'qwvport-' . $this->suffix . '-2',
				(object) array(
					'taxonomy' => Taxonomies::PLACE,
					'parent'   => $this->country,
				),
				'qwvport-' . $this->suffix
			)
		);

		$old = (string) get_term( $this->state, Taxonomies::PLACE )->slug;
		wp_update_term( $this->state, Taxonomies::PLACE, array( 'slug' => 'qwv-renamed-' . $this->suffix ) );
		$this->assertContains( $old, get_term_meta( $this->state, TermFields::META_OLD_SLUGS, false ) );
		$this->assertSame( 'qwv-renamed-' . $this->suffix, OldTermSlugRedirect::current_slug( $old, Taxonomies::PLACE ) );
	}

	public function test_REQ_009_every_reader_walks_up_to_the_country_kind_ancestor(): void {
		$this->assertSame( $this->country, Places::country_of( $this->city ), 'through the state' );
		$this->assertSame( $this->country, Places::country_of( $this->loose ), 'directly under the country' );
		$this->assertSame( $this->country, Places::country_of( $this->state ) );
		$this->assertSame( $this->country, Places::country_of( $this->country ) );
		$this->assertSame( $this->country, ( new ProfileClassifier() )->country_of( $this->city ) );
		$this->assertSame( $this->state, Places::state_of( $this->city ) );
		$this->assertNull( Places::state_of( $this->loose ) );
		$this->assertNull( Places::state_of( $this->country ) );
		$this->assertTrue( Places::in_country( $this->city, $this->country ) );
		$this->assertNull( Places::country_of( 0 ) );

		// The classifier: a city under a state belongs to the state's country; the primary country is set from it.
		$id = $this->profile( 'Qwv Walk Body ' . $this->suffix, 'organisation', array( 'city_id' => $this->city ) );
		$this->assertSame( (string) $this->country, get_post_meta( $id, Classification::PRIMARY_COUNTRY_META, true ) );
		$terms = wp_get_object_terms( $id, Taxonomies::PLACE, array( 'fields' => 'ids' ) );
		$this->assertEqualsCanonicalizing( array( $this->country, $this->city ), array_map( 'intval', $terms ), 'the city is kept, the state is implied' );

		// Classification input: current() gives the implied state.
		$current = ( new ClassificationInput() )->current( $id );
		$this->assertSame( $this->country, $current['country'] );
		$this->assertSame( $this->state, $current['state'] );
		$this->assertSame( $this->city, $current['city'] );

		// The public read model: the place line names the state; the breadcrumb's country is the country.
		$profile = PublicProfile::find_by_id( $id );
		$this->assertNotNull( $profile );
		$place = $profile->place();
		$this->assertSame( 'Qwvport ' . $this->suffix, $place['city'] );
		$this->assertSame( 'Qwv Coast State ' . $this->suffix, $place['state'] );
		$this->assertSame( 'Qwvstateland ' . $this->suffix, $place['country'] );
		$this->assertSame( 'Qwvstateland ' . $this->suffix, $profile->classification()['country']['name'] );

		// Without the stored primary, the fallback walks up from the city through its state.
		delete_post_meta( $id, Classification::PRIMARY_COUNTRY_META );
		$this->assertSame( 'Qwvstateland ' . $this->suffix, PublicProfile::find_by_id( $id )->classification()['country']['name'] );

		// The theme's place line: City, State, Country.
		$this->assertTrue( function_exists( 'wiw_profile_where' ), 'the theme is loaded' );
		$this->assertSame( 'Qwvport ' . $this->suffix . ', Qwv Coast State ' . $this->suffix . ', Qwvstateland ' . $this->suffix, wiw_profile_where( $profile )[0] );
	}

	public function test_REQ_009_classification_input_checks_the_state_and_a_city_implies_it(): void {
		$input  = new ClassificationInput();
		$wanted = array(
			'country' => $this->country,
			'city'    => $this->city,
		);
		$out    = $input->normalise( $wanted, 'organisation' );
		$this->assertSame( $this->state, $out['state'], 'saving a city implies its state' );
		$this->assertSame( $this->city, $out['city'] );
		$this->assertSame( $this->state, $input->normalise( $wanted + array( 'state' => $this->state ), 'organisation' )['state'] );
		$this->assertSame( 0, $input->normalise( array( 'country' => $this->country, 'city' => $this->loose ), 'organisation' )['state'], 'a city with no state' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short test value.
		$this->assertSame( $this->state, $input->normalise( array( 'country' => $this->country, 'state' => $this->state ), 'organisation' )['state'], 'a state alone' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short test value.
		$other   = $this->place( 'Qwv Other State ' . $this->suffix, $this->country, Taxonomies::KIND_STATE );
		$foreign = (int) Classification::ensure_country( 'GH' );
		$bad     = array(
			'city'  => array(
				'country' => $this->country,
				'state'   => $other,
				'city'    => $this->city,
			),
			'state' => array(
				'country' => $foreign,
				'state'   => $this->state,
			),
		);
		foreach ( $bad as $field => $value ) {
			try {
				$input->normalise( $value, 'organisation' );
				$this->fail( $field . ' was accepted' );
			} catch ( EditRefused $refused ) {
				$this->assertSame( $field, $refused->field() );
			}
		}

		// A state alone is kept on the profile when there is no city.
		$id = $this->profile(
			'Qwv State Only ' . $this->suffix,
			'organisation',
			array(
				'country_id' => $this->country,
				'state_id'   => $this->state,
			)
		);
		$this->assertSame( $this->state, $input->current( $id )['state'] );
		$this->assertSame( 'Qwv Coast State ' . $this->suffix, PublicProfile::find_by_id( $id )->place()['state'] );
	}

	public function test_REQ_009_the_country_filter_includes_states_and_their_cities(): void {
		$in_state = $this->profile( 'Qwv Filter In State ' . $this->suffix, 'organisation', array( 'city_id' => $this->city ) );
		$loose    = $this->profile( 'Qwv Filter Loose ' . $this->suffix, 'organisation', array( 'city_id' => $this->loose ) );
		$list     = new ProfileList();
		$slug     = (string) get_term( $this->country, Taxonomies::PLACE )->slug;
		$ids      = array_map( static fn ( $p ): int => $p->id, $list->query( 'all', array( 'country' => $slug ) )['profiles'] );
		$this->assertEqualsCanonicalizing( array( $in_state, $loose ), $ids, 'cities under a state and directly under the country' );
		$city_slug = (string) get_term( $this->city, Taxonomies::PLACE )->slug;
		$this->assertSame( array( $in_state ), array_map( static fn ( $p ): int => $p->id, $list->query( 'all', array( 'city' => $city_slug ) )['profiles'] ) );
		$state_slug = (string) get_term( $this->state, Taxonomies::PLACE )->slug;
		$this->assertSame( 0, $list->query( 'all', array( 'country' => $state_slug ) )['total'], 'a state is not a country filter' );
		$this->assertSame( 0, $list->query( 'all', array( 'city' => $state_slug ) )['total'], 'nor a city filter' );
		$this->assertTrue( function_exists( 'wiw_directory_filter_options' ), 'the theme is loaded' );
		$this->assertArrayHasKey( $slug, wiw_directory_filter_options( 'country' ) );
		$this->assertArrayNotHasKey( $state_slug, wiw_directory_filter_options( 'country' ), 'the country filter offers no state' );
		$this->assertArrayNotHasKey( $state_slug, wiw_directory_filter_options( 'city' ) );
		$this->assertArrayHasKey( $city_slug, wiw_directory_filter_options( 'city' ) );
	}

	public function test_REQ_009_the_picker_cascades_country_state_city_and_works_without_script(): void {
		$current = ClassificationInput::blank();
		$rows    = ( new ClassificationPicker( ClassificationPicker::ADD_NAMES ) )->rows(
			array_merge(
				$current,
				array(
					'country' => $this->country,
					'state'   => $this->state,
					'city'    => $this->city,
				)
			),
			'organisation',
			true
		);
		$names   = array_column( $rows, 'name' );
		$this->assertSame( array( 'country', 'state', 'city' ), array_values( array_intersect( $names, array( 'country', 'state', 'city' ) ) ), 'Country, then State, then City' );
		$html = implode( '', array_column( $rows, 'html' ) );
		$this->assertStringContainsString( 'id="wiw-f-state" name="state" data-wiw-state-for="wiw-f-country"', $html );
		$this->assertMatchesRegularExpression( '#<optgroup label="Qwvstateland [a-z0-9]+" data-wiw-country="' . $this->country . '"><option value="' . $this->state . '" selected=\'selected\'>Qwv Coast State#', $html, 'states grouped by country' );
		$this->assertStringContainsString( 'data-wiw-city-for="wiw-f-country" data-wiw-city-state="wiw-f-state"', $html );
		$this->assertMatchesRegularExpression( '#<option value="' . $this->city . '" data-wiw-state="' . $this->state . '" data-wiw-name="Qwvport [a-z0-9]+" selected=\'selected\'>Qwvport [a-z0-9]+ \(Qwv Coast State [a-z0-9]+\)</option>#', $html, 'without the script a city names its state' );
		$this->assertMatchesRegularExpression( '#<option value="' . $this->loose . '" data-wiw-state="0" data-wiw-name="Qwvhill [a-z0-9]+">Qwvhill [a-z0-9]+</option>#', $html, 'a city with no state is offered under its country' );
		$this->assertSame( 2, preg_match_all( '#<optgroup label="Qwvstateland [a-z0-9]+" data-wiw-country="' . $this->country . '">#', $html ), 'one group in the State select and one in the City select' );
		$labels = array_column( $rows, 'label', 'name' );
		$this->assertSame( 'State or region (optional)', $labels['state'] );

		$places = ClassificationInput::places();
		$this->assertSame( $this->state, $places['city_state'][ $this->city ] );
		$this->assertArrayHasKey( $this->city, $places['cities'][ $this->country ], 'a city under a state is listed under its country' );
		$this->assertArrayNotHasKey( $this->state, $places['countries'] );

		$edit = implode( '', array_column( ( new ClassificationPicker() )->rows( ClassificationInput::blank(), 'organisation' ), 'html' ) );
		$this->assertStringContainsString( 'name="cls_state"', $edit, 'Edit profile has the same cascade' );
	}

	public function test_REQ_009_a_country_with_cities_in_no_state_offers_not_in_a_state(): void {
		$html = implode( '', array_column( ( new ClassificationPicker( ClassificationPicker::ADD_NAMES ) )->rows( ClassificationInput::blank(), 'organisation', true ), 'html' ) );
		$this->assertStringContainsString( '<option value="0">Choose a state</option>', $html, 'the State select starts empty' );
		$this->assertStringContainsString( '<option value="-' . $this->country . '" data-wiw-no-state="1">Not in a state</option>', $html, 'the loose city stays reachable' );
		$this->assertStringContainsString( 'Choose &quot;Not in a state&quot; for a city that sits in none.', $html );

		$picked = ( new ClassificationPicker( ClassificationPicker::ADD_NAMES ) )->from_request(
			new Request(
				array(
					'country' => (string) $this->country,
					'state'   => '-' . $this->country,
					'city'    => (string) $this->loose,
				)
			)
		);
		$this->assertIsArray( $picked );
		$this->assertSame( 0, $picked['state'], '"Not in a state" is read as no state' );
		$this->assertSame( $this->loose, $picked['city'] );
	}

	public function test_REQ_009_structured_data_gives_an_organisation_its_region_and_a_person_no_address(): void {
		$org     = $this->profile( 'Qwv Schema Body ' . $this->suffix, 'organisation', array( 'city_id' => $this->city ) );
		$data    = ( new StructuredData() )->for_profile( PublicProfile::find_by_id( $org ) );
		$address = $data['address'] ?? null;
		$this->assertIsArray( $address );
		$this->assertSame( 'PostalAddress', $address['@type'] );
		$this->assertSame( 'Qwvport ' . $this->suffix, $address['addressLocality'] );
		$this->assertSame( 'Qwv Coast State ' . $this->suffix, $address['addressRegion'] );
		$this->assertSame( $this->iso, $address['addressCountry'] );

		$loose = ( new StructuredData() )->for_profile( PublicProfile::find_by_id( $this->profile( 'Qwv Schema Loose ' . $this->suffix, 'organisation', array( 'city_id' => $this->loose ) ) ) );
		$this->assertArrayNotHasKey( 'addressRegion', $loose['address'], 'no state, no region' );

		$person = ( new StructuredData() )->for_profile( PublicProfile::find_by_id( $this->profile( 'Qwv Schema Person ' . $this->suffix, 'individual', array( 'city_id' => $this->city ) ) ) );
		$this->assertStringNotContainsString( 'address', (string) wp_json_encode( $person ), 'a person never gets an address (REQ-140)' );
	}

	public function test_REQ_009_an_import_finds_a_city_under_its_state_and_still_adds_an_unknown_one_under_the_country(): void {
		$mapper = new TermMapper();
		$iso    = $this->iso;
		$record = static fn ( string $city ): array => array(
			'country' => $iso,
			'fields'  => array( 'hq_city' => array( 'value' => $city ) ),
		);
		$found  = $mapper->city_for( $record( 'Qwvport ' . $this->suffix ) );
		$this->assertSame( $this->city, $found, 'the city under the state, not a second one under the country' );
		$made = $mapper->city_for( $record( 'Qwvnewtown ' . $this->suffix ) );
		$this->assertIsInt( $made, 'an unknown city is never refused' );
		$this->terms[] = (int) $made;
		$this->assertSame( $this->country, (int) get_term( $made, Taxonomies::PLACE )->parent, 'filed under the record\'s country' );
		$this->assertSame( Taxonomies::KIND_CITY, get_term_meta( $made, Taxonomies::META_KIND, true ) );
	}

	public function test_REQ_009_the_backfill_files_cities_under_their_states_once_and_skips_the_unknown(): void {
		$a       = $this->place( 'Qwvikeja ' . $this->suffix, $this->country, Taxonomies::KIND_CITY, '', 'qwvikeja-' . $this->suffix );
		$b       = $this->place( 'Qwvbadagry ' . $this->suffix, $this->country, Taxonomies::KIND_CITY );
		$profile = $this->profile( 'Qwv Backfill Body ' . $this->suffix, 'organisation', array( 'city_id' => $a ) );
		$before  = PublicProfile::find_by_id( $profile );
		$entries = array(
			array(
				'country_iso' => strtolower( $this->iso ),
				'city_slug'   => 'qwvikeja-' . $this->suffix,
				'city'        => 'Qwvikeja ' . $this->suffix,
				'state'       => 'Qwvlagos State ' . $this->suffix,
				'state_iso'   => $this->iso . '-LA',
			),
			array(
				'country_iso' => $this->iso,
				'city_slug'   => 'not-the-slug-' . $this->suffix,
				'city'        => 'Qwvbadagry ' . $this->suffix,
				'state'       => 'Qwvlagos State ' . $this->suffix,
				'state_iso'   => '',
			),
			array(
				'country_iso' => $this->iso,
				'city_slug'   => 'qwv-no-such-city-' . $this->suffix,
				'city'        => 'Qwv No Such City',
				'state'       => 'Qwvlagos State ' . $this->suffix,
				'state_iso'   => '',
			),
			array(
				'country_iso' => 'ZZ',
				'city_slug'   => 'qwvikeja-' . $this->suffix,
				'city'        => 'Qwvikeja',
				'state'       => 'Nowhere State',
				'state_iso'   => '',
			),
			array( 'city' => 'Malformed' ),
		);
		$counts  = ( new PlaceStateBackfill() )->run( $entries );
		$this->assertSame( 5, $counts['entries'] );
		$this->assertSame( 1, $counts['states_created'], 'one state per country and name' );
		$this->assertSame( 2, $counts['cities_moved'], 'by slug, and by name when the slug does not match' );
		$this->assertSame( 3, $counts['skipped'], 'an unknown city, an unknown country and a malformed entry' );
		$state         = (int) get_term( $a, Taxonomies::PLACE )->parent;
		$this->terms[] = $state;
		$this->assertSame( $state, (int) get_term( $b, Taxonomies::PLACE )->parent );
		$this->assertSame( Taxonomies::KIND_STATE, get_term_meta( $state, Taxonomies::META_KIND, true ) );
		$this->assertSame( $this->iso . '-LA', get_term_meta( $state, Taxonomies::META_ISO, true ) );
		$this->assertSame( $this->country, (int) get_term( $state, Taxonomies::PLACE )->parent );
		$this->assertSame( 'qwvlagos-state-' . $this->suffix, get_term( $state, Taxonomies::PLACE )->slug );

		// Profiles keep their city and their country; the public page is unchanged but for the state on the place line.
		$after = PublicProfile::find_by_id( $profile );
		$this->assertSame( (string) $this->country, get_post_meta( $profile, Classification::PRIMARY_COUNTRY_META, true ) );
		$this->assertEqualsCanonicalizing( array( $this->country, $a ), array_map( 'intval', wp_get_object_terms( $profile, Taxonomies::PLACE, array( 'fields' => 'ids' ) ) ) );
		$this->assertSame( $before->classification(), $after->classification(), 'breadcrumb and links unchanged' );
		$this->assertSame( $before->place()['city'], $after->place()['city'] );
		$this->assertSame( $before->place()['country'], $after->place()['country'] );
		$this->assertSame( 'Qwvlagos State ' . $this->suffix, $after->place()['state'] );
		$this->assertSame( 1, ( new ProfileList() )->query( 'all', array( 'country' => (string) get_term( $this->country, Taxonomies::PLACE )->slug, 'q' => 'Qwv Backfill Body' ) )['total'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short test value.

		// Again: nothing new.
		$again = ( new PlaceStateBackfill() )->run( $entries );
		$this->assertSame( 0, $again['states_created'] );
		$this->assertSame( 0, $again['cities_moved'] );
		$this->assertSame( 2, $again['cities_in_place'] );
		$this->assertSame( 1, $again['states_found'] );
	}

	public function test_REQ_009_the_migration_reads_the_shipped_file_logs_counts_and_writes_one_audit_row(): void {
		$file = dirname( __DIR__, 3 ) . '/wp-content/plugins/whoiswho-core/migrations/2026112730_place_states.php';
		$this->assertFileExists( $file );
		$migration = require $file;
		$this->assertInstanceOf( MigrationInterface::class, $migration );
		$this->assertSame( '2026112730', $migration->version() );
		$this->assertFalse( $migration->is_contract() );
		$this->assertSame( array(), $migration->pii_columns() );

		$entries = PlaceStateBackfill::read( PlaceStateBackfill::data_file() );
		$this->assertNotEmpty( $entries, 'the shipped file is valid JSON' );
		foreach ( $entries as $entry ) {
			$this->assertSame( array( 'country_iso', 'city_slug', 'city', 'state', 'state_iso' ), array_keys( $entry ) );
			$this->assertMatchesRegularExpression( '/^[A-Z]{2}$/', $entry['country_iso'] );
			$this->assertMatchesRegularExpression( '/^([A-Z]{2}-[A-Z0-9]{1,3})?$/', $entry['state_iso'] );
		}
		$this->assertSame( array(), PlaceStateBackfill::read( __FILE__ ), 'a file that is not JSON gives no entries' );

		$migration->up();
		$migration->up();
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wiw_audit_log WHERE id > %d AND action = %s", $this->audit_floor, 'place.states_backfill' ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$this->assertCount( 2, $rows, 'one audit row per run' );
		$counts = json_decode( (string) $rows[1]['new_value'], true );
		$this->assertSame( count( $entries ), $counts['entries'] );
		$this->assertSame( 0, $counts['states_created'] + $counts['cities_moved'], 'a second run changes nothing' );
	}
}
