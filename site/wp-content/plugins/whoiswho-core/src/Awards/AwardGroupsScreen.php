<?php
/**
 * The Award groups admin screen (REQ-200, REQ-266): its own page under Awards, for the Administrator only
 * (wiw_manage_award_groups). One row per group with its name (renamed in place), its current categories (a link to the Award
 * categories screen filtered to that group), its state, Move up and Move down, and Archive or Restore; then an Add group form.
 * Every control posts to one guarded action, is validated by AwardGroupValidator and calls AwardGroups, which checks the
 * capability again and writes the audit row. A group with current categories cannot be archived. The categories themselves are
 * managed on the Award categories screen.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Awards;

use WhoIsWho\Core\Awards\Admin\AwardGroupValidator;
use WhoIsWho\Core\Platform\Admin\ActionGuard;
use WhoIsWho\Core\Platform\Admin\Request;
use WhoIsWho\Core\Platform\Admin\ScreenRegistry;
use WhoIsWho\Core\Platform\Admin\Ui\Form;
use WhoIsWho\Core\Platform\Admin\Ui\ListTable;
use WhoIsWho\Core\Platform\Forms\FormInput;

/**
 * Award groups screen.
 */
final class AwardGroupsScreen {

	public const SCREEN = 'wiw-award-groups';
	public const ACTION = 'wiw_award_group';
	public const CAP    = AwardGroups::CAP;

	/**
	 * Service.
	 *
	 * @var CategoryService
	 */
	private CategoryService $categories;

	/**
	 * Constructor.
	 *
	 * @param CategoryService $categories Service.
	 */
	public function __construct( CategoryService $categories ) {
		$this->categories = $categories;
	}

	/**
	 * Register the screen (called by CategoriesScreen right after its own, so it follows it in the menu) and the action.
	 *
	 * @param ScreenRegistry $registry Registry.
	 */
	public static function register( ScreenRegistry $registry ): void {
		$registry->register(
			self::SCREEN,
			__( 'Award groups', 'whoiswho' ),
			self::CAP,
			static function (): void {
				$request = Request::from_globals();
				echo ( new self( CategoryService::for_site() ) )->html( $request->string( 'wiw_notice' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped while the markup is built.
			},
			false,
			'awards'
		);
		ActionGuard::register(
			self::ACTION,
			self::CAP,
			static function ( Request $request ): void {
				$notice = ( new self( CategoryService::for_site() ) )->handle( $request );
				wp_safe_redirect( add_query_arg( 'wiw_notice', rawurlencode( $notice ), self::url() ) );
				exit;
			}
		);
	}

	/**
	 * The address of the screen.
	 */
	public static function url(): string {
		return add_query_arg( 'page', self::SCREEN, admin_url( 'admin.php' ) );
	}

	/**
	 * Run one award group operation (the capability and the nonce already checked by ActionGuard; AwardGroups checks the
	 * capability again and audits).
	 *
	 * @param Request $request Request.
	 * @return string Message for the person.
	 */
	public function handle( Request $request ): string {
		$result = ( new AwardGroupValidator() )->validate(
			new FormInput(
				array(
					'op'    => $request->string( 'op' ),
					'group' => $request->string( 'group' ),
					'title' => $request->string( 'title' ),
				)
			)
		);
		if ( ! $result->is_valid() ) {
			return isset( $result->errors()['title'] ) ? 'Give the award group a name of up to 120 characters.' : 'Nothing was changed.';
		}
		$groups = $this->categories->groups();
		$slug   = $result->value( 'group' );
		try {
			switch ( $result->value( 'op' ) ) {
				case 'add':
					$groups->add( $result->value( 'title' ) );
					return 'Award group added.';
				case 'rename':
					$groups->rename( $slug, $result->value( 'title' ) );
					return 'Award group renamed.';
				case 'up':
				case 'down':
					$groups->move( $slug, 'up' === $result->value( 'op' ) ? -1 : 1 );
					return 'Order saved.';
				case 'archive':
				case 'restore':
					$groups->archive( $slug, 'archive' === $result->value( 'op' ) );
					return 'archive' === $result->value( 'op' ) ? 'Award group archived.' : 'Award group restored.';
			}
		} catch ( \DomainException $refusal ) {
			return $refusal->getMessage();
		} catch ( \RuntimeException $failure ) {
			return $failure->getMessage();
		}//end try
		return 'Nothing was changed.';
	}

	/**
	 * The hidden fields of one form.
	 *
	 * @param string               $op     Operation, or empty when the button carries it.
	 * @param array<string, mixed> $fields Hidden fields.
	 */
	private function hidden( string $op, array $fields = array() ): string {
		$out  = '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		$out .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( ActionGuard::nonce_for( self::ACTION ) ) . '" />';
		if ( '' !== $op ) {
			$out .= '<input type="hidden" name="op" value="' . esc_attr( $op ) . '" />';
		}
		foreach ( $fields as $name => $value ) {
			$out .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
		return $out;
	}

	/**
	 * The screen markup: the groups table, then the Add group card. Each row's controls post through small forms printed after
	 * the table (the HTML form attribute links them), so no form sits inside another.
	 *
	 * @param string $notice Message to show after an action.
	 * @throws \DomainException When the user may not manage award groups.
	 */
	public function html( string $notice = '' ): string {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- listed in config/capabilities.php.
			throw new \DomainException( 'You are not allowed to manage award groups.' );
		}
		$groups = $this->categories->groups();
		$out    = '<div class="wrap wiw-staff wiw-award-groups-screen"><h1 class="wp-heading-inline">' . esc_html__( 'Award groups', 'whoiswho' ) . '</h1>';
		$out   .= ' <a class="page-title-action" href="' . esc_url( CategoriesTable::screen_url() ) . '">' . esc_html__( 'Award categories', 'whoiswho' ) . '</a><hr class="wp-header-end" />';
		if ( '' !== $notice ) {
			$out .= '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		$out .= '<p class="wiw-lead">' . esc_html__( 'Award groups hold the award categories. Public pages show the active groups in this order. Renaming keeps the group\'s address and its categories. A group with current categories cannot be archived.', 'whoiswho' ) . '</p>';
		if ( ! $groups->stored() ) {
			$out .= '<div class="notice notice-warning inline"><p>' . esc_html__( 'These are the five starting groups. They can be changed once the database update has run (Setup > Update the database).', 'whoiswho' ) . '</p></div>';
		}
		$forms = array();
		$all   = $groups->all();
		$count = count( $all );
		$rows  = '';
		foreach ( $all as $i => $group ) {
			$slug    = $group['slug'];
			$dom     = 'wiw-group-' . sanitize_key( $slug );
			$current = $groups->current_categories( $slug );
			$forms[] = '<form id="' . esc_attr( $dom . '-rename' ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wiw-control-form">' . $this->hidden( 'rename', array( 'group' => $slug ) ) . '</form>';
			$forms[] = '<form id="' . esc_attr( $dom . '-op' ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wiw-control-form">' . $this->hidden( '', array( 'group' => $slug ) ) . '</form>';
			/* translators: %s: award group name. */
			$name_label = sprintf( __( 'Name of %s', 'whoiswho' ), $group['title'] );
			$name       = '<span class="wiw-inline-choice"><input type="text" name="title" form="' . esc_attr( $dom . '-rename' ) . '" class="wiw-input" value="' . esc_attr( $group['title'] ) . '" maxlength="' . esc_attr( (string) AwardGroups::MAX_TITLE ) . '" aria-label="' . esc_attr( $name_label ) . '" required="required" /> <button type="submit" form="' . esc_attr( $dom . '-rename' ) . '" class="button button-small">' . esc_html__( 'Rename', 'whoiswho' ) . '</button></span>';
			$ops        = '';
			if ( $i > 0 ) {
				/* translators: %s: award group name. */
				$ops .= '<button type="submit" form="' . esc_attr( $dom . '-op' ) . '" name="op" value="up" class="button button-small" aria-label="' . esc_attr( sprintf( __( 'Move %s up', 'whoiswho' ), $group['title'] ) ) . '">' . esc_html__( 'Up', 'whoiswho' ) . '</button> ';
			}
			if ( $i < $count - 1 ) {
				/* translators: %s: award group name. */
				$ops .= '<button type="submit" form="' . esc_attr( $dom . '-op' ) . '" name="op" value="down" class="button button-small" aria-label="' . esc_attr( sprintf( __( 'Move %s down', 'whoiswho' ), $group['title'] ) ) . '">' . esc_html__( 'Down', 'whoiswho' ) . '</button> ';
			}
			if ( $group['archived'] ) {
				/* translators: %s: award group name. */
				$ops .= '<button type="submit" form="' . esc_attr( $dom . '-op' ) . '" name="op" value="restore" class="button button-small" aria-label="' . esc_attr( sprintf( __( 'Restore %s', 'whoiswho' ), $group['title'] ) ) . '">' . esc_html__( 'Restore', 'whoiswho' ) . '</button>';
			} elseif ( $current > 0 ) {
				$ops .= '<span class="wiw-awards-note">' . esc_html__( 'Archive its categories first to archive it', 'whoiswho' ) . '</span>';
			} else {
				/* translators: %s: award group name. */
				$ops .= '<button type="submit" form="' . esc_attr( $dom . '-op' ) . '" name="op" value="archive" class="button button-small" aria-label="' . esc_attr( sprintf( __( 'Archive %s', 'whoiswho' ), $group['title'] ) ) . '">' . esc_html__( 'Archive', 'whoiswho' ) . '</button>';
			}
			/* translators: 1: number of categories, 2: award group name. */
			$link_label = sprintf( _n( '%1$d current category in %2$s: show it', '%1$d current categories in %2$s: show them', $current, 'whoiswho' ), $current, $group['title'] );
			$link       = '<a href="' . esc_url( add_query_arg( 'group', $slug, CategoriesTable::screen_url() ) ) . '" aria-label="' . esc_attr( $link_label ) . '">' . esc_html( (string) $current ) . '</a>';
			$state      = $group['archived'] ? ListTable::pill( __( 'Archived', 'whoiswho' ), 'neutral' ) : ListTable::pill( __( 'Active', 'whoiswho' ), 'success' );
			$rows      .= '<tr data-group="' . esc_attr( $slug ) . '"><td>' . $name . '</td><td>' . $link . '</td><td>' . $state . '</td><td><span class="wiw-inline-choice">' . $ops . '</span></td></tr>';
		}//end foreach
		$table  = '<div class="wiw-awards-scroll"><table class="widefat striped wiw-groups-table"><caption class="screen-reader-text">' . esc_html__( 'Award groups in their order', 'whoiswho' ) . '</caption><thead><tr>';
		$table .= '<th scope="col">' . esc_html__( 'Group', 'whoiswho' ) . '</th><th scope="col">' . esc_html__( 'Current categories', 'whoiswho' ) . '</th><th scope="col">' . esc_html__( 'State', 'whoiswho' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'whoiswho' ) . '</th>';
		$table .= '</tr></thead><tbody>' . $rows . '</tbody></table></div><div class="wiw-control-forms">' . implode( '', $forms ) . '</div>';
		$out   .= Form::section( __( 'Groups', 'whoiswho' ), $table, array( 'id' => 'wiw-award-groups' ) );
		$add    = Form::open( $this->hidden( 'add' ), array( 'class' => 'wiw-inline-fields wiw-add-group' ) );
		$add   .= Form::text(
			'title',
			__( 'Name', 'whoiswho' ),
			'',
			array(
				'id'        => 'wiw-f-group-title',
				'maxlength' => AwardGroups::MAX_TITLE,
			)
		);
		$add   .= '<div class="wiw-inline-fields__action"><button type="submit" class="button button-primary">' . esc_html__( 'Add group', 'whoiswho' ) . '</button></div></form>';
		$out   .= Form::section( __( 'Add an award group', 'whoiswho' ), $add, array( 'id' => 'wiw-add-award-group' ) );
		return $out . '</div>';
	}
}
