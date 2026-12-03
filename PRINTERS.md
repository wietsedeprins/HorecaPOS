# Printers: HorecaPOS

Status: **Sprint 5 gebouwd** (goedgekeurd F1–F13, zie `docs/datamodel/sprint-5-voorstel.md`).
Installatie: `docs/UPDATE-SPRINT-5.md`.

## Kernprobleem en oplossing

De applicatie draait bij one.com, de printers staan in het lokale netwerk van de zaak. De server
kan ze niet bereiken. Een kleine **print-bridge** (`scripts/print-bridge.php`, één PHP-bestand)
draait daarom op een toestel in de zaak:
- ze vraagt elke 2 s via uitgaande HTTPS of er printjobs zijn;
- ze levert de jobs af bij de printers in het lokale netwerk.

Er zijn geen inkomende poorten, geen daemons op de hosting en geen WebSocket nodig.

```
kassa/tablet ──HTTPS──► pos.omewiet.be (POS_print_jobs) ◄──HTTPS poll── print-bridge ──TCP 9100 / ePOS-HTTP──► printer
```

## Onderdelen

| Onderdeel | Waar | Wat |
|---|---|---|
| `EscPos`, `Cp858` | `app/Modules/Printing` | ESC/POS-bytes, codetabel PC858 (met €, `ESC t 19`), 32/48 tekens, dubbele grootte, snijden of doorvoeren, ladepuls (`ESC p 0`) |
| `Layouts` | idem | Keukenbon, annulering, kasticket (58/80 mm), X/Z-rapport, testbon; tijden in de tijdzone van de vestiging |
| `PrintService` | idem | Jobs aanmaken, routering, uitleveren aan de bridge, resultaat, reserveprinter, opruimen |
| `print-bridge.php` | `scripts/` | Koppelen (koppelcode), poll, afleveren, bevestigen, bereikbaarheid melden, logboek |

## Drivers (F1)

- **`raw`**: TCP-verbinding naar poort 9100 (of de opgegeven poort), de ESC/POS-bytes gaan
  rechtstreeks naar de printer.
- **`epos`**: Epson ePOS-Print. Een HTTP-POST naar
  `http://IP/cgi-bin/epos/service.cgi?devid=local_printer`, met dezelfde ESC/POS-bytes als hex in
  `<command>`.
- **Browser** (`window.print()`, 58 mm) blijft de terugvaloptie als een toestel geen bonprinter heeft.
- **`epson_sdp`** (Sprint 16): Epson **Server Direct Print**, zonder pc. De printer roept zelf
  `POST /api/v1/print/sdp/{sleutel}` aan (interval bv. 5 s):
  - `ConnectionType=GetRequest` → wij antwoorden met één bon als `PrintRequestInfo` (ePOS-Print,
    ESC/POS-bytes als hex in `<command>`, `printjobid` = id van de job), of leeg;
  - `ConnectionType=SetResponse` met `ResponseFile` (`PrintResponseInfo`) → gelukt of niet per
    `printjobid`; mislukt = opnieuw met oplopende wachttijd (5 s × poging, max. 60 s, max. 10 keer).
  - De sleutel staat alleen als SHA-256 in `POS_printers.sdp_token_hash`; "Nieuwe sleutel" in
    Beheer maakt de oude ongeldig.
  - Getest met een nagebootste printer (PHPUnit en e2e). **Een echte TM-m30III is nog niet getest**
    (doet de uitbater). De TM-P20/TM-P20II kent geen Server Direct Print: die blijft via de bridge.
- Niet gebouwd: Star CloudPRNT (keuze uitbater: alleen Epson).
- **Raspberry Pi als print-bridge**: `scripts/pi-setup.sh` installeert PHP, een eigen gebruiker en
  een systemd-dienst `horecapos-bridge`; daarna koppelen zoals op een pc.

## Betrouwbaarheid (F7, F8)

- Jobs worden aangemaakt **in dezelfde transactie** als de verzending, annulering of betaling.
- De bridge claimt maximaal 5 jobs met een **termijn van 30 s**. Zonder bevestiging gaat een job
  terug in de wachtrij: **minstens één keer geprint**, met het jobnummer op de bon.
- Mislukt een poging, dan volgt een nieuwe na 5, 10, 15 … (max. 60) s. Na 10 pogingen staat de
  job op `failed`, met de knop **Opnieuw** op de kassa en in beheer.
- Wacht een job langer dan **2 min** op een printer die niet gezien wordt, dan gaat hij naar de
  **reserveprinter**. Ladepulsen gaan nooit naar een andere printer.
- Kassa en keukenscherm tonen "printer reageert niet" als er jobs langer dan 20 s wachten of
  mislukten.
- Afgedrukte jobs worden na **14 dagen** opgeruimd (F11). Er is geen cron: dat gebeurt af en toe
  tijdens een poll.

## Veiligheid

- De bridge is een **toestel van type `print_bridge`**, gekoppeld met een koppelcode zoals een
  tablet (F9). Ze ziet alleen de jobs van de printers die aan haar hangen. Intrekken kan in Beheer
  → Toestellen.
- Printeradressen zijn beperkt tot **lokale netwerken** (privé-IPv4, `.local`/`.lan` of een
  naam zonder punt). Zo kan niemand de bridge naar een adres op internet laten sturen.
- Printers beheren vraagt `printers.manage` (eigenaar, manager). Herdrukken gebeurt met de
  bestaande rechten en komt als `print.reprint` in de audit-log.
- `print-bridge.json` op de pc bevat de toestelsleutel. Het staat in `.gitignore` en hoort niet
  gedeeld te worden.

## Belasting

Eén bridge die elke 2 s pollt, geeft +0,5 verzoeken/s. Met een drukke dienst (±1,3/s) blijft het
totaal onder de grens van ±3/s per IP van de hosting. Bij 429/503 wacht de bridge de
`Retry-After` af.

## Nog open

- ~~Kassalade bij de TM-P20~~: **opgelost (2026-11-22)**. De uitbater gebruikt geen kassalade, dus
  "Kassalade aangesloten" blijft uit en er worden geen ladepulsen verstuurd.
- Logo op het ticket (F13: later).
- **Getest bij de uitbater (2026-11-22)**: echte Epson TM-P20 via wifi, verbinding **rechtstreeks
  (TCP 9100)**, testbon correct, inclusief é en €.
