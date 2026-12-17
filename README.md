# EW Contact Form

WordPress-Plugin der E-Werkstatt e.U.: Kontaktformular mit optionalem Datei-Upload und frei konfigurierbarem Auswahlfeld. Auslieferung und Updates über `repository.ewerkstatt.com`.

## Funktionen

- Shortcode `[ew_contact_form]` (dunkler Hintergrund) und `[ew_contact_form theme="light"]`
- **Mehrere Formulare:** unter „EW Contact Form → Formulare“ anlegen, duplizieren, löschen; jedes mit eigenem Empfänger, Betreff, Feldern und Upload. Einbindung mit `[ew_contact_form id="…"]`. Das Formular `default` ist nicht löschbar. Anfragen gelöschter Formulare bleiben bis zum Ablauf der Aufbewahrung erhalten
- Felder: Name, E-Mail und Telefon (optional) nebeneinander, Zusatzfeld (optional), Auswahlfeld (optional), Nachricht, Dateien (optional), Datenschutzhinweis ohne Checkbox
- **E-Mail und Telefon:** je einzeln Pflicht oder optional, mindestens ein Kontaktweg nötig
- **Zusatzfeld:** Textzeile unter E-Mail/Telefon mit frei wählbarer Bezeichnung (z. B. „Betreff“), optional als Pflichtfeld
- **Auswahlfeld:** Bezeichnung und Feldname einstellbar, Möglichkeiten zeilenweise in einem Textfeld, Mehrfach- oder Einfachauswahl, immer optional. Leere Liste = Feld wird nicht angezeigt
- **Datei-Upload:** standardmäßig aus. Einstellbar: max. Größe je Datei, max. Anzahl, erlaubte Formate (JPG, PNG, WEBP, GIF, PDF)
- Anfragen werden in der Datenbank gespeichert (Backend: Menü „EW Contact Form“) und nach der eingestellten Frist (Standard 120 Tage) samt Dateien per WP-Cron gelöscht
- Benachrichtigung per E-Mail (Empfänger und Betreff einstellbar) mit **Ansichtslink**: Die Anfrage samt Fotos ist ohne WordPress-Login abrufbar, mobil optimiert (Vorschaubilder, Lightbox mit Wischen, Anrufen- und E-Mail-Button). In der Detailansicht im Backend lässt sich die Benachrichtigung per Button erneut senden (Betreff mit Präfix „[Erneut gesendet]“). In der Anfragenliste lassen sich Einträge auswählen und per „Mehrfachbearbeitung“ gesammelt löschen
- Integration in WordPress-Datenschutzwerkzeuge (Export, Löschung, Textvorschlag)

## Sicherheit

- REST-Endpunkt mit signiertem Zeit-Token, Honeypot, Rate-Limit je IP (nur gehasht, 1 Stunde), optional Cloudflare Turnstile
- Strikte Validierung und Sanitizing, Ausgabe überall escaped, Datenbankzugriff nur mit `$wpdb->prepare`/`insert`
- Auswahlfeld: Es werden nur Werte aus der Liste der Einstellungen akzeptiert
- Uploads: MIME-Prüfung am Dateiinhalt, nur aktivierte Formate, `getimagesize`-Abgleich, Pixelgrenze, Neu-Kodierung der Bilder (entfernt EXIF/GPS), PDF-Kopfprüfung, zufällige Dateinamen, feste Endungen
- Dateien liegen in `wp-content/uploads/ew-contact-form/` mit `.htaccess`-Sperre und werden nur über das Backend (Rechteprüfung + Nonce) ausgeliefert, PDFs als Download
- Keine IP-Adressen in der Datenbank
- **Ansichtslink** (`/?ewcf_view=<token>`): zufälliger 256-Bit-Token je Anfrage, gilt bis zur automatischen Löschung (Aufbewahrungsdauer), danach 404. Seite und Dateien kommen nur über diesen Handler, Header `noindex`, `no-referrer`, `no-store`, strikte CSP. Das Upload-Verzeichnis bleibt gesperrt. Vorschau (480 px) und Anzeigegröße (1600 px) werden beim ersten Abruf erzeugt und mit der Anfrage gelöscht. Wer den Link kennt, sieht die Anfrage: Link nur an den Empfänger weitergeben

### Nginx

`.htaccess` wirkt nur unter Apache/LiteSpeed. Unter Nginx diesen Block ergänzen:

```nginx
location ^~ /wp-content/uploads/ew-contact-form/ { deny all; return 404; }
```

## Installation

Plugin aus `repository.ewerkstatt.com` bzw. als ZIP des Ordners `ew-contact-form/` unter Plugins hochladen und aktivieren. Shortcode in einen Shortcode-Block der Seite einfügen. Einstellungen je Formular unter „EW Contact Form → Formulare“, allgemeine (Aufbewahrung, Datenschutz-Link, Turnstile) unter „Einstellungen“.

## Tracking (dataLayer)

Nach erfolgreichem Absenden wird ein Event in den `dataLayer` geschrieben:

```js
{
  event: 'ewcf_form_submit',
  ewcf_form: 'default',              // Formular-ID
  ewcf_event_id: '<uuid>',
  ewcf_file_count: 2,
  ewcf_items: 'Schmuck, Uhren',      // nur wenn das Auswahlfeld aktiv ist
  ewcf_items_field: 'ihr_anliegen',  // technischer Feldname laut Einstellung
  user_data: {                       // nur wenn gültig, nur gehasht (SHA-256, hex)
    sha256_email_address: '…',
    sha256_phone_number: '…'
  }
}
```

- E-Mail wird getrimmt und kleingeschrieben (Gmail: Punkte im lokalen Teil entfernt).
- Telefon wird nach E.164 normalisiert (`0664…` und `0043…` → `+43…`). Nummern ohne Landesvorwahl und ohne führende 0/00 werden verworfen.
- Klartext-Daten gelangen nie in den `dataLayer`.
- Einwilligung steuert der Tag Manager (Consent Mode, `ad_user_data`), das Plugin feuert das Event immer.

## Updates

`includes/class-ewcf-updater.php` bindet die gebündelte Bibliothek `plugin-update-checker/` im Self-Hosted-Modus an. Der Endpunkt `https://repository.ewerkstatt.com/?action=get_metadata&slug=ew-contact-form` liefert die Metadaten, das ZIP liegt als `packages/ew-contact-form.zip` auf dem Repository-Server. Der Slug muss dem Plugin-Ordnernamen entsprechen. Fehlt die Bibliothek, bleibt das Plugin voll funktionsfähig, bietet aber keine Updates an.

Bei jedem Release `Version` im Plugin-Header, `EWCF_VERSION` und `Stable tag` in `readme.txt` gemeinsam erhöhen.

## Anforderungen

WordPress 6.3+, PHP 7.4+, PHP-Erweiterung `fileinfo`, GD oder Imagick.

## Konstante (optional in `wp-config.php`)

`EWCF_RETENTION_DAYS` überschreibt die Aufbewahrungsdauer aus den Einstellungen.
