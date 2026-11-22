# Update naar Sprint 5 (printen): stappenplan

Duur: ongeveer 45–60 minuten, waarvan de meeste tijd op de pc in de zaak. Je gegevens blijven
behouden. Deel nergens wachtwoorden, sleutels of koppelcodes in een chat.

**Jouw opstelling (2026-11-22):** Epson **TM-P20** via wifi, 58 mm, zonder snijder, vaste
IP-adressen, en een **pc** in de zaak die altijd aan staat. De verbinding **rechtstreeks (poort 9100)**
werkt; de testbon met é en € is in orde. Er is **geen kassalade**: laat "Kassalade aangesloten" uit.

## Hoe het werkt

```
tablet/kassa ──► pos.omewiet.be ◄── print-bridge op de pc ──► TM-P20 (wifi, 192.168.x.x)
                 (wachtrij)           (vraagt elke 2 s)
```

De server kan je printers niet zien. Daarom vraagt het programmaatje **print-bridge** op de pc
elke 2 seconden of er iets te printen is, en stuurt het door naar de printers.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `05-migraties-sprint-5.sql`;
  - de map `print-bridge` met `print-bridge.php` en `start-print-bridge.cmd`.
- Het IP-adres van elke TM-P20.
- phpMyAdmin en Cyberduck (SFTP), zoals bij de vorige updates.

---

## Deel A: de server bijwerken

### Stap 1: Back-up
phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

### Stap 2: Database
phpMyAdmin → **Importeren** → `05-migraties-sprint-5.sql` → **Starten**. Controle (tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht: **22**.

### Stap 3: Bestanden
Upload met Cyberduck **alleen** de mappen `app`, `config`, `database`, `docs`, `public`,
`resources`, `scripts`, `vendor` (kies **Overschrijven**). **Niet**: `.env` en `storage`.

Daarna `https://pos.omewiet.be/api/health` → `"status":"ok"`.

---

## Deel B: de printers voorbereiden (TM-P20)

1. **Vast IP-adres**: je hebt dit al. Noteer per printer het adres, bv. toog `192.168.1.50` en
   keuken `192.168.1.51`.
2. **Niet automatisch uitschakelen.** Een mobiele printer schakelt zichzelf uit na een tijd zonder
   gebruik. Zet die functie **uit**. Je vindt ze in de Epson-app voor de TM-P20 (Epson TM Utility)
   of op de instellingenpagina van de printer, onder iets als *Auto power off*. Laat de printer
   tijdens de dienst op de lader staan.
3. Zorg dat de pc en de printers in **hetzelfde wifi-netwerk** zitten (niet het gastennetwerk).

---

## Deel C: de print-bridge op de pc (Windows)

### Stap 4: PHP installeren (eenmalig, ±10 min)

1. Ga naar **windows.php.net/download**. Download de **zip** van de nieuwste PHP-versie, variant
   *VS17 x64 Non Thread Safe*.
2. Pak de zip uit naar **`C:\php`**. Daarna staat er `C:\php\php.exe`.
   Installeer ook de nieuwste **Microsoft Visual C++ Redistributable (x64)**:
   **https://aka.ms/vs/17/release/vc_redist.x64.exe** (kies *Installeren* of *Herstellen*).
   Zonder die installatie meldt PHP: *"vcruntime140.dll 14.0 is not compatible with this PHP build"*.
3. Kopieer in `C:\php` het bestand `php.ini-production` naar een nieuw bestand **`php.ini`**.
4. Open `php.ini` met Kladblok:
   - zoek `;extension=openssl` en verwijder de puntkomma vooraan → `extension=openssl`;
   - zoek `;extension_dir = "ext"` en verwijder de puntkomma → `extension_dir = "ext"`;
   - bewaar.
5. Maak de map **`C:\horecapos-bridge`** en zet daarin `print-bridge.php` en
   `start-print-bridge.cmd` uit de kit.
6. Download **https://curl.se/ca/cacert.pem** en zet het bestand ook in `C:\horecapos-bridge`.
   Zonder dit bestand kan PHP op Windows de beveiligde verbinding met pos.omewiet.be niet controleren.

### Stap 5: Printers testen vanaf de pc (zonder server)

Open **Opdrachtprompt** (Start → typ `cmd`) en typ:

```bat
cd C:\horecapos-bridge
```

```bat
C:\php\php.exe print-bridge.php test 192.168.1.50
```

Gebruik het IP-adres van je eigen printer. Komt er een bon "TEST" uit? Dan werkt de
**rechtstreekse verbinding** (poort 9100). Komt er niets uit, probeer dan ePOS-Print:

```bat
C:\php\php.exe print-bridge.php test 192.168.1.50 epos
```

Onthoud per printer welke van de twee werkt. Werkt geen van beide, kijk dan of de printer aan
staat, of het IP-adres klopt (bv. `ping 192.168.1.50`) en of de pc in hetzelfde netwerk zit.

### Stap 6: De bridge koppelen

1. **Beheer → Toestellen** → nieuw toestel, naam "Print-bridge pc", type **Print-bridge** →
   noteer de koppelcode.
2. Typ in de opdrachtprompt (vervang de code door je eigen code):

   ```bat
   C:\php\php.exe print-bridge.php koppel https://pos.omewiet.be ABCD-EFGH
   ```

   Verwacht: `Gekoppeld als "Print-bridge pc"`.

   De koppeling staat in `print-bridge.json`. Deel dat bestand niet. Pc kwijt of gestolen? Trek
   de bridge in via Beheer → Toestellen.

### Stap 7: Automatisch starten met de pc

1. Start → **Taakplanner** → **Basistaak maken…**:
   - naam: *HorecaPOS print-bridge*;
   - trigger: **Bij het opstarten van de computer**;
   - actie: **Een programma starten** → `C:\horecapos-bridge\start-print-bridge.cmd`.
2. Open daarna de eigenschappen van de taak:
   - **Uitvoeren ongeacht of de gebruiker is aangemeld**;
   - tabblad Instellingen: **Als de taak mislukt, opnieuw starten om de 1 minuut**;
   - vink **De taak stoppen als deze langer wordt uitgevoerd dan…** uit.
3. Windows-instellingen → Systeem → **Energiebeheer**: slaapstand op **Nooit**.
4. Herstart de pc één keer. In `C:\horecapos-bridge\print-bridge.log` verschijnt `Gestart`.

---

## Deel D: in HorecaPOS instellen

### Stap 8: Printers toevoegen
**Beheer → Printers → + Printer toevoegen**, per printer:

| Veld | Toog | Keuken |
|---|---|---|
| Naam | Toog TM-P20 | Keuken TM-P20 |
| IP-adres | 192.168.1.50 | 192.168.1.51 |
| Verbinding | wat werkte in stap 5 | wat werkte in stap 5 |
| Papier | 58 mm | 58 mm |
| Print-bridge | Print-bridge pc | Print-bridge pc |
| Reserveprinter | (keuken) | Toog TM-P20 |
| Snijder | uit | uit |
| Kassalade aangesloten | zie hieronder | uit |

Klik **Testbon**. Binnen enkele seconden komt er een bon met *é è ë à ç € …* uit. In de kolom
Status staat dan ✓.

### Stap 9: Wat gaat naar welke printer

- **Per afdeling** (Bar, Keuken) kies je:
  - *Alleen keukenscherm*;
  - *Alleen printer*;
  - *Scherm én printer*.
- **Per kassatoestel** kies je de bonprinter en het moment van afdrukken:
  - *ticket op verzoek*: met de knop **Afdrukken**;
  - *automatisch na afrekenen*.

Elke bon draagt onderaan een **jobnummer**. Bij een storing kan een bon uitzonderlijk twee keer
uitkomen (liever dubbel dan een gemiste keukenbon). Aan het jobnummer zie je dat het dezelfde is.

### Kassalade
De lade gaat open via de bonprinter, met een kabel van de lade naar de printer. **Voor zover wij
weten heeft de TM-P20 geen aansluiting voor een kassalade.** Zet "Kassalade aangesloten" daarom
alleen aan als jouw lade echt met een kabel aan die printer hangt. Hangt je lade anders aan (aan
de pc, een sleutel, …), laat het ons weten: dan zoeken we een oplossing.

## Stap 10: Proef

1. Tablet: herlaad `/kassa`, bestel een drankje en een gerecht, en tik **Versturen**: de bar- en
   de keukenbon komen uit.
2. Annuleer een regel: er komt een bon met **ANNULERING**.
3. Reken af: het ticket komt uit (automatisch of met **Afdrukken**). Een tweede keer geeft
   **KOPIE**.
4. Zet een printer even uit en verstuur iets. Na ±30 s toont de kassa (en het keukenscherm)
   "🖨 … reageert niet". Zet de printer weer aan: de bon komt alsnog uit. Na 2 minuten gaat hij
   naar de reserveprinter.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Niets komt uit, status "nog niet gezien" | Draait de bridge? Kijk in `print-bridge.log`. Taakplanner → taak → Uitvoeren. |
| `Toegang geweigerd` in het logboek | De bridge is ingetrokken. Maak een nieuwe koppelcode en doe stap 6 opnieuw. |
| `vcruntime140.dll … is not compatible` | Visual C++ Redistributable bijwerken (stap 4.2), daarna een nieuwe opdrachtprompt openen. |
| `SSL`/`certificate` in het logboek | `cacert.pem` ontbreekt naast `print-bridge.php` (stap 4.6). |
| "Printer niet bereikbaar" | Printer uit of in slaap (stap B2), ander IP-adres, of pc op een ander wifi-netwerk. |
| Rare tekens in plaats van é of € | Laat het weten met een foto van de bon. |
