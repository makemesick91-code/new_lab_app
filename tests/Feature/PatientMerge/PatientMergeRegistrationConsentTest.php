<?php

use App\Models\User;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\LabOrder\Models\AuditLog;
use App\Modules\Patient\Models\Patient;
use App\Modules\PatientMerge\Exceptions\PatientMergeBlockedException;
use App\Modules\PatientMerge\Interfaces\PatientMergeOwnershipRepositoryInterface;
use App\Modules\PatientMerge\Services\PatientMergeCaseService;
use App\Modules\PatientMerge\Services\PatientMergeReversalService;
use App\Modules\PatientMerge\Support\PatientOwnedRecordRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * RME-PREVISIT-CONSENT-GATE-1 PR-B (68jm §5, 68jn B, 68jo S3) — a patient merge
 * re-points the pre-visit General Consent and nothing else on it:
 * - the table is registered (an unregistered patient foreign key would refuse
 *   every merge);
 * - the merge and its reversal name their case for the database guard, so the
 *   patient_id change is accepted, and clear it afterwards;
 * - the signed snapshot, signature, hashes, signing time and void stay exactly
 *   as signed;
 * - the append-only merge audit row lists the moved consent ids (rule 248 item 4).
 *
 * Synthetic fixtures only. Selected by the `PatientMerge` critical-gate token in
 * both runner variants; declared in critical_gate_mandatory_suites (CG-19).
 */

require_once __DIR__.'/helpers.php';

function pmrcConsent(Patient $patient, array $overrides = []): int
{
    return (int) DB::table('trx_rme_registration_consents')->insertGetId(array_merge([
        'consent_number' => 'GC-SYN-'.Str::upper(Str::random(10)),
        'branch_id' => $patient->branch_id,
        'patient_id' => $patient->id,
        'template_code' => 'synthetic_general_consent',
        'template_version' => 'synthetic-1',
        'content_snapshot' => json_encode(['synthetic' => true]),
        'consenter_relationship' => 'self',
        'consenter_name' => 'Synthetic Signer',
        'patient_name_snapshot' => 'Synthetic Patient',
        'medical_record_number_snapshot' => $patient->medical_record_number,
        'signature_path' => 'registration-consents/synthetic/'.Str::random(12).'.png',
        'signature_sha256' => hash('sha256', Str::random(20)),
        'document_sha256' => hash('sha256', Str::random(20)),
        'signed_at' => now()->subDay()->format('Y-m-d H:i:s'),
        'signed_by' => User::factory()->create()->id,
        'valid_until' => now()->subDay()->addHours(8)->format('Y-m-d H:i:s'),
        'created_at' => now()->subDay(),
        'updated_at' => now()->subDay(),
    ], $overrides));
}

/** @return array<string, mixed> the row as stored, without patient_id */
function pmrcEvidence(int $id): array
{
    $row = (array) DB::table('trx_rme_registration_consents')->find($id);
    unset($row['patient_id']);

    return $row;
}

function pmrcMergeSetting(): ?string
{
    return DB::getDriverName() === 'pgsql' ? DB::scalar("SELECT current_setting('dms.patient_merge_case_id', true)") : null;
}

beforeEach(function (): void {
    seedAccessControl();
    $this->requester = pmUser('Supervisor RME');
    $this->approver = pmUser('Supervisor RME');
});

it('registers the General Consent as a reassigned consent record', function (): void {
    $order = array_keys(PatientOwnedRecordRegistry::REASSIGN);

    // IR-1: the guard moves a consumed consent only to its visit's patient, so visits
    // are re-pointed before consents (merge loop and manifest follow this order).
    expect(array_search('trx_clinic_visits', $order, true))->toBeLessThan(array_search('trx_rme_registration_consents', $order, true))
        ->and(PatientOwnedRecordRegistry::REASSIGN['trx_rme_registration_consents'] ?? null)
        ->toBe(['column' => 'patient_id', 'label' => 'Persetujuan Umum', 'group' => 'consents'])
        ->and(app(PatientMergeOwnershipRepositoryInterface::class)->unregisteredPatientForeignKeys())->toBe([]);
});

it('moves General Consents to the canonical patient with every evidence column unchanged, and audits the ids', function (): void {
    $a = pmPatient();
    $b = pmPatient();
    $live = pmrcConsent($a);
    $voided = pmrcConsent($a, ['voided_at' => now()->subHours(20), 'voided_by' => User::factory()->create()->id, 'void_reason' => 'Synthetic void before use.']);
    $own = pmrcConsent($b);
    $before = [$live => pmrcEvidence($live), $voided => pmrcEvidence($voided), $own => pmrcEvidence($own)];

    $case = pmMerge(pmSubmittedCase($a, $b, $this->requester, $b), $this->approver);

    expect(DB::table('trx_rme_registration_consents')->whereIn('id', [$live, $voided, $own])->pluck('patient_id')->unique()->values()->all())->toBe([$b->id]);
    foreach ($before as $id => $evidence) {
        expect(pmrcEvidence($id))->toBe($evidence);
    }
    expect($case->moved_records['tables']['trx_rme_registration_consents'])->toBe([$live, $voided])
        ->and($case->after_summary['canonical']['counts']['consents'])->toBe(3)
        ->and(pmrcMergeSetting())->toBeIn([null, '']);

    $audit = AuditLog::query()->where('entity_type', PatientMergeCaseService::AUDIT_ENTITY)->where('entity_id', $case->id)
        ->where('action', 'PATIENT_MERGE_COMPLETED')->sole();
    expect($audit->new_values['moved_registration_consent_ids'])->toBe([$live, $voided])
        ->and($audit->new_values['moved_counts']['trx_rme_registration_consents'])->toBe(2);

    // Outside the merge, the completed case authorises nothing.
    if (DB::getDriverName() === 'pgsql') {
        try {
            DB::transaction(fn () => DB::table('trx_rme_registration_consents')->where('id', $live)->update(['patient_id' => $a->id]));
            $state = 'ACCEPTED';
        } catch (QueryException $refused) {
            $state = (string) ($refused->errorInfo[0] ?? '');
        }
        expect($state)->toBe('DMG05');
    }
});

it('moves them back exactly in a safe reversal and audits the restored ids', function (): void {
    $a = pmPatient();
    $b = pmPatient();
    $consent = pmrcConsent($a);
    $evidence = pmrcEvidence($consent);

    $case = pmMerge(pmSubmittedCase($a, $b, $this->requester, $b), $this->approver);
    $reversals = app(PatientMergeReversalService::class);
    $case = $reversals->request($case, $this->approver, 'Ternyata dua orang berbeda.');
    expect($case->reversal_assessment['mode'])->toBe(PatientMergeReversalService::MODE_SAFE);

    $reversals->execute($case, $this->requester);

    expect(DB::table('trx_rme_registration_consents')->where('id', $consent)->value('patient_id'))->toBe($a->id)
        ->and(pmrcEvidence($consent))->toBe($evidence)
        ->and(pmrcMergeSetting())->toBeIn([null, '']);

    $audit = AuditLog::query()->where('entity_type', PatientMergeCaseService::AUDIT_ENTITY)->where('entity_id', $case->id)
        ->where('action', 'PATIENT_MERGE_REVERSED')->sole();
    expect($audit->new_values['restored_registration_consent_ids'])->toBe([$consent]);
});

it('refuses an automatic reversal while a moved consent is used by a visit the merge did not move (review L-2)', function (): void {
    $a = pmPatient();
    $b = pmPatient();
    $consent = pmrcConsent($a);
    $case = pmMerge(pmSubmittedCase($a, $b, $this->requester, $b), $this->approver);

    // After the merge the consent is the canonical patient's, and a visit consumes it.
    $visit = ClinicVisit::factory()->create(['branch_id' => $b->branch_id, 'patient_id' => $b->id, 'registration_consent_id' => $consent]);

    $reversals = app(PatientMergeReversalService::class);
    $case = $reversals->request($case, $this->approver, 'Ternyata dua orang berbeda.');

    expect($case->reversal_assessment['mode'])->toBe(PatientMergeReversalService::MODE_SUPERVISED)
        ->and(implode(' ', $case->reversal_assessment['reasons']))->toContain('Persetujuan Umum yang dipindahkan sudah dipakai oleh kunjungan yang tidak ikut dipindahkan (1 kunjungan)');
    expect(fn () => $reversals->execute($case, $this->requester))->toThrow(PatientMergeBlockedException::class);
    expect(DB::table('trx_rme_registration_consents')->where('id', $consent)->value('patient_id'))->toBe($b->id)
        ->and($visit->fresh()->patient_id)->toBe($b->id);
});

it('reverses a consent together with the visit the merge moved with it', function (): void {
    $a = pmPatient();
    $b = pmPatient();
    $consent = pmrcConsent($a);
    $visit = ClinicVisit::factory()->completed()->create(['branch_id' => $a->branch_id, 'patient_id' => $a->id, 'registration_consent_id' => $consent]);

    $case = pmMerge(pmSubmittedCase($a, $b, $this->requester, $b), $this->approver);
    expect(DB::table('trx_rme_registration_consents')->where('id', $consent)->value('patient_id'))->toBe($b->id)
        ->and($visit->fresh()->patient_id)->toBe($b->id);
    $tables = array_keys($case->moved_records['tables']);
    expect(array_search('trx_clinic_visits', $tables, true))->toBeLessThan(array_search('trx_rme_registration_consents', $tables, true));

    $reversals = app(PatientMergeReversalService::class);
    $case = $reversals->request($case, $this->approver, 'Ternyata dua orang berbeda.');
    expect($case->reversal_assessment['mode'])->toBe(PatientMergeReversalService::MODE_SAFE);

    $reversals->execute($case, $this->requester);

    expect(DB::table('trx_rme_registration_consents')->where('id', $consent)->value('patient_id'))->toBe($a->id)
        ->and($visit->fresh()->patient_id)->toBe($a->id)
        ->and($visit->fresh()->registration_consent_id)->toBe($consent);
});

it('refuses a whole merge when a moved consent is used by another patient\'s visit (IR-1)', function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL triggers');
    }

    $a = pmPatient();
    $b = pmPatient();
    $third = pmPatient();
    $consent = pmrcConsent($a);
    // Possible only while the gate is INACTIVE: a visit of a third patient consumed A's consent.
    $visit = ClinicVisit::factory()->completed()->create(['branch_id' => $third->branch_id, 'patient_id' => $third->id, 'registration_consent_id' => $consent]);
    $case = pmSubmittedCase($a, $b, $this->requester, $b);

    try {
        pmMerge($case, $this->approver);
        $state = 'ACCEPTED';
    } catch (QueryException $refused) {
        $state = (string) ($refused->errorInfo[0] ?? '');
    }

    expect($state)->toBe('DMG05')
        ->and(DB::table('trx_rme_registration_consents')->where('id', $consent)->value('patient_id'))->toBe($a->id)
        ->and($visit->fresh()->patient_id)->toBe($third->id)
        ->and($case->fresh()->status)->toBe('pending_review')
        ->and($a->fresh()->isMerged())->toBeFalse();
});

it('rolls a merge back whole when a General Consent cannot be moved, leaving nothing authorised', function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL triggers');
    }

    $a = pmPatient();
    $b = pmPatient();
    $consent = pmrcConsent($a);
    $case = pmSubmittedCase($a, $b, $this->requester, $b);

    // A guard refusal inside the merge (simulated by a stricter CHECK on the moved
    // column) aborts the whole merge: nothing moves, the case stays in review.
    DB::statement("ALTER TABLE trx_rme_registration_consents ADD CONSTRAINT pmrc_synthetic_block CHECK (patient_id <> {$b->id}) NOT VALID");

    expect(fn () => pmMerge($case, $this->approver))->toThrow(QueryException::class);
    DB::statement('ALTER TABLE trx_rme_registration_consents DROP CONSTRAINT pmrc_synthetic_block');

    expect(DB::table('trx_rme_registration_consents')->where('id', $consent)->value('patient_id'))->toBe($a->id)
        ->and($case->fresh()->status)->toBe('pending_review')
        ->and(pmrcMergeSetting())->toBeIn([null, ''])
        ->and($a->fresh()->isMerged())->toBeFalse();
});
