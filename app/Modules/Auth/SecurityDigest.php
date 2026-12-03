<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Services\Mail\MailQueue;
use DateTimeImmutable;

/**
 * Sprint 18 (B9): dagelijkse melding van blokkades (PIN of back-office-aanmelding). Alleen als er
 * iets was: de eigenaar(s) van die organisatie krijgen een overzicht, platformbeheer één
 * samenvatting over alle organisaties. Geen IP-adressen, wachtwoorden of PIN's in de e-mail.
 */
final class SecurityDigest
{
    public const ACTIONS = ['auth.pin.locked' => 'PIN-blokkade op een toestel', 'auth.login.locked' => 'back-office-aanmelding geblokkeerd'];

    public function __construct(
        private Database $db,
        private MailQueue $mail,
    ) {
    }

    /** @return int aantal verstuurde e-mails */
    public function run(DateTimeImmutable $since, DateTimeImmutable $until): int
    {
        $from = SystemClock::toDb($since);
        $to = SystemClock::toDb($until);
        $sent = 0;
        $platform = [];
        foreach ($this->db->query("SELECT id, name FROM POS_organizations WHERE status = 'active' ORDER BY id")->fetchAll() as $org) {
            $orgId = (int) $org['id'];
            $events = $this->events($orgId, $from, $to);
            if ($events === []) {
                continue;
            }
            $platform[] = $org['name'] . ': ' . count($events) . ' blokkade(s)';
            $body = "Hallo,\n\nSinds " . $this->brussels($since) . " waren er blokkades in HorecaPOS voor " . $org['name'] . ":\n\n";
            foreach ($events as $e) {
                $body .= '- ' . $this->brussels(new DateTimeImmutable($e['occurred_at'] . ' UTC')) . ': ' . self::ACTIONS[$e['action']]
                    . ($e['display_name'] !== null ? ' voor ' . $e['display_name'] : '') . ($e['device_name'] !== null ? ' (toestel "' . $e['device_name'] . '")' : '') . "\n";
            }
            $body .= "\nHerken je dit (iemand vergat zijn PIN of wachtwoord)? Dan hoef je niets te doen.\n"
                . "Herken je het niet? Stel een nieuwe PIN of een nieuw wachtwoord in via Beheer → Personeel en kijk in het auditlog wie wat deed.\n\n"
                . "Dit is een automatisch bericht van HorecaPOS.\n";
            foreach ($this->ownerEmails($orgId) as $email) {
                $this->mail->enqueue($orgId, $email, 'HorecaPOS: blokkades bij het aanmelden', $body);
                $sent++;
            }
        }
        if ($platform !== []) {
            $body = "Blokkades sinds " . $this->brussels($since) . ":\n\n- " . implode("\n- ", $platform) . "\n\nDetails staan in het auditlog van elke organisatie.\n";
            foreach ($this->db->query("SELECT email FROM POS_platform_users WHERE status = 'active'")->fetchAll(\PDO::FETCH_COLUMN) as $email) {
                $this->mail->enqueue(null, (string) $email, 'HorecaPOS platform: blokkades bij het aanmelden', $body);
                $sent++;
            }
        }

        return $sent;
    }

    /** Aantal blokkades van de organisatie in de laatste 7 dagen (tabblad Start). */
    public function recentCount(int $orgId, DateTimeImmutable $now): int
    {
        return (int) $this->db->query(
            'SELECT COUNT(*) FROM POS_audit_log WHERE organization_id = ? AND occurred_at >= ? AND action IN (' . $this->actionList() . ')',
            [$orgId, SystemClock::toDb($now->modify('-7 days'))],
        )->fetchColumn();
    }

    /** @return list<array{occurred_at: string, action: string, display_name: ?string, device_name: ?string}> */
    private function events(int $orgId, string $from, string $to): array
    {
        return $this->db->query(
            "SELECT a.occurred_at, a.action, u.display_name, d.name AS device_name
               FROM POS_audit_log a
               LEFT JOIN POS_users u ON u.organization_id = a.organization_id AND a.subject_type = 'user' AND u.id = a.subject_id
               LEFT JOIN POS_devices d ON d.organization_id = a.organization_id AND d.id = a.actor_device_id
              WHERE a.organization_id = ? AND a.occurred_at >= ? AND a.occurred_at < ? AND a.action IN (" . $this->actionList() . ')
              ORDER BY a.id LIMIT 100',
            [$orgId, $from, $to],
        )->fetchAll();
    }

    private function actionList(): string
    {
        return "'" . implode("', '", array_keys(self::ACTIONS)) . "'";
    }

    /** @return list<string> */
    private function ownerEmails(int $orgId): array
    {
        return array_map('strval', $this->db->query(
            "SELECT DISTINCT u.email FROM POS_users u
               JOIN POS_user_location_roles ulr ON ulr.organization_id = u.organization_id AND ulr.user_id = u.id
               JOIN POS_roles r ON r.organization_id = ulr.organization_id AND r.id = ulr.role_id AND r.code = 'owner'
              WHERE u.organization_id = ? AND u.status = 'active' AND u.email IS NOT NULL",
            [$orgId],
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function brussels(DateTimeImmutable $t): string
    {
        return $t->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('d/m/Y H:i');
    }
}
