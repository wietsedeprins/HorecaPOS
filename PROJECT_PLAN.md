# Projectplan — HorecaPOS

## Doel

Een professioneel kassasysteem (POS) voor de Belgische horeca, als volwaardig alternatief voor
commerciële restaurantkassa's. Eerst in gebruik bij één horecazaak, daarna als commercieel
product (SaaS) voor meerdere organisaties.

## Uitgangspunten

- Productie op one.com **Beginner** op `pos.omewiet.be`: PHP 8.5, MariaDB 10.11.19 (1 database),
  geen SSH, geen cron, max. 4 gelijktijdige PHP-processen; beheer via SFTP en phpMyAdmin.
- Modulaire PHP-monoliet, PDO, REST API, responsive webfrontend (zie `ARCHITECTURE.md`).
- Geen verplichte Node.js-runtime, permanente achtergrondprocessen of eigen WebSocket-server.
- Wettelijke vereisten (btw, GKS/SCE, GDPR) zijn ontwerpinput vanaf dag één (`COMPLIANCE.md`).
- Kwaliteit: elke sprint levert geteste, gedocumenteerde, deploybare software op.

## Sprintoverzicht (indicatief)

| Sprint | Inhoud | Resultaat |
|---|---|---|
| **0** | Architectuur, projectstructuur, technische basis, documentatie | Deze levering. Geen functionaliteit. |
| 1 *(afgerond, live op pos.omewiet.be sinds 2026-11-21)* | Datamodel-review + eerste functionele migraties: organisaties, locaties, gebruikers, rollen, rechten. Authenticatie (wachtwoord voor beheer, PIN voor personeel), audit-log. Frameworkkeuze herbevestigen (ADR). | Inloggen, rollen, beheer gebruikers |
| 2 *(afgerond; update-kit klaar, nog niet live)* | Catalogus: categorieën, producten, varianten/modifiers, prijzen, btw-tarieven (6/12/21/0 %), allergenen | Productbeheer |
| 3 *(afgerond incl. MFA; update-kit klaar, nog niet live)* | Zaalplan en tafels; bestellingen openen, regels toevoegen, doorsturen naar keuken/bar (KDS via polling) | Bestellen zonder afrekenen |
| 4 *(afgerond incl. 4b; update-kit klaar, nog niet live)* | Afrekenen: splitsen, kortingen, betaalwijzen (cash, kaart manueel), kasladesessies, Z-/X-rapporten | Afrekenen zonder externe integraties |
| 5 *(afgerond; update-kit klaar, nog niet live)* | Printen: lokale print-bridge, keukenbonnen, klantentickets (ESC/POS) | Bonnen en tickets |
| UI *(tussensprint, afgerond; update-kit klaar)* | Bediening op gsm en tablet: kleuren, knoppen, uitschuifpaneel, afrekenen in 2 stappen, menu, thema, app-icoon (U1–U16) | Aangenamere kassa |
| 6 *(niet nodig voor de doelgroep verenigingen; voorstel bewaard in `docs/datamodel/sprint-6-voorstel.md`)* | Compliance-traject GKS/SCE (indien van toepassing): FDM-integratie, VSC, gecertificeerde tickets | Wettelijk conforme kassa |
| 7 *(afgerond; SumUp Solo; update-kit klaar)* | Betaalterminals (bv. via API van de PSP), fooien | Geïntegreerde kaartbetaling |
| 8 *(afgerond; update-kit klaar)* | Rapportage, export boekhouding (algemeen dagboek), archief (bewaarplicht), voorraad voor alle producten, activiteit (wie deed wat) | Beheerrapporten |
| Live *(afgerond; update-kit klaar)* | Btw-regime "niet btw-plichtig", startcontrole, proefdraaien, nulstelling, terugvalplan | In gebruik bij verenigingen |
| 9 *(afgerond; update-kit klaar)* | Functies voor verenigingen: drankkaarten, evenementen, ledenprijzen, vrijwilligers, kasboek | Vereniging-klaar |
| 10 *(afgerond; update-kit klaar; hosting voorlopig one.com, zelf aanmelden staat uit)* | SaaS: zelf aanmelden, abonnement via Mollie, Mollie-betaalterminal, isolatie, export/verwijderen, platformbeheer, juridische concepten | Commercieel product (na onderneming en juridische controle) |

De volgorde van 4–6 kan wijzigen na juridisch advies over de GKS-plicht (zie `COMPLIANCE.md`):
**het systeem mag niet in productie als kassa gebruikt worden vóór die vraag beantwoord is.**

## Definition of Done (per user story)

- Code volgt de modulestructuur; geen SQL buiten repositories; prepared statements.
- Unit- en featuretests; integratietests voor database-logica.
- Geen nieuwe beveiligingswaarschuwingen; invoer gevalideerd; autorisatie gecontroleerd.
- Migratie (indien nodig) + bijgewerkte `DATABASE.md`.
- `CHANGELOG.md` bijgewerkt.
- Werkt op tablet (touch), smartphone en desktop.

## Risico's

| Risico | Impact | Maatregel |
|---|---|---|
| GKS/SCE-plicht en certificering | Hoog: kan productiegebruik blokkeren | Vroeg juridisch/fiscaal advies; architectuur voorbereiden op FDM/VSC |
| Limieten one.com Beginner: **4 gelijktijdige PHP-processen**, geen cron, geen SSH, 1 database | Hoog: bij drukte kan de kassa trager worden of requests weigeren | Korte polling, requests < 100 ms, geen long polling; belastingstest vóór ingebruikname; bij onvoldoende marge upgrade naar een groter pakket of VPS (architectuur is hostingonafhankelijk) |
| Geen staging-omgeving (1 database) | Middel | Alles lokaal testen; productie-export vóór elke migratie |
| Internetuitval in de zaak | Hoog: kassa onbruikbaar | Offline-strategie ontwerpen in Sprint 3–4; 4G-fallback adviseren |
| Printen vanuit de cloud | Middel | Lokale print-bridge (Sprint 5) |
| Gegevensbescherming (GDPR) | Middel | Dataminimalisatie, logging zonder persoonsgegevens, verwerkersovereenkomst met hosting |

## Open vragen voor de opdrachtgever

Het hostingprofiel is vastgelegd in `DEPLOYMENT.md`. Nog open: zie `DEPLOYMENT.md`
§ "Nog te verifiëren bij one.com" en de verificaties in `COMPLIANCE.md`.
