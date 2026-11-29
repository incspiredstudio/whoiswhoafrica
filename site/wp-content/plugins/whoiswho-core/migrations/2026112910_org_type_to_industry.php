<?php
/**
 * Organisation type is hidden (owner, 2026-11-29; REQ-009): the industry alone says what an organisation is. Before it goes out of
 * sight, an organisation whose main industry is still Unclassified but whose type plainly names its field gets that industry as
 * its main industry (University to Universities, Hospital to Healthcare, and so on). The type itself stays stored. Counts only in
 * the audit row; safe to run again (a profile that already has a main industry is never touched).
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

use WhoIsWho\Core\Directory\Classification;
use WhoIsWho\Core\Directory\Search\SearchIndexer;
use WhoIsWho\Core\Directory\Taxonomies;
use WhoIsWho\Core\Platform\Audit\AuditLogger;
use WhoIsWho\Core\Platform\Migrations\MigrationInterface;

return new class() implements MigrationInterface {

	/**
	 * Organisation type slug => industry slug, only where the type names a field.
	 */
	private const MAP = array(
		'university'                 => 'universities',
		'school'                     => 'schools',
		'research-institute'         => 'research',
		'hospital'                   => 'healthcare',
		'ngo-nonprofit'              => 'nonprofits-ngos',
		'government-body'            => 'government',
		'regulator'                  => 'government',
		'central-bank'               => 'central-banking-regulation',
		'international-organisation' => 'diplomacy-international-bodies',
		'media-outlet'               => 'media-publishing',
		'religious-organisation'     => 'religion',
		'sports-club'                => 'sport',
	);

	/**
	 * Version.
	 */
	public function version(): string {
		return '2026112910';
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return 'Fill an unclassified organisation\'s industry from its organisation type, which is now hidden';
	}

	/**
	 * Move each matching unclassified organisation onto the industry its type names.
	 */
	public function up(): void {
		$unclassified = Classification::unclassified_id();
		if ( null === $unclassified || ! taxonomy_exists( Taxonomies::ORG_TYPE ) ) {
			return;
		}
		$moved = 0;
		foreach ( self::MAP as $type_slug => $industry_slug ) {
			$industry = Classification::term_id( Taxonomies::INDUSTRY, $industry_slug );
			$type     = get_term_by( 'slug', $type_slug, Taxonomies::ORG_TYPE );
			if ( null === $industry || ! $type instanceof \WP_Term ) {
				continue;
			}
			$ids = get_objects_in_term( $type->term_id, Taxonomies::ORG_TYPE );
			foreach ( is_array( $ids ) ? $ids : array() as $id ) {
				$id      = (int) $id;
				$primary = (int) get_post_meta( $id, Classification::PRIMARY_INDUSTRY_META, true );
				if ( 0 !== $primary && $unclassified !== $primary ) {
					continue;
				}
				$terms = wp_get_object_terms( $id, Taxonomies::INDUSTRY, array( 'fields' => 'ids' ) );
				$keep  = array_values( array_diff( array_map( 'intval', is_array( $terms ) ? $terms : array() ), array( $unclassified, $industry ) ) );
				wp_set_object_terms( $id, array_merge( array( $industry ), $keep ), Taxonomies::INDUSTRY );
				update_post_meta( $id, Classification::PRIMARY_INDUSTRY_META, $industry );
				( new SearchIndexer() )->upsert( $id );
				++$moved;
			}
		}//end foreach
		AuditLogger::for_site()->log(
			'classification.org_type_to_industry',
			array(
				'type' => 'system',
				'id'   => 'classification',
			),
			null,
			array( 'profiles' => $moved ),
			'Organisation type hidden; unclassified industries filled from it (owner decision, 2026-11-29)'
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
