<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Core\Database\Database;
use App\Core\Uuid;
use App\Modules\Fiscal\FiscalDevice;
use App\Modules\Organization\OrganizationSettings;

/** Ticket zoals het op het scherm en op de bon (58 mm, E13) komt. */
final class TicketView
{
    public function __construct(
        private Database $db,
        private TicketRepository $tickets,
        private FiscalDevice $fiscal,
        private OrganizationSettings $settings,
    ) {
    }

    /** @return array<string, mixed> */
    public function build(int $org, int $ticketId): array
    {
        $t = (array) $this->tickets->find($org, $ticketId);
        $header = $this->db->query(
            'SELECT o.name, o.legal_name, o.vat_number, l.name AS location_name, l.street, l.postal_code, l.city, l.establishment_number
               FROM POS_locations l JOIN POS_organizations o ON o.id = l.organization_id WHERE l.organization_id = ? AND l.id = ?',
            [$org, $t['location_id']],
        )->fetch();
        $user = $this->db->query('SELECT display_name FROM POS_users WHERE organization_id = ? AND id = ?', [$org, $t['issued_by_user_id']])->fetchColumn();
        $refundOf = $t['refund_of_ticket_id'] !== null ? $this->tickets->find($org, $t['refund_of_ticket_id']) : null;
        $lines = $this->tickets->lines($org, $ticketId);
        $refunded = $t['ticket_type'] === 'sale' ? $this->tickets->refunded($org, array_column($lines, 'id')) : [];
        // Niet btw-plichtig (momentopname op het ticket): geen btw tonen, eigen naam, betalingsbewijs.
        $exempt = ($t['vat_regime'] ?? null) === OrganizationSettings::EXEMPT;
        $ticketName = $this->settings->get($org)['ticket_name'];
        if ($exempt) {
            $lines = array_map(static fn (array $l): array => ['tax_label' => ''] + $l, $lines);
        }

        return [
            'id' => $t['id'],
            'uuid' => Uuid::toString($t['uuid']),
            'type' => $t['ticket_type'],
            'number' => $t['number'],
            'business_date' => $t['business_date'],
            'issued_at' => $t['issued_at'],
            'issued_by' => $user !== false ? $user : null,
            'refund_of' => $refundOf !== null ? ['id' => $refundOf['id'], 'number' => $refundOf['number']] : null,
            // Sprint 12: alleen het lidnummer, geen naam (het ticket kan bij iemand anders terechtkomen).
            'member_number' => ($t['member_id'] ?? null) !== null ? (int) $this->tickets->memberNumber($org, (int) $t['member_id']) : null,
            'header' => [
                'name' => $ticketName, 'legal_name' => $header['legal_name'] !== $ticketName ? $header['legal_name'] : null, 'vat_number' => $exempt ? null : $header['vat_number'],
                'location' => $header['location_name'], 'street' => $header['street'], 'postal_code' => $header['postal_code'], 'city' => $header['city'],
                'establishment_number' => $header['establishment_number'],
            ],
            'lines' => array_map(static fn (array $l): array => $l + ['refunded_quantity' => $refunded[$l['id']]['quantity'] ?? 0], $lines),
            'vat' => $exempt ? [] : $this->tickets->vat($org, $ticketId),
            'vat_exempt' => $exempt,
            'payments' => $this->tickets->payments($org, $ticketId),
            'gross_cents' => $t['gross_cents'],
            'discount_cents' => $t['discount_cents'],
            'total_cents' => $t['total_cents'],
            'rounding_cents' => $t['rounding_cents'],
            'paid_cents' => $t['total_cents'] + $t['rounding_cents'],
            'tip_cents' => $t['tip_cents'],
            'reason' => $t['reason'],
            'fiscal_mode' => $t['fiscal_mode'],
            'fiscal' => $t['fiscal_reference'] !== null ? ['reference' => $t['fiscal_reference'], 'signature' => $t['fiscal_signature'], 'qr' => $t['fiscal_qr']] : null,
            'disclaimer' => $exempt ? 'Betalingsbewijs — ' . $ticketName . ' is niet btw-plichtig' : ($t['fiscal_mode'] === 'none' ? $this->fiscal->disclaimer() : null),
            'title' => match ($t['ticket_type']) { 'proforma' => $exempt ? 'PRO FORMA' : 'PRO FORMA — GEEN KASTICKET', 'refund' => 'CREDITTICKET', default => $exempt ? 'TICKET' : 'KASTICKET' },
        ];
    }
}
