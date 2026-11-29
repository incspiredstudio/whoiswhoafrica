<?php
/**
 * Reviewers may add a profile by hand (owner, 2026-11-27; REQ-209, REQ-244). The role sync only grants capabilities it has never
 * synced, and wiw_add_profile was synced before for Editors and Administrators only, so this adds it to the existing Reviewer
 * role. A profile a reviewer adds still needs someone else to approve it (REQ-148). Idempotent.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

use WhoIsWho\Core\Platform\Audit\AuditLogger;
use WhoIsWho\Core\Platform\Migrations\MigrationInterface;

return new class() implements MigrationInterface {

	private const CAPABILITY = 'wiw_add_profile';

	private const ROLE = 'wiw_reviewer';

	/**
	 * Version.
	 */
	public function version(): string {
		return '2026112710';
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return 'Reviewers may add a profile by hand';
	}

	/**
	 * Grant the capability to the Reviewer role when it lacks it.
	 */
	public function up(): void {
		$role = get_role( self::ROLE );
		if ( null === $role || $role->has_cap( self::CAPABILITY ) ) {
			return;
		}
		$role->add_cap( self::CAPABILITY );
		AuditLogger::for_site()->log(
			'capability.role_grant',
			array(
				'type' => 'role',
				'id'   => self::ROLE,
			),
			null,
			array( 'capability' => self::CAPABILITY ),
			'Reviewers may add a profile by hand (owner decision, 2026-11-27)'
		);
	}

	/**
	 * Not a schema contraction.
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
