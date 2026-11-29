<?php
/**
 * The one validator of the Award groups form on the Award categories screen (REQ-266): the operation, the group it acts on and,
 * for Add and Rename, the group's name. Whether the group exists and may be archived is checked by AwardGroups.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Awards\Admin;

use WhoIsWho\Core\Awards\AwardGroups;
use WhoIsWho\Core\Platform\Forms\FormInput;
use WhoIsWho\Core\Platform\Forms\ValidationResult;
use WhoIsWho\Core\Platform\Forms\Validator;

/**
 * Award group validator.
 */
final class AwardGroupValidator extends Validator {

	public const OPS = array( 'add', 'rename', 'up', 'down', 'archive', 'restore' );

	/**
	 * Form type.
	 */
	public function form(): string {
		return 'award_group';
	}

	/**
	 * Fields.
	 *
	 * @return array<string, array{type?: string, required?: bool, min?: int, max?: int}>
	 */
	protected function fields(): array {
		return array(
			'op'    => array(
				'type'     => self::TYPE_TEXT,
				'required' => true,
				'max'      => 10,
			),
			'group' => array(
				'type' => self::TYPE_TEXT,
				'max'  => AwardGroups::MAX_SLUG,
			),
			'title' => array(
				'type' => self::TYPE_TEXT,
				'max'  => AwardGroups::MAX_TITLE,
			),
		);
	}

	/**
	 * Validate, then check the operation, the slug's shape and that Add and Rename carry a name.
	 *
	 * @param FormInput $input Submitted values.
	 */
	public function validate( FormInput $input ): ValidationResult {
		$result = parent::validate( $input );
		$errors = $result->errors();
		$op     = $result->value( 'op' );
		if ( ! isset( $errors['op'] ) && ! in_array( $op, self::OPS, true ) ) {
			$errors['op'] = 'invalid';
		}
		if ( 'add' !== $op && ! isset( $errors['group'] ) && 1 !== preg_match( '/^[a-z0-9-]{1,40}$/', $result->value( 'group' ) ) ) {
			$errors['group'] = 'invalid';
		}
		if ( in_array( $op, array( 'add', 'rename' ), true ) && ! isset( $errors['title'] ) && '' === trim( $result->value( 'title' ) ) ) {
			$errors['title'] = 'required';
		}
		return $errors === $result->errors() ? $result : new ValidationResult( $result->values(), $errors );
	}
}
