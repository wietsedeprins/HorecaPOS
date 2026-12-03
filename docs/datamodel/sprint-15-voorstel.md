# Sprint 15: QR-bestellen zonder tafel en een nieuwe startpagina: voorstel

Status:
- **Deel A (QR zonder tafel): goedgekeurd (2026-12-02)**, "mag je zeker al toepassen".
- **Deel B (startpagina): goedgekeurd (2026-12-02) en uitgevoerd**: richting C, ideeën 1, 2, 4, 6,
  7, 8, 9, 10, Frans en Engels; demovereniging: ja.

Uitvoering deel B: de getuigenis (7) verschijnt alleen als ze in `.env` staat
(`SITE_TESTIMONIAL_QUOTE`, `_NAME`, `_ORG`); er wordt niets verzonnen. De hulp- en juridische
pagina's en de bestelpagina van de demo blijven Nederlandstalig.

---

## A. QR-bestellen zonder tafel ("QR-punten")

Voor een evenement, een feesttent of de toog: één QR-code voor een plek in plaats van per tafel.

### T1. QR-punt
- Beheer → Verkoop → QR-bestellen → **QR-punten zonder tafel** → **+ Nieuw QR-punt**: een naam
  (bv. "Toog", "Feesttent", "Terras"), en eventueel **alleen tijdens een evenement** (werkt dan
  alleen zolang dat evenement actief is in de vestiging).
- Elk punt heeft een eigen geheime code (zoals een tafel), kan aan/uit, krijgt een nieuwe code, en
  komt mee op de pagina met kaartjes (groter formaat: "affiche" om op te hangen).

### T2. De gast
- Zelfde bestelpagina, maar bovenaan "Toog" of "Feesttent" in plaats van een tafel.
- De gast geeft een **voornaam of bijnaam** (verplicht, max. 30 tekens): zo roept de bar hem af.
- Na bevestiging ziet de gast zijn **bestelnummer** (bv. #12) en daarna **"Klaar: haal af aan …"**.
- Geen "rekening van de tafel" (er is geen tafel); wel zijn eigen bestellingen.
- Betalen: aan de toog bij het afhalen.

### T3. Aan de kassa
- Een QR-bestelling van een punt verschijnt in dezelfde lijst ("Feesttent · Jan").
- **Aanvaarden** maakt een **toogbestelling** met de naam van de gast; ze gaat naar bar en keuken
  zoals altijd en staat bij "Toog en meenemen" in het zaalplan.

### T4. Grenzen
Bij een punt bestellen veel gasten via dezelfde code, dus geen grens per punt maar per toestel:
één bestelling per 30 seconden per IP-adres, 10 per uur, max. 20 stuks en het maximumbedrag van
de vestiging. De andere regels (bevestigen, alleen met open kassa) gelden ook hier.

### T5. Datamodel
| Tabel | Wat |
|---|---|
| **nieuw** `POS_qr_points` | naam, vestiging, code (hash + versleuteld), aan/uit, eventueel evenement |
| `POS_guest_orders` | `table_id` mag leeg zijn; + `point_id`, + `guest_name` (na 30 dagen gewist). Altijd een tafel óf een punt. |

Geen wijziging in de prijs: QR-punten zitten in dezelfde module.

---

## B. Nieuwe startpagina (keuze nodig)

Drie richtingen, elk volledig uitgewerkt in de voorbeeldpagina:

| | A · Krijtbord | B · Fuifaffiche | C · Rustig en modern |
|---|---|---|---|
| Gevoel | warm, clubhuis | luid, feestelijk | licht, vertrouwd |
| Titels | Caveat Brush (krijt) | Anton (smal, vet) | Manrope 800 |
| Tekst | Nunito | Work Sans | Manrope |
| Kleuren | krijtgroen, krijtwit, oker | zonnegeel, zwart, tomaatrood | kassagroen, munt, koraal |
| Beeld | krijtbord met prijzen en drankkaart | polsbandje, drankkaart, ticket; lopende band met producten | werkende mini-kassa |

Ideeën die in elke richting passen (kies er gerust meerdere):
1. mini-demo van de kassa in de pagina;
2. "Scan mij": QR-code naar een demotafel, bezoekers bestellen zelf;
3. drankkaart die zich afstreept;
4. in 3 stappen aan de slag (met tekeningen);
5. prijs per activiteit (schuifje);
6. veelgestelde vragen;
7. getuigenis van Café De Hoek (alleen echt en met toestemming);
8. feestmodus per seizoen;
9. **lettertypes zelf hosten** (aangeraden: geen gegevens naar Google, sneller);
10. donker thema;
11. Franse versie.

### Vragen
1. Welke richting (A, B of C), of een combinatie?
2. Welke ideeën (nummers)?
3. Voor "Scan mij" (2): mag er een **demovereniging** komen op de server (zonder echte gegevens,
   elke nacht teruggezet)?
