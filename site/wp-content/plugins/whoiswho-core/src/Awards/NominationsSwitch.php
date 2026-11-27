<?php
/**
 * The Nominations on/off switch: the one feature flag (REQ-194, REQ-259). Only an Administrator changes it; an Editor sees the
 * state read-only (REQ-267). The value lives in the settings service, which audits every change.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

namespace WhoIsWho\Core\Awards;

use WhoIsWho\Core\Platform\Admin\ActionGuard;
use WhoIsWho\Core\Platform\Admin\Request;
use WhoIsWho\Core\Platform\Admin\Ui\Form;
use WhoIsWho\Core\Platform\Admin\Ui\ListTable;
use WhoIsWho\Core\Platform\Admin\ScreenRegistry;
use WhoIsWho\Core\Platform\Settings\SettingsService;

/**
 * Nominations switch.
 */
final class NominationsSwitch {

	public const SCREEN     = 'wiw-nominations';
	public const ACTION     = 'wiw_toggle_nominations';
	public const TOGGLE_CAP = 'wiw_toggle_nominations';
	public const SCREEN_CAP = 'wiw_manage_awards';

	/**
	 * Settings.
	 *
	 * @var SettingsService
	 */
	private SettingsService $settings;

	/**
	 * Constructor.
	 *
	 * @param SettingsService $settings Settings service.
	 */
	public function __construct( SettingsService $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register the screen and the toggle action.
	 */
	public static function hooks(): void {
		add_action( 'init', array( self::class, 'register_admin' ), 1 );
	}

	/**
	 * Register the screen and the action, in the admin only.
	 */
	public static function register_admin(): void {
		if ( ! is_admin() ) {
			return;
		}
		$registry = ScreenRegistry::shared();
		$registry->register(
			self::SCREEN,
			__( 'Nominations', 'whoiswho' ),
			self::SCREEN_CAP,
			static function (): void {
				( new NominationsScreen( new self( SettingsService::for_site() ), NominationService::for_site() ) )->render();
			},
			false,
			'awards'
		);
		Admin\AddProfileForm::register_screen( $registry );
		$registry->hook();
		ActionGuard::register(
			self::ACTION,
			self::TOGGLE_CAP,
			static function ( Request $request ): void {
				( new self( SettingsService::for_site() ) )->handle( $request );
			}
		);
	}

	/**
	 * Whether Nominations is on.
	 */
	public function is_on(): bool {
		return $this->settings->nominations_enabled();
	}

	/**
	 * Turn Nominations on or off. Needs the toggle capability and is audited by the settings service.
	 *
	 * @param bool   $on     New state.
	 * @param string $reason Optional reason for the audit row.
	 * @throws \DomainException When the user may not change it.
	 */
	public function apply( bool $on, string $reason = '' ): void {
		$this->settings->set( SettingsService::NOMINATIONS_ENABLED, $on, $reason );
	}

	/**
	 * The admin post handler (capability and nonce already checked by ActionGuard).
	 *
	 * @param Request $request Request.
	 */
	public function handle( Request $request ): void {
		$this->apply( '1' === $request->string( 'state' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SCREEN ) );
		exit;
	}

	/**
	 * The screen markup. The form appears only for a user who can toggle.
	 *
	 * @param bool|null $on State to show; the stored state when null.
	 */
	public function html( ?bool $on = null ): string {
		return '<div class="wrap wiw-staff"><h1>' . esc_html__( 'Nominations', 'whoiswho' ) . '</h1>' . $this->body_html( $on ) . '</div>';
	}

	/**
	 * The Nominations page card: a switch, on while the public Nominate page takes nominations. For an Administrator it is a
	 * button with role="switch" that posts the other state at once (no reason is asked; the settings service still audits the
	 * change); anyone else sees it read-only.
	 *
	 * @param bool|null $on State to show; the stored state when null.
	 */
	public function body_html( ?bool $on = null ): string {
		$on    = $on ?? $this->is_on();
		$state = $on ? __( 'On: the public Nominate page takes nominations.', 'whoiswho' ) : __( 'Off: the public Nominate page is closed.', 'whoiswho' );
		$args  = array(
			'id'    => 'wiw-nominations-switch',
			'class' => 'wiw-switch-card',
		);
		$track = '<span class="wiw-awards-switch__track" aria-hidden="true"><span class="wiw-awards-switch__thumb"></span></span>';
		$text  = '<span class="wiw-awards-switch__text">' . esc_html__( 'Nominations page', 'whoiswho' ) . '</span>';
		$line  = '<p class="wiw-switch-state" id="wiw-nominations-state">' . esc_html( $state ) . '</p>';
		if ( ! current_user_can( self::TOGGLE_CAP ) ) {
			$switch = '<span class="wiw-awards-switch wiw-awards-switch--static" role="switch" aria-checked="' . ( $on ? 'true' : 'false' ) . '" aria-readonly="true" aria-describedby="wiw-nominations-state">' . $track . $text . '</span>';
			return Form::section( __( 'Nominations page', 'whoiswho' ), $switch . $line . '<p class="wiw-help">' . esc_html__( 'Only an Administrator can change this.', 'whoiswho' ) . '</p>', $args );
		}
		$hidden = '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />'
			. '<input type="hidden" name="_wpnonce" value="' . esc_attr( ActionGuard::nonce_for( self::ACTION ) ) . '" />';
		$switch = '<button type="submit" name="state" value="' . ( $on ? '0' : '1' ) . '" class="wiw-awards-switch wiw-nominations-switch" role="switch" aria-checked="' . ( $on ? 'true' : 'false' ) . '" aria-describedby="wiw-nominations-state">' . $track . $text . '</button>';
		$out    = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wiw-switch-form">' . $hidden . $switch . '</form>';
		return Form::section( __( 'Nominations page', 'whoiswho' ), $out . $line, $args );
	}

	/**
	 * Print the screen.
	 */
	public function render(): void {
		echo $this->html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped while the markup is built.
	}
}
