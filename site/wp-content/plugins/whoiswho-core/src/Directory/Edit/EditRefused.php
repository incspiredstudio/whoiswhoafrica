<?php
/**
 * A direct profile edit that was refused; the message is fit to show to staff (REQ-125, REQ-139, REQ-244).
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Directory\Edit;

/**
 * Refused edit.
 */
final class EditRefused extends \RuntimeException {

	/**
	 * The form field the refusal is about (a field key such as "bio", or "reason", "country", "state", "city"), or empty.
	 *
	 * @var string
	 */
	private string $field = '';

	/**
	 * Build a refusal.
	 *
	 * @param string $message Message for staff; never contains personal data.
	 * @param string $field   The field it is about, so the form can link to it; empty when it is about no one field.
	 */
	public static function because( string $message, string $field = '' ): self {
		$refusal        = new self( $message );
		$refusal->field = (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $field ) );
		return $refusal;
	}

	/**
	 * The field the refusal is about, or empty.
	 */
	public function field(): string {
		return $this->field;
	}
}
