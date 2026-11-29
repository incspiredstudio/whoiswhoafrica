<?php
/**
 * The public Join form (REQ-277, D-079): a submission becomes a private draft with the sender kept apart and their contact details
 * private; verifiers are told; publishing hands the profile to the sender as its owner; declining rejects it and tells them why.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Tests\Integration\Directory;

use WhoIsWho\Core\Compliance\Consent\ConsentRecorder;
use WhoIsWho\Core\Compliance\Forms\PublicSubmission;
use WhoIsWho\Core\Compliance\Forms\TurnstileChallenge;
use WhoIsWho\Core\Directory\Admin\JoinPanel;
use WhoIsWho\Core\Directory\Contact\ContactSwitches;
use WhoIsWho\Core\Directory\Join\JoinIntake;
use WhoIsWho\Core\Directory\Join\JoinSubmission;
use WhoIsWho\Core\Directory\ProfileType;
use WhoIsWho\Core\Directory\State\ProvenanceRepository;
use WhoIsWho\Core\Directory\State\PubState;
use WhoIsWho\Core\Directory\State\StateRepository;
use WhoIsWho\Core\Directory\Taxonomies;
use WhoIsWho\Core\Platform\Capabilities\CapabilityCatalogue;
use WhoIsWho\Core\Platform\Capabilities\RoleSync;
use WhoIsWho\Core\Platform\Forms\FormGate;
use WhoIsWho\Core\Platform\Forms\FormInput;
use WhoIsWho\Core\Platform\Forms\FormToken;
use WhoIsWho\Core\Platform\Forms\NullChallenge;
use WhoIsWho\Core\Platform\Forms\RateLimiter;
use WhoIsWho\Core\Platform\Jobs\JobRunner;
use WhoIsWho\Core\Platform\Mail\EmailLogStore;
use WhoIsWho\Core\Platform\Mail\Notifier;
use WhoIsWho\Core\Platform\Links\SignedLinks;
use WhoIsWho\Core\Platform\Migrations\Runner;
use WhoIsWho\Core\Review\ReviewService;
use WhoIsWho\Core\Trust\Account\OwnerRole;
use WhoIsWho\Core\Trust\JoinOwnership;
use WhoIsWho\Core\Trust\ProfileManager;
use WhoIsWho\Tests\Support\MemoryQueue;
use WhoIsWho\Tests\Support\MemoryStore;
use WhoIsWho\Tests\TestCase;

final class JoinFormTest extends TestCase {

	/**
	 * Messages sent: to, subject, text.
	 *
	 * @var array<int, array<string, string>>
	 */
	private array $sent = array();

	/**
	 * Staff addresses asked for, by audience.
	 *
	 * @var string[]
	 */
	private array $audiences = array();

	private int $now = 1800000000;

	private JobRunner $runner;

	private int $country = 0;

	private int $industry = 0;

	/**
	 * Terms to remove.
	 *
	 * @var array<int, array{0: int, 1: string}>
	 */
	private array $terms = array();

	/**
	 * Profiles made by the form, removed with their state and provenance rows (those tables are outside the test transaction).
	 *
	 * @var int[]
	 */
	private array $posts = array();

	protected function setUp(): void {
		parent::setUp();
		$this->requireWordPress();
		( new Runner( dirname( __DIR__, 3 ) . '/wp-content/plugins/whoiswho-core/migrations', false, false ) )->run();
		if ( ! post_type_exists( ProfileType::POST_TYPE ) ) {
			( new ProfileType() )->register();
		}
		if ( ! taxonomy_exists( Taxonomies::PLACE ) ) {
			( new Taxonomies() )->register();
		}
		delete_option( RoleSync::OPTION_SYNCED );
		( new RoleSync( new CapabilityCatalogue() ) )->sync();
		wp_set_current_user( 0 );
		$this->sent      = array();
		$this->audiences = array();
		$this->country   = $this->term( 'Joinland ' . wp_generate_password( 6, false ), Taxonomies::PLACE, Taxonomies::KIND_COUNTRY );
		$sector          = $this->term( 'Join sector ' . wp_generate_password( 6, false ), Taxonomies::INDUSTRY );
		$this->industry  = $this->term( 'Join industry ' . wp_generate_password( 6, false ), Taxonomies::INDUSTRY, '', $sector );
		JoinSubmission::register();
	}

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->posts as $id ) {
			wp_delete_post( $id, true );
			$wpdb->delete( StateRepository::table(), array( 'profile_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( ProvenanceRepository::table(), array( 'profile_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$this->posts = array();
		foreach ( array_reverse( $this->terms ) as list( $term, $taxonomy ) ) {
			wp_delete_term( $term, $taxonomy );
		}
		$this->terms = array();
		remove_all_filters( 'wiw_mail_recipient_resolvers' );
		remove_all_filters( 'wiw_mail_name_resolvers' );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	private function term( string $name, string $taxonomy, string $kind = '', int $parent_id = 0 ): int {
		$made = wp_insert_term( $name, $taxonomy, array( 'parent' => $parent_id ) );
		$this->assertIsArray( $made );
		$id = (int) $made['term_id'];
		if ( '' !== $kind ) {
			update_term_meta( $id, Taxonomies::META_KIND, $kind );
		}
		$this->terms[] = array( $id, $taxonomy );
		return $id;
	}

	private function notifier(): Notifier {
		$queue         = new MemoryQueue();
		$options       = new \ArrayObject();
		$runner        = new JobRunner(
			$queue,
			fn (): int => $this->now,
			array(
				'get' => static fn ( string $key, $fallback ) => $options[ $key ] ?? $fallback,
				'set' => static function ( string $key, $value ) use ( $options ): void {
					$options[ $key ] = $value;
				},
			)
		);
		$queue->runner = $runner;
		$this->runner  = $runner;
		$log           = new class() implements EmailLogStore {
			/**
			 * Ignore.
			 *
			 * @param string $message_id    Id.
			 * @param string $event         Event.
			 * @param string $recipient_ref Ref.
			 * @param string $type          Type.
			 * @param string $result        Result.
			 */
			public function add( string $message_id, string $event, string $recipient_ref, string $type, string $result ): void {
				unset( $message_id, $event, $recipient_ref, $type, $result );
			}
		};
		return new Notifier(
			$runner,
			$log,
			function ( string $audience ): array {
				$this->audiences[] = $audience;
				return array( 'verifier@example.invalid' );
			},
			function ( string $to, string $subject, string $text, string $html ): bool {
				unset( $html );
				$this->sent[] = compact( 'to', 'subject', 'text' );
				return true;
			},
			'hash-key',
			SignedLinks::for_site()
		);
	}

	private function intake(): JoinIntake {
		$clock   = fn (): int => $this->now;
		$limiter = new RateLimiter(
			new MemoryStore(),
			'secret',
			array(
				'default' => array(
					'ip'      => array( 50, 600 ),
					'subject' => array( 50, 600 ),
				),
			),
			$clock
		);
		$protect = new PublicSubmission( new TurnstileChallenge( static fn ( string $response ): bool => 'good' === $response ), new FormGate( new FormToken( 'secret', $clock ), $limiter ) );
		return new JoinIntake( $protect, $this->notifier(), new ConsentRecorder() );
	}

	/**
	 * Submit and keep the new profile for clean-up.
	 *
	 * @param array<string, string> $fields Fields.
	 * @return array<string, mixed>
	 */
	private function send( array $fields ): array {
		$answer = $this->intake()->submit( new FormInput( $fields ), '203.0.113.5' );
		if ( isset( $answer['profile_id'] ) ) {
			$this->posts[] = (int) $answer['profile_id'];
		}
		return $answer;
	}

	/**
	 * A complete organisation submission with a fresh token.
	 *
	 * @param array<string, string> $over Overrides.
	 * @return array<string, string>
	 */
	private function fields( array $over = array() ): array {
		$token      = ( new FormToken( 'secret', fn (): int => $this->now ) )->issue( 'join' );
		$this->now += 10;
		return array_merge(
			array(
				NullChallenge::TOKEN_FIELD         => $token,
				TurnstileChallenge::RESPONSE_FIELD => 'good',
				'kind'                             => 'organisation',
				'org_kind'                         => 'business',
				'name'                             => 'Joinco Holdings ' . wp_generate_password( 5, false ),
				'year_founded'                     => '1998',
				'industry'                         => (string) $this->industry,
				'country'                          => (string) $this->country,
				'city'                             => 'Lagos',
				'website'                          => 'https://joinco.example',
				'bio'                              => 'Joinco Holdings builds and runs logistics hubs across West Africa, with depots in four countries and a staff of about two thousand.',
				'achievement'                      => 'First bonded warehouse in the region to run fully on solar power.',
				'your_name'                        => 'Ada Sender',
				'email'                            => 'ada.' . wp_generate_password( 6, false, false ) . '@example.invalid',
				'phone'                            => '+234 803 000 0000',
				'relationship'                     => 'self',
				'role'                             => 'Head of Communications',
				'accurate'                         => '1',
				'consent'                          => '1',
			),
			$over
		);
	}

	public function test_REQ_277_a_submission_becomes_a_private_draft_with_the_sender_kept_apart(): void {
		$fields = $this->fields();
		$answer = $this->send( $fields );
		$this->assertSame( PublicSubmission::RECEIVED, $answer['status'] );
		$id = (int) ( $answer['profile_id'] ?? 0 );
		$this->assertGreaterThan( 0, $id );

		$state = ( new StateRepository() )->get( $id );
		$this->assertSame( PubState::IMPORTED_NOT_PUBLIC, $state['pub_state'], 'a draft: nothing public until a verifier publishes it' );
		$this->assertSame( 'join', $state['origin'] );
		$this->assertSame( 'organisation', $state['entity_type'] );
		$this->assertSame( ProfileType::STATUS_HIDDEN, get_post_status( $id ) );
		$this->assertSame( $fields['name'], get_the_title( $id ) );
		$this->assertSame( '1998', (string) get_post_meta( $id, 'wiw_year_founded', true ) );
		$this->assertSame( $fields['website'], (string) get_post_meta( $id, 'wiw_website', true ) );
		$this->assertContains( $this->industry, wp_get_object_terms( $id, Taxonomies::INDUSTRY, array( 'fields' => 'ids' ) ) );
		$this->assertContains( $this->country, wp_get_object_terms( $id, Taxonomies::PLACE, array( 'fields' => 'ids' ) ) );

		$contact = ( new ContactSwitches() )->all( $id );
		$this->assertSame( $fields['email'], $contact['email']['value'] );
		$this->assertFalse( $contact['email']['public'], 'the sender\'s email stays private' );
		$this->assertSame( '+234 803 000 0000', $contact['phone']['value'] );

		$sub = JoinSubmission::get( $id );
		$this->assertNotNull( $sub );
		$this->assertSame( 'Ada Sender', $sub['name'] );
		$this->assertSame( 'Lagos', $sub['city'] );
		$this->assertSame( JoinSubmission::PENDING, $sub['status'] );

		$methods = array_unique( array_column( ( new ProvenanceRepository() )->for_profile( $id ), 'method' ) );
		$this->assertSame( array( JoinIntake::METHOD ), array_values( $methods ), 'every fact is recorded as given by the person' );

		$this->runner->run_due( 60 );
		$this->assertContains( 'capability:wiw_review_records', $this->audiences, 'the verifiers are told' );
		$to = array_column( $this->sent, 'to' );
		$this->assertContains( $fields['email'], $to, 'the sender gets "We have your profile"' );
		$this->assertContains( 'verifier@example.invalid', $to );
	}

	public function test_REQ_277_the_form_refuses_bad_lists_short_bios_and_personal_details(): void {
		$answer = $this->send(
			$this->fields(
				array(
					'industry' => '999999999',
					'country'  => (string) $this->industry,
					'bio'      => 'Too short.',
					'website'  => 'joinco.example',
					'kind'     => 'robot',
				)
			)
		);
		$this->assertSame( JoinIntake::INVALID, $answer['status'] );
		foreach ( array( 'industry', 'country', 'bio', 'website', 'kind' ) as $field ) {
			$this->assertArrayHasKey( $field, $answer['errors'], $field );
		}
		$scan = $this->send( $this->fields( array( 'bio' => str_repeat( 'We build logistics hubs across West Africa. ', 3 ) . 'Call me on +234 803 123 4567 any time.' ) ) );
		$this->assertSame( 'remove_personal_text', $scan['errors']['bio'] ?? '' );
		$this->assertArrayNotHasKey( 'profile_id', $scan );
	}

	public function test_REQ_277_not_sure_goes_to_unclassified_and_a_person_gets_a_person_type(): void {
		$answer = $this->send(
			$this->fields(
				array(
					'kind'          => 'person',
					'entrepreneur'  => '1',
					'name'          => 'Bola Founder ' . wp_generate_password( 5, false ),
					'current_title' => 'Founder',
					'industry'      => 'unsure',
				)
			)
		);
		$id     = (int) ( $answer['profile_id'] ?? 0 );
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( 'entrepreneur', ( new StateRepository() )->get( $id )['entity_type'] );
		$this->assertSame( 'Founder', (string) get_post_meta( $id, 'wiw_current_title', true ) );
		$this->assertSame( 'https://joinco.example', (string) get_post_meta( $id, 'wiw_official_website', true ) );
		$this->assertSame( '', (string) get_post_meta( $id, 'wiw_year_founded', true ), 'organisation fields are not kept for a person' );
		$slugs = wp_get_object_terms( $id, Taxonomies::INDUSTRY, array( 'fields' => 'slugs' ) );
		$this->assertContains( 'unclassified', $slugs );
	}

	public function test_REQ_277_publishing_makes_the_sender_the_owner(): void {
		$fields = $this->fields();
		$id     = (int) ( $this->send( $fields )['profile_id'] ?? 0 );
		$this->assertGreaterThan( 0, $id );
		JoinOwnership::register();
		$verifier = (int) wp_insert_user(
			array(
				'user_login' => 'join_rev_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password( 20 ),
				'user_email' => 'join_rev_' . wp_generate_password( 6, false ) . '@example.invalid',
				'role'       => 'wiw_reviewer',
			)
		);
		wp_set_current_user( $verifier );
		( new ReviewService() )->publish( $id, $verifier );

		$state = ( new StateRepository() )->get( $id );
		$this->assertSame( PubState::PUBLISHED_REVIEWED, $state['pub_state'] );
		$this->assertSame( 1, (int) $state['claimed'] );
		$owner = ( new ProfileManager() )->assigned( $id );
		$this->assertNotNull( $owner );
		$user = get_userdata( (int) $owner );
		$this->assertSame( $fields['email'], $user->user_email );
		$this->assertTrue( OwnerRole::is_owner_only( (int) $owner ) );
		$this->assertSame( JoinSubmission::OWNER, JoinSubmission::get( $id )['status'] );
		$this->assertSame( '', ( new JoinOwnership() )->hand_over( $id ), 'it runs once' );

		remove_all_actions( 'wiw_profile_state_changed' );
		wp_delete_user( (int) $owner );
		wp_delete_user( $verifier );
	}

	public function test_REQ_277_declining_needs_a_reason_rejects_the_draft_and_the_panel_shows_the_sender(): void {
		$id       = (int) ( $this->send( $this->fields() )['profile_id'] ?? 0 );
		$verifier = (int) wp_insert_user(
			array(
				'user_login' => 'join_dec_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password( 20 ),
				'user_email' => 'join_dec_' . wp_generate_password( 6, false ) . '@example.invalid',
				'role'       => 'wiw_reviewer',
			)
		);
		wp_set_current_user( $verifier );
		$panel = JoinPanel::html( $id, ( new StateRepository() )->get( $id ) );
		$this->assertStringContainsString( 'Sent through the Join form', $panel );
		$this->assertStringContainsString( 'Ada Sender', $panel );
		$this->assertStringContainsString( 'Publish and make them the owner', $panel );
		$this->assertStringContainsString( JoinPanel::DECLINE, $panel );

		$this->assertSame( 'no_reason', JoinPanel::decline( $id, '  ', $verifier ) );
		$this->assertSame( 'declined', JoinPanel::decline( $id, 'We could not confirm these details.', $verifier ) );
		$this->assertSame( PubState::REJECTED, ( new StateRepository() )->get( $id )['pub_state'] );
		$this->assertSame( JoinSubmission::DECLINED, JoinSubmission::get( $id )['status'] );
		$this->assertSame( 'refused', JoinPanel::decline( $id, 'Again.', $verifier ), 'once only' );
		$this->assertSame(
			'',
			JoinPanel::html(
				(int) wp_insert_post(
					array(
						'post_title'  => 'Not joined',
						'post_status' => 'draft',
					)
				),
				array()
			),
			'no panel for other profiles'
		);

		wp_delete_user( $verifier );
	}
}
