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

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| `/platform/setup` geeft "niet gevonden" | Ontbreekt het token in `.env`, of is het korter dan 32 tekens? Of bestaat er al een platformbeheerder? Dan is de pagina bewust dicht. |
| "Te veel pogingen" | Wacht een uur. Controleer het token (geen spatie ervoor of erna). |
| Knop grijs, melding over HTTPS | Open de pagina via `https://`. |
