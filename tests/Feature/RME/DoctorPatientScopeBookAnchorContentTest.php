<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M2.1/M2.2 — rule 243 §2.12, precondition
| (a) for turning `rme.doctor_encounter_scope` ON: the book's anchor content is
| decided on its anchor visit
|--------------------------------------------------------------------------
| MedicalRecordPolicy::viewAnchorContent started from the book's patient-level
| `view`, which needs read mode `history` (an own in-service encounter). So the
| doctor whose OWN visit anchors the book, out of service the next clinical day
| (read mode `own`), got 404 on the book's versions, on their own pending
| amendment and on cancelling it, and could request no new correction. With the
| flag ON, for a scoped Doctor, the book's anchor content is now decided on the
| anchor visit (`listsVisitFor(anchor)` plus the read permission, the
| clinical-document scope and the working-branch scope); a per-visit sheet keeps
| its own `view`. Nothing wider: another doctor in `own` or `none` mode, a
| finalizer who is not the anchor's doctor, a soft-deleted anchor, a gone
| patient, an account without the read permission, a book row outside the
| clinical-document scope and a context-bound dual-role doctor working in
| another branch stay refused (in the anchor's branch: allowed); an unlinked
| doctor account keeps its 403; Supervisor RME and the flag OFF are unchanged.
|
| Selected by the existing `DoctorPatientScope` critical-gate token in both
| runner variants; declared in critical_gate_mandatory_suites. Helper prefix
| `dpba` is unique (the critical gate loads every suite into one process).
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\Clinic\Models\Clinic;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\MedicalRecord\Models\MedicalRecordHandwritingPage;
use App\Modules\MedicalRecord\Services\PatientRmWorkspaceResolver;
use App\Modules\Patient\Models\Patient;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RmeAmendment\Models\RmeAmendment;
use App\Modules\RmeAmendment\Services\RmeAmendmentService;
use App\Modules\RmeOnlineContext\Services\RmeWorkingBranchScope;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

const DPBA_FLAG = 'rme.doctor_encounter_scope';

/** Day 1 (the service day): 11:00 WITA on 2026-11-16. */
const DPBA_SERVICE_DAY = '2026-11-16 03:00:00';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse(DPBA_SERVICE_DAY, 'UTC'));

    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake(ClinicalEvidenceStorage::diskName());
    Storage::fake('public');

    test()->dpbaBranch = Branch::factory()->create(['code' => 'BA01', 'is_rme_enabled' => true]);
    $roomA = ClinicRoom::factory()->create(['branch_id' => test()->dpbaBranch->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $roomB = ClinicRoom::factory()->create(['branch_id' => test()->dpbaBranch->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    test()->dpbaRoom = $roomA;
    $clinic = Clinic::factory()->create();

    foreach (['A' => $roomA, 'B' => $roomB] as $name => $room) {
        $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id, 'branch_id' => test()->dpbaBranch->id, 'name' => 'drg. Dokter '.$name.' Jangkar']);
        $user = User::factory()->create()->assignRole('Doctor');
        $doctor->update(['user_id' => $user->id]);
        $doctor->branches()->sync([(int) test()->dpbaBranch->id]);
        rmeMakeDoctorOnline($doctor, test()->dpbaBranch, $room, $user);
        $user->givePermissionTo(['view_clinic_visits', 'manage_clinic_visits']);

        test()->{'dpbaDoctor'.$name} = $doctor->refresh();
        test()->{'dpbaUser'.$name} = $user->refresh();
    }

    test()->dpbaPatient = Patient::factory()->create(['branch_id' => test()->dpbaBranch->id]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function dpbaFlag(bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags[DPBA_FLAG]['default'] = $on;
    $flags[DPBA_FLAG]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

/** A visit of $doctor completed at $completedAtUtc (its clinical date in WITA). */
function dpbaCompleted(Doctor $doctor, string $completedAtUtc, array $overrides = []): ClinicVisit
{
    return ClinicVisit::factory()->create(array_merge([
        'branch_id' => test()->dpbaBranch->id,
        'patient_id' => test()->dpbaPatient->id,
        'doctor_id' => $doctor->id,
        'clinic_room_id' => test()->dpbaRoom->id,
        'status' => ClinicVisit::STATUS_COMPLETED,
        'completed_at' => $completedAtUtc,
        'visit_date' => Carbon::parse($completedAtUtc, 'UTC')->setTimezone('Asia/Makassar')->toDateString(),
    ], $overrides))->refresh();
}

/** The patient's BOOK on $anchor (self-anchored), FINAL, finalized by $finalizer. */
function dpbaFinalBook(ClinicVisit $anchor, User $finalizer): MedicalRecord
{
    $book = MedicalRecord::factory()->create([
        'clinic_visit_id' => $anchor->id,
        'branch_id' => $anchor->branch_id,
        'patient_id' => $anchor->patient_id,
        'doctor_id' => $anchor->doctor_id,
        'canonical_visit_id' => $anchor->id,
    ]);
    $book->forceFill([
        'status' => MedicalRecord::STATUS_FINAL,
        'finalized_at' => now()->subHour(),
        'finalized_by' => $finalizer->id,
    ])->save();

    return $book->fresh();
}

function dpbaRequest(MedicalRecord $book, User $requester): RmeAmendment
{
    return app(RmeAmendmentService::class)->request(
        $book,
        $requester,
        'dpba diagnosis kerja salah ketik',
        ['fields' => ['assessment' => 'dpba pulpitis ireversibel']],
    );
}

/**
 * The rule's own scenario. Day 1: doctor B's visit, completed at 10:00 WITA,
 * anchors the patient's book; B finalized it and, still in service, requested an
 * amendment. A page of the book written during that visit is kept too.
 */
function dpbaFixture(): array
{
    dpbaFlag(true);
    $anchor = dpbaCompleted(test()->dpbaDoctorB, '2026-11-16 02:00:00');
    $book = dpbaFinalBook($anchor, test()->dpbaUserB);

    $path = sprintf('rme/handwriting/dpba-%d-2.png', $book->id);
    Storage::disk(ClinicalEvidenceStorage::diskName())->put($path, 'dpba-png-bytes');
    MedicalRecordHandwritingPage::query()->create([
        'medical_record_id' => $book->id,
        'clinic_visit_id' => $anchor->id,
        'branch_id' => $book->branch_id,
        'doctor_id' => $book->doctor_id,
        'page_number' => 2,
        'handwriting_path' => $path,
        'handwriting_hash' => str_repeat('a', 64),
        'saved_at' => now(),
        'authored_clinic_visit_id' => $anchor->id,
    ]);

    $amendment = dpbaRequest($book, test()->dpbaUserB);

    return compact('anchor', 'book', 'amendment');
}

function dpbaReadMode(User $user): string
{
    return app(DoctorPatientScopeService::class)->readModeFor($user, (int) test()->dpbaPatient->id);
}

/*
|--------------------------------------------------------------------------
| 1 — the gap: the doctor of record keeps the book's content after the service
|--------------------------------------------------------------------------
*/

it('DPBA-01 keeps the book\'s versions and the pending amendment for its doctor of record the next clinical day', function (string $nowUtc) {
    $f = dpbaFixture();
    Carbon::setTestNow(Carbon::parse($nowUtc, 'UTC'));
    $b = test()->dpbaUserB;
    $service = app(RmeAmendmentService::class);

    // Out of service by the clinical (WITA) date: read mode `own`.
    expect(dpbaReadMode($b))->toBe(DoctorPatientScopeService::READ_OWN)
        ->and(Gate::forUser($b)->allows('viewAnchorContent', $f['book']))->toBeTrue()
        ->and($service->maySeeSubject($b, $f['book']))->toBeTrue()
        ->and($service->mayView($b, $f['amendment']))->toBeTrue();

    $this->actingAs($b)->get(route('rme.amendments.versions.sheet', $f['book']))->assertOk();
    $this->actingAs($b)->get(route('rme.amendments.versions.sheet.show', [$f['book'], 1]))->assertOk();
    $this->actingAs($b)->get(route('rme.amendments.show', $f['amendment']))->assertOk();

    // The requester can withdraw it: it no longer stays pending.
    $this->actingAs($b)->post(route('rme.amendments.cancel', $f['amendment']))
        ->assertRedirect(route('rme.amendments.show', $f['amendment']));
    expect(RmeAmendment::query()->find($f['amendment']->id)->status)->toBe(RmeAmendment::STATUS_CANCELLED);
})->with([
    'next clinical day, 10:00 WITA' => '2026-11-17 02:00:00',
    '00:30 WITA, the UTC date still the service day' => '2026-11-16 16:30:00',
]);

it('DPBA-02 accepts a new correction request on the book from its doctor of record after the service', function () {
    dpbaFlag(true);
    $anchor = dpbaCompleted(test()->dpbaDoctorB, '2026-11-16 02:00:00');
    $book = dpbaFinalBook($anchor, test()->dpbaUserB);
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    $b = test()->dpbaUserB;

    $this->actingAs($b)->get(route('rme.amendments.create-sheet', $book))->assertOk();
    $this->actingAs($b)->post(route('rme.amendments.store-sheet', $book), [
        'reason' => 'dpba diagnosis kerja salah ketik',
        'proposed' => ['fields' => ['assessment' => 'dpba pulpitis ireversibel']],
    ])->assertRedirect();

    expect(RmeAmendment::query()->where('subject_id', $book->id)->where('status', RmeAmendment::STATUS_PENDING)->count())->toBe(1);
});

/*
|--------------------------------------------------------------------------
| 2 — nothing wider
|--------------------------------------------------------------------------
*/

it('DPBA-03 keeps the book\'s content from another doctor out of service', function (bool $ownVisit) {
    $f = dpbaFixture();
    if ($ownVisit) {
        dpbaCompleted(test()->dpbaDoctorA, '2025-06-01 03:00:00'); // A's own old visit: read mode `own`
    }
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    $a = test()->dpbaUserA;

    expect(dpbaReadMode($a))->toBe($ownVisit ? DoctorPatientScopeService::READ_OWN : DoctorPatientScopeService::READ_NONE)
        ->and(Gate::forUser($a)->inspect('viewAnchorContent', $f['book'])->status())->toBe(404)
        ->and(app(RmeAmendmentService::class)->maySeeSubject($a, $f['book']))->toBeFalse();

    $this->actingAs($a)->get(route('rme.amendments.versions.sheet', $f['book']))->assertNotFound();
})->with(['read mode own' => true, 'read mode none' => false]);

it('DPBA-04 keeps a finalizer who is not the anchor\'s doctor out once out of service (the recorded residual)', function () {
    // Flag-OFF co-authoring era: A finalized B's book and requested its amendment.
    dpbaFlag(false);
    $anchor = dpbaCompleted(test()->dpbaDoctorB, '2026-11-16 02:00:00');
    dpbaCompleted(test()->dpbaDoctorA, '2026-11-16 01:00:00');
    $book = dpbaFinalBook($anchor, test()->dpbaUserA);
    $amendment = dpbaRequest($book, test()->dpbaUserA);

    dpbaFlag(true);
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    $a = test()->dpbaUserA;

    expect(dpbaReadMode($a))->toBe(DoctorPatientScopeService::READ_OWN);
    $this->actingAs($a)->get(route('rme.amendments.versions.sheet', $book))->assertNotFound();
    $this->actingAs($a)->get(route('rme.amendments.show', $amendment))->assertNotFound();
    $this->actingAs($a)->post(route('rme.amendments.cancel', $amendment))->assertNotFound();
    expect(RmeAmendment::query()->find($amendment->id)->status)->toBe(RmeAmendment::STATUS_PENDING);
});

it('DPBA-05 answers 404 for a book whose anchor visit was soft-deleted', function () {
    $f = dpbaFixture();
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    $f['anchor']->delete();
    $b = test()->dpbaUserB->fresh();

    expect(Gate::forUser($b)->inspect('viewAnchorContent', $f['book']->fresh())->status())->toBe(404);
    $this->actingAs($b)->get(route('rme.amendments.versions.sheet', $f['book']))->assertNotFound();
});

it('DPBA-06 keeps an unlinked doctor account\'s 403', function () {
    $f = dpbaFixture();
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    $unlinked = User::factory()->create()->assignRole('Doctor');
    $unlinked->givePermissionTo(['view_clinic_visits', 'manage_clinic_visits']);

    $decision = Gate::forUser($unlinked->fresh())->inspect('viewAnchorContent', $f['book']);

    expect($decision->denied())->toBeTrue()
        ->and($decision->status())->toBeNull() // a 403, never the scope's 404
        ->and($decision->message())->toContain('belum terhubung');
});

it('DPBA-07 holds a context-bound dual-role doctor of record to the working branch', function (bool $inAnchorBranch) {
    dpbaFlag(true);
    // The book is anchored in ANOTHER RME branch than the one B is online in.
    $other = Branch::factory()->create(['code' => 'BA02', 'is_rme_enabled' => true]);
    $anchor = dpbaCompleted(test()->dpbaDoctorB, '2026-11-16 02:00:00', ['branch_id' => $other->id]);
    $book = dpbaFinalBook($anchor, test()->dpbaUserB);
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    $b = test()->dpbaUserB;

    // A doctor alone reads the book's content across RME branches (the anchor is their own).
    expect(Gate::forUser($b)->allows('viewAnchorContent', $book))->toBeTrue();

    // A Doctor who is also Perawat works in ONE selected branch (context-bound):
    // the anchor's own branch, or another one.
    $workingBranch = $inAnchorBranch ? $other : test()->dpbaBranch;
    rmeMakePerawatActive($b, $workingBranch);
    $b = $b->fresh();

    expect(app(RmeWorkingBranchScope::class)->isContextBound($b))->toBeTrue()
        ->and(app(RmeWorkingBranchScope::class)->activeBranchId($b))->toBe((int) $workingBranch->id)
        ->and(Gate::forUser($b)->allows('viewAnchorContent', $book))->toBe($inAnchorBranch)
        ->and(app(RmeAmendmentService::class)->maySeeSubject($b, $book))->toBe($inAnchorBranch);
})->with([
    'working in the anchor\'s branch: allowed' => true,
    'working in another branch: refused' => false,
]);

it('DPBA-11 answers 404 for the book of a patient who is gone (never wider than `view`)', function () {
    $f = dpbaFixture();
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    test()->dpbaPatient->delete(); // soft delete
    $b = test()->dpbaUserB->fresh();
    $book = MedicalRecord::query()->findOrFail($f['book']->id);

    expect($book->patient)->toBeNull()
        ->and(Gate::forUser($b)->inspect('viewAnchorContent', $book)->status())->toBe(404)
        ->and(app(RmeAmendmentService::class)->maySeeSubject($b, $book))->toBeFalse();
});

it('DPBA-12 refuses an account without the clinic-visit read permission', function () {
    $f = dpbaFixture();
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    $read = ['view_clinic_visits', 'manage_clinic_visits'];
    Role::findByName('Doctor', 'web')->revokePermissionTo($read);
    test()->dpbaUserB->revokePermissionTo($read);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $b = test()->dpbaUserB->fresh();

    expect($b->canAny($read))->toBeFalse()
        ->and(Gate::forUser($b)->allows('viewAnchorContent', $f['book']))->toBeFalse();
});

it('DPBA-13 keeps the clinical-document scope of the book\'s own branch', function () {
    dpbaFlag(true);
    // The anchor is B's own visit in the RME branch; the book row itself carries a
    // branch outside every clinical-document scope (not RME-enabled).
    $outside = Branch::factory()->create(['code' => 'BA03', 'is_rme_enabled' => false]);
    $anchor = dpbaCompleted(test()->dpbaDoctorB, '2026-11-16 02:00:00');
    $book = dpbaFinalBook($anchor, test()->dpbaUserB);
    $book->forceFill(['branch_id' => $outside->id])->save();
    $book = $book->fresh();
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    $b = test()->dpbaUserB;

    // Still the patient's book (the record on the canonical anchor), read on the anchor path.
    expect(app(PatientRmWorkspaceResolver::class)->canonicalMedicalRecord((int) test()->dpbaPatient->id)?->id)->toBe($book->id)
        ->and(app(RmeWorkingBranchScope::class)->allows($b, (int) $anchor->branch_id))->toBeTrue()
        ->and(app(RmeWorkingBranchScope::class)->allowsClinicalDocument($b, (int) $outside->id))->toBeFalse()
        ->and(Gate::forUser($b)->allows('viewAnchorContent', $book))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| 3 — what does not change
|--------------------------------------------------------------------------
*/

it('DPBA-08 keeps Supervisor RME on the book and its amendment', function () {
    $f = dpbaFixture();
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    $supervisor = userInRole('Supervisor RME');

    expect(app(RmeAmendmentService::class)->mayView($supervisor, $f['amendment']))->toBeTrue()
        ->and(Gate::forUser($supervisor)->allows('viewAnchorContent', $f['book']))->toBeTrue();
});

it('DPBA-09 answers exactly `view` with the flag OFF', function () {
    $f = dpbaFixture();
    dpbaFlag(false);
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    $unlinked = User::factory()->create()->assignRole('Doctor');
    $unlinked->givePermissionTo(['view_clinic_visits']);
    $stranger = User::factory()->create()->assignRole('Doctor');
    Doctor::factory()->create(['user_id' => $stranger->id, 'branch_id' => test()->dpbaBranch->id]);
    $stranger->givePermissionTo(['view_clinic_visits']);

    foreach ([test()->dpbaUserA, test()->dpbaUserB, $unlinked->fresh(), $stranger->fresh(), userInRole('Supervisor RME')] as $user) {
        $content = Gate::forUser($user)->inspect('viewAnchorContent', $f['book']);
        $view = Gate::forUser($user)->inspect('view', $f['book']);

        expect([$content->allowed(), $content->status(), $content->message()])
            ->toBe([$view->allowed(), $view->status(), $view->message()]);
    }

    // The doctor of record, with the flag OFF, as before.
    $this->actingAs(test()->dpbaUserB)->get(route('rme.amendments.versions.sheet', $f['book']))->assertOk();
});

it('DPBA-10 still lists no book and no book page to the doctor of record in own mode (follow-up (a), not widened)', function () {
    $f = dpbaFixture();
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    $b = test()->dpbaUserB;

    expect(app(PatientRmWorkspaceResolver::class)->sheetsForPatient((int) test()->dpbaPatient->id, $b)->pluck('id')->all())
        ->not->toContain($f['book']->id)
        // The version page shows the book's typed content, but none of its pages:
        // the page routes still ask the book's patient-level `view`.
        ->and(app(RmeAmendmentService::class)->versionDetailFor($b, $f['book'], 1)['pages'])->toBe([]);
});
