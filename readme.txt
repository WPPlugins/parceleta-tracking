=== Parceleta – Order Tracking for WooCommerce ===
Contributors: parceleta
Tags: order tracking, shipment tracking, delivery status, parcel tracking, woocommerce
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Live parcel status on every order. Works with the tracking numbers you already add. 50 parcels a month free.

== Description ==

"Where is my order?" is answered on the order itself. Parceleta takes the tracking numbers you already add to WooCommerce orders and keeps the delivery status up to date, for you and for your shoppers.

* **Nothing new to type.** Reads tracking numbers from Advanced Shipment Tracking, Shipment Tracking and WooCommerce order fulfillments. You can also add a number on the order screen.
* **Status on the order.** Shoppers see it on their order page, in My Account and in WooCommerce's own order lookup page.
* **A link in order emails.** It opens your tracking page with the parcel already found, in the shopper's language.
* **Your own tracking page.** Colours and logo depend on your plan.
* **One click to connect.** No keys to copy.
* **No surprise bills.** When the month's parcels are used up, new ones wait. Your orders are never affected.

Works with High-Performance Order Storage (HPOS).

= Price =

The plugin is free and has no locked features. The parceleta.dev service it connects to is free for 50 parcels a month; [larger plans](https://parceleta.dev/pricing) are paid on parceleta.dev.

== External services ==

This plugin connects to parceleta.dev (dashboard.parceleta.dev to approve the connection, api.parceleta.dev for everything else), which asks the carriers where a parcel is. It cannot work without this service. Nothing is sent until you press "Connect my store" and approve the connection.

* When you connect: the name and address of your store, and the address on it that receives status updates.
* For each parcel: the tracking number, the carrier and the order number.
* While connected: requests for new statuses, with the version of this plugin.
* When you disconnect or delete the plugin: a message that the connection has ended.
* Never: names, addresses, email addresses, phone numbers or what was bought.

When a shopper opens the tracking link, they visit your tracking page on parceleta.dev.

Service provided by parceleta.dev: [Terms](https://parceleta.dev/terms), [Privacy Policy](https://parceleta.dev/privacy).

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Open WooCommerce → Parceleta and press "Connect my store".
3. Sign in to parceleta.dev or create a free account, and approve your store.
4. Add a tracking number to an order. The status appears within a minute or two.

== Frequently Asked Questions ==

= Do I need an account? =

Yes, a free one on parceleta.dev. You can create it while connecting.

= Which carriers work? =

The list is in the Carrier field on the order screen and on [parceleta.dev](https://parceleta.dev). The carrier is found by the number; you can correct it on the order.

= Are old orders imported? =

Only when you ask for it. After connecting, the settings page offers to import the parcels of the last 30 days and shows how many of your monthly parcels that uses.

= What happens when I reach my plan's limit? =

New parcels wait and start when your plan renews or when you upgrade. Parcels already tracked keep updating. Orders are never blocked.

= Where can shoppers look up an order? =

Put WooCommerce's own `[woocommerce_order_tracking]` shortcode on a page. Shoppers enter the order number and their email, and see the parcel status with the order.

= What stays when I delete the plugin? =

The connection and the settings are removed. Statuses saved on orders stay, unless WooCommerce is set to remove all its data.

== Screenshots ==

1. The parcel status on the shopper's order page.
2. The Parcels box on the order screen.
3. The settings page.

== Changelog ==

= 1.0.0 =
* First version.
