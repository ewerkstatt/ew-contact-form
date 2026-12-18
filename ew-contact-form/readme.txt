=== EW Contact Form ===
Contributors: ewerkstatt
Requires at least: 6.3
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.8.0
License: GPL-2.0-or-later

Contact form with multiple forms, custom fields and optional file upload. Stores submissions in the admin area and deletes them after a configurable period.

== Description ==

Documentation (installation and usage): https://www.ewerkstatt.com/documentations/ew-contact-form/

Shortcode: [ew_contact_form] (dark background) or [ew_contact_form theme="light"].

* Fields: name, email, phone, custom fields, message, files (optional)
* Custom fields per form: text input, checkboxes, radio buttons, dropdown
* File upload (JPG, PNG, WEBP, GIF, PDF): can be enabled, size and number configurable
* Stored in the admin area, automatic deletion including files after a configurable period
* Spam protection without a checkbox, optional Cloudflare Turnstile
* dataLayer event with hashed user data for enhanced conversions
* English by default, German (formal) translation included

== Changelog ==

= 1.8.0 =
* Thank-you page: optionally redirect to a URL after sending instead of showing the text, set per form. The dataLayer event is pushed before the redirect

= 1.7.0 =
* Submission list: only Received, Name, Form and Deleted on are shown by default. Email, Phone, Selection, Files and every custom field can be switched on as columns under "Screen Options"
* English is now the default language. The German (formal) translation is included and is used automatically for German locales (Settings > General > Site Language)
* Generated form IDs now start with "form" instead of "formular"; existing IDs are unchanged
* Date and time follow the WordPress date and time format settings
* Texts saved in the settings (subject, success message, upload hint) are kept as stored

= 1.6.0 =
* Width per field (full width, 3/4, 2/3, 1/2, 1/3, 1/4); on small screens all fields are stacked

= 1.5.0 =
* Custom fields per form: text input, checkboxes, radio buttons, dropdown (label, required, options, order)
* Extra field and choice field from earlier versions are converted to custom fields automatically
* Custom fields appear in the email, admin area, view page and privacy export

= 1.4.0 =
* Multiple forms: create, duplicate, delete; settings per form (recipient, subject, fields, upload)
* Embedding via [ew_contact_form id="..."]; the existing form stays available as [ew_contact_form]
* Submission list can be filtered by form, form name shown in list, detail view and notification
* Retention, privacy link and Turnstile under "Settings" apply to all forms
* Fixed: if two visitors (or two forms) loaded the form in the same second, the second submission was rejected as expired

= 1.3.2 =
* Bulk actions: mark submissions as unread or read

= 1.3.1 =
* Security hardening

= 1.3.0 =
* View link in the notification email: submission and photos can be opened without a WordPress login (mobile optimised, thumbnails, lightbox with swipe)
* The link is valid until the automatic deletion (retention period), random 256-bit token, no access to the admin area
* View link also in the admin detail view
* "Resend notification" button in the detail view
* Submission list: select entries and delete them with "Bulk actions"

= 1.2.0 =
* Email and phone can each be set to required or optional (at least one way to contact is required)

= 1.1.0 =
* Layout: name in the first row, email and phone (half width each) in the second
* Optional extra field (text line) with a freely chosen label, optionally required

= 1.0.0 =
* First version, based on the E-Werkstatt enquiry form plugin
* File upload can be enabled (size, number and formats configurable, PDF included)
* Freely configurable choice field (label, field name, options, single or multiple choice)
* Retention period, subject and texts configurable
