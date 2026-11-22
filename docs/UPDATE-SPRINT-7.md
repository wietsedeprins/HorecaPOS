# Update Sprint 7 (betaalterminal SumUp): stappenplan

Duur: ongeveer 30–45 minuten. Je gegevens blijven behouden. **Deel nergens API-sleutels in een
chat.** Je geeft ze alleen in Beheer in, en ze worden versleuteld bewaard.

## Wat er verandert

- De kassa stuurt bij **Kaart** het bedrag (met fooi) **zelf naar je SumUp Solo**. Het ticket
  wordt pas gemaakt als de terminal **betaald** meldt. Geen tikfouten meer, en geen "betaald"
  terwijl de kaart geweigerd werd.
- **Fooi** kies je op de kassa: *Geen*, *Afronden*, *5 %*, *10 %* of een *bedrag*. Fooi staat apart
  in de rapporten, zoals nu.
- **Geweigerd of geannuleerd**: de kassa toont de reden, met **Opnieuw** of **Kaart manueel**.
- **Kassa uitgevallen tijdens het betalen?** De betaling gaat niet verloren:
  - ze verschijnt als **"betaald maar nog niet afgerekend"**;
  - bij afrekenen tik je **Betaalde kaartbetaling gebruiken**;
  - of een manager handelt ze af in Beheer.
- **Terugbetalen op de kaart**: bij een creditticket kies je *Kaart, via de terminal (SumUp)*.
- **Kaart manueel** blijft bestaan als reserve (terminal stuk), met een verplichte reden.
- **Oefenterminal**: zonder SumUp, om te oefenen. Een betaling lukt na 4 s; een bedrag dat op
  ,13 eindigt, wordt geweigerd.

## Voorwaarden

- **Een SumUp Solo.** Alleen de Solo is via de Cloud API aan te sturen. Een SumUp Air werkt
  niet op deze manier.
- De updates t/m Sprint 5 en de UI-update zijn geïnstalleerd. Controle (phpMyAdmin, tabblad SQL):

  ```sql
  SELECT COUNT(*) FROM POS_schema_migrations;
  ```

  Verwacht nu: **22**.
- In `.env` op de server staat `APP_URL=https://pos.omewiet.be`. Dan meldt SumUp het resultaat
  ook rechtstreeks (webhook). Zonder https vraagt de kassa het op; dat werkt ook.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `07-migraties-sprint-7.sql`.
- Je SumUp-account (op de computer) en je Solo.
- phpMyAdmin en Cyberduck, zoals bij de vorige updates.

---

## Deel A: de server bijwerken

### Stap 1: Back-up
phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

### Stap 2: Database
phpMyAdmin → **Importeren** → `07-migraties-sprint-7.sql` → **Starten**. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht: **23**.

### Stap 3: Bestanden
Upload met Cyberduck **alleen** de mappen `app`, `config`, `database`, `docs`, `public`,
`resources`, `scripts`, `vendor` (kies **Overschrijven**). **Niet**: `.env` en `storage`.

Daarna `https://pos.omewiet.be/api/health` → `"status":"ok"`.

---

## Deel B: SumUp voorbereiden (in je SumUp-account)

De menunamen bij SumUp kunnen een beetje anders heten dan hieronder. Zoek naar *Developers*
of *Ontwikkelaars*.

1. **Merchant code**: staat in je SumUp-profiel (bv. `MC1A2B3C`).
2. **API-sleutel**: in het ontwikkelaarsgedeelte → *API keys* → maak een sleutel. Hij begint
   met `sup_sk_`. Kopieer hem; je ziet hem maar één keer.
3. **Affiliate key**: in hetzelfde gedeelte → *Affiliate keys* → maak er een aan. Je krijgt een
   **App ID** en een **key**. Volgens SumUp is die nodig voor de Cloud API.

## Deel C: in HorecaPOS instellen

### Stap 4: Aanbieder
**Beheer → Betaalterminal**:
1. Soort **SumUp (Solo)**.
2. Vul merchant code, API-sleutel, Affiliate App ID en key in.
3. **Opslaan**, dan **Verbinding testen**: er verschijnt *Verbinding met SumUp in orde*.

Krijg je een fout?
- *weigert de API-sleutel*: kijk de sleutel en de merchant code na.
- *niet bereikbaar*: de server raakt niet bij SumUp. Laat het weten.

### Stap 5: De Solo koppelen
1. **Meld de Solo af** (op het toestel).
2. Kies op de Solo om te koppelen voor de API. De Solo toont een **koppelcode** van 8 of 9
   tekens.
3. In Beheer → Betaalterminal: vul de code en een naam in (bv. *Solo toog*) →
   **+ Terminal koppelen**.
4. Bevestig zo nodig op de Solo. Tik daarna **Verbinding testen**: de koppeling staat op
   *gekoppeld*. Met **Status** zie je *online* en de batterij.

### Stap 6: Terminal aan de kassatoestellen hangen
Onderaan in Beheer → Betaalterminal kies je per kassatoestel de terminal. Eén Solo mag aan
meerdere toestellen hangen; er loopt wel maar één betaling tegelijk op die Solo. Herlaad daarna
de kassa op die toestellen.

## Stap 7: Proef

1. **Kleine echte betaling**: bestel iets van bv. € 1, Afrekenen → Kaart → fooi *Geen* →
   **Naar Solo toog**. De Solo toont het bedrag; betaal met je eigen kaart. De kassa toont
   **Betaald**.
2. **Annuleren**: start een betaling en tik **Annuleren op de terminal** vóór je de kaart
   aanbiedt. De kassa toont *Geannuleerd, er is niets betaald*.
3. **Terugbetalen**: Menu ☰ → Tickets → het ticket van stap 1 → Terugbetalen → *Kaart, via de
   terminal (SumUp)*. Het geld komt terug op je kaart, zoals SumUp het verwerkt. Er ontstaat
   een creditticket.
4. Kijk in **Beheer → Betaalterminal** onderaan: alle betalingen staan in de lijst.

Wil je eerst oefenen zonder geld? Kies in stap 4 **Oefenterminal**, voeg een oefenterminal toe
en hang hem aan een toestel. Zet daarna terug op SumUp.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| "De terminal kan nu niet betalen" | De Solo staat uit, is niet online of is nog met een andere betaling bezig. |
| "Aan dit toestel hangt geen betaalterminal" | Stap 6. Daarna de kassa herladen. |
| Kassa viel uit tijdens het betalen | Wacht een halve minuut: de melding *betaald maar nog niet afgerekend* verschijnt. Gebruik de betaling bij Afrekenen. |
| Klant betaalde, maar de bestelling werd anders afgerekend | Beheer → Betaalterminal → *Betaald op de terminal, maar zonder ticket* → terugbetalen in de SumUp-app → **Afgehandeld…** met een korte uitleg. |
| Terugbetalen via SumUp lukt niet | De kassa toont de reden van SumUp. Betaal dan cash of via de SumUp-app terug, en kies op de kassa *Kaart (manueel)*. |
| Terminal kwijt of gestolen | Beheer → Betaalterminal → **Ontkoppelen**, en meld het bij SumUp. |
