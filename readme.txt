=== Pegwork ===
Contributors: brandonmead
Tags: custom post types, custom fields, forms, directory, automation
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.5.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Application builder for WordPress: content types, fields and taxonomies defined in versioned JSON, on one schema registry.

== Description ==

Pegwork builds applications on WordPress from a schema registry kept in JSON files under version control. Post types, fields, taxonomies and relationships use native WordPress storage, and fields are edited in the block editor.

Optional modules build on the same registry, all with standard blocks:

* Listings: field output on core blocks, a Show if block, and directory patterns on the Query Loop.
* Filters: a filters block for directories that also works without JavaScript.
* Forms: forms built in the block editor, an entries screen, confirmation email, file uploads and optional Cloudflare Turnstile.
* Automation: record-triggered and scheduled automations that send email, create or update records, wait, and call webhooks.

Pegwork > Email sets how the site sends all its email: the WordPress default, SMTP, or sign-in with Google (Gmail) or Microsoft (Outlook and Microsoft 365), with a test email and a delivery log.

This is an early development release (pre-1.0). The public PHP API may change between minor versions.

== Installation ==

1. Upload the `pegwork` folder to `/wp-content/plugins/`, or upload the release zip from Plugins > Add New Plugin > Upload Plugin.
2. Activate Pegwork from the Plugins screen.
3. Turn on the modules you need under Pegwork > Modules.

== External services ==

Pegwork connects to an outside service only when a site owner sets one up.

**Cloudflare Turnstile** (spam protection for forms). Used only by forms that turn Turnstile on, and only when the site defines the `PEGWORK_TURNSTILE_SITE_KEY` and `PEGWORK_TURNSTILE_SECRET_KEY` constants. On pages with such a form, the visitor's browser loads Cloudflare's widget script from challenges.cloudflare.com, and Cloudflare receives information about the browser and visit. On submit, the site sends the widget's token, the site's secret key and the visitor's IP address to Cloudflare's siteverify endpoint to check it. See Cloudflare's [website terms](https://www.cloudflare.com/website-terms/) and [privacy policy](https://www.cloudflare.com/privacypolicy/).

**Email delivery** (Pegwork > Email). Used only when a site owner chooses a sending method other than the WordPress default. With SMTP, every email the site sends goes to the mail server the owner enters. With Google sign-in, the site exchanges sign-in tokens with Google (accounts.google.com, oauth2.googleapis.com) and sends each email, with its recipients and content, through the Gmail API (gmail.googleapis.com); see Google's [terms](https://policies.google.com/terms) and [privacy policy](https://policies.google.com/privacy). With Microsoft sign-in, the site exchanges sign-in tokens with Microsoft (login.microsoftonline.com) and sends each email through Microsoft Graph (graph.microsoft.com); see Microsoft's [services agreement](https://www.microsoft.com/servicesagreement) and [privacy statement](https://privacy.microsoft.com/privacystatement).

**Webhooks** (automation). An automation step can send record data to a URL that a site owner enters. Nothing is sent unless an owner builds an automation with that step.

== Uninstall ==

Deleting Pegwork from the Plugins screen removes, on every site of a multisite network, its settings and secrets (every `pegwork_` option), its transients, its scheduled events, the automation run log tables, the email delivery log and the rate limit table. Content (posts, fields, terms) is never deleted. Form entries (the `pegwork_entries` table) and files uploaded through forms (`wp-content/uploads/pegwork-forms/`) are also kept on purpose, so submissions are not lost by removing the plugin; delete them under Pegwork > Entries before uninstalling, or remove the table and folder afterwards.

== Frequently Asked Questions ==

= Automations run late or not at all. Why? =

WP-Cron only runs when someone visits the site. On a production site set `define( 'DISABLE_WP_CRON', true );` in wp-config.php and add a server cron that runs `wp cron event run --due-now` every 5 minutes. Tools > Site Health shows whether Pegwork's automations are on time (see docs/automation.md, Production scheduling).

== Changelog ==

= 0.5.0 =
* Email delivery: Pegwork > Email sends the site's email through the WordPress default, SMTP (Gmail, Microsoft and other presets), Google sign-in (Gmail API) or Microsoft sign-in (Microsoft Graph). Saved secrets are encrypted. Test email, 30-day delivery log with a failure notice, Site Health test, `wp pegwork mail` commands, and personal data export and erase.
* Forms: works on WordPress 7.2; identical sends at the same moment store one entry; a mail or save error no longer breaks a submission; large file uploads are refused before typed values are lost; a form sent too fast comes back with its values kept instead of being silently stored as spam.
* Public API 0.5.0 adds `Secrets` and `Mail`.

= 0.4.1 =
* QA pass fixes: 2 high, 12 medium and 24 low findings across the record editor, forms, display blocks, the automation builder and the automation engine. Security: an automation that staff with the editor role may run now acts with that user's capabilities on every record it touches, not the site's. Quick Edit and Bulk Edit validate records, so an incomplete record can no longer be published or scheduled from a list. Rewrite rules heal themselves when they go missing. No public API change (still 0.4.0).

= 0.4.0 =
* Automation v4: wait until a date field (re-checked when the date changes), move records to the trash (never deleted permanently), start another automation, email everyone in a staff role (in Bcc), find records by when they were created, and run a staff automation on selected records from a list screen (bulk Run); Records trash and created reads; public API 0.4.0.

= 0.3.0 =
* Automation v3: automations read records (Get a record, Find records with counts and totals, by ID, relationship or matching fields), link records, repeat steps for each record found, continue past a failed step, start from a button for staff, and list records in emails; relationship keys in Records create and update; public API 0.3.0.

= 0.2.0 =
* Registry sections for listings, options pages, forms and automations; modules Listings, Filters, Forms and Automation; public API 0.2.0.
* Security hardening from the October 2026 review: inbound webhook checks hold for any route spelling, failed requests count per client, and each signature is accepted once; rate limits are atomic; private fields cannot be stored in the title or content or decide whether a public field shows; form values bound to private fields stay private in automations; webhook URLs encode values; filtered listings leave out password-protected records; uninstall covers multisite and transients; Turnstile checks hostname and action; Site Health warns when development dependencies are installed.

= 0.1.0 =
* Initial scaffold: plugin bootstrap and PHP and WordPress version guard.
