# Sprint 6: GKS 2.0 voorbereiden: voorstel

Status: **uitgesteld** (uitbater, 2026-11-22: "sla voorlopig Sprint 6 over"). Het voorstel blijft
staan voor later. Geen juridisch advies: de GKS-plicht en de regels moet
je boekhouder bevestigen.

## 1. Wat we weten (onderzocht op 2026-11-22)

- **Wettelijke basis**: Ministerieel Besluit van 29/04/2024 over de technische aspecten van de
  certificatie van een geregistreerd kassasysteem. De volledige technische beschrijvingen
  (o.a. GraphQL-mutaties en use cases) publiceert de FOD Financiën op
  geregistreerdkassasysteem.be.
- **Documenten van de FOD** (volgens de GKS 2.0-pagina):
  - *API-protocol FDM – FinCloud*, v1.10, 13/04/2026;
  - *Detailbeschrijving FDM* (NL v1.0, EN v1.2);
  - use cases;
  - een certificatiedocument (bijgewerkt 25/09/2026).
- **De FDM** is via internet verbonden met de FinCloud van de FOD en krijgt daarlangs
  instructies. Volgens de detailbeschrijving "mag de FDM niet met toepassingen van derden
  verbonden worden".
- **Kassasoftware én FDM moeten gecertificeerd zijn.** Een leverancier spreekt van
  "versie 2.1 van de GKS 2.0-specificaties". Dat is niet officieel bevestigd.
- **Wie**: horeca met meer dan € 25.000 excl. btw per jaar aan restaurant- en cateringdiensten.
  Dranken tellen niet mee. Je uitbater meldde: "nog niet van toepassing".
- **Overgang**: nieuwe zaken starten sinds 1/7/2026 meteen met GKS 2.0. Voor bestaande zaken
  spreken de bronnen elkaar tegen (2026–2029). De eigen datum staat in de e-service GKS.
- **Werkregistratie**: een GKS registreert Arbeid IN/UIT per medewerker met het INSZ-nummer. Een
  bron meldt dat dit sinds 1/7/2026 geen voorwaarde meer is voor de doelgroepvermindering. Dat
  moet je laten bevestigen.

## 2. Wat we (nog) niet weten

Deze documenten kon ik **niet lezen**. De website geregistreerdkassasysteem.be is vanuit deze
omgeving niet bereikbaar:
- hoe de kassa precies met de FDM praat (welke mutaties, welke gegevens, lokaal of via de cloud);
- wat de FDM teruggeeft (btw-berekening, handtekening, QR-code, tellers);
- wat er op het ticket moet staan;
- wat er gebeurt zonder internet;
- hoe de certificatie van kassasoftware verloopt en wat ze kost.

**Gevolg**: een echte FDM-koppeling bouwen zonder die specificatie zou gokken zijn. Dat stel ik
niet voor.

## 3. Wat ik wél voorstel voor Sprint 6

Onderdelen die nu al nuttig zijn, en die we later toch nodig hebben voor GKS 2.0:

| # | Onderdeel | Waarom nu |
|---|---|---|
| G1 | **Oefenmodus** per toestel: aparte, genummerde oefentickets met "OEFENING – GEEN VERKOOP", niet in omzet, lade of Z-rapport | Nieuw personeel leren werken zonder echte tickets; GKS kent trainingsverrichtingen |
| G2 | **Prikklok** (Arbeid IN/UIT) per medewerker op de kassa, met overzicht en export in beheer | Handig voor de planning; een GKS vraagt dit. INSZ **niet** opslaan tot het verplicht is (G3) |
| G3 | INSZ-veld: **nog niet bouwen** | Gevoelig gegeven (rijksregisternummer); alleen als je boekhouder bevestigt dat het nodig is, en dan versleuteld |
| G4 | **Archief-export** voor de bewaarplicht (7 jaar): tickets, betalingen, Z-rapporten, journaal en kasbewegingen per periode als ZIP (CSV + JSON) met controlegetal, vanuit beheer | De back-ups van one.com blijven maar 7 dagen; dit punt staat al open in `COMPLIANCE.md` |
| G5 | **Journaal uitbreiden**: prikklok en oefentickets ook in de hashketen | Alles wat fiscaal telt, blijft controleerbaar |
| G6 | **FDM-koppeling**: alleen de plaats voorzien (bestaande `FiscalDevice`), **niets bouwen** tot we de officiële specificatie hebben gelezen | Geen werk dat we moeten weggooien |
| G7 | **Stappenplan certificatie** in `COMPLIANCE.md`: welke documenten, welke vragen aan de FOD en de boekhouder | Zodat je weet wat er nodig is als de GKS-plicht er wel komt |

Datamodel (indicatief, details na akkoord):
- `POS_tickets.ticket_type` krijgt `training`, met een eigen nummerreeks;
- `POS_devices.training_mode`;
- `POS_work_sessions` (wie, toestel, in, uit, bron);
- een recht `reports.export` voor de archief-export.

## 4. Alternatief

Sprint 6 overslaan tot de GKS-plicht duidelijk is, en eerst **Sprint 7 (betaalterminal)** of
**Sprint 8 (rapportage, boekhoudexport)** doen. G4 (archief-export) past dan in Sprint 8.

## 5. Vragen

1. Akkoord met G1–G7? Of liever het alternatief (§ 4)?
2. Wil je de prikklok (G2) gebruiken? Zo ja: moet het personeel ook zelf zijn uren zien?
3. Mag ik de officiële documenten lezen? Dat kan op twee manieren:
   - je geeft deze sessie toestemming om ze te downloaden;
   - je downloadt ze zelf van geregistreerdkassasysteem.be (GKS 2.0 → technische documenten)
     en zet ze in de repository of in de chat.
4. Heeft je boekhouder al bevestigd dat de zaak niet GKS-plichtig is (dranken tellen niet mee)?

## Bronnen

- GKS 2.0, FOD Financiën: https://www.geregistreerdkassasysteem.be/nl/gks-20-1
- Ministerieel Besluit 29/04/2024:
  https://etaamb.openjustice.be/nl/ministerieel-besluit-van-29-april-2024_n2024004476
- API-protocol FDM – FinCloud 1.10:
  https://www.geregistreerdkassasysteem.be/sites/default/files/FPSFIN_API_PROTOCOL_FDM_FINCLOUD_1.10_20260414.pdf
- Detailbeschrijving FDM v1.2 (EN):
  https://www.geregistreerdkassasysteem.be/sites/default/files/public/content/download/files/DETAILED_DESCRIPTION_FDM_v1.2_ENG_20240920.pdf
- Huis van de Horeca, deadlines en drempel:
  https://www.huisvandehoreca.be/nl/kenniscentrum/blog/geregistreerd-kassasysteem-gks-horeca
- RSZ, dagelijkse registratie horeca:
  https://www.socialsecurity.be/site/v2/dimona/nl/dimona/scenario/procedures/daily-registration-horeca
- Checkbox (leverancier, niet officieel): http://checkbox.be/nieuws/verplicht-vanaf-1-januari-2026/
