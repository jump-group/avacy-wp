=== Avacy CMP – Cookie Banner, Cookie Consent & Cookie Law for GDPR / ePrivacy ===
Contributors: jumptech
Tags: cookie banner, cookie consent, gdpr, cookie law, google consent mode
Requires at least: 5.3
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.7.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Consent archive for forms and WooCommerce, cookie banner and preemptive block. IAB TCF 2.4 registered CMP with Google Consent Mode v2.

== Description ==

Avacy CMP connects your WordPress site to [Avacy](https://avacysolution.com/), a Consent Management Platform (CMP). You need an Avacy account: the plugin does not work on its own.

The plugin does four things.

**Cookie banner.** It shows the Avacy cookie banner on your site. The banner version (v2 or v3) is the one set on your webspace in Avacy: the plugin always loads the same address, and the Avacy CDN serves the right version. The banner is designed and published in Avacy, not in WordPress.

**Preemptive block.** It can block the scripts of your vendors until the visitor gives consent. The rules come from the vendor list you manage in Avacy. The plugin keeps a local copy of that list, refreshed every 2 hours. You can also refresh it with a button in the settings page. A script that matches a vendor (by its `src` or by its inline code) is held back, and it runs only after the visitor consents to that vendor and its purposes.

**Consent archive for forms.** It can send to the Avacy consent archive the consents given through your forms. For each form you choose, in the settings page:

* the "Send to Consent Archive" switch, which turns the sending on or off for that form;
* the field that identifies the user;
* the fields to send;
* which checkbox of the form gives each consent (for example newsletter or marketing).

Supported forms: Contact Form 7, WPForms, Elementor Forms (Elementor Pro), HTML Forms, Avada Forms (Avada Builder) and the WooCommerce checkout. To use the archive you need an Access Key, which you create in the consent archive section of Avacy.

**WP Consent API.** When the [WP Consent API](https://wordpress.org/plugins/wp-consent-api/) plugin is active, Avacy registers itself as a compliant CMP, sets the `optin` consent type, and passes the banner choices to `wp_set_consent`. Google Consent Mode flags are mapped to WP Consent API categories like this:

* `functional`: always allowed;
* `preferences`: `personalization_storage`;
* `statistics` and `statistics-anonymous`: `analytics_storage`;
* `marketing`: any of `ad_storage`, `ad_user_data`, `ad_personalization`.

The integration does nothing when WP Consent API is not installed.

== External services ==

This plugin connects to two services run by Avacy (Jump Group). Both are needed for the plugin to work.

= Avacy CDN =

Address: `https://{team}.avacy-cdn.com`, where `{team}` is your Avacy team name. The domain can be changed by Avacy, which communicates it to the plugin.

* **Banner.** When the banner is shown, the browser of each visitor loads the banner script and its settings and texts from the CDN. The visitor's browser sends its normal request data (for example the IP address) to the CDN.
* **Vendor list.** When the preemptive block is on, your site downloads the list of vendors to block from the CDN. The request carries your team name and webspace key in the address. It happens about every 2 hours, when you press the refresh button, when you change the webspace key, and when you save the settings for the first time with the block on. No visitor data is sent.

= Avacy API =

Address: `https://api.avacy.eu`.

* **Settings.** When an administrator opens or saves the Avacy settings page, the plugin sends your team name and webspace key to check them. If an Access Key is set, it sends the Access Key too. The answer tells the plugin which banner version and which CDN domain to use. When the preemptive block is on, your site also sends your team name and webspace key about every 2 hours, together with the vendor list update, to read the banner version. Each of these requests also carries the address of your site and the version of the plugin. After the plugin is updated, and after you connect it or change the team name or webspace key, the plugin sends one more request in the background with the same data; if Avacy does not answer, it tries again about every 3 hours until Avacy answers. No visitor data is sent.
* **Form consents.** When a visitor submits a form whose "Send to Consent Archive" switch is on, and an Access Key is set, the plugin sends to Avacy: the visitor's IP address, the consent type, whether consent was given, the values of the fields you selected, the identifier field you chose, the consents given (for example privacy policy, cookie policy, newsletter), the source ("plugin") and the HTML of the form as proof. The Access Key is sent as authorization.
* **Banner consents.** If the consent archive is on for your webspace in Avacy, the banner sends each choice of a visitor to the archive: the choice made and, after the first one, the id of the previous record. The request comes from the visitor's browser, so it also carries the visitor's IP address. Nothing is sent when the archive is off.

Avacy terms of use: https://avacysolution.com/termini-e-condizioni/
Avacy privacy policy: https://api.avacy.eu/weave-srl/privacypolicy/2/en

== Installation ==

1. In your WordPress admin, go to Plugins > Add New, search for "Avacy CMP", then click Install Now and Activate. You can also upload the plugin ZIP file, or copy the `avacy` folder to `/wp-content/plugins/`, and activate it from the Plugins menu.
2. Open the "Avacy CMP" item in the admin menu.
3. Enter your Avacy team name and the webspace key. You find the key at the end of the webspace configuration in Avacy, or in the webspace settings under "Avacy integration on your webspace".
4. Click Save. The plugin checks the data with Avacy and shows a confirmation.
5. In the "Cookie banner" tab, turn on "Show the cookie banner on the website".
6. Optional: in the "Preemptive Block" tab, turn on the block and save.
7. Optional: in the "Consent Archive" tab, enter the Access Key created in Avacy, save, and choose which forms to send.

If you do not have an Avacy account yet, you can create one at https://avacy.eu/registration.

== Frequently Asked Questions ==

= Do I need an Avacy account? =

Yes. The plugin shows a banner and applies rules that you create in Avacy. Without an account, and without the team name and the webspace key, it does nothing.

= Where do I customise the banner? =

In Avacy, not in WordPress. The settings page has a link to the banner section of your webspace.

= Why are my form consents not reaching the archive? =

Check these points, in order:

1. The Access Key is set in the "Consent Archive" tab and is valid.
2. The "Send to Consent Archive" switch of that form is on. A form with the switch off sends nothing. Updating to 1.4.0 does not turn the switches on for you.
3. The identification field and at least one field of the form are selected.
4. The form is one of the supported ones.

= Which forms are supported? =

Contact Form 7, WPForms, Elementor Forms (Elementor Pro), HTML Forms, Avada Forms (Avada Builder) and the WooCommerce checkout. Avada forms set to send without AJAX (the classic page reload) are not covered. With Avada 7.11.6 or later, the consent is sent only when the form is submitted successfully; with older versions it is sent even if the form then fails.

= Does the preemptive block slow my site down? =

No download happens when a page is viewed. The plugin reads a local copy of the vendor list, which is refreshed in the background about every 2 hours. If Avacy is not reachable, the site keeps working with the last copy. The page is scanned for matching scripts before it is sent to the browser.

= When is the vendor list updated? =

About every 2 hours, when you press "Refresh the vendor list", and when you change the webspace key. The settings page shows when it was last updated.

= Which scripts does the preemptive block hold back? =

Only scripts that match a vendor in your list. Data blocks, such as `application/ld+json`, are never touched.

= Does it work with WP Consent API? =

Yes. If the [WP Consent API](https://wordpress.org/plugins/wp-consent-api/) plugin is active, the integration turns on by itself. You do not need to configure anything.

= What is the difference between banner v2 and v3? =

They are two versions of the Avacy banner. Avacy decides which one your webspace uses, and the Avacy CDN serves that one: the plugin loads the same address for both. Keep the plugin up to date, so it is ready when Avacy moves your webspace to v3.

== Screenshots ==

1. Guided, quick and simple installation process in Avacy.
2. Customizable cookie banner with your brand identity.
3. Cookie scanner with control panel.
4. Customer support.
5. Everything under control in the web space dashboard.
6. All your web spaces together in one Team.

== Changelog ==

= 1.7.0 =

Connect your forms to webhooks, Elementor forms configured page by page, safer saving of the settings page, and the plugin version sent to Avacy.

* **Connect to webhooks.** Each form has a new "Connect to webhooks" checkbox. When it is on, the consents of that form are also sent to the "Send to…" webhooks you set up in Avacy. It is off by default and works only together with "Send to Consent Archive". The checkbox appears when webhooks are active for your team; if your plan does not include them, it is shown disabled with the note "Available with webhooks active in your plan".
* **WooCommerce and webhooks.** The choice is fixed when the customer clicks "Place order", so retries send the same consent. The fallback from the order confirmation page follows the same checkbox.
* **Consent archive not in your plan.** If your plan does not include the consent archive, the Avacy settings page now says so: "Avacy: the consent archive is not included in your plan. Form consents are not saved."
* **Elementor forms page by page.** The settings of an Elementor form now belong to the page or template and the widget where the form is, so a copied page or template no longer shares the settings of the original. Forms that existed before the update keep their settings. Copies made after the update start off and empty; when the original form is on, the settings page shows "Avacy: new forms to configure." until you save.
* **Elementor global widgets** now read the settings of the real widget. Global widgets you had already configured start sending consents after the update.
* **More Elementor forms in the settings page.** Forms in custom post types (for example products) are listed, and so are forms in every language with WPML or Polylang. The page reads Elementor forms in small batches, so it uses much less memory on sites with many pages.
* **Saving the settings page.** The forms table is sent as a single field, so on sites with many forms the PHP `max_input_vars` limit no longer switches forms off when you save. If the page still does not send all the settings, nothing is saved and a red notice asks you to reload the page and try again.
* **Plugin version sent to Avacy.** The requests the plugin already makes to Avacy now also carry the address of your site and the version of the plugin, and one request is sent in the background after an update or after you connect the plugin. No visitor data is sent. See "External services".
* If you go back to an older version of the plugin and then update again, Elementor forms created in the meantime start off.

= 1.6.1 =

New plugin name and tags on WordPress.org, and a revised Italian translation.

* The plugin is now called "Avacy CMP – Cookie Banner, Cookie Consent & Cookie Law for GDPR / ePrivacy".
* The Italian translation follows the WordPress.org Italian glossary and style guide.

= 1.6.0 =

Consents from the WooCommerce checkout: sent when the customer clicks "Place order", with a fallback from the order confirmation page. And the consents each person was shown.

* **Consents shown.** Contact Form 7, WPForms, Elementor Forms, Avada Forms and HTML Forms now also send which consents the person was shown. An unticked checkbox is recorded as refused, not as never seen.
* **WooCommerce classic checkout.** The consent is sent when the customer clicks "Place order", even if the payment then fails, instead of from the thank-you page. It includes the ticked and unticked checkboxes, privacy and cookie policy as acknowledged, and the terms and conditions when the checkout shows their checkbox. Reloading the thank-you page no longer sends the consent again.
* **Fallback from the order confirmation page.** Orders that don't come from the "Place order" button of the classic checkout (Checkout block, express payments such as Apple Pay or Google Pay) are recorded when the customer reaches the order confirmation page: privacy and cookie policy as acknowledged, plus the checkboxes the customer ticked when the plugin can read them. Never a refusal, never the terms and conditions, and without the list of consents shown. The proof says that the consent comes from the confirmation page. For a more accurate proof of consent, send these consents with the Avacy API.
* The fallback is sent in the background by the WordPress cron, not by the page. On a site with little traffic it arrives late; with the WordPress cron turned off it is never sent. We recommend running the WordPress cron from a system cron job.
* If privacy and cookie policy are linked to a checkbox and the plugin doesn't know if the customer ticked it, the fallback records the order without consents, instead of a refused consent as before.
* Terms and conditions linked to a checkbox other than the WooCommerce terms checkbox are no longer recorded.
* The fallback is only for orders from the classic checkout and from the Checkout block or express payments. Orders created in the admin (also when the customer pays them from the "Pay for order" page), by code, by an app, with the WooCommerce REST API or through any other channel are not recorded. To record their consents, integrate with the Avacy API.
* Not recorded: orders whose payment failed. They are recorded if they are paid later.
* Not recorded: subscription renewals. WooCommerce Subscriptions has not been tested.
* Not recorded: the confirmation page opened by shop staff. The order is recorded when the customer opens it.
* Not recorded: orders older than 24 hours, and Checkout block or express payment orders placed before the update.
* An order placed just before the update may be recorded twice if the customer reloads the confirmation page right after the update. Update outside your busiest hours.
* The proof of consent no longer contains the whole checkout form: only the consent part (privacy text and linked checkboxes, ticked or not), without personal data, with the plugin version, the date and time, and the last change date of the privacy and terms pages. The fallback proof also has the order creation date.
* The IP address is the one WooCommerce saved on the order. Unlike the other forms, which use the address of the connection, WooCommerce first reads the X-Real-IP and X-Forwarded-For headers: behind a CDN or proxy this is the visitor's address, but a visitor can also forge these headers.
* If Avacy can't be reached or doesn't answer, the plugin tries again on its own, up to three more times over about 70 minutes. If the consent still can't be recorded, it adds a note to the order, without personal data.
* WooCommerce: the Company and State/Province fields are now actually sent. If you had ticked them in the panel, tick them again and save. If one of them was the identification field or the only data field, "Save changes" stays off until you choose another one.
* The "Consent Archive" tab warns you when the checkout page uses the Checkout block, and when a consent checkbox is ticked by default.
* The Italian translation includes the new texts.

= 1.5.2 =

Complete Italian translation of the plugin.

* Every text of the settings pages is now translated into Italian, with the same terms used in Avacy.

= 1.5.1 =

A fix for the forms of the "Consent Archive" tab.

* Entering the Access Key again and saving no longer turns your forms off. Before, when Avacy stopped accepting the saved key (for example after you created a new one), every form lost its switch, identification field and data fields, and stopped sending consents.

= 1.5.0 =

Avada forms, and consents linked to the checkboxes of your forms.

* **Avada forms** now appear in the "Consent Archive" tab, like the other supported forms.
* **Consents linked to checkboxes.** In the "Consent Archive" tab you can link each consent (newsletter, marketing, profiling, tracking pixel, terms and conditions…) to a checkbox of the form: it is recorded only when the checkbox is ticked. Nothing changes until you link them.
* Clearer "Consent Archive" tab: "Save changes" stays off until every form you send has an identification field and at least one data field.
* The WooCommerce checkout now uses the identification field you chose (the email, if that field is empty).
* The WooCommerce thank-you page no longer shows a fatal error when the order can't be found.
* The banner version and the vendor list are refreshed every 2 hours instead of 6.
* With Preemptive Block on, inline scripts that contain HTML or accented characters are no longer altered.
* Forms of a form plugin that is turned off or removed no longer appear in the "Consent Archive" tab. Turn the plugin back on and they come back with their settings.
* Deleting the plugin now also removes your Avacy credentials, Access Key included, and the data it downloads. Your settings stay, so a reinstall only asks you to connect again.
* The Preemptive Block tab now tells you when the last update of the vendor list failed. The rules you already had stay active.
* With the cookie banner off and Preemptive Block on, the Preemptive Block tab now warns you: blocked scripts only run if the cookie banner is installed another way, for example with Google Tag Manager.
* If Avacy can't load the data of your account, the settings page now asks you to contact support instead of trying again later.
* The "Consent Archive" tab now warns you when the tracking pixel shares its checkbox with another consent: the tracking pixel needs its own checkbox.

= 1.4.1 =

The settings page now uses the same names as Avacy: "Access Key" and "Consent Archive".

* The key that connects the consent archive is now called "Access Key", as in Avacy. The key you already saved keeps working: nothing to do.
* The "Consent Solution" tab is now "Consent Archive".
* The link in the "Consent Archive" tab opens the Access Key page of Avacy directly.

= 1.4.0 =

Support for the new Avacy cookie banner, and a faster, more reliable preemptive block.

* **Important: after updating, turn on the "Save" switch of every form whose consents you want to keep sending to Avacy.** Forms with the switch off no longer send their consents. You find the switch in the "Consent Archive" tab of the settings page.
* Ready for the new Avacy banner: the plugin loads the version your webspace is set to. **Update the plugin before Avacy switches your webspace over.**
* Faster pages: the vendor list is kept on your site and refreshed every six hours, so an Avacy outage no longer reaches your visitors.
* More reliable preemptive block: it no longer breaks structured data or modern scripts, and a new webspace key takes effect at once.
* The settings page shows the banner version in use and when the blocking rules were last updated, with a button to update them now.
* Fixes: your credentials are no longer cleared when Avacy is briefly unreachable; uploads from Media no longer end up in the wrong year/month folder; no more fatal error on WordPress 5.3–5.8 with PHP 7.4; no more Contact Form 7 notices in the debug log.
* Security hardening.
* Tested up to WordPress 7.1.

= 1.3.1 =

Verified and extended compatibility testing up to WordPress 7.0 (Playwright/Playground e2e suite plus manual wp-env QA against WordPress 7.0.1, PHP 8.2 — no errors, warnings or deprecation notices found).

= 1.3.0 =

Integrate WP Consent API: when the [WP Consent API](https://wordpress.org/plugins/wp-consent-api/) plugin is active, Avacy auto-registers as a compliant CMP, forces `optin` consent type and bridges the banner `avacy_consent` event to `wp_set_consent` via a small JS adapter. Google Consent Mode flags are mapped to WP Consent API categories (personalization_storage → preferences, analytics_storage → statistics + statistics-anonymous, ad_* → marketing, functional always allow). No admin UI: the integration stays dormant when the WP Consent API plugin is not installed.

Older versions are listed in the file changelog.md inside the plugin.

== Upgrade Notice ==

= 1.7.0 =
Elementor forms are now configured page by page. Forms you already had keep their settings. If you copy a page or template with a form after the update, configure the copy in the Avacy settings page, or its consents are not saved.

= 1.6.0 =
WooCommerce: consents are now sent at "Place order" on the classic checkout. Checkout block and express payments get a fallback from the order confirmation page, sent by the WordPress cron. Admin, REST API and failed orders are not recorded: see the changelog. Update outside busy hours.

= 1.5.1 =
If your forms stopped sending consents after you entered the Access Key again, open the "Consent Archive" tab and turn them back on: the update prevents it from happening again, but does not restore them.

= 1.5.0 =
**Updating from 1.3.x?** Only forms with the "Send to Consent Archive" switch on send their consents to Avacy. After updating, open the "Consent Archive" tab and turn the switch on for every form you want to keep sending.

= 1.4.0 =
Adds support for the Avacy v3 banner: update before Avacy moves your webspace to it. The form "Save" switch now decides which forms are sent: only forms whose switch is on are sent, so turn it on again for the forms you want to keep sending.
