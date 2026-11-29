<?php
/**
 * Awards > Nominations for staff (REQ-267, REQ-031, REQ-202, REQ-268): the award-group filter and the grouped category select
 * with counts, the staff-only "Nominated by" column, the one-click stage and Live controls (and their AJAX answer), the type-ahead
 * profile search endpoint and the Add profile flow (duplicate refusal, the adding staff member recorded, the new row highlighted).
 * Needs the WordPress test suite and the real tables.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Tests\Integration\Awards;

use WhoIsWho\Core\Awards\Admin\AddProfileForm;
use WhoIsWho\Core\Awards\Admin\NomineeContact;
use WhoIsWho\Core\Awards\Admin\ProfilePicker;
use WhoIsWho\Core\Awards\Admin\ProfileSearch;
use WhoIsWho\Core\Awards\AwardGroups;
use WhoIsWho\Core\Awards\AwardsTables;
use WhoIsWho\Core\Awards\NominationList;
use WhoIsWho\Core\Awards\NominationService;
use WhoIsWho\Core\Awards\NominationsScreen;
use WhoIsWho\Core\Awards\NominationsSwitch;
use WhoIsWho\Core\Awards\NominationsTable;
use WhoIsWho\Core\Directory\Contact\ContactSwitches;
use WhoIsWho\Core\Directory\ProfileType;
use WhoIsWho\Core\Directory\State\PubState;
use WhoIsWho\Core\Directory\State\StateRepository;
use WhoIsWho\Core\Platform\Admin\ActionGuard;
use WhoIsWho\Core\Platform\Admin\Request;
use WhoIsWho\Core\Platform\Capabilities\CapabilityCatalogue;
use WhoIsWho\Core\Platform\Capabilities\RoleSync;
use WhoIsWho\Core\Platform\Migrations\Runner;
use WhoIsWho\Core\Platform\Settings\SettingsService;
use WhoIsWho\Core\Review\StateMachine;
use WhoIsWho\Core\Trust\Account\OwnerRole;
use WhoIsWho\Tests\WpTestCase;

final class NominationsByGroupTest extends WpTestCase {

	/**
	 * Posts to remove.
	 *
	 * @var int[]
	 */
	private array $posts = array();

	/**
	 * Build the real tables once, before the test suite's temporary-table mode starts.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		( new Runner( dirname( __DIR__, 3 ) . '/wp-content/plugins/whoiswho-core/migrations', false, false ) )->run();
	}

	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		remove_role( 'wiw_reviewer' );
		remove_role( 'wiw_editor' );
		delete_option( RoleSync::OPTION_SYNCED );
		( new RoleSync( new CapabilityCatalogue() ) )->sync();
		foreach ( array( AwardsTables::NOMINATIONS, AwardsTables::CATEGORIES, AwardsTables::CHANGES ) as $name ) {
			$wpdb->query( 'DELETE FROM ' . AwardsTables::table( $name ) ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared
		}
		AwardGroups::flush();
		wp_set_current_user( 0 );
	}

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->posts as $id ) {
			wp_delete_post( $id, true );
			$wpdb->delete( StateRepository::table(), array( 'profile_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$this->posts = array();
		wp_set_current_user( 0 );
		AwardGroups::flush();
		parent::tearDown();
	}

	private function as_role( string $role, string $name = '' ): int {
		$id = self::factory()->user->create(
			array(
				'role'         => $role,
				'display_name' => '' === $name ? 'Staff ' . $role : $name,
			)
		);
		wp_set_current_user( $id );
		return $id;
	}

	private function screen(): NominationsScreen {
		return new NominationsScreen( new NominationsSwitch( SettingsService::for_site() ), NominationService::for_site() );
	}

	private function profile( string $name, bool $reviewed = true, string $type = 'organisation' ): int {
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
		return $id;
	}

	private function category( string $group, string $title ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			AwardsTables::table( AwardsTables::CATEGORIES ),
			array(
				'group_key'  => $group,
				'title'      => $title,
				'created_at' => '2026-11-27 10:00:00',
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * A public-form nomination.
	 *
	 * @param int  $profile  Profile.
	 * @param int  $category Category.
	 * @param bool $verified Nominator email verified.
	 */
	private function public_nomination( int $profile, int $category, bool $verified = true ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			AwardsTables::table( AwardsTables::NOMINATIONS ),
			array(
				'category_id'           => $category,
				'profile_id'            => $profile,
				'nominator_name'        => 'Nora Nominator',
				'nominator_email'       => 'nora.nominator@example.test',
				'nominator_verified_at' => $verified ? '2026-11-27 10:00:00' : null,
				'contact_email'         => 'press.contact@example.test',
				'source'                => 'public_form',
				'created_at'            => '2026-11-27 10:00:00',
				'updated_at'            => '2026-11-27 10:00:00',
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Counts by category id, in id order.
	 *
	 * @param array<int, int> $counts Counts.
	 * @return array<int, int>
	 */
	private function sorted( array $counts ): array {
		ksort( $counts );
		return $counts;
	}

	public function test_REQ_031_list_filters_by_award_group_and_counts_per_category(): void {
		$startup = $this->category( 'entrepreneurship-business', 'Startup of the Year' );
		$founder = $this->category( 'entrepreneurship-business', 'Founder of the Year' );
		$digital = $this->category( 'technology-innovation', 'Digital Pioneer' );
		$a       = $this->public_nomination( $this->profile( 'Count Alpha Yq' ), $startup );
		$b       = $this->public_nomination( $this->profile( 'Count Beta Yq' ), $startup );
		$c       = $this->public_nomination( $this->profile( 'Count Gamma Yq' ), $startup );
		$d       = $this->public_nomination( $this->profile( 'Count Delta Yq' ), $digital );
		global $wpdb;
		$wpdb->update( AwardsTables::table( AwardsTables::NOMINATIONS ), array( 'status' => 'live' ), array( 'id' => $a ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$list = new NominationList();
		$ids  = static fn ( array $filters ): array => array_map( static fn ( $r ) => (int) $r['id'], $list->run( $filters )['rows'] );
		$this->assertEqualsCanonicalizing( array( $a, $b, $c ), $ids( array( 'group' => 'entrepreneurship-business' ) ) );
		$this->assertSame( array( $d ), $ids( array( 'group' => 'technology-innovation' ) ) );
		$this->assertCount( 4, $ids( array( 'group' => 'made-up-group' ) ), 'an unknown group is dropped, not trusted' );

		$this->assertSame(
			array(
				$startup => 3,
				$digital => 1,
			),
			$this->sorted( $list->counts_by_category( array() ) )
		);
		$this->assertSame( array( $startup => 1 ), $list->counts_by_category( array( 'status' => 'live' ) ), 'counts follow the other filters' );
		$this->assertSame(
			array( $startup => 3 ),
			$list->counts_by_category(
				array(
					'group'    => 'entrepreneurship-business',
					'category' => (string) $digital,
				)
			),
			'the category itself is left out of its own counts'
		);

		$this->as_role( 'wiw_editor' );
		$html = $this->screen()->html( array( 'group' => 'entrepreneurship-business' ) );
		$this->assertStringContainsString( 'name="group"', $html );
		$this->assertMatchesRegularExpression( '/<optgroup label="Entrepreneurship and Business" data-group="entrepreneurship-business">/', $html );
		$this->assertMatchesRegularExpression( '/<optgroup label="Technology and Innovation" data-group="technology-innovation" disabled="disabled" hidden="hidden">/', $html, 'choosing a group narrows the categories' );
		$this->assertStringContainsString( 'Startup of the Year (3)</option>', $html );
		$this->assertStringContainsString( 'Founder of the Year (0)</option>', $html );
		$this->assertStringContainsString( 'class="wiw-awards-summary"', $html );
		$this->assertStringContainsString( 'category=' . $startup, $html, 'each count in the summary filters the list to its category' );
		$this->assertStringNotContainsString( 'category=' . $founder . '"', $html, 'a category with no nominations is not in the summary' );
		$this->assertStringContainsString( '3 nominations', $html );
	}

	public function test_REQ_267_nominated_by_column_shows_the_nominator_or_the_staff_member_to_staff_only(): void {
		$cat      = $this->category( 'technology-innovation', 'Digital Pioneer' );
		$verified = $this->public_nomination( $this->profile( 'By Verified Yq' ), $cat, true );
		$editor   = $this->as_role( 'wiw_editor', 'Edna Editor' );
		$staff    = NominationService::for_site()->add_profile( $this->profile( 'By Staff Yq' ), $cat );
		$this->assertSame( (string) $editor, (string) NominationService::for_site()->find( $staff )['added_by'], 'the staff member who added it is recorded' );

		$html = ( new NominationsTable() )->html( new Request( array() ) );
		$this->assertStringContainsString( '>Nominated by<', $html );
		$this->assertStringContainsString( 'Nora Nominator', $html );
		$this->assertStringContainsString( 'nora.nominator@example.test', $html );
		$this->assertStringContainsString( '>Verified<', $html );
		$this->assertStringContainsString( 'Edna Editor', $html );
		$this->assertStringNotContainsString( 'press.contact', $html, 'never the Contact email' );

		global $wpdb;
		$wpdb->update( AwardsTables::table( AwardsTables::NOMINATIONS ), array( 'nominator_verified_at' => null ), array( 'id' => $verified ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertStringContainsString( '>Not verified<', ( new NominationsTable() )->html( new Request( array() ) ) );

		// A user without wiw_manage_awards never gets the column or the names.
		$this->as_role( 'wiw_reviewer' );
		$html = ( new NominationsTable() )->html( new Request( array() ) );
		$this->assertStringNotContainsString( 'Nominated by', $html );
		$this->assertStringNotContainsString( 'Nora Nominator', $html );
		$this->assertStringNotContainsString( 'nora.nominator', $html );
		$this->assertStringNotContainsString( 'Edna Editor', $html );
		$this->assertSame(
			'',
			NominationsTable::nominated_by(
				array(
					'source'         => 'public_form',
					'nominator_name' => 'Nora Nominator',
				)
			)
		);

		// Nothing about the nominator or the staff member's name goes into the audit log.
		$audit = (string) $wpdb->get_var( $wpdb->prepare( "SELECT CONCAT_WS( ' ', old_value, new_value ) FROM {$wpdb->prefix}wiw_audit_log WHERE action = %s AND subject_id = %s", 'nomination.add', (string) $staff ) ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared -- fixed table name.
		$this->assertStringNotContainsString( 'Edna', $audit );
		$this->assertStringNotContainsString( 'Nora', $audit );
	}

	public function test_REQ_202_rows_have_one_click_stage_and_live_controls_and_no_hidden_change_links(): void {
		$cat = $this->category( 'technology-innovation', 'Digital Pioneer' );
		$id  = $this->public_nomination( $this->profile( 'Controls Org Yq' ), $cat );
		$this->as_role( 'wiw_editor' );
		$table = new NominationsTable( array( 'category' => (string) $cat ) );
		$table->highlight( $id, 'Stage saved.' );
		$html = $table->html( new Request( array() ) );
		$this->assertStringContainsString( 'role="group" aria-label="Stage for Controls Org Yq"', $html );
		$this->assertStringContainsString( 'value="nominated" class="wiw-awards-segmented__option" aria-pressed="true"', $html );
		$this->assertStringContainsString( 'value="winner" class="wiw-awards-segmented__option" aria-pressed="false"', $html );
		$this->assertStringContainsString( 'value="live" class="wiw-awards-switch" role="switch" aria-checked="false"', $html );
		$this->assertStringContainsString( 'form="wiw-nomination-stage-' . $id . '"', $html );
		$this->assertStringContainsString( 'name="back_category" value="' . $cat . '"', $html, 'a control comes back to the same filter' );
		$this->assertStringNotContainsString( 'Change stage', $html );
		$this->assertStringNotContainsString( 'Change status', $html );
		$this->assertStringContainsString( 'id="wiw-nomination-' . $id . '" data-nomination="' . $id . '" class="wiw-awards-row--new"', $html );
		$this->assertStringContainsString( 'role="status">Stage saved.</span>', $html );
	}

	public function test_REQ_202_the_ajax_answer_carries_the_result_and_a_refusal_for_a_profile_not_reviewed(): void {
		$cat    = $this->category( 'technology-innovation', 'Digital Pioneer' );
		$ok     = $this->public_nomination( $this->profile( 'Ajax Reviewed Yq' ), $cat );
		$no     = $this->public_nomination( $this->profile( 'Ajax Pending Yq', false ), $cat );
		$screen = $this->screen();
		$this->as_role( 'wiw_editor' );

		$request = new Request(
			array(
				'op'            => 'status',
				'nomination_id' => $ok,
				'value'         => 'live',
			)
		);
		$this->assertSame(
			array(
				'ok'      => true,
				'message' => 'Status saved.',
				'stage'   => 'nominated',
				'status'  => 'live',
			),
			$screen->ajax_result( $request, $screen->handle( $request ) )
		);
		$request = new Request(
			array(
				'op'            => 'status',
				'nomination_id' => $no,
				'value'         => 'live',
			)
		);
		$answer  = $screen->ajax_result( $request, $screen->handle( $request ) );
		$this->assertFalse( $answer['ok'] );
		$this->assertStringContainsString( 'reviewed', $answer['message'] );
		$this->assertSame( 'not_live', $answer['status'] );

		$back = NominationsScreen::back_url(
			new Request(
				array(
					'op'            => 'stage',
					'nomination_id' => $ok,
					'back_group'    => 'technology-innovation',
					'back_status'   => 'bogus',
				)
			),
			array(
				'notice'  => 'Stage saved.',
				'confirm' => 0,
				'ok'      => true,
			)
		);
		$this->assertStringContainsString( 'group=technology-innovation', $back );
		$this->assertStringNotContainsString( 'bogus', $back );
		$this->assertStringContainsString( 'highlight=' . $ok, $back );
		$this->assertStringEndsWith( '#wiw-nomination-' . $ok, $back );
	}

	public function test_REQ_267_profile_search_endpoint_needs_the_capability_and_nonce_and_returns_ten_whitelisted_results(): void {
		for ( $i = 1; $i <= 12; $i++ ) {
			$this->profile( sprintf( 'Typeahead Org %02d Yq', $i ), 1 !== $i );
		}
		$this->profile( 'Typeahead Gone Yq', false );
		$this->as_role( 'wiw_editor' );
		$answer = ( new ProfileSearch() )->search( new Request( array( 'q' => 'Typeahead Org' ) ) );
		$this->assertSame( 10, $answer['count'] );
		$this->assertCount( 10, $answer['results'], 'at most ten' );
		foreach ( $answer['results'] as $result ) {
			$this->assertSame( ProfilePicker::SUGGEST_FIELDS, array_keys( $result ), 'only id, name, type, state, country and thumbnail' );
		}
		$first = $answer['results'][0];
		$this->assertSame( 'Typeahead Org 01 Yq', $first['name'] );
		$this->assertSame( 'Organisation', $first['type'] );
		$this->assertSame( 'Not reviewed', $first['state'] );
		$this->assertSame( 'Public', $answer['results'][1]['state'] );
		$this->assertSame( array(), ( new ProfileSearch() )->search( new Request( array( 'q' => 'T' ) ) )['results'], 'two characters at least' );

		// The guard: a nonce for this action and wiw_manage_awards.
		$this->assertSame( ActionGuard::REFUSED_NONCE, ActionGuard::check( ProfileSearch::SEARCH_ACTION, ProfileSearch::CAP, new Request( array( 'q' => 'Typeahead' ) ) ) );
		$this->assertSame( ActionGuard::REFUSED_NONCE, ActionGuard::check( ProfileSearch::SEARCH_ACTION, ProfileSearch::CAP, new Request( array( '_wpnonce' => ActionGuard::nonce_for( AddProfileForm::ACTION ) ) ) ), 'another action\'s nonce does not do' );
		$this->assertNull( ActionGuard::check( ProfileSearch::SEARCH_ACTION, ProfileSearch::CAP, new Request( array( '_wpnonce' => ActionGuard::nonce_for( ProfileSearch::SEARCH_ACTION ) ) ) ) );
		$this->as_role( 'wiw_reviewer' );
		$this->assertSame( ActionGuard::REFUSED_CAPABILITY, ActionGuard::check( ProfileSearch::SEARCH_ACTION, ProfileSearch::CAP, new Request( array( '_wpnonce' => ActionGuard::nonce_for( ProfileSearch::SEARCH_ACTION ) ) ) ) );
		$this->assertSame( array(), ( new ProfileSearch() )->search( new Request( array( 'q' => 'Typeahead Org' ) ) )['results'], 'and the answer itself checks again' );
	}

	public function test_REQ_268_the_contact_email_defaults_to_the_claimed_owner_then_the_profile_contact(): void {
		$profile = $this->profile( 'Unique Contactone Yq' );
		$this->as_role( 'wiw_editor' );
		$this->assertSame(
			array(
				'email'  => '',
				'source' => '',
			),
			( new NomineeContact() )->for_profile( $profile ),
			'no contact yet'
		);

		( new ContactSwitches() )->set_value( $profile, 'email', 'press@contactone.example' );
		$this->assertSame(
			array(
				'email'  => 'press@contactone.example',
				'source' => NomineeContact::SOURCE_PROFILE,
			),
			( new NomineeContact() )->for_profile( $profile )
		);

		$owner = self::factory()->user->create(
			array(
				'role'       => OwnerRole::ROLE,
				'user_email' => 'owner@contactone.example',
			)
		);
		( new StateRepository() )->update( $profile, array( 'assigned_user_id' => $owner ) );
		$this->assertSame(
			array(
				'email'  => 'owner@contactone.example',
				'source' => NomineeContact::SOURCE_OWNER,
			),
			( new NomineeContact() )->for_profile( $profile ),
			'the claimed owner comes first'
		);

		$check = ( new ProfileSearch() )->check( new Request( array( 'profile_id' => (string) $profile ) ) );
		$this->assertSame( 'owner@contactone.example', $check['contact'] );
		$this->assertStringContainsString( 'claimed owner', $check['contact_note'] );
		$this->assertFalse( $check['nominated'] );

		// Coming back with the one match picked, the box is filled in on the server too.
		$html = ( new AddProfileForm( NominationService::for_site() ) )->html( 'Unique Contactone Yq' );
		$this->assertMatchesRegularExpression( '#name="contact_email"[^>]*value="owner@contactone\.example"#', $html );
		$this->assertStringContainsString( 'Filled in from the profile&#039;s claimed owner.', $html );

		$this->as_role( 'wiw_reviewer' );
		$this->assertSame( '', ( new ProfileSearch() )->check( new Request( array( 'profile_id' => (string) $profile ) ) )['contact'], 'only staff who run the awards see it' );
	}

	public function test_REQ_267_add_profile_form_is_a_combobox_with_a_grouped_category_select_and_the_check_endpoint(): void {
		$cat     = $this->category( 'technology-innovation', 'Digital Pioneer' );
		$profile = $this->profile( 'Unique Pickone Yq', false );
		$this->as_role( 'wiw_editor' );
		$html = ( new AddProfileForm( NominationService::for_site() ) )->html();
		$this->assertStringContainsString( 'role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="wiw-profile-results"', $html );
		$this->assertStringContainsString( 'id="wiw-profile-results" class="wiw-awards-listbox" role="listbox"', $html );
		$this->assertStringContainsString( 'role="status" aria-live="polite" data-wiw-picker-status="1"', $html );
		$this->assertStringContainsString( 'data-search-action="' . ProfileSearch::SEARCH_ACTION . '"', $html );
		$this->assertStringContainsString( '<optgroup label="Technology and Innovation">', $html );
		$this->assertStringContainsString( 'data-wiw-picked="1" hidden="hidden"', $html, 'no card until a profile is picked' );
		$this->assertStringContainsString( 'data-wiw-create="1"', $html );
		$this->assertStringContainsString( 'name="note"', $html );
		$this->assertStringContainsString( 'name="contact_email"', $html );

		$screen = ( new AddProfileForm( NominationService::for_site() ) )->screen_html( '', 'Choose a category.' );
		$this->assertStringContainsString( '<h1 class="wp-heading-inline">Add to nominations</h1>', $screen );
		$this->assertStringContainsString( 'Back to Nominations', $screen );
		$this->assertStringContainsString( 'Choose a category.', $screen );
		$this->assertStringContainsString( 'name="page" value="' . AddProfileForm::SCREEN . '"', $screen, 'the search without scripts stays on this screen' );

		// Coming back from Create profile with the new name: the one match is picked at once, with its card and the warning.
		$back = ( new AddProfileForm( NominationService::for_site() ) )->html( 'Unique Pickone Yq' );
		$this->assertStringContainsString( 'name="profile_id" value="' . $profile . '"', $back );
		$this->assertStringContainsString( 'data-wiw-picked-name="1">Unique Pickone Yq</strong>', $back );
		$this->assertStringNotContainsString( 'data-wiw-picked="1" hidden', $back );
		$this->assertStringContainsString( 'data-wiw-unreviewed="1">This profile is not reviewed yet', $back );

		$check = new ProfileSearch();
		$ask   = new Request(
			array(
				'profile_id'  => $profile,
				'category_id' => $cat,
			)
		);
		$this->assertFalse( $check->check( $ask )['nominated'] );
		$form   = new AddProfileForm( NominationService::for_site() );
		$notice = $form->handle(
			new Request(
				array(
					'profile_id'  => (string) $profile,
					'category_id' => (string) $cat,
				)
			)
		);
		$this->assertStringContainsString( 'Not live', $notice );
		$this->assertGreaterThan( 0, $form->created(), 'the new row can be highlighted' );
		$this->assertTrue( $check->check( $ask )['nominated'] );
		$again = new AddProfileForm( NominationService::for_site() );
		$this->assertSame(
			'Already nominated in this category.',
			$again->handle(
				new Request(
					array(
						'profile_id'  => (string) $profile,
						'category_id' => (string) $cat,
					)
				)
			)
		);
		$this->assertSame( 0, $again->created() );
		$this->assertSame( ActionGuard::REFUSED_NONCE, ActionGuard::check( ProfileSearch::CHECK_ACTION, ProfileSearch::CAP, new Request( array() ) ) );
	}

	public function test_REQ_267_migration_fills_added_by_from_the_audit_log_for_older_staff_nominations(): void {
		$cat   = $this->category( 'technology-innovation', 'Digital Pioneer' );
		$staff = $this->as_role( 'wiw_editor', 'Older Staffer' );
		$id    = NominationService::for_site()->add_profile( $this->profile( 'Older Staff Add Yq' ), $cat );
		global $wpdb;
		$wpdb->update( AwardsTables::table( AwardsTables::NOMINATIONS ), array( 'added_by' => null ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$migration = require dirname( __DIR__, 3 ) . '/wp-content/plugins/whoiswho-core/migrations/2026112721_nomination_added_by.php';
		$migration->up();
		$migration->up();
		$this->assertSame( (string) $staff, (string) NominationService::for_site()->find( $id )['added_by'] );
		$this->assertSame( array(), $migration->pii_columns() );
	}
}
