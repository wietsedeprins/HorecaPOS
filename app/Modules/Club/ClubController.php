<?php

declare(strict_types=1);

namespace App\Modules\Club;

use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Permission;
use App\Modules\Analytics\AnalyticsService;

/**
 * Sprint 9: beheer van de vereniging (club.manage; bekijken ook met reports.view) en de kassa
 * (kascategorieën, vrijwilliger toevoegen).
 */
final class ClubController
{
    public function __construct(
        private ClubService $club,
        private EventService $events,
        private CashbookService $cashbook,
        private AnalyticsService $analytics,
        private ClubRepository $clubRepo,
    ) {
    }

    // ---- instellingen en kascategorieën

    public function settings(Request $request): JsonResponse
    {
        [$org, $loc] = $this->scope($request, false);

        return JsonResponse::data($this->club->settings($org, $loc) + ['can_manage' => $this->ctx($request)->can(Permission::CLUB_MANAGE, $loc)]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        [$org, $loc, $user] = $this->scope($request, true);

        return JsonResponse::data($this->club->saveSettings($org, $loc, $user, $request->all()));
    }

    public function createCategory(Request $request): JsonResponse
    {
        [$org, , $user] = $this->scope($request, true);

        return JsonResponse::data(['id' => $this->club->saveCategory($org, null, $user, $request->all())], 201);
    }

    public function updateCategory(Request $request, string $id): JsonResponse
    {
        [$org, , $user] = $this->scope($request, true);

        return JsonResponse::data(['id' => $this->club->saveCategory($org, (int) $id, $user, $request->all())]);
    }

    public function cashbook(Request $request): Response
    {
        [$org, $loc] = $this->scope($request, false, Permission::REPORTS_VIEW);
        $month = (string) $request->query('month', '');
        $book = $this->cashbook->month($org, $loc, $month);
        if ($request->query('format') === 'csv') {
            return self::csv($this->cashbook->csv($book, $this->analytics->location($org, $loc)['timezone']), "kasboek-$month.csv");
        }

        return JsonResponse::data($book);
    }

    // ---- evenementen

    public function events(Request $request): JsonResponse
    {
        [$org, $loc] = $this->scope($request, false);

        return JsonResponse::data(['events' => $this->events->list($org, $loc)]);
    }

    public function event(Request $request, string $id): JsonResponse
    {
        [$org, $loc] = $this->scope($request, false);

        return JsonResponse::data($this->events->show($org, $loc, (int) $id));
    }

    public function createEvent(Request $request): JsonResponse
    {
        [$org, $loc, $user] = $this->scope($request, true);

        return JsonResponse::data(['id' => $this->events->save($org, $loc, null, $user, $request->all())], 201);
    }

    public function updateEvent(Request $request, string $id): JsonResponse
    {
        [$org, $loc, $user] = $this->scope($request, true);

        return JsonResponse::data(['id' => $this->events->save($org, $loc, (int) $id, $user, $request->all())]);
    }

    public function deleteEvent(Request $request, string $id): JsonResponse
    {
        [$org, $loc, $user] = $this->scope($request, true);
        $this->events->delete($org, $loc, (int) $id, $user);

        return JsonResponse::data(['deleted' => true]);
    }

    public function activateEvent(Request $request, string $id): JsonResponse
    {
        [$org, $loc, $user] = $this->scope($request, true);
        $this->events->activate($org, $loc, (int) $id, $user, ($request->all()['active'] ?? true) !== false);

        return JsonResponse::data($this->events->show($org, $loc, (int) $id));
    }

    public function eventPrices(Request $request, string $id): JsonResponse
    {
        [$org, $loc, $user] = $this->scope($request, true);
        $this->events->savePrices($org, $loc, (int) $id, $user, $request->all());

        return JsonResponse::data($this->events->show($org, $loc, (int) $id));
    }

    public function addCost(Request $request, string $id): JsonResponse
    {
        [$org, $loc, $user] = $this->scope($request, true);

        return JsonResponse::data(['id' => $this->events->addCost($org, $loc, (int) $id, $user, $request->all())], 201);
    }

    public function deleteCost(Request $request, string $id, string $costId): JsonResponse
    {
        [$org, $loc, $user] = $this->scope($request, true);
        $this->events->deleteCost($org, $loc, (int) $id, (int) $costId, $user);

        return JsonResponse::data(['deleted' => true]);
    }

    public function eventReport(Request $request, string $id): Response
    {
        [$org, $loc] = $this->scope($request, false);
        $report = $this->events->report($org, $loc, (int) $id);
        if ($request->query('format') === 'csv') {
            return self::csv($this->events->reportCsv($report), 'evenement-' . (int) $id . '.csv');
        }

        return JsonResponse::data($report);
    }

    // ---- kassa

    public function posCategories(Request $request): JsonResponse
    {
        $device = $request->attribute('device');

        return JsonResponse::data(['categories' => $this->club->categories((int) $device['organization_id'], true)]);
    }

    public function posVolunteer(Request $request): JsonResponse
    {
        return JsonResponse::data($this->club->quickVolunteer($request->attribute('device'), $request->attribute('staff'), $request->all()), 201);
    }

    // ---- intern

    private function ctx(Request $request): AuthContext
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');

        return $ctx;
    }

    /** @return array{0: int, 1: int, 2: int} organisatie, vestiging, gebruiker */
    private function scope(Request $request, bool $write, ?string $readPermission = null): array
    {
        $ctx = $this->ctx($request);
        $in = new Input(['location_id' => $request->query('location_id')]);
        $loc = (int) $in->int('location_id', true, 1);
        $in->validate();
        $allowed = $write
            ? $ctx->can(Permission::CLUB_MANAGE, $loc)
            : ($readPermission !== null ? $ctx->can($readPermission, $loc) : ($ctx->can(Permission::CLUB_MANAGE, $loc) || $ctx->can(Permission::REPORTS_VIEW, $loc)));
        if (!$allowed) {
            throw HttpException::forbidden('Je hebt geen recht om dit te doen.');
        }
        // Sprint 13: evenementen uit → de evenementen-API weigert.
        if (str_starts_with($request->path(), '/api/v1/events') && !$this->clubRepo->featureOn($ctx->organizationId, 'feature_events')) {
            throw HttpException::conflict('feature_off', 'Evenementen staan uit (Beheer → Instellingen → Functies).');
        }

        return [$ctx->organizationId, $loc, $ctx->userId];
    }

    private static function csv(string $content, string $filename): Response
    {
        return new Response($content, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
