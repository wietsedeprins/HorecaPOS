# Sprint 7: betaalterminal koppelen: voorstel

Status: **goedgekeurd (H1–H12) en gebouwd (2026-11-23)** met **SumUp Solo** (Cloud API).
Installatie: `docs/UPDATE-SPRINT-7.md`. Sprint 6 (GKS 2.0) is
uitgesteld op vraag van de uitbater (2026-11-22).

## 0. Keuzes bij het bouwen

- Aanbieder: **SumUp** (de uitbater heeft één SumUp-terminal). Alleen de **Solo** is via de Cloud
  API aan te sturen. Paden en velden komen uit de officiële SDK `@sumup/sdk` 0.2.5, want de
  documentatiewebsite was vanuit de bouwomgeving niet bereikbaar.
- De fooi wordt op de kassa gekozen (H3). SumUp kan ook fooi op de Solo vragen (`tip_rates`);
  dat is niet gebruikt.
- Een lopende betaling wordt na 4 min op de terminal gestopt en na 10 min "verlopen". Ze kan
  daarna nog altijd "betaald" blijken (webhook of controle) en komt dan bij "betaald zonder
  ticket".
- Terugbetalen via SumUp gebeurt **vóór** het creditticket; lukt het creditticket daarna niet,
  dan staat de terugbetaling bij "zonder ticket" in beheer.

## 1. Nu

"Kaart" is een manuele betaling: de bediening tikt het bedrag op een losse terminal en bevestigt
daarna in HorecaPOS. Dat geeft twee risico's:
- de bediening tikt een verkeerd bedrag;
- de bediening bevestigt in HorecaPOS terwijl de betaling op de terminal mislukt is.

## 2. Doel

De kassa stuurt het bedrag zelf naar de terminal. Het ticket wordt pas afgesloten als de
terminal "betaald" meldt. Manueel blijft mogelijk als reserve.

## 3. Wat op jouw hosting kan

Je hosting heeft geen achtergrondprocessen en geen open verbinding naar de zaak. Daarom komen
alleen betaalaanbieders in aanmerking die hun terminal **via internet (cloud-API)** laten
aansturen:

| Aanbieder | Hoe | Resultaat | Bancontact |
|---|---|---|---|
| **Mollie Terminal** | Betaling aanmaken met methode `pointofsale` en `terminalId` | Status opvragen + webhook | Ja, de terminal is beschikbaar in België (te bevestigen) |
| **Viva (Cloud Terminal API)** | Verkoopverzoek met eigen `sessionId` | Sessie opvragen of webhook | Ja |
| **SumUp Solo (Cloud API)** | Checkout naar een gekoppelde lezer | Webhook (status via de SumUp-API) | Te bevestigen |

Een terminal die alleen **in het lokale netwerk** werkt (veel Worldline- en CCV-toestellen) kan
alleen via een lokaal programma, zoals de print-bridge. Dat vraagt het protocol van de
leverancier (vaak niet openbaar) en is veel meer werk. **Welke terminal heb je nu? Zie § 6.**

## 4. Hoe het werkt (voor alle aanbieders gelijk)

```
kassa ──► pos.omewiet.be ──(API)──► aanbieder ──► terminal (klant betaalt)
  ▲   elke 2 s: "al betaald?"        │
  └──────── pos.omewiet.be ◄── webhook of status opvragen
```

1. De bediening kiest **Kaart (terminal)**: het bedrag (eventueel met fooi) gaat naar de
   terminal. De kassa toont "Wacht op betaling… · Annuleren".
2. De server bewaart het verzoek in `POS_terminal_payments`:
   - status `pending`, `succeeded`, `failed`, `cancelled` of `expired`;
   - het bedrag en de fooi;
   - de referentie van de aanbieder;
   - het toestel en de medewerker.
3. De kassa vraagt elke 2 s de status op bij **onze** server. Die vraagt het zo nodig aan de
   aanbieder, of heeft het al via de webhook gekregen.
4. Bij **betaald** maakt de server het ticket. De kaartbetaling hangt eraan vast, in **dezelfde
   transactie**. Een kaartbetaling kan nooit aan twee tickets hangen.
5. Lukt het ticket niet (verbinding weg, kassa gesloten), dan blijft de betaling staan als
   **"betaald, nog niet op een ticket"**. De kassa en beheer tonen een melding om ze alsnog te
   koppelen of terug te betalen. Er gaat geen geld verloren zonder spoor.

## 5. Beslissingen

| # | Vraag | Aanbeveling | Alternatief |
|---|---|---|---|
| H1 | Aanbieder | **Eén aanbieder bouwen, die jij kiest (§ 6), achter een algemene `PaymentTerminal`-interface**, plus een **simulator** om te testen en te oefenen | Meerdere aanbieders tegelijk |
| H2 | Terminal per toestel | **In beheer: terminals ophalen bij de aanbieder en per kassatoestel één terminal kiezen** (zoals de bonprinter) | Elke keer kiezen |
| H3 | Fooi | **Op de kassa ingeven vóór het versturen** (snelknoppen 5 % / 10 % / afronden / bedrag); het totaal gaat naar de terminal; de fooi apart in rapporten (zoals nu) | Fooi op de terminal (niet bij elke aanbieder) |
| H4 | Wachten | **Kassa vraagt elke 2 s; na 3 min "verlopen"**. De bediening kan annuleren, de server annuleert ook bij de aanbieder | Langer wachten |
| H5 | Webhook | **Ja, als extra** (sneller, en werkt ook als de kassa uitvalt). De webhook vertrouwt niets uit het bericht zelf: de server vraagt de status altijd opnieuw op bij de aanbieder | Alleen opvragen |
| H6 | Mislukt of geweigerd | **Duidelijke melding met de reden van de aanbieder; opnieuw proberen of andere betaalwijze** | — |
| H7 | Betaald zonder ticket | **Melding op de kassa en in beheer: koppelen aan de bestelling, of terugbetalen** (met reden en audit) | Alleen in beheer |
| H8 | Terugbetalen | **Kaart-terugbetaling via de API van de aanbieder vanuit het creditticket**, als de aanbieder dat toelaat. Anders zoals nu manueel | Altijd manueel |
| H9 | Manueel "Kaart" | **Blijft bestaan als reserve** (terminal of internet stuk), met reden verplicht; zichtbaar in X/Z | Weghalen |
| H10 | API-sleutel | **Ingeven door eigenaar of manager in Beheer → Betaalterminal**, versleuteld bewaard (`SecretBox`, zoals MFA), nooit terug te lezen of te loggen. **Niet in de chat** | In `.env` |
| H11 | Testen | **Eerst met de testmodus van de aanbieder (testsleutel), daarna één echte betaling van een klein bedrag** | — |
| H12 | Rechten | **Terminal-betaling: `payments.take`** (zoals nu); terminals beheren en sleutel ingeven: nieuw recht `terminals.manage` (eigenaar, manager) | Hergebruik `printers.manage` |

**Datamodel (indicatief):**
- `POS_payment_providers`: per organisatie aanbieder, testmodus, versleutelde sleutel en
  webhookgeheim;
- `POS_payment_terminals`: terminal-id bij de aanbieder, naam, toestel;
- `POS_terminal_payments`: zoals in § 4.2, met `ticket_id` en een unieke koppeling;
- `POS_ticket_payments.terminal_payment_id`.

## 6. Vragen aan jou (inventaris)

1. **Welke betaalterminal gebruik je nu?** Merk, type en aanbieder (bv. Worldline Yomani, CCV,
   Payconiq, SumUp, Mollie, Viva …).
2. Ben je bereid **over te stappen** naar een aanbieder met een cloud-API (Mollie, Viva of
   SumUp) als je huidige terminal niet koppelbaar is? Vergelijk zelf de tarieven: die verschillen
   per aanbieder en per kaarttype.
3. Hoeveel terminals, en aan welke toestellen (vaste kassa aan de toog, of mobiel aan tafel)?
4. Fooi via de kassa (H3): ja of nee?
5. Akkoord met H1–H12?

## 7. Wat ik nodig heb om te testen

- Een **testsleutel** van de gekozen aanbieder. Die geef je **niet in de chat**: ik vraag hem op
  via een beveiligd formulier, of je geeft hem zelf in Beheer in.
- Toegang van deze omgeving tot de API van de aanbieder (bv. `api.mollie.com`). Daar vraag ik
  toestemming voor zodra je gekozen hebt.

## Bronnen

- Mollie: [Setting up terminal](https://docs.mollie.com/docs/setting-up-terminal),
  [Terminals API](https://docs.mollie.com/reference/terminals-api),
  [Testing point-of-sale](https://docs.mollie.com/docs/in-person-payments-testing),
  [Mollie Terminal](https://www.mollie.com/growth/product-spotlight-terminal)
- Viva: [Cloud Terminal API](https://developer.viva.com/apis-for-point-of-sale/card-terminals-devices/rest-api/),
  [Integraties België](https://www.viva.com/en-be/vendor-solutions/integrations)
- SumUp: [Cloud API](https://developer.sumup.com/terminal-payments/cloud-api),
  [Readers API](https://developer.sumup.com/api/readers)
