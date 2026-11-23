# Sprint UI: voorstel om de bediening aangenamer te maken

Status: **goedgekeurd (U1–U16) en gebouwd (2026-11-22)**. Eerst als klikbare mock-up
(`docs/mockups/kassa-ui.html`), daarna in de echte kassa. Installatie: `docs/UPDATE-SPRINT-UI.md`.
Er is geen databasewijziging nodig. Productkleuren en categoriekleuren stonden al in de
catalogus; de kassa gebruikt ze nu.

**Keuzes bij het bouwen:**
- **U15**: de grenzen voor oranje en rood stel je **per keukenscherm** in (⏱, bewaard op dat
  toestel), niet per afdeling in de database. Een keukenscherm toont meestal één afdeling, en
  zo blijft het zonder databasewijziging.
- **U7**: de tafeltegel toont na een deelbetaling het bedrag dat nog **open** staat.
- **U9**: kortingen per regel blijven mogelijk. Een vast kortingsbedrag op een samengevoegde
  regel geldt één keer; een percentage geldt voor alle stuks.
- **U12**: op iPhone/iPad heeft de app op het beginscherm een eigen geheugen. Het toestel moet
  er normaal opnieuw in gekoppeld worden.

## Wat ik nu zie (schermafdrukken iPhone 13 en iPad)

1. **Productknoppen zijn witte blokken met alleen de naam.** Er staat geen prijs, kleur of
   categorie op. Een bediende moet lezen in plaats van herkennen.
2. **Op de gsm staat de bestelling onder de producten.** Wie 3 producten tikt, scrolt naar beneden
   om te controleren. Er zijn ook twee knoppen **Versturen**: één in de balk onderaan en één in de
   kaart.
3. **De kopbalk neemt op de gsm ±15 % van het scherm in.** "Toestel 0 · Café De Hoek" en
   "Mia / Vergrendelen" staan op twee regels.
4. **De tafelknoppen zijn groot maar leeg.** Een vrije tafel en een bezette tafel verschillen weinig.
   Bedrag, tijd sinds de laatste bestelling en "klaar in de keuken" zijn niet in één oogopslag te zien.
5. **Er zijn te veel gelijkwaardige grijze knoppen** (Uitverkocht, Lade, Tickets, Rapport, Alles,
   Niets, Korting …). Hoofd- en bijzaken zien er hetzelfde uit.
6. **Afrekenen op de gsm**: zes regels met − / + / % per regel, en daaronder "Nog te betalen" dat
   over twee regels breekt. Cash en Kaart staan pas onder de vouw.
7. **Op de iPad blijft de helft van het scherm leeg** als er weinig producten zijn. De knoppen
   kunnen groter.
8. **De + en − bij een bestelregel zijn ±40 px.** Dat is net onder de aanbevolen 44 pt (Apple) en
   48 dp (Android) voor een vinger, zeker met natte handen of haast.
9. **Er is geen "app op beginscherm"**: geen icoon, geen volledig scherm zonder adresbalk, geen
   kleur voor de statusbalk.

---

## Voorstellen

Bij elk voorstel staat mijn **aanbeveling** (✅ doen, ⏳ later, ❓ jouw keuze).

### Kassa: bestellen

**U1. Gekleurde productknoppen met prijs** ✅
- Knop in de kleur van het product of zijn categorie, met een lichte achtergrond en een gekleurde
  rand links. De tekst blijft altijd goed leesbaar, ook in donkere modus.
- Naam vet, prijs eronder in het klein.
- Uitverkocht: doorgestreept en grijs, zoals nu.
- Een korte "tik"-animatie en een teller op de knop (bv. **2**) zodat je ziet dat je tik is
  aangekomen.

**U2. Gsm: de bestelling als uitschuifpaneel onderaan** ✅
- De producten vullen het scherm. Onderaan staat één balk:
  **"Tafel 1 · 4 items · € 13,97 [Versturen]"**.
- Tik op de balk: de bestelling schuift omhoog met de regels, − / + en "Gang". Veeg omlaag of tik
  ernaast om te sluiten.
- Daarmee verdwijnt de dubbele knop Versturen.

**U3. Tablet: vaste tweekoloms-indeling** ✅
- Links categorieën als tabs bovenaan, daaronder het productraster. Het raster gebruikt de hele
  breedte (4–6 kolommen op iPad liggend, 3–4 staand).
- Rechts een vaste bestelkolom van ±360 px met de knoppen **Versturen** en **Afrekenen** altijd
  onderaan in beeld (niet meescrollen).

**U4. Categorieën als duimvriendelijke tabs** ✅
- Een horizontale scrollbalk met grote tabs (min. 48 px hoog) in de categoriekleur.
- Op de gsm onderaan het scherm, boven de bestelbalk, zodat je duim erbij kan.

**U5. Zoeken en favorieten** ❓
- Een vergrootglas: typ "duv" → Duvel. Handig bij een grote kaart.
- Een eerste tab **★ Vaak** met de 12 meest verkochte producten van de laatste 30 dagen (berekend,
  niets in te stellen).
- Aanbeveling: zoeken **doen**, "Vaak" **doen** als jij het nuttig vindt.

**U6. Grotere regelknoppen en vegen** ✅
- − / + van minstens 48 × 48 px.
- Op een regel naar links vegen geeft "Verwijderen" (alleen voor nog niet verstuurde regels).
  De knoppen blijven ook bestaan, want vegen is niet voor iedereen duidelijk.

### Kassa: tafels

**U7. Tafelkaart met status in één oogopslag** ✅
- **Vrij**: wit, alleen het nummer.
- **Bezet**: groen vlak met het bedrag en de tijd sinds de laatste bestelling ("€ 27,94 · 12 min").
- **Klaar in de keuken**: oranje met 🔔.
- **Lang niets besteld** (bv. > 45 min): een kleine klok, zodat je ziet wie aandacht nodig heeft.
- Kleinere tegels op de gsm (3 kolommen in plaats van 2), zodat 12 tafels zonder scrollen passen.

**U8. Opgeruimde werkbalk** ✅
- Bovenaan alleen **Zaal**, **+ Toog**, **+ Meenemen**.
- Uitverkocht, Lade, Tickets en Rapport gaan in een menu **☰** (rechtsboven, naast de naam).
- Op de gsm wordt de kopbalk één smalle regel: "Café De Hoek · Mia ☰". Vergrendelen zit in het
  menu en als knop met een slotje.

### Kassa: afrekenen

**U9. Afrekenen in twee stappen op de gsm** ✅
- **Stap 1 (wat betaalt deze klant?)**: standaard alles geselecteerd. Per regel één tik om
  uit/aan te zetten; het aantal aanpassen zit achter een tik op de regel. % korting achter "Meer".
  Dezelfde producten van samengevoegde tafels worden samengeteld ("4 × Pils" in plaats van 2 × 2).
- **Stap 2 (hoe betaalt hij?)**: een groot bedrag bovenaan, met daaronder vier grote knoppen
  **Cash / Kaart / Bon / Overige**.
- Cash: snelle bedragen (**gepast**, € 20, € 50, € 100) en het wisselgeld groot in beeld.
- Op de tablet blijven beide stappen naast elkaar, zoals nu.

**U10. Bevestiging die je niet mist** ✅
- Na betaling een groot groen scherm van 1,5 s: "Betaald · Wisselgeld € 6,05". Daarna automatisch
  terug naar de tafels.
- Foutmeldingen in rood bovenaan, met trilling op Android (`navigator.vibrate`). iOS ondersteunt
  geen trilling vanuit een webpagina.

### Algemeen

**U11. Kleuren en contrast** ✅
- Eén duidelijke kleurtaal:
  - groen = hoofdactie (Versturen, Betalen);
  - oranje = aandacht (klaar, wacht);
  - rood = annuleren of fout;
  - grijs = secundair.
- Een tweede knopstijl "omlijnd" voor bijzaken, zodat niet alles grijs blokt.
- Alle tekst haalt minstens WCAG AA (contrast 4,5:1), ook in donkere modus.
- Het donkere thema volgt het toestel. Een vaste keuze per toestel (**licht / donker / automatisch**)
  is handig 's avonds in de zaak.

**U12. "Installeer als app" (PWA-light)** ✅
- Een manifest en iconen, zodat je via **Deel → Zet op beginscherm** (iOS) of **App installeren**
  (Android) een HorecaPOS-icoon krijgt.
- De app opent dan schermvullend, zonder adresbalk, met een groene statusbalk.
- **Geen** offline werking en geen service-worker-cache van bestellingen. Dat blijft bewust uit
  (data moet altijd van de server komen). Alleen het icoon en de schermvullende weergave.

**U13. Scherm blijft aan op de kassa** ✅
- Met de *Screen Wake Lock* API gaat het scherm niet op zwart zolang de kassa ontgrendeld is.
  Safari ondersteunt dit sinds iOS 16.4, Chrome op Android al langer.
- Werkt het niet op een toestel, dan verandert er niets.

**U14. Lettergrootte per toestel** ❓
- Een instelling **Normaal / Groot** per toestel, voor wie zonder bril werkt of voor een kassa
  op afstand.
- Aanbeveling: doen. Het kost weinig.

**U15. Keukenscherm (KDS)** ✅
- Bonnen als kaarten met een gekleurde kop volgens de wachttijd:
  - groen tot 10 min;
  - oranje tot 20 min;
  - rood daarna.
  De grenzen stel je per afdeling in.
- Grote knop **Klaar** onderaan elke kaart.
- Liggend op tablet: kolommen naast elkaar. Op de gsm: onder elkaar.

**U16. Beheer op de gsm** ⏳
- De beheerschermen zijn bruikbaar maar druk (tabellen). Ze worden vooral op een pc of tablet
  gebruikt. Mijn voorstel: dit later, alleen tabellen omzetten naar kaarten op smalle schermen.

---

## Wat ik niet voorstel

- **Geen native app** (App Store / Play Store). De webapp met U12 voelt al als een app. Geen
  extra kosten en geen goedkeuringsprocedures, en het blijft PHP zonder bouwstap.
- **Geen CSS- of JS-framework.** Alles blijft in `app.css` en de bestaande JS-bestanden, zonder
  build-stap.

## Hoe ik test

- Schermafdrukken op een geëmuleerde iPhone SE (klein), iPhone 13, Pixel 7, iPad (staand en
  liggend) en een Android-tablet. Licht en donker.
- Een automatische controle van knopgroottes (≥ 44 px) en van het contrast.
- De bestaande 186 tests blijven groen. De e2e-stroom (bestellen → versturen → afrekenen) draait
  opnieuw op elk formaat.
- **Beperking**: hier kan ik alleen Chromium draaien, geen echte Safari/WebKit. Een korte proef op
  jouw iPhone en iPad blijft nodig.

## Vragen aan jou

1. Akkoord met U1–U16 zoals aanbevolen? Of liever eerst een **mock-up** (een klikbare
   voorbeeldpagina) van de nieuwe kassa op gsm en tablet?
2. **U5**: zoeken en/of een tab "★ Vaak"?
3. **U14**: instelling "Groot lettertype" per toestel?
4. Welke **toestellen** gebruikt het personeel echt (merk/model van de gsm's en tablets)? Dan test
   ik op die formaten.
5. Mag de huisstijl blijven (donkergroen), of heb je een **logo / kleur** van Café De Hoek die ik
   moet gebruiken voor het app-icoon (U12)?
