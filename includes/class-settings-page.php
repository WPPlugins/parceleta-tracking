<?php
/**
 * WooCommerce → Parceleta.
 *
 * @package Parceleta
 */

namespace Parceleta;

defined( 'ABSPATH' ) || exit;

/** Connect, options, import and what is going on. */
final class Settings_Page {

	const SLUG    = 'parceleta';
	const OPTION  = 'parceleta_settings';
	const CAP     = 'manage_woocommerce';
	const ACTIONS = array( 'connect', 'disconnect', 'save', 'sync', 'import' );

	/** Everything a store can switch. */
	const DEFAULTS = array(
		'show_on_order'        => true,
		'show_in_emails'       => true,
		'complete_on_delivery' => false,
	);

	/** How far back the import looks, and how many parcels it takes at once. */
	const IMPORT_DAYS = 30;
	const IMPORT_MAX  = 500;

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PARCELETA_FILE ), array( __CLASS__, 'plugin_link' ) );
		foreach ( self::ACTIONS as $action ) {
			add_action( "admin_post_parceleta_$action", array( __CLASS__, 'handle' ) );
		}
	}

	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	public static function enabled( string $option ): bool {
		$saved = get_option( self::OPTION );
		return (bool) ( is_array( $saved ) && isset( $saved[ $option ] ) ? $saved[ $option ] : self::DEFAULTS[ $option ] );
	}

	public static function menu(): void {
		$hook = add_submenu_page( 'woocommerce', 'Parceleta', 'Parceleta', self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
		add_action( "load-$hook", array( __CLASS__, 'come_back' ) );
	}

	/** @param string[] $links Links on the Plugins screen. */
	public static function plugin_link( $links ): array {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'parceleta-tracking' ) ) );
		return $links;
	}

	public static function styles(): void {
		wp_register_style( 'parceleta-admin', plugins_url( 'assets/admin.css', PARCELETA_FILE ), array(), PARCELETA_VERSION );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads which screen is open.
		if ( isset( $_GET['page'] ) && self::SLUG === $_GET['page'] ) {
			wp_enqueue_style( 'parceleta-admin' );
		}
	}

	/** Suggested wording for the store's own privacy policy. */
	public static function privacy_text(): void {
		wp_add_privacy_policy_content(
			'Parceleta',
			wp_kses_post( wpautop( __( 'To show where parcels are, we send the tracking number, the carrier and the order number to parceleta.dev. We do not send names, addresses, email addresses or phone numbers.', 'parceleta-tracking' ) ) )
		);
	}

	/** Back from the approval page: ?code=…&state=… or ?error=…. The state proves that this person started it here. */
	public static function come_back(): void {
		Sync::ensure_scheduled();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- `state` is the one-time token here.
		if ( isset( $_GET['error'] ) ) {
			self::redirect( 'cancelled' );
		}
		if ( ! isset( $_GET['code'], $_GET['state'] ) || ! current_user_can( self::CAP ) ) {
			return;
		}
		$done = Connection::finish( sanitize_text_field( wp_unslash( $_GET['code'] ) ), sanitize_text_field( wp_unslash( $_GET['state'] ) ) );
		// phpcs:enable
		self::redirect( is_wp_error( $done ) ? 'failed' : 'connected', is_wp_error( $done ) ? $done->get_error_message() : '' );
	}

	/** The buttons of this page. */
	public static function handle(): void {
		$action = str_replace( 'admin_post_parceleta_', '', current_action() );
		check_admin_referer( "parceleta_$action" );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'parceleta-tracking' ), 403 );
		}
		switch ( $action ) {
			case 'connect':
				$obstacle = Connection::obstacle();
				if ( $obstacle ) {
					self::redirect( 'failed', $obstacle );
				}
				add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_approval_page' ) );
				wp_safe_redirect( Connection::start() );
				exit;
			case 'disconnect':
				Connection::disconnect();
				self::redirect( 'disconnected' );
				break;
			case 'save':
				$saved = array();
				foreach ( array_keys( self::DEFAULTS ) as $option ) {
					$saved[ $option ] = isset( $_POST[ $option ] );
				}
				update_option( self::OPTION, $saved );
				self::redirect( 'saved' );
				break;
			case 'sync':
				self::redirect( Sync::pull() ? 'synced' : 'failed' );
				break;
			case 'import':
				$orders = self::importable( self::credits_left() )['orders'];
				foreach ( $orders as $order_id ) {
					Sync::queue( $order_id, true );
				}
				self::redirect( 'importing' );
		}
	}

	/**
	 * The approval page is on parceleta.dev.
	 *
	 * @param string[] $hosts Hosts WordPress may redirect to.
	 */
	public static function allow_approval_page( $hosts ): array {
		$hosts[] = wp_parse_url( Client::dashboard_url(), PHP_URL_HOST );
		return $hosts;
	}

	/** @return never */
	private static function redirect( string $result, string $detail = '' ): void {
		set_transient( 'parceleta_result_' . get_current_user_id(), array( $result, $detail ), MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function credits_left(): int {
		$usage = Client::request( 'GET', '/usage' );
		return is_wp_error( $usage ) ? 0 : Sync::credits_left( $usage );
	}

	/** Recent orders with tracking numbers we don't follow yet, newest first, up to the credits that are left. */
	private static function importable( int $credits ): array {
		$orders  = array();
		$parcels = 0;
		$recent  = wc_get_orders(
			array(
				'limit'        => self::IMPORT_MAX,
				'type'         => 'shop_order',
				'status'       => array( 'wc-processing', 'wc-completed' ),
				'date_created' => '>' . ( time() - self::IMPORT_DAYS * DAY_IN_SECONDS ),
				'orderby'      => 'date',
				'order'        => 'DESC',
			)
		);
		foreach ( $recent as $order ) {
			$count = count( Sources::unseen( $order, true ) );
			if ( $count && $parcels + $count <= $credits ) {
				$orders[] = $order->get_id();
				$parcels += $count;
			}
		}
		return array(
			'orders'  => $orders,
			'parcels' => $parcels,
		);
	}

	/** What stops tracking. Goes away by itself when it is solved; the full plan is shown only where parcels are. */
	public static function notice(): void {
		if ( ! current_user_can( self::CAP ) || ! Connection::get( 'key' ) ) {
			return;
		}
		if ( Connection::get( 'revoked' ) ) {
			$text = __( 'Parceleta: this store was disconnected, so parcel statuses are no longer updated.', 'parceleta-tracking' );
			$link = array( self::url(), __( 'Connect again', 'parceleta-tracking' ) );
		} elseif ( Connection::get( 'full' ) && self::is_parcel_screen() ) {
			$text = __( 'Parceleta: your plan has no parcels left this month. New parcels wait and start when it renews; your orders are not affected.', 'parceleta-tracking' );
			$link = array( self::upgrade_url(), __( 'Upgrade', 'parceleta-tracking' ) );
		} else {
			return;
		}
		printf( '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>', esc_html( $text ), esc_url( $link[0] ), esc_html( $link[1] ) );
	}

	private static function is_parcel_screen(): bool {
		$screen = get_current_screen();
		return $screen && in_array( $screen->id, array( 'woocommerce_page_' . self::SLUG, 'edit-shop_order', wc_get_page_screen_id( 'shop-order' ) ), true );
	}

	private static function upgrade_url(): string {
		return Connection::get( 'dashboard' ) . '/billing';
	}

	private static function form( string $action, string $label, string $class = 'button', ?callable $fields = null ): void {
		printf( '<form method="post" action="%s"><input type="hidden" name="action" value="parceleta_%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( $action ) );
		wp_nonce_field( "parceleta_$action" );
		if ( $fields ) {
			$fields();
		}
		printf( '<button type="submit" class="%s">%s</button></form>', esc_attr( $class ), esc_html( $label ) );
	}

	private static function show_result(): void {
		$key    = 'parceleta_result_' . get_current_user_id();
		$result = get_transient( $key );
		if ( ! is_array( $result ) ) {
			return;
		}
		delete_transient( $key );
		$texts = array(
			'connected'    => __( 'Your store is connected. Add a tracking number to an order to see it work.', 'parceleta-tracking' ),
			'disconnected' => __( 'Your store is disconnected.', 'parceleta-tracking' ),
			'saved'        => __( 'Settings saved.', 'parceleta-tracking' ),
			'synced'       => __( 'Parcel statuses are up to date.', 'parceleta-tracking' ),
			'importing'    => __( 'The import runs in the background. Statuses appear on the orders within a few minutes.', 'parceleta-tracking' ),
			'cancelled'    => __( 'Nothing was connected.', 'parceleta-tracking' ),
			'failed'       => __( 'That did not work. Please try again.', 'parceleta-tracking' ),
		);
		printf(
			'<div class="notice notice-%s"><p>%s</p></div>',
			'failed' === $result[0] ? 'error' : ( 'cancelled' === $result[0] ? 'info' : 'success' ),
			esc_html( $result[1] ? $result[1] : $texts[ $result[0] ] )
		);
	}

	public static function render(): void {
		echo '<div class="wrap parceleta"><h1>Parceleta</h1>';
		self::show_result();
		if ( Connection::is_active() ) {
			self::render_connected();
		} else {
			self::render_connect();
		}
		echo '</div>';
	}

	private static function render_connect(): void {
		?>
		<div class="parceleta-card">
			<h2><?php esc_html_e( 'Show shoppers where their parcel is', 'parceleta-tracking' ); ?></h2>
			<p><?php esc_html_e( 'Connect your store to a free parceleta.dev account. You sign in or sign up there, approve this store once, and come back here.', 'parceleta-tracking' ); ?></p>
			<h3><?php esc_html_e( 'What is sent to parceleta.dev', 'parceleta-tracking' ); ?></h3>
			<ul>
				<li><?php esc_html_e( 'When you connect: the name and address of your store.', 'parceleta-tracking' ); ?></li>
				<li><?php esc_html_e( 'For each parcel: the tracking number, the carrier and the order number.', 'parceleta-tracking' ); ?></li>
				<li><?php esc_html_e( 'Never: names, addresses, email addresses, phone numbers or what was bought.', 'parceleta-tracking' ); ?></li>
			</ul>
			<?php self::form( 'connect', Connection::get( 'revoked' ) ? __( 'Connect again', 'parceleta-tracking' ) : __( 'Connect my store', 'parceleta-tracking' ), 'button button-primary button-hero' ); ?>
			<p class="description">
				<?php
				printf(
					/* translators: 1: link to the Terms, 2: link to the Privacy Policy. */
					esc_html__( 'By connecting you accept the %1$s and the %2$s of parceleta.dev.', 'parceleta-tracking' ),
					'<a href="https://parceleta.dev/terms" target="_blank" rel="noopener">' . esc_html__( 'Terms', 'parceleta-tracking' ) . '</a>',
					'<a href="https://parceleta.dev/privacy" target="_blank" rel="noopener">' . esc_html__( 'Privacy Policy', 'parceleta-tracking' ) . '</a>'
				);
				?>
			</p>
		</div>
		<?php
	}

	private static function render_connected(): void {
		$usage   = Client::request( 'GET', '/usage' );
		$page    = Connection::get( 'page' );
		$waiting = count( Parcels::waiting_orders( 100 ) );
		$synced  = Connection::get( 'synced' );
		?>
		<div class="parceleta-grid">
			<div class="parceleta-card">
				<h2><?php esc_html_e( 'Connection', 'parceleta-tracking' ); ?></h2>
				<table class="parceleta-facts">
					<tr><th><?php esc_html_e( 'Account', 'parceleta-tracking' ); ?></th><td><?php echo esc_html( Connection::get( 'account' ) ); ?> (<?php echo esc_html( Connection::get( 'plan' ) ); ?>)</td></tr>
					<tr><th><?php esc_html_e( 'Parcels this month', 'parceleta-tracking' ); ?></th><td>
						<?php
						if ( is_wp_error( $usage ) ) {
							echo esc_html( $usage->get_error_message() );
						} else {
							/* translators: 1: parcels used, 2: parcels included in the plan. */
							printf( esc_html__( '%1$s of %2$s', 'parceleta-tracking' ), esc_html( number_format_i18n( $usage['used'] ) ), esc_html( number_format_i18n( $usage['quota'] ) ) );
							printf( ' · <a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( self::upgrade_url() ), esc_html__( 'Change plan', 'parceleta-tracking' ) );
						}
						?>
					</td></tr>
					<?php if ( $waiting ) : ?>
						<tr><th><?php esc_html_e( 'Orders waiting', 'parceleta-tracking' ); ?></th><td><?php echo esc_html( $waiting >= 100 ? '100+' : number_format_i18n( $waiting ) ); ?></td></tr>
					<?php endif; ?>
					<tr><th><?php esc_html_e( 'Tracking page', 'parceleta-tracking' ); ?></th><td>
						<?php if ( $page ) : ?>
							<a href="<?php echo esc_url( $page ); ?>" target="_blank" rel="noopener"><?php echo esc_html( preg_replace( '#^https?://#', '', $page ) ); ?></a> ·
						<?php endif; ?>
						<a href="<?php echo esc_url( Connection::get( 'dashboard' ) . '/branding' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Colours and logo', 'parceleta-tracking' ); ?></a>
					</td></tr>
					<tr><th><?php esc_html_e( 'Last update', 'parceleta-tracking' ); ?></th><td>
						<?php
						/* translators: %s: time, such as "5 minutes". */
						echo esc_html( $synced ? sprintf( __( '%s ago', 'parceleta-tracking' ), human_time_diff( $synced ) ) : __( 'Not yet', 'parceleta-tracking' ) );
						?>
					</td></tr>
				</table>
				<div class="parceleta-actions">
					<?php
					self::form( 'sync', __( 'Update now', 'parceleta-tracking' ) );
					self::form( 'disconnect', __( 'Disconnect', 'parceleta-tracking' ), 'button button-link-delete' );
					?>
				</div>
			</div>
			<div class="parceleta-card">
				<h2><?php esc_html_e( 'What shoppers see', 'parceleta-tracking' ); ?></h2>
				<?php self::form( 'save', __( 'Save', 'parceleta-tracking' ), 'button button-primary', array( __CLASS__, 'checkboxes' ) ); ?>
			</div>
		</div>
		<?php
		self::render_import( is_wp_error( $usage ) ? 0 : Sync::credits_left( $usage ) );
	}

	public static function checkboxes(): void {
		$labels = array(
			'show_on_order'        => __( 'Show the parcel status on the order page', 'parceleta-tracking' ),
			'show_in_emails'       => __( 'Add a tracking link to order emails', 'parceleta-tracking' ),
			'complete_on_delivery' => __( 'Complete an order when all its parcels are delivered', 'parceleta-tracking' ),
		);
		foreach ( $labels as $option => $label ) {
			printf( '<p><label><input type="checkbox" name="%s" value="1" %s> %s</label></p>', esc_attr( $option ), checked( self::enabled( $option ), true, false ), esc_html( $label ) );
		}
	}

	private static function render_import( int $credits ): void {
		$found = self::importable( $credits );
		if ( ! $found['parcels'] ) {
			return;
		}
		?>
		<div class="parceleta-card">
			<h2><?php esc_html_e( 'Parcels already on their way', 'parceleta-tracking' ); ?></h2>
			<p>
				<?php
				printf(
					/* translators: 1: number of parcels, 2: number of days, 3: parcels left in the plan. */
					esc_html( _n( 'Orders of the last %2$s days have %1$s tracking number that is not tracked yet. Importing it uses up to %1$s of the %3$s parcels left in your plan this month.', 'Orders of the last %2$s days have %1$s tracking numbers that are not tracked yet. Importing them uses up to %1$s of the %3$s parcels left in your plan this month.', $found['parcels'], 'parceleta-tracking' ) ),
					'<strong>' . esc_html( number_format_i18n( $found['parcels'] ) ) . '</strong>',
					esc_html( number_format_i18n( self::IMPORT_DAYS ) ),
					esc_html( number_format_i18n( $credits ) )
				);
				?>
			</p>
			<?php self::form( 'import', __( 'Import', 'parceleta-tracking' ) ); ?>
		</div>
		<?php
	}
}
