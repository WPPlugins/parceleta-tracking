<?php
/**
 * What shoppers see.
 *
 * @package Parceleta
 */

namespace Parceleta;

defined( 'ABSPATH' ) || exit;

/**
 * The status on the order page and a link in order emails. WooCommerce's own order lookup (the
 * [woocommerce_order_tracking] page: order number and email) shows the same order page, so it needs nothing extra.
 */
final class Shopper {

	public static function init(): void {
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'order_page' ) );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'email' ), 10, 3 );
	}

	/** Parcels with something to show: a parcel that isn't tracked is the store's business, not the shopper's. */
	private static function parcels( $order ): array {
		return $order instanceof \WC_Order ? array_filter( Parcels::of( $order ), static function ( array $parcel ): bool {
			return '' !== $parcel['id'];
		} ) : array();
	}

	/** @param \WC_Order $order Order. */
	public static function order_page( $order ): void {
		$parcels = Settings_Page::enabled( 'show_on_order' ) ? self::parcels( $order ) : array();
		if ( ! $parcels ) {
			return;
		}
		wp_enqueue_style( 'parceleta', plugins_url( 'assets/shopper.css', PARCELETA_FILE ), array(), PARCELETA_VERSION );
		?>
		<section class="parceleta-parcels">
			<h2><?php esc_html_e( 'Your parcels', 'parceleta-tracking' ); ?></h2>
			<ul>
				<?php foreach ( $parcels as $parcel ) : ?>
					<?php $url = Parcels::page_url( $parcel ); ?>
					<li>
						<div>
							<strong><?php echo esc_html( Parcels::status_label( $parcel['status'] ) ); ?></strong>
							<?php if ( $parcel['event_at'] ) : ?>
								<time datetime="<?php echo esc_attr( $parcel['event_at'] ); ?>"><?php echo esc_html( wp_date( get_option( 'date_format' ), strtotime( $parcel['event_at'] ) ) ); ?></time>
							<?php endif; ?>
							<span><?php echo esc_html( $parcel['carrier_name'] . ' ' . $parcel['number'] ); ?></span>
						</div>
						<?php if ( $url ) : ?>
							<a class="button <?php echo esc_attr( wc_wp_theme_get_element_class_name( 'button' ) ); ?>" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Track parcel', 'parceleta-tracking' ); ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	/**
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin To the store, not the shopper.
	 * @param bool      $plain_text    Plain text email.
	 */
	public static function email( $order, $sent_to_admin = false, $plain_text = false ): void {
		$parcels = ! $sent_to_admin && Settings_Page::enabled( 'show_in_emails' ) ? self::parcels( $order ) : array();
		if ( ! $parcels || ! Connection::get( 'page' ) ) {
			return;
		}
		$title = __( 'Track your parcel', 'parceleta-tracking' );
		if ( $plain_text ) {
			echo "\n" . esc_html( $title ) . "\n";
			foreach ( $parcels as $parcel ) {
				echo esc_html( $parcel['carrier_name'] . ' ' . $parcel['number'] ) . ': ' . esc_url( Parcels::page_url( $parcel ), null, 'raw' ) . "\n"; // Not "display": plain text needs & as it is.
			}
			return;
		}
		printf( '<h2>%s</h2><ul style="padding-left:18px;margin:0 0 24px">', esc_html( $title ) );
		foreach ( $parcels as $parcel ) {
			printf( '<li>%s <a href="%s">%s</a></li>', esc_html( $parcel['carrier_name'] ), esc_url( Parcels::page_url( $parcel ) ), esc_html( $parcel['number'] ) );
		}
		echo '</ul>';
	}
}
