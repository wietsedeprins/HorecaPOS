#!/usr/bin/env bash
# HorecaPOS - belastingstest (beslissing D12). Werkt met de standaard bash 3.2 en curl van macOS.
#
# Bootst meerdere keukenschermen/tablets na die tegelijk de server bevragen, zwaarder dan in de
# praktijk (elke seconde i.p.v. elke 3-5 s), en meet antwoordtijden en fouten.
#
# Gebruik (buiten de openingsuren):
#   1. Beheer -> Toestellen -> toestel "Belastingstest", type "Keuken-/barscherm" -> koppelcode.
#   2. bash scripts/loadtest.sh https://pos.omewiet.be ABCD-EFGH [seconden=120] [toestellen=6]
#   3. Daarna in Beheer -> Toestellen het toestel "Belastingstest" INTREKKEN.
set -u

BASE="${1:-}"; CODE="${2:-}"; DURATION="${3:-120}"; WORKERS="${4:-6}"
if [ -z "$BASE" ] || [ -z "$CODE" ]; then
    echo "Gebruik: bash $0 https://pos.omewiet.be KOPPELCODE [seconden] [toestellen]"; exit 1
fi
case "$WORKERS" in ''|*[!0-9]*) echo "Aantal toestellen moet een getal zijn."; exit 1;; esac
[ "$WORKERS" -gt 20 ] && { echo "Maximaal 20 toestellen (bescherming van de server)."; exit 1; }

WORK="$(mktemp -d "${TMPDIR:-/tmp}/horecapos-load.XXXXXX")"
trap 'kill $(jobs -p) 2>/dev/null; rm -rf "$WORK"' EXIT
JAR="$WORK/device.jar"

json_value() { sed -n "s/.*\"$1\":\"\\([^\"]*\\)\".*/\\1/p"; }

echo "1/3 Toestel koppelen..."
CSRF=$(curl -sS -c "$JAR" -b "$JAR" "$BASE/api/v1/auth/csrf" | json_value csrf_token)
[ -n "$CSRF" ] || { echo "FOUT: geen CSRF-token ontvangen (klopt het adres?)."; exit 1; }
PAIR=$(curl -sS -c "$JAR" -b "$JAR" -H "Content-Type: application/json" -H "X-CSRF-Token: $CSRF" \
    -X POST "$BASE/api/v1/device/pair" -d "{\"code\":\"$CODE\"}")
case "$PAIR" in *'"device"'*) ;; *) echo "FOUT bij koppelen: $PAIR"; exit 1;; esac
TYPE=$(echo "$PAIR" | json_value type)
[ "$TYPE" = "kds" ] || echo "Let op: toestel is type '$TYPE'; kies bij voorkeur 'Keuken-/barscherm'."

echo "2/3 $WORKERS toestellen gedurende $DURATION s (elk elke seconde: keukenbord, catalogus, health)..."
END=$(( $(date +%s) + DURATION ))
worker() {
    local id="$1" jar="$WORK/w$1.jar" out="$WORK/r$1.txt" etag_kds="" etag_cat="" path etag line code
    cp "$JAR" "$jar"
    while [ "$(date +%s)" -lt "$END" ]; do
        for path in /api/v1/kds /api/v1/catalog /api/health; do
            etag=""
            [ "$path" = /api/v1/kds ] && etag="$etag_kds"
            [ "$path" = /api/v1/catalog ] && etag="$etag_cat"
            line=$(curl -sS -o /dev/null -D "$WORK/h$id.txt" -b "$jar" -c "$jar" \
                ${etag:+-H "If-None-Match: $etag"} -w '%{http_code} %{time_total}' --max-time 30 "$BASE$path" 2>/dev/null || echo "000 30")
            echo "$path $line" >> "$out"
            code=${line%% *}
            if [ "$code" = 200 ]; then
                etag=$(tr -d '\r' < "$WORK/h$id.txt" | awk -F': ' 'tolower($1)=="etag"{print $2}')
                [ "$path" = /api/v1/kds ] && etag_kds="$etag"
                [ "$path" = /api/v1/catalog ] && etag_cat="$etag"
            fi
        done
        sleep 1
    done
}
i=1; while [ "$i" -le "$WORKERS" ]; do worker "$i" & i=$((i+1)); done
wait

echo "3/3 Resultaat"
cat "$WORK"/r*.txt > "$WORK/all.txt"
awk -v dur="$DURATION" '
{ total++; code[$2]++; t[total]=$3*1000; if ($2!="200" && $2!="304") err++ }
END {
  n=asort(t)
  printf "  Verzoeken: %d (%.1f per seconde)\n", total, total/dur
  printf "  Statuscodes:"; for (c in code) printf " %s=%d", c, code[c]; printf "\n"
  printf "  Fouten (geen 200/304): %d (%.1f%%)\n", err, 100*err/total
  printf "  Antwoordtijd: mediaan %.0f ms, 95%% %.0f ms, max %.0f ms\n", t[int(n*0.5)+1], t[int(n*0.95)+1], t[n]
}' "$WORK/all.txt" 2>/dev/null || {
    # macOS-awk kent geen asort: sorteren met sort.
    total=$(wc -l < "$WORK/all.txt" | tr -d ' ')
    errors=$(awk '$2!="200" && $2!="304"' "$WORK/all.txt" | wc -l | tr -d ' ')
    awk '{print $3*1000}' "$WORK/all.txt" | sort -n > "$WORK/times.txt"
    p50=$(awk -v n="$total" 'NR==int(n*0.5)+1{printf "%.0f", $1}' "$WORK/times.txt")
    p95=$(awk -v n="$total" 'NR==int(n*0.95)+1{printf "%.0f", $1}' "$WORK/times.txt")
    max=$(tail -1 "$WORK/times.txt" | awk '{printf "%.0f", $1}')
    echo "  Verzoeken: $total ($(awk -v t="$total" -v d="$DURATION" 'BEGIN{printf "%.1f", t/d}') per seconde)"
    printf "  Statuscodes:"; awk '{print $2}' "$WORK/all.txt" | sort | uniq -c | awk '{printf " %s=%s", $2, $1}'; echo
    echo "  Fouten (geen 200/304): $errors"
    echo "  Antwoordtijd: mediaan ${p50} ms, 95% ${p95} ms, max ${max} ms"
}
echo
echo "Trek nu in Beheer -> Toestellen het toestel van deze test in."
