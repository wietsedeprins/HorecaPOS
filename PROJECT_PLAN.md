# Projectplan — HorecaPOS

## Doel

Een professioneel kassasysteem (POS) voor de Belgische horeca, als volwaardig alternatief voor
commerciële restaurantkassa's. Eerst in gebruik bij één horecazaak, daarna als commercieel
product (SaaS) voor meerdere organisaties.

## Uitgangspunten

- Productie op one.com-webhosting: PHP + MariaDB, beheer via phpMyAdmin.
- Modulaire PHP-monoliet, PDO, REST API, responsive webfrontend (zie `ARCHITECTURE.md`).
- Geen verplichte Node.js-runtime, permanente achtergrondprocessen of eigen WebSocket-server.
- Wettelijke vereisten (btw, GKS/SCE, GDPR) zijn ontwerpinput vanaf dag één (`COMPLIANCE.md`).
- Kwaliteit: elke sprint levert geteste, gedocumenteerde, deploybare software op.

## Sprintoverzicht (indicatief)

| Sprint | Inhoud | Resultaat |
|---|---|---|
| **0** | Architectuur, projectstructuur, technische basis, documentatie | Deze levering. Geen functionaliteit. |
| 1 | Datamodel-review + eerste functionele migraties: organisaties, locaties, gebruikers, rollen, rechten. Authenticatie (wachtwoord voor beheer, PIN voor personeel), audit-log. Frameworkkeuze herbevestigen (ADR). | Inloggen, rollen, beheer gebruikers |
| 2 | Catalogus: categorieën, producten, varianten/modifiers, prijzen, btw-tarieven (6/12/21/0 %), allergenen | Productbeheer |
| 3 | Zaalplan en tafels; bestellingen openen, regels toevoegen, doorsturen naar keuken/bar (KDS via polling) | Bestellen zonder afrekenen |
| 4 | Afrekenen: splitsen, kortingen, betaalwijzen (cash, kaart manueel), kasladesessies, Z-/X-rapporten | Afrekenen zonder externe integraties |
| 5 | Printen: lokale print-bridge, keukenbonnen, klantentickets (ESC/POS) | Bonnen en tickets |
| 6 | Compliance-traject GKS/SCE (indien van toepassing): FDM-integratie, VSC, gecertificeerde tickets | Wettelijk conforme kassa |
| 7 | Betaalterminals (bv. via API van de PSP), fooien | Geïntegreerde kaartbetaling |
| 8 | Rapportage, export boekhouding, voorraad (basis) | Beheerrapporten |
| 9+ | Multi-tenant SaaS: onboarding, facturatie, isolatie, schaalbaarheid; eventueel hostingmigratie | Commercieel product |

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
| Limieten gedeelde hosting (processen, timeouts, geen cron/SSH) | Middel–hoog: realtime en achtergrondtaken | Eerst pakket inventariseren; polling; migratiepad naar VPS documenteren |
| Internetuitval in de zaak | Hoog: kassa onbruikbaar | Offline-strategie ontwerpen in Sprint 3–4; 4G-fallback adviseren |
| Printen vanuit de cloud | Middel | Lokale print-bridge (Sprint 5) |
| Gegevensbescherming (GDPR) | Middel | Dataminimalisatie, logging zonder persoonsgegevens, verwerkersovereenkomst met hosting |

## Open vragen voor de opdrachtgever

Zie het eindrapport van Sprint 0 en `DEPLOYMENT.md` § "Benodigde gegevens over het one.com-pakket".
