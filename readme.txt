=== ZVO - Mailchimp Account ===
Contributors: zvo
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 0.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds [zvo_mailchimp_account] so logged-in members can manage newsletter status from Mijn ZVO.

== Description ==

This plugin adds a shortcode that:

* Checks the logged-in user's email address against the connected Mailchimp audience.
* Shows whether the address is subscribed, pending, unsubscribed, or missing.
* Lets subscribed users unsubscribe directly.
* Starts first-time signup directly from the account tab.
* Sends re-subscribe cases to the Mailchimp hosted signup form.

== Installation ==

1. Activate the plugin.
2. Create a new Ultimate Member account tab.
3. Put [zvo_mailchimp_account] in the tab content.

== Changelog ==

 = 0.1.1 =
 * Fix return-to-tab redirects after subscribe and unsubscribe actions.
 * Clarify cleaned-address recovery and link directly to /account/general/.

 = 0.1.0 =
 * Initial release.
