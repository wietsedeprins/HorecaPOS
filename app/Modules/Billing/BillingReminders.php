<?php

declare(strict_types=1);

namespace App\Modules\Billing;

use App\Core\Clock\ClockInterface;
use App\Core\Config;
use App\Core\Database\Database;
use App\Modules\Audit\AuditLogger;
use App\Modules\Auth\EmailTokens;

/**
 * Herinneringen over het abonnement (Sprint 10), één keer per gebeurtenis (bijgehouden in de
 * audit-log van de vereniging, zodat ze ook daar zichtbaar zijn):
 *  - de proef eindigt binnen 3 dagen en er is nog geen betaling ingesteld;
 *  - het account staat op alleen lezen;
 *  - 14 dagen voor het verwijderen na een opzegging (laatste kans om te exporteren).
 */
final class BillingReminders
{
    public function __construct(
        private Database $db,
        private SubscriptionService $subscriptions,
        private AuditLogger $audit,
        private ClockInterface $clock,
        private Config $config,
        private EmailTokens $links,
    ) {
    }

    /** @return int aantal verstuurde herinneringen */
    public function run(): int
    {
        $now = $this->clock->now();
        $sent = 0;
        $rows = $this->db->query(
            'SELECT s.organization_id, s.trial_ends_at, s.paid_until, s.mollie_subscription_id, s.cancelled_at, s.delete_after, o.name
               FROM POS_subscriptions s JOIN POS_organizations o ON o.id = s.organization_id WHERE s.complimentary = 0 AND s.blocked_at IS NULL',
        )->fetchAll();
        $billing = $this->links->link('/beheer');
        foreach ($rows as $r) {
            $org = (int) $r['organization_id'];
            $status = $this->subscriptions->status($org);
            $trialEnd = new \DateTimeImmutable((string) $r['trial_ends_at'], new \DateTimeZone('UTC'));
            if ($status === 'trial' && $r['mollie_subscription_id'] === null && $trialEnd->getTimestamp() - $now->getTimestamp() <= 3 * 86400
                && $this->once($org, 'billing.reminder.trial_ending', $trialEnd->format('Y-m-d'))) {
                $this->subscriptions->notifyOwner($org, 'HorecaPOS: je proefperiode loopt bijna af',
                    "Hallo,\n\nDe proefperiode van \"{$r['name']}\" loopt af op " . $trialEnd->format('d/m/Y') . ".\n\n"
                    . 'Wil je HorecaPOS blijven gebruiken? Start het abonnement (€ ' . number_format((int) $this->config->get('saas.price_cents', 2000) / 100, 2, ',', '.')
                    . " per maand, maandelijks opzegbaar) in Beheer > Abonnement:\n$billing\n\n"
                    . "Doe je niets, dan kun je daarna nog " . (int) $this->config->get('saas.grace_days', 14) . " dagen verder werken; nadien kun je alleen nog lezen en exporteren.\n");
                $sent++;
            }
            if ($status === 'read_only' && $this->once($org, 'billing.reminder.read_only', (string) ($r['paid_until'] ?? $r['trial_ends_at']))) {
                $this->subscriptions->notifyOwner($org, 'HorecaPOS: je account staat op alleen lezen',
                    "Hallo,\n\nEr is geen geldig abonnement voor \"{$r['name']}\". Je kunt je gegevens nog bekijken en exporteren, maar de kassa kan niet meer verkopen.\n\n"
                    . "In orde brengen kan altijd in Beheer > Abonnement:\n$billing\n");
                $sent++;
            }
            if ($r['cancelled_at'] !== null && $r['delete_after'] !== null) {
                $delete = new \DateTimeImmutable((string) $r['delete_after'], new \DateTimeZone('UTC'));
                $left = $delete->getTimestamp() - $now->getTimestamp();
                if ($left > 0 && $left <= 14 * 86400 && $this->once($org, 'billing.reminder.deletion', $delete->format('Y-m-d'))) {
                    $this->subscriptions->notifyOwner($org, 'HorecaPOS: je gegevens worden binnenkort verwijderd',
                        "Hallo,\n\nJe abonnement voor \"{$r['name']}\" is opgezegd. Vanaf " . $delete->format('d/m/Y') . " kunnen alle gegevens definitief verwijderd worden.\n\n"
                        . "Download vóór die datum je export (Beheer > Abonnement > Alles exporteren) en je maandarchieven (Beheer > Rapporten):\n$billing\n");
                    $sent++;
                }
            }
        }

        return $sent;
    }

    /** Eén keer per organisatie, soort en sleutel (bv. de einddatum van de proef). */
    private function once(int $org, string $action, string $key): bool
    {
        $done = $this->db->query("SELECT 1 FROM POS_audit_log WHERE organization_id = ? AND action = ? AND JSON_UNQUOTE(JSON_EXTRACT(details, '$.ref')) = ? LIMIT 1", [$org, $action, $key])->fetchColumn();
        if ($done !== false) {
            return false;
        }
        $this->audit->record($org, $action, null, null, null, 'organization', $org, ['ref' => $key]);

        return true;
    }
}
