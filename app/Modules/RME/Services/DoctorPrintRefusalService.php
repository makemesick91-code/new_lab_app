<?php

namespace App\Modules\RME\Services;

use App\Models\User;
use App\Modules\ClinicOversight\Services\OversightClinicalRecordService;
use App\Modules\ClinicOversight\Support\ClinicOversightScope;
use App\Modules\ClinicVisit\Interfaces\ClinicVisitRepositoryInterface;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Interfaces\RmeVisitConsentRepositoryInterface;
use App\Modules\LegacyOdontogram\Interfaces\LegacyOdontogramRecordRepositoryInterface;
use App\Modules\LegacyOdontogram\Models\LegacyOdontogramRecord;
use App\Modules\LegacyOdontogram\Support\LegacyOdontogramWorkspaceScope;
use App\Modules\LegacyRme\Interfaces\LegacyRmeImportRepositoryInterface;
use App\Modules\LegacyRme\Interfaces\LegacyRmeRecordRepositoryInterface;
use App\Modules\LegacyRme\Models\LegacyRmeRecord;
use App\Modules\LegacyRme\Support\LegacyRmeFeatureGuard;
use App\Modules\LegacyRme\Support\LegacyRmeWorkspaceScope;
use App\Modules\Odontogram\Interfaces\OdontogramRepositoryInterface;
use App\Support\Routing\DatabaseRouteKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Rule 243 §2.10 residual 2 (doctor print), OD-243-M1 — the record-independent
 * Doctor print/download refusal, asked BEFORE the record is looked up.
 *
 * Every door below already refused a Doctor (rule 138 §18, rule 243 §1) through
 * {@see DoctorRoomScopeService::deniesClinicalPrint()}, but only once binding or
 * the controller's lookup had found the record, while an id naming no record
 * answered 404: the refusal told a Doctor which ids exist. The route middleware
 * `clinical-print.doctor-deny:<door>` now asks the same predicate first, so an
 * account it covers gets one 403 for an existing and a missing id.
 *
 * Nothing is widened or narrowed: the predicate is the one print-deny authority,
 * an account it passes meets the route, binding, policy and controller exactly
 * as before, and those still refuse a Doctor after it (defence in depth).
 *
 * The record is looked up ONLY for the audit row a refusal of that record wrote
 * before (rule 138 §23 / rule 243 §1, identifiers only), under the same
 * conditions the door asked before auditing: never for the decision. A key
 * naming no record (or one the door would not have audited) writes nothing.
 */
class DoctorPrintRefusalService
{
    public const DOOR_VISIT = 'visit';

    public const DOOR_ODONTOGRAM = 'odontogram';

    public const DOOR_CONSENT = 'consent';

    public const DOOR_LEGACY_RME_SOURCE = 'legacy-rme.source';

    public const DOOR_LEGACY_RME_PRINT = 'legacy-rme.print';

    public const DOOR_LEGACY_RME_EXPORT = 'legacy-rme.export';

    public const DOOR_LEGACY_RME_STAGING_SOURCE = 'legacy-rme-import.source';

    public const DOOR_LEGACY_ODONTOGRAM_SOURCE = 'legacy-odontogram.source';

    public const DOOR_OVERSIGHT_LEGACY_RME_SOURCE = 'oversight.legacy-rme.source';

    public const DOOR_OVERSIGHT_LEGACY_RME_PRINT = 'oversight.legacy-rme.print';

    public const DOOR_OVERSIGHT_LEGACY_RME_PDF = 'oversight.legacy-rme.pdf';

    public const DOOR_OVERSIGHT_LEGACY_ODONTOGRAM_SOURCE = 'oversight.legacy-odontogram.source';

    public const DOOR_OVERSIGHT_LEGACY_ODONTOGRAM_PRINT = 'oversight.legacy-odontogram.print';

    public const DOOR_OVERSIGHT_VISIT_PRINT = 'oversight.visit.print';

    public const DOOR_OVERSIGHT_VISIT_PDF = 'oversight.visit.pdf';

    public const DOOR_OVERSIGHT_VISIT_ODONTOGRAM_PRINT = 'oversight.visit.odontogram-print';

    /**
     * The route parameter that names the record on each door.
     *
     * @var array<string, string>
     */
    public const DOOR_PARAMETERS = [
        self::DOOR_VISIT => 'clinicVisit',
        self::DOOR_ODONTOGRAM => 'odontogram',
        self::DOOR_CONSENT => 'consent',
        self::DOOR_LEGACY_RME_SOURCE => 'record',
        self::DOOR_LEGACY_RME_PRINT => 'record',
        self::DOOR_LEGACY_RME_EXPORT => 'record',
        self::DOOR_LEGACY_RME_STAGING_SOURCE => 'import',
        self::DOOR_LEGACY_ODONTOGRAM_SOURCE => 'record',
        self::DOOR_OVERSIGHT_LEGACY_RME_SOURCE => 'record',
        self::DOOR_OVERSIGHT_LEGACY_RME_PRINT => 'record',
        self::DOOR_OVERSIGHT_LEGACY_RME_PDF => 'record',
        self::DOOR_OVERSIGHT_LEGACY_ODONTOGRAM_SOURCE => 'record',
        self::DOOR_OVERSIGHT_LEGACY_ODONTOGRAM_PRINT => 'record',
        self::DOOR_OVERSIGHT_VISIT_PRINT => 'visit',
        self::DOOR_OVERSIGHT_VISIT_PDF => 'visit',
        self::DOOR_OVERSIGHT_VISIT_ODONTOGRAM_PRINT => 'visit',
    ];

    public function __construct(private readonly DoctorRoomScopeService $printDeny) {}

    public static function parameterFor(string $door): string
    {
        return self::DOOR_PARAMETERS[$door]
            ?? throw new InvalidArgumentException("Unknown clinical print door [{$door}].");
    }

    /**
     * @throws AuthorizationException when the account may not print (one answer for every key)
     */
    public function refuseBeforeLookup(User $user, string $door, mixed $routeKey): void
    {
        self::parameterFor($door);

        if (! $this->printDeny->deniesClinicalPrint($user)) {
            return;
        }

        // The staging door is a capability that does not exist while the
        // migration flag is OFF: the controller answers that 404 for every key
        // before any other check, and it stays first (record-independent too).
        if ($door === self::DOOR_LEGACY_RME_STAGING_SOURCE && ! app(LegacyRmeFeatureGuard::class)->migrationEnabled()) {
            return;
        }

        $key = $this->routeKey($routeKey);

        if ($key !== null) {
            $this->auditAsBefore($user, $door, $key);
        }

        throw new AuthorizationException(DoctorRoomScopeService::CLINICAL_PRINT_DENIED_MESSAGE);
    }

    /** The raw key, only when it is a well-formed database key (rule 222). */
    private function routeKey(mixed $routeKey): int|Model|null
    {
        if ($routeKey instanceof Model) {
            return $routeKey;
        }

        if (is_string($routeKey) && preg_match('/\A'.DatabaseRouteKey::PATTERN.'\z/', $routeKey) === 1) {
            return (int) $routeKey;
        }

        return null;
    }

    /**
     * The audit row the door wrote for this record before, under the same
     * conditions; nothing otherwise. Never decides the answer.
     */
    private function auditAsBefore(User $user, string $door, int|Model $key): void
    {
        $id = $key instanceof Model ? (int) $key->getKey() : $key;
        $gate = Gate::forUser($user);

        switch ($door) {
            case self::DOOR_VISIT:
                // ClinicVisitController::auditDeniedPrint — every bound visit.
                $visit = app(ClinicVisitRepositoryInterface::class)->findForRouteKey($id);
                if ($visit !== null) {
                    $this->printDeny->auditVisitPrintRejected($user, $visit);
                }

                return;

            case self::DOOR_ODONTOGRAM:
                // OdontogramController::print — every bound odontogram.
                $odontogram = app(OdontogramRepositoryInterface::class)->findForRouteKey($id);
                if ($odontogram !== null) {
                    $this->printDeny->auditOdontogramPrintRejected($user, $odontogram);
                }

                return;

            case self::DOOR_CONSENT:
                // RmeVisitConsentController::print — after `view` passed.
                $consent = app(RmeVisitConsentRepositoryInterface::class)->findForRouteKey($id);
                if ($consent !== null && $gate->allows('view', $consent)) {
                    $this->printDeny->auditConsentPrintRejected($user, $consent);
                }

                return;

            case self::DOOR_LEGACY_RME_SOURCE:
            case self::DOOR_LEGACY_RME_PRINT:
            case self::DOOR_LEGACY_RME_EXPORT:
                // LegacyRmeRecordController: resolve → authorizeRead → assertStreamable → authorizeDownload.
                $scope = app(LegacyRmeWorkspaceScope::class);
                $record = app(LegacyRmeRecordRepositoryInterface::class)
                    ->findByIdInBranches($scope->branchIdsFor($user), $id, $scope->includesUnscopedRowsFor($user));
                $ability = $door === self::DOOR_LEGACY_RME_SOURCE ? 'viewFile' : 'view';
                if ($record !== null && $gate->allows($ability, $record) && $this->legacyReadable($user, $record) && $record->isPublished()) {
                    $this->printDeny->auditLegacyRmePrintRejected($user, $record, substr($door, strlen('legacy-rme.')));
                }

                return;

            case self::DOOR_LEGACY_ODONTOGRAM_SOURCE:
                // LegacyOdontogramRecordController::source — the same layers.
                $scope = app(LegacyOdontogramWorkspaceScope::class);
                $record = app(LegacyOdontogramRecordRepositoryInterface::class)
                    ->findByIdInBranches($scope->branchIdsFor($user), $id, $scope->includesUnscopedRowsFor($user));
                if ($record !== null && $gate->allows('viewFile', $record) && $this->legacyReadable($user, $record) && $record->isPublished()) {
                    $this->printDeny->auditLegacyOdontogramPrintRejected($user, $record, 'source');
                }

                return;

            case self::DOOR_LEGACY_RME_STAGING_SOURCE:
                // LegacyRmeImportController::source — resolve → viewFile → bytes not retracted.
                $scope = app(LegacyRmeWorkspaceScope::class);
                $import = app(LegacyRmeImportRepositoryInterface::class)
                    ->findByIdInBranches($scope->branchIdsFor($user), $id, $scope->includesUnscopedRowsFor($user));
                if ($import !== null && $gate->allows('viewFile', $import) && $import->record?->isVoided() !== true) {
                    $this->printDeny->auditLegacyRmePrintRejected($user, $import, 'staging_source');
                }

                return;

            case self::DOOR_OVERSIGHT_VISIT_PRINT:
            case self::DOOR_OVERSIGHT_VISIT_PDF:
            case self::DOOR_OVERSIGHT_VISIT_ODONTOGRAM_PRINT:
                $this->auditOversightVisit($user, $door, $id);

                return;

            default:
                $this->auditOversightAsBefore($user, $door, $id);
        }
    }

    /**
     * OversightLegacyArchiveController: resolve (the clinical-records gate, the
     * oversight branch set, PUBLISHED, the per-record gate) → the export gate →
     * refuseDoctorDownload.
     */
    private function auditOversightAsBefore(User $user, string $door, int $id): void
    {
        $gate = Gate::forUser($user);

        if (! $gate->allows('clinic-oversight.view-clinical-records')) {
            return;
        }

        $branchIds = app(OversightClinicalRecordService::class)->branchIdsFor($user);
        $rme = in_array($door, [self::DOOR_OVERSIGHT_LEGACY_RME_SOURCE, self::DOOR_OVERSIGHT_LEGACY_RME_PRINT, self::DOOR_OVERSIGHT_LEGACY_RME_PDF], true);

        $record = $rme
            ? app(LegacyRmeRecordRepositoryInterface::class)->findByIdInBranches($branchIds, $id, false)
            : app(LegacyOdontogramRecordRepositoryInterface::class)->findByIdInBranches($branchIds, $id, false);

        if ($record === null || ! $record->isPublished()
            || ! $gate->allows($rme ? 'clinic-oversight.view-legacy-rme' : 'clinic-oversight.view-legacy-odontogram', $record)
            || ! $gate->allows('clinic-oversight.export', ClinicOversightScope::PERMISSION_CLINICAL)) {
            return;
        }

        $action = 'oversight_'.substr($door, (int) strrpos($door, '.') + 1);

        if ($record instanceof LegacyRmeRecord) {
            $this->printDeny->auditLegacyRmePrintRejected($user, $record, $action);
        } else {
            $this->printDeny->auditLegacyOdontogramPrintRejected($user, $record, $action);
        }
    }

    /**
     * O-1 — the native oversight prints, under the conditions of
     * OversightClinicalRecordController: resolveVisit (the clinical-records gate,
     * the oversight branch set, the per-visit gate) → the export gate →
     * refuseDoctorPrint. A visit with no chart has no odontogram to audit.
     */
    private function auditOversightVisit(User $user, string $door, int $id): void
    {
        $gate = Gate::forUser($user);

        if (! $gate->allows('clinic-oversight.view-clinical-records')) {
            return;
        }

        $visit = app(OversightClinicalRecordService::class)->findVisit($user, $id);

        if ($visit === null
            || ! $gate->allows('clinic-oversight.view-visit', $visit)
            || ! $gate->allows('clinic-oversight.export', ClinicOversightScope::PERMISSION_CLINICAL)) {
            return;
        }

        $this->auditOversightVisitPrintRejected($user, $door, $visit);
    }

    /** The one audit row of a refused native oversight print (identifiers only). */
    public function auditOversightVisitPrintRejected(User $user, string $door, ClinicVisit $visit): void
    {
        if ($door !== self::DOOR_OVERSIGHT_VISIT_ODONTOGRAM_PRINT) {
            $this->printDeny->auditVisitPrintRejected($user, $visit, $door === self::DOOR_OVERSIGHT_VISIT_PDF ? 'oversight_pdf' : 'oversight_print');

            return;
        }

        $odontogram = app(OdontogramRepositoryInterface::class)->findByClinicVisit((int) $visit->id);

        if ($odontogram !== null) {
            $this->printDeny->auditOdontogramPrintRejected($user, $odontogram, 'oversight_print');
        }
    }

    /** DoctorPatientScopeService::assertLegacyArchiveReadable, as a yes/no. */
    private function legacyReadable(User $user, LegacyRmeRecord|LegacyOdontogramRecord $record): bool
    {
        try {
            app(DoctorPatientScopeService::class)->assertLegacyArchiveReadable($user, (int) $record->patient_id);
        } catch (AuthorizationException) {
            return false;
        }

        return true;
    }
}
