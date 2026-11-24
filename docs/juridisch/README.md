# Juridische teksten (concept)

De teksten staan in `resources/legal/` en worden door de toepassing getoond op:

- `/juridisch/voorwaarden` — algemene voorwaarden
- `/juridisch/privacy` — privacyverklaring
- `/juridisch/verwerkersovereenkomst` — verwerkersovereenkomst (art. 28 AVG)
- `/juridisch/subverwerkers` — lijst van subverwerkers

**Status: concept.** Ze zijn geschreven op basis van hoe HorecaPOS technisch werkt (proef 15 dagen,
€ 20/maand via Mollie, 14 dagen respijt, alleen lezen, opzeggen met 90 dagen bewaren, export,
toegang voor ondersteuning alleen met toestemming), maar ze zijn **niet juridisch nagekeken**.

Vóór de marktintroductie (en vóór `SIGNUP_ENABLED=true`):

1. De onderneming oprichten en de velden tussen [vierkante haken] invullen (naam, rechtsvorm, adres,
   KBO-nummer, contactadres, btw-status van de prijs, termijnen, bevoegde rechtbank).
2. De teksten laten nakijken door een jurist (in het bijzonder aansprakelijkheid, opzegging,
   prijswijziging en de verwerkersovereenkomst).
3. De lijst van subverwerkers controleren (hosting en e-mail bij de dan gekozen hosting).
4. De regel "CONCEPT — nog niet van toepassing" verwijderen.
