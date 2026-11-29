<?php
/**
 * Adds added_by to wiw_nominations (REQ-267): the staff member who added a profile to the nominations, shown to staff in the
 * Nominations list's "Nominated by" column and never public. Expand only. Staff-added nominations made before this column existed
 * get it from their own "nomination.add" audit entry (the audit log is only read). Safe to run again. A staff user id is not
 * personal data of the public, so there is no new PII column.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

use WhoIsWho\Core\Awards\AwardsTables;
use WhoIsWho\Core\Platform\Migrations\MigrationInterface;
use WhoIsWho\Core\Platform\Migrations\Schema;

return new class() implements MigrationInterface {

	/**
	 * Version.
	 */
	public function version(): string {
		return '2026112721';
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return 'Add added_by to wiw_nominations and fill it from the audit log';
	}

	/**
	 * Add the column, then fill it for older staff-added nominations.
	 */
	public function up(): void {
		global $wpdb;
		$nominations = Schema::create_table( AwardsTables::NOMINATIONS, AwardsTables::NOMINATIONS_DEFINITION );
		$audit       = $wpdb->prefix . 'wiw_audit_log';
		$suppress    = $wpdb->suppress_errors( true );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'UPDATE ' . $nominations . ' n INNER JOIN ' . $audit . ' a ON a.subject_type = %s AND a.subject_id = CAST(n.id AS CHAR) AND a.action = %s SET n.added_by = a.actor_id WHERE n.source = %s AND n.added_by IS NULL AND a.actor_id > 0', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table names.
				'nomination',
				'nomination.add',
				'staff'
			)
		);
		$wpdb->suppress_errors( $suppress );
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
