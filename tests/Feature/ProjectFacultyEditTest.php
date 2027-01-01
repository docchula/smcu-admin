<?php

use App\Models\Project;
use Illuminate\Support\Facades\Schema;

function editableProject(): Project {
    $project = Project::factory()->create();
    $project->forceFill([
        'name' => 'Project name', 'advisor' => 'ผศ. ทดสอบ ระบบ', 'type' => 'once', 'recurrence' => '1',
        'background' => 'b', 'aims' => 'a', 'department_id' => 1,
        'period_start' => now()->subDays(130)->toDateString(), 'period_end' => now()->subDays(120)->toDateString(),
        'objectives' => [['goal' => 'G', 'method' => 'M']],
        'expense' => [['name' => 'Food', 'type' => 'ค่าอาหาร', 'source' => 'สพจ.', 'amount' => 100, 'paid' => 80]],
        'closure_submitted_at' => now()->subDays(100),
        'closure_approved_at' => now()->subDays(90),
        'closure_approved_status' => 1,
    ])->save();

    return $project->fresh();
}

// What the edit page sends back
function editPayload(Project $project, ?int $amount = null): array {
    $data = array_intersect_key($project->fresh()->castDateAsDateString()->toArray(), array_flip([
        'name', 'advisor', 'department_id', 'type', 'recurrence', 'period_start', 'period_end', 'background', 'aims',
        'outcomes', 'duration', 'estimated_attendees', 'sdgs', 'objectives', 'expense',
    ]));
    $data['organizers'] = [['student_id' => '6000000000']];
    if ($amount) {
        $data['expense'][0]['amount'] = $amount;
    }

    return $data;
}

test('faculty budget edits after approval are logged', function () {
    $project = editableProject();
    actingAsFaculty();

    $this->put("/projects/{$project->id}", editPayload($project, 150))->assertSessionHasNoErrors()->assertRedirect();

    $log = $project->activities()->where('event', 'faculty_edit')->sole();
    expect($log->description)->toContain('100 → 150')->not->toContain('วันเริ่ม')
        ->and($project->fresh()->expense[0]['paid'])->toBe(80);
});

test('saving without changes adds no history', function () {
    $project = editableProject();
    actingAsFaculty();

    $this->put("/projects/{$project->id}", editPayload($project))->assertSessionHasNoErrors();

    expect($project->activities()->where('event', 'faculty_edit')->count())->toBe(0);
});

test('a faculty edit is not saved when its history cannot be written', function () {
    $project = editableProject();
    actingAsFaculty();
    $payload = editPayload($project, 150);
    Schema::drop('activity_log');

    $this->put("/projects/{$project->id}", $payload)->assertServerError();

    expect($project->fresh()->expense[0]['amount'])->toBe(100);
});
