<?php

declare(strict_types=1);

namespace App\Modules\Platform;

use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Session\SessionManager;

/** Platformbeheer (Sprint 10). */
final class PlatformController
{
    public function __construct(
        private PlatformAuth $auth,
        private PlatformService $platform,
        private SessionManager $session,
        private \App\Modules\Billing\InvoiceService $invoices,
        private PlatformAudit $audit,
        private \App\Core\Clock\ClockInterface $clock,
        private LaunchCheck $launch,
        private \App\Modules\Qr\DemoService $demo,
        private \App\Services\Backup\BackupService $backups,
        private \App\Services\Monitoring\ErrorMonitor $monitor,
    )
    {
    }

    public function login(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $email = (string) $in->string('email', true, 190);
        $password = (string) $in->secret('password', true, 200);
        $in->validate();

        return JsonResponse::data(['next' => $this->auth->login($request, $email, $password), 'csrf_token' => $this->session->csrfToken()]);
    }

    public function enroll(Request $request): JsonResponse
    {
        return JsonResponse::data($this->auth->startEnrollment());
    }

    public function verify(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $code = (string) $in->string('code', true, 12);
        $in->validate();
        $this->auth->verify($code);

        return JsonResponse::data(['user' => $this->auth->current(), 'csrf_token' => $this->session->csrfToken()]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->auth->logout();

        return JsonResponse::data(['ok' => true]);
    }

    public function me(Request $request): JsonResponse
    {
        return JsonResponse::data(['user' => $request->attribute('platform_user'), 'session' => $this->session->timeouts()]);
    }

    public function organizations(Request $request): JsonResponse
    {
        return JsonResponse::data(['organizations' => $this->platform->organizations()]);
    }

    public function act(Request $request, string $id, string $action): JsonResponse
    {
        $this->platform->act((int) $request->attribute('platform_user')['id'], (int) $id, $action, $request->all());

        return JsonResponse::data(['organizations' => $this->platform->organizations()]);
    }

    /** Sprint 15: demovereniging voor de startpagina ("Scan mij") aanmaken. */
    public function demo(Request $request): JsonResponse
    {
        $r = $this->demo->create();
        $this->audit->record((int) $request->attribute('platform_user')['id'], $r['organization_id'], 'platform.demo_created', ['created' => $r['created']]);

        return JsonResponse::data($r + ['organizations' => $this->platform->organizations()]);
    }

    /** Definitief verwijderen: alleen na opzegging en bewaartermijn (of een lang verlopen, nooit betaalde proef). */
    public function delete(Request $request, string $id): JsonResponse
    {
        $this->platform->delete((int) $request->attribute('platform_user')['id'], (int) $id, (string) ($request->all()['confirm'] ?? ''));

        return JsonResponse::data(['organizations' => $this->platform->organizations()]);
    }

    public function support(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data($this->platform->support((int) $request->attribute('platform_user')['id'], (int) $id));
    }

    /** Sprint 11: facturen per kwartaal (JSON of CSV), bekijken, crediteren. */
    public function invoices(Request $request): Response
    {
        [$year, $quarter] = $this->quarter($request);
        if ($request->query('format') === 'csv') {
            return (new Response($this->invoices->csv($year, $quarter), 200, ['Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => sprintf('attachment; filename="horecapos-facturen-%d-Q%d.csv"', $year, $quarter)]));
        }

        return JsonResponse::data(['year' => $year, 'quarter' => $quarter, 'enabled' => $this->invoices->enabled(), 'invoices' => $this->invoices->forQuarter($year, $quarter)]);
    }

    public function invoice(Request $request, string $id): JsonResponse
    {
        $inv = $this->invoices->find((int) $id) ?? throw \App\Core\Http\HttpException::notFound();

        return JsonResponse::data(['invoice' => $this->invoices->present($inv)]);
    }

    public function credit(Request $request, string $id): JsonResponse
    {
        $credit = $this->invoices->credit((int) $id, (string) ($request->all()['reason'] ?? ''));
        $this->audit->record((int) $request->attribute('platform_user')['id'], null, 'platform.credit_note', ['invoice_id' => (int) $id, 'credit_note_id' => $credit]);

        return JsonResponse::data(['invoice' => $this->invoices->present((array) $this->invoices->find($credit))], 201);
    }

    /** @return array{int, int} */
    private function quarter(Request $request): array
    {
        $now = $this->clock->now();
        $year = (int) ($request->query('year') ?? $now->format('Y'));
        $quarter = (int) ($request->query('quarter') ?? intdiv((int) $now->format('n') - 1, 3) + 1);
        if ($year < 2020 || $year > 2100 || $quarter < 1 || $quarter > 4) {
            throw \App\Core\Http\ValidationException::field('quarter', 'Ongeldig jaar of kwartaal.');
        }

        return [$year, $quarter];
    }

    /** Sprint 11 (P5): klaar voor de lancering? */
    public function launch(Request $request): JsonResponse
    {
        return JsonResponse::data($this->launch->run());
    }

    public function launchAction(Request $request, string $action): JsonResponse
    {
        $user = $request->attribute('platform_user');
        $result = null;
        if ($action === 'test-mail') {
            $result = $this->launch->testMail(['id' => (int) $user['id'], 'email' => (string) $user['email']]);
        } else {
            $this->launch->confirmBackup((int) $user['id']);
        }

        return JsonResponse::data($this->launch->run() + ($result !== null ? ['test_mail' => $result] : []));
    }

    public function audit(Request $request): JsonResponse
    {
        return JsonResponse::data(['entries' => $this->platform->auditLog()]);
    }

    /** Sprint 20: back-ups (lijst, laatste, lopende). */
    public function backups(Request $request): JsonResponse
    {
        $running = $this->backups->running();

        return JsonResponse::data(['backups' => $this->backups->list(), 'running' => $running !== null ? $this->backups->progress($running) : null,
            'keep_latest' => \App\Services\Backup\BackupService::KEEP_LATEST, 'keep_weeks' => \App\Services\Backup\BackupService::KEEP_WEEKS]);
    }

    /** Nu een back-up maken; het scherm vraagt daarna stap na stap tot hij klaar is. */
    public function backupStart(Request $request): JsonResponse
    {
        $user = $request->attribute('platform_user');
        $id = $this->backups->start('manual', (int) $user['id']);
        $this->audit->record((int) $user['id'], null, 'platform.backup_started', ['backup_id' => $id]);

        return JsonResponse::data($this->backups->progress($id), 201);
    }

    public function backupStep(Request $request, string $id): JsonResponse
    {
        $this->backups->step((int) $id);

        return JsonResponse::data($this->backups->progress((int) $id));
    }

    public function backupDownload(Request $request, string $id): Response
    {
        $path = $this->backups->fileFor((int) $id);
        if ($path === null) {
            throw \App\Core\Http\HttpException::notFound();
        }
        $user = $request->attribute('platform_user');
        $this->audit->record((int) $user['id'], null, 'platform.backup_downloaded', ['backup_id' => (int) $id]);

        // Nooit verwijderen na het versturen: dit is de back-up zelf.
        return new \App\Core\Http\FileResponse($path, basename($path), 'application/gzip', false);
    }

    /** Sprint 20 (B): bewaking: recente fouten, taken, laatste back-up. */
    public function monitor(Request $request): JsonResponse
    {
        return JsonResponse::data($this->monitor->overview());
    }
}
