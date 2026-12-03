# Sprint 17: meerdere vestigingen, met een prijs per extra vestiging: voorstel

Status: **goedgekeurd (2026-12-02)**, met deze antwoorden:
1. **€ 10/maand** per extra vestiging;
2. de nieuwe prijs geldt vanaf de **volgende betaling** (geen pro rata);
3. de QR-module **per vestiging** (per vestiging waar QR-bestellen aan staat, minstens één);
4. **niet gratis tijdens de proef**: tijdens de proef werk je met één vestiging; extra
   vestigingen pas met een gestart abonnement;
5. leden en drankkaarten **gedeeld** over alle vestigingen;
6. hoogstens **10** vestigingen (meer via platformbeheer).

Gevraagd: één eigenaar (één organisatie) met **meerdere vestigingen**, en **per extra vestiging
een extra kost** in het abonnement.

---

## Wat er al is (en blijft)

Het datamodel kent al meerdere vestigingen per organisatie (`POS_locations`). Per vestiging
bestaan nu al:

- **rollen**: iemand kan eigenaar zijn van vestiging A en alleen kelner in vestiging B;
- **de kasgegevens**:
  - tickets en de doorlopende nummering, het financiële journaal (hashketen) en de Z-rapporten;
  - de kassalade en het kasboek;
- **de toestellen en de zaal**:
  - toestellen (een toestel hoort bij één vestiging);
  - zaalplan en tafels, QR-bestellen en QR-punten;
  - printers en de print-bridge;
- **de rest**:
  - evenementen;
  - de beschikbaarheid en prijs van een product per vestiging (de catalogus zelf is gedeeld);
  - het adres en het vestigingseenheidsnummer (KBO).

In Beheer staat op die schermen al een keuzelijst **Vestiging**.

**Wat ontbreekt**:
- een vestiging toevoegen, wijzigen of sluiten;
- de prijs per extra vestiging;
- een overzicht over alle vestigingen samen;
- personeel toewijzen aan een vestiging vanuit één scherm;
- een test van het geheel met twee vestigingen.

---

## W1. Vestigingen beheren (Beheer → Instellingen → Vestigingen)

Alleen de eigenaar (`organization.manage`).

| Actie | Wat er gebeurt |
|---|---|
| **+ Vestiging** | Naam, adres, vestigingseenheidsnummer (optioneel). Er wordt een standaardzaal "Zaal" aangemaakt. De eigenaar krijgt de rol Eigenaar in de nieuwe vestiging. Eerst zie je de nieuwe maandprijs en bevestig je die (W3). |
| **Wijzigen** | Naam, adres, nummer, tijdzone. |
| **Sluiten** | Alleen zonder open kassalade en zonder open bestellingen. De vestiging verdwijnt uit de kassa en de keuzelijsten. Tickets, Z-rapporten en het journaal blijven bewaard en blijven zichtbaar in de rapporten (wettelijke bewaarplicht). Toestellen van die vestiging worden ingetrokken. Vanaf de volgende maand betaal je ze niet meer. |
| **Heropenen** | Een gesloten vestiging weer actief maken (opnieuw met de prijs erbij). |

Nooit volledig wissen: een vestiging met tickets blijft altijd bestaan (status `closed`).

Een vestiging zonder tickets die per vergissing is aangemaakt, kan wel **verwijderd** worden
(dezelfde regel als bij personeel en toestellen in Sprint 13).

## W2. Personeel en toestellen per vestiging

- **Personeel**: bij een gebruiker per vestiging een rol kiezen, of "geen toegang".
  - Eén scherm met een rij per vestiging, in plaats van nu één rol voor de enige vestiging.
  - Een **pincode** blijft per persoon. Wie in twee vestigingen werkt, gebruikt overal dezelfde.
- **Toestellen**: bij het toevoegen kies je de vestiging. Een toestel verhuizen naar een andere
  vestiging kan alleen door het opnieuw te koppelen. Zo blijft een toestel nooit "half" in twee
  vestigingen.
- **Kassa**: geen wijziging. Een gekoppeld toestel werkt altijd in zijn eigen vestiging.

## W3. De prijs: per extra vestiging een toeslag

- De **eerste vestiging** zit in het abonnement (nu € 20/maand).
- **Elke extra actieve vestiging**: een toeslag per maand. Voorstel: **€ 10/maand**, instelbaar
  met `SAAS_LOCATION_PRICE_CENTS`.
  - Platformbeheer kan de prijs per organisatie aanpassen, zoals nu bij de QR-module.
  - Platformbeheer kan extra vestigingen ook **gratis** zetten, net zoals "QR gratis".
- **Tijdens de proef**: extra vestigingen gratis (zoals de QR-module), met een melding hoeveel
  het na de proef wordt.
- **Toevoegen of sluiten tijdens een betaalde maand**: zonder pro rata. De nieuwe prijs geldt
  vanaf de **volgende** maandelijkse betaling.
  - Het Mollie-abonnement wordt bijgewerkt (zoals bij de QR-module).
  - Je krijgt een e-mail met de nieuwe maandprijs.
- **Factuur**: één factuur met een regel per onderdeel:
  - "Abonnement HorecaPOS, 1 maand";
  - "Extra vestiging × 2";
  - "Module QR-bestellen".
- **Gratis organisaties** (zoals Café De Hoek): blijven gratis, ook met meer vestigingen, tenzij
  platformbeheer dat anders zet.
- Het scherm **Abonnement** toont:
  - de opbouw van de maandprijs;
  - het aantal actieve vestigingen;
  - de volgende betaling.

## W4. De QR-module

Voorstel: de QR-module blijft **per organisatie** (één prijs, voor alle vestigingen). QR-bestellen
aan of uit zetten blijft per vestiging, zoals nu. Alternatief: de module per vestiging aanrekenen
(zie vraag 3).

## W5. Overzicht over alle vestigingen

- **Rapporten → Rapporten**: in de keuzelijst bovenaan **"Alle vestigingen"**: omzet,
  topproducten en betaalmiddelen samengeteld, met een tabel per vestiging.
- **Kassa (X/Z), journaal en archief-ZIP blijven per vestiging.** De Z-nummering en de hashketen
  zijn per vestiging, en zo hoort het ook voor de boekhouding.
- **Start** (startcontrole): een lijn per vestiging, bv. "Vestiging B: nog geen printer".
- **Activiteit**: filter op vestiging.

## W6. Wat gedeeld blijft (per organisatie)

- **De catalogus.** Producten, prijzen en btw zijn gedeeld. Per vestiging kan je al een product
  verbergen of een andere prijs geven.
- **Overige instellingen**: btw-regime, functies aan/uit, leden en drankkaarten, het abonnement,
  facturatiegegevens en de afdelingen (Bar, Keuken).

Leden en drankkaarten werken dus in **alle** vestigingen van de organisatie: een lidkaart van
vestiging A werkt ook in B.

## W7. Datamodel (klein)

- `POS_subscriptions`: `location_price_cents` (toeslag per extra vestiging, standaard uit `.env`)
  en `locations_complimentary` (extra vestigingen gratis).
- `POS_locations`:
  - `status` (`active`/`closed`, bestaat al);
  - `closed_at`;
  - `deleted_at` alleen voor het verwijderen zonder tickets, of echt wissen als er niets aan hangt.
- Een eventuele limiet op het aantal vestigingen (bv. 10), om misbruik te vermijden:
  `MAX_LOCATIONS`.
- Geen nieuwe tabellen nodig.

## W8. Veiligheid en isolatie

- Elke route met `location_id` controleert al dat de vestiging bij de organisatie hoort en dat de
  gebruiker er een recht heeft. De isolatietest krijgt een tweede vestiging en controleert dat:
  - een manager van vestiging A niets van B ziet of wijzigt;
  - een toestel van A niets van B ziet of wijzigt.
- Toevoegen en sluiten komen in de audit-log (met de oude en nieuwe maandprijs).

## Testplan (samengevat)

- **PHPUnit**:
  - toevoegen, wijzigen, sluiten (geweigerd met open kassalade), heropenen, verwijderen zonder
    tickets;
  - prijs (proef gratis, toeslag vanaf de volgende betaling, Mollie-abonnement bijgewerkt, gratis
    organisatie, "extra vestigingen gratis");
  - factuur met regels;
  - rollen per vestiging;
  - "Alle vestigingen" in de rapporten;
  - isolatie tussen vestigingen;
  - limiet.
- **Playwright e2e**:
  - tweede vestiging toevoegen (met bevestiging van de prijs);
  - personeel en toestel in vestiging B;
  - verkopen in A en B, Z per vestiging;
  - rapport "Alle vestigingen";
  - abonnement met de nieuwe prijs via nep-Mollie.
- **Upgrade**: de bestaande organisaties houden één vestiging en dezelfde prijs.

## Vragen aan jou

1. **Prijs per extra vestiging**: € 10/maand, of een ander bedrag?
2. **Toevoegen of sluiten tijdens de maand**: zonder pro rata, met de nieuwe prijs vanaf de
   volgende betaling. Akkoord, of wil je pro rata?
3. **QR-module**: één prijs voor de hele organisatie (voorstel), of per vestiging?
4. **Proef**: extra vestigingen gratis tijdens de proef (voorstel), of meteen betalend?
5. **Leden en drankkaarten**: gedeeld over alle vestigingen (voorstel), of per vestiging?
6. **Limiet**: hoogstens 10 vestigingen per organisatie (meer via platformbeheer), akkoord?
