<?php
/**
 * The Award categories admin screen (REQ-200, REQ-266): every category in one list, with a tab per award group (All first) and a
 * Group column, and one "Add a category" form with a Group choice. No eligibility or criteria field lives here; that text is page
 * copy. Needs wiw_manage_awards; every post is nonce-checked by ActionGuard. The list is the shared staff list table
 * (CategoriesTable, REQ-275) with row quick actions and bulk Archive, Restore and Remove. The award groups themselves are managed
 * on their own Award groups screen (AwardGroupsScreen, Administrator only), linked from the title.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Awards;

use WhoIsWho\Core\Platform\Admin\ActionGuard;
use WhoIsWho\Core\Platform\Admin\Request;
use WhoIsWho\Core\Platform\Admin\ScreenRegistry;
use WhoIsWho\Core\Platform\Admin\Ui\Form;
use WhoIsWho\Core\Platform\Admin\Ui\ListTable;

/**
 * Categories screen.
 */
final class CategoriesScreen {

	public const SCREEN = 'wiw-award-categories';
	public const ACTION = 'wiw_award_category';
	public const CAP    = 'wiw_manage_awards';
	public const OPS    = array( 'add', 'rename', 'up', 'down', 'archive', 'restore', 'remove' );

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
				AwardGroupsScreen::register( $registry );
				$registry->hook();
				ActionGuard::register(
					self::ACTION,
					self::CAP,
					static function ( Request $request ): void {
						$screen = new self( CategoryService::for_site() );
						$group  = $screen->group_of( $request );
						$notice = $screen->handle( $request );
						$args   = array( 'wiw_notice' => rawurlencode( $notice ) );
						if ( '' !== $group ) {
							$args['group'] = $group;
						}
						wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . self::SCREEN ) ) );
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
	 * The group a category operation belongs to, so the screen comes back on that group's tab.
	 *
	 * @param Request $request Request.
	 */
	public function group_of( Request $request ): string {
		if ( 'add' === $request->string( 'op' ) ) {
			return sanitize_key( $request->string( 'group' ) );
		}
		$row = $this->categories->find( $request->int( 'category_id' ) );
		return null === $row ? '' : (string) $row['group_key'];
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
	 */
	private function hidden( string $op, array $fields ): string {
		$out  = '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		$out .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( ActionGuard::nonce_for( self::ACTION ) ) . '" />';
		$out .= '<input type="hidden" name="op" value="' . esc_attr( $op ) . '" />';
		foreach ( $fields as $name => $value ) {
			$out .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
		return $out;
	}

	/**
	 * The screen markup: the title (with "Manage award groups" for a user who may), the notice, the rename card when a Rename row
	 * action asked for it, the "Add a category" card, the group tabs and the one categories list. A confirmation step of the list
	 * shows on its own.
	 *
	 * @param string       $notice  Message to show after an action.
	 * @param Request|null $request Request: the group tab, rename, and the list's notice and confirmation step.
	 * @throws \DomainException When the user may not manage awards.
	 */
	public function html( string $notice = '', ?Request $request = null ): string {
		if ( ! current_user_can( self::CAP ) ) {
			throw new \DomainException( 'You are not allowed to manage award categories.' );
		}
		$request = $request ?? new Request( array() );
		$out     = '<div class="wrap wiw-staff wiw-award-categories-screen"><h1 class="wp-heading-inline">' . esc_html__( 'Award categories', 'whoiswho' ) . '</h1>';
		if ( current_user_can( AwardGroupsScreen::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- listed in config/capabilities.php.
			$out .= ' <a class="page-title-action" href="' . esc_url( AwardGroupsScreen::url() ) . '">' . esc_html__( 'Manage award groups', 'whoiswho' ) . '</a>';
		}
		$out .= '<hr class="wp-header-end" />';
		if ( '' !== $notice ) {
			$out .= '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		if ( '' !== $request->string( ListTable::STEP_ACTION ) ) {
			return $out . ( new CategoriesTable( '', $this->categories ) )->html( $request ) . '</div>';
		}
		$grouped = $this->categories->grouped( true, true );
		$tab     = sanitize_key( $request->string( 'group' ) );
		if ( ! isset( $grouped[ $tab ] ) ) {
			$tab = '';
		}
		$out .= '<p class="wiw-lead">' . esc_html__( 'Each category sits in one award group. A category with nominations cannot be removed; archive it instead. Eligibility and judging criteria are page copy, edited in the page editor.', 'whoiswho' ) . '</p>';
		$out .= $this->rename_html( $request->int( 'rename' ) );
		$out .= $this->add_html( $grouped, $tab );
		$out .= $this->tabs_html( $grouped, $tab );
		$list = new Request( array_filter( array( ListTable::NOTICE_VAR => $request->string( ListTable::NOTICE_VAR ) ) ) );
		return $out . ( new CategoriesTable( $tab, $this->categories, true ) )->html( $list ) . '</div>';
	}

	/**
	 * The "Add a category" card: the category name and its award group (active groups only; the current tab's group first
	 * chosen).
	 *
	 * @param array<string, array{label: string, archived: bool, categories: array<int, array<string, mixed>>}> $grouped Groups.
	 * @param string                                                                                            $tab     Current tab.
	 */
	private function add_html( array $grouped, string $tab ): string {
		$options = array();
		foreach ( $grouped as $key => $group ) {
			if ( ! $group['archived'] ) {
				$options[ (string) $key ] = (string) $group['label'];
			}
		}
		if ( array() === $options ) {
			return '';
		}
		$add  = Form::open( $this->hidden( 'add', array() ), array( 'class' => 'wiw-inline-fields wiw-add-category' ) );
		$add .= Form::text(
			'title',
			__( 'Category name', 'whoiswho' ),
			'',
			array(
				'id'        => 'wiw-f-title',
				'maxlength' => CategoryService::MAX_TITLE,
				'required'  => true,
			)
		);
		$add .= Form::select(
			'group',
			__( 'Award group', 'whoiswho' ),
			$options,
			isset( $options[ $tab ] ) ? $tab : '',
			array(
				'id'          => 'wiw-f-group',
				'placeholder' => __( 'Choose a group', 'whoiswho' ),
				'required'    => true,
			)
		);
		$add .= '<div class="wiw-inline-fields__action"><button type="submit" class="button button-primary">' . esc_html__( 'Add category', 'whoiswho' ) . '</button></div></form>';
		return Form::section( __( 'Add a category', 'whoiswho' ), $add, array( 'id' => 'wiw-add-category' ) );
	}

	/**
	 * The group tabs: All, then each group with its number of categories (archived groups marked).
	 *
	 * @param array<string, array{label: string, archived: bool, categories: array<int, array<string, mixed>>}> $grouped Groups.
	 * @param string                                                                                            $tab     Current tab.
	 */
	private function tabs_html( array $grouped, string $tab ): string {
		$total = 0;
		$items = array();
		foreach ( $grouped as $key => $group ) {
			$count  = count( $group['categories'] );
			$total += $count;
			/* translators: %s: award group name. */
			$label   = $group['archived'] ? sprintf( __( '%s (archived)', 'whoiswho' ), (string) $group['label'] ) : (string) $group['label'];
			$items[] = $this->tab( add_query_arg( 'group', (string) $key, CategoriesTable::screen_url() ), $label, $count, $tab === $key );
		}
		array_unshift( $items, $this->tab( CategoriesTable::screen_url(), __( 'All', 'whoiswho' ), $total, '' === $tab ) );
		return '<nav aria-label="' . esc_attr__( 'Award groups', 'whoiswho' ) . '"><ul class="subsubsub wiw-group-tabs">' . implode( ' | ', $items ) . '</ul></nav><br class="clear" />';
	}

	/**
	 * One tab.
	 *
	 * @param string $url     Address.
	 * @param string $label   Words.
	 * @param int    $count   Categories.
	 * @param bool   $current Whether it is the open tab.
	 */
	private function tab( string $url, string $label, int $count, bool $current ): string {
		return '<li><a href="' . esc_url( $url ) . '"' . ( $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . ' <span class="count">(' . esc_html( (string) $count ) . ')</span></a></li>';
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
