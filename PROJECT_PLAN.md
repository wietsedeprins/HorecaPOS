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
| 0 *(afgerond)* | Architectuur, projectstructuur, technische basis, documentatie | Technische basis |
| 1 *(afgerond, live op pos.omewiet.be sinds 2026-11-21)* | Datamodel-review + eerste functionele migraties: organisaties, locaties, gebruikers, rollen, rechten. Authenticatie (wachtwoord voor beheer, PIN voor personeel), audit-log. Frameworkkeuze herbevestigen (ADR). | Inloggen, rollen, beheer gebruikers |
| 2 *(afgerond, live)* | Catalogus: categorieën, producten, varianten/modifiers, prijzen, btw-tarieven (6/12/21/0 %), allergenen | Productbeheer |
| 3 *(afgerond incl. MFA, live)* | Zaalplan en tafels; bestellingen openen, regels toevoegen, doorsturen naar keuken/bar (KDS via polling) | Bestellen zonder afrekenen |
| 4 *(afgerond incl. 4b, live)* | Afrekenen: splitsen, kortingen, betaalwijzen (cash, kaart manueel), kasladesessies, Z-/X-rapporten | Afrekenen zonder externe integraties |
| 5 *(afgerond, live)* | Printen: lokale print-bridge, keukenbonnen, klantentickets (ESC/POS) | Bonnen en tickets |
| UI *(tussensprint, afgerond, live)* | Bediening op gsm en tablet: kleuren, knoppen, uitschuifpaneel, afrekenen in 2 stappen, menu, thema, app-icoon (U1–U16) | Aangenamere kassa |
| 6 *(niet nodig voor de doelgroep verenigingen; voorstel bewaard in `docs/datamodel/sprint-6-voorstel.md`)* | Compliance-traject GKS/SCE (indien van toepassing): FDM-integratie, VSC, gecertificeerde tickets | Wettelijk conforme kassa |
| 7 *(afgerond, live; SumUp Solo)* | Betaalterminals (bv. via API van de PSP), fooien | Geïntegreerde kaartbetaling |
| 8 *(afgerond, live)* | Rapportage, export boekhouding (algemeen dagboek), archief (bewaarplicht), voorraad voor alle producten, activiteit (wie deed wat) | Beheerrapporten |
| Live *(afgerond, live)* | Btw-regime "niet btw-plichtig", startcontrole, proefdraaien, nulstelling, terugvalplan | In gebruik bij verenigingen |
| 9 *(afgerond, live)* | Functies voor verenigingen: drankkaarten, evenementen, ledenprijzen, vrijwilligers, kasboek | Vereniging-klaar |
| 10 *(afgerond; update-kit klaar, nog niet live; hosting voorlopig one.com, zelf aanmelden staat uit)* | SaaS: zelf aanmelden, abonnement via Mollie, Mollie-betaalterminal, isolatie, export/verwijderen, platformbeheer, juridische concepten | Commercieel product (na onderneming en juridische controle) |
| 11 *(afgerond; update-kit klaar, nog niet live)* | Marktintroductie: startpagina, hulp, facturen, draaiboek verhuis, onderhoudsmodus, controlelijst lancering, welkomstmail | Klaar om te verkopen zodra de onderneming bestaat |
| 12 *(afgerond; update-kit klaar, nog niet live)* | Ledenbeheer: ledenlijst, lidkaart met QR, lidgeld, digitale drankkaart, rapport | Leden bij naam |
| 13 *(afgerond; update-kit klaar, nog niet live)* | Beheer opruimen: functies aan/uit, personeel/toestellen/catalogus verwijderen of verbergen, nieuwe indeling van de tabbladen | Overzichtelijker Beheer |
| 14 *(afgerond; update-kit klaar, nog niet live)* | Bestellen via QR-code op de tafel (betalende module); tafels splitsen (5A/5B) en een naam per rekening | Gasten bestellen zelf; aparte rekeningen aan één tafel |
| 15 *(afgerond; update-kit klaar, nog niet live)* | QR-bestellen zonder tafel (toog, feesttent, evenement); nieuwe startpagina in NL/FR/EN met mini-demo en "Scan mij" (demovereniging) | Bestellen op evenementen; aantrekkelijke website |
| 16 *(afgerond; update-kit klaar, nog niet live; echte printertest door de uitbater)* | Hardware: aanraden met links, verkopen (pakketten), verhuren (evenementenkoffer, do–ma), advies op maat, publieke pagina /hardware (NL/FR/EN) met aanvraag; printen via pc of zonder pc (Epson Server Direct Print); Raspberry Pi als print-bridge | Hardware die meteen werkt; geen pc meer nodig om te printen |
| 17 *(afgerond; update-kit klaar, nog niet live)* | Meerdere vestigingen per organisatie: toevoegen, sluiten, personeel en toestellen per vestiging, rapport over alle vestigingen; toeslag per extra vestiging in het abonnement | Eén eigenaar, meerdere zaken |
| 18 *(afgerond; update-kit klaar, nog niet live)* | Snelheid en verharding na de audits van december 2026: afrekenen en keukenscherm snel ook na jaren, cache en compressie, minder aanvragen van toestellen, archief-ZIP, limiet op aanvraaggrootte, QR-limiet per tafel, oplopende PIN-blokkade, melding bij verdachte activiteit | Blijft snel en moeilijk te misbruiken |
| 19 *(afgerond; update-kit klaar, nog niet live)* | Beheer v2 (zijbalk, dashboard op Start), dagtabel voor snelle rapporten, één update-kit van Sprint 9 + Live naar 19 (getest op het live-schema met een jaar gegevens) | Professionele uitstraling; in één keer up-to-date |
| 20 *(afgerond; update-kit klaar, nog niet live)* | Automatische back-up in stappen met download in platformbeheer, bewaking met e-mail, uitgebreide handleiding (beheer, kassa, bediening) met schermafdrukken en PDF, testlijst Epson, één update-kit van Sprint 9 + Live naar 20 | Gegevens veilig; iedereen weet hoe het werkt |
| 21A *(afgerond; update-kit klaar, nog niet live)* | Kassa zonder internet: kassa opent offline, bestellen en afrekenen (cash, kaart manueel) met voorlopig ticketnummer, later doorsturen zonder dubbels, conflicten markeren, Beheer → Offline verkopen | Verder werken als het internet wegvalt |
| 21B *(afgerond; update-kit klaar, nog niet live)* | Wisselen met PIN zonder internet (laatste 24 u op dit toestel, niet eigenaar/manager), "Roep af" voor keuken en bar, waarschuwing bij de dagafsluiting, handleiding en terugvalplan | Ook bij een lange storing vlot verder |
| 23 *(afgerond; update-kit klaar, nog niet live)* | Waarborgen en leeggoed: waarborgartikels die automatisch meekomen, teruggave cash of op de drankkaart van een lid (ook zonder internet), afboeken, leeggoed bij de drankenhandel | Bekers en bakken zonder rekenwerk |
| 24 *(afgerond; update-kit klaar, nog niet live)* | Jaaroverzicht voor de algemene vergadering: minimumschema kleine vzw, instelbaar boekjaar en rubrieken, vergelijking vorig jaar, PDF/Excel/CSV | Klaar voor de AV en de neerlegging |
| Docker *(afgerond; getest op een lokale server, nog niet op een VPS)* | Installatie op een eigen server met Docker: productie en testomgeving naast elkaar achter Nginx Proxy Manager, cron-container, nachtelijke dump en externe kopie, draaiboek `docs/DOCKER.md` | Weg van de beperkingen van gedeelde hosting |

Beslissing van de uitbater (live-sprint): HorecaPOS richt zich voorlopig op **verenigingen die niet
btw-plichtig zijn** en is **geen geregistreerd kassasysteem (GKS)**. Sprint 6 is daarom geparkeerd;
de GKS-voorbereiding in de code blijft bestaan voor later (zie `COMPLIANCE.md`). Wie btw-plichtig
is, moet zelf nagaan of een GKS verplicht is; HorecaPOS is daar nu niet voor bedoeld.

### Na Sprint 15

- Sprint 10, 11, 12 (of 12b), 13, 14 en 15 online zetten, in die volgorde (`docs/UPDATE-SPRINT-10.md`,
  `…-11.md`, `…-12.md`, `…-12B.md`, `…-13.md`, `…-14.md`, `…-15.md`) en
  Mollie met de eigen testsleutel proberen.
- Vóór de marktintroductie: onderneming oprichten, juridische teksten laten nakijken en invullen
  (`docs/juridisch/README.md`), verkopersgegevens voor de facturen, hostingkeuze en verhuis
  (`docs/VERHUIS-HOSTING.md`), live-sleutel van Mollie. Platformbeheer → *Klaar voor de
  lancering?* toont wat nog ontbreekt; daarna zelf `SIGNUP_ENABLED=true` en `SITE_PUBLIC=true`.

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
| Internetuitval in de zaak | Middel (was hoog): sinds Sprint 21A werkt de kassa offline verder | Offline bestellen en afrekenen (21A, 21B); 4G-fallback blijft aangeraden |
| Printen vanuit de cloud | Middel | Lokale print-bridge (Sprint 5) |
| Gegevensbescherming (GDPR) | Middel | Dataminimalisatie, logging zonder persoonsgegevens, verwerkersovereenkomst met hosting |

## Open vragen voor de opdrachtgever

Het hostingprofiel is vastgelegd in `DEPLOYMENT.md`. Nog open: zie `DEPLOYMENT.md`
§ "Nog te verifiëren bij one.com" en de verificaties in `COMPLIANCE.md`.
