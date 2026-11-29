<?php
/**
 * The award groups (REQ-266): the repository every screen, page and block reads groups through. Groups are rows of
 * wiw_award_groups with a slug (the group_key categories carry), a title, a sort order and an archived flag. An Administrator
 * (wiw_manage_award_groups) adds, renames, reorders, archives and restores them on the Award categories screen; a group that still
 * has current (not archived) categories cannot be archived. Every change, and every refused archive, is audited; the audit entry
 * holds the slug and titles only.
 *
 * Fallback: until migration 2026112720 has created and seeded the table, the five groups in AwardsTables::GROUPS are read instead,
 * so a site that has not run the migration still renders; writes are refused until then. Rows are kept for the request and
 * flushed on every change (and by flush(), for the migration and tests).
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Awards;

use WhoIsWho\Core\Platform\Audit\AuditLogger;

/**
 * Award groups repository.
 */
final class AwardGroups {

	public const CAP       = 'wiw_manage_award_groups';
	public const MAX_TITLE = 120;
	public const MAX_SLUG  = 40;

	/**
	 * Rows read this request, by table prefix. Null: not read yet for that prefix. False: the table is missing or empty.
	 *
	 * @var array<string, array<int, array{slug: string, title: string, sort_order: int, archived: bool}>|false>
	 */
	private static array $memo = array();

	/**
	 * Audit logger.
	 *
	 * @var AuditLogger
	 */
	private AuditLogger $audit;

	/**
	 * Constructor.
	 *
	 * @param AuditLogger $audit Audit logger.
	 */
	public function __construct( AuditLogger $audit ) {
		$this->audit = $audit;
	}

	/**
	 * Repository for this site.
	 */
	public static function for_site(): self {
		return new self( AuditLogger::for_site() );
	}

	/**
	 * Forget the rows read this request.
	 */
	public static function flush(): void {
		self::$memo = array();
	}

	/**
	 * Whether the groups come from the table (it exists and holds at least one row), not from the fallback list.
	 */
	public function stored(): bool {
		return false !== $this->rows();
	}

	/**
	 * Every group in sort order, archived ones included.
	 *
	 * @return array<int, array{slug: string, title: string, sort_order: int, archived: bool}>
	 */
	public function all(): array {
		$rows = $this->rows();
		if ( false !== $rows ) {
			return $rows;
		}
		$out = array();
		$i   = 0;
		foreach ( AwardsTables::GROUPS as $slug => $title ) {
			$out[] = array(
				'slug'       => (string) $slug,
				'title'      => (string) $title,
				'sort_order' => ++$i,
				'archived'   => false,
			);
		}
		return $out;
	}

	/**
	 * The active groups in sort order, slug => title: what public pages, the Nominate guidance and new categories use.
	 *
	 * @return array<string, string>
	 */
	public function active(): array {
		$out = array();
		foreach ( $this->all() as $row ) {
			if ( ! $row['archived'] ) {
				$out[ $row['slug'] ] = $row['title'];
			}
		}
		return $out;
	}

	/**
	 * Every group's title in sort order, slug => title, archived ones included: for labels on existing nominations and exports.
	 *
	 * @return array<string, string>
	 */
	public function labels(): array {
		return array_column( $this->all(), 'title', 'slug' );
	}

	/**
	 * A group's title, or an empty string when there is no such group.
	 *
	 * @param string $slug Group slug.
	 */
	public function title( string $slug ): string {
		return $this->labels()[ $slug ] ?? '';
	}

	/**
	 * Whether a group exists, archived or not.
	 *
	 * @param string $slug Group slug.
	 */
	public function exists( string $slug ): bool {
		return isset( $this->labels()[ $slug ] );
	}

	/**
	 * Whether a group exists and is not archived.
	 *
	 * @param string $slug Group slug.
	 */
	public function is_active( string $slug ): bool {
		return isset( $this->active()[ $slug ] );
	}

	/**
	 * A group's row.
	 *
	 * @param string $slug Group slug.
	 * @return array{slug: string, title: string, sort_order: int, archived: bool}|null
	 */
	public function find( string $slug ): ?array {
		foreach ( $this->all() as $row ) {
			if ( $row['slug'] === $slug ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Number of current (not archived) categories in a group.
	 *
	 * @param string $slug Group slug.
	 */
	public function current_categories( string $slug ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . AwardsTables::table( AwardsTables::CATEGORIES ) . ' WHERE group_key = %s AND archived = 0', $slug ) ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared -- fixed table name.
	}

	/**
	 * Add a group at the end. Its slug is made from the title and never changes afterwards.
	 *
	 * @param string $title Title.
	 * @return string The new group's slug.
	 * @throws \DomainException  When not allowed, the table is missing or the title is invalid.
	 * @throws \RuntimeException When the row cannot be saved.
	 */
	public function add( string $title ): string {
		$this->require_writable();
		$title = self::clean_title( $title );
		foreach ( $this->all() as $row ) {
			if ( 0 === strcasecmp( $row['title'], $title ) ) {
				throw new \DomainException( 'There is already an award group with that name.' );
			}
		}
		$slug = $this->new_slug( $title );
		$next = 1 + (int) max( array_merge( array( 0 ), array_column( $this->all(), 'sort_order' ) ) );
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			AwardsTables::table( AwardsTables::GROUPS_TABLE ),
			array(
				'slug'       => $slug,
				'title'      => $title,
				'sort_order' => $next,
				'archived'   => 0,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		if ( (int) $wpdb->insert_id < 1 ) {
			throw new \RuntimeException( 'The award group could not be saved.' );
		}
		$this->audit->log(
			'award_group.add',
			$this->subject( $slug ),
			null,
			array(
				'slug'  => $slug,
				'title' => $title,
			)
		);
		$this->changed();
		return $slug;
	}

	/**
	 * Rename a group. The slug stays, so its categories and addresses keep working.
	 *
	 * @param string $slug  Group slug.
	 * @param string $title New title.
	 * @throws \DomainException When not allowed, unknown or invalid.
	 */
	public function rename( string $slug, string $title ): void {
		$this->require_writable();
		$row   = $this->require_row( $slug );
		$title = self::clean_title( $title );
		if ( $title === $row['title'] ) {
			return;
		}
		foreach ( $this->all() as $other ) {
			if ( $other['slug'] !== $slug && 0 === strcasecmp( $other['title'], $title ) ) {
				throw new \DomainException( 'There is already an award group with that name.' );
			}
		}
		$this->update( $slug, array( 'title' => $title ) );
		$this->audit->log( 'award_group.rename', $this->subject( $slug ), array( 'title' => $row['title'] ), array( 'title' => $title ) );
		$this->changed();
	}

	/**
	 * Move a group one place up (-1) or down (1).
	 *
	 * @param string $slug  Group slug.
	 * @param int    $delta -1 or 1.
	 * @throws \DomainException When not allowed or unknown.
	 */
	public function move( string $slug, int $delta ): void {
		$this->require_writable();
		$this->require_row( $slug );
		$order = array_column( $this->all(), 'slug' );
		$at    = (int) array_search( $slug, $order, true );
		$to    = $at + ( $delta < 0 ? -1 : 1 );
		if ( $to < 0 || $to >= count( $order ) ) {
			return;
		}
		$order[ $at ] = $order[ $to ];
		$order[ $to ] = $slug;
		$this->reorder( $order );
	}

	/**
	 * Put the groups in the given order. Unknown slugs are ignored; groups left out follow in their current order.
	 *
	 * @param string[] $slugs Slugs in the new order.
	 * @throws \DomainException When not allowed.
	 */
	public function reorder( array $slugs ): void {
		$this->require_writable();
		$current = array_column( $this->all(), 'slug' );
		$wanted  = array();
		foreach ( $slugs as $slug ) {
			if ( in_array( (string) $slug, $current, true ) && ! in_array( (string) $slug, $wanted, true ) ) {
				$wanted[] = (string) $slug;
			}
		}
		$final = array_merge( $wanted, array_values( array_diff( $current, $wanted ) ) );
		if ( $final === $current ) {
			return;
		}
		foreach ( $final as $position => $slug ) {
			$this->update( $slug, array( 'sort_order' => $position + 1 ) );
		}
		$this->audit->log(
			'award_group.reorder',
			array(
				'type' => 'award_group',
				'id'   => 'all',
			),
			$current,
			$final
		);
		$this->changed();
	}

	/**
	 * Archive or restore a group. A group with current categories cannot be archived: archive or move them first. An archived
	 * group is not shown on public pages and takes no new categories; its archived categories stay on their nominations.
	 *
	 * @param string $slug     Group slug.
	 * @param bool   $archived Archive (true) or restore (false).
	 * @throws \DomainException When not allowed, unknown, or the group still has current categories.
	 */
	public function archive( string $slug, bool $archived ): void {
		$this->require_writable();
		$row = $this->require_row( $slug );
		if ( $row['archived'] === $archived ) {
			return;
		}
		if ( $archived ) {
			$current = $this->current_categories( $slug );
			if ( $current > 0 ) {
				$this->audit->log( 'award_group.archive_refused', $this->subject( $slug ), null, array( 'current_categories' => $current ) );
				throw new \DomainException( 'This group still has current categories, so it cannot be archived. Archive its categories first.' );
			}
		}
		$this->update( $slug, array( 'archived' => $archived ? 1 : 0 ) );
		$this->audit->log( $archived ? 'award_group.archive' : 'award_group.restore', $this->subject( $slug ), null, array( 'title' => $row['title'] ) );
		$this->changed();
	}

	/**
	 * Validate a title.
	 *
	 * @param string $title Raw title.
	 * @throws \DomainException When empty or too long.
	 */
	public static function clean_title( string $title ): string {
		$title = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $title ) ) );
		if ( '' === $title ) {
			throw new \DomainException( 'Give the award group a name.' );
		}
		if ( mb_strlen( $title ) > self::MAX_TITLE ) {
			throw new \DomainException( 'The award group name is too long.' );
		}
		return $title;
	}

	/**
	 * The stored rows, read once per request; false when the table is missing or empty (the fallback list applies).
	 *
	 * @return array<int, array{slug: string, title: string, sort_order: int, archived: bool}>|false
	 */
	private function rows() {
		global $wpdb;
		$key = (string) $wpdb->prefix;
		if ( array_key_exists( $key, self::$memo ) ) {
			return self::$memo[ $key ];
		}
		$suppress = $wpdb->suppress_errors( true );
		// A plain select rather than SHOW TABLES, so a temporary table (the test suite's) counts too.
		$rows  = $wpdb->get_results( 'SELECT slug, title, sort_order, archived FROM ' . AwardsTables::table( AwardsTables::GROUPS_TABLE ) . ' ORDER BY sort_order, id', ARRAY_A ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared -- fixed table name.
		$error = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		if ( '' !== $error || ! is_array( $rows ) || array() === $rows ) {
			self::$memo[ $key ] = false;
			return false;
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'slug'       => (string) $row['slug'],
				'title'      => (string) $row['title'],
				'sort_order' => (int) $row['sort_order'],
				'archived'   => (bool) (int) $row['archived'],
			);
		}
		self::$memo[ $key ] = $out;
		return $out;
	}

	/**
	 * A slug for a new group: from the title, at most 40 characters, unique.
	 *
	 * @param string $title Title.
	 */
	private function new_slug( string $title ): string {
		$base = trim( substr( sanitize_title( $title ), 0, self::MAX_SLUG - 3 ), '-' );
		if ( '' === $base || 1 !== preg_match( '/^[a-z0-9-]+$/', $base ) ) {
			$base = 'group';
		}
		$slug = $base;
		$n    = 1;
		while ( $this->exists( $slug ) ) {
			$slug = $base . '-' . ( ++$n );
		}
		return $slug;
	}

	/**
	 * Row or refusal.
	 *
	 * @param string $slug Group slug.
	 * @return array{slug: string, title: string, sort_order: int, archived: bool}
	 * @throws \DomainException When unknown.
	 */
	private function require_row( string $slug ): array {
		$row = $this->find( $slug );
		if ( null === $row ) {
			throw new \DomainException( 'That award group does not exist.' );
		}
		return $row;
	}

	/**
	 * Update columns of one group.
	 *
	 * @param string               $slug   Group slug.
	 * @param array<string, mixed> $values Columns.
	 */
	private function update( string $slug, array $values ): void {
		global $wpdb;
		$wpdb->update( AwardsTables::table( AwardsTables::GROUPS_TABLE ), $values, array( 'slug' => $slug ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::flush();
	}

	/**
	 * Audit subject.
	 *
	 * @param string $slug Group slug.
	 * @return array{type: string, id: string}
	 */
	private function subject( string $slug ): array {
		return array(
			'type' => 'award_group',
			'id'   => $slug,
		);
	}

	/**
	 * Deny by default, and refuse while the groups still come from the fallback list.
	 *
	 * @throws \DomainException When the user may not manage award groups or the table is not there yet.
	 */
	private function require_writable(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- listed in config/capabilities.php.
			throw new \DomainException( 'You are not allowed to manage award groups.' );
		}
		if ( ! $this->stored() ) {
			throw new \DomainException( 'Award groups can be changed once the database update has run (Setup > Update the database).' );
		}
	}

	/**
	 * Forget the rows and tell the page cache that the pages listing groups changed.
	 */
	private function changed(): void {
		self::flush();
		/**
		 * Award groups changed.
		 */
		do_action( 'wiw_award_groups_changed' );
		do_action( 'wiw_purge_urls', array( home_url( '/' ), home_url( '/awards/' ), home_url( '/awards/nominees/' ), home_url( '/awards/winners/' ), home_url( '/nominate/' ) ), false );
	}
}
