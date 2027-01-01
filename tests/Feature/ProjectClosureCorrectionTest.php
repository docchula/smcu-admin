<?php

use App\Jobs\NotifyProjectVerifyJob;
use App\Models\Project;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Queue;

function approvedProject(): Project {
    $project = Project::factory()->create();
    $project->forceFill([
        'objectives' => [['goal' => 'G', 'method' => 'M', 'result' => 'old']],
        'expense' => [['name' => 'Food', 'type' => 'ค่าอาหาร', 'source' => 'สพจ.', 'amount' => 100, 'paid' => 80]],
        'closure_submitted_at' => now()->subDays(100),
        'closure_approved_at' => now()->subDays(90),
        'closure_approved_status' => 1,
    ])->save();

    return $project;
}

function correction(Project $project): array {
    $expense = $project->expense;
    $expense[0]['paid'] = 95;

    return ['estimated_attendees' => 10, 'objectives' => $project->objectives, 'expense' => $expense, 'action' => 'yes'];
}

test('faculty can correct an approved closure without changing its status', function () {
    Queue::fake();
    $project = approvedProject();
    $submittedAt = $project->fresh()->closure_submitted_at;
    actingAsFaculty();

    $this->get("/projects/{$project->id}/closure")->assertOk();
    $this->post("/projects/{$project->id}/closure", correction($project))->assertRedirect();

    $project->refresh();
    expect($project->expense[0]['paid'])->toBe(95)
        ->and($project->closure_approved_status)->toBe(1)
        ->and($project->closure_submitted_at->eq($submittedAt))->toBeTrue()
        ->and($project->activities()->where('event', 'closure_correction')->sole()->description)->toContain('80 → 95');
    Queue::assertNotPushed(NotifyProjectVerifyJob::class);
});

test('students still cannot edit an approved closure', function () {
    $project = approvedProject();
    actingAsStudent();

    $this->get("/projects/{$project->id}/closure")->assertForbidden();
    $this->post("/projects/{$project->id}/closure", correction($project))->assertForbidden();
});

test('a correction is not saved when its history cannot be written', function () {
    $project = approvedProject();
    actingAsFaculty();
    Schema::drop('activity_log');

    $this->post("/projects/{$project->id}/closure", correction($project))->assertServerError();

    expect($project->fresh()->expense[0]['paid'])->toBe(80);
});
