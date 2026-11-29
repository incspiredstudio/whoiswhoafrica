<?php
/**
 * Award groups as data (REQ-266): the migration that creates and seeds the groups table, the fallback to the five starting groups
 * while the table is missing, the repository, the Administrator-only capability, the audit trail, the archive rule, and the
 * "Award groups" card on the Award categories screen. Needs the WordPress test suite and the real tables.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Tests\Integration\Awards;

use WhoIsWho\Core\Awards\Admin\AwardGroupValidator;
use WhoIsWho\Core\Awards\AwardGroups;
use WhoIsWho\Core\Awards\AwardsTables;
use WhoIsWho\Core\Awards\AwardGroupsScreen;
use WhoIsWho\Core\Awards\CategoriesScreen;
use WhoIsWho\Core\Awards\CategoryService;
use WhoIsWho\Core\Awards\WinnersQuery;
use WhoIsWho\Core\Platform\Admin\ActionGuard;
use WhoIsWho\Core\Platform\Admin\Request;
use WhoIsWho\Core\Platform\Audit\AuditLogger;
use WhoIsWho\Core\Platform\Audit\WpdbConnection;
use WhoIsWho\Core\Platform\Capabilities\CapabilityCatalogue;
use WhoIsWho\Core\Platform\Capabilities\RoleSync;
use WhoIsWho\Core\Platform\Forms\FormInput;
use WhoIsWho\Core\Platform\Migrations\Runner;
use WhoIsWho\Core\Platform\Migrations\Schema;
use WhoIsWho\Tests\WpTestCase;

final class AwardGroupsTest extends WpTestCase {

	private const PROBE = 'wiw_groups_audit_probe';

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
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . self::PROBE ); // phpcs:ignore WordPress.DB
		Schema::create_table( self::PROBE, AuditLogger::TABLE_DEFINITION );
		foreach ( array( AwardsTables::NOMINATIONS, AwardsTables::CATEGORIES, AwardsTables::GROUPS_TABLE ) as $name ) {
			$wpdb->query( 'DELETE FROM ' . AwardsTables::table( $name ) ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared
		}
		$this->migration()->up();
		AwardGroups::flush();
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . self::PROBE ); // phpcs:ignore WordPress.DB
		wp_set_current_user( 0 );
		AwardGroups::flush();
		parent::tearDown();
	}

	/**
	 * The award groups migration.
	 *
	 * @return \WhoIsWho\Core\Platform\Migrations\MigrationInterface
	 */
	private function migration() {
		return require dirname( __DIR__, 3 ) . '/wp-content/plugins/whoiswho-core/migrations/2026112720_award_groups.php';
	}

	private function logger( int $user ): AuditLogger {
		return new AuditLogger( new WpdbConnection( self::PROBE ), static fn (): string => '2026-11-27 10:00:00', static fn (): int => $user );
	}

	private function groups_as( string $role ): AwardGroups {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user );
		return new AwardGroups( $this->logger( $user ) );
	}

	private function screen_as( string $role ): CategoriesScreen {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user );
		$audit = $this->logger( $user );
		return new CategoriesScreen( new CategoryService( $audit, new AwardGroups( $audit ) ) );
	}

	private function groups_screen_as( string $role ): AwardGroupsScreen {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user );
		$audit = $this->logger( $user );
		return new AwardGroupsScreen( new CategoryService( $audit, new AwardGroups( $audit ) ) );
	}

	/**
	 * Audit rows in order.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function audit(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT action, subject_type, subject_id, old_value, new_value FROM ' . $wpdb->prefix . self::PROBE . ' ORDER BY id', ARRAY_A ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared
	}

	private function category( string $group, string $title, int $archived = 0 ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			AwardsTables::table( AwardsTables::CATEGORIES ),
			array(
				'group_key'  => $group,
				'title'      => $title,
				'archived'   => $archived,
				'created_at' => '2026-11-27 10:00:00',
			)
		);
		return (int) $wpdb->insert_id;
	}

	public function test_REQ_266_migration_seeds_the_five_groups_with_their_keys_and_is_idempotent(): void {
		$groups = AwardGroups::for_site();
		$this->assertTrue( $groups->stored() );
		$this->assertSame( AwardsTables::GROUPS, $groups->active(), 'the same keys, titles and order as before' );

		// An Administrator's rename survives the migration running again, and no row is doubled.
		global $wpdb;
		$wpdb->update( AwardsTables::table( AwardsTables::GROUPS_TABLE ), array( 'title' => 'Renamed Group' ), array( 'slug' => 'technology-innovation' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->migration()->up();
		$this->migration()->up();
		$this->assertCount( 5, AwardGroups::for_site()->all() );
		$this->assertSame( 'Renamed Group', AwardGroups::for_site()->title( 'technology-innovation' ) );
	}

	public function test_REQ_266_migration_seeds_a_group_key_already_used_by_a_category(): void {
		global $wpdb;
		$this->category( 'legacy-group', 'Old Category' );
		$wpdb->query( 'DELETE FROM ' . AwardsTables::table( AwardsTables::GROUPS_TABLE ) ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared
		$this->migration()->up();
		$this->assertTrue( AwardGroups::for_site()->exists( 'legacy-group' ), 'no category is left without a group' );
		$this->assertCount( 6, AwardGroups::for_site()->all() );
	}

	public function test_REQ_266_without_the_table_the_five_starting_groups_are_read_and_writes_are_refused(): void {
		global $wpdb;
		$prefix       = $wpdb->prefix;
		$wpdb->prefix = 'wiwnogroups_';
		AwardGroups::flush();
		try {
			$groups = AwardGroups::for_site();
			$this->assertFalse( $groups->stored() );
			$this->assertSame( AwardsTables::GROUPS, $groups->active() );
			$this->assertSame( 'Technology and Innovation', $groups->title( 'technology-innovation' ) );
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			try {
				$groups->add( 'New Group' );
				$this->fail( 'A group was added with no table.' );
			} catch ( \DomainException $refusal ) {
				$this->assertStringContainsString( 'database update', $refusal->getMessage() );
			}
		} finally {
			$wpdb->prefix = $prefix;
			AwardGroups::flush();
		}
		// An empty table also falls back.
		$wpdb->query( 'DELETE FROM ' . AwardsTables::table( AwardsTables::GROUPS_TABLE ) ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared
		AwardGroups::flush();
		$this->assertSame( AwardsTables::GROUPS, AwardGroups::for_site()->active() );
	}

	public function test_REQ_266_administrator_adds_renames_reorders_archives_and_restores_with_audit(): void {
		$groups = $this->groups_as( 'administrator' );
		$slug   = $groups->add( 'Youth and Community' );
		$this->assertSame( 'youth-and-community', $slug );
		$this->assertSame( 'Youth and Community', array_slice( $groups->active(), -1, 1, true )[ $slug ], 'a new group goes last' );
		$groups->rename( $slug, 'Youth and Community Impact' );
		$groups->move( $slug, -1 );
		$order = array_keys( $groups->active() );
		$this->assertSame( $slug, $order[4], 'moved up one place' );
		$groups->archive( $slug, true );
		$this->assertArrayNotHasKey( $slug, $groups->active(), 'an archived group is not active' );
		$this->assertTrue( $groups->exists( $slug ) );
		$groups->archive( $slug, false );
		$this->assertArrayHasKey( $slug, $groups->active() );
		$this->assertSame( 'youth-and-community-2', $groups->add( 'Youth and Community' ), 'a unique slug; the title differs from the renamed one' );

		$rows = $this->audit();
		$this->assertSame( array( 'award_group.add', 'award_group.rename', 'award_group.reorder', 'award_group.archive', 'award_group.restore', 'award_group.add' ), array_column( $rows, 'action' ) );
		$this->assertSame( 'award_group', $rows[0]['subject_type'] );
		$this->assertSame( $slug, $rows[0]['subject_id'] );
	}

	public function test_REQ_266_a_group_with_current_categories_cannot_be_archived_and_the_refusal_is_audited(): void {
		$this->category( 'technology-innovation', 'Digital Pioneer' );
		$this->category( 'professional-excellence', 'Old Award', 1 );
		$groups = $this->groups_as( 'administrator' );
		try {
			$groups->archive( 'technology-innovation', true );
			$this->fail( 'A group with a current category was archived.' );
		} catch ( \DomainException $refusal ) {
			$this->assertStringContainsString( 'current categories', $refusal->getMessage() );
		}
		$this->assertTrue( $groups->is_active( 'technology-innovation' ) );
		$this->assertSame( 'award_group.archive_refused', $this->audit()[0]['action'] );

		// Only archived categories: the group can be archived. Its categories cannot be restored, and none can be added to it.
		$groups->archive( 'professional-excellence', true );
		$this->assertFalse( $groups->is_active( 'professional-excellence' ) );
		$service = new CategoryService( $this->logger( get_current_user_id() ), $groups );
		try {
			$service->add( 'professional-excellence', 'New One' );
			$this->fail( 'A category was added to an archived group.' );
		} catch ( \DomainException $refusal ) {
			$this->assertStringContainsString( 'archived', $refusal->getMessage() );
		}
		$old = (int) $service->in_group( 'professional-excellence', true )[0]['id'];
		$this->expectException( \DomainException::class );
		$service->archive( $old, false );
	}

	public function test_REQ_266_editor_cannot_change_groups_but_still_manages_categories(): void {
		$groups = $this->groups_as( 'wiw_editor' );
		foreach ( array( static fn () => $groups->add( 'Sneaky' ), static fn () => $groups->rename( 'technology-innovation', 'X' ), static fn () => $groups->archive( 'technology-innovation', true ), static fn () => $groups->move( 'technology-innovation', 1 ) ) as $attempt ) {
			try {
				$attempt();
				$this->fail( 'An Editor changed an award group.' );
			} catch ( \DomainException $refusal ) {
				$this->assertStringContainsString( 'not allowed', $refusal->getMessage() );
			}
		}
		$this->assertSame( AwardsTables::GROUPS, AwardGroups::for_site()->active() );
		$this->assertSame( array(), $this->audit() );

		$this->assertSame( ActionGuard::REFUSED_CAPABILITY, ActionGuard::check( AwardGroupsScreen::ACTION, AwardGroupsScreen::CAP, new Request( array( '_wpnonce' => ActionGuard::nonce_for( AwardGroupsScreen::ACTION ) ) ) ) );
		$id = ( new CategoryService( $this->logger( get_current_user_id() ), $groups ) )->add( 'technology-innovation', 'Data Leader' );
		$this->assertGreaterThan( 0, $id, 'an Editor still adds categories inside a group' );
	}

	public function test_REQ_266_award_groups_have_their_own_screen_for_the_administrator_only(): void {
		$html = $this->screen_as( 'wiw_editor' )->html();
		$this->assertStringNotContainsString( 'id="wiw-award-groups"', $html, 'the categories screen holds no group controls' );
		$this->assertStringNotContainsString( AwardGroupsScreen::ACTION . '"', $html );
		$this->assertStringNotContainsString( 'Manage award groups', $html, 'an Editor gets no link to the groups screen' );
		$this->assertStringContainsString( 'Technology and Innovation', $html, 'the group tabs still name every group' );
		try {
			$this->groups_screen_as( 'wiw_editor' )->html();
			$this->fail( 'An Editor opened the Award groups screen.' );
		} catch ( \DomainException $refusal ) {
			$this->assertStringContainsString( 'not allowed', $refusal->getMessage() );
		}

		$this->category( 'technology-innovation', 'Digital Pioneer' );
		$this->assertStringContainsString( 'Manage award groups', $this->screen_as( 'administrator' )->html() );
		$html = $this->groups_screen_as( 'administrator' )->html();
		$this->assertStringContainsString( 'id="wiw-award-groups"', $html );
		$this->assertStringContainsString( 'value="' . AwardGroupsScreen::ACTION . '"', $html );
		$this->assertStringContainsString( 'Add group', $html );
		$this->assertStringContainsString( 'Archive its categories first', $html, 'a group with current categories offers no Archive button' );
		$this->assertStringContainsString( 'aria-label="Archive Professional Excellence"', $html );
		$this->assertSame( 0, substr_count( $html, 'aria-label="Move Leadership and Public Impact up"' ), 'the first group cannot move up' );
	}

	public function test_REQ_266_screen_handler_validates_and_runs_each_group_operation(): void {
		$screen = $this->groups_screen_as( 'administrator' );
		$this->assertSame(
			'Award group added.',
			$screen->handle(
				new Request(
					array(
						'op'    => 'add',
						'title' => 'Media and Arts',
					)
				)
			)
		);
		$this->assertSame(
			'Award group renamed.',
			$screen->handle(
				new Request(
					array(
						'op'    => 'rename',
						'group' => 'media-and-arts',
						'title' => 'Media, Arts and Culture',
					)
				)
			)
		);
		$this->assertSame(
			'Order saved.',
			$screen->handle(
				new Request(
					array(
						'op'    => 'up',
						'group' => 'media-and-arts',
					)
				)
			)
		);
		$this->assertSame(
			'Award group archived.',
			$screen->handle(
				new Request(
					array(
						'op'    => 'archive',
						'group' => 'media-and-arts',
					)
				)
			)
		);
		$this->assertSame(
			'Award group restored.',
			$screen->handle(
				new Request(
					array(
						'op'    => 'restore',
						'group' => 'media-and-arts',
					)
				)
			)
		);
		$this->assertStringContainsString(
			'name',
			$screen->handle(
				new Request(
					array(
						'op'    => 'add',
						'title' => '',
					)
				)
			)
		);
		$this->assertStringContainsString(
			'name',
			$screen->handle(
				new Request(
					array(
						'op'    => 'add',
						'title' => str_repeat( 'x', 121 ),
					)
				)
			)
		);
		$this->assertSame(
			'Nothing was changed.',
			$screen->handle(
				new Request(
					array(
						'op'    => 'drop',
						'group' => 'media-and-arts',
					)
				)
			)
		);
		$this->assertSame(
			'Nothing was changed.',
			$screen->handle(
				new Request(
					array(
						'op'    => 'archive',
						'group' => 'x; DROP',
					)
				)
			)
		);
		$this->assertSame( 'Media, Arts and Culture', AwardGroups::for_site()->title( 'media-and-arts' ) );

		$validator = new AwardGroupValidator();
		$this->assertTrue(
			$validator->validate(
				new FormInput(
					array(
						'op'    => 'up',
						'group' => 'technology-innovation',
					)
				)
			)->is_valid()
		);
		$this->assertFalse(
			$validator->validate(
				new FormInput(
					array(
						'op'    => 'rename',
						'group' => 'technology-innovation',
					)
				)
			)->is_valid(),
			'Rename needs a name'
		);
	}

	public function test_REQ_266_categories_follow_the_group_order_and_public_reads_skip_archived_groups(): void {
		$this->category( 'technology-innovation', 'Digital Pioneer' );
		$this->category( 'leadership-public-impact', 'Public Servant' );
		$groups = $this->groups_as( 'administrator' );
		$groups->reorder( array( 'technology-innovation' ) );
		$service = new CategoryService( $this->logger( get_current_user_id() ), $groups );
		$this->assertSame( 'technology-innovation', array_key_first( $service->grouped() ), 'the groups are read in their sort order' );

		$slug = $groups->add( 'Empty Group' );
		$this->assertArrayHasKey( $slug, $service->grouped() );
		$groups->archive( $slug, true );
		$this->assertArrayNotHasKey( $slug, $service->grouped(), 'public pages read active groups only' );
		$this->assertArrayHasKey( $slug, $service->grouped( true, true ), 'staff screens still see it' );
		$this->assertTrue( $service->grouped( true, true )[ $slug ]['archived'] );

		// The winners filter accepts a group from the table, and nothing else.
		$this->assertSame( $slug, WinnersQuery::params( array( 'group' => $slug ) )['group'] );
		$this->assertSame( '', WinnersQuery::params( array( 'group' => 'made-up' ) )['group'] );
	}

	public function test_REQ_266_only_the_repository_and_the_migration_read_the_starting_groups_list(): void {
		$root  = dirname( __DIR__, 3 ) . '/wp-content';
		$found = array();
		foreach ( array( $root . '/plugins/whoiswho-core/src', $root . '/themes/whoiswho', $root . '/themes/whoiswho-child' ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( 'php' === $file->getExtension() && 1 === preg_match( '/AwardsTables::GROUPS(?![A-Z_])/', (string) file_get_contents( $file->getPathname() ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					$found[] = basename( $file->getPathname() );
				}
			}
		}
		$this->assertSame( array( 'AwardGroups.php' ), array_values( array_unique( $found ) ), 'every other reader goes through AwardGroups' );
	}
}
