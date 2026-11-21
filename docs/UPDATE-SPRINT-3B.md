# Kleine update Sprint 3b — rustiger bij drukte op de server + nieuwe belastingstest

Duur: ±10 minuten. **Geen databasewijziging.** Alleen bestanden.

## Waarom

De belastingstest op pos.omewiet.be gaf veel `429 Too Many Requests`. Die komen **niet van
HorecaPOS** maar van de hosting (te veel verzoeken vanaf één IP-adres). In de zaak delen alle
tablets en schermen één IP-adres. Deze update:

- laat tablet en keukenscherm bij een 429 **rustig wachten** (en de gevraagde tijd respecteren)
  in plaats van een foutmelding te tonen; versturen blijft veilig herhaalbaar;
- vervangt de belastingstest door een **realistische** test en een **stappen**-test die toont
  vanaf hoeveel verzoeken per seconde de hosting weigert.

## Stap 1 — Bestanden uploaden

Pak `horecapos-release-….zip` uit en upload met Cyberduck (Overschrijven) de mappen
`app`, `config`, `database`, `docs`, `public`, `resources`, `scripts`, `vendor`.
**Niet**: `.env` en `storage`.

## Stap 2 — Toestellen herladen

Herlaad `/kassa` op elke tablet en `/kds` op elk keukenscherm één keer.

## Stap 3 — Belastingstest opnieuw (buiten de openingsuren)

Maak in Beheer → Toestellen een toestel **Belastingstest** (type Keuken-/barscherm) en noteer de
code. In Terminal, in de uitgepakte map:

```bash
cd ~/Downloads/horecapos
```

Realistisch (5 schermen, elke 3 s, 3 minuten):

```bash
bash scripts/loadtest.sh https://pos.omewiet.be ABCD-EFGH realistisch
```

Trek het toestel in, maak een **nieuwe** koppelcode (een code werkt maar één keer) en voer de
stappentest uit (±3 minuten):

```bash
bash scripts/loadtest.sh https://pos.omewiet.be WXYZ-1234 stappen
```

Trek het toestel daarna weer in. Stuur **de volledige uitvoer van beide tests** naar Claude,
inclusief het blok "Eerste geweigerde response" (daaruit blijkt wie de 429 stuurt).
