<?php
/**
 * Creates the award groups table (REQ-266) and seeds it with the five groups the site started with, under the same keys, so every
 * existing category's group_key keeps working. A group_key found on a category that is not one of the five is seeded too, with the
 * key as its name, so no category is left without a group. Additive, forward-only and safe to run again: a group already in the
 * table is left as it is (an Administrator may have renamed, reordered or archived it).
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

use WhoIsWho\Core\Awards\AwardGroups;
use WhoIsWho\Core\Awards\AwardsTables;
use WhoIsWho\Core\Platform\Migrations\MigrationInterface;
use WhoIsWho\Core\Platform\Migrations\Schema;

return new class() implements MigrationInterface {

	/**
	 * Version.
	 */
	public function version(): string {
		return '2026112720';
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return 'Create the award groups table and seed the five award groups';
	}

	/**
	 * Create the table, then add each seed group that is not there yet.
	 */
	public function up(): void {
		global $wpdb;
		$table = Schema::create_table( AwardsTables::GROUPS_TABLE, AwardsTables::GROUPS_DEFINITION );
		$seeds = AwardsTables::GROUPS;
		$used  = (array) $wpdb->get_col( 'SELECT DISTINCT group_key FROM ' . AwardsTables::table( AwardsTables::CATEGORIES ) ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared -- fixed table name.
		foreach ( $used as $key ) {
			$key = (string) $key;
			if ( '' !== $key && ! isset( $seeds[ $key ] ) ) {
				$seeds[ $key ] = $key;
			}
		}
		$position = 0;
		$now      = gmdate( 'Y-m-d H:i:s' );
		foreach ( $seeds as $slug => $title ) {
			++$position;
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					'INSERT IGNORE INTO ' . $table . ' (slug, title, sort_order, archived, created_at) VALUES (%s, %s, %d, 0, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table name.
					(string) $slug,
					(string) $title,
					$position,
					$now
				)
			);
		}
		AwardGroups::flush();
	}

	/**
	 * Not destructive.
	 */
	public function is_contract(): bool {
		return false;
	}

	/**
	 * No personal-data columns.
	 *
	 * @return string[]
	 */
	public function pii_columns(): array {
		return array();
	}
};
