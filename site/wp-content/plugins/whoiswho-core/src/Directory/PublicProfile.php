<?php
/**
 * The public read model of a profile (REQ-208, REQ-139, REQ-144, REQ-060, REQ-247, REQ-216, REQ-006): the only way a template or
 * form reads a profile. It returns an object only when the state allows it (read from the database on every call), exposes only
 * allowlisted fields that carry a source and retrieval date, and produces the pending label, the noindex flag and the share
 * preview, so a template cannot forget them. It has no email, phone, cover or banner property: none exists to leak.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Directory;

use WhoIsWho\Core\Directory\Fields\FieldAllowlist;
use WhoIsWho\Core\Directory\State\ProvenanceRepository;
use WhoIsWho\Core\Directory\State\PubState;
use WhoIsWho\Core\Directory\State\StateRepository;
use WhoIsWho\Core\Directory\Url\ProfileSlugs;
use WhoIsWho\Core\Platform\Settings\SettingsService;
use WhoIsWho\Core\Review\StatePolicy;

/**
 * Public profile.
 */
final class PublicProfile {

	/**
	 * Post meta holding the record id the importer assigned (links a person to an organisation).
	 */
	public const RECORD_ID_META = '_wiw_record_id';

	/**
	 * Post meta set to 1 when enquiries are switched off for the profile.
	 */
	public const ENQUIRIES_OFF_META = '_wiw_enquiries_off';

	/**
	 * Post meta holding the attachment id of the portrait or logo.
	 */
	public const IMAGE_META = '_wiw_image_id';

	/**
	 * The narrative sections in page order: field key => heading (contract 1.1 section 4.3).
	 */
	public const SECTIONS = array(
		'bio'         => 'Bio',
		'achievement' => 'Achievement',
		'influence'   => 'Influence',
		'legacy'      => 'Legacy',
	);

	/**
	 * Profile post id.
	 *
	 * @var int
	 */
	public int $id;

	/**
	 * Slug.
	 *
	 * @var string
	 */
	public string $slug;

	/**
	 * Display name.
	 *
	 * @var string
	 */
	public string $name;

	/**
	 * Entity type.
	 *
	 * @var string
	 */
	public string $entity_type;

	/**
	 * Publication state.
	 *
	 * @var string
	 */
	public string $state;

	/**
	 * Address of the profile page.
	 *
	 * @var string
	 */
	public string $url;

	/**
	 * Facts: field key => array{value: mixed, source_url: string, retrieved_at: string, confidence: string}. Only facts with a source.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public array $facts = array();

	/**
	 * Send noindex (header and meta).
	 *
	 * @var bool
	 */
	public bool $noindex;

	/**
	 * The pending-review label, or null when none applies.
	 *
	 * @var string|null
	 */
	public ?string $label;

	/**
	 * When the profile was reviewed (UTC, "Y-m-d H:i:s"), for staff and the "Reviewed on" decision in the theme.
	 *
	 * @var string|null
	 */
	public ?string $reviewed_at = null;

	/**
	 * Whether the profile is claimed: used only to hide the "Claim this profile" button, never to show a badge.
	 *
	 * @var bool
	 */
	public bool $claimed = false;

	/**
	 * Whether the Claim this profile button may show: the profile is reviewed and not yet claimed. A pending-review profile cannot be claimed.
	 *
	 * @var bool
	 */
	public bool $claimable = false;

	/**
	 * Whether visitors may send an enquiry about this profile. Staff switch it off on the owner's request (REQ-018); the switch is audited.
	 *
	 * @var bool
	 */
	public bool $enquiries_open = true;

	/**
	 * Contact details staff switched on at the owner's request (REQ-060): kind => value. Empty by default.
	 *
	 * @var array<string, string>
	 */
	public array $switched_on_details = array();

	/**
	 * Related organisation, only when that organisation is itself public: array{name: string, url: string}.
	 *
	 * @var array<string, string>|null
	 */
	public ?array $organisation = null;

	/**
	 * Attachment id of the portrait or logo; null when there is none. There is no cover or banner image on a profile.
	 *
	 * @var int|null
	 */
	public ?int $image_id = null;

	/**
	 * The policy for the state (status, lists, search, sitemap, schema, share card).
	 *
	 * @var StatePolicy
	 */
	public StatePolicy $policy;

	/**
	 * A note for staff previewing a profile that is not public; null for a public caller.
	 *
	 * @var string|null
	 */
	public ?string $visibility_note = null;

	/**
	 * Share preview data: name, title, organisation, image_id, description, label, url.
	 *
	 * @var array<string, mixed>
	 */
	public array $share = array();

	/**
	 * Use find() or find_by_id().
	 *
	 * @param int         $id     Id.
	 * @param string      $slug   Slug.
	 * @param string      $name   Name.
	 * @param string      $type   Entity type.
	 * @param string      $state  State.
	 * @param StatePolicy $policy Policy.
	 */
	private function __construct( int $id, string $slug, string $name, string $type, string $state, StatePolicy $policy ) {
		$this->id          = $id;
		$this->slug        = $slug;
		$this->name        = $name;
		$this->entity_type = $type;
		$this->state       = $state;
		$this->policy      = $policy;
		$this->noindex     = $policy->noindex;
		$this->label       = $policy->label ? self::pending_label() : null;
		$this->url         = ProfileSlugs::url_for_slug( $slug );
	}

	/**
	 * The pending-review label text: one configuration value (REQ-216).
	 */
	public static function pending_label(): string {
		$label = ( new SettingsService( SettingsService::default_registry() ) )->get( SettingsService::PENDING_REVIEW_LABEL );
		$label = apply_filters( 'wiw_pending_label', is_string( $label ) && '' !== $label ? $label : StatePolicy::PENDING_LABEL );
		return is_string( $label ) && '' !== $label ? $label : StatePolicy::PENDING_LABEL;
	}

	/**
	 * Find a public profile by its current slug. Null unless the profile is in a public state (or staff preview).
	 *
	 * @param string $slug          Slug.
	 * @param bool   $staff_preview Staff may see a profile in any state, with a visibility note.
	 */
	public static function find( string $slug, bool $staff_preview = false ): ?self {
		$id = ( new ProfileSlugs() )->find_current( sanitize_title( $slug ) );
		return null === $id ? null : self::find_by_id( $id, $staff_preview );
	}

	/**
	 * Find by profile id.
	 *
	 * @param int  $id            Profile post id.
	 * @param bool $staff_preview Staff preview.
	 */
	public static function find_by_id( int $id, bool $staff_preview = false ): ?self {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || ProfileType::POST_TYPE !== $post->post_type ) {
			return null;
		}
		$row = ( new StateRepository() )->get( $id );
		if ( null === $row ) {
			return null;
		}
		$state  = (string) $row['pub_state'];
		$policy = StatePolicy::for_state( $state );
		$public = $policy->is_visible() && 'publish' === $post->post_status;
		$staff  = $staff_preview && current_user_can( 'read_private_wiw_profiles' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- generated for the profile type, listed in config/capabilities.php.
		if ( ! $public && ! $staff ) {
			return null;
		}
		$profile                      = new self( $id, $post->post_name, $post->post_title, (string) $row['entity_type'], $state, $policy );
		$profile->claimed             = (bool) (int) $row['claimed'];
		$profile->enquiries_open      = '1' !== (string) get_post_meta( $id, self::ENQUIRIES_OFF_META, true );
		$profile->switched_on_details = $public ? ( new \WhoIsWho\Core\Directory\Contact\ContactSwitches() )->public_details( $id ) : array();
		$profile->claimable           = $public && PubState::PUBLISHED_REVIEWED === $state && ! $profile->claimed;
		$profile->reviewed_at         = PubState::PUBLISHED_REVIEWED === $state && ! empty( $row['reviewed_at'] ) ? (string) $row['reviewed_at'] : null;
		$profile->visibility_note     = $public ? null : 'Not public: ' . $state . '. Visitors see HTTP ' . $policy->status . '.';
		$profile->facts               = self::facts( $id, (string) $row['entity_type'], $state );
		$profile->organisation        = self::organisation( $profile );
		$image                        = (int) get_post_meta( $id, self::IMAGE_META, true );
		$profile->image_id            = $image > 0 ? $image : null;
		$profile->share               = self::share( $profile );
		return $profile;
	}

	/**
	 * The narrative sections (contract 1.1 section 4.3) in their fixed order, only those with text: key, title and the plain
	 * text (paragraphs separated by blank lines; the template escapes it). Each comes from a sourced fact, so an unsourced or
	 * low-confidence section never shows. A profile pending review shows them under its pending label like any other fact.
	 *
	 * @return array<int, array{key: string, title: string, text: string}>
	 */
	public function sections(): array {
		$out = array();
		foreach ( self::SECTIONS as $key => $title ) {
			$text = $this->facts[ $key ]['value'] ?? '';
			if ( ! is_string( $text ) || '' === trim( $text ) ) {
				continue;
			}
			$out[] = array(
				'key'   => $key,
				'title' => $title,
				'text'  => trim( str_replace( "\r\n", "\n", $text ) ),
			);
		}
		return $out;
	}

	/**
	 * The profile's place in the classification tree, for the breadcrumb `Country › Sector › Industry › Name` (REQ-009 as amended
	 * 2026-11-14): the primary country, the sector and industry of the primary industry, and the extra industries. Each entry has
	 * its plain-text name (the template escapes it), slug and the directory list filtered to it. An unclassified profile has no
	 * sector or industry; a profile with no country has no country. Read from the terms on every call, never from the import text.
	 *
	 * @return array{country: array{name: string, slug: string, code: string, url: string}|null, sector: array{name: string, slug: string, url: string}|null, industry: array{name: string, slug: string, url: string}|null, extra: list<array{name: string, slug: string, url: string}>}
	 */
	public function classification(): array {
		$country_term = $this->primary_country_term();
		$country      = null;
		$args         = array();
		if ( null !== $country_term ) {
			$args    = array( 'country' => $country_term->slug );
			$country = array(
				'name' => self::term_name( $country_term ),
				'slug' => $country_term->slug,
				'code' => (string) get_term_meta( $country_term->term_id, Taxonomies::META_ISO, true ),
				'url'  => self::directory_url( $args ),
			);
		}
		$sector   = null;
		$industry = null;
		$primary  = $this->primary_industry_term();
		if ( null !== $primary ) {
			$parent = get_term( (int) $primary->parent, Taxonomies::INDUSTRY );
			if ( $parent instanceof \WP_Term ) {
				$sector   = array(
					'name' => self::term_name( $parent ),
					'slug' => $parent->slug,
					'url'  => self::directory_url( $args + array( 'industry' => $parent->slug ) ),
				);
				$industry = array(
					'name' => self::term_name( $primary ),
					'slug' => $primary->slug,
					'url'  => self::directory_url( $args + array( 'industry' => $primary->slug ) ),
				);
			}
		}
		$extra = array();
		foreach ( $this->terms( Taxonomies::INDUSTRY ) as $term ) {
			if ( 0 === (int) $term->parent || ( null !== $primary && $term->term_id === $primary->term_id ) ) {
				continue;
			}
			$extra[] = array(
				'name' => self::term_name( $term ),
				'slug' => $term->slug,
				'url'  => self::directory_url( $args + array( 'industry' => $term->slug ) ),
			);
		}
		return array(
			'country'  => $country,
			'sector'   => $sector,
			'industry' => $industry,
			'extra'    => $extra,
		);
	}

	/**
	 * The organisation type (organisations and institutions), or null.
	 *
	 * @return array{name: string, slug: string}|null
	 */
	public function org_type(): ?array {
		$terms = $this->terms( Taxonomies::ORG_TYPE );
		if ( array() === $terms ) {
			return null;
		}
		return array(
			'name' => self::term_name( $terms[0] ),
			'slug' => $terms[0]->slug,
		);
	}

	/**
	 * The city, its state and the primary country as plain-text names, or null when the profile has none of them (REQ-009 as
	 * amended 2026-11-27). The state is the city's state (a city may sit under a state or directly under its country), else a
	 * state term on the profile itself; null when there is none.
	 *
	 * @return array{city: string|null, state: string|null, country: string|null}|null
	 */
	public function place(): ?array {
		$city  = null;
		$state = null;
		foreach ( $this->terms( Taxonomies::PLACE ) as $term ) {
			$kind = Places::kind( (int) $term->term_id );
			if ( Taxonomies::KIND_CITY === $kind && null === $city ) {
				$city = $term;
			} elseif ( Taxonomies::KIND_STATE === $kind && null === $state ) {
				$state = $term;
			}
		}
		if ( null !== $city ) {
			$own   = Places::state_of( (int) $city->term_id );
			$found = null === $own ? null : get_term( $own, Taxonomies::PLACE );
			$state = $found instanceof \WP_Term ? $found : null;
		}
		$country = $this->primary_country_term();
		if ( null === $city && null === $state && null === $country ) {
			return null;
		}
		return array(
			'city'    => null === $city ? null : self::term_name( $city ),
			'state'   => null === $state ? null : self::term_name( $state ),
			'country' => null === $country ? null : self::term_name( $country ),
		);
	}

	/**
	 * The primary industry leaf: the stored primary when it is still a leaf, else the first assigned leaf. Null when the profile is
	 * unclassified (or has no industry).
	 */
	private function primary_industry_term(): ?\WP_Term {
		$id   = (int) get_post_meta( $this->id, Classification::PRIMARY_INDUSTRY_META, true );
		$term = $id > 0 ? get_term( $id, Taxonomies::INDUSTRY ) : null;
		if ( $term instanceof \WP_Term ) {
			return 0 !== (int) $term->parent ? $term : null;
		}
		foreach ( $this->terms( Taxonomies::INDUSTRY ) as $candidate ) {
			if ( 0 !== (int) $candidate->parent ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * The primary country (or the Pan-African body): the stored primary, else the country-kind ancestor of the first place term
	 * (through its state, if any).
	 */
	private function primary_country_term(): ?\WP_Term {
		$id   = (int) get_post_meta( $this->id, Classification::PRIMARY_COUNTRY_META, true );
		$term = $id > 0 ? get_term( $id, Taxonomies::PLACE ) : null;
		if ( $term instanceof \WP_Term ) {
			return $term;
		}
		foreach ( $this->terms( Taxonomies::PLACE ) as $candidate ) {
			$top  = Places::country_of( (int) $candidate->term_id );
			$term = null === $top ? null : get_term( $top, Taxonomies::PLACE );
			if ( $term instanceof \WP_Term ) {
				return $term;
			}
		}
		return null;
	}

	/**
	 * The profile's terms in a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return \WP_Term[]
	 */
	private function terms( string $taxonomy ): array {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return array();
		}
		$terms = get_the_terms( $this->id, $taxonomy );
		return is_array( $terms ) ? array_values( $terms ) : array();
	}

	/**
	 * A term name as plain text (WordPress stores "&" as an entity).
	 *
	 * @param \WP_Term $term Term.
	 */
	private static function term_name( \WP_Term $term ): string {
		return html_entity_decode( $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * The directory list filtered by country and industry slugs.
	 *
	 * @param array<string, string> $args Query arguments.
	 */
	private static function directory_url( array $args ): string {
		return add_query_arg( $args, home_url( '/directory/' ) );
	}

	/**
	 * The portrait or logo with its credit (REQ-162, REQ-203, D-024): attachment id, address, alternative text, kind (photo or
	 * logo), the credit line text (the attribution text, else the creator), licence id, licence link and source page. Null when
	 * the profile has no image or the attachment is gone.
	 *
	 * @param string $size Image size for the address.
	 * @return array{id: int, url: string, alt: string, kind: string, credit: string, licence: string, licence_url: string, source_url: string}|null
	 */
	public function image( string $size = 'large' ): ?array {
		if ( null === $this->image_id ) {
			return null;
		}
		$url = wp_get_attachment_image_url( $this->image_id, $size );
		if ( false === $url ) {
			return null;
		}
		$image = (int) $this->image_id;
		$meta  = static fn ( string $key ): string => (string) get_post_meta( $image, $key, true );
		$kind  = $meta( ImageMeta::KIND );
		$kind  = in_array( $kind, array( 'photo', 'logo' ), true ) ? $kind : ( in_array( $this->entity_type, array( 'organisation', 'institution' ), true ) ? 'logo' : 'photo' );
		$alt   = $meta( '_wp_attachment_image_alt' );
		$cred  = '' !== $meta( ImageMeta::ATTRIBUTION ) ? $meta( ImageMeta::ATTRIBUTION ) : $meta( ImageMeta::CREATOR );
		$links = array(
			'licence_url' => $meta( ImageMeta::LICENCE_URL ),
			'source_url'  => $meta( ImageMeta::SOURCE_URL ),
		);
		foreach ( $links as $k => $link ) {
			$links[ $k ] = 1 === preg_match( '#^https?://#i', $link ) ? $link : '';
		}
		return array(
			'id'          => $this->image_id,
			'url'         => $url,
			'alt'         => '' !== $alt ? $alt : $this->name,
			'kind'        => $kind,
			'credit'      => $cred,
			'licence'     => $meta( ImageMeta::LICENCE ),
			'licence_url' => $links['licence_url'],
			'source_url'  => $links['source_url'],
		);
	}

	/**
	 * Published stories that link to this profile, newest first (REQ-028). Read live on every call, so a story that links, unlinks
	 * or leaves the published state shows or disappears at once; nothing is cached.
	 *
	 * @param int $limit Maximum stories.
	 * @return array<int, array<string, mixed>>
	 */
	public function related_stories( int $limit = 6 ): array {
		return \WhoIsWho\Core\Content\PublicStory::for_profile( $this->id, max( 1, $limit ) );
	}

	/**
	 * Reviewed public profiles as id => name, for pickers (stories link only to reviewed profiles).
	 *
	 * @param int $limit Maximum entries.
	 * @return array<int, string>
	 */
	public static function public_choices( int $limit = 500 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID, p.post_title FROM {$wpdb->posts} p INNER JOIN " . StateRepository::table() . ' s ON s.profile_id = p.ID WHERE p.post_type = %s AND p.post_status = %s AND s.pub_state = %s ORDER BY p.post_title ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fixed table names.
				ProfileType::POST_TYPE,
				'publish',
				PubState::PUBLISHED_REVIEWED,
				max( 1, $limit )
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['ID'] ] = (string) $row['post_title'];
		}
		return $out;
	}

	/**
	 * Allowlisted facts that carry a source. A fact with no provenance row, or only low-confidence ones, is left out.
	 *
	 * @param int    $id    Profile.
	 * @param string $type  Entity type.
	 * @param string $state State (the AI summary shows only once reviewed).
	 * @return array<string, array<string, mixed>>
	 */
	private static function facts( int $id, string $type, string $state ): array {
		$allow = new FieldAllowlist();
		$prov  = array();
		foreach ( ( new ProvenanceRepository() )->for_profile( $id ) as $entry ) {
			if ( 'low' !== $entry['confidence'] ) {
				$prov[ (string) $entry['field'] ] = $entry;
				// Later rows win.
			}
		}
		$facts = array();
		foreach ( array_keys( $allow->for_type( $type ) ) as $key ) {
			$meta_key = FieldAllowlist::meta_key( $key );
			if ( null === $meta_key || ! isset( $prov[ $key ] ) || ( 'summary' === $key && PubState::PUBLISHED_REVIEWED !== $state ) ) {
				continue;
			}
			$raw = get_post_meta( $id, $meta_key, true );
			if ( '' === $raw || ! is_string( $raw ) ) {
				continue;
			}
			$value = $raw;
			if ( 'list' === ( $allow->for_type( $type )[ $key ]['type'] ?? '' ) ) {
				$decoded = json_decode( $raw, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- decoding our own stored JSON.
				$value   = is_array( $decoded ) ? array_values( array_filter( $decoded, 'is_string' ) ) : array();
			}
			$facts[ $key ] = array(
				'value'        => $value,
				'source_url'   => (string) $prov[ $key ]['source_url'],
				'retrieved_at' => (string) $prov[ $key ]['retrieved_at'],
				'confidence'   => (string) $prov[ $key ]['confidence'],
			);
		}//end foreach
		return $facts;
	}

	/**
	 * The related organisation of a person, resolved now and returned only if that organisation is public.
	 *
	 * @param self $profile The person.
	 * @return array<string, string>|null
	 */
	private static function organisation( self $profile ): ?array {
		global $wpdb;
		$ref = get_post_meta( $profile->id, FieldAllowlist::META_PREFIX . 'current_organisation_ref', true );
		if ( ! is_string( $ref ) || '' === $ref ) {
			return null;
		}
		$org_id = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", self::RECORD_ID_META, $ref ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( null === $org_id ) {
			return null;
		}
		$org = self::find_by_id( (int) $org_id );
		return null === $org ? null : array(
			'name' => $org->name,
			'url'  => $org->url,
		);
	}

	/**
	 * Share preview data.
	 *
	 * @param self $profile Profile.
	 * @return array<string, mixed>
	 */
	private static function share( self $profile ): array {
		$type  = $profile->org_type();
		$title = $profile->facts['current_title']['value'] ?? ( null === $type ? '' : $type['name'] );
		$org   = $profile->facts['current_organisation']['value'] ?? '';
		return array(
			'name'         => $profile->name,
			'title'        => is_string( $title ) ? $title : '',
			'organisation' => is_string( $org ) ? $org : '',
			'image_id'     => $profile->image_id,
			'label'        => $profile->label,
			'url'          => $profile->url,
			'enabled'      => $profile->policy->share_card,
		);
	}
}
