<?php

declare(strict_types=1);

use App\Core\Env;

/*
 * Sprint 11 (P3): facturen voor het abonnement. Zolang naam, adres en ondernemingsnummer van de
 * verkoper leeg zijn, maakt HorecaPOS GEEN facturen (alleen betalingsbewijzen). Vul deze gegevens
 * pas in als de onderneming bestaat, en laat de btw-keuze bevestigen door je boekhouder.
 *
 *   INVOICE_VAT_MODE=exempt  → bijzondere vrijstellingsregeling kleine ondernemingen: geen btw,
 *                              met de vermelding uit INVOICE_EXEMPT_NOTE op de factuur
 *   INVOICE_VAT_MODE=liable  → btw-plichtig: de abonnementsprijs is inclusief 21 % btw
 */
return [
    'seller_name' => Env::get('INVOICE_SELLER_NAME', ''),
    'seller_legal_form' => Env::get('INVOICE_SELLER_LEGAL_FORM', ''),
    'seller_address' => Env::get('INVOICE_SELLER_ADDRESS', ''),
    'seller_postcode' => Env::get('INVOICE_SELLER_POSTCODE', ''),
    'seller_city' => Env::get('INVOICE_SELLER_CITY', ''),
    'seller_company_number' => Env::get('INVOICE_SELLER_COMPANY_NUMBER', ''),
    'seller_vat_number' => Env::get('INVOICE_SELLER_VAT_NUMBER', ''),
    'seller_iban' => Env::get('INVOICE_SELLER_IBAN', ''),
    'seller_email' => Env::get('INVOICE_SELLER_EMAIL', ''),
    'vat_mode' => Env::get('INVOICE_VAT_MODE', 'exempt'),
    'vat_rate_bp' => 2100,
    'exempt_note' => Env::get('INVOICE_EXEMPT_NOTE', 'Bijzondere vrijstellingsregeling kleine ondernemingen'),
];
