<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M2.1/M2.2 — rule 243 §2.12, precondition
| (b) for turning `rme.doctor_encounter_scope` ON: the author-stamp filter on
| EVERY sheet, not only the book
|--------------------------------------------------------------------------
| Rule 240 §4.4 stamps each page with the encounter that wrote it. §2.12 filtered
| the BOOK's stamped pages by that stamp; a per-visit sheet's page written in
| place during another doctor's live encounter (doctor B: V1 completed today,
| V2 in progress, page drawn on V1's sheet during V2) was still listed and served
| to a doctor A in read mode `history`, who may read V1 but not B's live V2.
| With the flag ON, for a scoped Doctor, a stamped page of ANY sheet is listed
| and served only when its authoring encounter is a visit the doctor may read
| (the workspace sequence, both page image routes, a version's locked pages,
| the RME print list); an unstamped page keeps its sheet's rule. The writer, the
| exempt roles and the flag OFF are unchanged (parity per surface).
|
| Selected by the existing `DoctorPatientScope` critical-gate token in both
| runner variants; declared in critical_gate_mandatory_suites. Helper prefix
| `dpsp` is unique (the critical gate loads every suite into one process).
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\Clinic\Models\Clinic;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\MedicalRecord\Models\MedicalRecordHandwriting;
use App\Modules\MedicalRecord\Models\MedicalRecordHandwritingPage;
use App\Modules\MedicalRecord\Services\PatientRmWorkspaceResolver;
use App\Modules\MedicalRecord\Support\RmeWorkspacePage;
use App\Modules\Patient\Models\Patient;
use App\Modules\RmeAmendment\Services\RmeAmendmentService;
use App\Modules\RmeAmendment\Services\RmeRecordVersionService;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

const DPSP_FLAG = 'rme.doctor_encounter_scope';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC')); // 10:00 WITA

    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake(ClinicalEvidenceStorage::diskName());
    Storage::fake('public');

    test()->dpspBranch = Branch::factory()->create(['code' => 'SP01', 'is_rme_enabled' => true]);
    $roomA = ClinicRoom::factory()->create(['branch_id' => test()->dpspBranch->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $roomB = ClinicRoom::factory()->create(['branch_id' => test()->dpspBranch->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    test()->dpspRoom = $roomA;
    $clinic = Clinic::factory()->create();

    // One doctor per room; B's visits are created in A's room so that, from A's
    // side, the rule 138 room scope admits them and only the encounter scope decides.
    foreach (['A' => $roomA, 'B' => $roomB] as $name => $room) {
        $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id, 'branch_id' => test()->dpspBranch->id, 'name' => 'drg. Dokter '.$name.' Halaman']);
        $user = User::factory()->create()->assignRole('Doctor');
        $doctor->update(['user_id' => $user->id]);
        $doctor->branches()->sync([(int) test()->dpspBranch->id]);
        rmeMakeDoctorOnline($doctor, test()->dpspBranch, $room, $user);
        $user->givePermissionTo(['view_clinic_visits', 'manage_clinic_visits']);

        test()->{'dpspDoctor'.$name} = $doctor->refresh();
        test()->{'dpspUser'.$name} = $user->refresh();
    }

    test()->dpspPatient = Patient::factory()->create(['branch_id' => test()->dpspBranch->id]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function dpspFlag(bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags[DPSP_FLAG]['default'] = $on;
    $flags[DPSP_FLAG]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

function dpspVisit(Doctor $doctor, string $status, array $overrides = []): ClinicVisit
{
    return ClinicVisit::factory()->create(array_merge([
        'branch_id' => test()->dpspBranch->id,
        'patient_id' => test()->dpspPatient->id,
        'doctor_id' => $doctor->id,
        'clinic_room_id' => test()->dpspRoom->id,
        'status' => $status,
        'visit_date' => '2026-11-17',
    ], $overrides))->refresh();
}

function dpspCompleted(Doctor $doctor, string $completedAtUtc): ClinicVisit
{
    return dpspVisit($doctor, ClinicVisit::STATUS_COMPLETED, [
        'completed_at' => $completedAtUtc,
        'visit_date' => Carbon::parse($completedAtUtc, 'UTC')->setTimezone('Asia/Makassar')->toDateString(),
    ]);
}

/** A sheet of $visit anchored to the visit $anchorVisitId (its own id: the sheet IS the book). */
function dpspSheet(ClinicVisit $visit, int $anchorVisitId): MedicalRecord
{
    return MedicalRecord::factory()->create([
        'clinic_visit_id' => $visit->id,
        'branch_id' => $visit->branch_id,
        'patient_id' => $visit->patient_id,
        'doctor_id' => $visit->doctor_id,
        'canonical_visit_id' => $anchorVisitId,
    ])->refresh();
}

/** A decodable PNG: page 1 reaches a doctor through the biodata redactor, which serves an off-template image unchanged. */
function dpspPng(): string
{
    $image = imagecreatetruecolor(40, 40);
    imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/** Page 1 of $sheet (its legacy row), written by $author (null: before rule 240). */
function dpspPageOne(MedicalRecord $sheet, ?ClinicVisit $author): MedicalRecordHandwriting
{
    $path = sprintf('rme/handwriting/dpsp-%d-1.png', $sheet->id);
    Storage::disk(ClinicalEvidenceStorage::diskName())->put($path, dpspPng());

    return MedicalRecordHandwriting::query()->create([
        'medical_record_id' => $sheet->id,
        'clinic_visit_id' => $sheet->clinic_visit_id,
        'branch_id' => $sheet->branch_id,
        'doctor_id' => $sheet->doctor_id,
        'handwriting_path' => $path,
        'handwriting_hash' => str_repeat('f', 64),
        'saved_at' => now(),
        'authored_clinic_visit_id' => $author?->id,
    ]);
}

/** A stored page 2+ of $sheet, written by $author (null: before rule 240, unstamped). */
function dpspPage(MedicalRecord $sheet, int $number, ?ClinicVisit $author): MedicalRecordHandwritingPage
{
    $path = sprintf('rme/handwriting/dpsp-%d-%d.png', $sheet->id, $number);
    Storage::disk(ClinicalEvidenceStorage::diskName())->put($path, 'dpsp-png-bytes');

    return MedicalRecordHandwritingPage::query()->create([
        'medical_record_id' => $sheet->id,
        'clinic_visit_id' => $sheet->clinic_visit_id,
        'branch_id' => $sheet->branch_id,
        'doctor_id' => $sheet->doctor_id,
        'page_number' => $number,
        'handwriting_path' => $path,
        'handwriting_hash' => str_repeat('e', 64),
        'saved_at' => now(),
        'authored_clinic_visit_id' => $author?->id,
    ]);
}

/** GET the workspace as $viewer from $visit's RM URL, following the canonical redirect. */
function dpspOpen(User $viewer, ClinicVisit $visit): TestResponse
{
    return test()->followingRedirects()
        ->actingAs($viewer)
        ->get(route('rme.visits.medical-record.show', $visit));
}

/** @return list<int> the storage page numbers of $sheet the workspace sequence lists */
function dpspListed(TestResponse $response, MedicalRecord $sheet): array
{
    return collect($response->viewData('workspacePages'))
        ->filter(fn (RmeWorkspacePage $page) => $page->isNative() && (int) $page->nativePage['medical_record_id'] === (int) $sheet->id)
        ->map(fn (RmeWorkspacePage $page) => (int) $page->nativePage['storage_page_number'])
        ->values()->all();
}

/** @return list<int> the storage page numbers of $sheet in $viewer's page sequence */
function dpspSequence(?User $viewer, MedicalRecord $sheet): array
{
    return app(PatientRmWorkspaceResolver::class)
        ->orderedHandwritingBookForPatient((int) test()->dpspPatient->id, $viewer)
        ->where('medical_record_id', $sheet->id)
        ->pluck('storage_page_number')->map(fn ($n) => (int) $n)->values()->all();
}

/**
 * The gap-(b) scenario. The book sits on B's 2025 visit. Doctor B has V1
 * (completed today, in service) with its per-visit sheet S1, and V2 (in
 * progress, B's live encounter). During V2, B wrote page 1 and page 2 of S1 in
 * place (stamped V2); page 3 was written during V1; page 4 before rule 240 (no
 * stamp). Doctor A is at the cashier today (read mode `history`): A may read V1
 * — past the pre-exam stage — but not B's live V2.
 */
function dpspFixture(): array
{
    $bookVisit = dpspCompleted(test()->dpspDoctorB, '2025-01-01 03:00:00');
    $book = dpspSheet($bookVisit, $bookVisit->id);
    $v1 = dpspCompleted(test()->dpspDoctorB, '2026-11-17 01:00:00'); // 09:00 WITA today
    $s1 = dpspSheet($v1, $bookVisit->id);
    $v2 = dpspVisit(test()->dpspDoctorB, ClinicVisit::STATUS_IN_PROGRESS);
    $aVisit = dpspVisit(test()->dpspDoctorA, ClinicVisit::STATUS_CASHIER_PENDING);

    return [
        'bookVisit' => $bookVisit,
        'book' => $book,
        'v1' => $v1,
        's1' => $s1,
        'v2' => $v2,
        'aVisit' => $aVisit,
        'page1' => dpspPageOne($s1, $v2),
        'page2' => dpspPage($s1, 2, $v2),
        'page3' => dpspPage($s1, 3, $v1),
        'page4' => dpspPage($s1, 4, null),
    ];
}

/*
|--------------------------------------------------------------------------
| 1 — the gap: a per-visit sheet's page written during another doctor's live
|     encounter (rule 243 §2.12 precondition (b))
|--------------------------------------------------------------------------
*/

it('DPSP-01 lists a per-visit sheet\'s page only when the doctor may read the encounter that wrote it', function (bool $on) {
    dpspFlag($on);
    $f = dpspFixture();
    $a = test()->dpspUserA;

    // The sheet itself stays readable: A may read V1.
    $response = dpspOpen($a, $f['aVisit'])->assertOk();

    expect(dpspListed($response, $f['s1']))->toBe($on ? [3, 4] : [1, 2, 3, 4])
        ->and(dpspSequence($a, $f['s1']))->toBe($on ? [3, 4] : [1, 2, 3, 4])
        // No viewer: a server fact, never filtered.
        ->and(dpspSequence(null, $f['s1']))->toBe([1, 2, 3, 4]);
})->with(['flag ON' => true, 'flag OFF' => false]);

it('DPSP-02 serves on the page image routes exactly the per-visit sheet pages it lists', function (bool $on) {
    dpspFlag($on);
    $f = dpspFixture();
    $a = test()->dpspUserA;

    $this->actingAs($a)->get(route('rme.handwritings.image', $f['page1']))->assertStatus($on ? 404 : 200);
    $this->actingAs($a)->get(route('rme.handwriting-pages.image', $f['page2']))->assertStatus($on ? 404 : 200);
    $this->actingAs($a)->get(route('rme.handwriting-pages.image', $f['page3']))->assertOk();
    $this->actingAs($a)->get(route('rme.handwriting-pages.image', $f['page4']))->assertOk();

    // The writer still reads the pages of their own live encounter.
    $this->actingAs(test()->dpspUserB)->get(route('rme.handwritings.image', $f['page1']))->assertOk();
    $this->actingAs(test()->dpspUserB)->get(route('rme.handwriting-pages.image', $f['page2']))->assertOk();
})->with(['flag ON' => true, 'flag OFF' => false]);

it('DPSP-03 prints and lists in a version only the per-visit sheet pages the doctor may read', function (bool $on) {
    dpspFlag($on);
    $f = dpspFixture();
    $a = test()->dpspUserA;

    $printed = app(RmeAmendmentService::class)->sheetPagesFor($a, $f['s1'], false)['rmPagesForReader']
        ->pluck('page_number')->map(fn ($n) => (int) $n)->values()->all();

    // A version's locked pages are every page of the patient's book (rule 240 §5.5), S1's included.
    $book = $f['book'];
    $book->forceFill(['status' => MedicalRecord::STATUS_FINAL, 'finalized_at' => now()->subHour(), 'finalized_by' => test()->dpspUserB->id])->save();
    DB::transaction(fn () => app(RmeRecordVersionService::class)->recordFinal($book->fresh(), (int) test()->dpspUserB->id));
    $versioned = collect(app(RmeAmendmentService::class)->versionDetailFor($a, $book->fresh(), 1)['pages'])
        ->where('medical_record_id', $f['s1']->id)
        ->pluck('page_number')->values()->all();

    expect($printed)->toBe($on ? [3, 4] : [1, 2, 3, 4])
        ->and($versioned)->toBe($on ? [3, 4] : [1, 2, 3, 4]);
})->with(['flag ON' => true, 'flag OFF' => false]);

it('DPSP-04 filters a per-visit sheet of a patient without a book too', function (bool $on) {
    dpspFlag($on);
    $a = test()->dpspUserA;
    // No book: S1 is anchored to B's first visit, which holds no sheet.
    $first = dpspCompleted(test()->dpspDoctorB, '2025-01-01 03:00:00');
    $v1 = dpspCompleted(test()->dpspDoctorB, '2026-11-17 01:00:00');
    $s1 = dpspSheet($v1, $first->id);
    $v2 = dpspVisit(test()->dpspDoctorB, ClinicVisit::STATUS_IN_PROGRESS);
    dpspVisit(test()->dpspDoctorA, ClinicVisit::STATUS_CASHIER_PENDING);
    dpspPage($s1, 2, $v2);
    dpspPage($s1, 3, $v1);

    expect(app(PatientRmWorkspaceResolver::class)->canonicalMedicalRecord((int) test()->dpspPatient->id))->toBeNull()
        ->and(dpspSequence($a, $s1))->toBe($on ? [1, 3] : [1, 2, 3]);
})->with(['flag ON' => true, 'flag OFF' => false]);

it('DPSP-05 hides in own mode a page of the doctor\'s own sheet that another doctor\'s encounter wrote', function (bool $on) {
    dpspFlag($on);
    $a = test()->dpspUserA;
    $bookVisit = dpspCompleted(test()->dpspDoctorB, '2025-01-01 03:00:00');
    dpspSheet($bookVisit, $bookVisit->id);
    // A's own old visit (read mode `own`: no in-service encounter today) and a
    // page B wrote on A's sheet during B's visit (flag-OFF co-authoring era).
    $aOld = dpspCompleted(test()->dpspDoctorA, '2025-06-01 03:00:00');
    $bOld = dpspCompleted(test()->dpspDoctorB, '2025-06-01 04:00:00');
    $own = dpspSheet($aOld, $bookVisit->id);
    $foreign = dpspPage($own, 2, $bOld);
    dpspPage($own, 3, $aOld);

    expect(dpspSequence($a, $own))->toBe($on ? [1, 3] : [1, 2, 3]);
    $this->actingAs($a)->get(route('rme.handwriting-pages.image', $foreign))->assertStatus($on ? 404 : 200);
})->with(['flag ON' => true, 'flag OFF' => false]);

/*
|--------------------------------------------------------------------------
| 2 — what does not change
|--------------------------------------------------------------------------
*/

it('DPSP-06 lists the page once the encounter that wrote it is past the pre-exam stage', function () {
    dpspFlag(true);
    $f = dpspFixture();
    $f['v2']->forceFill(['status' => ClinicVisit::STATUS_CASHIER_PENDING])->save();

    expect(dpspSequence(test()->dpspUserA, $f['s1']))->toBe([1, 2, 3, 4]);
    $this->actingAs(test()->dpspUserA)->get(route('rme.handwriting-pages.image', $f['page2']))->assertOk();
});

it('DPSP-07 keeps the writer and the exempt roles reading every page with the flag ON', function () {
    dpspFlag(true);
    $f = dpspFixture();

    expect(dpspSequence(test()->dpspUserB, $f['s1']))->toBe([1, 2, 3, 4])
        ->and(dpspSequence(rmeClinicalAuthor(), $f['s1']))->toBe([1, 2, 3, 4]);
});

it('DPSP-08 resolves the page stamps in a constant number of queries, whatever the sheet count', function () {
    dpspFlag(true);
    $f = dpspFixture();
    $a = test()->dpspUserA;

    $counting = false;
    $stampQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$counting, &$stampQueries): void {
        if ($counting && str_contains($query->sql, 'authored_clinic_visit_id') && str_contains($query->sql, 'is not null')) {
            $stampQueries++;
        }
    });

    $measure = function () use ($a, &$counting, &$stampQueries): int {
        [$counting, $stampQueries] = [true, 0];
        $sequence = app(PatientRmWorkspaceResolver::class)->orderedHandwritingBookForPatient((int) test()->dpspPatient->id, $a);
        $counting = false;

        expect($sequence->where('medical_record_id', test()->dpspFixtureSheetId)->pluck('storage_page_number')->map(fn ($n) => (int) $n)->values()->all())
            ->toBe([3, 4]);

        return $stampQueries;
    };
    test()->dpspFixtureSheetId = $f['s1']->id;

    $small = $measure();

    // Six more readable sheets of B's, each with a stamped page.
    foreach (range(1, 6) as $month) {
        $visit = dpspCompleted(test()->dpspDoctorB, sprintf('2026-0%d-01 03:00:00', $month));
        dpspPage(dpspSheet($visit, $f['bookVisit']->id), 2, $visit);
    }

    // Two stamp queries (page 1 rows, page 2+ rows) for all the sheets together.
    expect($measure())->toBe($small)
        ->and($small)->toBe(2);
});

it('DPSP-09 decides a version\'s stamped page rows in one visit query, whatever their number', function () {
    dpspFlag(true);
    $f = dpspFixture();
    $a = test()->dpspUserA;
    // Six more pages of S1, each written during another readable (completed) visit of B's.
    foreach (range(1, 6) as $month) {
        dpspPage($f['s1'], 4 + $month, dpspCompleted(test()->dpspDoctorB, sprintf('2026-0%d-01 03:00:00', $month)));
    }
    $book = $f['book'];
    $book->forceFill(['status' => MedicalRecord::STATUS_FINAL, 'finalized_at' => now()->subHour(), 'finalized_by' => test()->dpspUserB->id])->save();
    DB::transaction(fn () => app(RmeRecordVersionService::class)->recordFinal($book->fresh(), (int) test()->dpspUserB->id));

    $visitIdQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$visitIdQueries): void {
        if (str_contains($query->sql, '"trx_clinic_visits"."id" in')) {
            $visitIdQueries++;
        }
    });

    $versioned = collect(app(RmeAmendmentService::class)->versionDetailFor($a, $book->fresh(), 1)['pages'])
        ->where('medical_record_id', $f['s1']->id)
        ->pluck('page_number')->values()->all();

    // Nine stamped rows of S1 (two by B's live V2, hidden), one authoring-visit query for all of them.
    expect($versioned)->toBe([3, 4, 5, 6, 7, 8, 9, 10])
        ->and($visitIdQueries)->toBe(1);
});
