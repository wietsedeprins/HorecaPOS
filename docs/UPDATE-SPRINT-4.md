# Update naar Sprint 4 (afrekenen, kassalade, rapporten): stappenplan voor macOS

Duur: ongeveer 20–30 minuten. Gebruikers, toestellen, catalogus, zaalplan en lopende
bestellingen blijven behouden.

> **Belangrijk.** Elk ticket vermeldt **"GEEN GELDIG BTW-KASTICKET"**. Zolang HorecaPOS niet
> GKS 2.0-gecertificeerd is, mag het niet de wettelijke kassa zijn van een zaak die een
> geregistreerd kassasysteem moet gebruiken. Volgens jou is die plicht voor jouw zaak nu
> "nog niet van toepassing". Laat je boekhouder dat bevestigen.

## Wat je nodig hebt

- De update-kit: `horecapos-release-….zip` en `04-migraties-sprint-4.sql`.
- Optioneel: `04b-alles-btw-0.sql` (alle producten op btw 0 %, zie stap 3).
- phpMyAdmin en Cyberduck (SFTP), zoals bij de vorige updates.

---

## Stap 1: Back-up

phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**. Bewaar het bestand.

## Stap 2: Database bijwerken

1. phpMyAdmin → je database → **Importeren** → `04-migraties-sprint-4.sql` → **Starten**.
2. Controle (tabblad **SQL**):

   ```sql
   SELECT COUNT(*) FROM POS_schema_migrations;
   ```

   Verwacht: **21**.

   > **Had je `04-migraties-sprint-4.sql` al eerder geïmporteerd** (vorige kit, toen was de
   > verwachte uitkomst 20)? Importeer dan **alleen** `04c-tafels-samenvoegen.sql`. Daarna is de
   > uitkomst ook **21**. Importeer `04-migraties-sprint-4.sql` niet nog eens: dan krijg je
   > een foutmelding en verandert er niets.

## Stap 3: Alle producten op btw 0 % (jouw keuze "voorlopig alles op 0 %")

Dit kan op twee manieren:

- **In beheer**: Catalogus → elk product → btw ter plaatse en meenemen op **D (0 %)**.
- **In één keer**: phpMyAdmin → **Importeren** → `04b-alles-btw-0.sql`. Dit zet bij álle
  producten beide btw-labels op D. Tablets halen de catalogus vanzelf opnieuw op.

Een product dat je later toevoegt, krijgt het label dat je dan kiest. Zet het dus zelf op D
zolang je boekhouder niets anders zegt. Bestellingen die al openstaan, houden het btw-label van
het moment van bestellen.

## Stap 4: Bestanden uploaden

Zoals vorige keer: pak de zip uit en upload met Cyberduck **alleen** de mappen
`app`, `config`, `database`, `docs`, `public`, `resources`, `scripts`, `vendor`
(kies **Overschrijven**). **Niet**: `.env` en `storage`.

## Stap 5: Controleren

`https://pos.omewiet.be/api/health` → `"status":"ok"`.

## Stap 6: Eerste keer afrekenen (proef)

1. **Herlaad de kassa** op elk toestel (`https://pos.omewiet.be/kassa`, vernieuwen).
2. Meld je aan als **eigenaar of manager** → **Lade** → wisselgeld ingeven (bv. 150) →
   **Lade openen**. Elk toestel waarop afgerekend wordt, heeft een eigen lade. Op een tablet van
   de bediening is dat de "kelnersportemonnee": open die met € 0 als er geen wisselgeld is.
   Bediening mag zelf geen lade openen. Een manager doet dat, of je geeft de rol het recht
   `cash.drawer`.
3. Neem een proefbestelling op een tafel → open de tafel → **Afrekenen**.
   - **Splitsen**: met − en + kies je wat deze persoon betaalt. De rest blijft open op de tafel.
   - **Mee afrekenen**: **+ Tafel mee afrekenen** zet de bestelling van een andere tafel op hetzelfde ticket.
   - **Korting**: % per regel of **Korting op ticket**. Een reden is verplicht. Wie geen manager
     is, vraagt de PIN van een manager.
   - **Betalen**: **Kaart** (eerst op de terminal, daarna hier bevestigen, fooi apart),
     **Cash** (afgerond op 5 cent, met snelknoppen en wisselgeld), **Bon**, **Overige**.
     Combineren mag: eerst de kaart, de rest cash. **Gelijk verdelen** toont het bedrag per persoon.
4. Het ticket verschijnt op het scherm → **Afdrukken** (printvenster van de browser,
   bonbreedte 58 mm) → **Klaar**. De tafel is weer vrij.
5. **Rekening** (op de bestelling) maakt een genummerde pro-formarekening. Die telt niet als betaling.

## Stap 6b: Tafels samenvoegen zonder af te rekenen

Open een tafel → **Tafel samenvoegen** → kies de andere tafel → bevestig. Alles van die tafel
(ook wat al naar de keuken ging) komt bij de geopende tafel, en de andere tafel komt vrij. Er
wordt nog niets afgerekend. Bediening, bar, manager en eigenaar mogen dit. Wat aan die tafel al
apart betaald was, blijft betaald. Een meeneembestelling kan je niet bij een tafel voegen
(andere prijs en btw).

Dit is iets anders dan **+ Tafel mee afrekenen** in het afrekenscherm. Daarmee reken je twee
tafels op één ticket af, zonder ze eerst samen te voegen.

## Stap 7: Terugbetalen

Kassa → **Tickets** → zoek het ticketnummer → **Terugbetalen** → kies welke stuks, hoe
(cash uit de lade, kaart, …) en de reden. Bediening heeft de PIN van een manager nodig. Er
komt een **creditticket** met een eigen nummerreeks dat verwijst naar het oorspronkelijke ticket.

## Stap 8: Dag afsluiten

1. **Rapport** toont het **X-rapport**: omzet tot nu, btw per label, betaalwijzen, fooien,
   kortingen, annuleringen. Er verandert niets.
2. Sluit op elk toestel de **lade**: Lade → **Lade sluiten…** → tel de biljetten en munten. Je
   ziet meteen het verschil met wat er in de lade hoort te zitten.
3. Reken alle tafels af of annuleer ze.
4. **Rapport** → **Dag afsluiten (Z-rapport)**. Het Z-rapport is doorlopend genummerd en kan
   niet meer veranderen. Daarna kan er op die bedrijfsdag niet meer afgerekend worden. Na het
   wisseluur (standaard 05:00) kan het weer.

In **Beheer → Kassa & rapporten** vind je alle Z-rapporten (afdrukken of **CSV** voor Excel en
je boekhouder), alle tickets per dag en de knop **Journaal controleren**. Die controleert of er
achteraf niets aan tickets, lades of rapporten veranderd is, ook niet rechtstreeks in phpMyAdmin.

## iPhone en iPad

- Tik je op een invulveld, dan zoomt het scherm niet meer in. Vroeger bleef de pagina daarna
  verschoven staan.
- Op een iPhone staat onderaan een vaste balk met het totaal, **Bestelling** en **Versturen**.
- Houd rekening met de inkeping en de balk onderaan van nieuwere iPhones.
- Herlaad de kassa na de update. Komen de wijzigingen er niet door, sluit dan het tabblad in
  Safari en open het opnieuw.

## Als er iets misgaat

- **"Open eerst de kassalade op dit toestel"**: Lade → openen (manager).
- **"Deze bedrijfsdag is al afgesloten"**: na een Z-rapport kan je pas na het wisseluur verder.
- Foutpagina met referentiecode → stuur de code. Details staan in `horecapos/storage/logs/`.
- Terug naar de vorige versie: back-up van stap 1 terugzetten en de vorige release-zip
  uploaden. Tickets van na de update gaan dan verloren. Doe dit dus alleen meteen na de update.
