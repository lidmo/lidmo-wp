=== Lidmo ===
Contributors: wesleydeveloper
Tags: whatsapp, woocommerce, notifications, messaging, contact-form-7
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.1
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

An active Lídmo account is required: this plugin is the WordPress client for the Lídmo service, which performs the WhatsApp delivery. The plugin itself does not bundle any messaging functionality that it then locks.

== External services ==

This plugin relies on the Lídmo API (https://lidmo.com.br) to send WhatsApp template messages and to receive delivery-status updates. The service is required for the plugin to work.

Endpoint: `https://api-bsp.lidmo.app` (override with the `LIDMO_API_BASE_URL` constant in `wp-config.php`).

Data sent to Lídmo, and when:

* Opening the connection screen or testing the connection: your API key, to authenticate and to list your approved templates and senders.
* When a rule fires: the recipient's phone number and the values you mapped into the template variables, so Lídmo can deliver the message.
* Registering the webhook: your site's webhook URL, so Lídmo can post delivery status back to your site.

The plugin sends nothing to Lídmo until you enter an API key; after that, data is sent only in the cases listed above (testing the connection, when a rule fires, and when you register the webhook). Your use of the service is subject to Lídmo's Terms of Service and Privacy Policy, available at https://lidmo.com.br.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install it from the Plugins screen.
2. Activate the plugin through the Plugins screen.
3. Open the Lídmo menu, paste your API key and click Test connection.
4. Choose a default sender and register the delivery webhook (your site must be served over HTTPS).
5. Create your first rule under Lídmo > Rules.

== Frequently Asked Questions ==

= Do I need a Lídmo account? =

Yes. The plugin is the WordPress client for the Lídmo service, which delivers the WhatsApp messages. API keys are issued in the Lídmo console (https://console.lidmo.com.br).

= Which messages can I send? =

Only WhatsApp templates that are already approved in your Lídmo account. You map each template variable to data from the WordPress event that triggered the rule.

= Does it work without HTTPS? =

Sending works over HTTP, but registering the delivery webhook requires your site to be served over HTTPS, because Lídmo posts signed status updates back to it.

= How do I get support? =

Email suporte@lidmo.com.br.

== Changelog ==

= 0.1.1 =
* Clarified the "External services" section to describe exactly which data is sent to the Lídmo API.
* Included composer.json in the distributed package.
* Removed an unnecessary load_plugin_textdomain() call; WordPress loads translations automatically since WordPress 4.6.
* Hardened webhook signature verification: requires the timestamp-bound X-Lidmo-Signature header (300-second freshness window), deduplicates events by their signed ID, and no longer accepts the legacy body-only signature. Requires the Lídmo BSP to send the new header.

= 0.1.0 =
* First release: connection screen, rules, send log, delivery webhook, WooCommerce, user registration, Contact Form 7 and custom hook triggers.
* Uninstalling the plugin removes its options, transients and tables.
