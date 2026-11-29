<?php
/**
 * The one validator of the public Join form at /join (REQ-277, D-079). A person or an organisation describes itself: the kind,
 * the name, a title or the year founded, the main industry (or "not sure"), the country, a city in words, a website, a bio and
 * achievements; then who is sending it (name, email, an optional phone, and whether it is them or someone they represent) and two
 * ticks: the details are accurate and they may send them, and the privacy notice. The industry and country must be terms of the
 * site's lists, the website a web address, and the free text passes the same personal-details scan as every public form.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Directory\Join;

use WhoIsWho\Core\Compliance\FreeTextScanner;
use WhoIsWho\Core\Directory\Edit\ClassificationInput;
use WhoIsWho\Core\Directory\Taxonomies;
use WhoIsWho\Core\Platform\Forms\FormInput;
use WhoIsWho\Core\Platform\Forms\ValidationResult;
use WhoIsWho\Core\Platform\Forms\Validator;

/**
 * Join form validator.
 */
final class JoinValidator extends Validator {

	public const KINDS         = array( 'person', 'organisation' );
	public const RELATIONSHIPS = array( 'self', 'representative' );
	public const ORG_KINDS     = array( 'business', 'institution' );

	/**
	 * The industry value for "Not sure": the profile goes to Unclassified for staff to choose.
	 */
	public const UNSURE = 'unsure';

	/**
	 * Fields holding free text, scanned for personal details.
	 */
	public const FREE_TEXT = array( 'bio', 'achievement' );

	/**
	 * The shortest bio that tells staff enough to check.
	 */
	public const BIO_MIN = 80;

	/**
	 * Scanner.
	 *
	 * @var FreeTextScanner
	 */
	private FreeTextScanner $scanner;

	/**
	 * Constructor.
	 *
	 * @param FreeTextScanner|null $scanner Free-text scanner.
	 */
	public function __construct( ?FreeTextScanner $scanner = null ) {
		$this->scanner = $scanner ?? new FreeTextScanner();
	}

	/**
	 * Form type.
	 */
	public function form(): string {
		return 'join';
	}

	/**
	 * Fields.
	 *
	 * @return array<string, array{type?: string, required?: bool, min?: int, max?: int}>
	 */
	protected function fields(): array {
		return array(
			'kind'          => array(
				'required' => true,
				'max'      => 20,
			),
			'entrepreneur'  => array( 'max' => 3 ),
			'org_kind'      => array( 'max' => 20 ),
			'name'          => array(
				'required' => true,
				'max'      => 190,
			),
			'current_title' => array( 'max' => 200 ),
			'year_founded'  => array( 'max' => 4 ),
			'industry'      => array(
				'required' => true,
				'max'      => 20,
			),
			'country'       => array(
				'required' => true,
				'max'      => 20,
			),
			'city'          => array( 'max' => 120 ),
			'website'       => array( 'max' => 200 ),
			'bio'           => array(
				'type'     => self::TYPE_TEXTAREA,
				'required' => true,
				'min'      => self::BIO_MIN,
				'max'      => 6000,
			),
			'achievement'   => array(
				'type' => self::TYPE_TEXTAREA,
				'max'  => 6000,
			),
			'your_name'     => array(
				'type'     => self::TYPE_NAME,
				'required' => true,
				'max'      => 120,
			),
			'email'         => array(
				'type'     => self::TYPE_EMAIL,
				'required' => true,
			),
			'phone'         => array( 'max' => 40 ),
			'relationship'  => array(
				'required' => true,
				'max'      => 20,
			),
			'role'          => array( 'max' => 120 ),
			'accurate'      => array(
				'required' => true,
				'max'      => 10,
			),
			'consent'       => array(
				'required' => true,
				'max'      => 10,
			),
		);
	}

	/**
	 * Validate, then check the lists, the year, the website, the phone and the free text.
	 *
	 * @param FormInput $input Submitted values.
	 */
	public function validate( FormInput $input ): ValidationResult {
		$result = parent::validate( $input );
		$errors = $result->errors();
		$values = $result->values();
		$check  = static function ( string $field, bool $ok, string $code = 'invalid' ) use ( &$errors ): void {
			if ( ! isset( $errors[ $field ] ) && ! $ok ) {
				$errors[ $field ] = $code;
			}
		};
		$check( 'kind', in_array( $values['kind'], self::KINDS, true ) );
		$check( 'relationship', in_array( $values['relationship'], self::RELATIONSHIPS, true ) );
		$check( 'org_kind', '' === $values['org_kind'] || in_array( $values['org_kind'], self::ORG_KINDS, true ) );
		$check( 'year_founded', '' === $values['year_founded'] || ( 1 === preg_match( '/^\d{4}$/', $values['year_founded'] ) && (int) $values['year_founded'] <= (int) gmdate( 'Y' ) && (int) $values['year_founded'] >= 1000 ) );
		$check( 'website', '' === $values['website'] || 1 === preg_match( '#^https?://[^\s/$.?\#].[^\s]*$#i', $values['website'] ), 'invalid_url' );
		$check( 'phone', '' === $values['phone'] || 1 === preg_match( '/^\+?[\d\s().\-]{6,40}$/', $values['phone'] ), 'invalid_phone' );
		$check( 'industry', self::UNSURE === $values['industry'] || ( ctype_digit( $values['industry'] ) && ( new ClassificationInput() )->is_industry( (int) $values['industry'] ) ) );
		$check( 'country', ctype_digit( $values['country'] ) && self::is_country( (int) $values['country'] ) );
		if ( $errors !== $result->errors() ) {
			$result = new ValidationResult( $values, $errors );
		}
		return $this->scanner->apply( $this->form(), $result, self::FREE_TEXT );
	}

	/**
	 * The stored entity type for a valid submission.
	 *
	 * @param array<string, string> $values Validated values.
	 */
	public static function entity_type( array $values ): string {
		if ( 'person' === ( $values['kind'] ?? '' ) ) {
			return '1' === ( $values['entrepreneur'] ?? '' ) ? 'entrepreneur' : 'individual';
		}
		return 'institution' === ( $values['org_kind'] ?? '' ) ? 'institution' : 'organisation';
	}

	/**
	 * Whether a place term is a country (or the Pan-African body).
	 *
	 * @param int $term_id Place term.
	 */
	public static function is_country( int $term_id ): bool {
		$term = $term_id > 0 ? get_term( $term_id, Taxonomies::PLACE ) : null;
		return $term instanceof \WP_Term && in_array( ClassificationInput::place_kind( $term_id ), array( Taxonomies::KIND_COUNTRY, Taxonomies::KIND_BODY ), true );
	}
}
