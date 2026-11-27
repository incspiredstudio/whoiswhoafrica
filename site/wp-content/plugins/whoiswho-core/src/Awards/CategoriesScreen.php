<?php
/**
 * The Award categories admin screen (REQ-200, REQ-266): categories under the award groups, and nothing else. No eligibility or
 * criteria field lives here; that text is page copy. Needs wiw_manage_awards; every post is nonce-checked by ActionGuard. Each
 * group is a shared staff list table (CategoriesTable, REQ-275) with row quick actions and bulk Archive, Restore and Remove.
 *
 * An Administrator (wiw_manage_award_groups) also gets the "Award groups" card at the top: add, rename, move up or down, archive
 * and restore a group. Those controls post to their own guarded action, are validated by AwardGroupValidator and call AwardGroups,
 * which checks the capability again and writes the audit row. A group with current categories cannot be archived. Editors manage
 * the categories inside the groups and see no group controls. Groups come from AwardGroups (the five seeded ones until the
 * database update has run).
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
 * Categories screen.
 */
final class CategoriesScreen {

	public const SCREEN       = 'wiw-award-categories';
	public const ACTION       = 'wiw_award_category';
	public const CAP          = 'wiw_manage_awards';
	public const OPS          = array( 'add', 'rename', 'up', 'down', 'archive', 'restore', 'remove' );
	public const GROUP_ACTION = 'wiw_award_group';
	public const GROUP_CAP    = AwardGroups::CAP;

	/**
	 * Service.
	 *
	 * @var CategoryService
	 */
	private CategoryService $categories;

	/**
	 * The per-row group control forms, printed after the groups table.
	 *
	 * @var array<int, string>
	 */
	private array $group_forms = array();

	/**
	 * Constructor.
	 *
	 * @param CategoryService $categories Service.
	 */
	public function __construct( CategoryService $categories ) {
		$this->categories = $categories;
	}

	/**
	 * Register the screen and the actions, in the admin only.
	 */
	public static function hooks(): void {
		add_action(
			'init',
			static function (): void {
				if ( ! is_admin() ) {
					return;
				}
				$registry = ScreenRegistry::shared();
				$registry->register(
					self::SCREEN,
					__( 'Award categories', 'whoiswho' ),
					self::CAP,
					static function (): void {
						( new self( CategoryService::for_site() ) )->render();
					},
					false,
					'awards'
				);
				$registry->hook();
				ActionGuard::register(
					self::ACTION,
					self::CAP,
					static function ( Request $request ): void {
						$notice = ( new self( CategoryService::for_site() ) )->handle( $request );
						wp_safe_redirect( add_query_arg( 'wiw_notice', rawurlencode( $notice ), admin_url( 'admin.php?page=' . self::SCREEN ) ) );
						exit;
					}
				);
				ActionGuard::register(
					self::GROUP_ACTION,
					self::GROUP_CAP,
					static function ( Request $request ): void {
						$notice = ( new self( CategoryService::for_site() ) )->handle_group( $request );
						wp_safe_redirect( add_query_arg( 'wiw_notice', rawurlencode( $notice ), admin_url( 'admin.php?page=' . self::SCREEN ) ) . '#wiw-award-groups' );
						exit;
					}
				);
				CategoriesTable::register_bulk_handler();
			},
			1
		);
	}

	/**
	 * Run one operation (capability and nonce already checked by ActionGuard; the service checks the capability again).
	 *
	 * @param Request $request Request.
	 * @return string Message for the person.
	 */
	public function handle( Request $request ): string {
		$op = $request->string( 'op' );
		$id = $request->int( 'category_id' );
		try {
			switch ( $op ) {
				case 'add':
					$this->categories->add( $request->string( 'group' ), $request->string( 'title' ) );
					return 'Category added.';
				case 'rename':
					$this->categories->rename( $id, $request->string( 'title' ) );
					return 'Category renamed.';
				case 'up':
				case 'down':
					$this->move( $id, 'up' === $op ? -1 : 1 );
					return 'Order saved.';
				case 'archive':
				case 'restore':
					$this->categories->archive( $id, 'archive' === $op );
					return 'archive' === $op ? 'Category archived.' : 'Category restored.';
				case 'remove':
					$this->categories->remove( $id );
					return 'Category removed.';
			}
		} catch ( \DomainException $refusal ) {
			return $refusal->getMessage();
		}//end try
		return 'Nothing was changed.';
	}

	/**
	 * Run one award group operation (wiw_manage_award_groups and the nonce already checked by ActionGuard; AwardGroups checks the
	 * capability again and audits).
	 *
	 * @param Request $request Request.
	 * @return string Message for the person.
	 */
	public function handle_group( Request $request ): string {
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
	 * Move a category one place within its group.
	 *
	 * @param int $id    Category.
	 * @param int $delta -1 up, 1 down.
	 * @throws \DomainException When the category is unknown.
	 */
	private function move( int $id, int $delta ): void {
		$row = $this->categories->find( $id );
		if ( null === $row ) {
			throw new \DomainException( 'That category does not exist.' );
		}
		$ids = array_column( $this->categories->in_group( (string) $row['group_key'], true ), 'id' );
		$at  = array_search( $id, $ids, true );
		$to  = false === $at ? -1 : $at + $delta;
		if ( $to < 0 || $to >= count( $ids ) ) {
			return;
		}
		$swap       = $ids[ $to ];
		$ids[ $to ] = $id;
		$ids[ $at ] = $swap;
		$this->categories->reorder( (string) $row['group_key'], $ids );
	}

	/**
	 * The hidden fields of one operation's form.
	 *
	 * @param string               $op     Operation.
	 * @param array<string, mixed> $fields Hidden fields.
	 * @param string               $action Guarded action; the category action by default.
	 */
	private function hidden( string $op, array $fields, string $action = self::ACTION ): string {
		$out  = '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		$out .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( ActionGuard::nonce_for( $action ) ) . '" />';
		$out .= '<input type="hidden" name="op" value="' . esc_attr( $op ) . '" />';
		foreach ( $fields as $name => $value ) {
			$out .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
		return $out;
	}

	/**
	 * The screen markup: the Award groups card for a user who may manage groups, then one card per award group, each with its
	 * categories table and an Add category form (none for an archived group), and the rename card when a Rename row action asked
	 * for it. A confirmation step of a table shows on its own.
	 *
	 * @param string       $notice  Message to show after an action.
	 * @param Request|null $request Request: rename, and the tables' notice and confirmation step.
	 * @throws \DomainException When the user may not manage awards.
	 */
	public function html( string $notice = '', ?Request $request = null ): string {
		if ( ! current_user_can( self::CAP ) ) {
			throw new \DomainException( 'You are not allowed to manage award categories.' );
		}
		$request = $request ?? new Request( array() );
		$out     = '<div class="wrap wiw-staff"><h1>' . esc_html__( 'Award categories', 'whoiswho' ) . '</h1>';
		if ( '' !== $notice ) {
			$out .= '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		if ( '' !== $request->string( ListTable::STEP_ACTION ) ) {
			return $out . ( new CategoriesTable( '', $this->categories ) )->html( $request ) . '</div>';
		}
		$out .= '<p class="wiw-lead">' . esc_html__( 'Categories sit under the award groups. A category with nominations cannot be removed; archive it instead. Eligibility and judging criteria are page copy, edited in the page editor.', 'whoiswho' ) . '</p>';
		if ( current_user_can( self::GROUP_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- listed in config/capabilities.php.
			$out .= $this->groups_html();
		}
		$out .= $this->rename_html( $request->int( 'rename' ) );
		$list = new Request( array_filter( array( ListTable::NOTICE_VAR => $request->string( ListTable::NOTICE_VAR ) ) ) );
		foreach ( $this->categories->grouped( true, true ) as $key => $group ) {
			$body = ( new CategoriesTable( (string) $key, $this->categories ) )->html( $list );
			if ( ! $group['archived'] ) {
				$add   = Form::open( $this->hidden( 'add', array( 'group' => $key ) ), array( 'class' => 'wiw-inline-fields wiw-add-category' ) );
				$add  .= Form::text(
					'title',
					__( 'New category', 'whoiswho' ),
					'',
					array(
						'id'        => 'wiw-f-title-' . sanitize_key( (string) $key ),
						'maxlength' => CategoryService::MAX_TITLE,
					)
				);
				$add  .= '<div class="wiw-inline-fields__action"><button type="submit" class="button">' . esc_html__( 'Add category', 'whoiswho' ) . '</button></div></form>';
				$body .= Form::section(
					__( 'Add a category', 'whoiswho' ),
					$add,
					array(
						'level' => 3,
						'class' => 'wiw-card--inset',
					)
				);
			}//end if
			/* translators: %s: award group name. */
			$title = $group['archived'] ? sprintf( __( '%s (archived group)', 'whoiswho' ), (string) $group['label'] ) : (string) $group['label'];
			$out  .= Form::section( $title, $body, array( 'id' => 'wiw-group-' . sanitize_key( (string) $key ) ) );
			// The list notice is shown once, above the first group.
			$list = new Request( array() );
		}//end foreach
		return $out . '</div>';
	}

	/**
	 * The Award groups card: one row per group with its name (renamed in place), its current categories, its state, Move up and
	 * Move down, and Archive or Restore; then an Add group form. Each row's controls post through small forms printed after the
	 * table (the HTML form attribute links them), so no form sits inside another.
	 */
	private function groups_html(): string {
		$groups            = $this->categories->groups();
		$this->group_forms = array();
		$all               = $groups->all();
		$count             = count( $all );
		$rows              = '';
		foreach ( $all as $i => $group ) {
			$slug                = $group['slug'];
			$dom                 = 'wiw-group-' . sanitize_key( $slug );
			$current             = $groups->current_categories( $slug );
			$rename              = $dom . '-rename';
			$this->group_forms[] = '<form id="' . esc_attr( $rename ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wiw-control-form">' . $this->hidden( 'rename', array( 'group' => $slug ), self::GROUP_ACTION ) . '</form>';
			$this->group_forms[] = '<form id="' . esc_attr( $dom . '-op' ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wiw-control-form"><input type="hidden" name="action" value="' . esc_attr( self::GROUP_ACTION ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( ActionGuard::nonce_for( self::GROUP_ACTION ) ) . '" /><input type="hidden" name="group" value="' . esc_attr( $slug ) . '" /></form>';
			/* translators: %s: award group name. */
			$name_label = sprintf( __( 'Name of %s', 'whoiswho' ), $group['title'] );
			$name       = '<span class="wiw-inline-choice"><input type="text" name="title" form="' . esc_attr( $rename ) . '" class="wiw-input" value="' . esc_attr( $group['title'] ) . '" maxlength="' . esc_attr( (string) AwardGroups::MAX_TITLE ) . '" aria-label="' . esc_attr( $name_label ) . '" required="required" /> <button type="submit" form="' . esc_attr( $rename ) . '" class="button button-small">' . esc_html__( 'Rename', 'whoiswho' ) . '</button></span>';
			$ops        = '';
			/* translators: %s: award group name. */
			$up = sprintf( __( 'Move %s up', 'whoiswho' ), $group['title'] );
			/* translators: %s: award group name. */
			$down = sprintf( __( 'Move %s down', 'whoiswho' ), $group['title'] );
			if ( $i > 0 ) {
				$ops .= '<button type="submit" form="' . esc_attr( $dom . '-op' ) . '" name="op" value="up" class="button button-small" aria-label="' . esc_attr( $up ) . '">' . esc_html__( 'Up', 'whoiswho' ) . '</button> ';
			}
			if ( $i < $count - 1 ) {
				$ops .= '<button type="submit" form="' . esc_attr( $dom . '-op' ) . '" name="op" value="down" class="button button-small" aria-label="' . esc_attr( $down ) . '">' . esc_html__( 'Down', 'whoiswho' ) . '</button> ';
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
			$state = $group['archived'] ? ListTable::pill( __( 'Archived', 'whoiswho' ), 'neutral' ) : ListTable::pill( __( 'Active', 'whoiswho' ), 'success' );
			$rows .= '<tr data-group="' . esc_attr( $slug ) . '"><td>' . $name . '</td><td>' . esc_html( (string) $current ) . '</td><td>' . $state . '</td><td><span class="wiw-inline-choice">' . $ops . '</span></td></tr>';
		}//end foreach
		$table  = '<div class="wiw-awards-scroll"><table class="widefat striped wiw-groups-table"><caption class="screen-reader-text">' . esc_html__( 'Award groups in their order', 'whoiswho' ) . '</caption><thead><tr>';
		$table .= '<th scope="col">' . esc_html__( 'Group', 'whoiswho' ) . '</th><th scope="col">' . esc_html__( 'Current categories', 'whoiswho' ) . '</th><th scope="col">' . esc_html__( 'State', 'whoiswho' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'whoiswho' ) . '</th>';
		$table .= '</tr></thead><tbody>' . $rows . '</tbody></table></div><div class="wiw-control-forms">' . implode( '', $this->group_forms ) . '</div>';
		$notice = $groups->stored() ? '' : '<p class="wiw-awards-note">' . esc_html__( 'These are the five starting groups. They can be changed once the database update has run (Setup > Update the database).', 'whoiswho' ) . '</p>';
		$add    = Form::open( $this->hidden( 'add', array(), self::GROUP_ACTION ), array( 'class' => 'wiw-inline-fields wiw-add-group' ) );
		$add   .= Form::text(
			'title',
			__( 'New award group', 'whoiswho' ),
			'',
			array(
				'id'        => 'wiw-f-group-title',
				'maxlength' => AwardGroups::MAX_TITLE,
			)
		);
		$add   .= '<div class="wiw-inline-fields__action"><button type="submit" class="button">' . esc_html__( 'Add group', 'whoiswho' ) . '</button></div></form>';
		return Form::section(
			__( 'Award groups', 'whoiswho' ),
			$notice . $table . Form::section(
				__( 'Add an award group', 'whoiswho' ),
				$add,
				array(
					'level' => 3,
					'class' => 'wiw-card--inset',
				)
			),
			array(
				'id'          => 'wiw-award-groups',
				'description' => __( 'Public pages show the active groups in this order. A group with current categories cannot be archived. Renaming keeps the group\'s address and categories.', 'whoiswho' ),
			)
		);
	}

	/**
	 * The rename card for one category.
	 *
	 * @param int $id Category, or 0 for none.
	 */
	private function rename_html( int $id ): string {
		$row = $id > 0 ? $this->categories->find( $id ) : null;
		if ( null === $row ) {
			return '';
		}
		$body  = Form::open( $this->hidden( 'rename', array( 'category_id' => $id ) ) );
		$body .= Form::text(
			'title',
			__( 'New name', 'whoiswho' ),
			(string) $row['title'],
			array(
				'id'        => 'wiw-f-rename-title',
				'maxlength' => CategoryService::MAX_TITLE,
				'required'  => true,
			)
		);
		$body .= Form::actions( '<button type="submit" class="button button-primary">' . esc_html__( 'Rename', 'whoiswho' ) . '</button> <a class="button" href="' . esc_url( CategoriesTable::screen_url() ) . '">' . esc_html__( 'Cancel', 'whoiswho' ) . '</a>' ) . '</form>';
		/* translators: %s: category name. */
		return Form::section( sprintf( __( 'Rename %s', 'whoiswho' ), (string) $row['title'] ), $body, array( 'id' => 'wiw-rename' ) );
	}

	/**
	 * Print the screen.
	 */
	public function render(): void {
		$request = Request::from_globals();
		echo $this->html( $request->string( 'wiw_notice' ), $request ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped while the markup is built.
	}
}
