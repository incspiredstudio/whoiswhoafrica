<?php
/**
 * Registers the controlled-list taxonomies (REQ-009 as amended 2026-11-14): the industry tree (sectors at the top, their industries
 * under them, and the Unclassified term), profession, organisation type and place (country, then an optional state, then city; REQ-009
 * as amended 2026-11-27). The flat sector taxonomy
 * is retired: it stays registered without any screen, so the upgrade migration can read and empty it, and nothing public uses it.
 *
 * Term capabilities use the generic names the role catalogue defines: Reviewers hold assign_terms only, Editors and
 * Administrators also hold manage_terms, edit_terms and delete_terms. Terms are managed on the native term screens.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Directory;

/**
 * Taxonomy registration.
 */
final class Taxonomies {

	public const INDUSTRY     = 'wiw_industry';
	public const SECTOR       = 'wiw_sector';
	public const PROFESSION   = 'wiw_profession';
	public const ORG_TYPE     = 'wiw_org_type';
	public const PLACE        = 'wiw_place';
	public const META_ISO     = 'wiw_iso_code';
	public const META_KIND    = 'wiw_place_kind';
	public const META_ALIAS   = 'wiw_alias';
	public const KIND_COUNTRY = 'country';
	public const KIND_BODY    = 'body';
	public const KIND_CITY    = 'city';
	public const KIND_STATE   = 'state';

	/**
	 * Every place kind.
	 */
	public const PLACE_KINDS = array( self::KIND_COUNTRY, self::KIND_STATE, self::KIND_CITY, self::KIND_BODY );

	/**
	 * All taxonomy names in use (the retired sector taxonomy is not one of them).
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array( self::INDUSTRY, self::PROFESSION, self::ORG_TYPE, self::PLACE );
	}

	/**
	 * Register the taxonomies and the place term meta. Hooked to init.
	 */
	public function register(): void {
		$labels = array(
			self::INDUSTRY   => array( __( 'Industries', 'whoiswho' ), __( 'Industry', 'whoiswho' ), true ),
			self::SECTOR     => array( __( 'Sectors', 'whoiswho' ), __( 'Sector', 'whoiswho' ), false ),
			self::PROFESSION => array( __( 'Professions', 'whoiswho' ), __( 'Profession', 'whoiswho' ), false ),
			self::ORG_TYPE   => array( __( 'Organisation types', 'whoiswho' ), __( 'Organisation type', 'whoiswho' ), false ),
			self::PLACE      => array( __( 'Places', 'whoiswho' ), __( 'Place', 'whoiswho' ), true ),
		);
		foreach ( $labels as $taxonomy => list( $plural, $singular, $hierarchical ) ) {
			$retired = self::SECTOR === $taxonomy;
			register_taxonomy(
				$taxonomy,
				ProfileType::POST_TYPE,
				array(
					'labels'             => array(
						'name'          => $plural,
						'singular_name' => $singular,
					),
					'public'             => false,
					'publicly_queryable' => false,
					'show_ui'            => ! $retired,
					'show_in_menu'       => ! $retired,
					'show_in_nav_menus'  => false,
					'show_in_rest'       => false,
					'show_tagcloud'      => false,
					'show_admin_column'  => ! $retired,
					'hierarchical'       => $hierarchical,
					'rewrite'            => false,
					'query_var'          => false,
					'capabilities'       => array(
						'manage_terms' => 'manage_terms',
						'edit_terms'   => 'edit_terms',
						'delete_terms' => 'delete_terms',
						'assign_terms' => 'assign_terms',
					),
				)
			);
		}//end foreach

		foreach ( array( self::INDUSTRY, self::ORG_TYPE ) as $taxonomy ) {
			register_term_meta(
				$taxonomy,
				self::META_ALIAS,
				array(
					'single'            => true,
					'show_in_rest'      => false,
					'sanitize_callback' => array( self::class, 'sanitize_aliases' ),
				)
			);
		}
		register_term_meta(
			self::PLACE,
			self::META_ISO,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => array( self::class, 'sanitize_code' ),
			)
		);
		register_term_meta(
			self::PLACE,
			self::META_KIND,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => static fn ( $value ): string => in_array( $value, self::PLACE_KINDS, true ) ? (string) $value : self::KIND_CITY,
			)
		);
	}

	/**
	 * A place code as stored: an ISO 3166-1 country code (two letters, or PAN), or an ISO 3166-2 state code such as NG-LA (two
	 * letters, a hyphen, one to three letters or digits). Anything else keeps its first three letters, as before.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function sanitize_code( $value ): string {
		$value = strtoupper( trim( is_scalar( $value ) ? (string) $value : '' ) );
		if ( 1 === preg_match( '/^[A-Z]{2}-[A-Z0-9]{1,3}$/', $value ) ) {
			return $value;
		}
		return substr( (string) preg_replace( '/[^A-Z]/', '', $value ), 0, 3 );
	}

	/**
	 * Aliases as a clean list of strings: an array, or a comma list.
	 *
	 * @param mixed $value Raw value.
	 * @return string[]
	 */
	public static function sanitize_aliases( $value ): array {
		$items = is_array( $value ) ? $value : explode( ',', is_scalar( $value ) ? (string) $value : '' );
		$out   = array();
		foreach ( $items as $item ) {
			$item = is_scalar( $item ) ? trim( sanitize_text_field( (string) $item ) ) : '';
			if ( '' !== $item && ! in_array( $item, $out, true ) ) {
				$out[] = mb_substr( $item, 0, 120 );
			}
		}
		return $out;
	}
}
