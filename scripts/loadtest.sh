#!/usr/bin/env bash
# HorecaPOS - belastingstest (beslissing D12). Werkt met de standaard bash 3.2, curl en awk van macOS.
#
# Gebruik (buiten de openingsuren):
#   1. Beheer -> Toestellen -> toestel "Belastingstest", type "Keuken-/barscherm" -> koppelcode.
#   2. bash scripts/loadtest.sh https://pos.omewiet.be ABCD-EFGH [profiel] [seconden] [toestellen]
#   3. Daarna in Beheer -> Toestellen het toestel "Belastingstest" INTREKKEN.
#
# Profielen:
#   realistisch (standaard) - N schermen die elke 3 s het keukenbord vragen, zoals in de praktijk
#                             (standaard 5 schermen, 180 s: ~1,7 verzoeken/s)
#   stappen                 - verhoogt het tempo per fase (1, 2, 4, 8 verzoeken/s, elk 30 s) en
#                             toont vanaf welk tempo de hosting weigert
#   zwaar                   - N schermen die elke seconde 3 verzoeken doen (stresstest)
set -u

BASE="${1:-}"; CODE="${2:-}"; PROFILE="${3:-realistisch}"; DURATION="${4:-}"; WORKERS="${5:-}"
# Compatibel met de oude volgorde: URL CODE seconden toestellen
case "$PROFILE" in ''|*[!0-9]*) ;; *) WORKERS="${4:-6}"; DURATION="$PROFILE"; PROFILE="zwaar";; esac
if [ -z "$BASE" ] || [ -z "$CODE" ]; then
    echo "Gebruik: bash $0 https://pos.omewiet.be KOPPELCODE [realistisch|stappen|zwaar] [seconden] [toestellen]"; exit 1
fi
case "$PROFILE" in
    realistisch) DURATION="${DURATION:-180}"; WORKERS="${WORKERS:-5}";;
    zwaar) DURATION="${DURATION:-120}"; WORKERS="${WORKERS:-6}";;
    stappen) ;;
    *) echo "Onbekend profiel: $PROFILE (realistisch, stappen of zwaar)"; exit 1;;
esac
case "${WORKERS:-1}" in *[!0-9]*) echo "Aantal toestellen moet een getal zijn."; exit 1;; esac
[ "${WORKERS:-1}" -gt 20 ] && { echo "Maximaal 20 toestellen (bescherming van de server)."; exit 1; }

WORK="$(mktemp -d "${TMPDIR:-/tmp}/horecapos-load.XXXXXX")"
trap 'kill $(jobs -p) 2>/dev/null; rm -rf "$WORK"' EXIT
JAR="$WORK/device.jar"

json_value() { sed -n "s/.*\"$1\":\"\\([^\"]*\\)\".*/\\1/p"; }

echo "Toestel koppelen..."
CSRF=$(curl -sS -c "$JAR" -b "$JAR" "$BASE/api/v1/auth/csrf" | json_value csrf_token)
[ -n "$CSRF" ] || { echo "FOUT: geen CSRF-token ontvangen (klopt het adres?)."; exit 1; }
PAIR=$(curl -sS -c "$JAR" -b "$JAR" -H "Content-Type: application/json" -H "X-CSRF-Token: $CSRF" \
    -X POST "$BASE/api/v1/device/pair" -d "{\"code\":\"$CODE\"}")
case "$PAIR" in *'"device"'*) ;; *) echo "FOUT bij koppelen: $PAIR"; exit 1;; esac
TYPE=$(echo "$PAIR" | json_value type)
[ "$TYPE" = "kds" ] || { echo "FOUT: kies een toestel van type 'Keuken-/barscherm' (nu: $TYPE)."; exit 1; }

# Eén verzoek; schrijft "pad code tijd" naar $out en bewaart de eerste geweigerde response.
request() {
    local id="$1" path="$2" etag="$3" out="$4" jar="$5" line code
    line=$(curl -sS -o "$WORK/b$id.txt" -D "$WORK/h$id.txt" -b "$jar" -c "$jar" \
        ${etag:+-H "If-None-Match: $etag"} -w '%{http_code} %{time_total}' --max-time 30 "$BASE$path" 2>/dev/null || echo "000 30")
    echo "$path $line" >> "$out"
    code=${line%% *}
    if [ "$code" != 200 ] && [ "$code" != 304 ] && [ ! -f "$WORK/first-error.txt" ]; then
        { echo "Eerste geweigerde response ($path, HTTP $code):"; tr -d '\r' < "$WORK/h$id.txt" | grep -iE '^(HTTP|server|retry-after|content-type|x-)' ; echo "Inhoud (begin):"; head -c 300 "$WORK/b$id.txt"; echo; } > "$WORK/first-error.txt"
    fi
    LAST_CODE="$code"
    LAST_ETAG=$(tr -d '\r' < "$WORK/h$id.txt" | awk -F': ' 'tolower($1)=="etag"{print $2}')
}

# Werker: vraagt het keukenbord elke $interval s (en optioneel extra endpoints).
worker() {
    local id="$1" interval="$2" end="$3" out="$4" heavy="$5" jar="$WORK/w$1.jar" etag_kds="" etag_cat="" n=0
    cp "$JAR" "$jar"
    while [ "$(date +%s)" -lt "$end" ]; do
        request "$id" /api/v1/kds "$etag_kds" "$out" "$jar"; [ "$LAST_CODE" = 200 ] && etag_kds="$LAST_ETAG"
        if [ "$heavy" = 1 ] || [ $((n % 20)) -eq 0 ]; then
            request "$id" /api/v1/catalog "$etag_cat" "$out" "$jar"; [ "$LAST_CODE" = 200 ] && etag_cat="$LAST_ETAG"
        fi
        [ "$heavy" = 1 ] && request "$id" /api/health "" "$out" "$jar"
        n=$((n + 1))
        sleep "$interval"
    done
}

# Samenvatting van een resultatenbestand (macOS-awk: geen asort, dus sort gebruiken).
summary() {
    local file="$1" seconds="$2" total errors
    total=$(wc -l < "$file" | tr -d ' ')
    [ "$total" -gt 0 ] || { echo "  (geen verzoeken)"; return; }
    errors=$(awk '$2!="200" && $2!="304"' "$file" | wc -l | tr -d ' ')
    awk '{print $3*1000}' "$file" | sort -n > "$WORK/times.txt"
    echo "  Verzoeken: $total ($(awk -v t="$total" -v d="$seconds" 'BEGIN{printf "%.1f", t/d}') per seconde)"
    printf "  Statuscodes:"; awk '{print $2}' "$file" | sort | uniq -c | awk '{printf " %s=%s", $2, $1}'; echo
    echo "  Fouten (geen 200/304): $errors ($(awk -v e="$errors" -v t="$total" 'BEGIN{printf "%.1f", 100*e/t}')%)"
    echo "  Antwoordtijd: mediaan $(awk -v n="$total" 'NR==int(n*0.5)+1{printf "%.0f", $1}' "$WORK/times.txt") ms," \
        "95% $(awk -v n="$total" 'NR==int(n*0.95)+1{printf "%.0f", $1}' "$WORK/times.txt") ms, max $(tail -1 "$WORK/times.txt" | awk '{printf "%.0f", $1}') ms"
    echo "  Per endpoint:"
    awk '{k=$1" "$2; c[k]++} END{for (k in c) print "    " k " = " c[k]}' "$file" | sort
}

case "$PROFILE" in
    realistisch|zwaar)
        interval=3; heavy=0
        [ "$PROFILE" = zwaar ] && { interval=1; heavy=1; }
        echo "Profiel $PROFILE: $WORKERS schermen, elk om de $interval s, gedurende $DURATION s..."
        END=$(( $(date +%s) + DURATION ))
        i=1; while [ "$i" -le "$WORKERS" ]; do worker "$i" "$interval" "$END" "$WORK/r$i.txt" "$heavy" & sleep 0.3; i=$((i+1)); done
        wait
        cat "$WORK"/r*.txt > "$WORK/all.txt"
        echo; echo "Resultaat ($PROFILE)"; summary "$WORK/all.txt" "$DURATION"
        ;;
    stappen)
        echo "Profiel stappen: 1, 2, 4 en 8 verzoeken per seconde, elk 30 s (pauze 20 s ertussen)..."
        for rate in 1 2 4 8; do
            END=$(( $(date +%s) + 30 ))
            i=1; while [ "$i" -le "$rate" ]; do worker "s$rate-$i" 1 "$END" "$WORK/s$rate-$i.txt" 0 & i=$((i+1)); done
            wait
            cat "$WORK"/s$rate-*.txt > "$WORK/phase$rate.txt"
            echo; echo "Fase: $rate verzoek(en) per seconde"; summary "$WORK/phase$rate.txt" 30
            [ "$rate" -lt 8 ] && sleep 20
        done
        ;;
esac

if [ -f "$WORK/first-error.txt" ]; then echo; cat "$WORK/first-error.txt"; fi
echo
echo "Ter vergelijking: een drukke dienst met 3 tablets en 2 keukenschermen is ongeveer 1,3 verzoeken/s."
echo "Trek nu in Beheer -> Toestellen het toestel van deze test in."
