# Handleiding: schermafdrukken en PDF opnieuw maken

De handleidingen staan in `resources/help/14-handleiding-bediening.md`, `15-handleiding-kassa.md`
en `16-handleiding-beheer.md`. De schermafdrukken staan in `resources/help/img/` en worden door
`php scripts/publish-assets.php` naar `public/assets/help/` gezet.

**Nooit tegen productie draaien.** `schermafdrukken.js` maakt producten, tafels, personeel en
toestellen aan, opent en sluit een kassalade en maakt een Z-rapport. Het weigert te starten als de
catalogus niet leeg is of de tweestapsverificatie al is ingesteld, maar gebruik het alleen op een
lokale, wegwerpbare installatie.

## 1. Een verse demo-installatie

1. Een lege testdatabase met alle migraties (`php scripts/migrate.php`).
2. Eén organisatie ("Café Het Dorp") met een eigenaar, aangemaakt met
   `php scripts/bootstrap-organization.php` (of de gewone, eenmalige setup). Kies zelf een wachtwoord; zet het nergens in een bestand in de repository.
3. `php scripts/publish-assets.php` en een lokale webserver, bv.
   `php -S 127.0.0.1:8098 -t public public/index.php`.

## 2. Schermafdrukken

```bash
BASE=http://127.0.0.1:8098 OWNER_EMAIL=… OWNER_PASSWORD=… node tools/handleiding/schermafdrukken.js resources/help/img
```

Een tweede argument maakt alleen de afdrukken waarvan de naam die tekst bevat. Het script stopt bij
een JavaScript-fout op een pagina. Bekijk de afdrukken daarna zelf: een afdruk die niet past bij de
tekst van de handleiding moet je ook in de tekst aanpassen. Verwijder afdrukken die geen enkel
artikel nog gebruikt (een test controleert alleen dat elke gebruikte afbeelding bestaat).

## 3. PDF

```bash
BASE=http://127.0.0.1:8098 node tools/handleiding/pdf.js HorecaPOS-handleiding.pdf
```

Leest alleen de openbare pagina's `/help/handleiding-…` en bedt de afbeeldingen in. Stopt als een
afbeelding niet laadt.
