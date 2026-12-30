<?php
/**
 * The Parcels box on the order screen.
 *
 * @package Parceleta
 */

namespace Parceleta;

defined( 'ABSPATH' ) || exit;

/** Shows the order's parcels; adds, corrects, refreshes and removes them without saving the order. */
final class Order_Box {

	public static function init(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add' ) );
		add_action( 'wp_ajax_parceleta_order', array( __CLASS__, 'handle' ) );
	}

	public static function add(): void {
		if ( ! Connection::get( 'key' ) ) {
			return;
		}
		$screen = wc_get_page_screen_id( 'shop-order' );
		add_meta_box( 'parceleta-parcels', __( 'Parcels', 'parceleta-tracking' ), array( __CLASS__, 'render' ), $screen, 'side', 'high' );
	}

	/** @param \WP_Post|\WC_Order $post Order, depending on where the store keeps orders. */
	public static function render( $post ): void {
		$order = $post instanceof \WC_Order ? $post : wc_get_order( $post->ID );
		if ( ! $order ) {
			return;
		}
		wp_enqueue_style( 'parceleta-admin' );
		wp_enqueue_script( 'parceleta-order', plugins_url( 'assets/order.js', PARCELETA_FILE ), array(), PARCELETA_VERSION, true );
		wp_localize_script(
			'parceleta-order',
			'parceletaOrder',
			array(
				'url'    => admin_url( 'admin-ajax.php' ),
				'nonce'  => wp_create_nonce( 'parceleta_order' ),
				'order'  => $order->get_id(),
				'failed' => __( 'That did not work. Please try again.', 'parceleta-tracking' ),
			)
		);
		echo '<div class="parceleta-box">';
		self::content( $order );
		echo '</div><datalist id="parceleta-carriers">';
		foreach ( Carriers::all() as $name ) {
			printf( '<option value="%s">', esc_attr( $name ) );
		}
		echo '</datalist>';
	}

	private static function content( \WC_Order $order, string $error = '' ): void {
		if ( $error ) {
			printf( '<p class="parceleta-error" role="alert">%s</p>', esc_html( $error ) );
		}
		foreach ( Parcels::of( $order ) as $row => $parcel ) {
			self::parcel( $row, $parcel );
		}
		?>
		<div class="parceleta-add">
			<label><?php esc_html_e( 'Tracking number', 'parceleta-tracking' ); ?><input type="text" data-field="number" autocomplete="off"></label>
			<label><?php esc_html_e( 'Carrier', 'parceleta-tracking' ); ?><input type="text" data-field="carrier" list="parceleta-carriers" placeholder="<?php esc_attr_e( 'Found by the number', 'parceleta-tracking' ); ?>"></label>
			<button type="button" class="button" data-do="add"><?php esc_html_e( 'Add parcel', 'parceleta-tracking' ); ?></button>
		</div>
		<?php
	}

	private static function parcel( int $row, array $parcel ): void {
		$tracked = '' !== $parcel['id'];
		$url     = $tracked ? Parcels::page_url( $parcel ) : '';
		$labels  = array(
			'waiting' => __( 'Waiting', 'parceleta-tracking' ),
			'failed'  => __( 'Not tracked', 'parceleta-tracking' ),
		);
		$label   = $tracked ? Parcels::status_label( $parcel['status'] ) : ( $labels[ $parcel['state'] ] ?? __( 'Starting', 'parceleta-tracking' ) );
		?>
		<div class="parceleta-parcel" data-row="<?php echo esc_attr( (string) $row ); ?>">
			<p>
				<strong><?php echo $url ? sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $url ), esc_html( $parcel['number'] ) ) : esc_html( $parcel['number'] ); ?></strong>
				<mark class="parceleta-status is-<?php echo esc_attr( strtolower( $tracked ? $parcel['status'] : $parcel['state'] ) ); ?>"><?php echo esc_html( $label ); ?></mark>
			</p>
			<?php if ( $tracked ) : ?>
				<p class="description">
					<?php
					echo esc_html( $parcel['carrier_name'] );
					if ( $parcel['event_at'] ) {
						echo esc_html( ' · ' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $parcel['event_at'] ) ) );
					}
					?>
				</p>
			<?php elseif ( $parcel['error'] ) : ?>
				<p class="parceleta-error"><?php echo esc_html( $parcel['error'] ); ?></p>
			<?php endif; ?>
			<p class="parceleta-links">
				<button type="button" class="button-link" data-do="refresh"><?php echo $tracked ? esc_html__( 'Refresh', 'parceleta-tracking' ) : esc_html__( 'Try again', 'parceleta-tracking' ); ?></button>
				<?php if ( 'manual' === $parcel['source'] ) : ?>
					<button type="button" class="button-link button-link-delete" data-do="remove"><?php esc_html_e( 'Remove', 'parceleta-tracking' ); ?></button>
				<?php endif; ?>
			</p>
			<details>
				<summary><?php esc_html_e( 'Wrong carrier?', 'parceleta-tracking' ); ?></summary>
				<label><?php esc_html_e( 'Carrier', 'parceleta-tracking' ); ?><input type="text" data-field="carrier" list="parceleta-carriers"></label>
				<button type="button" class="button" data-do="carrier"><?php esc_html_e( 'Change', 'parceleta-tracking' ); ?></button>
			</details>
		</div>
		<?php
	}

	/** The buttons in the box; answers with the box as it is now. */
	public static function handle(): void {
		check_ajax_referer( 'parceleta_order' );
		$order = wc_get_order( isset( $_POST['order'] ) ? absint( $_POST['order'] ) : 0 );
		if ( ! $order instanceof \WC_Order || ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( null, 403 );
		}
		$row     = isset( $_POST['row'] ) ? absint( $_POST['row'] ) : 0;
		$number  = isset( $_POST['number'] ) ? sanitize_text_field( wp_unslash( $_POST['number'] ) ) : '';
		$carrier = isset( $_POST['carrier'] ) ? sanitize_text_field( wp_unslash( $_POST['carrier'] ) ) : '';
		$error   = self::act( $order, isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '', $row, $number, $carrier );
		ob_start();
		self::content( wc_get_order( $order->get_id() ), $error );
		wp_send_json_success( ob_get_clean() );
	}

	/** @return string What went wrong, or ''. */
	private static function act( \WC_Order $order, string $action, int $row, string $number, string $carrier ): string {
		$slug = Carriers::match( $carrier );
		if ( '' !== $carrier && null === $slug ) {
			return __( 'Choose a carrier from the list, or leave it empty.', 'parceleta-tracking' );
		}
		if ( 'add' === $action ) {
			if ( strlen( Parcels::normalize( $number ) ) < 5 ) {
				return __( 'Enter the tracking number.', 'parceleta-tracking' );
			}
			if ( Parcels::has( $order, $number ) ) {
				return __( 'This order already has that parcel.', 'parceleta-tracking' );
			}
			Parcels::add( $order, $number, (string) $slug );
			Sync::send( $order );
			return '';
		}
		$parcel = Parcels::of( $order )[ $row ] ?? null;
		if ( ! $parcel ) {
			return '';
		}
		if ( 'remove' === $action ) {
			Parcels::remove( $order, $row );
			return '';
		}
		if ( ! in_array( $action, array( 'refresh', 'carrier' ), true ) || ( 'carrier' === $action && ! $slug ) ) {
			return '';
		}
		if ( ! $parcel['id'] ) {
			$parcel['state']   = 'new';
			$parcel['carrier'] = $slug ? $slug : $parcel['carrier'];
			Parcels::save( $order, $row, $parcel );
			Sync::send( $order );
			return '';
		}
		$path   = '/trackings/' . rawurlencode( $parcel['id'] );
		$answer = 'carrier' === $action ? Client::request( 'PATCH', $path, array( 'carrier' => $slug ) ) : Client::request( 'POST', "$path/refresh" );
		if ( is_wp_error( $answer ) ) {
			if ( 404 === $answer->get_error_data()['status'] ) {
				// Removed on parceleta.dev, or the store now uses another account: a person asked, so start it again.
				Parcels::save( $order, $row, array_merge( $parcel, array( 'id' => '', 'state' => 'new', 'status' => '' ) ) );
				Sync::send( $order );
				return '';
			}
			return $answer->get_error_message();
		}
		Parcels::apply( $order, $row, $answer, true );
		return '';
	}
}
