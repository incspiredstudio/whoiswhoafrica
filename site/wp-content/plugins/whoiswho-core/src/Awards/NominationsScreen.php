<?php
/**
 * The Nominations screen (REQ-267, REQ-194, REQ-031, REQ-202): the one screen that runs the awards. At the top, the
 * "Nominations page: Open / Closed" toggle (read-only for an Editor, from NominationsSwitch); then "Add profile to nominations"
 * (AddProfileForm: a type-ahead profile search); then the filters: stage, status, award group, a category select grouped by award
 * group with the number of nominations in each category under the current filter, and source, with a small summary of those
 * counts; then the list (NominationsTable, REQ-275) with a Nominated / Winner control and a Live switch per row, Remove behind a
 * confirmation step, the emails and the bulk actions. Every control posts to one guarded action (also answered over admin AJAX,
 * so nominations.js can save without a reload and show the result or refusal in the row), and the handler only calls
 * NominationService or NominationEmails, which check the capability again and write the audit row. The "Nominated by" column is
 * staff only. There is no Feature flag screen and no Shortlist and winners screen.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Awards;

use WhoIsWho\Core\Awards\Admin\AddProfileForm;
use WhoIsWho\Core\Platform\Admin\ActionGuard;
use WhoIsWho\Core\Platform\Admin\Request;
use WhoIsWho\Core\Platform\Admin\Ui\Form;
use WhoIsWho\Core\Platform\Admin\Ui\ListTable;

/**
 * Nominations screen.
 */
final class NominationsScreen {

	public const ACTION = 'wiw_nomination_op';
	public const CAP    = 'wiw_manage_awards';
	public const OPS    = array( 'stage', 'status', 'remove_ask', 'remove', 'email_nomination', 'email_winner' );
	public const SCRIPT = 'wiw-awards-nominations';

	/**
	 * Switch.
	 *
	 * @var NominationsSwitch
	 */
	private NominationsSwitch $toggle;

	/**
	 * Nomination service.
	 *
	 * @var NominationService
	 */
	private NominationService $service;

	/**
	 * Nomination and winner emails.
	 *
	 * @var NominationEmails
	 */
	private NominationEmails $emails;

	/**
	 * The list table's own address values (its notice and confirmation step), passed through from the request.
	 *
	 * @var array<string, string>
	 */
	private array $list_args = array();

	/**
	 * Constructor.
	 *
	 * @param NominationsSwitch     $toggle  The toggle.
	 * @param NominationService     $service The service every control calls.
	 * @param NominationEmails|null $emails  The email sender; this site's by default.
	 */
	public function __construct( NominationsSwitch $toggle, NominationService $service, ?NominationEmails $emails = null ) {
		$this->toggle  = $toggle;
		$this->service = $service;
		$this->emails  = $emails ?? NominationEmails::for_site();
	}

	/**
	 * Register the control action (admin-post and admin AJAX) and the screen's script, in the admin only. The screen itself is
	 * registered by NominationsSwitch.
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
						$screen = new self( new NominationsSwitch( \WhoIsWho\Core\Platform\Settings\SettingsService::for_site() ), NominationService::for_site() );
						$result = $screen->handle( $request );
						if ( wp_doing_ajax() ) {
							wp_send_json( $screen->ajax_result( $request, $result ) );
						}
						wp_safe_redirect( self::back_url( $request, $result ) );
						exit;
					},
					true
				);
				NominationsTable::register_bulk_handler();
			},
			1
		);
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * The screen's script, on the Nominations screen only. Its settings travel in data attributes, so no inline script is needed.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function enqueue( $hook ): void {
		if ( ! str_ends_with( (string) $hook, '_page_' . NominationsSwitch::SCREEN ) ) {
			return;
		}
		wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/admin/awards/nominations.js', WIW_CORE_FILE ), array(), WIW_CORE_VERSION, true );
	}

	/**
	 * Where to go after a control: the screen with the same filters, the notice, the changed row highlighted, and a removal
	 * confirmation when one was asked for.
	 *
	 * @param Request                                       $request Request.
	 * @param array{notice: string, confirm: int, ok: bool} $result  Result of handle().
	 */
	public static function back_url( Request $request, array $result ): string {
		$args = array(
			'page'       => NominationsSwitch::SCREEN,
			'wiw_notice' => rawurlencode( $result['notice'] ),
		);
		$back = array();
		foreach ( array_keys( NominationList::FILTERS ) as $name ) {
			$back[ $name ] = $request->string( 'back_' . $name );
		}
		$args = array_merge( $args, NominationList::clean( $back ) );
		if ( $result['confirm'] > 0 ) {
			$args['confirm'] = $result['confirm'];
		}
		$id = $request->int( 'nomination_id' );
		if ( $id > 0 && 'remove' !== $request->string( 'op' ) ) {
			$args['highlight'] = $id;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) ) . ( isset( $args['highlight'] ) ? '#wiw-nomination-' . $id : '' );
	}

	/**
	 * The answer to an AJAX control: whether it worked, the message, and the nomination's stage and status as they are now.
	 *
	 * @param Request                                       $request Request.
	 * @param array{notice: string, confirm: int, ok: bool} $result  Result of handle().
	 * @return array{ok: bool, message: string, stage: string, status: string}
	 */
	public function ajax_result( Request $request, array $result ): array {
		$row = $this->service->find( $request->int( 'nomination_id' ) );
		return array(
			'ok'      => $result['ok'],
			'message' => $result['notice'],
			'stage'   => null === $row ? '' : (string) $row['stage'],
			'status'  => null === $row ? '' : (string) $row['status'],
		);
	}

	/**
	 * Run one control (capability and nonce already checked by ActionGuard; the service checks the capability again).
	 *
	 * @param Request $request Request.
	 * @return array{notice: string, confirm: int, ok: bool} Message for the person, a nomination to ask a removal confirmation for,
	 *                                                       and whether the control did what was asked.
	 */
	public function handle( Request $request ): array {
		$op = $request->string( 'op' );
		$id = $request->int( 'nomination_id' );
		try {
			switch ( $op ) {
				case 'stage':
					$this->service->set_stage( $id, $request->string( 'value' ) );
					return $this->done( 'Stage saved.' );
				case 'status':
					$this->service->set_status( $id, $request->string( 'value' ) );
					return $this->done( 'Status saved.' );
				case 'remove_ask':
					if ( null === $this->service->find( $id ) ) {
						return $this->done( 'That nomination does not exist.', false );
					}
					return array(
						'notice'  => 'Confirm the removal below.',
						'confirm' => $id,
						'ok'      => true,
					);
				case 'remove':
					$this->service->remove( $id, $request->string( 'token' ) );
					return $this->done( 'Nomination removed.' );
				case 'email_nomination':
					$this->emails->send( $id, NominationEmails::KIND_NOMINATION );
					return $this->done( 'The nomination email is queued.' );
				case 'email_winner':
					$this->emails->send( $id, NominationEmails::KIND_WINNER );
					return $this->done( 'The winner email is queued.' );
			}//end switch
		} catch ( \DomainException $refusal ) {
			return $this->done( $refusal->getMessage(), false );
		}//end try
		return $this->done( 'Nothing was changed.', false );
	}

	/**
	 * A result with no confirmation to ask.
	 *
	 * @param string $notice Message.
	 * @param bool   $ok     Whether the control did what was asked.
	 * @return array{notice: string, confirm: int, ok: bool}
	 */
	private function done( string $notice, bool $ok = true ): array {
		return array(
			'notice'  => $notice,
			'confirm' => 0,
			'ok'      => $ok,
		);
	}

	/**
	 * A small control form.
	 *
	 * @param string               $op     Operation.
	 * @param array<string, mixed> $fields Hidden fields.
	 * @param string               $inner  Inner markup (already escaped).
	 */
	private function form( string $op, array $fields, string $inner ): string {
		$out  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wiw-inline-form">';
		$out .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		$out .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( ActionGuard::nonce_for( self::ACTION ) ) . '" />';
		$out .= '<input type="hidden" name="op" value="' . esc_attr( $op ) . '" />';
		foreach ( $fields as $name => $value ) {
			$out .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
		return $out . $inner . '</form>';
	}

	/**
	 * Words for stage, status and source values.
	 *
	 * @param string $value Stored value.
	 */
	public static function label( string $value ): string {
		$labels = array(
			'nominated'   => __( 'Nominated', 'whoiswho' ),
			'winner'      => __( 'Winner', 'whoiswho' ),
			'live'        => __( 'Live', 'whoiswho' ),
			'not_live'    => __( 'Not live', 'whoiswho' ),
			'public_form' => __( 'Public form', 'whoiswho' ),
			'staff'       => __( 'Staff-added', 'whoiswho' ),
		);
		return $labels[ $value ] ?? $value;
	}

	/**
	 * The category options for a select, grouped by award group (group title => id => title). With counts, each option says how
	 * many nominations it has under the current filter, for example "Startup of the Year (3)".
	 *
	 * @param array<int, int>|null $counts           Category id => count, or null for no counts.
	 * @param string               $group            Only this group's categories, or every group when empty.
	 * @param bool                 $include_archived Include archived categories and groups (the filter), or only current ones.
	 * @return array<string, array<string, string>>
	 */
	public static function category_options( ?array $counts = null, string $group = '', bool $include_archived = true ): array {
		$out = array();
		foreach ( CategoryService::for_site()->grouped( $include_archived, $include_archived ) as $key => $data ) {
			if ( '' !== $group && $key !== $group ) {
				continue;
			}
			$options = array();
			foreach ( $data['categories'] as $category ) {
				$title = (string) $category['title'];
				if ( $include_archived && (int) $category['archived'] ) {
					/* translators: %s: category name. */
					$title = sprintf( __( '%s (archived)', 'whoiswho' ), $title );
				}
				if ( null !== $counts ) {
					$title .= ' (' . (int) ( $counts[ (int) $category['id'] ] ?? 0 ) . ')';
				}
				$options[ (string) $category['id'] ] = $title;
			}
			if ( array() !== $options ) {
				/* translators: %s: award group name. */
				$label         = $data['archived'] ? sprintf( __( '%s (archived group)', 'whoiswho' ), (string) $data['label'] ) : (string) $data['label'];
				$out[ $label ] = $options;
			}
		}//end foreach
		return $out;
	}

	/**
	 * The filter form (GET, so the filter state is in the address): stage, status, award group, the grouped category select with
	 * counts, and source. Choosing a group narrows the category select (on the server, and at once with scripts on).
	 *
	 * @param array<string, string> $filters Cleaned filters.
	 * @param array<int, int>       $counts  Category id => nominations under the current filter.
	 */
	private function filter_form( array $filters, array $counts ): string {
		$out = '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="wiw-filters wiw-awards-filters" data-wiw-nomination-filters="1"><input type="hidden" name="page" value="' . esc_attr( NominationsSwitch::SCREEN ) . '" />';
		foreach ( array(
			'stage'  => array( __( 'Stage', 'whoiswho' ), AwardsTables::STAGES ),
			'status' => array( __( 'Status', 'whoiswho' ), AwardsTables::STATUSES ),
		) as $name => $def ) {
			$out .= $this->filter_select( $name, $def[0], array_combine( $def[1], array_map( array( self::class, 'label' ), $def[1] ) ), $filters[ $name ] ?? '' );
		}
		$groups = array();
		foreach ( AwardGroups::for_site()->all() as $group ) {
			/* translators: %s: award group name. */
			$groups[ $group['slug'] ] = $group['archived'] ? sprintf( __( '%s (archived)', 'whoiswho' ), $group['title'] ) : $group['title'];
		}
		$out .= $this->filter_select( 'group', __( 'Award group', 'whoiswho' ), $groups, $filters['group'] ?? '' );

		$chosen = $filters['group'] ?? '';
		$out   .= '<label for="wiw-filter-category">' . esc_html__( 'Category', 'whoiswho' ) . '</label> <select id="wiw-filter-category" name="category" data-wiw-category-filter="1"><option value="">' . esc_html__( 'Any', 'whoiswho' ) . '</option>';
		foreach ( CategoryService::for_site()->grouped( true, true ) as $key => $data ) {
			if ( array() === $data['categories'] ) {
				continue;
			}
			/* translators: %s: award group name. */
			$label = $data['archived'] ? sprintf( __( '%s (archived group)', 'whoiswho' ), (string) $data['label'] ) : (string) $data['label'];
			$off   = '' !== $chosen && $key !== $chosen;
			$out  .= '<optgroup label="' . esc_attr( $label ) . '" data-group="' . esc_attr( (string) $key ) . '"' . ( $off ? ' disabled="disabled" hidden="hidden"' : '' ) . '>';
			foreach ( $data['categories'] as $category ) {
				$id    = (int) $category['id'];
				$title = (string) $category['title'] . ( (int) $category['archived'] ? ' ' . __( '(archived)', 'whoiswho' ) : '' ) . ' (' . (int) ( $counts[ $id ] ?? 0 ) . ')';
				$out  .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( $filters['category'] ?? '', (string) $id, false ) . '>' . esc_html( $title ) . '</option>';
			}
			$out .= '</optgroup>';
		}
		$out .= '</select> ';
		$out .= $this->filter_select( 'source', __( 'Source', 'whoiswho' ), array_combine( AwardsTables::SOURCES, array_map( array( self::class, 'label' ), AwardsTables::SOURCES ) ), $filters['source'] ?? '' );
		$out .= '<button type="submit" class="button">' . esc_html__( 'Filter', 'whoiswho' ) . '</button>';
		if ( array() !== $filters ) {
			$out .= ' <a class="button-link" href="' . esc_url( add_query_arg( 'page', NominationsSwitch::SCREEN, admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Clear filters', 'whoiswho' ) . '</a>';
		}
		return $out . '</form>';
	}

	/**
	 * One filter select with an Any option.
	 *
	 * @param string                $name     Field name.
	 * @param string                $label    Label.
	 * @param array<string, string> $options  Value => label.
	 * @param string                $selected Selected value.
	 */
	private function filter_select( string $name, string $label, array $options, string $selected ): string {
		$id  = 'wiw-filter-' . $name;
		$out = '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label> <select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . ( 'group' === $name ? ' data-wiw-group-filter="1"' : '' ) . '><option value="">' . esc_html__( 'Any', 'whoiswho' ) . '</option>';
		foreach ( $options as $value => $text ) {
			$out .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $selected, (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		return $out . '</select> ';
	}

	/**
	 * A short summary of the counts: the total, then each category that has nominations under the current filter (in group order),
	 * each a link that filters the list to it.
	 *
	 * @param array<string, string> $filters Cleaned filters.
	 * @param array<int, int>       $counts  Category id => count.
	 * @param int                   $total   Nominations matching the filter.
	 */
	private function summary_html( array $filters, array $counts, int $total ): string {
		/* translators: %d: number of nominations. */
		$out   = '<p class="wiw-lead">' . esc_html( sprintf( _n( '%d nomination', '%d nominations', $total, 'whoiswho' ), $total ) ) . '</p>';
		$items = '';
		$group = $filters['group'] ?? '';
		foreach ( CategoryService::for_site()->grouped( true, true ) as $key => $data ) {
			if ( '' !== $group && $key !== $group ) {
				continue;
			}
			foreach ( $data['categories'] as $category ) {
				$id = (int) $category['id'];
				if ( empty( $counts[ $id ] ) ) {
					continue;
				}
				$url    = add_query_arg(
					array_merge(
						$filters,
						array(
							'page'     => NominationsSwitch::SCREEN,
							'category' => $id,
						)
					),
					admin_url( 'admin.php' )
				);
				$here   = ( $filters['category'] ?? '' ) === (string) $id ? ' aria-current="true"' : '';
				$items .= '<li><a href="' . esc_url( $url ) . '"' . $here . '>' . esc_html( (string) $category['title'] ) . ' <span class="wiw-awards-count">' . esc_html( (string) $counts[ $id ] ) . '</span></a></li>';
			}
		}//end foreach
		if ( '' === $items ) {
			return $out;
		}
		return $out . '<nav class="wiw-awards-summary" aria-label="' . esc_attr__( 'Nominations per category', 'whoiswho' ) . '"><ul>' . $items . '</ul></nav>';
	}

	/**
	 * The removal confirmation for one nomination, asked by the remove_ask control: the nominee and a Confirm removal button that
	 * carries the service's confirmation token.
	 *
	 * @param int $id Nomination.
	 */
	private function confirm_html( int $id ): string {
		$row = $this->service->find( $id );
		if ( null === $row ) {
			return '';
		}
		$profile = (int) $row['profile_id'];
		$name    = $profile > 0 ? get_the_title( $profile ) : (string) ( $row['nominee_name'] ?? '' );
		$cancel  = add_query_arg( 'page', NominationsSwitch::SCREEN, admin_url( 'admin.php' ) );
		$button  = $this->form(
			'remove',
			array(
				'nomination_id' => $id,
				'token'         => $this->service->confirmation_token( $id ),
			),
			Form::actions( '<button type="submit" class="button button-primary wiw-button--danger">' . esc_html__( 'Confirm removal', 'whoiswho' ) . '</button> <a class="button" href="' . esc_url( $cancel ) . '">' . esc_html__( 'Cancel', 'whoiswho' ) . '</a>' )
		);
		/* translators: 1: nominee, 2: nomination number. */
		$text = sprintf( __( '%1$s (nomination #%2$d) will be removed. The change history keeps the removal.', 'whoiswho' ), '' === $name ? __( '(no linked profile)', 'whoiswho' ) : $name, $id );
		return Form::section( __( 'Remove this nomination?', 'whoiswho' ), '<p>' . esc_html( $text ) . '</p>' . $button, array( 'id' => 'wiw-remove-confirm' ) );
	}

	/**
	 * The screen markup.
	 *
	 * @param array<string, string> $filters   Raw filters from the address.
	 * @param int                   $page      Page.
	 * @param string                $notice    Message to show after an action.
	 * @param int                   $confirm   Nomination awaiting a removal confirmation.
	 * @param bool|null             $on        Toggle state to show; the stored state when null.
	 * @param string                $profile_q Search text for the Add profile form (the Create profile shortcut comes back with it).
	 * @param int                   $highlight Nomination to highlight (just added or changed).
	 * @throws \DomainException When the user may not manage awards.
	 */
	public function html( array $filters = array(), int $page = 1, string $notice = '', int $confirm = 0, ?bool $on = null, string $profile_q = '', int $highlight = 0 ): string {
		if ( ! current_user_can( self::CAP ) ) {
			throw new \DomainException( 'You are not allowed to manage nominations.' );
		}
		$filters = NominationList::clean( $filters );
		$out     = '<div class="wrap wiw-staff wiw-awards-nominations"><h1 class="wp-heading-inline">' . esc_html__( 'Nominations', 'whoiswho' ) . '</h1>';
		if ( current_user_can( NominationExport::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- listed in config/capabilities.php.
			$out .= ' <a class="page-title-action" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . NominationExport::ACTION ), 'wiw_action_' . NominationExport::ACTION ) ) . '">' . esc_html__( 'Export nominations (CSV)', 'whoiswho' ) . '</a>';
		}
		$out .= '<hr class="wp-header-end" />';
		if ( '' !== $notice ) {
			$out .= '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		$values = array_merge( $filters, $this->list_args, $page > 1 ? array( 'paged' => (string) $page ) : array() );
		$table  = new NominationsTable( $filters, $this->service, $this->emails );
		$table->highlight( $highlight, $notice );
		if ( isset( $this->list_args[ ListTable::STEP_ACTION ] ) ) {
			// A confirmation step of the list: show only the step.
			return $out . $table->html( new Request( $values ) ) . '</div>';
		}
		$out .= $this->toggle->body_html( $on );
		if ( $confirm > 0 ) {
			$out .= $this->confirm_html( $confirm );
		}
		$list   = new NominationList();
		$counts = $list->counts_by_category( $filters );
		$out   .= ( new AddProfileForm( $this->service ) )->html( $profile_q );
		$out   .= $this->filter_form( $filters, $counts );
		$out   .= $this->summary_html( $filters, $counts, $list->run( $filters, 1 )['total'] );
		$out   .= $table->html( new Request( $values ) );
		return $out . '</div>';
	}

	/**
	 * Print the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to see this page.', 'whoiswho' ), '', array( 'response' => 403 ) );
		}
		$request = Request::from_globals();
		$filters = array();
		foreach ( array_keys( NominationList::FILTERS ) as $name ) {
			$filters[ $name ] = $request->string( $name );
		}
		foreach ( array( ListTable::NOTICE_VAR, ListTable::STEP_ACTION, ListTable::STEP_IDS ) as $key ) {
			if ( '' !== $request->string( $key ) ) {
				$this->list_args[ $key ] = $request->string( $key );
			}
		}
		echo $this->html( $filters, max( 1, $request->int( 'paged' ) ), $request->string( 'wiw_notice' ), $request->int( 'confirm' ), null, $request->string( 'profile_q' ), $request->int( 'highlight' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped while the markup is built.
	}
}
