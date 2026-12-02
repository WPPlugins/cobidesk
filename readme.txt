=== Cobidesk ===
Contributors: cobidesk
Tags: live chat, support, woocommerce, contact form, helpdesk
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds Cobidesk live chat and forms to your site and brings WooCommerce orders into your Cobidesk conversations.

== Description ==

Cobidesk is a support and customer relationship service that collects customer messages in one inbox. This plugin connects your WordPress site to your Cobidesk account:

* **Chat:** the Cobidesk live chat appears on every page. When a visitor is signed in to WordPress, their user ID is sent with a signature so your team knows who they are talking to. The email address is sent only if you confirm in the settings that your site requires email verification.
* **Forms:** add forms you built in Cobidesk to any page with the `[cobidesk_form key="…"]` shortcode.
* **WooCommerce orders:** new orders and status changes are sent to Cobidesk, so your team sees the customer's orders next to the conversation.

Every feature is the same code on every installation; nothing is locked inside the plugin. Which features are active comes from the plan of your Cobidesk account, and the settings screen says so plainly.

The plugin only adds Cobidesk's own `widget.js` and `form.js` scripts to your pages. It does not download or run code from anywhere else.

== Installation ==

1. Upload and activate the plugin.
2. Go to Settings > Cobidesk and press "Connect to Cobidesk".
3. Sign in to Cobidesk and approve the site. When you return to your site, the connection is set up.

If you don't have a Cobidesk account yet, create one at https://cobidesk.com.

== Frequently Asked Questions ==

= I use a page cache plugin. Can a signed-in user's details be shown to someone else? =

No. The user's identity is never written into the page HTML. The chat asks for it with a separate request on every page load, and that response is never cached.

= Why is the email address not sent by default? =

WordPress does not verify email addresses. For example, WooCommerce can create an account during checkout without checking that the buyer owns the address. Cobidesk treats a signed email address as verified and may show that address's orders in the chat, so the plugin sends it only when you confirm that your site verifies emails. Email trust must also be turned on for the site in the Cobidesk dashboard.

= How do I remove the connection? =

Press "Disconnect" on the Settings > Cobidesk screen. Deleting the plugin also removes all of its settings and any pending order syncs, on every site of a multisite network.

== External services ==

This plugin connects to the Cobidesk service (https://cobidesk.com). Data is sent only in these cases:

* **When connecting:** pressing "Connect to Cobidesk" takes your browser to the Cobidesk approval page with the site address, a one-time verification value and a PKCE challenge. After approval, the site sends Cobidesk the site address, the plugin version, the one-time pairing code and its PKCE verifier.
* **When chat is on:** the visitor's browser loads the `widget.js` script from Cobidesk. The visitor's messages, the address of the current page (without the query string) and its title, the cart total and item count when WooCommerce is active, and the order number on the order received page are sent to Cobidesk. If the visitor is signed in to WordPress, their user ID and display name are sent with a signature; their email address is sent only if the site owner turned on the email verification setting.
* **When a form shortcode is used:** the visitor's browser loads the `form.js` script from Cobidesk; if the visitor submits the form, the fields they filled in are sent to Cobidesk.
* **For WooCommerce orders:** when an order is created or its status changes, the site's server sends Cobidesk the order number, status, total and currency, creation and update time, the customer's email address and phone number, product names and quantities, and shipment tracking details. Product prices and costs are not sent.

Cobidesk terms of use: https://cobidesk.com/terms
Cobidesk privacy policy: https://cobidesk.com/privacy

== Changelog ==

= 1.0.5 =
* Reconnecting the site to a different Cobidesk account cancels the order updates still queued for the previous account before the new connection is saved, so they can never reach the new account.
* An order that is already being retried is not queued a second time, and orders changed while the connection was down are no longer missed.
* Orders in draft or trash are never retried.
* When Cobidesk refuses an order for good (for example, the plan does not include order sync), the order is not retried and the log says why.
* The sign-in identity request gives up after 8 seconds instead of waiting forever. When the site cannot answer, signed-in visitors stay signed in to the chat instead of being treated as signed out; a real sign-out on the site is passed to the chat explicitly.
* The settings screen says why chat or order sync is off for the site (plan, no chat widget chosen, connection limit, existing REST connection) instead of always pointing to the Pro plan.

= 1.0.4 =
* A chat tab left open for a long time gets a fresh sign-in identity from the site before the visitor's first message, so signed-in customers are not asked for their name and email.

= 1.0.3 =
* When the store's connection was removed in Cobidesk, order changes are kept and sent after reconnecting instead of being lost.
* Orders waiting to be sent are tracked on each order, so two failures at the same moment can no longer overwrite each other.
* The hourly retry stops while order sync is off and resumes when it is turned back on.

= 1.0.2 =
* Orders that could not be sent are retried hourly until they reach Cobidesk.
* Reconnecting to the same Cobidesk account also sends orders that changed while the connection was down. Connecting to a different account never sends the previous account's pending orders.
* The WooCommerce log says whether a failed order is kept for another try or dropped, and names a wrong server clock as the cause when that is why Cobidesk refused it.

= 1.0.1 =
* WooCommerce orders whose push to Cobidesk failed (for example after reconnecting) are sent again after the next successful connection.
* Cleaner error lines in the WooCommerce log.

= 1.0.0 =
* First release: pairing, chat with signed user identity, form shortcode, WooCommerce order sync.

== Upgrade Notice ==

= 1.0.5 =
Order updates that could not reach Cobidesk are now retried. Upgrading needs no data migration; an unused option left by earlier builds is removed automatically.
