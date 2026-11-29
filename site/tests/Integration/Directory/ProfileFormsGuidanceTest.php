<?php
/**
 * Staff guidance on Add profile and Edit profile (REQ-209, REQ-275, REQ-125): a plain-English help line under each field from
 * config/profile-fields.php, a clear required-fields note, an error summary at the top that links to each field with an error
 * when a save comes back invalid, the "what happens next" line by Add profile's Save button, and Edit profile's order: details,
 * classification, sections, then a highlighted "Save your changes" card with the reason and a sticky Save changes. Plain TestCase
 * on the real tables; cleans up after itself.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Tests\Integration\Directory;

use WhoIsWho\Core\Directory\Add\AddProfileFields;
use WhoIsWho\Core\Directory\Admin\AddProfileScreen;
use WhoIsWho\Core\Directory\Admin\ProfileEditScreen;
use WhoIsWho\Core\Directory\Edit\EditRefused;
use WhoIsWho\Core\Directory\Edit\ProfileEditor;
use WhoIsWho\Core\Directory\Fields\FieldAllowlist;
use WhoIsWho\Core\Directory\ProfileType;
use WhoIsWho\Core\Directory\State\PubState;
use WhoIsWho\Core\Directory\State\StateRepository;
use WhoIsWho\Core\Directory\Taxonomies;
use WhoIsWho\Core\Platform\Admin\Request;
use WhoIsWho\Core\Platform\Admin\Ui\Form;
use WhoIsWho\Core\Platform\Capabilities\CapabilityCatalogue;
use WhoIsWho\Core\Platform\Capabilities\RoleSync;
use WhoIsWho\Core\Platform\Migrations\Runner;
use WhoIsWho\Core\Review\StateMachine;
use WhoIsWho\Tests\TestCase;

final class ProfileFormsGuidanceTest extends TestCase {

	/**
	 * Help lines the owner asked for: type => field => text.
	 */
	private const HELP = array(
		'individual'   => array(
			'current_title'        => 'Their job title now.',
			'current_organisation' => 'Where they hold that role.',
			'public_record_roles'  => 'One per line. Only roles shown in a source.',
			'published_awards'     => 'One per line, as named by the awarding body.',
			'official_website'     => 'Their own or official page, not social media.',
			'lifespan'             => 'Only for people who have died, for example 1924–2013.',
			'bio'                  => 'Who they are and where they work. The most important section.',
			'achievement'          => 'Concrete, sourced milestones and firsts.',
			'influence'            => 'Their impact on their field, industry or country.',
			'legacy'               => 'What lasts. Mostly for long careers or people who have died.',
		),
		'organisation' => array(
			'website'      => 'The organisation\'s main site.',
			'year_founded' => 'Four digits, for example 1998.',
			'summary'      => 'One or two sentences shown in lists and search results.',
			'bio'          => 'What the organisation does, and where. The most important section.',
		),
	);

	/**
	 * Posts to remove.
	 *
	 * @var int[]
	 */
	private array $posts = array();

	/**
	 * Users to remove.
	 *
	 * @var int[]
	 */
	private array $users = array();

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
	}

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->posts as $id ) {
			wp_delete_post( $id, true );
			$wpdb->delete( StateRepository::table(), array( 'profile_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		foreach ( $this->users as $user_id ) {
			wp_delete_user( $user_id );
		}
		$this->posts = array();
		$this->users = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	private function editor(): int {
		$id            = (int) wp_insert_user(
			array(
				'user_login' => 'guide_' . bin2hex( random_bytes( 4 ) ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'wiw_editor',
			)
		);
		$this->users[] = $id;
		wp_set_current_user( $id );
		return $id;
	}

	private function profile( string $type ): int {
		$id            = (int) wp_insert_post(
			array(
				'post_type'  => ProfileType::POST_TYPE,
				'post_title' => 'Guidance test profile',
			)
		);
		$this->posts[] = $id;
		( new StateMachine() )->enter( $id, PubState::IMPORTED_NOT_PUBLIC, array( 'entity_type' => $type ) );
		return $id;
	}

	public function test_REQ_209_every_asked_help_line_is_in_the_config_and_on_both_forms(): void {
		$allowlist = new FieldAllowlist();
		foreach ( self::HELP as $type => $lines ) {
			foreach ( $lines as $key => $text ) {
				$this->assertSame( $text, $allowlist->help( $type, $key ), "{$type}.{$key}" );
			}
		}
		$this->assertSame( '', $allowlist->help( 'individual', 'no_such_field' ) );
		$this->assertSame( 'Lifespan', $allowlist->label( 'individual', 'lifespan' ), 'the example moved from the label to the help' );

		$this->editor();
		$add = ( new AddProfileScreen() )->html( new Request( array() ) );
		foreach ( self::HELP as $type => $lines ) {
			foreach ( $lines as $key => $text ) {
				$id = 'wiw-f-f_' . $key;
				if ( 'organisation' === $type && 'bio' === $key ) {
					continue; // The shared sections show the chosen type's line (Business by default; checked below).
				}
				if ( 'individual' === $type && in_array( $key, array( 'bio', 'achievement', 'influence', 'legacy' ), true ) ) {
					continue;
				}
				if ( in_array( $key, AddProfileFields::OFF_STAFF_FORMS, true ) ) {
					$this->assertStringNotContainsString( 'name="f_' . $key . '"', $add, "{$key} is off the staff forms" );
					continue;
				}
				$this->assertStringContainsString( '<p class="wiw-help" id="' . $id . '-help">' . esc_html( $text ) . '</p>', $add, "Add profile: {$key}" );
				$this->assertMatchesRegularExpression( '#id="' . preg_quote( $id, '#' ) . '"[^>]*aria-describedby="[^"]*' . preg_quote( $id, '#' ) . '-help#', $add, "{$key} is described by its help" );
			}
		}
		$this->assertStringNotContainsString( 'name="f_current_organisation_ref"', $add );
		$this->assertStringContainsString( esc_html( self::HELP['organisation']['bio'] ), $add, 'the sections take the organisation lines by default' );

		$person = ( new AddProfileScreen() )->html( new Request( array( 'entity_type' => 'individual' ) ) );
		$this->assertStringContainsString( esc_html( self::HELP['individual']['legacy'] ), $person );

		$edit = ( new ProfileEditScreen() )->html( new Request( array( 'profile_id' => $this->profile( 'individual' ) ) ) );
		foreach ( self::HELP['individual'] as $key => $text ) {
			if ( in_array( $key, AddProfileFields::OFF_STAFF_FORMS, true ) ) {
				$this->assertStringNotContainsString( 'name="f_' . $key . '"', $edit, "{$key} is off Edit profile" );
				continue;
			}
			$this->assertStringNotContainsString( 'name="f_current_organisation_ref"', $edit, 'the import reference is off Edit profile too' );
			$this->assertStringContainsString( '<p class="wiw-help" id="wiw-f-' . $key . '-help">' . esc_html( $text ) . '</p>', $edit, "Edit profile: {$key}" );
		}
	}

	public function test_REQ_275_both_forms_say_which_fields_are_required(): void {
		$this->editor();
		$note = 'Fields marked * are required. Everything else is optional.';
		$this->assertStringContainsString( $note, ( new AddProfileScreen() )->html( new Request( array() ) ) );
		$this->assertStringContainsString( $note, ( new ProfileEditScreen() )->html( new Request( array( 'profile_id' => $this->profile( 'organisation' ) ) ) ) );
	}

	public function test_REQ_208_add_profile_says_what_happens_next_by_the_save_button(): void {
		$this->editor();
		$html = ( new AddProfileScreen() )->html( new Request( array() ) );
		$this->assertMatchesRegularExpression( '#<div class="wiw-actions wiw-actions--sticky"><button type="submit" class="button button-primary" aria-describedby="wiw-add-next">Save profile</button><p class="wiw-next-step" id="wiw-add-next">What happens next: it goes live on the public site straight away. You can edit or unpublish it later.</p></div>#', $html );
	}

	public function test_REQ_275_an_invalid_add_comes_back_with_a_summary_that_links_each_field(): void {
		$user   = $this->editor();
		$result = ( new AddProfileScreen() )->process(
			new Request(
				array(
					'entity_type' => 'organisation',
					'name'        => '',
					'country'     => '',
					'f_website'   => 'not a web address',
					'sources'     => '',
				)
			)
		);
		$this->assertSame( 'invalid', $result['status'] );
		set_transient( 'wiw_addp_' . $user . '_guidetoken', $result, 600 );
		$html = ( new AddProfileScreen() )->html( new Request( array( 'draft' => 'guidetoken' ) ) );
		delete_transient( 'wiw_addp_' . $user . '_guidetoken' );
		$start = strpos( $html, 'data-wiw-error-summary' );
		$this->assertNotFalse( $start, 'the summary is there' );
		$this->assertLessThan( strpos( $html, '<form' ), $start, 'above the form' );
		$this->assertStringContainsString( 'role="alert" tabindex="-1"', $html, 'it can take the focus' );
		$this->assertStringContainsString( '<h2 class="wiw-error-summary__title" id="wiw-error-summary-title">The profile was not saved</h2>', $html );
		$this->assertStringContainsString( '<a href="#wiw-f-name" data-wiw-error-for="wiw-f-name">Name: This is required.</a>', $html );
		$this->assertStringContainsString( '<a href="#wiw-f-country" data-wiw-error-for="wiw-f-country">Country: This is required.</a>', $html );
		$this->assertStringContainsString( '<a href="#wiw-f-f_website" data-wiw-error-for="wiw-f-f_website">Website: Enter a full web address', $html );
		$this->assertStringContainsString( '<a href="#wiw-f-sources" data-wiw-error-for="wiw-f-sources">Source URLs: This is required.</a>', $html );
		$this->assertLessThan( strpos( $html, 'wiw-f-sources"' ), strpos( $html, 'wiw-f-name"' ), 'in page order' );
		$this->assertStringNotContainsString( 'Some fields need attention', $html, 'the summary replaces the old notice' );
		$this->assertMatchesRegularExpression( '#id="wiw-f-name"[^>]*aria-invalid="true"#', $html, 'the field itself is marked' );
	}

	public function test_REQ_275_a_refused_edit_comes_back_with_a_summary_linking_the_field(): void {
		$editor = $this->editor();
		$id     = $this->profile( 'organisation' );
		try {
			( new ProfileEditor() )->edit( $id, array( 'website' => 'x' ), '', $editor );
			$this->fail( 'a save with no reason was accepted' );
		} catch ( EditRefused $refused ) {
			$this->assertSame( 'reason', $refused->field() );
		}
		try {
			( new ProfileEditor() )->edit( $id, array( 'website' => 'not a web address' ), 'Fix', $editor );
			$this->fail( 'a bad website was accepted' );
		} catch ( EditRefused $refused ) {
			$this->assertSame( 'website', $refused->field() );
		}
		$html = ( new ProfileEditScreen() )->html(
			new Request(
				array(
					'profile_id' => $id,
					'result'     => 'refused',
					'why'        => 'That value is not acceptable for the field.',
					'field'      => 'website',
				)
			)
		);
		$this->assertStringContainsString( '<h2 class="wiw-error-summary__title" id="wiw-error-summary-title">The changes were not saved</h2>', $html );
		$this->assertStringContainsString( '<a href="#wiw-f-website" data-wiw-error-for="wiw-f-website">Website: That value is not acceptable for the field.</a>', $html );
		$this->assertStringContainsString( 'id="wiw-f-website"', $html, 'the link has a target' );

		$this->assertSame( 'wiw-f-cls_state', ProfileEditScreen::field_target( 'state', 'organisation' )['id'] );
		$this->assertSame( 'wiw-f-reason', ProfileEditScreen::field_target( 'reason', 'organisation' )['id'] );
		$this->assertNull( ProfileEditScreen::field_target( 'not_a_field', 'organisation' ) );

		$plain = ( new ProfileEditScreen() )->html(
			new Request(
				array(
					'profile_id' => $id,
					'result'     => 'refused',
					'why'        => 'Nothing changed.',
				)
			)
		);
		$this->assertStringNotContainsString( 'data-wiw-error-summary', $plain, 'a refusal about no one field stays a notice' );
		$this->assertStringContainsString( '<div class="notice notice-error"><p>Nothing changed.</p></div>', $plain );
	}

	public function test_REQ_125_edit_profile_reads_top_to_bottom_and_the_save_and_reason_stand_out(): void {
		$this->editor();
		$html  = ( new ProfileEditScreen() )->html( new Request( array( 'profile_id' => $this->profile( 'organisation' ) ) ) );
		$order = array( 'id="wiw-details"', 'id="wiw-classification"', 'id="wiw-sections"', 'id="wiw-save"', 'wiw-save-button', 'class="wiw-panels-head"', 'id="wiw-image"', 'Status and marks' );
		$last  = -1;
		foreach ( $order as $marker ) {
			$at = strpos( $html, $marker );
			$this->assertNotFalse( $at, $marker );
			$this->assertGreaterThan( $last, $at, $marker . ' comes next' );
			$last = $at;
		}
		$this->assertStringContainsString( '<section class="wiw-card wiw-card--save" id="wiw-save"', $html );
		$this->assertStringContainsString( '>Save your changes</h2>', $html );
		$this->assertMatchesRegularExpression( '#<input type="text" id="wiw-f-reason" name="reason"[^>]*required="required"#', $html );
		$this->assertStringContainsString( '<button type="submit" class="button button-primary wiw-save-button" aria-describedby="wiw-save-hint">Save changes</button><p class="wiw-save-hint" id="wiw-save-hint">Needs a reason: <a href="#wiw-f-reason">', $html );
		$this->assertStringContainsString( 'wiw-actions--sticky', $html, 'the save bar stays sticky' );
	}

	public function test_REQ_275_the_kit_error_summary_and_row_help(): void {
		$this->assertSame( '', Form::error_summary( array() ) );
		$summary = Form::error_summary( array( 'wiw-f-x' => 'X: <b>bad</b>' ) );
		$this->assertStringContainsString( '<a href="#wiw-f-x" data-wiw-error-for="wiw-f-x">X: &lt;b&gt;bad&lt;/b&gt;</a>', $summary, 'escaped' );
		$row = Form::row( 'wiw-f-y', 'Y', '<select id="wiw-f-y" aria-describedby="other"></select>', array( 'help' => 'Pick one.' ) );
		$this->assertStringContainsString( 'aria-describedby="other wiw-f-y-help"', $row );
		$row = Form::row( 'wiw-f-z', 'Z', '<input type="text" id="wiw-f-z" />', array( 'help' => 'Type.' ) );
		$this->assertStringContainsString( '<input type="text" id="wiw-f-z" aria-describedby="wiw-f-z-help" />', $row );
	}
}
