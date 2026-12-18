# EW Contact Form

WordPress plugin by E-Werkstatt e.U.: contact form with multiple forms, custom fields and optional file upload. Delivery and updates via `repository.ewerkstatt.com`.

Documentation (installation and usage): <https://www.ewerkstatt.com/documentations/ew-contact-form/>

## Features

- Shortcode `[ew_contact_form]` (dark background) and `[ew_contact_form theme="light"]`
- **Multiple forms:** create, duplicate and delete them under "EW Contact Form → Forms"; each has its own recipient, subject, fields and upload. Embed with `[ew_contact_form id="…"]`. The form `default` cannot be deleted. Submissions of deleted forms are kept until the retention period expires
- **Thank-you page:** optionally redirect to a URL after sending instead of showing the text (per form). The dataLayer event is pushed before the redirect
- Fields: name, email and phone side by side, custom fields, message, files (optional), privacy notice without a checkbox
- **Email and phone:** each required or optional, at least one way to contact is required
- **Custom fields** per form: text input, checkboxes, radio buttons, dropdown with label, required yes/no, options (one per line) and order. They appear above the message and in the email, admin area, view page and privacy export. Extra field and choice field from version 1.4 and earlier are converted to custom fields on update. Width per field (full width, 3/4, 2/3, 1/2, 1/3, 1/4; always stacked on mobile). Up to 20 fields per form
- **File upload:** off by default. Configurable: max. size per file, max. number, allowed formats (JPG, PNG, WEBP, GIF, PDF)
- Submissions are stored in the database (admin menu "EW Contact Form") and deleted with their files by WP-Cron after the configured period (default 120 days)
- Email notification (recipient and subject configurable) with a **view link**: the submission and its photos can be opened without a WordPress login, mobile optimised (thumbnails, lightbox with swipe, call and email buttons). The detail view in the admin area has a button to resend the notification (subject prefixed with "[Sent again]"). In the submission list, entries can be selected for bulk actions (mark as read/unread, delete)
- Integration with the WordPress privacy tools (export, erasure, suggested policy text)
- **Languages:** English by default. A German (formal) translation (`de_DE_formal`) is included and is used for all German locales (`de_DE`, `de_AT`, `de_CH`, …) unless a more specific translation file exists. Further languages: add `languages/ew-contact-form-<locale>.mo` (template: `languages/ew-contact-form.pot`)

## Security

- REST endpoint with signed time token, honeypot, rate limit per IP (hashed only, 1 hour), optional Cloudflare Turnstile
- Strict validation and sanitising, output escaped everywhere, database access only with `$wpdb->prepare`/`insert`
- Choice fields (checkbox, radio, dropdown): only values from the list in the settings are accepted
- Uploads: MIME check on the file content, only enabled formats, `getimagesize` comparison, pixel limit, images are re-encoded (removes EXIF/GPS), PDF header check, random file names, fixed extensions
- Files are stored in `wp-content/uploads/ew-contact-form/` with an `.htaccess` block and are delivered only through the admin area (capability check + nonce), PDFs as a download
- No IP addresses in the database
- **View link** (`/?ewcf_view=<token>`): random 256-bit token per submission, valid until the automatic deletion (retention period), 404 afterwards. Page and files are delivered only through this handler, with the headers `noindex`, `no-referrer`, `no-store` and a strict CSP. The upload directory stays blocked. Preview (480 px) and display size (1600 px) are created on first access and deleted together with the submission. Anyone who knows the link can see the submission: share it only with the recipient

### Nginx

`.htaccess` only works on Apache/LiteSpeed. On Nginx, add this block:

```nginx
location ^~ /wp-content/uploads/ew-contact-form/ { deny all; return 404; }
```

## Installation

Upload the plugin from `repository.ewerkstatt.com`, or upload a ZIP of the `ew-contact-form/` folder under Plugins, and activate it. Paste the shortcode into a shortcode block on the page. Settings per form are under "EW Contact Form → Forms", general settings (retention, privacy link, Turnstile) under "Settings".

## Tracking (dataLayer)

After a successful submission an event is pushed to the `dataLayer`:

```js
{
  event: 'ewcf_form_submit',
  ewcf_form: 'default',              // form ID
  ewcf_event_id: '<uuid>',
  ewcf_file_count: 2,
  ewcf_items: 'Jewelry, Watches',    // values of the first choice field (checkbox, radio, dropdown), if any
  ewcf_items_field: 'your_request',  // its technical field name
  user_data: {                       // only if valid, hashed only (SHA-256, hex)
    sha256_email_address: '…',
    sha256_phone_number: '…'
  }
}
```

- The email is trimmed and lower-cased (Gmail: dots in the local part removed).
- The phone number is normalised to E.164 (`0664…` and `0043…` → `+43…`). Numbers without a country code and without a leading 0/00 are discarded.
- Plain-text data never reaches the `dataLayer`.
- Consent is handled by the Tag Manager (Consent Mode, `ad_user_data`); the plugin always fires the event.

## Updates

`includes/class-ewcf-updater.php` connects the bundled `plugin-update-checker/` library in self-hosted mode. The endpoint `https://repository.ewerkstatt.com/?action=get_metadata&slug=ew-contact-form` returns the metadata, the ZIP is stored as `packages/ew-contact-form.zip` on the repository server. The slug must match the plugin folder name. If the library is missing, the plugin keeps working but offers no updates.

For every release, raise `Version` in the plugin header, `EWCF_VERSION` and `Stable tag` in `readme.txt` together.

## Requirements

WordPress 6.3+, PHP 7.4+, PHP extension `fileinfo`, GD or Imagick.

## Constant (optional in `wp-config.php`)

`EWCF_RETENTION_DAYS` overrides the retention period from the settings.
