#!/usr/bin/env bash
# EW Contact Form: Smoke-Test fuer Token, Rate-Limit und Upload (gegen STAGING ausfuehren!)
#
# Aufruf (Git Bash oder WSL):
#   BASE=https://staging.example.com bash ewcf-smoke-test.sh
#   UPLOAD=1 BASE=... bash ewcf-smoke-test.sh     # zusaetzlich Upload-Tests (Upload im Formular aktivieren)
#   TS=1     BASE=... bash ewcf-smoke-test.sh     # nur Turnstile-Test
#   RATE=1   BASE=... bash ewcf-smoke-test.sh     # zusaetzlich Rate-Limit-Test (erschoepft das Limit der IP bis zur naechsten vollen Stunde) (Turnstile-Keys gesetzt)
#
# Hinweise:
# - Jeder erfolgreiche Submit speichert einen Eintrag (Name "Curl Test") und sendet eine Mail an den
#   eingestellten Empfaenger. Auf Staging den Empfaenger auf eine Testadresse setzen.
# - Der Test verbraucht das Rate-Limit (5 pro Stunde und IP). Danach gilt fuer deine IP eine Stunde Sperre,
#   oder Zaehler zuruecksetzen:
#   wp db query "DELETE FROM wp_options WHERE option_name LIKE 'ewcf\_rl\_%'"
# - Mit aktivem Turnstile schlagen die normalen Tests fehl: dort Turnstile fuer den Test ausschalten
#   (einen der beiden Keys leeren) und den Turnstile-Test separat mit TS=1 laufen lassen.

set -u

BASE="${BASE:-}"
if [ -z "$BASE" ]; then
  echo "Bitte BASE=https://deine-staging-url setzen." >&2
  exit 2
fi
API="${BASE%/}/wp-json/ew-contact-form/v1"
MIN_WAIT="${MIN_WAIT:-4}"   # Sekunden, MIN_AGE im Plugin ist 3
UPLOAD="${UPLOAD:-0}"
TS="${TS:-0}"

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
PASS=0
FAIL=0

get_token() {
  curl -s "$API/token" | sed -n 's/.*"token":"\([^"]*\)".*/\1/p'
}

# submit TOKEN MESSAGE [weitere curl-Argumente...]  ->  gibt "HTTP-CODE BODY" aus
submit() {
  local token="$1" msg="$2" out
  shift 2
  out="$(curl -s -w '|%{http_code}' -X POST "$API/submit" \
    -F "form_id=default" \
    -F "name=Curl Test" \
    -F "email=curltest@example.com" \
    -F "phone=+43 1 2345678" \
    -F "message=$msg" \
    -F "token=$token" \
    "$@")"
  printf '%s %s' "${out##*|}" "${out%|*}"
}

# check BESCHREIBUNG ERGEBNIS ERWARTETER_CODE [ERWARTETER_TEXT_IM_BODY]
check() {
  local name="$1" result="$2" want_code="$3" want_text="${4:-}"
  local code="${result%% *}" body="${result#* }"
  if [ "$code" = "$want_code" ] && { [ -z "$want_text" ] || [[ "$body" == *"$want_text"* ]]; }; then
    echo "  OK    $name  ($code)"
    PASS=$((PASS + 1))
  else
    echo "  FAIL  $name  erwartet $want_code ${want_text:+/ \"$want_text\"}, erhalten: $code $body"
    FAIL=$((FAIL + 1))
  fi
}

summary() {
  echo
  echo "Ergebnis: $PASS bestanden, $FAIL fehlgeschlagen"
  [ "$FAIL" -eq 0 ]
  exit $?
}

# ---------------------------------------------------------------------------
if [ "$TS" = "1" ]; then
  echo "[Turnstile] Submit ohne Turnstile-Antwort muss scheitern"
  t="$(get_token)"; sleep "$MIN_WAIT"
  check "ohne cf-turnstile-response abgelehnt" "$(submit "$t" "CURLTEST Turnstile ohne Antwort")" 400 "Spam-Pr"
  summary
fi

echo "Ziel: $API"
t="$(get_token)"
if [ -z "$t" ]; then
  echo "Kein Token erhalten. URL, Plugin-Status und Permalinks pruefen." >&2
  exit 2
fi
echo

echo "[1] Normaler Submit"
sleep "$MIN_WAIT"
res="$(submit "$t" "CURLTEST Normaler Submit")"
if [ "${res%% *}" = "429" ]; then
  echo "  ABBRUCH  Rate-Limit ist fuer deine IP schon erreicht, bevor der Test etwas gesendet hat."
  echo "           Zaehler pruefen:  wp db query \"SELECT option_name, option_value FROM wp_options WHERE option_name LIKE 'ewcf\\_rl\\_%'\""
  echo "           Zuruecksetzen:    wp db query \"DELETE FROM wp_options WHERE option_name LIKE 'ewcf\\_rl\\_%'\""
  echo "           Steht dort EIN Eintrag mit hohem Wert, teilen sich alle Besucher eine IP (Proxy/CDN):"
  echo "           dann Filter ewcf_client_ip setzen."
  exit 3
fi
check "Submit mit frischem Token" "$res" 200 '"ok":true'

echo "[2] Replay: derselbe Token ein zweites Mal"
check "wiederverwendeter Token abgelehnt" "$(submit "$t" "CURLTEST Replay")" 400 '"ok":false'

echo "[3] Zu schnell: Submit direkt nach Token-Ausgabe"
t="$(get_token)"
check "Submit ohne Wartezeit abgelehnt" "$(submit "$t" "CURLTEST Zu schnell")" 400 '"ok":false'

echo "[4] Validierungsfehler verbraucht den Token nicht"
t="$(get_token)"; sleep "$MIN_WAIT"
check "zu kurze Nachricht -> 422" "$(submit "$t" "kurz")" 422 '"ok":false'
check "gleicher Token, korrigiert -> 200" "$(submit "$t" "CURLTEST Nach Validierungsfehler")" 200 '"ok":true'

echo "[5] Parallel-Burst: 10 gleichzeitige Submits mit EINEM Token"
t="$(get_token)"; sleep "$MIN_WAIT"
for i in $(seq 1 10); do
  ( submit "$t" "CURLTEST Burst $i" > "$TMP/burst$i" ) &
done
wait
ok_count="$(grep -l '^200 ' "$TMP"/burst* | wc -l | tr -d ' ')"
if [ "$ok_count" -eq 1 ]; then
  echo "  OK    genau 1 von 10 angenommen"
  PASS=$((PASS + 1))
else
  echo "  FAIL  $ok_count von 10 angenommen (erwartet: 1)"
  FAIL=$((FAIL + 1))
fi

echo "[6] Honeypot: Fake-Erfolg ohne Speichern"
t="$(get_token)"; sleep "$MIN_WAIT"
check "Honeypot liefert ok:true" "$(submit "$t" "HP-TEST Honeypot gefuellt" -F "website=http://spam.example")" 200 '"ok":true'
echo "  HINWEIS  Manuell pruefen: im Backend darf KEIN Eintrag mit 'HP-TEST' vorhanden sein."

if [ "$UPLOAD" = "1" ]; then
  echo "[7] Upload"
  # gueltiges 1x1-PNG
  printf 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' | base64 -d > "$TMP/ok.png"
  # PHP-Code mit Bild-Endung und Bild-MIME-Angabe
  printf '<?php echo 1; ?>' > "$TMP/fake.jpg"

  # Relative Dateinamen im Temp-Ordner: Windows-curl kann MSYS-Pfade wie /tmp/... nicht lesen.
  t="$(get_token)"; sleep "$MIN_WAIT"
  check "gueltiges PNG angenommen" "$(cd "$TMP" && submit "$t" "CURLTEST Upload PNG" -F "files[]=@ok.png;type=image/png")" 200 '"ok":true'

  t="$(get_token)"; sleep "$MIN_WAIT"
  check "PHP als .jpg abgelehnt" "$(cd "$TMP" && submit "$t" "CURLTEST Upload Fake" -F "files[]=@fake.jpg;type=image/jpeg")" 422 '"ok":false'
  echo "  HINWEIS  Manuell pruefen: gespeicherte PNG im Backend sichtbar, im Upload-Ordner nur zufaellige Hex-Namen."
fi

if [ "${RATE:-0}" = "1" ]; then
echo "[8] Rate-Limit: weitere Submits bis HTTP 429"
tokens=()
for i in $(seq 1 8); do tokens+=("$(get_token)"); done
sleep "$MIN_WAIT"
accepted=0
got429=0
for i in $(seq 0 7); do
  res="$(submit "${tokens[$i]}" "CURLTEST Rate $i")"
  code="${res%% *}"
  if [ "$code" = "200" ]; then
    accepted=$((accepted + 1))
  elif [ "$code" = "429" ]; then
    got429=1
    break
  fi
done
if [ "$got429" -eq 1 ]; then
  echo "  OK    429 nach $accepted weiteren angenommenen Submits (Limit 5 pro Stunde und IP gesamt)"
  PASS=$((PASS + 1))
else
  echo "  FAIL  kein 429 nach 8 Versuchen. Rate-Limit greift nicht, oder REMOTE_ADDR wechselt (Proxy/CDN)?"
  FAIL=$((FAIL + 1))
fi
else
  echo "[8] Rate-Limit-Test uebersprungen (RATE=1 setzen). Achtung: sperrt deine IP danach bis zur naechsten vollen Stunde."
fi

echo
echo "Aufraeumen: Testeintraege im Backend loeschen (Name 'Curl Test'), Rate-Limit-Zaehler bei Bedarf zuruecksetzen."
summary
