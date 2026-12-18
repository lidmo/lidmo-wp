=== Lídmo ===
Contributors: lidmo
Tags: whatsapp, woocommerce, notifications, messaging, contact-form-7
Requires at least: 5.6
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WhatsApp template messages from your WordPress site through Lídmo, triggered by WooCommerce orders, new users, Contact Form 7 and custom hooks.

== Description ==

Lídmo connects your WordPress site to your Lídmo account. Create rules of the form "when this event happens, send this approved WhatsApp template to this recipient", and fill the template variables with data from the event.

Features:

* Connect with your Lídmo API key and test the connection.
* Rules with approved templates, recipient source and variable mapping.
* Triggers: new user, WooCommerce new order, WooCommerce order status change, Contact Form 7 mail sent, and custom action hooks.
* Background sending (Action Scheduler when available, WP-Cron otherwise).
* Send log with live delivery status, updated through a signed webhook.
* Translation ready (text domain `lidmo`).

The API base URL can be overridden with the `LIDMO_API_BASE_URL` constant in `wp-config.php`.

This plugin sends data (recipient phone number and template variables) to the Lídmo service when a rule fires. An active Lídmo account is required.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install it from the Plugins screen.
2. Activate the plugin through the Plugins screen.
3. Open the Lídmo menu, paste your API key and click Test connection.
4. Choose a default sender and register the delivery webhook (your site must be served over HTTPS).
5. Create your first rule under Lídmo > Rules.

== Changelog ==

= 0.1.0 =
* First release: connection screen, rules, send log, delivery webhook, WooCommerce, user registration, Contact Form 7 and custom hook triggers.
* Uninstalling the plugin removes its options, transients and tables.
