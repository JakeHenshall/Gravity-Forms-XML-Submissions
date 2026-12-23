# Gravity Forms XML Submissions

A WordPress plugin that creates configurable XML attachments from Gravity Forms submissions and attaches them to the form's email notifications.

## Features

- Per-form configuration on a dedicated settings screen (under **Forms → XML Submissions**)
- Choose exactly which notifications receive the XML attachment
- Map XML elements to values from six sources:
  - **Form field** — any field or sub-field ID on the form. Multi-input fields (such as name, checkboxes, product or consent) and list fields are written as readable text; multi-select values keep Gravity Forms' JSON format
  - **Fixed text** — a constant string
  - **Entry ID** — the Gravity Forms entry ID
  - **Generated reference** — a text prefix + entry ID (e.g. `APP-1042`)
  - **Form title** — the form's title
  - **Submission date and time** — entry creation time in `DATE_ATOM` format
- Custom XML root element name per form (defaults to `submission`)
- Up to 100 mappings per form

## Security

- Generated XML files are written to a protected `uploads/gfxs-attachments/` directory:
  - `.htaccess` denies all web access (Apache); `index.html` prevents listing on other servers
  - Files are created with `0600` permissions and unpredictable names
- Files are deleted at the end of the request that generated them
- An hourly WP-Cron sweep removes any files left behind by a crashed request, even while Gravity Forms is inactive; deactivating the plugin removes them all
- Settings are stored **without autoloading**, so they don't load on every frontend request
- All settings input is whitelisted: forms and notifications must exist, and element names, value sources and field IDs must be well formed. A mapping to a deleted field is kept and shown as unavailable
- Only the forms you edit are submitted when you save; every other form keeps its stored configuration, and if the server cuts a save short, a form that arrived incomplete keeps its stored configuration and a warning is shown
- Uninstalling removes all plugin data: settings, cron event, and generated files

## Requirements

- WordPress 6.5+
- PHP 7.4+ with the DOM extension
- Gravity Forms

## Installation

1. Copy the plugin folder to `wp-content/plugins/gravity-forms-xml-submissions/`
2. Activate the plugin in WordPress admin
3. Go to **Forms → XML Submissions**, or use the **Settings** link on the Plugins screen

## Usage

1. Open the form and tick **Enable XML attachments for this form**
2. Tick the notifications that should carry the attachment
3. Set the **XML root element** name (letters, digits, `_`, `-`, `.`; must start with a letter or underscore)
4. Click **Add mapping** and configure each row:
   - **XML element** — the element name to create
   - **Value source** — where the value comes from
   - The third column adapts: a field picker for *Form field*, a text input for *Fixed text* / *Generated reference*, nothing for the rest
5. **Save Changes**

## Known limitation

Attachments are deleted when the request that sends the notification ends. Gravity Forms' own background notifications are supported, because the file is created by the request that sends the email. If an SMTP plugin **queues** mail for later delivery (e.g. a background email queue), the file will be gone by the time the queued message is sent. Turn off the SMTP plugin's queue when using this plugin.

## Development

```bash
php tests/run-tests.php
```

The tests stub WordPress and Gravity Forms, so they need neither. They cover the PHP; check changes to `assets/settings.js` in a browser.

## Changelog

### 1.2.0

- **Changed output:** list fields are now written as readable text (`One, Two`, or JSON for multi-column lists) instead of serialised PHP (`a:2:{i:0;…}`). Check any system that reads this value
- Security: on multisite, a single request that sent notifications for two sites could attach one site's submission to the other site's email when their form and entry IDs matched; each site's temporary files also stay in its own folder
- Security: `tests/run-tests.php` could be run by anyone over HTTP when the whole folder was deployed; it now only runs from the command line
- Security: deactivating the plugin removes every generated file, not just those over an hour old, on every site when deactivated network-wide, and the hourly sweep keeps running while Gravity Forms is inactive
- Fixed: on sites with many forms, forms past PHP's `max_input_vars` limit could never be saved. Only edited forms are now submitted
- Fixed: a save cut off exactly between two forms was lost without a warning
- Fixed: an entry changed between two notifications in the same request (for example by Gravity Forms' background worker) sent the second email with outdated XML
- Fixed: if a temporary file disappeared mid-request, that notification was sent without its XML; the file is now rebuilt
- Fixed: mapping a whole Product or Consent field produced an empty element; its sub-values are now listed
- Fixed: attachments set by another plugin as a single path were discarded
- Fixed: browsers no longer restore half-edited values on reload, which could cause a false "cut off" warning
- Fixed: the settings screen overflowed sideways on phones, hiding the value column and Remove buttons; mappings now stack as cards
- Performance: on a site with 46 forms and about 400 mappings, the settings page is 65% smaller, and a one-form save sends 43 values instead of 1,452 and runs about 50 database queries instead of 183
- Performance: the settings option is no longer queried on every admin and AJAX request, and the next save turns autoloading off on sites that started on 1.0.0
- Usability: forms are collapsible and show whether they are on, inactive, in the trash or have unsaved changes; active forms come first; unconfigured trashed forms are hidden
- Usability: element names are checked before saving, so a typo no longer discards the row; leaving with unsaved changes asks for confirmation; **Add mapping** stops at the 100-mapping limit
- Accessibility: every control is named by its column and mapping number; new rows receive focus; ticked checkboxes stay visible in high contrast mode; the help tooltip, which was cut off by the table, is now plain visible text


### 1.1.1

- Security: form titles are escaped in admin warning notices (WordPress prints those as raw HTML, and titles can be edited by non-administrators)
- Security: attachment files are created exclusively (`x` mode) and set to `0600` before any submission data is written
- Fixed: invalid UTF-8 and the non-characters U+FFFE/U+FFFF no longer produce malformed XML
- Fixed: mapping the parent ID of a multi-input field (checkboxes, name, address) now outputs the combined value instead of an empty element and a spurious log entry
- Fixed: notifications with numeric-looking IDs now show as ticked on the settings screen (previously they appeared unticked and were dropped on the next save)
- Fixed: the "Settings saved." confirmation is now displayed
- Fixed: mapping rows with invalid element names or no field selected raise a warning instead of disappearing silently; field selection is now required in the browser
- Fixed: truncated settings saves are also detected when the cut falls inside the last mapping row (end-of-section sentinel)
- Fixed: activation via WP-CLI or network activation skipped setup; the cleanup cron is now also scheduled on load if missing
- Fixed: translations load on `init` (avoids WordPress 6.7+ "loaded too early" notices)
- Fixed: the per-request XML cache is keyed by form and entry, not entry alone
- Fixed: uninstall cleans every site on multisite
- Performance: field choices are computed once per form on the settings screen; display-only fields (HTML, section, page) are no longer offered; the cleanup cron no longer creates uploads date folders
- Accessibility: each form section is a labelled group; the help button has an accessible name; tooltips stay open while hovered, no longer close when clicked, and dismiss with Escape from anywhere (WCAG 1.4.13); the root element field has a format hint linked via `aria-describedby`

### 1.1.0

- Security: attachments now written to a protected, non-web-accessible uploads sub-directory with `0600` permissions and unpredictable filenames (was: predictable names in the shared temp directory)
- Security: hourly cron sweep removes orphaned attachment files left by crashed requests
- Fixed: saving settings no longer wipes configurations of inactive, trashed, or absent forms
- Fixed: settings saves cut off by PHP's `max_input_vars` limit (large installs with many forms/mappings) are detected via a per-form rendered-row integrity counter — affected forms keep their stored configuration instead of losing mappings, and an admin warning explains what happened
- Fixed: enabled-but-incomplete form configurations are no longer saved (previously attached empty XML skeletons)
- Fixed: control characters illegal in XML 1.0 are stripped from values, preventing malformed XML from pasted content
- Performance: XML is generated once per entry per request and reused across multiple matching notifications
- Performance: settings option no longer autoloaded on every request
- Added: size guard — XML above 8 MB is not attached (most mail servers reject it anyway); failure is logged via Gravity Forms logging
- Added: log entry when a mapped field is missing from an entry (e.g. deleted form field)
- Added: `uninstall.php` removes all plugin data on deletion
- Accessibility: all mapping controls labelled; individually-labelled Remove buttons; real tooltip button with `aria-describedby`, focus support, Escape dismissal; focus preserved after row removal; live-region announcements; horizontally scrollable mapping table; 24 px help target
- Fixed: double-submit guard no longer leaves the form permanently disabled after using the browser back button

### 1.0.0

- Initial release
