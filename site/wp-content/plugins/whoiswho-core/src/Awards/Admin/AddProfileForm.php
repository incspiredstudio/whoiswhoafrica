<?php
/**
 * The "Add to nominations" screen under Awards (REQ-267, REQ-268), opened from the Nominations screen's "Add to nominations"
 * button. Staff find an existing profile with a
 * type-ahead search (an accessible combobox: arrow keys, Enter, Escape, and a live region that says how many profiles match;
 * nominations.js asks ProfileSearch over admin AJAX, so nothing reloads), then pick a current category from a select grouped by
 * award group, and may add a short note and a staff-only Contact email. The picked profile shows as a small card (thumbnail,
 * name, type, country, review state) with "Change". Inline messages say when the profile is not reviewed yet (it can be
 * nominated but cannot go Live until a reviewer approves it) and when it is already nominated in the chosen category. There is
 * no free-text nominee name.
 *
 * Without scripts the search box still works: it submits a small GET form, and the matches come back as a list to choose from
 * (one match is picked at once, which is also how the "Create profile" shortcut comes back with the new profile).
 *
 * The one action is guarded by the wiw_manage_awards capability and a nonce, runs the one validator, and calls
 * NominationService::add_profile, which checks the capability again, refuses a second nomination of the same profile in the same
 * category, links the profile and starts the nomination Nominated and Not live, recording the staff member who added it. After
 * saving, the Nominations list opens with the new row highlighted; a refusal comes back to this screen with its reason. The Contact email is stored on the nomination and never shown again here: not
 * in the list, not in the result message. A staff member with wiw_add_profile also gets a "Create profile" shortcut to the Add
 * profile screen for a nominee who is not in the directory yet.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Awards\Admin;

use WhoIsWho\Core\Awards\NominationsScreen;
use WhoIsWho\Core\Awards\NominationsSwitch;
use WhoIsWho\Core\Awards\NominationService;
use WhoIsWho\Core\Directory\Admin\AddProfileScreen;
use WhoIsWho\Core\Platform\Admin\ActionGuard;
use WhoIsWho\Core\Platform\Admin\Request;
use WhoIsWho\Core\Platform\Admin\ScreenRegistry;
use WhoIsWho\Core\Platform\Admin\Ui\Form;
use WhoIsWho\Core\Platform\Forms\FormInput;

/**
 * Add profile form.
 */
final class AddProfileForm {

	public const ACTION = 'wiw_nomination_add_profile';
	public const CAP    = 'wiw_manage_awards';
	public const SCREEN = 'wiw-nomination-add';

	/**
	 * The search box's own GET form (it lives outside the add form; the box is tied to it by the form attribute).
	 */
	public const SEARCH_FORM = 'wiw-profile-q-form';

	/**
	 * Nomination service.
	 *
	 * @var NominationService
	 */
	private NominationService $service;

	/**
	 * Picker.
	 *
	 * @var ProfilePicker
	 */
	private ProfilePicker $picker;

	/**
	 * The nomination the last handle() created, or 0.
	 *
	 * @var int
	 */
	private int $created = 0;

	/**
	 * Constructor.
	 *
	 * @param NominationService  $service Nomination service.
	 * @param ProfilePicker|null $picker  Profile picker.
	 */
	public function __construct( NominationService $service, ?ProfilePicker $picker = null ) {
		$this->service = $service;
		$this->picker  = $picker ?? new ProfilePicker();
	}

	/**
	 * Register the guarded action, in the admin only.
	 */
	public static function hooks(): void {
		add_action(
			'init',
			static function (): void {
				if ( ! is_admin() ) {
					return;
				}
				ActionGuard::register(
					self::ACTION,
					self::CAP,
					static function ( Request $request ): void {
						$form   = new self( NominationService::for_site() );
						$notice = $form->handle( $request );
						$args   = array(
							'page'       => $form->created() > 0 ? NominationsSwitch::SCREEN : self::SCREEN,
							'wiw_notice' => rawurlencode( $notice ),
						);
						if ( $form->created() > 0 ) {
							$args['highlight'] = $form->created();
						}
						wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) . ( $form->created() > 0 ? '#wiw-nomination-' . $form->created() : '' ) );
						exit;
					}
				);
			},
			1
		);
	}

	/**
	 * Register the screen under Awards (called by NominationsSwitch right after the Nominations screen, so it follows it in the
	 * menu).
	 *
	 * @param ScreenRegistry $registry Registry.
	 */
	public static function register_screen( ScreenRegistry $registry ): void {
		$registry->register(
			self::SCREEN,
			__( 'Add to nominations', 'whoiswho' ),
			self::CAP,
			static function (): void {
				if ( ! current_user_can( self::CAP ) ) {
					wp_die( esc_html__( 'You are not allowed to see this page.', 'whoiswho' ), '', array( 'response' => 403 ) );
				}
				$request = Request::from_globals();
				echo ( new self( NominationService::for_site() ) )->screen_html( $request->string( 'profile_q' ), $request->string( 'wiw_notice' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped while the markup is built.
			},
			false,
			'awards'
		);
	}

	/**
	 * The address of the screen.
	 *
	 * @param string $query Search text to fill in.
	 */
	public static function url( string $query = '' ): string {
		$args = array( 'page' => self::SCREEN );
		if ( '' !== $query ) {
			$args['profile_q'] = rawurlencode( $query );
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * The whole screen: the title, a link back to the list, the notice and the form.
	 *
	 * @param string $query  Search text.
	 * @param string $notice Message to show after an action.
	 */
	public function screen_html( string $query = '', string $notice = '' ): string {
		$out  = '<div class="wrap wiw-staff wiw-awards-nominations wiw-awards-add-screen"><h1 class="wp-heading-inline">' . esc_html__( 'Add to nominations', 'whoiswho' ) . '</h1>';
		$out .= ' <a class="page-title-action" href="' . esc_url( add_query_arg( 'page', NominationsSwitch::SCREEN, admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Back to Nominations', 'whoiswho' ) . '</a><hr class="wp-header-end" />';
		if ( '' !== $notice ) {
			$out .= '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		return $out . $this->html( $query ) . '</div>';
	}

	/**
	 * The nomination the last handle() created, or 0.
	 */
	public function created(): int {
		return $this->created;
	}

	/**
	 * Run the form (capability and nonce already checked by ActionGuard; the service checks the capability again).
	 *
	 * @param Request $request Request.
	 * @return string Message for the person.
	 */
	public function handle( Request $request ): string {
		$this->created = 0;
		$input         = new FormInput(
			array(
				'profile_id'    => $request->string( 'profile_id' ),
				'category_id'   => $request->string( 'category_id' ),
				'note'          => $request->string( 'note' ),
				'contact_email' => $request->string( 'contact_email' ),
			)
		);
		$result        = ( new AddProfileValidator() )->validate( $input );
		if ( ! $result->is_valid() ) {
			return 'Choose a profile and an award category, and check the Contact email.';
		}
		try {
			$this->created = $this->service->add_profile( (int) $result->value( 'profile_id' ), (int) $result->value( 'category_id' ), $result->value( 'note' ), $result->value( 'contact_email' ) );
		} catch ( \DomainException $refusal ) {
			return $refusal->getMessage();
		} catch ( \RuntimeException $failure ) {
			return $failure->getMessage();
		}
		return 'The profile was added to the nominations. It is Nominated and Not live.';
	}

	/**
	 * The form markup.
	 *
	 * @param string $query Search text from the address (a search without scripts, or the Create profile shortcut coming back).
	 */
	public function html( string $query = '' ): string {
		$query  = trim( $query );
		$found  = '' === $query ? array() : $this->picker->search( $query, ProfilePicker::SUGGEST_LIMIT );
		$picked = 1 === count( $found ) ? ProfilePicker::card( $found[0] ) : null;

		// The search box's own GET form: empty here, the box below is tied to it.
		$out = '<form id="' . esc_attr( self::SEARCH_FORM ) . '" method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="wiw-control-form"><input type="hidden" name="page" value="' . esc_attr( self::SCREEN ) . '" /></form>';

		$hidden = '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( ActionGuard::nonce_for( self::ACTION ) ) . '" />';
		$out   .= Form::open(
			$hidden,
			array(
				'class' => 'wiw-awards-add',
				'attrs' => array( 'data-wiw-add-nominee' => '1' ),
			)
		);
		$out   .= $this->search_field( $query, count( $found ) );
		$out   .= $this->picked_html( $picked );
		if ( count( $found ) > 1 ) {
			$out .= $this->choices_html( $found );
		} else {
			$out .= '<input type="hidden" name="profile_id" value="' . esc_attr( null === $picked ? '' : (string) $picked['id'] ) . '" data-wiw-profile-id="1" />';
		}
		$none    = '' !== $query && array() === $found;
		$out    .= '<p class="wiw-awards-inline-msg" data-wiw-none="1"' . ( $none ? '' : ' hidden="hidden"' ) . '>' . esc_html__( 'No existing profile matches. Only existing profiles can be nominated.', 'whoiswho' ) . '</p>';
		$out    .= $this->create_link( $query, $none );
		$out    .= Form::select(
			'category_id',
			__( 'Award category', 'whoiswho' ),
			NominationsScreen::category_options( null, '', false ),
			'',
			array(
				'id'          => 'wiw-f-nominee-category',
				'placeholder' => __( 'Choose an award category', 'whoiswho' ),
				'required'    => true,
				'attrs'       => array( 'data-wiw-category' => '1' ),
			)
		);
		$out    .= '<p class="wiw-awards-inline-msg wiw-awards-inline-msg--warn" data-wiw-duplicate="1" role="status" hidden="hidden">' . esc_html__( 'Already nominated in this category.', 'whoiswho' ) . '</p>';
		$out    .= Form::textarea(
			'note',
			__( 'Note (optional, staff only)', 'whoiswho' ),
			'',
			array(
				'rows'      => 3,
				'maxlength' => 1000,
				'counter'   => true,
			)
		);
		$contact = null === $picked ? array(
			'email'  => '',
			'source' => '',
		) : ( new NomineeContact() )->for_profile( (int) $picked['id'] );
		$note    = NomineeContact::note( $contact['source'] );
		$out    .= Form::email(
			'contact_email',
			__( 'Contact email (optional, staff only, never shown publicly)', 'whoiswho' ),
			$contact['email'],
			array(
				'attrs' => array(
					'maxlength'        => '254',
					'data-wiw-contact' => '' === $contact['email'] ? '1' : 'auto',
				),
				'help'  => __( 'Where the nomination and winner emails go. Filled in from the profile when it has a claimed owner or a contact email.', 'whoiswho' ),
			)
		);
		$out    .= '<p class="wiw-awards-inline-msg" data-wiw-contact-note="1"' . ( '' === $note ? ' hidden="hidden"' : '' ) . '>' . esc_html( $note ) . '</p>';
		$out    .= Form::actions( '<button type="submit" class="button button-primary">' . esc_html__( 'Add to nominations', 'whoiswho' ) . '</button>' );
		return $this->card( $out . '</form>' );
	}

	/**
	 * The search box: a combobox with its listbox and live region. Its settings for nominations.js travel in data attributes.
	 *
	 * @param string $query Search text.
	 * @param int    $found Number of server-side matches.
	 */
	private function search_field( string $query, int $found ): string {
		$data  = array(
			'data-ajax-url'      => admin_url( 'admin-ajax.php' ),
			'data-search-action' => ProfileSearch::SEARCH_ACTION,
			'data-search-nonce'  => ActionGuard::nonce_for( ProfileSearch::SEARCH_ACTION ),
			'data-check-action'  => ProfileSearch::CHECK_ACTION,
			'data-check-nonce'   => ActionGuard::nonce_for( ProfileSearch::CHECK_ACTION ),
			'data-not-reviewed'  => ProfilePicker::not_reviewed_label(),
			'data-msg-none'      => __( 'No profile found.', 'whoiswho' ),
			'data-msg-one'       => __( '1 profile found. Use the up and down arrows to choose.', 'whoiswho' ),
			/* translators: %d: number of profiles. */
			'data-msg-many'      => __( '%d profiles found. Use the up and down arrows to choose.', 'whoiswho' ),
			'data-msg-short'     => __( 'Type at least two letters.', 'whoiswho' ),
			'data-msg-searching' => __( 'Searching…', 'whoiswho' ),
			'data-msg-error'     => __( 'The search did not answer. Try again.', 'whoiswho' ),
			/* translators: %s: profile name. */
			'data-msg-picked'    => __( '%s chosen.', 'whoiswho' ),
		);
		$attrs = '';
		foreach ( $data as $name => $value ) {
			$attrs .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		$status = '';
		if ( '' !== $query ) {
			/* translators: %d: number of profiles. */
			$status = 0 === $found ? __( 'No profile found.', 'whoiswho' ) : sprintf( _n( '%d profile found.', '%d profiles found.', $found, 'whoiswho' ), $found );
		}
		$out  = '<div class="wiw-field wiw-awards-picker" data-wiw-picker="1"' . $attrs . '>';
		$out .= '<label class="wiw-label" for="wiw-f-profile_q">' . esc_html__( 'Find a profile', 'whoiswho' ) . '</label>';
		$out .= '<div class="wiw-awards-combo">';
		$out .= '<input type="text" id="wiw-f-profile_q" name="profile_q" form="' . esc_attr( self::SEARCH_FORM ) . '" class="wiw-input regular-text" value="' . esc_attr( $query ) . '" maxlength="100" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="wiw-profile-results" aria-describedby="wiw-f-profile_q-help" />';
		$out .= ' <button type="submit" form="' . esc_attr( self::SEARCH_FORM ) . '" class="button wiw-awards-nojs">' . esc_html__( 'Search', 'whoiswho' ) . '</button>';
		$out .= '<ul id="wiw-profile-results" class="wiw-awards-listbox" role="listbox" aria-label="' . esc_attr__( 'Matching profiles', 'whoiswho' ) . '" hidden="hidden"></ul>';
		$out .= '</div>';
		$out .= '<p class="description" id="wiw-f-profile_q-help">' . esc_html__( 'Type two or more letters of the name, then choose a profile with the arrow keys and Enter, or click it.', 'whoiswho' ) . '</p>';
		$out .= '<p class="screen-reader-text" role="status" aria-live="polite" data-wiw-picker-status="1">' . esc_html( $status ) . '</p>';
		return $out . '</div>';
	}

	/**
	 * The card of the picked profile (hidden until one is picked): thumbnail, name, type, country and review state, with Change,
	 * and the message for a profile that is not reviewed yet. nominations.js fills the same markup when a profile is picked.
	 *
	 * @param array{id: int, name: string, type: string, state: string, country: string, thumb: string}|null $card Picked profile.
	 */
	private function picked_html( ?array $card ): string {
		$name    = null === $card ? '' : $card['name'];
		$meta    = null === $card ? '' : implode( ' · ', array_filter( array( $card['type'], $card['country'] ) ) );
		$state   = null === $card ? '' : $card['state'];
		$thumb   = null === $card ? '' : $card['thumb'];
		$unrev   = null !== $card && ProfilePicker::not_reviewed_label() === $card['state'];
		$initial = '' === $name ? '' : mb_strtoupper( mb_substr( $name, 0, 1 ) );
		$change  = self::url();
		$out     = '<div class="wiw-awards-picked" data-wiw-picked="1"' . ( null === $card ? ' hidden="hidden"' : '' ) . '>';
		$out    .= '<span class="wiw-awards-picked__thumb" aria-hidden="true">' . ( '' !== $thumb ? '<img src="' . esc_url( $thumb ) . '" alt="" width="48" height="48" data-wiw-picked-img="1" />' : '<span data-wiw-picked-initial="1">' . esc_html( $initial ) . '</span>' ) . '</span>';
		$out    .= '<span class="wiw-awards-picked__body"><strong data-wiw-picked-name="1">' . esc_html( $name ) . '</strong>';
		$out    .= '<span class="wiw-awards-picked__meta" data-wiw-picked-meta="1">' . esc_html( $meta ) . '</span>';
		$out    .= '<span class="wiw-pill ' . esc_attr( $unrev ? 'wiw-pill--warning' : 'wiw-pill--success' ) . '" data-wiw-picked-state="1">' . esc_html( $state ) . '</span></span>';
		/* translators: Change the picked profile. */
		$out .= '<a class="button button-small" href="' . esc_url( $change ) . '" data-wiw-change="1">' . esc_html__( 'Change', 'whoiswho' ) . '<span class="screen-reader-text"> ' . esc_html__( 'the profile', 'whoiswho' ) . '</span></a>';
		$out .= '</div>';
		$out .= '<p class="wiw-awards-inline-msg wiw-awards-inline-msg--warn" data-wiw-unreviewed="1"' . ( $unrev ? '' : ' hidden="hidden"' ) . '>' . esc_html__( 'This profile is not reviewed yet; it can be nominated but cannot go Live until a reviewer approves it.', 'whoiswho' ) . '</p>';
		return $out;
	}

	/**
	 * The matches of a search made without scripts: a select of the profiles, each with its type, country and review state.
	 *
	 * @param array<int, array{id: int, name: string, state: string, type: string}> $found Matches.
	 */
	private function choices_html( array $found ): string {
		$options = array();
		foreach ( $found as $profile ) {
			$card                      = ProfilePicker::card( $profile );
			$options[ $profile['id'] ] = $card['name'] . ' (' . implode( ', ', array_filter( array( $card['type'], $card['country'], $card['state'] ) ) ) . ')';
		}
		return '<div data-wiw-choices="1">' . Form::select(
			'profile_id',
			__( 'Matching profiles', 'whoiswho' ),
			$options,
			'',
			array(
				'id'          => 'wiw-f-profile-choice',
				'placeholder' => __( 'Choose a profile', 'whoiswho' ),
			)
		) . '</div>';
	}

	/**
	 * The form's card.
	 *
	 * @param string $body Body markup, already escaped.
	 */
	private function card( string $body ): string {
		return Form::section(
			__( 'Profile and category', 'whoiswho' ),
			$body,
			array(
				'id'          => 'wiw-add-nominee',
				'description' => __( 'Find an existing profile by name, then choose its award category. It starts Nominated and Not live.', 'whoiswho' ),
			)
		);
	}

	/**
	 * The "Create profile" shortcut for a nominee who is not in the directory yet: it opens Add profile with the name filled in
	 * and comes back here after saving. Shown only to a user who may add profiles; hidden until a search finds nothing.
	 *
	 * @param string $query Search text.
	 * @param bool   $shown Shown now (a search found nothing).
	 */
	private function create_link( string $query, bool $shown ): string {
		if ( ! current_user_can( AddProfileScreen::CAPABILITY ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- listed in config/capabilities.php.
			return '';
		}
		return '<p class="wiw-awards-create" data-wiw-create="1" data-wiw-create-base="' . esc_url( AddProfileScreen::url( '', AddProfileScreen::RETURN_NOMINATIONS ) ) . '"' . ( $shown ? '' : ' hidden="hidden"' ) . '>' . esc_html__( 'Not in the directory yet?', 'whoiswho' ) . ' <a class="button wiw-create-profile" href="' . esc_url( AddProfileScreen::url( $query, AddProfileScreen::RETURN_NOMINATIONS ) ) . '">' . esc_html__( 'Create profile', 'whoiswho' ) . '</a></p>';
	}
}
