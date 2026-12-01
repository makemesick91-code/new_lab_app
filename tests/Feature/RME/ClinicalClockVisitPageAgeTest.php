<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| OD-AGE-1 (owner decision 2026-12-01) — the visit page's "Umur" on the
| clinical day
|--------------------------------------------------------------------------
| The visit page (`rme.visits.show`) rendered Patient::age(), Carbon's `->age`
| on the server's UTC day, so between 00:00 and 08:00 WITA on a birthday it
| showed the old age while the medical-record page (PatientIdentityPresenter,
| ClinicalClock, CG-12) already showed the new one. The visit page now reads
| PatientIdentityView::$age, built by the presenter's existing clinicalAge():
| whole years to ClinicalClock::today() (Asia/Makassar), comparing month-day
| strings, so a 29 February birthday turns over on 1 March in a non-leap year.
| No timezone configuration changes.
|
| Synthetic patients only. Every case pins the instant with Carbon::setTestNow
| BEFORE the fixtures are built, so the visit is on the clinical today.
|
| Selected by the existing `ClinicalClock` critical-gate token in both runner
| variants; declared in critical_gate_mandatory_suites. Helper prefix `vpa`
| is unique (the critical gate loads every suite into one process).
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\Clinic\Models\Clinic;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\Patient\Models\Patient;
use App\Modules\Patient\Services\PatientIdentityPresenter;
use App\Support\Clinical\ClinicalClock;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Support\Facades\Storage;

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Pins the instant (UTC), then builds a branch, an online Doctor, an active
 * Front Office account, a synthetic patient born on $dateOfBirth and an
 * in-progress visit on the clinical today.
 */
function vpaFixture(string $utcInstant, string $dateOfBirth): void
{
    Carbon::setTestNow(Carbon::parse($utcInstant, 'UTC'));

    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake(ClinicalEvidenceStorage::diskName());
    Storage::fake('public');
    Storage::fake('local');

    $branch = Branch::factory()->create(['code' => 'VA01', 'is_active' => true, 'is_rme_enabled' => true]);
    $room = ClinicRoom::factory()->create(['branch_id' => $branch->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $clinic = Clinic::factory()->create();

    $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id, 'branch_id' => $branch->id, 'name' => 'drg. Dokter Umur Vpa']);
    $doctorUser = User::factory()->create()->assignRole('Doctor');
    $doctor->update(['user_id' => $doctorUser->id]);
    $doctor->branches()->sync([(int) $branch->id]);
    rmeMakeDoctorOnline($doctor, $branch, $room, $doctorUser);

    $frontOffice = userInRole('Front Office');
    rmeMakeFrontOfficeActive($frontOffice, $branch);

    $patient = Patient::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Pasien Uji Umur Vpa',
        'medical_record_number' => 'DG-VA01-2026-00001',
        'place_of_birth' => 'Makassar',
        'date_of_birth' => $dateOfBirth,
    ]);

    test()->vpaDoctorUser = $doctorUser->refresh();
    test()->vpaFrontOffice = $frontOffice->refresh();
    test()->vpaPatient = $patient->refresh();
    test()->vpaVisit = ClinicVisit::factory()->create([
        'branch_id' => $branch->id,
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'clinic_room_id' => $room->id,
        'status' => ClinicVisit::STATUS_IN_PROGRESS,
        'visit_date' => app(ClinicalClock::class)->todayString(),
    ])->refresh();
}

/** The number the visit page renders under "Umur", or null when the row is absent. */
function vpaVisitPageAge(User $viewer): ?string
{
    $html = test()->actingAs($viewer)
        ->get(route('rme.visits.show', test()->vpaVisit))
        ->assertOk()
        ->getContent();

    return preg_match('#>Umur</dt>\s*<dd[^>]*>\s*(.*?)\s*tahun</dd>#s', $html, $m) === 1 ? trim($m[1]) : null;
}

/** The age the medical-record page renders in "TTL / Umur" of its biodata table. */
function vpaMedicalRecordPageAge(User $viewer): ?string
{
    $visit = test()->vpaVisit;
    MedicalRecord::query()->firstOrCreate(['clinic_visit_id' => $visit->id], MedicalRecord::factory()->make([
        'clinic_visit_id' => $visit->id,
        'branch_id' => $visit->branch_id,
        'patient_id' => $visit->patient_id,
        'doctor_id' => $visit->doctor_id,
        'canonical_visit_id' => $visit->id,
    ])->getAttributes());

    $html = test()->actingAs($viewer)
        ->get(route('rme.visits.medical-record.show', $visit))
        ->assertOk()
        ->getContent();

    $dob = preg_quote(test()->vpaPatient->date_of_birth->format('d-m-Y'), '#');

    return preg_match('#'.$dob.' / (\d+) tahun#', $html, $m) === 1 ? $m[1] : null;
}

/*
|--------------------------------------------------------------------------
| 1 — the visit page counts to the clinical day at every boundary
|--------------------------------------------------------------------------
| [UTC instant, date of birth, expected age]. WITA = UTC+8.
*/

it('VPA-01 renders the visit page age on the clinical (WITA) day at each boundary', function (string $utcInstant, string $dateOfBirth, int $expected) {
    vpaFixture($utcInstant, $dateOfBirth);

    expect(vpaVisitPageAge(test()->vpaFrontOffice))->toBe((string) $expected)
        ->and(app(PatientIdentityPresenter::class)->forViewer(test()->vpaPatient, test()->vpaFrontOffice)->age)->toBe($expected);
})->with([
    // Case 1: 23:59:59 WITA the day before the birthday.
    'day before birthday 23:59:59 WITA (14 Jun 15:59:59 UTC)' => ['2026-06-14 15:59:59', '1990-06-15', 35],
    // Case 2: 00:00:00 WITA on the birthday — still the previous UTC day.
    'birthday 00:00:00 WITA (14 Jun 16:00:00 UTC)' => ['2026-06-14 16:00:00', '1990-06-15', 36],
    // Case 3: after midnight WITA, still the previous UTC day.
    'birthday 07:59 WITA (14 Jun 23:59 UTC)' => ['2026-06-14 23:59:00', '1990-06-15', 36],
    // Case 4: the birthday itself at midday.
    'birthday 12:00 WITA (15 Jun 04:00 UTC)' => ['2026-06-15 04:00:00', '1990-06-15', 36],
    // Case 5: end of month — birthday on the 1st.
    'last day of month 23:59:59 WITA, birthday on the 1st' => ['2026-06-30 15:59:59', '2000-07-01', 25],
    'first of month 00:00:00 WITA (30 Jun 16:00 UTC), birthday on the 1st' => ['2026-06-30 16:00:00', '2000-07-01', 26],
    // Case 6: year boundary.
    '31 Dec 23:59:59 WITA, birthday on 1 Jan' => ['2026-12-31 15:59:59', '2001-01-01', 25],
    '1 Jan 00:00:00 WITA (31 Dec 16:00 UTC), birthday on 1 Jan' => ['2026-12-31 16:00:00', '2001-01-01', 26],
    // Case 7: a 29 February birthday — the existing convention turns over on
    // 1 March in a non-leap year (28 Feb is still the old age).
    'leap-day birthday, non-leap 28 Feb 12:00 WITA' => ['2027-02-28 04:00:00', '2004-02-29', 22],
    'leap-day birthday, non-leap 1 Mar 00:00 WITA (28 Feb 16:00 UTC)' => ['2027-02-28 16:00:00', '2004-02-29', 23],
    'leap-day birthday, leap year 29 Feb 00:00 WITA (28 Feb 16:00 UTC)' => ['2028-02-28 16:00:00', '2004-02-29', 24],
]);

it('VPA-02 no longer renders Patient::age() on the UTC day: at 00:00 WITA on the birthday the model still says the old age, the page the new one', function () {
    vpaFixture('2026-06-14 16:00:00', '1990-06-15');

    expect(test()->vpaPatient->age())->toBe(35)
        ->and(vpaVisitPageAge(test()->vpaFrontOffice))->toBe('36');
});

/*
|--------------------------------------------------------------------------
| 2 — case 8: the visit page and the medical-record page agree
|--------------------------------------------------------------------------
*/

it('VPA-03 shows the same age on the visit page and the medical-record page for the same patient at the same instant', function (string $role, string $utcInstant, string $dateOfBirth, string $expected) {
    vpaFixture($utcInstant, $dateOfBirth);
    $viewer = $role === 'Doctor' ? test()->vpaDoctorUser : test()->vpaFrontOffice;

    $visitPage = vpaVisitPageAge($viewer);
    $medicalRecordPage = vpaMedicalRecordPageAge($viewer);

    expect($visitPage)->toBe($expected)
        ->and($medicalRecordPage)->toBe($expected)
        ->and($visitPage)->toBe($medicalRecordPage);
})->with([
    'Front Office, birthday 00:00 WITA' => ['Front Office', '2026-06-14 16:00:00', '1990-06-15', '36'],
    'Doctor, birthday 00:00 WITA' => ['Doctor', '2026-06-14 16:00:00', '1990-06-15', '36'],
    'Doctor, birthday 07:59 WITA' => ['Doctor', '2026-06-14 23:59:00', '1990-06-15', '36'],
    'Front Office, day before 23:59:59 WITA' => ['Front Office', '2026-06-14 15:59:59', '1990-06-15', '35'],
]);

it('VPA-04 renders no age for a patient without a date of birth and keeps the age null for a future one', function () {
    vpaFixture('2026-06-14 16:00:00', '1990-06-15');
    $presenter = app(PatientIdentityPresenter::class);

    $future = test()->vpaPatient->replicate();
    $future->date_of_birth = '2026-06-16';
    $none = test()->vpaPatient->replicate();
    $none->date_of_birth = null;

    expect($presenter->forViewer($future, test()->vpaFrontOffice)->age)->toBeNull()
        ->and($presenter->forViewer($none, test()->vpaFrontOffice)->age)->toBeNull()
        ->and($presenter->forViewer(null, test()->vpaFrontOffice)->age)->toBeNull();

    test()->vpaPatient->forceFill(['date_of_birth' => null])->save();
    test()->vpaVisit->refresh();

    $html = test()->actingAs(test()->vpaFrontOffice)->get(route('rme.visits.show', test()->vpaVisit))->assertOk()->getContent();

    expect($html)->not->toContain('>Umur</dt>');
});
