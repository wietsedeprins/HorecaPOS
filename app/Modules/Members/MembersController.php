<?php

declare(strict_types=1);

namespace App\Modules\Members;

use App\Core\Http\HttpException;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Permission;

/**
 * Sprint 12: ledenbeheer in Beheer (club.manage; bekijken en rapport ook met reports.view) en aan
 * de kassa (zoeken, scannen, lid aanmaken met members.register).
 */
final class MembersController
{
    public function __construct(private MemberService $members, private MemberReport $report)
    {
    }

    // ---- Beheer

    public function settings(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, false);

        return JsonResponse::data($this->members->settings($ctx->organizationId) + ['can_manage' => $ctx->can(Permission::CLUB_MANAGE)]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, true);
        if (!$this->members->settings($ctx->organizationId)['enabled']) {
            throw HttpException::conflict('feature_off', 'Ledenbeheer staat uit (Beheer → Instellingen → Functies).');
        }

        return JsonResponse::data($this->members->saveSettings($ctx->organizationId, (int) $ctx->userId, $request->all()));
    }

    public function index(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, false);
        $filter = (string) $request->query('filter', 'all');

        return JsonResponse::data(['members' => $this->members->list($ctx->organizationId, in_array($filter, ['all', 'valid', 'expiring', 'expired'], true) ? $filter : 'all',
            mb_substr((string) $request->query('q', ''), 0, 60))]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $ctx = $this->ctx($request, false);
        $m = $this->members->find($ctx->organizationId, (int) $id);
        if ($m === null || $m['status'] === 'anonymized') {
            throw HttpException::notFound();
        }

        return JsonResponse::data(['member' => $this->members->present($m), 'movements' => $this->members->movements($ctx->organizationId, (int) $id)]);
    }

    public function create(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, true);

        return JsonResponse::data(['member' => $this->members->create($ctx->organizationId, $ctx->userId, $request->all())], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $ctx = $this->ctx($request, true);

        return JsonResponse::data(['member' => $this->members->update($ctx->organizationId, (int) $ctx->userId, (int) $id, $request->all())]);
    }

    public function leave(Request $request, string $id): JsonResponse
    {
        $ctx = $this->ctx($request, true);

        return JsonResponse::data(['member' => $this->members->leave($ctx->organizationId, (int) $ctx->userId, (int) $id)]);
    }

    public function anonymize(Request $request, string $id): JsonResponse
    {
        $ctx = $this->ctx($request, true);
        $this->members->anonymize($ctx->organizationId, $ctx->userId, (int) $id);

        return JsonResponse::data(['anonymized' => true]);
    }

    public function newCard(Request $request, string $id): JsonResponse
    {
        $ctx = $this->ctx($request, true);

        return JsonResponse::data(['member' => $this->members->newCard($ctx->organizationId, (int) $ctx->userId, (int) $id)]);
    }

    /** Lidkaarten om af te drukken (QR-code per lid). */
    public function cards(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, true);
        $raw = $request->all()['ids'] ?? [];
        $ids = is_array($raw) ? array_values(array_filter($raw, 'is_int')) : [];

        return JsonResponse::data(['organization' => $this->members->organizationName($ctx->organizationId), 'cards' => $this->members->cards($ctx->organizationId, (int) $ctx->userId, $ids)]);
    }

    public function correct(Request $request, string $id): JsonResponse
    {
        $ctx = $this->ctx($request, true);
        $b = $request->all();

        return JsonResponse::data(['member' => $this->members->correct($ctx->organizationId, (int) $ctx->userId, (int) $id, is_int($b['tokens'] ?? null) ? $b['tokens'] : 0, (string) ($b['reason'] ?? ''))]);
    }

    public function import(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, true);
        $b = $request->all();
        $csv = (string) ($b['csv'] ?? '');
        if (strlen($csv) > 1_000_000) {
            throw HttpException::conflict('too_large', 'Het bestand is te groot (max. 1 MB).');
        }

        return JsonResponse::data($this->members->import($ctx->organizationId, (int) $ctx->userId, $csv, ($b['apply'] ?? false) === true));
    }

    public function export(Request $request): Response
    {
        $ctx = $this->ctx($request, true);

        return new Response($this->members->exportCsv($ctx->organizationId), 200, [
            'Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="leden.csv"', 'Cache-Control' => 'no-store',
        ]);
    }

    public function report(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, false);

        return JsonResponse::data($this->report->build($ctx->organizationId));
    }

    // ---- Kassa

    public function posSearch(Request $request): JsonResponse
    {
        [$org, $digital] = $this->pos($request);
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 60);
        if ($q === '') {
            return JsonResponse::data(['members' => []]);
        }
        if (str_starts_with($q, MemberService::CARD_PREFIX)) {
            $m = $this->members->byCard($org, $q);

            return JsonResponse::data(['members' => $m !== null ? [$this->members->presentPos($m, $digital)] : []]);
        }
        return JsonResponse::data(['members' => array_map(fn (array $m): array => $this->members->presentPos($m, $digital), $this->members->findActive($org, $q, 20))]);
    }

    public function posCreate(Request $request): JsonResponse
    {
        [$org, $digital] = $this->pos($request);
        $staff = $request->attribute('staff');
        if (!in_array(Permission::MEMBERS_REGISTER, $staff['permissions'] ?? [], true)) {
            throw HttpException::forbidden('Je hebt geen recht om leden aan te maken.');
        }
        $device = $request->attribute('device');
        $b = $request->all();
        $m = $this->members->create($org, (int) $staff['id'], ['first_name' => $b['first_name'] ?? null, 'last_name' => $b['last_name'] ?? null,
            'number' => $b['number'] ?? null, 'email' => $b['email'] ?? null], (int) $device['id']);

        return JsonResponse::data(['member' => $this->members->presentPos((array) $this->members->find($org, $m['id']), $digital)], 201);
    }

    // ---- intern

    /** @return array{int, bool} organisatie, digitale drankkaart */
    private function pos(Request $request): array
    {
        $device = $request->attribute('device');
        $staff = $request->attribute('staff');
        if (!in_array(Permission::ORDERS_CREATE, $staff['permissions'] ?? [], true)) {
            throw HttpException::forbidden('Je hebt geen recht om te bestellen.');
        }
        $org = (int) $device['organization_id'];
        $s = $this->members->settings($org);
        if (!$s['enabled']) {
            throw HttpException::conflict('feature_off', 'Ledenbeheer staat uit.');
        }

        return [$org, $s['digital_tokens']];
    }

    private function ctx(Request $request, bool $write): AuthContext
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');
        $ok = $write ? $ctx->can(Permission::CLUB_MANAGE) : ($ctx->can(Permission::CLUB_MANAGE) || $ctx->can(Permission::REPORTS_VIEW));
        if (!$ok) {
            throw HttpException::forbidden('Je hebt geen recht om de leden te beheren.');
        }
        // Sprint 13: ledenbeheer uit → alleen de instellingen opvragen mag nog.
        if (!$this->members->settings($ctx->organizationId)['enabled'] && $request->path() !== '/api/v1/members/settings') {
            throw HttpException::conflict('feature_off', 'Ledenbeheer staat uit (Beheer → Instellingen → Functies).');
        }

        return $ctx;
    }
}
