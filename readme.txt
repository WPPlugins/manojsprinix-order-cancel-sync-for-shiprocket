=== Manojsprinix Order Cancel Sync for Shiprocket ===
Contributors: manojsprinix
Tags: shiprocket, woocommerce, cancel order, order sync, shipping
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Cancel an order in WooCommerce and the same order is cancelled in Shiprocket too, as long as the courier has not picked it up.

== Description ==

If your WooCommerce store is connected to Shiprocket through the Shiprocket WooCommerce channel integration, an order you cancel in WooCommerce stays open in Shiprocket, and it can still be packed and shipped by mistake. This plugin closes that gap: when an order becomes "Cancelled" in WooCommerce, it cancels the same order in Shiprocket.

= Requirements =

* WooCommerce 6.0 or newer.
* A Shiprocket account in which your store is connected as a WooCommerce channel.
* A Shiprocket API user (created in Shiprocket under Settings > API).

= How it works =

1. An order is set to "Cancelled" in WooCommerce: by you, by the customer, or by WooCommerce itself (for example when an unpaid order times out).
2. The plugin queues a background job, so cancelling the order is never slowed down.
3. The job looks for the Shiprocket order with exactly the same order number in the WooCommerce channel you chose.
4. If the courier has not picked it up yet, the order is cancelled in Shiprocket. If the courier already has it, nothing is cancelled.
5. The result is added to the WooCommerce order as a private note.

= What it does =

* An order set to "Cancelled" in WooCommerce is cancelled in Shiprocket too, usually within about a minute.
* Only the Shiprocket order with EXACTLY the same order number, and only in the Shiprocket channel you choose, is cancelled. Look-alike numbers (1052 and 10521) and orders of other channels are never touched.
* If the courier already has the parcel (out for pickup, picked up, in transit, delivered, RTO and so on), it is NOT cancelled automatically. The order gets a note so you can decide in Shiprocket.
* If Shiprocket or the internet is down, it tries again after 5, 15, 60 and 180 minutes.
* If the order is not in Shiprocket yet, it looks again after 20 and 60 minutes.
* If Shiprocket accepts the cancel but does not show it as cancelled yet, it checks again and then confirms it in a note, or asks you to check.
* A cancelled order that is changed back to Processing gets a warning note when it was already cancelled in Shiprocket.
* Every result is written as a private order note and in WooCommerce > Status > Logs.
* Order actions > "Cancel this order in Shiprocket" runs it by hand, for example to retry, or for orders cancelled before the plugin was installed.
* A read-only "Check an order" box on the settings screen shows what the plugin finds in Shiprocket for an order number, without changing anything.
* Works in the background with the WooCommerce scheduler, so cancelling an order is never slowed down.
* Compatible with WooCommerce High-Performance Order Storage (HPOS).

= What it does not do =

* It does not create orders, shipments or labels in Shiprocket, and it does not change anything else there.
* It does not need, and does not replace, any other Shiprocket plugin.

This plugin is not made by, or affiliated with, Shiprocket or WooCommerce. Both names are trademarks of their owners.

== External services ==

This plugin connects to the Shiprocket API (https://apiv2.shiprocket.in/v1/external/). This is needed to find the WooCommerce order in your Shiprocket account and cancel it there. Nothing is sent until you enter a Shiprocket API user on the settings screen.

What is sent, and when:

* When you click "Save and connect to Shiprocket", and whenever the saved login token has expired (about every 9 days): the Shiprocket API user email and password, to log in. Shiprocket answers with a login token.
* When you click "Save and connect to Shiprocket": the login token, to read the list of channels in your Shiprocket account.
* When an order is cancelled in WooCommerce (only while the plugin is switched on), when you use the order action "Cancel this order in Shiprocket", and when you use the "Check an order" box: the WooCommerce order number and order ID, the chosen Shiprocket channel ID and a date range, to search for that order. When the order is cancelled, the Shiprocket order ID is sent to cancel it and to read its status.

No customer names, addresses, phone numbers or email addresses are sent by this plugin.

This service is provided by Shiprocket: [Terms and conditions](https://www.shiprocket.in/terms-conditions/), [Privacy policy](https://www.shiprocket.in/privacy-policy/).

== Installation ==

1. In Shiprocket, open Settings > API > Configure > Create an API User. Use an email that is NOT your main Shiprocket login.
2. In WordPress, go to Plugins > Add New, search for "Manojsprinix Order Cancel Sync for Shiprocket", then install and activate it. WooCommerce must be active.
3. Go to WooCommerce > Shiprocket Cancel Sync:
    1. Enter the API user email and password, then click "Save and connect to Shiprocket".
    2. Choose your WooCommerce channel (it is picked automatically when there is only one).
    3. Tick "Cancel the order in Shiprocket when it is cancelled in WooCommerce", then click "Save settings".
4. Type a recent order number in "Check an order (read-only)". It must say "found". Nothing is changed.
5. Test once with a test order: cancel it in WooCommerce, wait 1-2 minutes, then look at its order notes and in Shiprocket.

== Frequently Asked Questions ==

= Do I need the Shiprocket plugin as well? =

No. This plugin works with stores that are connected through the Shiprocket WooCommerce channel integration, and it talks to Shiprocket on its own.

= Which orders are cancelled in Shiprocket? =

Only orders that become "Cancelled" in WooCommerce while the plugin is switched on, and only the Shiprocket order with exactly the same order number in the channel you chose.

= What happens when the courier has already picked up the parcel? =

Nothing is cancelled automatically. The order gets a note asking you to handle it in Shiprocket (cancel or RTO).

= How quickly is the order cancelled in Shiprocket? =

Usually within about a minute. The job runs through the WooCommerce scheduler (WP-Cron). On a site with very few visitors it can wait until the next visit; a real server cron job for wp-cron.php fixes that.

= Where can I see what the plugin did? =

In the order notes of each order, and in WooCommerce > Status > Logs (source: manojsprinix-order-cancel-sync).

= What do the order notes mean? =

Every note of this plugin starts with "Shiprocket Cancel Sync:".

* "Cancelled in Shiprocket": done, nothing else to do.
* "Already cancelled in Shiprocket": the order was cancelled there before, nothing else to do.
* "NOT cancelled automatically, because the courier already has this shipment": handle it in Shiprocket yourself (cancel or RTO).
* "Shiprocket accepted the cancel request": Shiprocket has not shown it as cancelled yet. The plugin checks again and confirms it in a later note.
* "This order was not found in your Shiprocket channel": the order was probably never sent to Shiprocket.
* "Could NOT cancel this order in Shiprocket": the reason is shown in the note. Fix it, then use Order actions > "Cancel this order in Shiprocket" to try again.

= What does the plugin store? =

The settings (API user email and password, chosen channel) and the Shiprocket login token are stored as WordPress options that are not autoloaded. Each order the plugin handles gets a few hidden order fields with the result (for example "done" or "failed"). Deleting the plugin removes the settings and the token.

= Can I keep the API password out of the database? =

Yes. Add these lines to wp-config.php and the fields on the settings screen are replaced by them:

`define( 'MNJSX_OCS_API_EMAIL', 'api-user@example.com' );`
`define( 'MNJSX_OCS_API_PASSWORD', 'the-password' );`

= Does it change an order back in Shiprocket when I change it back in WooCommerce? =

No. Shiprocket cannot undo a cancel. The plugin adds a note to warn you, so you can add the order in Shiprocket again if you want to ship it.

= What happens when I deactivate or delete the plugin? =

Deactivating removes the queued jobs. Deleting the plugin also removes its settings and the saved login token. Order notes stay.

== Changelog ==

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.0 =
First release.
