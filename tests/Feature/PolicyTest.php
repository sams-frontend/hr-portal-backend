<?php

use App\Models\Policy;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(DatabaseTruncation::class);

beforeEach(function () {
    $this->seed();
    Policy::query()->delete(); // the migration adds the original policies
    Storage::fake('local');
    $this->admin = User::where('role_id', 2)->firstOrFail();
    $this->withHeaders(['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->admin), 'Accept' => 'application/json']);
});

function policyFile(string $name = 'leave.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n{$name}");
}

it('adds a policy with a document that employees can list and download', function () {
    $id = $this->post('/api/policies', ['title' => 'Leave Policy', 'is_highlighted' => '1', 'file' => policyFile()])
        ->assertCreated()->assertJsonPath('data.file_name', 'leave.pdf')->assertJsonPath('data.is_highlighted', true)
        ->assertJsonMissingPath('data.file_path')->json('data.id');

    $this->admin->forceFill(['role_id' => 3])->save();
    $this->get('/api/policies')->assertOk()->assertJsonPath('data.0.title', 'Leave Policy');
    $file = $this->get("/api/policies/{$id}/file")->assertOk()->assertDownload('leave.pdf');
    expect($file->streamedContent())->toContain('leave.pdf');
});

it('updates only the fields sent and replaces the document', function () {
    $id = $this->post('/api/policies', ['title' => 'Old', 'description' => 'Text', 'file' => policyFile('v1.pdf')])->json('data.id');
    $old = Policy::find($id)->file_path;

    $this->post("/api/policies/{$id}", ['title' => 'New'])->assertOk()
        ->assertJsonPath('data.description', 'Text')->assertJsonPath('data.file_name', 'v1.pdf');
    $this->post("/api/policies/{$id}", ['file' => policyFile('v2.pdf')])->assertOk()
        ->assertJsonPath('data.title', 'New')->assertJsonPath('data.file_name', 'v2.pdf');
    Storage::disk('local')->assertMissing($old);
    Storage::disk('local')->assertExists(Policy::find($id)->file_path);

    $this->post("/api/policies/{$id}", ['remove_file' => '1'])->assertOk()->assertJsonPath('data.file_name', null);
    expect(Storage::disk('local')->allFiles('policies'))->toBe([]);
    $this->get("/api/policies/{$id}/file")->assertNotFound()->assertJsonPath('message', 'This policy has no document');
});

it('rejects incomplete policies and wrong files', function () {
    $this->post('/api/policies', ['description' => 'x'])->assertStatus(422)->assertJsonStructure(['errors' => ['title']]);
    $this->post('/api/policies', ['title' => 'x'])->assertStatus(422)->assertJsonPath('errors.description.0', 'Add a description or a file.');
    $this->post('/api/policies', ['title' => 'x', 'file' => UploadedFile::fake()->create('run.exe', 1)])->assertStatus(422)->assertJsonStructure(['errors' => ['file']]);
    expect(Policy::count())->toBe(0);

    $id = $this->post('/api/policies', ['title' => 'x', 'file' => policyFile()])->json('data.id');
    $this->post("/api/policies/{$id}", ['remove_file' => 1])->assertStatus(422);
    $this->post("/api/policies/{$id}", ['title' => ''])->assertStatus(422);
    expect(Policy::find($id)->file_name)->toBe('leave.pdf');
});

it('deletes a policy with its document', function () {
    $id = $this->post('/api/policies', ['title' => 'x', 'file' => policyFile()])->json('data.id');

    $this->delete("/api/policies/{$id}")->assertOk();
    $this->delete("/api/policies/{$id}")->assertNotFound();
    expect(Policy::count())->toBe(0)->and(Storage::disk('local')->allFiles('policies'))->toBe([]);
});

it('lets only admins change policies, and only logged-in people read them', function () {
    $policy = Policy::create(['title' => 'x', 'description' => 'y']);
    $this->admin->forceFill(['role_id' => 3])->save();

    $this->post('/api/policies', ['title' => 'a', 'description' => 'b'])->assertForbidden();
    $this->post("/api/policies/{$policy->id}", ['title' => 'a'])->assertForbidden();
    $this->delete("/api/policies/{$policy->id}")->assertForbidden()->assertJsonPath('message', 'Only an Admin can manage company policies');
    expect(Policy::count())->toBe(1);

    $this->flushHeaders()->getJson('/api/policies')->assertStatus(401);
    $this->getJson("/api/policies/{$policy->id}/file")->assertStatus(401);
});
