<?php
/**
 * The staff list of nominations (REQ-267, REQ-031, REQ-202): every nomination in every stage and status, filtered by stage,
 * status, award group, category and source, with the number of nominations per category under the same filter. Staff only: the
 * screen that shows it checks wiw_manage_awards. A row carries the nominee, the category and, for the "Nominated by" column, the
 * nominator's name and email (public form) or the staff member who added it (added_by); never the Contact email. Those values are
 * printed only on that screen, never logged and never public.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Awards;

/**
 * Nomination list query.
 */
final class NominationList {

	public const PER_PAGE = 50;

	/**
	 * Filters that are accepted, with their allowed values (null: a number; 'group': an award group's slug).
	 */
	public const FILTERS = array(
		'stage'    => AwardsTables::STAGES,
		'status'   => AwardsTables::STATUSES,
		'source'   => AwardsTables::SOURCES,
		'group'    => 'group',
		'category' => null,
	);

	/**
	 * Keep only filters that carry an allowed value.
	 *
	 * @param array<string, string> $raw Raw values by filter name.
	 * @return array<string, string>
	 */
	public static function clean( array $raw ): array {
		$out = array();
		foreach ( self::FILTERS as $name => $allowed ) {
			$value = $raw[ $name ] ?? '';
			if ( '' === $value ) {
				continue;
			}
			if ( 'group' === $allowed ) {
				$ok = AwardGroups::for_site()->exists( $value );
			} elseif ( null === $allowed ) {
				$ok = ctype_digit( $value ) && (int) $value > 0;
			} else {
				$ok = in_array( $value, $allowed, true );
			}
			if ( $ok ) {
				$out[ $name ] = $value;
			}
		}
		return $out;
	}

	/**
	 * The WHERE clause and its values for a set of cleaned filters.
	 *
	 * @param array<string, string> $filters Cleaned filters.
	 * @return array{0: string, 1: array<int, int|string>}
	 */
	private static function where( array $filters ): array {
		$where = array( '1=1' );
		$args  = array();
		foreach ( array(
			'stage'    => 'n.stage',
			'status'   => 'n.status',
			'source'   => 'n.source',
			'group'    => 'c.group_key',
			'category' => 'n.category_id',
		) as $name => $column ) {
			if ( isset( $filters[ $name ] ) ) {
				$where[] = $column . ( 'category' === $name ? ' = %d' : ' = %s' );
				$args[]  = 'category' === $name ? (int) $filters[ $name ] : $filters[ $name ];
			}
		}
		return array( implode( ' AND ', $where ), $args );
	}

	/**
	 * One page of nominations, newest first.
	 *
	 * @param array<string, string> $filters Cleaned filters.
	 * @param int                   $page    Page, from 1.
	 * @return array{rows: array<int, array<string, mixed>>, total: int, pages: int}
	 */
	public function run( array $filters, int $page = 1 ): array {
		global $wpdb;
		$filters = self::clean( $filters );
		$page    = max( 1, $page );
		$clause  = self::where( $filters );
		$args    = $clause[1];
		$n       = AwardsTables::table( AwardsTables::NOMINATIONS );
		$c       = AwardsTables::table( AwardsTables::CATEGORIES );
		$from    = " FROM {$n} n INNER JOIN {$c} c ON c.id = n.category_id LEFT JOIN {$wpdb->posts} p ON p.ID = n.profile_id WHERE " . $clause[0];
		$sql     = 'SELECT COUNT(*)' . $from;
		$cnt     = array() === $args ? $sql : $wpdb->prepare( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed names; values prepared.
		$total   = (int) $wpdb->get_var( $cnt ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$sql     = 'SELECT n.id, n.category_id, n.profile_id, n.stage, n.status, n.source, n.created_at, n.nominator_name, n.nominator_email, n.nominator_verified_at, n.added_by, c.title AS category, c.group_key, p.post_title AS nominee, CHAR_LENGTH( n.contact_email ) > 0 AS has_contact' . $from . ' ORDER BY n.id DESC LIMIT %d OFFSET %d';
		$rows    = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed names; values prepared.
		return array(
			'rows'  => $rows,
			'total' => $total,
			'pages' => max( 1, (int) ceil( $total / self::PER_PAGE ) ),
		);
	}

	/**
	 * The number of nominations per category under the current filter, the category itself left out (so each category's count
	 * says what choosing it would give). Categories with none are not listed.
	 *
	 * @param array<string, string> $filters Filters (cleaned here).
	 * @return array<int, int> Category id => number of nominations.
	 */
	public function counts_by_category( array $filters ): array {
		global $wpdb;
		$filters = self::clean( $filters );
		unset( $filters['category'] );
		$clause = self::where( $filters );
		$n      = AwardsTables::table( AwardsTables::NOMINATIONS );
		$c      = AwardsTables::table( AwardsTables::CATEGORIES );
		$sql    = "SELECT n.category_id AS id, COUNT(*) AS total FROM {$n} n INNER JOIN {$c} c ON c.id = n.category_id WHERE {$clause[0]} GROUP BY n.category_id";
		$rows   = (array) $wpdb->get_results( array() === $clause[1] ? $sql : $wpdb->prepare( $sql, $clause[1] ), ARRAY_A ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed names; values prepared.
		$out    = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = (int) $row['total'];
		}
		return $out;
	}
}
