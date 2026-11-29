<?php
/**
 * Hand a Join form profile to its sender once it is published (REQ-277, REQ-274, D-079, owner 2026-11-29). The verifier who
 * publishes the draft has checked it, so publishing counts as approving the sender's claim: the profile is marked claimed, a
 * Profile owner account is created for the sender's email (or the owner account that already has it is reused) and made the
 * profile's owner, and the sender gets "Your profile is approved" with a link to it and the "Set your password" email. An email
 * that belongs to a staff account gets no account: the profile keeps it as its private contact only. It runs once per
 * submission. Audited with ids only.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Trust;

use WhoIsWho\Core\Directory\Join\JoinSubmission;
use WhoIsWho\Core\Directory\State\PubState;
use WhoIsWho\Core\Directory\State\StateRepository;
use WhoIsWho\Core\Platform\Audit\AuditLogger;
use WhoIsWho\Core\Platform\Mail\Events;
use WhoIsWho\Core\Platform\Mail\Notifier;
use WhoIsWho\Core\Trust\Account\OwnerAccounts;

/**
 * Join ownership.
 */
final class JoinOwnership {

	/**
	 * Owner accounts.
	 *
	 * @var OwnerAccounts
	 */
	private OwnerAccounts $accounts;

	/**
	 * States.
	 *
	 * @var StateRepository
	 */
	private StateRepository $states;

	/**
	 * Notifier.
	 *
	 * @var Notifier
	 */
	private Notifier $notifier;

	/**
	 * Audit logger.
	 *
	 * @var AuditLogger
	 */
	private AuditLogger $audit;

	/**
	 * Constructor.
	 *
	 * @param OwnerAccounts|null   $accounts Owner accounts.
	 * @param StateRepository|null $states   States.
	 * @param Notifier|null        $notifier Notifier.
	 * @param AuditLogger|null     $audit    Audit logger.
	 */
	public function __construct( ?OwnerAccounts $accounts = null, ?StateRepository $states = null, ?Notifier $notifier = null, ?AuditLogger $audit = null ) {
		$this->audit    = $audit ?? AuditLogger::for_site();
		$this->accounts = $accounts ?? new OwnerAccounts( $this->audit );
		$this->states   = $states ?? new StateRepository();
		$this->notifier = $notifier ?? Notifier::for_site();
	}

	/**
	 * Listen for a profile going public.
	 */
	public static function register(): void {
		add_action(
			'wiw_profile_state_changed',
			static function ( $profile_id, $from, $to ): void {
				unset( $from );
				if ( PubState::is_public( (string) $to ) ) {
					( new self() )->hand_over( (int) $profile_id );
				}
			},
			10,
			3
		);
	}

	/**
	 * Make the sender of a published Join form profile its owner.
	 *
	 * @param int $profile_id Profile.
	 * @return string The new status, or an empty string when there was nothing to do.
	 */
	public function hand_over( int $profile_id ): string {
		$submission = JoinSubmission::get( $profile_id );
		$state      = $this->states->get( $profile_id );
		if ( null === $submission || JoinSubmission::PENDING !== $submission['status'] || null === $state ) {
			return '';
		}
		$permalink = (string) get_permalink( $profile_id );
		$this->notifier->send_to_record(
			Events::PROFILE_APPROVED,
			JoinSubmission::RECIPIENT_SOURCE,
			$profile_id,
			array(
				'id'      => $profile_id,
				'cta_url' => $permalink,
			)
		);
		if ( ! empty( $state['claimed'] ) ) {
			JoinSubmission::mark( $profile_id, JoinSubmission::CONTACT_ONLY );
			return JoinSubmission::CONTACT_ONLY;
		}
		try {
			$account = $this->accounts->provision( $submission['email'], $submission['name'] );
		} catch ( \DomainException $staff ) {
			unset( $staff );
			JoinSubmission::mark( $profile_id, JoinSubmission::CONTACT_ONLY );
			$this->audit->log( 'profile.join_owner', $this->subject( $profile_id ), null, array( 'owner' => false ), 'Join form email cannot hold an owner account; kept as the contact only' );
			return JoinSubmission::CONTACT_ONLY;
		}
		$this->states->update(
			$profile_id,
			array(
				'claimed'          => 1,
				'claimed_at'       => gmdate( 'Y-m-d H:i:s' ),
				'assigned_user_id' => $account['user_id'],
			)
		);
		$emailed = $this->accounts->send_set_password( $account['user_id'] );
		JoinSubmission::mark( $profile_id, JoinSubmission::OWNER, $account['user_id'] );
		$this->audit->log(
			'profile.join_owner',
			$this->subject( $profile_id ),
			array( 'assigned_user_id' => null ),
			array(
				'assigned_user_id' => $account['user_id'],
				'created'          => $account['created'],
				'emailed'          => $emailed,
			),
			'Published Join form profile handed to its sender'
		);
		return JoinSubmission::OWNER;
	}

	/**
	 * Audit subject.
	 *
	 * @param int $profile_id Profile.
	 * @return array{type: string, id: int}
	 */
	private function subject( int $profile_id ): array {
		return array(
			'type' => 'profile',
			'id'   => $profile_id,
		);
	}
}
