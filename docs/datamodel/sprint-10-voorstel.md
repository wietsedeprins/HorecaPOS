# Sprint 10: HorecaPOS als dienst voor verenigingen (SaaS): voorstel

Status: **goedgekeurd (2026-11-24) en uitgevoerd**: N1–N13, met de antwoorden en aanpassingen van de uitbater. Update-gids: `docs/UPDATE-SPRINT-10.md`.

- **Hosting blijft voorlopig one.com.** De keuze uit § 2 volgt pas bij de marktintroductie. Gevolgen:
  - **zelf aanmelden staat standaard uit** (`SIGNUP_ENABLED=false`);
  - **Mollie draait in testmodus** tot de marktintroductie;
  - er is **geen cron**: de abonnementsstatus wordt bij elk verzoek uit de datums berekend en
    e-mails worden verstuurd via de bestaande opportunistische taken. `scripts/cron.php`
    staat klaar voor de nieuwe hosting.
- **Mollie:** de uitbater heeft een ontwikkelaarsaccount. Testsleutels komen in `.env` of in
  Beheer, nooit in de chat.
- **N13 (nieuw): betaalterminal via Mollie** (Mollie-terminal, *point of sale*) of *Kaart
  (manueel)*. SumUp blijft in de code voor wie het al gebruikt, maar Mollie wordt de standaard.
- **Proefperiode 15 dagen; € 20 per maand** (een jaarformule kan later).
- **Onderneming:** eerst alles uitwerken, later als onderneming verkopen. Er komen dus nog geen
  eigen facturen; die volgen bij de marktintroductie.
- **Café De Hoek blijft gratis** (instelling *gratis* per organisatie, door jou te wijzigen in
  platformbeheer).
- **Maildienst:** geen voorkeur opgegeven. Standaard `mail()` van de server; SMTP (bv. Brevo of
  Mailjet) is in te stellen in `.env`.

Basis: M8–M10 uit `sprint-9-voorstel.md` zijn al goedgekeurd:
- hosting in de EU met cron en staging, jij kiest;
- abonnementen via **Mollie**;
- platformbeheer zonder toegang tot de kassagegevens, tenzij een vereniging dat toestaat.

Adres: **app.omewiet.be**.

## 1. Waar we staan

- **Er is al een gedeelde database voor meerdere organisaties voorbereid** (sinds Sprint 0):
  - `organization_id` op elke tabel;
  - samengestelde foreign keys, waardoor koppelingen tussen organisaties onmogelijk zijn;
  - elke query filtert op de organisatie van de aangemelde gebruiker.
- **Wat ontbreekt:**
  - zelf aanmelden;
  - e-mail (bevestiging, wachtwoord vergeten);
  - abonnementen;
  - beheer van het platform;
  - export en verwijdering per organisatie;
  - een nulstelling per organisatie;
  - **systematische** tests die proberen bij een andere organisatie te komen.
- **one.com Beginner is niet geschikt voor meerdere verenigingen:**
  - 4 PHP-processen;
  - geen cron (nodig voor abonnementen en herinneringen);
  - één database, dus geen testomgeving;
  - geen SSH.

  Café De Hoek kan daar blijven draaien tot de verhuis klaar is.

## 2. Hostingvergelijking (jij kiest)

Prijzen per maand, exclusief btw, volgens vergelijkingssites van oktober–november 2026. **Vraag
altijd zelf de actuele prijs op** voor je bestelt.

| | **A. Combell Managed VPS** | **B. OVHcloud VPS-1 + Ploi** | **C. Hetzner Cloud CX23 + Ploi** |
|---|---|---|---|
| Datacenter | Brussel (BE) | Frankrijk (EU) | Duitsland / Finland (EU) |
| Server | ± 2 vCPU, 4 GB RAM, 150 GB SSD | 2 vCore, 4 GB RAM, 40 GB NVMe | 2 vCPU, 4 GB RAM, 40 GB |
| Prijs server | ± € 22–27 eerste jaar, daarna **± € 49–59** | **± € 3,81** | ± € 4–6 |
| Beheerpaneel | Inbegrepen (Combell beheert het systeem) | Ploi ± € 8–10 (PHP, MariaDB, cron, SSL, back-ups naar externe opslag) | Ploi ± € 8–10 |
| **Totaal** | **± € 25 → € 55** | **± € 13–15** | ± € 13–16 |
| Wie doet updates van het besturingssysteem? | Combell | Ploi en jij (automatisch in te stellen) | Ploi en jij |
| Ondersteuning | Nederlandstalig, telefonisch, 24/7 | Ticket, Engels/Frans | Ticket, Engels/Duits |
| Cron, SSH, staging | Ja (te bevestigen in de offerte) | Ja | Ja |
| Opmerking | Eenvoudigste beheer, duurst na jaar 1 | Goedkoopst; wat technische zin nodig | **Nu af te raden**: Hetzner beperkt sinds juni 2026 nieuwe servers voor nieuwe klanten |

**Mijn advies:**
- **A** als je zo weinig mogelijk zelf wilt beheren en ondersteuning in het Nederlands wilt.
- **B** als je de kosten laag wilt houden. Ploi regelt het meeste via een webscherm; ik maak een
  stappenplan voor de installatie.

Voor beide geldt:
- de back-ups gaan dagelijks naar een **tweede plaats** (bv. de opslag van een andere aanbieder);
- er is een **testomgeving** (staging) op dezelfde server, met een eigen database.

## 3. Onderdelen van Sprint 10

### A. Aanmelden en e-mail
- **Zelf aanmelden** op `app.omewiet.be/aanmelden`:
  - naam van de vereniging, je naam, e-mail en wachtwoord;
  - een ondernemingsnummer is **optioneel** (een feitelijke vereniging heeft er geen);
  - dan een **bevestigingsmail** met een link die 24 uur geldig is, en pas daarna een account;
  - daarna tweestapsverificatie (zoals nu) en het tabblad Start.
- Optioneel een **voorbeeldcatalogus** (dranken, snacks, drankkaart) die je kunt aanpassen.
- **E-mail via een EU-maildienst** (bv. Brevo of Mailjet, allebei Frans), via SMTP. E-mail dient
  voor:
  - de bevestiging bij het aanmelden;
  - **wachtwoord vergeten** (bestaat nog niet);
  - herinneringen over het abonnement;
  - de maandelijkse archiefherinnering.
- **Bescherming:**
  - limiet per IP en per e-mailadres;
  - geen melding of een e-mailadres al bestaat (zelfde antwoord);
  - een eenvoudige vraag tegen bots, zonder externe diensten.

### B. Abonnement via Mollie
- **Proefperiode 15 dagen**, daarna **€ 20 per maand**.
- De eerste betaling met **Bancontact** of kaart. Dat geeft een **SEPA-domiciliëring** voor de
  volgende betalingen (Mollie Subscriptions).
- Statussen:
  - *proef*;
  - *actief*;
  - *betaling mislukt*: herinneringen en 14 dagen respijt;
  - *alleen lezen*: rapporten, archief en export blijven werken, de kassa niet;
  - *opgezegd*.
- **Nooit gegevens wissen zonder uitdrukkelijke opzegging.** Na een opzegging blijft alles
  **90 dagen** bewaard (export mogelijk). Daarna verwijderen we, tenzij de bewaarplicht anders
  vraagt.
- Facturen: Mollie stuurt per betaling een betalingsbewijs. Een eigen factuur met jouw gegevens
  kan HorecaPOS maken. Vraag aan je boekhouder of jij voor de verkoop van abonnementen
  **btw-plichtig** bent (zie § 5).
- Webhook van Mollie: we vertrouwen de inhoud niet en vragen de status zelf op, zoals bij SumUp.
- Ik test met een nagebootste Mollie. Met jouw **testsleutel** (niet in de chat; je zet hem zelf
  in de instellingen) test je zelf in de testomgeving.

### C. Platformbeheer (voor jou)
- **Aparte aanmelding** `app.omewiet.be/platform`:
  - eigen accounts, losgekoppeld van de verenigingen;
  - tweestapsverificatie verplicht;
  - een kortere sessieduur.
- **Overzicht** van verenigingen:
  - naam en status van het abonnement;
  - aantal toestellen;
  - laatste activiteit;
  - eventuele fouten.
- Acties: proefperiode verlengen, korting of gratis maand geven, en blokkeren bij misbruik. Alles
  komt in een eigen audit-log.
- **Geen toegang tot de kassagegevens.** Een vereniging kan je **tijdelijk toegang** geven voor
  ondersteuning: 24 uur, alleen lezen, de vereniging ziet dat in haar audit-log en kan het altijd
  intrekken.

### D. Isolatie en beheer per organisatie
- **Systematische isolatietest:** een test overloopt **alle** API-routes met een gebruiker en een
  toestel van vereniging B en probeert gegevens van vereniging A te lezen of te wijzigen. Elke
  nieuwe route valt automatisch onder die test.
- **Limieten per organisatie:** aantal toestellen en gebruikers volgens het abonnement, en limieten
  op verzoeken per organisatie.
- **Export van alle gegevens** van één organisatie, als ZIP (CSV + JSON), bij opzegging of op vraag
  (GDPR).
- **Verwijderen** van één organisatie: alleen na opzegging, na de bewaartermijn, en na een export.
- **Nulstelling per organisatie** in Beheer (vervangt het script voor de hele database), met
  dezelfde beveiligingen.

### E. Achtergrondtaken (cron)
- Elke 5 minuten één script: abonnementen nakijken, e-mails versturen, oude sessies en logs
  opruimen, archiefherinneringen.
- Met een vergrendeling, zodat het nooit dubbel loopt.

### F. Verhuis van Café De Hoek
- Een stappenplan:
  1. testomgeving;
  2. export van one.com;
  3. import;
  4. proef;
  5. DNS van `pos.omewiet.be` omzetten (of doorsturen naar `app.omewiet.be`).
- Een **terugvalmogelijkheid**: one.com blijft een week ongewijzigd staan.
- Café De Hoek wordt organisatie nr. 1, eventueel gratis (jouw keuze).

### G. Juridisch (ontwerpteksten, door jou te laten nakijken)
In `docs/juridisch/`, als ontwerp:
- algemene voorwaarden;
- privacyverklaring;
- verwerkersovereenkomst (jij verwerkt kassagegevens voor de verenigingen);
- een lijst van subverwerkers (hosting, Mollie, maildienst).

## 4. Beslissingen

| Nr | Onderwerp | Voorstel | Alternatief |
|---|---|---|---|
| N1 | Hosting | **Jij kiest A of B** (C nu af te raden) | Op one.com blijven (niet geschikt) |
| N2 | Database | **Eén gedeelde database met `organization_id`** (zoals voorbereid) | Een database per vereniging |
| N3 | Aanmelden | **Zelf aanmelden met e-mailbevestiging; ondernemingsnummer optioneel** | Alleen op uitnodiging door jou |
| N4 | E-mail | **EU-maildienst via SMTP** (Brevo of Mailjet) | `mail()` van de server |
| N5 | Abonnement | **Proef 30 dagen, dan per maand of per jaar via Mollie (Bancontact of kaart → domiciliëring)** | Manueel factureren |
| N6 | Wanbetaling | **14 dagen respijt, dan alleen lezen; nooit automatisch wissen** | Meteen blokkeren |
| N7 | Opzegging | **90 dagen bewaren met export, daarna verwijderen** | Langer bewaren |
| N8 | Platformbeheer | **Aparte accounts met verplichte MFA; geen toegang tot kassagegevens zonder tijdelijke toestemming (24 u, alleen lezen)** | Volledige toegang |
| N9 | Isolatie | **Automatische test over alle routes** | Steekproeven |
| N10 | Achtergrondtaken | **Eén cronscript per 5 minuten, met vergrendeling** | Opportunistisch, zoals nu |
| N11 | Verhuis | **Eerst de testomgeving, dan Café De Hoek, met terugval naar one.com** | Meteen alles |
| N12 | Juridisch | **Ontwerpteksten in de repository, nagekeken door een jurist vóór de eerste betalende klant** | Zelf schrijven |

## 5. Vragen aan jou

1. **Hosting:** A (Combell) of B (OVHcloud + Ploi)?
2. **Prijs:**
   - hoeveel per maand en per jaar voor een vereniging (bv. € 15/maand of € 150/jaar)?
   - één prijs, of een kleine en grote formule (bv. volgens het aantal toestellen)?
3. **Proefperiode:** 30 dagen goed?
4. **Maildienst:** heb je een voorkeur (Brevo, Mailjet), of mag ik er een kiezen?
5. **Mollie:** heb je al een Mollie-account? Zo niet, maak er een aan (op naam van jouw bedrijf).
   Deel nooit sleutels in de chat.
6. **Jouw onderneming:**
   - verkoop je de abonnementen als onderneming (met ondernemingsnummer)?
   - laat je boekhouder bekijken of je daarvoor btw-plichtig bent; dat bepaalt de prijs en de
     factuur.
7. **Café De Hoek:** gratis als eerste organisatie, of ook met een abonnement?

## 6. Wat ik test

- **Aanmelden:**
  - een bevestigingslink die verlopen of al gebruikt is;
  - geen verraden e-mailadressen;
  - limieten;
  - na de bevestiging een organisatie met rollen, eigenaar, MFA-verplichting en categorieën.
- **Wachtwoord vergeten:** link eenmalig en 1 uur geldig, alle sessies vervallen, geen
  verraden e-mailadres.
- **Abonnement:**
  - met een nagebootste Mollie, net als SumUp in Sprint 7;
  - de overgangen tussen alle statussen;
  - een webhook waarvan de inhoud niet vertrouwd wordt;
  - "alleen lezen" blokkeert de kassa maar niet de export;
  - er wordt nooit iets gewist zonder opzegging.
- **Platform:**
  - aparte accounts en MFA verplicht;
  - geen toegang tot de kassagegevens;
  - tijdelijke toegang voor ondersteuning, die vervalt na 24 uur;
  - audit-log.
- **Isolatietest** over alle routes, voor twee organisaties.
- **Export en verwijdering** per organisatie, en de nulstelling per organisatie.
- **Cron:** vergrendeling (nooit dubbel) en elke taak apart.
- Upgradepad vanaf Sprint 9, PHP 8.3 en 8.5, eind-tot-eind (aanmelden → proef → betalen →
  kassa).

## Bronnen (hosting en Mollie)

- [Hetzner Cloud pricing 2026 (CloudTally)](https://cloudtally.eu/hetzner-cloud-prices)
- [Hetzner-prijsstijgingen 2026 (Northflank)](https://northflank.com/blog/hetzner-cloud-server-price-increases)
- [Hetzner-status: limited availability of cloud instances](https://status.hetzner.com/incident/0a75c7ae-3377-41dc-aabe-601063724d24)
- [OVHcloud VPS 2027](https://blog.ovhcloud.com/vps-2027/)
- [Goedkope VPS (OVHcloud)](https://www.ovhcloud.com/nl/vps/cheap-vps/)
- [Combell review 2026 (drhosting.be)](https://drhosting.be/combell-review/)
- [Combell review (hostingdirectory.nl)](https://hostingdirectory.nl/reviews/combell/)
- [Ploi pricing](https://ploi.io/pricing)
- [Mollie: recurring payments](https://docs.mollie.com/payments/recurring)
- [Mollie: SEPA Direct Debit](https://docs.mollie.com/docs/sepa-direct-debit)
- [Mollie: direct debit](https://www.mollie.com/payments/direct-debit)
