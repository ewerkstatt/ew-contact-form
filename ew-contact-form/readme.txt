=== EW Contact Form ===
Contributors: ewerkstatt
Requires at least: 6.3
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.3.2
License: GPL-2.0-or-later

Kontaktformular mit optionalem Datei-Upload und frei konfigurierbarem Auswahlfeld. Speichert Anfragen im Backend und löscht sie nach einer einstellbaren Frist.

== Description ==

Shortcode: [ew_contact_form] (dunkler Hintergrund) oder [ew_contact_form theme="light"].

* Felder: Name, E-Mail, Telefon, Auswahlfeld (optional), Nachricht, Dateien (optional)
* Auswahlfeld: Bezeichnung, Feldname und Möglichkeiten einstellbar
* Datei-Upload (JPG, PNG, WEBP, GIF, PDF): aktivierbar, Größe und Anzahl einstellbar
* Speicherung im Backend, automatische Löschung samt Dateien nach einstellbarer Frist
* Spam-Schutz ohne Checkbox, optional Cloudflare Turnstile
* dataLayer-Event mit gehashten Nutzerdaten für erweiterte Conversions

== Changelog ==

= 1.3.2 =
* Mehrfachbearbeitung: Anfragen als ungelesen oder gelesen markieren

= 1.3.1 =
* Securiy hardening

= 1.3.0 =
* Ansichtslink in der Benachrichtigungs-Mail: Anfrage und Fotos ohne WordPress-Login abrufbar (mobil optimiert, Vorschaubilder, Lightbox mit Wischen)
* Link gilt bis zur automatischen Löschung (Aufbewahrungsdauer), zufälliger 256-Bit-Token, kein Zugriff auf das Backend
* Ansichtslink auch in der Detailansicht im Backend
* Button „Benachrichtigung erneut senden“ in der Detailansicht
* Anfragenliste: Einträge auswählen und per „Mehrfachbearbeitung“ löschen

= 1.2.0 =
* E-Mail und Telefon einzeln als Pflichtfeld oder optional einstellbar (mindestens ein Kontaktweg nötig)

= 1.1.0 =
* Layout: Name in der ersten Zeile, E-Mail und Telefon (je halbe Breite) in der zweiten
* Optionales Zusatzfeld (Textzeile) mit frei wählbarer Bezeichnung, optional als Pflichtfeld

= 1.0.0 =
* Erste Version, basierend auf dem Anfrageformular-Plugin der E-Werkstatt
* Datei-Upload aktivierbar (Größe, Anzahl, Formate einstellbar, auch PDF)
* Frei konfigurierbares Auswahlfeld (Bezeichnung, Feldname, Möglichkeiten, Einfach-/Mehrfachauswahl)
* Aufbewahrungsdauer, Betreff, Texte einstellbar
