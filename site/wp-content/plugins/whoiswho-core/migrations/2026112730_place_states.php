<?php
/**
 * Country > State > City (REQ-009 as amended 2026-11-27): files the existing cities under their states from the list shipped in
 * config/place-states.json (see Directory\PlaceStateBackfill), creating each state once under its country. Entries whose country
 * or city is not found are skipped. Profiles keep their city; their primary country is unchanged. Forward only and safe to run
 * again. Only the counts are logged, and one audit row records them.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

use WhoIsWho\Core\Directory\PlaceStateBackfill;
use WhoIsWho\Core\Directory\Taxonomies;
use WhoIsWho\Core\Platform\Audit\AuditLogger;
use WhoIsWho\Core\Platform\Log\Logger;
use WhoIsWho\Core\Platform\Migrations\MigrationInterface;

return new class() implements MigrationInterface {

	/**
	 * Version.
	 */
	public function version(): string {
		return '2026112730';
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return 'Place states: file cities under their state (Country > State > City)';
	}

	/**
	 * Backfill, log and audit the counts.
	 */
	public function up(): void {
		if ( ! taxonomy_exists( Taxonomies::PLACE ) ) {
			( new Taxonomies() )->register();
		}
		$counts = ( new PlaceStateBackfill() )->run( PlaceStateBackfill::read( PlaceStateBackfill::data_file() ) );
		Logger::for_site()->log(
			'info',
			'Cities filed under their states',
			array(
				'entries_count'         => $counts['entries'],
				'states_created_count'  => $counts['states_created'],
				'states_found_count'    => $counts['states_found'],
				'cities_moved_count'    => $counts['cities_moved'],
				'cities_in_place_count' => $counts['cities_in_place'],
				'skipped_count'         => $counts['skipped'],
			)
		);
		AuditLogger::for_site()->log(
			'place.states_backfill',
			array(
				'type' => 'taxonomy',
				'id'   => Taxonomies::PLACE,
			),
			null,
			$counts,
			'Migration 2026112730: Country > State > City'
		);
	}

	/**
	 * Not a schema contraction: terms are added and cities moved, nothing is removed.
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
