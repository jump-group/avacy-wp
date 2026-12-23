# Changelog

Full history of the Avacy CMP plugin. The same entries of the latest versions are in the Changelog section of `readme.md`, which is what WordPress.org shows.

### 1.7.0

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

### 1.6.1

New plugin name and tags on WordPress.org, and a revised Italian translation.

* The plugin is now called "Avacy CMP – Cookie Banner, Cookie Consent & Cookie Law for GDPR / ePrivacy".
* The Italian translation follows the WordPress.org Italian glossary and style guide.

### 1.6.0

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

### 1.5.2

Complete Italian translation of the plugin.

* Every text of the settings pages is now translated into Italian, with the same terms used in Avacy.

### 1.5.1

A fix for the forms of the "Consent Archive" tab.

* Entering the Access Key again and saving no longer turns your forms off. Before, when Avacy stopped accepting the saved key (for example after you created a new one), every form lost its switch, identification field and data fields, and stopped sending consents.

### 1.5.0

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

### 1.4.1

The settings page now uses the same names as Avacy: "Access Key" and "Consent Archive".

* The key that connects the consent archive is now called "Access Key", as in Avacy. The key you already saved keeps working: nothing to do.
* The "Consent Solution" tab is now "Consent Archive".
* The link in the "Consent Archive" tab opens the Access Key page of Avacy directly.

### 1.4.0

Support for the new Avacy cookie banner, and a faster, more reliable preemptive block.

* **Important: after updating, turn on the "Save" switch of every form whose consents you want to keep sending to Avacy.** Forms with the switch off no longer send their consents. You find the switch in the "Consent Archive" tab of the settings page.
* Ready for the new Avacy banner: the plugin loads the version your webspace is set to. **Update the plugin before Avacy switches your webspace over.**
* Faster pages: the vendor list is kept on your site and refreshed every six hours, so an Avacy outage no longer reaches your visitors.
* More reliable preemptive block: it no longer breaks structured data or modern scripts, and a new webspace key takes effect at once.
* The settings page shows the banner version in use and when the blocking rules were last updated, with a button to update them now.
* Fixes: your credentials are no longer cleared when Avacy is briefly unreachable; uploads from Media no longer end up in the wrong year/month folder; no more fatal error on WordPress 5.3–5.8 with PHP 7.4; no more Contact Form 7 notices in the debug log.
* Security hardening.
* Tested up to WordPress 7.1.

### 1.3.1

Verified and extended compatibility testing up to WordPress 7.0 (Playwright/Playground e2e suite plus manual wp-env QA against WordPress 7.0.1, PHP 8.2 — no errors, warnings or deprecation notices found).

### 1.3.0

Integrate WP Consent API: when the [WP Consent API](https://wordpress.org/plugins/wp-consent-api/) plugin is active, Avacy auto-registers as a compliant CMP, forces `optin` consent type and bridges the banner `avacy_consent` event to `wp_set_consent` via a small JS adapter. Google Consent Mode flags are mapped to WP Consent API categories (personalization_storage → preferences, analytics_storage → statistics + statistics-anonymous, ad_* → marketing, functional always allow). No admin UI: the integration stays dormant when the WP Consent API plugin is not installed.

### 1.2.6

Check if custom vendor list is correctly downloaded before processing blacklist

### 1.2.5

Fixed some links to the cookie banner section in Avacy SaaS;
Fixed webspace key updating process

### 1.2.4

Fix link to consent archive access key generator

### 1.2.2

Fix compatibility bug with Elementor edit page

### 1.2.1

Fix enqueueing banner script

### 1.2.0

Refactor Consent Solution API

### 1.1.7

Fix fatal error when loading HTML in buffer

### 1.1.6

Do not loop through keywords list if list is empty

### 1.1.5

Fix fatal error when CF7 is not installed or enabled

### 1.1.4

Align code repository on SVN

### 1.1.3

Fix CF7 forms detection

### 1.1.2

Align new repo foldering

### 1.1.1

Add missing classes

### 1.1.0

Change default plugin language to English and generate the .pot file.
Minor bug fixes.
Tested up to WordPress 6.7.

### 1.0.9

Fix minor release issues

### 1.0.8

Add only selected fields in payload

### 1.0.7

Restored vendors folder from repository.

### 1.0.6

Removed vendors folder from repository.

### 1.0.5

Fixed a bug made impossible to access CF7 form list.

### 1.0.4

Fixed bug that crashed the plugin if Contact Form 7 did not exist or was not active.

### 1.0.3

Fixed bug that crashed the plugin if Elementor did not exist or was not active.