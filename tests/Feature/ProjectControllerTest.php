<?php

use App\Helper;
use App\Models\Department;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use Inertia\Testing\AssertableInertia;
use Spatie\SimpleExcel\SimpleExcelReader;

describe('index', function () {
    test('the index renders with the role flags the page needs', function () {
        actingAsAdmin();

        $this->get('/projects')
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('ProjectIndex')
                ->where('is_admin', true)
                ->where('is_faculty', true)
                ->has('list.data'));
    });

    test('the index exposes the download flag for the compare participants link', function () {
        actingAsStudent();
        $this->get('/projects')->assertInertia(fn(AssertableInertia $page) => $page->where('can_download', false));

        actingAsUserWithRoles('download');
        $this->get('/projects')->assertInertia(fn(AssertableInertia $page) => $page->where('can_download', true));
    });

    test('the index paginates fifteen projects per page', function () {
        actingAsStudent();
        Project::factory()->count(20)->create(['year' => Helper::buddhistYear()]);

        $this->get('/projects')
            ->assertInertia(fn(AssertableInertia $page) => $page->has('list.data', 15));
    });

    test('the index filters by the search keyword', function () {
        actingAsStudent();
        Project::factory()->create(['name' => 'Alpha camp', 'year' => Helper::buddhistYear(), 'number' => 1]);
        Project::factory()->create(['name' => 'Beta camp', 'year' => Helper::buddhistYear(), 'number' => 2]);

        $this->get('/projects?search=Alpha')
            ->assertInertia(fn(AssertableInertia $page) => $page->has('list.data', 1));
    });
});

describe('budget page', function () {
    test('is restricted to admins', function () {
        actingAsFaculty();
        $this->get('/projects/budget')->assertForbidden();

        actingAsAdmin();
        $this->get('/projects/budget')->assertOk();
    });
});

describe('year summary export', function () {
    test('exports the searched projects with only the selected columns', function () {
        actingAsStudent();
        $project = Project::factory()->create([
            'name' => 'Alpha camp', 'year' => Helper::buddhistYear(), 'number' => 1, 'advisor' => 'Dr. A', 'sdgs' => [3, 4],
        ]);
        Document::factory()->create(['project_id' => $project->id, 'tag' => 'approval', 'year' => 2568, 'number' => 12, 'number_to' => null]);
        Project::factory()->create(['name' => 'Beta camp', 'year' => Helper::buddhistYear(), 'number' => 2]);

        $response = $this->get('/projects/by_year/export?'.http_build_query([
            'search' => 'Alpha',
            'columns' => ['sdgs', 'number', 'approval_document'],
        ]))->assertOk()->assertDownload();

        $rows = SimpleExcelReader::create($response->baseResponse->getFile()->getPathname(), 'xlsx')->getRows()->all();
        expect($rows)->toBe([
            ['เลขที่' => $project->getNumber(), 'SDGs' => '3, 4', 'เอกสารขออนุมัติ' => '12/2568'],
        ]);
    });

    test('exports the background and aims when selected', function () {
        actingAsStudent();
        Project::factory()->create(['year' => Helper::buddhistYear(), 'background' => 'Some background', 'aims' => 'Some aims']);

        $response = $this->get('/projects/by_year/export?'.http_build_query(['columns' => ['aims', 'background']]))->assertOk();

        $rows = SimpleExcelReader::create($response->baseResponse->getFile()->getPathname(), 'xlsx')->getRows()->all();
        expect($rows)->toBe([
            ['หลักการและเหตุผล' => 'Some background', 'วัตถุประสงค์' => 'Some aims'],
        ]);
    });

    test('rejects unknown or missing columns', function () {
        actingAsStudent();

        $this->get('/projects/by_year/export?'.http_build_query(['columns' => ['user_id']]))->assertSessionHasErrors('columns.0');
        $this->get('/projects/by_year/export')->assertSessionHasErrors('columns');
    });
});

describe('agenda page', function () {
    test('only shows projects in the three-month-back to one-year-forward window', function () {
        actingAsStudent();
        Project::factory()->create(['name' => 'Upcoming', 'period_start' => now()->addMonth(), 'period_end' => now()->addMonth()->addDay()]);
        Project::factory()->create(['name' => 'Long past', 'period_start' => now()->subYear(), 'period_end' => now()->subYear()->addDay()]);
        Project::factory()->create(['name' => 'Far future', 'period_start' => now()->addYears(3), 'period_end' => now()->addYears(3)->addDay()]);

        $response = $this->get('/projects/agenda')->assertOk();

        $names = collect($response->viewData('page')['props']['list'])->pluck('name');
        expect($names)->toContain('Upcoming')
            ->and($names)->not->toContain('Long past')
            ->and($names)->not->toContain('Far future');
    });
});

describe('search endpoint', function () {
    test('returns at most five matches as JSON', function () {
        actingAsStudent();
        Project::factory()->count(8)->create(['name' => 'Camp project', 'year' => Helper::buddhistYear()]);

        $response = $this->get('/projects/search/Camp')->assertOk();

        expect($response->json())->toHaveCount(5);
    });
});

describe('store', function () {
    function validProjectPayload(array $overrides = []): array {
        return array_merge([
            'name' => 'ค่ายอาสาพัฒนาชนบท',
            'advisor' => 'ผศ. นพ. ทดสอบ ระบบ',
            'type' => 'once',
            'recurrence' => '0',
            'duration' => 6,
            'estimated_attendees' => '80',
            'period_start' => now()->addDays(10)->format('Y-m-d'),
            'period_end' => now()->addDays(12)->format('Y-m-d'),
            'department_id' => Department::factory()->create()->id,
            'background' => 'หลักการและเหตุผล',
            'aims' => 'เพื่อทดสอบ',
            'outcomes' => 'ผลที่คาดว่าจะได้รับ',
            'objectives' => [['goal' => 'เป้าหมาย', 'method' => 'แบบสอบถาม']],
            'expense' => [],
            'organizers' => [['student_id' => User::factory()->create()->student_id]],
        ], $overrides);
    }

    test('assigns the current Buddhist year and the next running number', function () {
        $user = actingAsStudent();
        Project::factory()->create(['year' => Helper::buddhistYear(), 'number' => 41]);

        $this->post('/projects', validProjectPayload())->assertRedirect(route('projects.index'));

        $project = Project::where('name', 'ค่ายอาสาพัฒนาชนบท')->firstOrFail();
        expect($project->year)->toBe(Helper::buddhistYear())
            ->and($project->number)->toBe(42)
            ->and($project->user_id)->toBe($user->id);
    });

    test('rejects a duplicate project name', function () {
        actingAsStudent();
        Project::factory()->create(['name' => 'ค่ายอาสาพัฒนาชนบท']);

        $this->post('/projects', validProjectPayload())
            ->assertSessionHasErrors('name');
    });

    test('rejects a missing objectives array', function () {
        actingAsStudent();

        $this->post('/projects', validProjectPayload(['objectives' => null]))
            ->assertSessionHasErrors('objectives');
    });

    test('rejects a period start more than two years in the past', function () {
        actingAsStudent();

        $this->post('/projects', validProjectPayload([
            'period_start' => now()->subYears(3)->format('Y-m-d'),
            'period_end' => now()->subYears(3)->addDay()->format('Y-m-d'),
        ]))->assertSessionHasErrors('period_start');
    });

    test('syncs organizers from student ids', function () {
        actingAsStudent();
        $organizer = User::factory()->create(['student_id' => '6532000131']);

        $this->post('/projects', validProjectPayload([
            'organizers' => [['student_id' => $organizer->student_id, 'name' => $organizer->name]],
        ]))->assertRedirect();

        $project = Project::where('name', 'ค่ายอาสาพัฒนาชนบท')->firstOrFail();
        expect($project->participants()->where('type', 'organizer')->pluck('user_id')->all())
            ->toBe([$organizer->id]);
    });
});

describe('destroy', function () {
    test('is a no-op stub that leaves the project in place', function () {
        // ProjectController::destroy() has an empty body but the route is registered.
        // Recording the behaviour so a future implementation is a deliberate change.
        $user = actingAsAdmin();
        $project = Project::factory()->create();

        $this->delete("/projects/{$project->id}")->assertOk();

        expect(Project::find($project->id))->not->toBeNull();
    });
});

describe('participants', function () {
    test('an organizer can remove a participant', function () {
        $owner = actingAsStudent();
        $project = projectWithOrganizer($owner);
        $staff = User::factory()->create();
        $participant = addParticipant($project, $staff, 'staff');

        $this->post("/projects/removeParticipant/{$participant->id}")
            ->assertRedirect();

        expect($project->participants()->where('id', $participant->id)->exists())->toBeFalse();
    });

    test('a stranger cannot add a participant', function () {
        $project = Project::factory()->create(['created_at' => now()]);
        actingAsStudent();
        $newcomer = User::factory()->create(['student_id' => '6532000131']);

        $this->post("/projects/{$project->id}/addParticipant", [
            'type' => 'staff',
            'student_ids' => [$newcomer->student_id],
        ])->assertForbidden();
    });
});

describe('advisor list endpoint', function () {
    test('returns the normalised advisor names', function () {
        actingAsStudent();
        Project::factory()->create(['advisor' => 'อาจารย์ สมชาย ประเสริฐ']);

        $this->get('/advisor-list')
            ->assertOk()
            ->assertJson(['อ.สมชาย ประเสริฐ']);
    });
});

describe('compare participants page', function () {
    test('is restricted to users with the download role', function () {
        actingAsStudent();
        $this->get('/projects/compare-participants')->assertForbidden();

        actingAsUserWithRoles('view_transcript');
        $this->get('/projects/compare-participants')->assertForbidden();

        actingAsUserWithRoles('download');
        $this->get('/projects/compare-participants')->assertOk();
    });

    test('lists each student once with their role in every selected project', function () {
        actingAsUserWithRoles('download');
        [$first, $second, $unselected] = Project::factory()->count(3)->create();
        $student = User::factory()->create(['student_id' => '6630000021']);
        $first->participants()->create(['user_id' => $student->id, 'type' => 'organizer']);
        $second->participants()->create(['user_id' => $student->id, 'type' => 'attendee']);
        $unselected->participants()->create(['user_id' => User::factory()->create()->id, 'type' => 'staff']);

        $this->get('/projects/compare-participants?'.http_build_query(['projects' => [$second->id, $first->id]]))
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('ProjectCompareParticipants')
                ->where('projects.0.id', $first->id)
                ->where('projects.1.id', $second->id)
                ->has('students', 1)
                ->where('students.0.student_id', '6630000021')
                ->where('students.0.participations', [$first->id => 'organizer', $second->id => 'attendee']));
    });

    test('sorts students by their role in the latest project', function () {
        actingAsUserWithRoles('download');
        [$older, $latest] = Project::factory()->count(2)->create();
        $notInLatest = User::factory()->create(['student_id' => '6630000011']);
        $attendee = User::factory()->create(['student_id' => '6630000012']);
        $organizer = User::factory()->create(['student_id' => '6630000013']);
        $older->participants()->create(['user_id' => $notInLatest->id, 'type' => 'organizer']);
        $latest->participants()->create(['user_id' => $attendee->id, 'type' => 'attendee']);
        $latest->participants()->create(['user_id' => $organizer->id, 'type' => 'organizer']);

        $this->get('/projects/compare-participants?'.http_build_query(['projects' => [$latest->id, $older->id]]))
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('students.0.id', $organizer->id)
                ->where('students.1.id', $attendee->id)
                ->where('students.2.id', $notInLatest->id));
    });

    test('keeps the highest-ranked role when a student is listed twice in a project', function () {
        actingAsUserWithRoles('download');
        $project = Project::factory()->create();
        $student = User::factory()->create();
        $project->participants()->create(['user_id' => $student->id, 'type' => 'attendee']);
        $project->participants()->create(['user_id' => $student->id, 'type' => 'staff']);

        $this->get('/projects/compare-participants?'.http_build_query(['projects' => [$project->id]]))
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('students.0.participations', [$project->id => 'staff']));
    });
});
