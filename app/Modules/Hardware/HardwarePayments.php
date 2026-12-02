<?php

declare(strict_types=1);

namespace App\Modules\Hardware;

use App\Core\Config;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Modules\Auth\EmailTokens;
use App\Modules\Billing\InvoiceService;
use App\Services\Mail\MailQueue;
use App\Services\Mollie\MollieClient;
use App\Services\Mollie\MollieException;

/**
 * Sprint 16: betalingen voor hardware (kopen en huren) via de Mollie-rekening van het platform
 * (dezelfde sleutel als de abonnementen), met een eigen webhook. Ook de gedeelde meldingen.
 */
final class HardwarePayments
{
    public function __construct(
        private MollieClient $mollie,
        private Config $config,
        private EmailTokens $links,
        private Database $db,
        private MailQueue $mail,
        private InvoiceService $invoices,
    ) {
    }

    /**
     * Betaalpagina openen. @param array<string, mixed> $metadata
     * @return array{id: string, checkout_url: string}
     */
    public function checkout(int $cents, string $description, array $metadata, string $idempotency): array
    {
        $body = [
            'amount' => MollieClient::amount($cents),
            'description' => mb_substr($description, 0, 250),
            'redirectUrl' => $this->links->link('/beheer?hardware=terug'),
            'metadata' => $metadata,
        ];
        $hook = $this->links->link('/api/v1/webhooks/hardware');
        if (str_starts_with($hook, 'https://')) {
            $body['webhookUrl'] = $hook;
        }
        try {
            $p = $this->call('POST', 'payments', $body, $idempotency);
        } catch (MollieException $e) {
            throw new HttpException(502, $e->errorCode(), $e->getMessage());
        }
        $url = (string) ($p['_links']['checkout']['href'] ?? '');
        if (!str_starts_with($url, 'https://')) {
            throw new HttpException(502, 'mollie_error', 'Mollie gaf geen betaalpagina terug.');
        }

        return ['id' => (string) $p['id'], 'checkout_url' => $url];
    }

    /** @return array<string, mixed> de betaling zoals Mollie ze kent (de webhook zelf wordt niet vertrouwd) */
    public function payment(string $id): array
    {
        return $this->call('GET', 'payments/' . $id);
    }

    /** Geld (deels) terugstorten op dezelfde betaling. */
    public function refund(string $paymentId, int $cents, string $description): void
    {
        if ($cents <= 0) {
            return;
        }
        try {
            $this->call('POST', 'payments/' . $paymentId . '/refunds', ['amount' => MollieClient::amount($cents), 'description' => mb_substr($description, 0, 140)],
                'hw-refund-' . $paymentId . '-' . $cents);
        } catch (MollieException $e) {
            throw new HttpException(502, $e->errorCode(), 'Terugstorten lukte niet: ' . $e->getMessage());
        }
    }

    /** Creditnota voor de factuur van deze betaling (als er een is). */
    public function creditFor(string $paymentId, string $reason): void
    {
        $id = $this->db->query("SELECT id FROM POS_invoices WHERE mollie_payment_id = ? AND kind = 'invoice'", [$paymentId])->fetchColumn();
        if ($id !== false) {
            try {
                $this->invoices->credit((int) $id, $reason);
            } catch (HttpException) {
                // al gecrediteerd
            }
        }
    }

    /** E-mail naar de eigenaars (organization.manage) van de vereniging. */
    public function notifyOwners(int $org, string $subject, string $body): void
    {
        foreach ($this->db->query(
            "SELECT DISTINCT u.email FROM POS_users u JOIN POS_user_location_roles ulr ON ulr.organization_id = u.organization_id AND ulr.user_id = u.id
               JOIN POS_role_permissions rp ON rp.role_id = ulr.role_id AND rp.permission = 'organization.manage'
              WHERE u.organization_id = ? AND u.status = 'active' AND u.email IS NOT NULL",
            [$org],
        )->fetchAll(\PDO::FETCH_COLUMN) as $email) {
            $this->mail->enqueue($org, (string) $email, $subject, $body);
        }
    }

    /** E-mail naar platformbeheer. */
    public function notifyPlatform(string $subject, string $body): void
    {
        foreach ($this->db->query("SELECT email FROM POS_platform_users WHERE status = 'active'")->fetchAll(\PDO::FETCH_COLUMN) as $email) {
            $this->mail->enqueue(null, (string) $email, $subject, $body);
        }
    }

    public function organizationName(int $org): string
    {
        return (string) ($this->db->query('SELECT name FROM POS_organizations WHERE id = ?', [$org])->fetchColumn() ?: 'Vereniging ' . $org);
    }

    public static function eur(int $cents): string
    {
        return '€ ' . number_format($cents / 100, 2, ',', '.');
    }

    /** @param array<string, mixed>|null $body @return array<string, mixed> */
    private function call(string $method, string $path, ?array $body = null, ?string $idempotency = null): array
    {
        $key = (string) $this->config->get('saas.mollie_api_key', '');
        if ($key === '') {
            throw new MollieException('mollie_not_configured', 'Online betalen is nog niet ingesteld (MOLLIE_PLATFORM_API_KEY).');
        }

        return $this->mollie->call($key, $method, $path, $body, $idempotency, (string) $this->config->get('payments.mollie_base_url', MollieClient::BASE_URL));
    }
}
