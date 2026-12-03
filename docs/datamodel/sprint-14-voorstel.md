# Sprint 14: bestellen via QR-code op de tafel, tafels splitsen en een naam geven: voorstel

Status: **goedgekeurd (2026-12-02) en uitgevoerd**: vragen 1–6 zoals voorgesteld:
- module € 10/maand per vereniging, Café De Hoek gratis;
- personeel bevestigt standaard elke QR-bestelling;
- in deze sprint geen online betalen;
- naam per rekening (de vaste tafelnaam kon al gewijzigd worden; max. 40 tekens);
- max. 4 delen per tafel.

Twee onderdelen:
- **A. Bestellen via QR** (S1–S7): een gast scant de QR-code op de tafel en bestelt zelf met zijn
  gsm. Dit wordt een **betalende module** bovenop het abonnement.
- **B. Tafels splitsen en een naam geven** (S8–S10): op één tafel meerdere aparte rekeningen
  ("5A" en "5B"), elk met een eigen naam ("Jan", "verjaardag").

---

## Hoe het nu werkt

- Een tafel heeft al een **naam** (bv. "5" of "Terras 3", max. 20 tekens) en een aantal
  stoelen. De naam pas je aan in Beheer → Verkoop → Zaalplan.
- Per tafel kan er maar **één open bestelling** zijn. De database dwingt dat af.
- Tafels **samenvoegen** kan al (sinds Sprint 4b). Splitsen kan nog niet. Wel kun je bij het
  afrekenen per regel kiezen wie wat betaalt.
- Het abonnement is één bedrag (€ 20/maand) via Mollie. Café De Hoek is gratis.
- De lidkaarten tonen al QR-codes (de bibliotheek is er dus al).

---

## A. Bestellen via QR (betalende module)

### S1. De QR-code per tafel
- Elke tafel krijgt een **geheime, willekeurige code** (128 bits) en een link, bv.
  `https://app.omewiet.be/t/k3J9…`. Uit de code kan niemand het tafelnummer of de vereniging
  afleiden, en ze is niet te raden.
- **Beheer → Verkoop → Zaalplan → QR-codes afdrukken**: een A4 met per tafel een kaartje met de
  QR-code, de naam van de tafel en "Scan om te bestellen". Om te plastificeren of in een
  tafelstandaard te zetten.
- **Nieuwe code** per tafel (of alle tafels): de oude QR-code werkt dan niet meer, bv. als iemand
  een foto deelde.

### S2. Het bestelscherm voor de gast
- Opent in de **browser van de gast**. Geen app, geen account, geen aanmelding.
- Toont:
  - de naam van de vereniging en de tafel;
  - de producten met hun prijs en omschrijving, per categorie;
  - een mandje, een opmerking per regel ("zonder ijs") en een knop **Bestellen**.
- Alleen producten die je aanvinkt als **op het QR-menu** (standaard: alle actieve producten,
  behalve drankkaarten en lidgeld). Uitverkocht = grijs.
- Na het bestellen: "Je bestelling is doorgegeven" en de status (*wacht op bevestiging* →
  *aanvaard* → *klaar*), zolang de pagina open staat. De gast kan ook zien wat de tafel al
  bestelde en hoeveel het totaal is.
- Ledenprijzen, drankkaart en saldo gelden **niet** via QR. Die blijven aan de kassa, omdat een
  gast zich daarvoor zou moeten aanmelden.
- Taal: Nederlands. Frans en Engels kunnen later.

### S3. Aan de kassa: bevestigen
- Standaard moet het **personeel elke QR-bestelling bevestigen**:
  - de kassa toont een melding en een teller "QR (2)";
  - de tafel licht op in het zaalplan;
  - **Aanvaarden**: de regels komen op de open bestelling van de tafel (of er wordt er een
    geopend) en gaan naar keuken en bar, zoals een gewone bestelling;
  - **Weigeren**: met een korte reden, die de gast ziet.
- Optie per vestiging: **meteen doorsturen zonder bevestiging**. Alleen aan te raden als je de
  zaal goed overziet: misbruik komt dan rechtstreeks in de keuken.
- In de audit-log en in het rapport Activiteit staat "via QR" en wie de bestelling aanvaardde.

### S4. Betalen
- **Versie 1: de gast betaalt zoals nu**, aan de toog of aan tafel. De kassa rekent af. Er
  verandert niets aan tickets, Z-rapporten of de kassalade.
- **Later, als aparte stap**: online betalen in de pagina (Bancontact, Payconiq of kaart via
  Mollie). Dat vraagt meer: kosten per betaling, terugbetalen, wat als de keuken het product niet
  meer heeft, en het verband met de kassalade. Ik stel voor dat pas te doen als de module gebruikt
  wordt.

### S5. Misbruik tegengaan
- QR-bestellen werkt alleen als het **aan staat**. Dat kan per vestiging en, optioneel,
  automatisch alleen zolang er een **kassalade open** is (= de zaak is open).
- Grenzen: max. 20 stuks per bestelling, max. 1 bestelling per 30 seconden per tafel, max. 10
  per uur per IP-adres, en een maximumbedrag per bestelling (standaard € 150).
- Elke tafel apart uitschakelen kan (bv. een tafel zonder bediening).
- Personeel bevestigt (S3). Zo komt er nooit ongemerkt iets in de keuken.
- Geen persoonsgegevens van de gast: geen naam, e-mail of telefoon verplicht. In de logboeken
  alleen een ingekort IP-adres, 30 dagen bewaard.

### S6. Betalende module
- **Instellingen → Organisatie en functies → QR-bestellen**: aanzetten kan alleen als de module
  in het abonnement zit.
- **Prijs (voorstel)**: **€ 10 per maand** bovenop het abonnement van € 20, per vereniging
  (niet per tafel).
- **Proef**: inbegrepen in de proef van 15 dagen.
- Via Mollie: het maandbedrag van het abonnement wordt € 30. Aan- en uitzetten gaat in op de
  volgende maand. De factuur toont twee regels (abonnement en QR-bestellen).
- **Platformbeheer**: de module per vereniging gratis geven of blokkeren. Café De Hoek:
  **gratis**, net als het abonnement (zie vraag 2).
- Staat de module uit of loopt het abonnement af: de QR-pagina toont "Bestellen via QR is
  momenteel niet beschikbaar. Bestel aan de toog." en de server weigert bestellingen.

### S7. Datamodel (QR)

| Tabel | Wat |
|---|---|
| `POS_tables` | + `qr_token_hash` (SHA-256), `qr_enabled` |
| `POS_locations` of instellingen | + `qr_ordering_enabled`, `qr_requires_confirmation`, `qr_only_when_open`, `qr_max_amount_cents` |
| `POS_products` | + `on_qr_menu` |
| **nieuw** `POS_guest_orders` | de QR-bestelling: tafel, status (*wacht*, *aanvaard*, *geweigerd*, *vervallen*), reden, wie aanvaardde, verwijzing naar de bestelling, tijdstempels |
| **nieuw** `POS_guest_order_lines` | product, variant, aantal, opmerking, prijs op het moment van bestellen |
| `POS_subscriptions` | + modules (bv. `module_qr`, `module_qr_complimentary`) en het bedrag per module |

Een niet-bevestigde QR-bestelling vervalt na 30 minuten.

---

## B. Tafels splitsen en een naam geven

### S8. Een tafel splitsen
- Aan de kassa, bij een bezette tafel: **Splitsen**. Er komt een tweede, aparte rekening op
  dezelfde tafel: de tafel toont dan **5A** en **5B**, elk met hun eigen bestellingen en hun
  eigen afrekening.
- Voorbeeld: aan een tafel van 4 zitten twee mensen die elkaar niet kennen. Er kunnen tot
  **4 delen** per tafel zijn (A–D, standaard het aantal stoelen, max. 4).
- **Regels verplaatsen** van 5A naar 5B (bv. als iemand bij de verkeerde rekening bestelde).
- Als een deel afgerekend is, verdwijnt het. Is alleen 5A nog open, dan heet de tafel weer "5".
- In het zaalplan van de kassa: één tegel per tafel, met "2 rekeningen". Tik erop en kies A of B.
- Optioneel aantal **gasten** per deel (bv. 2), voor wie dat wil bijhouden. Niet verplicht.
- Samenvoegen van tafels blijft werken: ook een deel kan samengevoegd worden met een andere tafel.

### S9. Een naam geven
- **Elke open rekening kan een naam krijgen**, bv. "Jan", "Familie Peeters" of "verjaardag
  Lisa" (max. 30 tekens). De naam staat op de tegel in het zaalplan, op de keukenbon en op het
  scherm van keuken en bar ("Tafel 5B · Jan"). Niet op het ticket voor de klant, tenzij je dat
  aanvinkt.
- De naam verdwijnt na het afrekenen. Hij komt niet in de rapporten, behalve in de
  detailexport, en wordt na 30 dagen gewist (privacy: het kan een naam van een persoon zijn).
- **De vaste naam van de tafel** ("Terras 3") blijft zoals nu in het Zaalplan. Ik maak de
  maximumlengte groter (van 20 naar 40 tekens), zodat namen als "Grote tafel aan het raam"
  passen.

### S10. Datamodel (tafels)

| Tabel | Wat |
|---|---|
| `POS_orders` | + `table_part` (A–D, standaard A), `label` (naam, max. 30), `guests` (optioneel) |
| | De regel "max. 1 open bestelling per tafel" wordt "max. 1 open bestelling per tafel **en deel**" |
| `POS_tables` | `name` van 20 naar 40 tekens |

Bestaande open bestellingen krijgen deel A. Niets verandert voor wie niet splitst.

---

## Wat niet in deze sprint

- Online betalen via QR (zie S4).
- Foto's van producten en allergenen op het QR-menu (de omschrijving kan al gebruikt worden).
- QR-bestellen aan de **toog** zonder tafel (bv. op een evenement): kan later, met een QR per
  zone in plaats van per tafel.
- Een eigen app (zie het eerdere antwoord over de App Store).

## Testplan (samengevat)

- PHPUnit:
  - QR-code: geheim, nieuwe code maakt de oude ongeldig, uitgeschakelde tafel, module uit of
    abonnement verlopen;
  - grenzen en misbruik;
  - bevestigen en weigeren, met de juiste prijs en zonder ledenprijs;
  - isolatie tussen verenigingen;
  - tafels splitsen, regels verplaatsen, afrekenen per deel en samenvoegen;
  - facturatie van de module, en de migratie van bestaande open bestellingen.
- Browsertest:
  - een gast scant en bestelt op een gsm, de kassa aanvaardt, en de keuken ziet het;
  - een tafel splitsen, een naam geven en per deel afrekenen.

## Vragen aan jou

1. **Prijs van de module**: € 10 per maand per vereniging? Of liever een ander bedrag of per
   tafel?
2. **Café De Hoek**: de QR-module gratis, net als het abonnement?
3. **Bevestigen**: standaard moet het personeel elke QR-bestelling bevestigen (S3). Akkoord, of
   wil je standaard meteen naar de keuken?
4. **Betalen**: in deze sprint alleen aan de toog of aan tafel, en online betalen later (S4).
   Akkoord?
5. **Naam van de rekening** (S9): bedoelde je dit, een naam voor wie aan de tafel zit? Of wil je
   vooral de vaste naam van de tafel kunnen wijzigen? Dat kan nu al in Beheer → Verkoop →
   Zaalplan.
6. **Splitsen** (S8): max. 4 delen (A–D) per tafel, goed?

## Uitvoering: afwijkingen en keuzes

- **Module aan/uit**: niet bij Organisatie en functies maar bij **Instellingen → Abonnement**
  (nemen en opzeggen hangt aan de betaling). QR aan- of uitzetten per vestiging staat bij
  **Verkoop → QR-bestellen**.
- **Meteen doorsturen zonder bevestiging**: de kassa stuurt de QR-bestellingen zelf door bij het
  volgende ophalen (binnen ± 8 s), zolang er een kassa aangemeld is. Zo staat er altijd een
  medewerker en een toestel bij de bestelling.
- **Factuur**: één factuur met twee regels in de omschrijving (abonnement en module).
- **Naam op het ticket**: niet gebouwd (de naam staat nooit op het ticket).
- **Prijs**: de gast ziet de prijs van de vestiging of het evenement; bij het aanvaarden rekent de
  kassa zoals altijd (ook ledenprijs als de rekening van een lid is).
