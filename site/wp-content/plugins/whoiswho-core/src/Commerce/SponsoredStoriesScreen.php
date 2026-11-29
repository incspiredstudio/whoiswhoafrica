<?php
/**
 * The Sponsored stories admin screens (REQ-179, REQ-269): the list of deals with four progress dots, status, next step and a status
 * filter; the New sponsored story page (its own page, owner 2026-11-29) that covers steps 1 and 2 (agree the deal, record the
 * payment); and one page per deal that walks all four steps: the deal, the payment, the story (choose an existing story, or
 * write a new one and come back to choose it) and the slot (Home, Stories or Both, with dates; End now). Editors and
 * Administrators see the list and the deal page and do steps 3 and 4 (wiw_set_sponsored); only the Administrator
 * (wiw_manage_register) sees amounts and does steps 1 and 2. There is no deal type
 * choice in the form: the only type is the sponsored post. Every post is nonce-checked by ActionGuard and goes to DealService.
 * The list is a shared staff list table (SponsoredDealsTable, REQ-275); the form uses the staff form kit.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Commerce;

use WhoIsWho\Core\Platform\Admin\ActionGuard;
use WhoIsWho\Core\Platform\Admin\Request;
use WhoIsWho\Core\Commerce\Admin\SponsoredDealsTable;
use WhoIsWho\Core\Platform\Admin\ScreenRegistry;
use WhoIsWho\Core\Platform\Admin\Ui\Form;
use WhoIsWho\Core\Platform\Admin\Ui\ListTable;
use WhoIsWho\Core\Platform\Audit\AuditLogger;

/**
 * Sponsored stories screen.
 */
final class SponsoredStoriesScreen {

	public const SCREEN      = 'wiw-sponsored-stories';
	public const NEW_SCREEN  = 'wiw-sponsored-new';
	public const DEAL_SCREEN = 'wiw-sponsored-deal';
	public const ACTION      = 'wiw_sponsored_deal';
	public const CAP         = 'wiw_set_sponsored';
	public const MONEY       = DealService::MONEY_CAP;

	/**
	 * The deal the last operation was about.
	 *
	 * @var int
	 */
	private int $last_deal = 0;

	private const NEXT = array(
		'deal_agreed'      => 'Agree the deal',
		'payment_recorded' => 'Record the payment',
		'story_ready'      => 'Choose the story',
		'placement'        => 'Schedule the slot',
	);

	private const LABELS = array(
		DealStatus::CANCELLED         => 'Cancelled',
		DealStatus::LIVE              => 'Live',
		DealStatus::SCHEDULED         => 'Scheduled',
		DealStatus::ENDED             => 'Ended',
		DealStatus::NEEDS_PAYMENT     => 'Needs payment',
		DealStatus::NEEDS_STORY       => 'Needs story',
		DealStatus::READY_TO_SCHEDULE => 'Ready to schedule',
	);

	/**
	 * Register the screen and the action, in the admin only.
	 */
	public static function hooks(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action(
			'init',
			static function (): void {
				if ( ! is_admin() ) {
					return;
				}
				$registry = ScreenRegistry::shared();
				$registry->register(
					self::SCREEN,
					__( 'Sponsored stories', 'whoiswho' ),
					self::CAP,
					static function (): void {
						( new self() )->render();
					},
					false,
					'commercial'
				);
				$registry->register(
					self::NEW_SCREEN,
					__( 'New sponsored story', 'whoiswho' ),
					self::MONEY,
					static function (): void {
						echo ( new self() )->new_page_html( Request::from_globals()->string( 'wiw_notice' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped while the markup is built.
					},
					true,
					'commercial',
					self::SCREEN
				);
				$registry->register(
					self::DEAL_SCREEN,
					__( 'Sponsored story', 'whoiswho' ),
					self::CAP,
					static function (): void {
						$request = Request::from_globals();
						echo ( new self() )->deal_html( $request->int( 'deal' ), $request->string( 'wiw_notice' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped while the markup is built.
					},
					true,
					'commercial',
					self::SCREEN
				);
				$registry->hook();
				ActionGuard::register(
					self::ACTION,
					self::CAP,
					static function ( Request $request ): void {
						$screen = new self();
						$notice = $screen->handle( $request );
						$deal   = $screen->last_deal();
						if ( $deal > 0 ) {
							$url = self::deal_url( $deal );
						} elseif ( 'create' === $request->string( 'op' ) ) {
							$url = admin_url( 'admin.php?page=' . self::NEW_SCREEN );
						} else {
							$url = admin_url( 'admin.php?page=' . self::SCREEN );
						}
						wp_safe_redirect( add_query_arg( 'wiw_notice', rawurlencode( $notice ), $url ) );
						exit;
					}
				);
			},
			1
		);
	}

	/**
	 * The New sponsored story page's script: Existing customer or New customer shows only that block.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function enqueue( $hook ): void {
		if ( str_ends_with( (string) $hook, '_page_' . self::NEW_SCREEN ) ) {
			wp_enqueue_script( 'wiw-new-deal', plugins_url( 'assets/admin/commerce/new-deal.js', WIW_CORE_FILE ), array(), WIW_CORE_VERSION, true );
		}
	}

	/**
	 * Whole naira with up to two decimals to minor units, without floating point.
	 *
	 * @param string $text For example 500000 or 500000.50.
	 * @throws \InvalidArgumentException When it is not an amount.
	 */
	public static function minor_from_naira( string $text ): int {
		$text = str_replace( array( ',', ' ' ), '', trim( $text ) );
		if ( 1 !== preg_match( '/^([0-9]+)(?:\.([0-9]{1,2}))?$/', $text, $m ) ) {
			throw new \InvalidArgumentException( 'The amount is a number such as 500000 or 500000.50.' );
		}
		return (int) $m[1] * 100 + (int) str_pad( $m[2] ?? '0', 2, '0' );
	}

	/**
	 * Run one operation (capability and nonce already checked by ActionGuard; the service checks again).
	 *
	 * @param Request $request Request.
	 * @return string Message for the person.
	 */
	public function handle( Request $request ): string {
		$op              = $request->string( 'op' );
		$deals           = $this->deals();
		$this->last_deal = $request->int( 'deal_id' );
		try {
			switch ( $op ) {
				case 'create':
					// The amount is checked before a new customer is saved, so a refused deal leaves no stray customer.
					$amount          = self::minor_from_naira( $request->string( 'amount' ) );
					$customer        = $this->customer_from( $request );
					$fields          = array(
						'customer_id'  => $customer,
						'amount_minor' => $amount,
						'currency'     => '' === $request->string( 'currency' ) ? Money::DEFAULT_CURRENCY : $request->string( 'currency' ),
						'notes'        => $request->text( 'notes' ),
					);
					$id              = $deals->create( $fields );
					$this->last_deal = $id;
					if ( '' !== $request->string( 'method' ) || '' !== $request->string( 'reference' ) ) {
						$deals->record_payment( $id, $this->payment_fields( $request ) );
					}
					return 'Sponsored story deal created. Next: choose the story.';
				case 'payment':
					$deals->record_payment( $request->int( 'deal_id' ), $this->payment_fields( $request ) );
					return 'Payment recorded.';
				case 'story':
					$this->placements()->choose_story( $request->int( 'deal_id' ), $request->int( 'story_id' ) );
					return 'Story chosen. Next: schedule the slot (the story must be published first).';
				case 'schedule':
					$result = $this->placements()->schedule( $request->int( 'deal_id' ), $request->string( 'slot' ), $request->string( 'starts_on' ), $request->string( 'ends_on' ) );
					return array() === $result['warnings'] ? 'Slot scheduled.' : 'Slot scheduled. The payment is not recorded yet.';
				case 'end':
					$this->placements()->end_now( $request->int( 'placement_id' ) );
					return 'Slot ended. The Sponsored label is gone.';
				case 'cancel':
					$deals->cancel( $request->int( 'deal_id' ) );
					return 'Deal cancelled. Any slot has ended.';
			}//end switch
		} catch ( \DomainException | \InvalidArgumentException $refusal ) {
			return $refusal->getMessage();
		}//end try
		return 'Nothing was changed.';
	}

	/**
	 * The sponsor of a new deal: the chosen existing customer, or a new customer made from the New customer fields (name required,
	 * a contact email checked when given). The deal is refused without one.
	 *
	 * @param Request $request Request.
	 * @throws \DomainException When no customer is chosen or the new customer's details are not valid.
	 */
	private function customer_from( Request $request ): int {
		$new = 'new' === $request->string( 'customer_mode' ) || ( '' === $request->string( 'customer_mode' ) && '' !== $request->string( 'customer_name' ) );
		if ( ! $new ) {
			if ( $request->int( 'customer_id' ) < 1 ) {
				throw new \DomainException( 'Choose the customer, or choose New customer and give their details.' );
			}
			return $request->int( 'customer_id' );
		}
		$name  = trim( $request->string( 'customer_name' ) );
		$email = trim( $request->string( 'customer_email' ) );
		if ( '' === $name ) {
			throw new \DomainException( 'Give the new customer a name.' );
		}
		if ( '' !== $email && ! is_email( $email ) ) {
			throw new \DomainException( 'The customer contact email is not a valid email address.' );
		}
		return ( new CustomerService( new CustomerRepository(), AuditLogger::for_site() ) )->create(
			array(
				'name'          => $name,
				'contact_email' => $email,
				'contact_phone' => trim( $request->string( 'customer_phone' ) ),
				'notes'         => $request->text( 'customer_notes' ),
			)
		);
	}

	/**
	 * The deal the last operation was about (to open its page after), or 0.
	 */
	public function last_deal(): int {
		return $this->last_deal;
	}

	/**
	 * The address of a deal's page.
	 *
	 * @param int $deal Deal.
	 */
	public static function deal_url( int $deal ): string {
		return add_query_arg(
			array(
				'page' => self::DEAL_SCREEN,
				'deal' => $deal,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Placement service for this site.
	 */
	private function placements(): PlacementService {
		return new PlacementService( new ArrangementRepository(), new PlacementRepository(), new CustomerRepository(), AuditLogger::for_site() );
	}

	/**
	 * Payment fields from the request.
	 *
	 * @param Request $request Request.
	 * @return array<string, mixed>
	 */
	private function payment_fields( Request $request ): array {
		return array(
			'method'      => $request->string( 'method' ),
			'reference'   => $request->string( 'reference' ),
			'received_on' => $request->string( 'received_on' ),
		);
	}

	/**
	 * Deal service for this site.
	 */
	private function deals(): DealService {
		return new DealService( new ArrangementRepository(), AuditLogger::for_site() );
	}

	/**
	 * The screen markup.
	 *
	 * @param string $notice Message after an action.
	 * @param string $filter A status to show, or empty for all.
	 * @param int    $page   Page of the list.
	 * @throws \DomainException When the user may not see the screen.
	 */
	public function html( string $notice = '', string $filter = '', int $page = 1 ): string {
		if ( ! current_user_can( self::CAP ) ) {
			throw new \DomainException( 'You are not allowed to see sponsored stories.' );
		}
		$money = current_user_can( self::MONEY );
		$out   = '<div class="wrap wiw-staff"><h1 class="wp-heading-inline">' . esc_html__( 'Sponsored stories', 'whoiswho' ) . '</h1>';
		if ( $money ) {
			$out .= ' <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=' . self::NEW_SCREEN ) ) . '">' . esc_html__( 'New sponsored story', 'whoiswho' ) . '</a>';
		}
		$out .= '<hr class="wp-header-end" />';
		if ( '' !== $notice ) {
			$out .= '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		$out .= '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="wiw-filters"><input type="hidden" name="page" value="' . esc_attr( self::SCREEN ) . '" /><label>' . esc_html__( 'Status', 'whoiswho' ) . ' <select name="status"><option value="">' . esc_html__( 'All statuses', 'whoiswho' ) . '</option>';
		foreach ( self::LABELS as $status => $label ) {
			$out .= '<option value="' . esc_attr( $status ) . '"' . selected( $filter, $status, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$out .= '</select></label> <button type="submit" class="button">' . esc_html__( 'Filter', 'whoiswho' ) . '</button></form>';
		$out .= ( new SponsoredDealsTable( $filter ) )->html( new Request( array( 'paged' => (string) max( 1, $page ) ) ) );
		if ( current_user_can( DealExport::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- listed in config/capabilities.php.
			$out .= Form::open( '<input type="hidden" name="action" value="' . esc_attr( DealExport::ACTION ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( ActionGuard::nonce_for( DealExport::ACTION ) ) . '" />' ) . Form::actions( '<button class="button">' . esc_html__( 'Export deals as CSV', 'whoiswho' ) . '</button>' ) . '</form>';
		}
		return $out . '</div>';
	}

	/**
	 * The New sponsored story page: steps 1 and 2 on their own page.
	 *
	 * @param string $notice Message after an action.
	 * @throws \DomainException When the user may not handle money.
	 */
	public function new_page_html( string $notice = '' ): string {
		if ( ! current_user_can( self::MONEY ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- listed in config/capabilities.php.
			throw new \DomainException( 'You are not allowed to add a sponsored story deal.' );
		}
		$out  = '<div class="wrap wiw-staff wiw-staff--form"><h1 class="wp-heading-inline">' . esc_html__( 'New sponsored story', 'whoiswho' ) . '</h1>';
		$out .= ' <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=' . self::SCREEN ) ) . '">' . esc_html__( 'Back to Sponsored stories', 'whoiswho' ) . '</a><hr class="wp-header-end" />';
		if ( '' !== $notice ) {
			$out .= '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		$out .= '<p class="wiw-lead">' . esc_html__( 'Record the deal and, if it is in, the payment. On the next page you choose the story and schedule its slot.', 'whoiswho' ) . '</p>';
		return $out . $this->new_deal_form() . '</div>';
	}

	/**
	 * One deal's page: the four steps, each with what is done and what to do next.
	 *
	 * @param int    $id     Deal.
	 * @param string $notice Message after an action.
	 * @throws \DomainException When the user may not see sponsored stories.
	 */
	public function deal_html( int $id, string $notice = '' ): string {
		if ( ! current_user_can( self::CAP ) ) {
			throw new \DomainException( 'You are not allowed to see sponsored stories.' );
		}
		$row  = ( new ArrangementRepository() )->get( $id );
		$out  = '<div class="wrap wiw-staff wiw-staff--form wiw-deal"><h1 class="wp-heading-inline">' . esc_html__( 'Sponsored story', 'whoiswho' ) . '</h1>';
		$out .= ' <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=' . self::SCREEN ) ) . '">' . esc_html__( 'Back to Sponsored stories', 'whoiswho' ) . '</a><hr class="wp-header-end" />';
		if ( null === $row ) {
			return $out . '<div class="notice notice-error"><p>' . esc_html__( 'That deal does not exist.', 'whoiswho' ) . '</p></div></div>';
		}
		if ( '' !== $notice ) {
			$out .= '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		$money      = current_user_can( self::MONEY );
		$placements = ( new PlacementRepository() )->for_arrangement( $id );
		$status     = DealStatus::of( $row, $placements, gmdate( 'Y-m-d' ) );
		$customer   = ( new CustomerRepository() )->get( (int) $row['customer_id'] );
		$cancelled  = ! empty( $row['cancelled'] );
		$out       .= '<p class="wiw-lead">' . esc_html( ( null === $customer ? '' : (string) $customer['name'] ) ) . ' · ' . ListTable::pill( self::status_label( $status ), DealStatus::LIVE === $status ? 'success' : 'neutral' ) . '</p>';

		// Step 1: the deal.
		$deal = '<p>' . esc_html__( 'Sponsor:', 'whoiswho' ) . ' <strong>' . esc_html( null === $customer ? '' : (string) $customer['name'] ) . '</strong></p>';
		if ( $money ) {
			$amount = ArrangementRepository::money( $row );
			$deal  .= '<p>' . esc_html__( 'Amount agreed:', 'whoiswho' ) . ' ' . esc_html( null === $amount ? '' : $amount->currency() . ' ' . number_format_i18n( $amount->minor() / 100, 2 ) ) . '</p>';
			if ( ! $cancelled ) {
				$deal .= $this->op_form( 'cancel', $id, '', '<button type="submit" class="button wiw-button--danger">' . esc_html__( 'Cancel this deal', 'whoiswho' ) . '</button>' );
			}
		}
		$out .= Form::section( __( '1. Deal agreed', 'whoiswho' ), $deal, array( 'id' => 'wiw-deal-step-1' ) );

		// Step 2: the payment (Administrator only).
		if ( $money ) {
			if ( DealStatus::payment_complete( $row ) ) {
				$pay = '<p>' . esc_html( sprintf( /* translators: 1: method, 2: reference, 3: date. */ __( 'Recorded: %1$s, reference %2$s, received %3$s.', 'whoiswho' ), (string) $row['method'], (string) $row['reference'], (string) $row['received_on'] ) ) . '</p>';
			} elseif ( $cancelled ) {
				$pay = '<p>' . esc_html__( 'Not recorded.', 'whoiswho' ) . '</p>';
			} else {
				$pay = $this->op_form(
					'payment',
					$id,
					'<div class="wiw-field-grid">'
					. Form::text( 'method', __( 'Method', 'whoiswho' ), (string) $row['method'], array( 'maxlength' => 40 ) )
					. Form::text( 'reference', __( 'Reference', 'whoiswho' ), (string) $row['reference'], array( 'maxlength' => 190 ) )
					. Form::row( 'wiw-f-received_on', __( 'Date received', 'whoiswho' ), '<input type="date" id="wiw-f-received_on" name="received_on" class="wiw-input" value="' . esc_attr( (string) $row['received_on'] ) . '" />' )
					. '</div>',
					'<button type="submit" class="button button-primary">' . esc_html__( 'Record payment', 'whoiswho' ) . '</button>'
				);
			}
			$out .= Form::section( __( '2. Payment received', 'whoiswho' ), $pay, array( 'id' => 'wiw-deal-step-2' ) );
		}

		// Step 3: the story.
		$story_id = (int) ( $row['story_id'] ?? 0 );
		$story    = '';
		if ( $story_id > 0 ) {
			$state  = 'publish' === get_post_status( $story_id ) ? __( 'published', 'whoiswho' ) : __( 'not published yet', 'whoiswho' );
			$story .= '<p>' . esc_html__( 'Story:', 'whoiswho' ) . ' <strong>' . esc_html( get_the_title( $story_id ) ) . '</strong> (' . esc_html( $state ) . ')';
			if ( current_user_can( 'edit_post', $story_id ) ) {
				$story .= ' · <a href="' . esc_url( (string) get_edit_post_link( $story_id, 'raw' ) ) . '">' . esc_html__( 'Edit the story', 'whoiswho' ) . '</a>';
			}
			$story .= '</p>';
		}
		if ( ! $cancelled ) {
			$choices = array( '' => __( 'Choose a story', 'whoiswho' ) );
			foreach ( self::stories() as $post ) {
				$choices[ (string) $post->ID ] = get_the_title( $post ) . ( 'publish' === $post->post_status ? '' : ' (' . __( 'draft', 'whoiswho' ) . ')' );
			}
			$story .= $this->op_form(
				'story',
				$id,
				Form::select(
					'story_id',
					$story_id > 0 ? __( 'Choose another story', 'whoiswho' ) : __( 'Story', 'whoiswho' ),
					$choices,
					$story_id > 0 ? (string) $story_id : '',
					array(
						'id'         => 'wiw-f-story_id',
						'searchable' => count( $choices ) > 10,
						'help'       => __( 'Your stories, newest first. A draft can be chosen, but it must be published before it gets a slot.', 'whoiswho' ),
					)
				),
				'<button type="submit" class="button button-primary">' . esc_html__( 'Use this story', 'whoiswho' ) . '</button> <a class="button" href="' . esc_url( admin_url( 'post-new.php' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Write a new story', 'whoiswho' ) . '</a>'
			);
			$story .= '<p class="wiw-help">' . esc_html__( 'Write a new story opens the editor in a new tab. Save it, then come back here, reload, and choose it.', 'whoiswho' ) . '</p>';
		}//end if
		$out .= Form::section( __( '3. Story ready', 'whoiswho' ), $story, array( 'id' => 'wiw-deal-step-3' ) );

		// Step 4: the slot.
		$slots = array(
			'home'    => __( 'Home', 'whoiswho' ),
			'stories' => __( 'Stories', 'whoiswho' ),
			'both'    => __( 'Both', 'whoiswho' ),
		);
		$slot  = '';
		$today = gmdate( 'Y-m-d' );
		foreach ( $placements as $placement ) {
			$ended = ! empty( $placement['ended'] ) || (string) $placement['ends_on'] < $today;
			$live  = ! $ended && (string) $placement['starts_on'] <= $today;
			$words = $ended ? __( 'ended', 'whoiswho' ) : ( $live ? __( 'live now', 'whoiswho' ) : __( 'scheduled', 'whoiswho' ) );
			$slot .= '<p>' . esc_html( sprintf( /* translators: 1: page, 2: start, 3: end, 4: state. */ __( '%1$s, %2$s to %3$s: %4$s.', 'whoiswho' ), $slots[ (string) $placement['slot'] ] ?? (string) $placement['slot'], (string) $placement['starts_on'], (string) $placement['ends_on'], $words ) ) . '</p>';
			if ( ! $ended ) {
				$slot .= $this->op_form( 'end', $id, '<input type="hidden" name="placement_id" value="' . esc_attr( (string) (int) $placement['id'] ) . '" />', '<button type="submit" class="button">' . esc_html__( 'End now', 'whoiswho' ) . '</button>' );
			}
		}
		if ( ! $cancelled ) {
			if ( $story_id < 1 || 'publish' !== get_post_status( $story_id ) ) {
				$slot .= '<p class="wiw-help">' . esc_html__( 'Choose a published story first (step 3).', 'whoiswho' ) . '</p>';
			} else {
				$radios = '';
				foreach ( $slots as $value => $label ) {
					$radios .= '<label class="wiw-choice"><input type="radio" name="slot" value="' . esc_attr( $value ) . '" required="required" /> ' . esc_html( $label ) . '</label> ';
				}
				$slot .= $this->op_form(
					'schedule',
					$id,
					'<fieldset class="wiw-field"><legend>' . esc_html__( 'Where *', 'whoiswho' ) . '</legend>' . $radios . '</fieldset><div class="wiw-field-grid">'
					. Form::row( 'wiw-f-starts_on', __( 'Starts *', 'whoiswho' ), '<input type="date" id="wiw-f-starts_on" name="starts_on" class="wiw-input" required="required" value="' . esc_attr( $today ) . '" />' )
					. Form::row( 'wiw-f-ends_on', __( 'Ends *', 'whoiswho' ), '<input type="date" id="wiw-f-ends_on" name="ends_on" class="wiw-input" required="required" />' )
					. '</div>',
					'<button type="submit" class="button button-primary">' . esc_html( array() === $placements ? __( 'Schedule the slot', 'whoiswho' ) : __( 'Schedule again', 'whoiswho' ) ) . '</button>'
				);
			}
		}//end if
		$out .= Form::section(
			__( '4. Placement', 'whoiswho' ),
			$slot,
			array(
				'id'          => 'wiw-deal-step-4',
				'description' => __( 'While the slot runs, the story shows on the chosen page with the label "Sponsored". When it ends, the label goes by itself.', 'whoiswho' ),
			)
		);
		return $out . '</div>';
	}

	/**
	 * A small form for one operation on a deal.
	 *
	 * @param string $op      Operation.
	 * @param int    $deal    Deal.
	 * @param string $fields  Fields markup, already escaped.
	 * @param string $buttons Buttons markup, already escaped.
	 */
	private function op_form( string $op, int $deal, string $fields, string $buttons ): string {
		$hidden = '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( ActionGuard::nonce_for( self::ACTION ) ) . '" />'
			. '<input type="hidden" name="op" value="' . esc_attr( $op ) . '" /><input type="hidden" name="deal_id" value="' . esc_attr( (string) $deal ) . '" />';
		return Form::open( $hidden ) . $fields . Form::actions( $buttons ) . '</form>';
	}

	/**
	 * Stories that can be chosen: posts that are published, drafts, pending or scheduled, newest first.
	 *
	 * @return array<int, \WP_Post>
	 */
	private static function stories(): array {
		$posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => array( 'publish', 'draft', 'pending', 'future' ),
				'posts_per_page' => 100, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- one picker of recent stories, staff only.
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		return array_values( $posts );
	}

	/**
	 * A deal status in words.
	 *
	 * @param string $status DealStatus value.
	 */
	public static function status_label( string $status ): string {
		return self::LABELS[ $status ] ?? $status;
	}

	/**
	 * The next step of a deal in words.
	 *
	 * @param string $step Progress step key.
	 */
	public static function next_label( string $step ): string {
		return self::NEXT[ $step ] ?? $step;
	}

	/**
	 * The New sponsored story form: steps 1 and 2. There is no deal type field.
	 */
	private function new_deal_form(): string {
		$customers = array( '0' => __( 'Choose', 'whoiswho' ) );
		foreach ( $this->customers() as $customer ) {
			$customers[ (string) (int) $customer['id'] ] = (string) $customer['name'];
		}
		$hidden = '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="op" value="create" />'
			. '<input type="hidden" name="_wpnonce" value="' . esc_attr( ActionGuard::nonce_for( self::ACTION ) ) . '" />';
		$has    = count( $customers ) > 1;
		$mode   = '<fieldset class="wiw-field wiw-customer-mode"><legend>' . esc_html__( 'Customer *', 'whoiswho' ) . '</legend>'
			. '<label class="wiw-choice"><input type="radio" name="customer_mode" value="existing" data-wiw-customer-mode="1"' . ( $has ? ' checked="checked"' : ' disabled="disabled"' ) . ' /> ' . esc_html__( 'Existing customer', 'whoiswho' ) . '</label> '
			. '<label class="wiw-choice"><input type="radio" name="customer_mode" value="new" data-wiw-customer-mode="1"' . ( $has ? '' : ' checked="checked"' ) . ' /> ' . esc_html__( 'New customer', 'whoiswho' ) . '</label>'
			. ( $has ? '' : '<p class="wiw-help">' . esc_html__( 'There are no customers yet, so this deal adds one.', 'whoiswho' ) . '</p>' )
			. '</fieldset>';
		$pick   = '<div data-wiw-customer-block="existing">' . Form::select( 'customer_id', __( 'Choose the customer', 'whoiswho' ), $customers, '0', array( 'searchable' => count( $customers ) > 10 ) ) . '</div>';
		$create = '<div data-wiw-customer-block="new">' . Form::section(
			__( 'New customer', 'whoiswho' ),
			'<div class="wiw-field-grid">'
			. Form::text(
				'customer_name',
				__( 'Name *', 'whoiswho' ),
				'',
				array(
					'maxlength' => 190,
					'help'      => __( 'The company or person paying for the sponsorship.', 'whoiswho' ),
				)
			)
			. Form::email( 'customer_email', __( 'Contact email', 'whoiswho' ), '', array( 'attrs' => array( 'maxlength' => '190' ) ) )
			. Form::text( 'customer_phone', __( 'Contact phone', 'whoiswho' ), '', array( 'maxlength' => 40 ) )
			. '</div>'
			. Form::textarea( 'customer_notes', __( 'Notes about the customer (staff only)', 'whoiswho' ), '', array( 'rows' => 2 ) ),
			array(
				'level'       => 3,
				'class'       => 'wiw-card--inset',
				'description' => __( 'Saved to Commercial > Customers, where you can add more later.', 'whoiswho' ),
			)
		) . '</div>';
		$deal   = $mode . $pick . $create . '<div class="wiw-field-grid">'
			. Form::text(
				'amount',
				__( 'Amount agreed', 'whoiswho' ),
				'',
				array(
					'attrs' => array( 'inputmode' => 'decimal' ),
					'help'  => __( 'For example 500000 or 500000.50.', 'whoiswho' ),
				)
			)
			. Form::text(
				'currency',
				__( 'Currency', 'whoiswho' ),
				Money::DEFAULT_CURRENCY,
				array(
					'maxlength' => 3,
					'class'     => 'small-text',
				)
			)
			. '</div>'
			. Form::textarea( 'notes', __( 'Note', 'whoiswho' ), '', array( 'rows' => 2 ) );
		$paid   = '<div class="wiw-field-grid">'
			. Form::text( 'method', __( 'Method', 'whoiswho' ), '', array( 'maxlength' => 40 ) )
			. Form::text( 'reference', __( 'Reference', 'whoiswho' ), '', array( 'maxlength' => 190 ) )
			. Form::row( 'wiw-f-received_on', __( 'Date received', 'whoiswho' ), '<input type="date" id="wiw-f-received_on" name="received_on" class="wiw-input" />' )
			. '</div>';
		$out    = Form::open( $hidden, array( 'unsaved' => true ) );
		$out   .= Form::section(
			__( 'New sponsored story', 'whoiswho' ),
			$deal . Form::section(
				__( 'Payment received (optional)', 'whoiswho' ),
				$paid,
				array(
					'level' => 3,
					'class' => 'wiw-card--inset',
				)
			),
			array(
				'id'          => 'wiw-new-deal',
				'description' => __( 'Steps 1 and 2: agree the deal and, when it is in, record the payment. Every deal is a sponsored post.', 'whoiswho' ),
			)
		);
		return $out . Form::actions( '<button type="submit" class="button button-primary">' . esc_html__( 'Create deal', 'whoiswho' ) . '</button>' ) . '</form>';
	}

	/**
	 * Customers for the picker.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function customers(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT id, name FROM ' . CustomerRepository::table() . ' ORDER BY name LIMIT 200', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fixed table name, no variable.
	}

	/**
	 * Print the screen.
	 */
	public function render(): void {
		$request = Request::from_globals();
		echo $this->html( $request->string( 'wiw_notice' ), $request->string( 'status' ), max( 1, $request->int( 'paged' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped while the markup is built.
	}
}
