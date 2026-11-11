# Printers — HorecaPOS

> Sprint 0 bevat **geen** printerintegratie. Dit document legt de beoogde aanpak en de
> beperkingen vast, zodat de rest van de architectuur er rekening mee houdt.

## Kernprobleem

De applicatie draait bij one.com (internet). Bon- en keukenprinters staan in het lokale netwerk
van de zaak (bv. `192.168.1.50:9100`). De webserver kan die printers **niet** bereiken
(geen route, NAT/firewall), en mag dat ook niet via port forwarding (beveiligingsrisico).
Printen moet dus vanuit het **lokale netwerk** gebeuren.

## Opties

| Optie | Werking | Voordelen | Nadelen |
|---|---|---|---|
| **A. Lokale print-bridge** (voorkeur) | Klein programma op een lokaal toestel (mini-pc, Raspberry Pi of de vaste kassa) haalt printjobs op via de REST API (polling, uitgaande HTTPS) en stuurt ESC/POS naar printers via TCP 9100 / USB | Werkt met elke ESC/POS-printer; geen inkomende poorten; kan ook FDM/GKS-koppeling en lade-opening bedienen | Extra lokaal toestel en software om te onderhouden |
| B. Cloud-printers (printer met ingebouwde cloud-polling, bv. "Server Direct Print"/vergelijkbaar) | Printer haalt zelf periodiek jobs op bij een URL | Geen extra toestel | Merkgebonden; beperkte modellen; protocol per fabrikant |
| C. Printen vanuit de browser van de kassa (bv. leveranciers-SDK via lokaal IP) | JavaScript op de tablet stuurt naar printer in hetzelfde netwerk | Geen extra toestel | Mixed-content (HTTPS→HTTP) en CORS-problemen; afhankelijk van één tablet; onbetrouwbaar |
| D. Systeemprintdialoog (`window.print()`) | Gewone print | Simpel | Niet geschikt voor bonprinters (snelheid, opmaak, automatisch printen) |

**Voorstel**: A als standaard, B als optionele driver voor ondersteunde printermodellen.
De keuze wordt definitief gemaakt in Sprint 5 na inventaris van de aanwezige printers.

## Ontwerp printjobs (voorbereiding)

- Tabel `print_jobs` (Sprint 5): id, organization_id, location_id, printer_id, type
  (`kitchen_ticket`, `bar_ticket`, `receipt`, `report`), payload (gestructureerde JSON, **niet**
  vooraf gerenderde ESC/POS), status (`pending`, `claimed`, `printed`, `failed`), attempts,
  claimed_by (bridge-id), timestamps.
- Bridge claimt jobs atomair (`UPDATE … WHERE status='pending' … LIMIT n`), print, en bevestigt.
  Na time-out terug naar `pending` → **at-least-once**; dubbele keukenbon vermijden via
  idempotente job-id die op de bon staat.
- Routering: product → productiegroep → printer per locatie (bv. dranken → bar, warme
  gerechten → keuken). Fallback-printer bij storing.
- Rendering (lettergrootte, tekenset CP858/€-teken, logo, QR-code) gebeurt in de bridge per
  printermodel.
- Kassalade wordt doorgaans via de bonprinter (RJ11/RJ12-kick) geopend → ook een printjob,
  met audit-log.
- Keukendisplays (KDS) zijn een alternatief/aanvulling op keukenbonnen en gebruiken dezelfde
  ticketstroom via de API.

## Te verzamelen informatie

1. Merk en model van alle printers (bon, keuken, bar, label).
2. Aansluiting: netwerk (LAN/Wi-Fi), USB, Bluetooth.
3. Papierbreedte (58/80 mm), snijder ja/nee.
4. Kassalade aanwezig en gekoppeld aan welke printer?
5. Is er een toestel dat permanent aan kan staan in de zaak (voor de bridge)?
6. Netwerk: vaste IP-adressen of DHCP-reservaties mogelijk?
