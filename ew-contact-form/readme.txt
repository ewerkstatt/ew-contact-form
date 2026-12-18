=== EW Contact Form ===
Contributors: ewerkstatt
Requires at least: 6.3
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.6.0
License: GPL-2.0-or-later

Kontaktformular mit mehreren Formularen, eigenen Feldern und optionalem Datei-Upload. Speichert Anfragen im Backend und löscht sie nach einer einstellbaren Frist.

== Description ==

Shortcode: [ew_contact_form] (dunkler Hintergrund) oder [ew_contact_form theme="light"].

* Felder: Name, E-Mail, Telefon, eigene Felder, Nachricht, Dateien (optional)
* Eigene Felder je Formular: Texteingabe, Checkboxen, Radio-Buttons, Dropdown
* Datei-Upload (JPG, PNG, WEBP, GIF, PDF): aktivierbar, Größe und Anzahl einstellbar
* Speicherung im Backend, automatische Löschung samt Dateien nach einstellbarer Frist
* Spam-Schutz ohne Checkbox, optional Cloudflare Turnstile
* dataLayer-Event mit gehashten Nutzerdaten für erweiterte Conversions

== Changelog ==

= 1.6.0 =
* Breite je Feld einstellbar (volle Breite, 3/4, 2/3, 1/2, 1/3, 1/4); auf kleinen Bildschirmen stehen alle Felder untereinander

= 1.5.0 =
* Eigene Felder je Formular: Texteingabe, Checkboxen, Radio-Buttons, Dropdown (Bezeichnung, Pflicht, Möglichkeiten, Reihenfolge)
* Zusatzfeld und Auswahlfeld aus früheren Versionen werden automatisch als eigene Felder übernommen
* Eigene Felder erscheinen in Mail, Backend, Ansichtsseite und Datenschutz-Export

= 1.4.0 =
* Mehrere Formulare: anlegen, duplizieren, löschen; Einstellungen je Formular (Empfänger, Betreff, Felder, Upload)
* Einbindung per [ew_contact_form id="..."]; das bestehende Formular bleibt unter [ew_contact_form]
* Anfragenliste nach Formular filterbar, Formularname in Liste, Detailansicht und Benachrichtigung
* Aufbewahrung, Datenschutz-Link und Turnstile unter "Einstellungen" für alle Formulare
* Behoben: Wurde das Formular von zwei Besuchern (oder zwei Formularen) in derselben Sekunde geladen, wurde die zweite Anfrage als abgelaufen abgelehnt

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
