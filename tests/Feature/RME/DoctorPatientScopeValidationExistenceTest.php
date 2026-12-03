<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M2.1/M2.2 — rule 243 §2.10 "Existence",
| status-code signal (b): the encounter scope's 404 comes before validation
|--------------------------------------------------------------------------
| Ten routes of the MedicalRecord, Odontogram, Prescription and ClinicVisit
| modules validated their body before the controller asked the policy, so with
| `rme.doctor_encounter_scope` ON a scoped Doctor got 404 for an id that does not
| exist but 422 for an existing out-of-scope one when the body was invalid (and,
| on the four sheet routes, for a sheet of another visit beside the doctor's own
| visit). Their FormRequests now ask the controller's own ability before
| validation and refuse with the scope's message-less 404 exactly when it would
| refuse with 404 (RefusesOutOfEncounterScopeBeforeValidation). Allowed requests
| and every 403 still go to validation first; the flag OFF, the exempt roles and
| every other account are unchanged.
|
| Selected by the existing `DoctorPatientScope` critical-gate token in both
| runner variants; declared in critical_gate_mandatory_suites. Helper prefix
| `dpve` is unique (the critical gate loads every suite into one process).
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\Clinic\Models\Clinic;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\MedicalRecord\Models\ClinicalDiagnosis;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\MedicalRecord\Models\MedicalRecordDiagnosis;
use App\Modules\MedicalRecord\Services\DiagnosisRolloutService;
use App\Modules\MedicalRecord\Services\PatientRmWorkspaceResolver;
use App\Modules\Odontogram\Models\Odontogram;
use App\Modules\Patient\Models\Patient;
use App\Modules\Prescription\Models\RmePrescription;
use App\Modules\RME\Requests\Concerns\RefusesOutOfEncounterScopeBeforeValidation;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;

const DPVE_FLAG = 'rme.doctor_encounter_scope';

/** An id no record holds (inside the route-key pattern, so it reaches route-model binding). */
const DPVE_MISSING_ID = 987654321;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC')); // 10:00 WITA
    // Production renders without debug output; the bodies compared are those.
    config()->set('app.debug', false);

    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake(ClinicalEvidenceStorage::diskName());
    Storage::fake('public');

    $branch = Branch::factory()->create(['code' => 'VE01', 'is_rme_enabled' => true]);
    $roomA = ClinicRoom::factory()->create(['branch_id' => $branch->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $roomB = ClinicRoom::factory()->create(['branch_id' => $branch->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $clinic = Clinic::factory()->create();
    test()->dpveBranch = $branch;
    test()->dpveRoomA = $roomA;

    foreach (['A' => $roomA, 'B' => $roomB] as $name => $room) {
        $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id, 'branch_id' => $branch->id, 'name' => 'drg. Dokter '.$name.' Validasi']);
        $user = User::factory()->create()->assignRole('Doctor');
        $doctor->update(['user_id' => $user->id]);
        $doctor->branches()->sync([(int) $branch->id]);
        rmeMakeDoctorOnline($doctor, $branch, $room, $user);
        $user->givePermissionTo(dpvePermissions());

        test()->{'dpveDoctor'.$name} = $doctor->refresh();
        test()->{'dpveUser'.$name} = $user->refresh();
    }

    test()->dpveDiagnosis = ClinicalDiagnosis::factory()->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** @return list<string> */
function dpvePermissions(): array
{
    return ['view_clinic_visits', 'manage_clinic_visits', 'send_prescription_whatsapp', 'override_diagnosis_requirement'];
}

function dpveFlag(bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags[DPVE_FLAG]['default'] = $on;
    $flags[DPVE_FLAG]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

function dpveVisit(Doctor $doctor, Patient $patient, string $status): ClinicVisit
{
    return ClinicVisit::factory()->create([
        'branch_id' => test()->dpveBranch->id,
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        // A's room, so from A's side the rule 138 room scope admits every visit
        // and only the encounter scope decides.
        'clinic_room_id' => test()->dpveRoomA->id,
        'status' => $status,
        'visit_date' => '2026-11-17',
    ])->refresh();
}

/** @return array{sheet: MedicalRecord, chart: Odontogram, prescription: RmePrescription} */
function dpveRecordsOn(ClinicVisit $visit): array
{
    return [
        'sheet' => MedicalRecord::factory()->create([
            'clinic_visit_id' => $visit->id,
            'branch_id' => $visit->branch_id,
            'patient_id' => $visit->patient_id,
            'doctor_id' => $visit->doctor_id,
            'canonical_visit_id' => $visit->id,
        ])->refresh(),
        'chart' => Odontogram::factory()->create(['clinic_visit_id' => $visit->id, 'branch_id' => $visit->branch_id])->refresh(),
        'prescription' => RmePrescription::factory()->create(['clinic_visit_id' => $visit->id, 'branch_id' => $visit->branch_id])->refresh(),
    ];
}

/**
 * B's live PRE-EXAM encounter with patient P and its sheet, chart and
 * prescription (out of A's scope: another doctor's pre-exam visit is never
 * readable); A's own consented in-service encounter with patient Q and its
 * records (in scope); B's visit of Q at the cashier (readable by A in `history`
 * mode, but not A's to write: 403 "ditangani dokter lain").
 *
 * @return array<string, mixed>
 */
function dpveFixture(): array
{
    $p = Patient::factory()->create(['branch_id' => test()->dpveBranch->id]);
    $q = Patient::factory()->create(['branch_id' => test()->dpveBranch->id]);

    $out = dpveVisit(test()->dpveDoctorB, $p, ClinicVisit::STATUS_IN_PROGRESS);
    $own = rmeActiveConsentedEncounter(dpveVisit(test()->dpveDoctorA, $q, ClinicVisit::STATUS_IN_PROGRESS))->refresh();
    $readable = dpveVisit(test()->dpveDoctorB, $q, ClinicVisit::STATUS_CASHIER_PENDING);

    return ['out' => $out, 'outRecords' => dpveRecordsOn($out), 'own' => $own, 'ownRecords' => dpveRecordsOn($own), 'readable' => $readable];
}

/**
 * Every route whose FormRequest now refuses out-of-scope before validation:
 * method, URL for ids that do not exist, URL for ids that exist out of scope,
 * an invalid body (with the field it fails on), a valid body.
 *
 * @return array<string, array{method: string, missing: string, out: string, invalid: array<string, mixed>, field: string, valid: array<string, mixed>}>
 */
function dpveRoutes(array $f): array
{
    $m = DPVE_MISSING_ID;
    $out = $f['out'];
    $o = $f['outRecords'];
    $own = $f['own'];
    $diagnosis = ['clinical_diagnosis_id' => test()->dpveDiagnosis->id, 'diagnosis_role' => MedicalRecordDiagnosis::ROLES[0]];

    return [
        'visit update' => ['method' => 'PATCH', 'missing' => route('rme.visits.update', $m), 'out' => route('rme.visits.update', $out),
            'invalid' => ['chief_complaint' => ['x']], 'field' => 'chief_complaint', 'valid' => ['chief_complaint' => 'Gigi berlubang']],
        'assign room' => ['method' => 'PATCH', 'missing' => route('rme.visits.assign-room', $m), 'out' => route('rme.visits.assign-room', $out),
            'invalid' => [], 'field' => 'clinic_room_id', 'valid' => ['clinic_room_id' => test()->dpveRoomA->id]],
        'transition' => ['method' => 'POST', 'missing' => route('rme.visits.transition', $m), 'out' => route('rme.visits.transition', $out),
            'invalid' => ['status' => 'completed'], 'field' => 'status', 'valid' => ['status' => ClinicVisit::STATUS_CANCELLED]],
        'sheet store' => ['method' => 'POST', 'missing' => route('rme.visits.medical-record.store', $m), 'out' => route('rme.visits.medical-record.store', $out),
            'invalid' => ['subjective' => ['x']], 'field' => 'subjective', 'valid' => ['subjective' => 'Nyeri']],
        'sheet update' => ['method' => 'PATCH', 'missing' => route('rme.visits.medical-record.update', [$m, $m]), 'out' => route('rme.visits.medical-record.update', [$out, $o['sheet']]),
            'invalid' => ['subjective' => ['x']], 'field' => 'subjective', 'valid' => ['subjective' => 'Nyeri']],
        'sheet update, own visit + another sheet' => ['method' => 'PATCH', 'missing' => route('rme.visits.medical-record.update', [$own, $m]), 'out' => route('rme.visits.medical-record.update', [$own, $o['sheet']]),
            'invalid' => ['subjective' => ['x']], 'field' => 'subjective', 'valid' => ['subjective' => 'Nyeri']],
        'diagnosis store' => ['method' => 'POST', 'missing' => route('rme.visits.medical-record.diagnoses.store', [$m, $m]), 'out' => route('rme.visits.medical-record.diagnoses.store', [$out, $o['sheet']]),
            'invalid' => [], 'field' => 'clinical_diagnosis_id', 'valid' => $diagnosis],
        'diagnosis store, own visit + another sheet' => ['method' => 'POST', 'missing' => route('rme.visits.medical-record.diagnoses.store', [$own, $m]), 'out' => route('rme.visits.medical-record.diagnoses.store', [$own, $o['sheet']]),
            'invalid' => [], 'field' => 'clinical_diagnosis_id', 'valid' => $diagnosis],
        'diagnosis override' => ['method' => 'POST', 'missing' => route('rme.visits.medical-record.diagnosis-override', [$m, $m]), 'out' => route('rme.visits.medical-record.diagnosis-override', [$out, $o['sheet']]),
            'invalid' => ['reason' => 'pendek'], 'field' => 'reason', 'valid' => ['reason' => 'Darurat: pasien kesakitan, kode belum tersedia']],
        'diagnosis override, own visit + another sheet' => ['method' => 'POST', 'missing' => route('rme.visits.medical-record.diagnosis-override', [$own, $m]), 'out' => route('rme.visits.medical-record.diagnosis-override', [$own, $o['sheet']]),
            'invalid' => ['reason' => 'pendek'], 'field' => 'reason', 'valid' => ['reason' => 'Darurat: pasien kesakitan, kode belum tersedia']],
        'chart store' => ['method' => 'PATCH', 'missing' => route('rme.visits.odontogram.store', $m), 'out' => route('rme.visits.odontogram.store', $out),
            'invalid' => ['summary_notes' => ['x']], 'field' => 'summary_notes', 'valid' => ['summary_notes' => 'Karies 36']],
        'chart update' => ['method' => 'PATCH', 'missing' => route('rme.odontograms.update', $m), 'out' => route('rme.odontograms.update', $o['chart']),
            'invalid' => ['summary_notes' => ['x']], 'field' => 'summary_notes', 'valid' => ['summary_notes' => 'Karies 36']],
        'prescription WhatsApp' => ['method' => 'POST', 'missing' => route('rme.prescriptions.whatsapp.send', $m), 'out' => route('rme.prescriptions.whatsapp.send', $o['prescription']),
            'invalid' => [], 'field' => 'confirm', 'valid' => ['confirm' => '1']],
    ];
}

/**
 * What a client can observe of a response, minus what differs on every request:
 * the Date header, the per-request id and the encrypted cookie VALUES (their
 * names and attributes are compared).
 *
 * @return array<string, mixed>
 */
function dpveObservable(TestResponse $response): array
{
    $headers = $response->headers->all();
    unset(
        $headers['date'],
        $headers['set-cookie'],
        $headers[strtolower((string) config('observability.request_id.response_header', 'X-Request-ID'))],
    );
    ksort($headers);

    $cookies = array_map(static fn (Cookie $cookie): array => [
        $cookie->getName(), $cookie->getPath(), $cookie->getDomain(), $cookie->isSecure(),
        $cookie->isHttpOnly(), $cookie->getSameSite(), $cookie->getExpiresTime(),
    ], $response->headers->getCookies());
    sort($cookies);

    return ['status' => $response->getStatusCode(), 'headers' => $headers, 'cookies' => $cookies, 'body' => $response->getContent()];
}

function dpveSend(User $viewer, string $method, string $url, array $body, bool $json = true): TestResponse
{
    return $json
        ? test()->actingAs($viewer)->json($method, $url, $body)
        : test()->actingAs($viewer)->call($method, $url, $body);
}

/*
|--------------------------------------------------------------------------
| 1 — the gap: one answer for a missing id and an out-of-scope one
|--------------------------------------------------------------------------
*/

it('DPVE-01 answers a scoped Doctor\'s invalid body on a missing and an out-of-scope record alike (JSON, flag ON)', function () {
    dpveFlag(true);
    $a = test()->dpveUserA;

    foreach (dpveRoutes(dpveFixture()) as $surface => $r) {
        foreach (['invalid', 'valid'] as $body) {
            $missing = dpveObservable(dpveSend($a, $r['method'], $r['missing'], $r[$body]));
            $out = dpveObservable(dpveSend($a, $r['method'], $r['out'], $r[$body]));

            expect($missing['status'])->toBe(404, "$surface ($body)")
                ->and(json_decode((string) $missing['body'], true))->toBe(['message' => 'Not Found'], "$surface ($body)")
                ->and($out)->toBe($missing, "$surface ($body)");
        }
    }
});

it('DPVE-02 answers a scoped Doctor\'s invalid form on a missing and an out-of-scope record with one 404 page (HTML, flag ON)', function () {
    dpveFlag(true);
    $a = test()->dpveUserA;

    foreach (dpveRoutes(dpveFixture()) as $surface => $r) {
        $missing = dpveObservable(dpveSend($a, $r['method'], $r['missing'], $r['invalid'], json: false));
        $out = dpveObservable(dpveSend($a, $r['method'], $r['out'], $r['invalid'], json: false));

        expect($missing['status'])->toBe(404, $surface)
            ->and($out)->toBe($missing, $surface);
    }
});

/*
|--------------------------------------------------------------------------
| 2 — what does not change
|--------------------------------------------------------------------------
*/

it('DPVE-03 the flag-OFF answers: 404 missing, 422 invalid (403 behind the room gate), 403 out of scope (404 for a sheet of another visit)', function () {
    dpveFlag(false);
    $a = test()->dpveUserA;

    foreach (dpveRoutes(dpveFixture()) as $surface => $r) {
        dpveSend($a, $r['method'], $r['missing'], $r['invalid'])->assertNotFound();
        $invalid = dpveSend($a, $r['method'], $r['out'], $r['invalid']);
        // §2.10 (h) — behind `visit.room` the doctor scope answers before validation.
        preg_match('/^(sheet|diagnosis|chart) [a-z]+$/', $surface) === 1
            ? $invalid->assertForbidden()
            : $invalid->assertUnprocessable()->assertJsonValidationErrors($r['field']);
        dpveSend($a, $r['method'], $r['out'], $r['valid'])
            ->assertStatus(str_contains($surface, 'another sheet') ? 404 : 403);
    }
});

it('DPVE-04 keeps validation first for the exempt roles and other accounts, flag ON', function (string $role) {
    dpveFlag(true);
    $f = dpveFixture();
    $user = userWith(dpvePermissions());
    $user->assignRole($role);
    if ($role === 'Admin Klinik') {
        rmeMakeAdminClinicActive($user, test()->dpveBranch);
    }

    foreach (dpveRoutes($f) as $surface => $r) {
        dpveSend($user->fresh(), $r['method'], $r['out'], $r['invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($r['field']);
    }
})->with(['Super Admin', 'Supervisor RME', 'Owner', 'Admin Klinik']);

it('DPVE-05 still validates a scoped Doctor\'s own in-scope record: 422 for an invalid body, success for a valid one', function (bool $on) {
    dpveFlag($on);
    $f = dpveFixture();
    $a = test()->dpveUserA;
    $own = $f['own'];
    $mine = $f['ownRecords'];

    $invalid = [
        'visit update' => ['PATCH', route('rme.visits.update', $own), ['chief_complaint' => ['x']], 'chief_complaint'],
        'assign room' => ['PATCH', route('rme.visits.assign-room', $own), [], 'clinic_room_id'],
        'transition' => ['POST', route('rme.visits.transition', $own), ['status' => 'completed'], 'status'],
        'sheet store' => ['POST', route('rme.visits.medical-record.store', $own), ['subjective' => ['x']], 'subjective'],
        'sheet update' => ['PATCH', route('rme.visits.medical-record.update', [$own, $mine['sheet']]), ['subjective' => ['x']], 'subjective'],
        'diagnosis store' => ['POST', route('rme.visits.medical-record.diagnoses.store', [$own, $mine['sheet']]), [], 'clinical_diagnosis_id'],
        'diagnosis override' => ['POST', route('rme.visits.medical-record.diagnosis-override', [$own, $mine['sheet']]), ['reason' => 'pendek'], 'reason'],
        'chart store' => ['PATCH', route('rme.visits.odontogram.store', $own), ['summary_notes' => ['x']], 'summary_notes'],
        'chart update' => ['PATCH', route('rme.odontograms.update', $mine['chart']), ['summary_notes' => ['x']], 'summary_notes'],
        'prescription WhatsApp' => ['POST', route('rme.prescriptions.whatsapp.send', $mine['prescription']), [], 'confirm'],
    ];

    foreach ($invalid as $surface => [$method, $url, $body, $field]) {
        dpveSend($a, $method, $url, $body)->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    // Valid bodies reach the controller and its service, which write. The
    // override needs the branch in `pilot_enforced`, the send a configured
    // (faked) Cloud API; the transition goes last (it ends the examination).
    app(DiagnosisRolloutService::class)->setMode(test()->dpveBranch, 'pilot_enforced', 'pilot adopsi diagnosis cabang ini', userWith(['configure_diagnosis_rollout']));
    $own->patient->forceFill(['whatsapp_number' => '081299007322'])->save();
    config()->set('whatsapp.enabled', true);
    config()->set('whatsapp.driver', 'cloud_api');
    config()->set('whatsapp.cloud_api.phone_number_id', '1234567890');
    config()->set('whatsapp.cloud_api.access_token', 'DPVE-TOKEN');
    config()->set('whatsapp.prescription_template.name', 'resep_siap');
    config()->set('whatsapp.prescription_template.language', 'id');
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.DPVE']]], 200)]);

    $valid = [
        'visit update' => ['PATCH', route('rme.visits.update', $own), ['chief_complaint' => 'Gigi berlubang'], 'Kunjungan berhasil diperbarui.'],
        'sheet update' => ['PATCH', route('rme.visits.medical-record.update', [$own, $mine['sheet']]), ['subjective' => 'Nyeri berdenyut'], 'Rekam medis berhasil diperbarui.'],
        'diagnosis store' => ['POST', route('rme.visits.medical-record.diagnoses.store', [$own, $mine['sheet']]),
            ['clinical_diagnosis_id' => test()->dpveDiagnosis->id, 'diagnosis_role' => MedicalRecordDiagnosis::ROLES[0]], 'Diagnosis terstruktur tercatat.'],
        'diagnosis override' => ['POST', route('rme.visits.medical-record.diagnosis-override', [$own, $mine['sheet']]),
            ['reason' => 'Darurat: pasien kesakitan, kode belum tersedia'], 'Override darurat tercatat — RME dapat difinalkan; isu diagnosis tetap terbuka untuk review klinis.'],
        'chart update' => ['PATCH', route('rme.odontograms.update', $mine['chart']), ['summary_notes' => 'Karies 36'], 'Odontogram berhasil disimpan.'],
        'chart store' => ['PATCH', route('rme.visits.odontogram.store', $own), ['summary_notes' => 'Karies 37'], 'Odontogram berhasil disimpan.'],
        'prescription WhatsApp' => ['POST', route('rme.prescriptions.whatsapp.send', $mine['prescription']), ['confirm' => '1'], 'Resep berhasil dikirim ke nomor WhatsApp pasien.'],
        'sheet store' => ['POST', route('rme.visits.medical-record.store', $own), ['subjective' => 'Nyeri'], 'Rekam medis sudah ada untuk kunjungan ini.'],
        'assign room' => ['PATCH', route('rme.visits.assign-room', $own), ['clinic_room_id' => test()->dpveRoomA->id], 'Ruangan pasien berhasil diperbarui.'],
        'transition' => ['POST', route('rme.visits.transition', $own), ['status' => ClinicVisit::STATUS_CASHIER_PENDING], 'Pemeriksaan selesai, pasien masuk ke kasir.'],
    ];

    foreach ($valid as $surface => [$method, $url, $body, $status]) {
        session()->forget(['status', 'error', 'errors']);
        test()->actingAs($a)->from(route('rme.visits.show', $own))->call($method, $url, $body)
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', $status);
    }

    expect($own->refresh()->chief_complaint)->toBe('Gigi berlubang')
        ->and($own->status)->toBe(ClinicVisit::STATUS_CASHIER_PENDING)
        ->and($mine['sheet']->refresh()->subjective)->toBe('Nyeri berdenyut')
        ->and($mine['chart']->refresh()->summary_notes)->toBe('Karies 37');
})->with(['flag ON' => true, 'flag OFF' => false]);

it('DPVE-06 moves only the 404: a readable record the doctor may not write keeps 422, then 403', function () {
    dpveFlag(true);
    $f = dpveFixture();
    $a = test()->dpveUserA;
    $readable = $f['readable'];

    dpveSend($a, 'PATCH', route('rme.visits.update', $readable), ['chief_complaint' => ['x']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('chief_complaint');
    dpveSend($a, 'PATCH', route('rme.visits.update', $readable), ['chief_complaint' => 'Gigi berlubang'])
        ->assertForbidden()
        ->assertJsonPath('message', DoctorPatientScopeService::OTHER_DOCTOR_MESSAGE);
});

it('DPVE-07 refuses an unbound record and a mismatched pair with a message-less 404, and leaves every other decision to validation', function () {
    $f = dpveFixture();
    $request = new class extends FormRequest
    {
        use RefusesOutOfEncounterScopeBeforeValidation;

        public function decide(string $ability, array $arguments, bool $together = true): Response|bool
        {
            return $this->refuseOutOfEncounterScope($ability, $arguments, $together);
        }
    };
    $request->setUserResolver(fn () => test()->dpveUserA);

    dpveFlag(true);
    foreach ([
        'unbound' => $request->decide('update', [null]),
        'out of scope' => $request->decide('update', [$f['out']]),
        'pair' => $request->decide('update', [$f['own']], false),
    ] as $case => $decision) {
        expect($decision)->toBeInstanceOf(Response::class, $case)
            ->and($decision->status())->toBe(404, $case)
            ->and($decision->message())->toBeNull($case);
    }
    expect($request->decide('update', [$f['own']]))->toBeTrue()
        ->and($request->decide('update', [$f['readable']]))->toBeTrue();

    dpveFlag(false);
    expect($request->decide('update', [null]))->toBeTrue()
        ->and($request->decide('update', [$f['out']]))->toBeTrue();
});

it('DPVE-08 refuses an out-of-scope visit paired with the doctor\'s OWN sheet like a missing one (the pair check, review LOW-4)', function () {
    dpveFlag(true);
    $f = dpveFixture();
    $a = test()->dpveUserA;
    $out = $f['out'];
    $mySheet = $f['ownRecords']['sheet'];

    foreach ([
        'sheet update' => ['PATCH', 'rme.visits.medical-record.update', ['subjective' => ['x']]],
        'diagnosis store' => ['POST', 'rme.visits.medical-record.diagnoses.store', []],
        'diagnosis override' => ['POST', 'rme.visits.medical-record.diagnosis-override', ['reason' => 'pendek']],
    ] as $surface => [$method, $name, $invalid]) {
        // The sheet alone is the doctor's own and writable: only the pair check refuses it.
        $missing = dpveObservable(dpveSend($a, $method, route($name, [DPVE_MISSING_ID, $mySheet]), $invalid));
        $paired = dpveObservable(dpveSend($a, $method, route($name, [$out, $mySheet]), $invalid));

        expect($missing['status'])->toBe(404, $surface)
            ->and($paired)->toBe($missing, $surface);
    }
});

it('DPVE-09 refuses the first sheet of a patient with no sheets (the startBook path) on an out-of-scope visit like a missing one (review LOW-5)', function () {
    dpveFlag(true);
    dpveFixture();
    $a = test()->dpveUserA;
    $fresh = Patient::factory()->create(['branch_id' => test()->dpveBranch->id]);
    $visit = dpveVisit(test()->dpveDoctorB, $fresh, ClinicVisit::STATUS_IN_PROGRESS);

    expect(MedicalRecord::query()->where('patient_id', $fresh->id)->exists())->toBeFalse()
        ->and(app(PatientRmWorkspaceResolver::class)->newSheetTarget($visit, $a)['ability'])->toBe('startBook');

    foreach ([true, false] as $json) {
        $missing = dpveObservable(dpveSend($a, 'POST', route('rme.visits.medical-record.store', DPVE_MISSING_ID), ['subjective' => ['x']], $json));
        $out = dpveObservable(dpveSend($a, 'POST', route('rme.visits.medical-record.store', $visit), ['subjective' => ['x']], $json));

        expect($missing['status'])->toBe(404)
            ->and($out)->toBe($missing);
    }
    expect(MedicalRecord::query()->where('patient_id', $fresh->id)->exists())->toBeFalse();
});
