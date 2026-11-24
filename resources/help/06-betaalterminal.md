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

## Als de terminal niet werkt

Kies **Kaart (manueel)** met een korte reden. Betaalde de klant al, maar weet de kassa het niet?
Niets opnieuw aanrekenen: de kassa toont de betaling binnen een halve minuut als *betaald maar
nog niet afgerekend*.
