# Update Sprint 12b (eerste platformbeheerder zonder PHP): stappenplan

Een kleine update: **geen databasewijziging**. Ze voegt de pagina `/platform/setup` toe, waarmee je
de eerste platformbeheerder aanmaakt in de browser, zonder PHP op je computer.

## Wanneer installeren?

- Je hebt **Sprint 12 nog niet** geïnstalleerd? Gebruik dan bij stap 3 van de gids van Sprint 12
  de release-zip van **deze** kit in plaats van die van Sprint 12. Hij bevat alles van Sprint 12
  plus deze pagina.
- Sprint 12 staat **al online**? Doe dan alleen de stappen hieronder.

## Stappen

### Stap 1: Bestanden
Pak de release-zip uit. Upload met Cyberduck **alleen** de mappen `app`, `config`, `docs`,
`public`, `resources`, `scripts`, `vendor` (kies **Overschrijven**). **Niet**: `.env` en
`storage`. De database blijft ongewijzigd.

### Stap 2: Platformbeheerder aanmaken (als je dat nu wilt)
Volg **Deel C, manier 1** in `docs/UPDATE-SPRINT-10.md`:
1. Zet `PLATFORM_SETUP_TOKEN=…` (minstens 32 willekeurige tekens) in `.env`.
2. Open `https://pos.omewiet.be/platform/setup` en maak je account aan.
3. **Verwijder de regel weer uit `.env`.**
4. Meld je aan op `/platform` en stel de tweestapsverificatie in.

## Testmail lukt niet

Platformbeheer → *Klaar voor de lancering?* → **Testmail sturen** toont nu het echte resultaat en
de reden. Onder de lijst staat ook welke instellingen gebruikt worden (driver en afzender, nooit
een wachtwoord).

| Melding | Oplossing |
|---|---|
| *MAIL_FROM_ADDRESS ontbreekt in .env* | Zet in `.env`: `MAIL_FROM_ADDRESS=noreply@omewiet.be`, een adres op je eigen domein. |
| *MAIL_FROM_ADDRESS … geen geldig e-mailadres* | Kijk de schrijfwijze na: geen spaties, geen aanhalingstekens. |
| *MAIL_DRIVER=log* | Zet `MAIL_DRIVER=mail` in `.env`. |
| *De server weigert e-mail via mail()* | Gebruik SMTP (zie hieronder). |
| Verstuurd, maar niets in je inbox | Kijk in de spam. Maak het afzenderadres aan als echte mailbox bij one.com. |

### SMTP gebruiken (als mail() niet werkt)

1. Maak bij one.com een mailbox aan, bv. `noreply@omewiet.be`, met een eigen wachtwoord.
2. Zet in `.env` op de server. Vul het wachtwoord **alleen daar** in, nooit in de chat:
   ```
   MAIL_DRIVER=smtp
   MAIL_FROM_ADDRESS=noreply@omewiet.be
   MAIL_SMTP_HOST=send.one.com
   MAIL_SMTP_PORT=465
   MAIL_SMTP_USERNAME=noreply@omewiet.be
   MAIL_SMTP_PASSWORD=…
   ```
   Kijk de servernaam en de poort na in je one.com-controlepaneel (instellingen voor uitgaande
   mail). Gebruik 465 (SSL) of 587 (STARTTLS).
3. Klik opnieuw op **Testmail sturen**.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| `/platform/setup` geeft "niet gevonden" | Ontbreekt het token in `.env`, of is het korter dan 32 tekens? Of bestaat er al een platformbeheerder? Dan is de pagina bewust dicht. |
| "Te veel pogingen" | Wacht een uur. Controleer het token (geen spatie ervoor of erna). |
| Knop grijs, melding over HTTPS | Open de pagina via `https://`. |
