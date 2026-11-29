<?php
/**
 * POST /join: the public Join form (REQ-277, D-079, owner 2026-11-29). One shared link the team puts in its outreach emails. The
 * form passes its validator, the picture check, the bot challenge, the form token and the throttles; then a Draft profile is
 * created (origin join, never public) with the fields, the main industry (Unclassified when "not sure") and country, the picture
 * as its photo or logo, the sender's email and phone as the profile's private contact details, and the sender kept in
 * JoinSubmission. Possible duplicates are flagged as for Add profile. The sender gets "We have your profile", the verifiers (who
 * hold wiw_review_records) a notice. Nothing is public until a verifier publishes it; then Trust\JoinOwnership makes the sender
 * the owner. A name on the suppression list is answered like any other submission but nothing is created.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Directory\Join;

use WhoIsWho\Core\Compliance\Consent\ConsentRecorder;
use WhoIsWho\Core\Compliance\Forms\PublicSubmission;
use WhoIsWho\Core\Compliance\Suppression\Suppression;
use WhoIsWho\Core\Directory\Add\AddProfileFields;
use WhoIsWho\Core\Directory\Add\DuplicateFinder;
use WhoIsWho\Core\Directory\Contact\ContactSwitches;
use WhoIsWho\Core\Directory\Edit\ClassificationInput;
use WhoIsWho\Core\Directory\Fields\ProfileFields;
use WhoIsWho\Core\Directory\ImageMeta;
use WhoIsWho\Core\Directory\ProfileType;
use WhoIsWho\Core\Directory\PublicProfile;
use WhoIsWho\Core\Directory\State\ProvenanceRepository;
use WhoIsWho\Core\Directory\State\PubState;
use WhoIsWho\Core\Commerce\Invitations\ImageCheck;
use WhoIsWho\Core\Platform\Audit\AuditLogger;
use WhoIsWho\Core\Platform\Db\Transaction;
use WhoIsWho\Core\Platform\Forms\FormInput;
use WhoIsWho\Core\Platform\Forms\ValidationResult;
use WhoIsWho\Core\Platform\Mail\Events;
use WhoIsWho\Core\Platform\Mail\Notifier;
use WhoIsWho\Core\Review\Duplicates\Matcher;
use WhoIsWho\Core\Review\StateMachine;

/**
 * Join intake.
 */
final class JoinIntake {

	public const INVALID = 'invalid';

	/**
	 * Provenance method and confidence for what the person said about themselves (low is refused for a stored fact; a verifier checks before it is public).
	 */
	public const METHOD     = 'self';
	public const CONFIDENCE = 'medium';

	/**
	 * Form protection.
	 *
	 * @var PublicSubmission
	 */
	private PublicSubmission $protect;

	/**
	 * Notifier.
	 *
	 * @var Notifier
	 */
	private Notifier $notifier;

	/**
	 * Consent records.
	 *
	 * @var ConsentRecorder
	 */
	private ConsentRecorder $consent;

	/**
	 * Audit logger.
	 *
	 * @var AuditLogger
	 */
	private AuditLogger $audit;

	/**
	 * Constructor.
	 *
	 * @param PublicSubmission $protect  Bot challenge, token and throttles.
	 * @param Notifier         $notifier Notifier.
	 * @param ConsentRecorder  $consent  Consent records.
	 * @param AuditLogger|null $audit    Audit logger.
	 */
	public function __construct( PublicSubmission $protect, Notifier $notifier, ConsentRecorder $consent, ?AuditLogger $audit = null ) {
		$this->protect  = $protect;
		$this->notifier = $notifier;
		$this->consent  = $consent;
		$this->audit    = $audit ?? AuditLogger::for_site();
	}

	/**
	 * Handle a submission.
	 *
	 * @param FormInput                                                         $input Submitted fields (with the token and challenge answer).
	 * @param string                                                            $ip    Visitor IP.
	 * @param array{name: string, tmp_name: string, size: int, error: int}|null $image The photo or logo, when one was sent.
	 * @return array{status: string, message: string, errors: array<string, string>, reference: string, profile_id?: int}
	 */
	public function submit( FormInput $input, string $ip, ?array $image = null ): array {
		$result = ( new JoinValidator() )->validate( $input );
		$errors = $result->errors();
		if ( null !== $image && UPLOAD_ERR_NO_FILE !== $image['error'] ) {
			$problem = ImageCheck::check( $image );
			if ( null !== $problem ) {
				$errors['image'] = $problem;
			}
		} else {
			$image = null;
		}
		if ( array() !== $errors ) {
			return $this->invalid( new ValidationResult( $result->values(), $errors ) );
		}
		$values = $result->values();
		$answer = $this->protect->handle(
			'join',
			$input,
			$ip,
			$values['email'],
			fn (): int => $this->create( $values, $image )
		);
		$out    = array(
			'status'    => $answer['status'],
			'message'   => PublicSubmission::RECEIVED === $answer['status'] ? 'Thank you. Your profile has been sent to our team.' : $answer['message'],
			'errors'    => array(),
			'reference' => '',
		);
		if ( PublicSubmission::RECEIVED === $answer['status'] && is_int( $answer['item'] ) && $answer['item'] > 0 ) {
			$out['profile_id'] = $answer['item'];
		}
		return $out;
	}

	/**
	 * Create the draft profile and queue the emails.
	 *
	 * @param array<string, string>                                             $values Validated values.
	 * @param array{name: string, tmp_name: string, size: int, error: int}|null $image  Checked picture.
	 * @return int The profile id, or 0 when nothing was created (a suppressed name).
	 */
	private function create( array $values, ?array $image ): int {
		$type = JoinValidator::entity_type( $values );
		if ( null !== ( new Suppression( $this->audit ) )->match( $values['name'], $type, array() ) ) {
			$this->audit->log(
				'profile.join_suppressed',
				array(
					'type' => 'join_form',
					'id'   => 0,
				),
				null,
				array( 'entity_type' => $type ),
				'Join form name is on the suppression list; nothing created'
			);
			return 0;
		}
		$matches = array_map( static fn ( array $row ): int => (int) $row['id'], ( new DuplicateFinder() )->find( $values['name'], $type ) );
		$id      = (int) Transaction::run( fn (): int => $this->write( $type, $values, $matches ) );
		if ( null !== $image ) {
			$this->attach_image( $id, $type, $image );
		}
		( new Matcher() )->scan( $id );
		$this->consent->grant( $values['email'], ConsentRecorder::JOIN, 'join form' );
		$this->notifier->send_to_record( Events::PROFILE_RECEIVED, JoinSubmission::RECIPIENT_SOURCE, $id, array( 'id' => $id ) );
		$this->notifier->send(
			Events::JOIN_RECEIVED,
			'',
			array(
				'id'      => $id,
				'details' => array(
					'Kind'                => in_array( $type, AddProfileFields::PERSON_TYPES, true ) ? 'Person' : 'Organisation',
					'Possible duplicates' => (string) count( $matches ),
				),
			)
		);
		return $id;
	}

	/**
	 * Write the profile inside the transaction.
	 *
	 * @param string                $type    Entity type.
	 * @param array<string, string> $values  Validated values.
	 * @param int[]                 $matches Possible duplicates.
	 * @throws \RuntimeException When the post cannot be created.
	 */
	private function write( string $type, array $values, array $matches ): int {
		$post = wp_insert_post(
			array(
				'post_type'   => ProfileType::POST_TYPE,
				'post_title'  => wp_slash( $values['name'] ),
				'post_status' => ProfileType::STATUS_HIDDEN,
			),
			true
		);
		if ( is_wp_error( $post ) || (int) $post < 1 ) {
			throw new \RuntimeException( 'The profile could not be created.' );
		}
		$id = (int) $post;
		( new StateMachine( null, $this->audit ) )->enter(
			$id,
			PubState::IMPORTED_NOT_PUBLIC,
			array(
				'entity_type' => $type,
				'origin'      => JoinSubmission::ORIGIN,
				'source'      => JoinSubmission::ORIGIN,
			),
			'Sent through the Join form'
		);
		$person = in_array( $type, AddProfileFields::PERSON_TYPES, true );
		$fields = array(
			'bio'         => $values['bio'],
			'achievement' => $values['achievement'],
		);
		if ( $person ) {
			$fields['current_title']    = $values['current_title'];
			$fields['official_website'] = $values['website'];
		} else {
			$fields['year_founded'] = $values['year_founded'];
			$fields['website']      = $values['website'];
		}
		$stored = $this->store_fields( $id, $type, $fields );
		$this->classify( $id, $type, $values );
		( new ContactSwitches( $this->audit ) )->set_from_join( $id, $values['email'], $values['phone'] );
		JoinSubmission::save(
			$id,
			array(
				'name'         => $values['your_name'],
				'email'        => $values['email'],
				'phone'        => $values['phone'],
				'relationship' => $values['relationship'],
				'role'         => $values['role'],
				'city'         => $values['city'],
				'submitted_at' => gmdate( 'Y-m-d H:i:s' ),
				'matches'      => $matches,
				'status'       => JoinSubmission::PENDING,
			)
		);
		$this->audit->log(
			'profile.join_submit',
			array(
				'type' => 'profile',
				'id'   => $id,
			),
			null,
			array(
				'entity_type' => $type,
				'origin'      => JoinSubmission::ORIGIN,
				'fields'      => $stored,
				'duplicates'  => count( $matches ),
			),
			'Sent through the Join form'
		);
		return $id;
	}

	/**
	 * Store the filled fields the type allows, each with a provenance row "given by the person".
	 *
	 * @param int                   $id     Profile.
	 * @param string                $type   Entity type.
	 * @param array<string, string> $fields Field => value.
	 * @return string[] Keys stored.
	 */
	private function store_fields( int $id, string $type, array $fields ): array {
		$store = new ProfileFields();
		$prov  = new ProvenanceRepository();
		$form  = new AddProfileFields();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$keys  = array( 'name' );
		$prov->record( $id, $this->provenance( 'name', $now ) );
		foreach ( $fields as $key => $value ) {
			if ( '' === $value || ! $form->is_listed( $type, $key ) ) {
				continue;
			}
			$store->set( $id, $key, $value );
			$prov->record( $id, $this->provenance( $key, $now ) );
			$keys[] = $key;
		}
		return $keys;
	}

	/**
	 * One provenance entry: the source is the Join page itself.
	 *
	 * @param string $field Field.
	 * @param string $now   Time.
	 * @return array<string, string>
	 */
	private function provenance( string $field, string $now ): array {
		return array(
			'field'        => $field,
			'source_url'   => home_url( '/join/' ),
			'retrieved_at' => $now,
			'confidence'   => self::CONFIDENCE,
			'method'       => self::METHOD,
		);
	}

	/**
	 * The main industry (Unclassified for "not sure") and the country.
	 *
	 * @param int                   $id     Profile.
	 * @param string                $type   Entity type.
	 * @param array<string, string> $values Validated values.
	 */
	private function classify( int $id, string $type, array $values ): void {
		$industry = JoinValidator::UNSURE === $values['industry'] ? ClassificationInput::unclassified_id() : (int) $values['industry'];
		$input    = new ClassificationInput();
		$input->assign(
			$id,
			$type,
			$input->normalise(
				array(
					'primary_industry' => $industry,
					'country'          => (int) $values['country'],
				),
				$type
			)
		);
	}

	/**
	 * Keep the checked picture in the media library as the profile's photo or logo. It was supplied by the profile, so it has
	 * no open licence and no credit line.
	 *
	 * @param int                                                          $id    Profile.
	 * @param string                                                       $type  Entity type.
	 * @param array{name: string, tmp_name: string, size: int, error: int} $image Picture.
	 */
	private function attach_image( int $id, string $type, array $image ): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$attachment = media_handle_sideload(
			array(
				'name'     => $image['name'],
				'tmp_name' => $image['tmp_name'],
			),
			$id
		);
		if ( ! is_int( $attachment ) ) {
			return;
		}
		ImageMeta::save( $attachment, array( 'kind' => in_array( $type, AddProfileFields::PERSON_TYPES, true ) ? 'photo' : 'logo' ) );
		update_post_meta( $id, PublicProfile::IMAGE_META, (string) $attachment );
	}

	/**
	 * A reply for a form that did not pass.
	 *
	 * @param ValidationResult $result Result.
	 * @return array{status: string, message: string, errors: array<string, string>, reference: string}
	 */
	private function invalid( ValidationResult $result ): array {
		return array(
			'status'    => self::INVALID,
			'message'   => 'Please check the highlighted fields.',
			'errors'    => $result->errors(),
			'reference' => '',
		);
	}
}
