<?php
/**
 * The Nominations list as a shared staff list table (REQ-202, REQ-267, REQ-268, REQ-275). Rows are the filtered nominations,
 * newest first, 50 a page. Each row has clear inline controls that save with one click: a Nominated / Winner segmented control
 * and a Live switch. They post to the screen's one guarded action through small forms printed after the table (the HTML form
 * attribute links each control to its form, so no form sits inside another); with scripts on, nominations.js sends the same post
 * without a reload and shows the result, or the refusal (for example a profile that is not reviewed cannot go Live), in the row.
 * The email buttons work the same way. Row actions: Details and Remove (the confirmation step for that one row). Bulk actions
 * repeat the same single actions through the same NominationService and NominationEmails calls, so the capability is checked and
 * the audit row written per nomination: Set stage and Set status (one shared value chosen in the confirmation step), Remove
 * (destructive, confirmed), Send nomination email and Send winner email (a row without a Contact email, or not a Winner, is
 * skipped with the service's own reason).
 *
 * The "Nominated by" column (staff only, shown to a user with wiw_manage_awards): for a public-form nomination the nominator's
 * name and email, marked verified once the nominator confirmed it; for a staff-added one, the staff member's display name. It is
 * never public, never in a log or audit row. The Contact email is never shown. A row just added or changed can be highlighted.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Awards;

use WhoIsWho\Core\Platform\Admin\ActionGuard;
use WhoIsWho\Core\Platform\Admin\Request;
use WhoIsWho\Core\Platform\Admin\Ui\Form;
use WhoIsWho\Core\Platform\Admin\Ui\ListTable;

/**
 * Nominations table.
 */
final class NominationsTable extends ListTable {

	public const BULK = 'wiw_nominations_bulk';

	/**
	 * Cleaned filters.
	 *
	 * @var array<string, string>
	 */
	private array $filters;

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
	 * The per-row control forms, printed after the table.
	 *
	 * @var array<int, string>
	 */
	private array $control_forms = array();

	/**
	 * The nomination to highlight (just added or changed), or 0.
	 *
	 * @var int
	 */
	private int $highlight = 0;

	/**
	 * The message to show in the highlighted row.
	 *
	 * @var string
	 */
	private string $highlight_message = '';

	/**
	 * Constructor.
	 *
	 * @param array<string, string>  $filters Filters (cleaned again here).
	 * @param NominationService|null $service Service; this site's by default.
	 * @param NominationEmails|null  $emails  Emails; this site's by default.
	 */
	public function __construct( array $filters = array(), ?NominationService $service = null, ?NominationEmails $emails = null ) {
		$this->filters = NominationList::clean( $filters );
		$this->service = $service ?? NominationService::for_site();
		$this->emails  = $emails ?? NominationEmails::for_site();
		parent::__construct( 'nomination', 'nominations' );
	}

	/**
	 * Highlight one row, with a message in it (the result of the last action).
	 *
	 * @param int    $id      Nomination.
	 * @param string $message Message.
	 */
	public function highlight( int $id, string $message = '' ): void {
		$this->highlight         = max( 0, $id );
		$this->highlight_message = $message;
	}

	/**
	 * {@inheritDoc}
	 */
	public static function bulk_action(): string {
		return self::BULK;
	}

	/**
	 * {@inheritDoc}
	 */
	public static function capability(): string {
		return NominationsScreen::CAP;
	}

	/**
	 * {@inheritDoc}
	 */
	public static function screen_slug(): string {
		return NominationsSwitch::SCREEN;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function columns(): array {
		$columns = array(
			'nominee'  => __( 'Nominee', 'whoiswho' ),
			'category' => __( 'Award category', 'whoiswho' ),
			'source'   => __( 'Source', 'whoiswho' ),
		);
		if ( current_user_can( NominationsScreen::CAP ) ) {
			$columns['nominated_by'] = __( 'Nominated by', 'whoiswho' );
		}
		return array_merge(
			$columns,
			array(
				'stage'  => __( 'Stage', 'whoiswho' ),
				'status' => __( 'Live', 'whoiswho' ),
				'emails' => __( 'Emails', 'whoiswho' ),
			)
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function primary_column(): string {
		return 'nominee';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function per_page(): int {
		return NominationList::PER_PAGE;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $page     Page, from 1.
	 * @param int $per_page Rows per page (NominationList pages by its own size).
	 */
	protected function fetch( int $page, int $per_page ): array {
		unset( $per_page );
		$result = ( new NominationList() )->run( $this->filters, $page );
		return array(
			'items' => $result['rows'],
			'total' => $result['total'],
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $item Item.
	 */
	protected function item_id( array $item ): int {
		return (int) $item['id'];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $item Item.
	 */
	protected function item_name( array $item ): string {
		return self::nominee_text( (string) ( $item['nominee'] ?? '' ) );
	}

	/**
	 * The nominee and category for the confirmation step; never the nominator.
	 *
	 * @param int $id Nomination.
	 */
	protected function name_for_id( int $id ): string {
		$row = $this->service->find( $id );
		if ( null === $row ) {
			return '#' . $id;
		}
		$profile = (int) $row['profile_id'];
		return self::nominee_text( $profile > 0 ? get_the_title( $profile ) : (string) ( $row['nominee_name'] ?? '' ) ) . ' (#' . $id . ')';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function empty_message(): string {
		return __( 'No nominations match.', 'whoiswho' );
	}

	/**
	 * Keep the filters and the page when coming back.
	 *
	 * @param Request $request Request.
	 * @return array<string, string|int>
	 */
	protected function screen_args( Request $request ): array {
		return array_merge( $this->filters, parent::screen_args( $request ) );
	}

	/**
	 * A nominee name, or the words for a nomination with no linked profile.
	 *
	 * @param string $name Name.
	 */
	private static function nominee_text( string $name ): string {
		return '' === $name ? __( '(no linked profile)', 'whoiswho' ) : $name;
	}

	/**
	 * One row, with an id (so a redirect can land on it) and the highlight class when it was just added or changed.
	 *
	 * @param array<string, mixed> $item Item.
	 */
	public function single_row( $item ): void {
		$id    = (int) $item['id'];
		$class = $id === $this->highlight ? ' class="wiw-awards-row--new"' : '';
		echo '<tr id="' . esc_attr( 'wiw-nomination-' . $id ) . '" data-nomination="' . esc_attr( (string) $id ) . '"' . $class . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $class is a fixed string.
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $item   Item.
	 * @param string               $column Column key.
	 */
	protected function column_html( array $item, string $column ): string {
		$id = (int) $item['id'];
		switch ( $column ) {
			case 'nominee':
				$message = $id === $this->highlight ? $this->highlight_message : '';
				return '<a class="row-title" href="' . esc_url( NominationDetailScreen::url( $id ) ) . '">' . esc_html( self::nominee_text( (string) ( $item['nominee'] ?? '' ) ) ) . '</a>'
					. '<span class="wiw-awards-row-msg" id="' . esc_attr( 'wiw-nomination-msg-' . $id ) . '" role="status">' . esc_html( $message ) . '</span>';
			case 'category':
				return esc_html( (string) $item['category'] );
			case 'source':
				return esc_html( NominationsScreen::label( (string) $item['source'] ) );
			case 'nominated_by':
				return self::nominated_by( $item );
			case 'stage':
				return $this->stage_control( $id, (string) $item['stage'], $this->item_name( $item ) );
			case 'status':
				return $this->status_switch( $id, (string) $item['status'], $this->item_name( $item ) );
			case 'emails':
				return $this->email_buttons( $item );
		}
		return '';
	}

	/**
	 * Who nominated: the nominator's name and email for a public-form nomination, the staff member for a staff-added one. Staff
	 * only; printed here and nowhere else.
	 *
	 * @param array<string, mixed> $item Item.
	 */
	public static function nominated_by( array $item ): string {
		if ( ! current_user_can( NominationsScreen::CAP ) ) {
			return '';
		}
		if ( 'staff' === (string) $item['source'] ) {
			$user = (int) ( $item['added_by'] ?? 0 ) > 0 ? get_userdata( (int) $item['added_by'] ) : false;
			$name = $user instanceof \WP_User ? (string) $user->display_name : '';
			return '<span class="wiw-awards-by">' . esc_html( '' === $name ? __( 'Staff', 'whoiswho' ) : $name ) . '</span>';
		}
		$name  = trim( (string) ( $item['nominator_name'] ?? '' ) );
		$email = trim( (string) ( $item['nominator_email'] ?? '' ) );
		$out   = '<span class="wiw-awards-by">' . esc_html( '' === $name ? __( '(no name given)', 'whoiswho' ) : $name ) . '</span>';
		if ( '' !== $email ) {
			$verified = '' !== (string) ( $item['nominator_verified_at'] ?? '' );
			$out     .= '<span class="wiw-awards-by__email">' . esc_html( $email ) . ' ' . ( $verified ? ListTable::pill( __( 'Verified', 'whoiswho' ), 'success' ) : ListTable::pill( __( 'Not verified', 'whoiswho' ), 'warning' ) ) . '</span>';
		}
		return $out;
	}

	/**
	 * The Nominated / Winner segmented control: two buttons in a group, the current one pressed; one click saves the other.
	 *
	 * @param int    $id      Nomination.
	 * @param string $current Current stage.
	 * @param string $name    The row's nominee, for the group's accessible name.
	 */
	private function stage_control( int $id, string $current, string $name ): string {
		$form = 'wiw-nomination-stage-' . $id;
		/* translators: %s: nominee. */
		$out = '<div class="wiw-awards-segmented" role="group" aria-label="' . esc_attr( sprintf( __( 'Stage for %s', 'whoiswho' ), $name ) ) . '" data-wiw-control="stage">';
		foreach ( AwardsTables::STAGES as $value ) {
			$pressed = $value === $current ? 'true' : 'false';
			$out    .= '<button type="submit" form="' . esc_attr( $form ) . '" name="value" value="' . esc_attr( $value ) . '" class="wiw-awards-segmented__option" aria-pressed="' . esc_attr( $pressed ) . '">' . esc_html( NominationsScreen::label( $value ) ) . '</button>';
		}
		$this->control_forms[] = $this->control_form( $form, 'stage', $id );
		return $out . '</div>';
	}

	/**
	 * The Live switch: a button with role="switch" that is on while the nomination is Live; one click asks for the other status.
	 * The service still refuses Live for a profile that is not reviewed, and the refusal shows in the row.
	 *
	 * @param int    $id      Nomination.
	 * @param string $current Current status.
	 * @param string $name    The row's nominee, for the switch's accessible name.
	 */
	private function status_switch( int $id, string $current, string $name ): string {
		$form = 'wiw-nomination-status-' . $id;
		$live = 'live' === $current;
		$out  = '<button type="submit" form="' . esc_attr( $form ) . '" name="value" value="' . esc_attr( $live ? 'not_live' : 'live' ) . '" class="wiw-awards-switch" role="switch" aria-checked="' . ( $live ? 'true' : 'false' ) . '" data-wiw-control="status">';
		$out .= '<span class="wiw-awards-switch__track" aria-hidden="true"><span class="wiw-awards-switch__thumb"></span></span>';
		/* translators: %s: nominee. */
		$out .= '<span class="wiw-awards-switch__text">' . esc_html__( 'Live', 'whoiswho' ) . '</span><span class="screen-reader-text"> ' . esc_html( sprintf( __( 'for %s', 'whoiswho' ), $name ) ) . '</span></button>';

		$this->control_forms[] = $this->control_form( $form, 'status', $id );
		return $out;
	}

	/**
	 * The email buttons a row allows, tied to the row's email form.
	 *
	 * @param array<string, mixed> $item Item.
	 */
	private function email_buttons( array $item ): string {
		$id      = (int) $item['id'];
		$form    = 'wiw-nomination-email-' . $id;
		$buttons = '';
		if ( $this->emails->row_allows( $item, NominationEmails::KIND_NOMINATION ) ) {
			$buttons .= '<button type="submit" form="' . esc_attr( $form ) . '" name="op" value="email_nomination" class="button button-small">' . esc_html__( 'Send nomination email', 'whoiswho' ) . '</button> ';
		}
		if ( $this->emails->row_allows( $item, NominationEmails::KIND_WINNER ) ) {
			$buttons .= '<button type="submit" form="' . esc_attr( $form ) . '" name="op" value="email_winner" class="button button-small">' . esc_html__( 'Send winner email', 'whoiswho' ) . '</button>';
		}
		if ( '' === $buttons ) {
			return '';
		}
		$this->control_forms[] = $this->control_form( $form, '', $id );
		return '<span class="wiw-inline-choice">' . $buttons . '</span>';
	}

	/**
	 * One control form: the guarded action, its nonce, the operation, the nomination and the filters to come back to.
	 *
	 * @param string $dom Form id.
	 * @param string $op  Operation, or empty when the buttons carry it.
	 * @param int    $id  Nomination.
	 */
	private function control_form( string $dom, string $op, int $id ): string {
		$out  = '<form id="' . esc_attr( $dom ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wiw-control-form" data-wiw-nomination="' . esc_attr( (string) $id ) . '">';
		$out .= '<input type="hidden" name="action" value="' . esc_attr( NominationsScreen::ACTION ) . '" />';
		$out .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( ActionGuard::nonce_for( NominationsScreen::ACTION ) ) . '" />';
		$out .= '' !== $op ? '<input type="hidden" name="op" value="' . esc_attr( $op ) . '" />' : '';
		foreach ( $this->filters as $name => $value ) {
			$out .= '<input type="hidden" name="' . esc_attr( 'back_' . $name ) . '" value="' . esc_attr( $value ) . '" />';
		}
		return $out . '<input type="hidden" name="nomination_id" value="' . esc_attr( (string) $id ) . '" /></form>';
	}

	/**
	 * The table, then the small forms its inline controls post through (outside the bulk form).
	 *
	 * @param Request $request Request.
	 */
	public function html( Request $request ): string {
		$this->control_forms = array();
		$out                 = parent::html( $request );
		$forms               = $this->take_control_forms();
		return $out . ( array() === $forms ? '' : '<div class="wiw-control-forms">' . implode( '', $forms ) . '</div>' );
	}

	/**
	 * The control forms gathered while the rows were drawn, once.
	 *
	 * @return array<int, string>
	 */
	private function take_control_forms(): array {
		$forms               = $this->control_forms;
		$this->control_forms = array();
		return $forms;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $item Item.
	 */
	protected function row_actions_for( array $item ): array {
		$id = (int) $item['id'];
		return array(
			'details'    => array(
				'label'      => __( 'Details', 'whoiswho' ),
				'url'        => NominationDetailScreen::url( $id ),
				'capability' => NominationDetailScreen::CAP,
			),
			'wiw-remove' => array(
				'label'       => __( 'Remove', 'whoiswho' ),
				'url'         => $this->step_url( 'remove', array( $id ) ),
				'capability'  => NominationsScreen::CAP,
				'destructive' => true,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function bulk_action_definitions(): array {
		$service = $this->service;
		$emails  = $this->emails;
		return array(
			'stage'            => array(
				'label'      => __( 'Set stage', 'whoiswho' ),
				'capability' => NominationsScreen::CAP,
				/* translators: %d: number of nominations changed. */
				'done'       => __( '%d stages saved', 'whoiswho' ),
				'fields'     => static fn (): string => self::value_field( __( 'Stage', 'whoiswho' ), AwardsTables::STAGES ),
				'handler'    => static function ( int $id, Request $request ) use ( $service ): bool {
					$service->set_stage( $id, $request->string( 'value' ) );
					return true;
				},
			),
			'status'           => array(
				'label'      => __( 'Set status', 'whoiswho' ),
				'capability' => NominationsScreen::CAP,
				/* translators: %d: number of nominations changed. */
				'done'       => __( '%d statuses saved', 'whoiswho' ),
				'fields'     => static fn (): string => self::value_field( __( 'Status', 'whoiswho' ), AwardsTables::STATUSES ),
				'handler'    => static function ( int $id, Request $request ) use ( $service ): bool {
					$service->set_status( $id, $request->string( 'value' ) );
					return true;
				},
			),
			'remove'           => array(
				'label'       => __( 'Remove', 'whoiswho' ),
				'capability'  => NominationsScreen::CAP,
				'destructive' => true,
				/* translators: %d: number of nominations removed. */
				'done'        => __( '%d removed', 'whoiswho' ),
				// The confirmation step is the removal confirmation: the same token the single Remove asks for.
				'handler'     => static function ( int $id ) use ( $service ): bool {
					$service->remove( $id, $service->confirmation_token( $id ) );
					return true;
				},
			),
			'email_nomination' => array(
				'label'      => __( 'Send nomination email', 'whoiswho' ),
				'capability' => NominationsScreen::CAP,
				/* translators: %d: number of emails queued. */
				'done'       => __( '%d nomination emails queued', 'whoiswho' ),
				'handler'    => static function ( int $id ) use ( $emails ): bool {
					$emails->send( $id, NominationEmails::KIND_NOMINATION );
					return true;
				},
			),
			'email_winner'     => array(
				'label'      => __( 'Send winner email', 'whoiswho' ),
				'capability' => NominationsScreen::CAP,
				/* translators: %d: number of emails queued. */
				'done'       => __( '%d winner emails queued', 'whoiswho' ),
				'handler'    => static function ( int $id ) use ( $emails ): bool {
					$emails->send( $id, NominationEmails::KIND_WINNER );
					return true;
				},
			),
		);
	}

	/**
	 * The shared Stage or Status choice of the confirmation step.
	 *
	 * @param string   $label  Label.
	 * @param string[] $values Values.
	 */
	private static function value_field( string $label, array $values ): string {
		$options = array();
		foreach ( $values as $value ) {
			$options[ $value ] = NominationsScreen::label( $value );
		}
		return Form::select(
			'value',
			$label,
			$options,
			'',
			array(
				'required' => true,
				'help'     => __( 'The same value is set on every nomination listed above; each one still passes its own checks.', 'whoiswho' ),
			)
		);
	}
}
