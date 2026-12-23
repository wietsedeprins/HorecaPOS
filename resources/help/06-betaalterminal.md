# Betaalterminal

HorecaPOS kan een betaalterminal van **Mollie** of **SumUp** aansturen: het bedrag gaat
automatisch naar de terminal en het ticket komt pas als de betaling gelukt is. Zonder terminal
kan altijd **Kaart (manueel)**: je rekent af op een los toestel en bevestigt op de kassa.

## Mollie

1. Bij Mollie: een terminal bestellen en een **API-sleutel** kopiëren (Ontwikkelaars →
   API-sleutels; eerst de testsleutel `test_…`).
2. Beheer → **Betaalterminal** → soort *Mollie* → sleutel plakken → **Opslaan** →
   **Verbinding testen**.
3. Kies de terminal uit de lijst en hang hem aan het kassatoestel.

## SumUp

Beheer → Toestellen → Betaalterminal → soort *SumUp (Solo)*, vul de gegevens van je SumUp-account in en koppel
de Solo met de code die ze toont.

## QR-code op de kiosk (Bancontact)

Op een **kiosk** kan de klant ook betalen met een QR-code op het scherm: scannen met de Bancontact-
of bankapp en betalen op de gsm. Dat loopt via **Mollie**, ook als je terminal van SumUp is.

1. Bij Mollie: een **API-sleutel** kopiëren (eerst de testsleutel `test_…`). Is je terminal al van
   Mollie, dan gebruikt de QR-code dezelfde sleutel en hoef je niets te doen.
2. Beheer → **Betaalterminal** → *QR-code op de kiosk* → sleutel plakken → **Opslaan**.
3. Beheer → Toestellen → bij de kiosk: *Betalen* op **kaart en QR-code** of **alleen QR-code**.

De sleutel wordt versleuteld bewaard en nooit meer getoond. Het webadres van je kassa moet met
`https://` beginnen; anders toont de kiosk geen QR-code. Terugbetalen doe je aan de kassa zoals
altijd: het geld gaat terug via Mollie. Zie ook het hulpartikel *Kiosk*.

## Als de terminal niet werkt

Kies **Kaart (manueel)** met een korte reden. Betaalde de klant al, maar weet de kassa het niet?
Niets opnieuw aanrekenen: de kassa toont de betaling binnen een halve minuut als *betaald maar
nog niet afgerekend*.
