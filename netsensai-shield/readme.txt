=== NETSENSAI Shield ===
Contributors: rgierlicki
Tags: security, login security, two-factor authentication, hardening, security headers
Requires at least: 5.7
Requires PHP: 7.4
Tested up to: 7.2
Stable tag: 1.8.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Simple WordPress hardening: two-factor sign-in, a failed login limit, security headers and a clear map of what is protected.

== Description ==
NETSENSAI Shield closes the most common weak points of a WordPress site and explains each of them in plain language. You do not need to be a security specialist: the "First steps" tab leads you through the settings, and nothing is turned on until you save.

**Sign-in**

* Two-factor sign-in with an authenticator app, backup codes and trusted devices
* Limit of failed sign-ins (on by default)
* Custom sign-in address
* Changing the default "admin" user name

**Access from outside**

* REST API closed to visitors who are not signed in
* XML-RPC blocked
* Application Passwords turned off
* User names hidden from author archives and the REST API

**Server and browser**

* Security headers, with basic HSTS on HTTPS
* Directory listing turned off (Apache and compatible servers)
* File editor in the dashboard turned off

**A clear picture**

* The protection map shows what is on and what is off, together with the Cloudflare services you use
* Short animations show what each option protects against
* The Plugins tab points out outdated, abandoned and withdrawn plugins. Shield never updates or removes a plugin by itself.

= What it does not do =
Shield hardens WordPress. It is not a firewall or a malware scanner, and it does not replace updates and backups. Test forms, the shop and integrations after turning an option on, especially the REST API filter.

= Shield PRO =
PRO is a separate plugin with registration protection, attack charts and a list of attacking addresses. See [netsensai.pl](https://netsensai.pl/store/). Everything listed above works in the free version without a license.

== Installation ==
1. Back up the database and files.
2. Install the plugin in Plugins > Add New and activate it.
3. Open Settings > Security Options and follow "First steps".
4. Test signing in in a private browser window before you sign out.

== Frequently Asked Questions ==
= I cannot sign in. What now? =
After too many wrong passwords, wait 15 minutes. To turn the limit off, add `define( 'NS_SHIELD_LOGIN_LIMIT_OFF', true );` to wp-config.php. If you lost the custom sign-in address, rename the plugin folder in your hosting file manager, sign in through wp-login.php, then restore the folder.

= Will my form or shop keep working with the REST API filter? =
Most do, but not all. Turn the filter on, then send a test form and place a test order while signed out.

= Do I need Cloudflare? =
No. The map only shows which Cloudflare services can add to the protection.

= What happens to my settings after uninstalling? =
They stay by default. To remove them, set the option `ns_shield_delete_data_on_uninstall` to 1 before uninstalling.

== Screenshots ==
1. First steps: the most important settings, one step at a time.
2. The protection map: Cloudflare, Shield and your site.
3. All protection settings in one place.
4. The Plugins tab: which plugins need attention.

== External services ==
Shield sends nothing outside until you ask for it.

* **WordPress.org plugin directory** (api.wordpress.org): when you choose "Check now" in the Plugins tab, or once a day if you turn on the daily check. It receives the folder names of the installed plugins. "Check now" also runs the usual WordPress update check. [Privacy policy](https://wordpress.org/about/privacy/)
* **Cloudflare DNS** (cloudflare-dns.com): when you choose "Check now" next to DNSSEC on the protection map. It receives only the domain name of your site. [Terms](https://www.cloudflare.com/website-terms/), [privacy policy](https://www.cloudflare.com/privacypolicy/)

As with any connection, both services see the IP address of your server. Cloudflare is a trademark of Cloudflare, Inc. NETSENSAI Shield is independent and is not made, endorsed or supported by Cloudflare.

== Changelog ==
= 1.8.2 =
* Fixed: the administrator username can be changed also when no account is named admin. The name of the account to be changed is shown next to the field.
* Fixed: no more error at every save on sites where version 1.6.1 had renamed the admin account.
* New: when the site cannot send the e-mail with sign-in details, Shield says why in plain words and what to do.

= 1.8.1 =
* New: "First steps" leads through the most important settings one at a time. Nothing is turned on until you save.
* New: a protection map shows Cloudflare, Shield and your site, with the options that are on and off.
* New: "See how it works" plays a short animation for each option: what happens without it and with it.
* New: the Plugins tab finds plugins that wait for an update, are no longer developed, were withdrawn from WordPress.org or have no known source of updates.
* New: built-in two-factor sign-in with an authenticator app and backup codes. No separate plugin is needed.
* New, on by default: a limit of failed sign-ins. After 5 wrong passwords for one account, or 20 in total, the address has to wait up to 15 minutes. You can turn it off in the Protection tab.
* New: the "Free and PRO" tab explains in plain words and short animations what the separate PRO plugin adds.
* New: after every change of the login address or username Shield e-mails the new sign-in details to the administrator who made the change. The message never contains the password.
* New: the "Help and access" tab shows your sign-in details and sends them to your e-mail on request, with plain advice for when you cannot sign in.
* Changed: a new settings panel with light and dark theme and a full screen view, in 14 languages.
* Changed: PHP 7.4 and WordPress 5.7 are now required.
* Security: the custom sign-in address is no longer revealed through redirects.

Older releases are described in changelog.txt in the plugin folder.

== Upgrade Notice ==
= 1.8.2 =
Fixes changing the administrator username. If you update from 1.6.1: failed sign-ins are now limited by default and PHP 7.4 is required.

= 1.8.1 =
Failed sign-ins are now limited by default: 5 wrong passwords block an address for up to 15 minutes. Adds two-factor sign-in, First steps and a protection map. Requires PHP 7.4.
