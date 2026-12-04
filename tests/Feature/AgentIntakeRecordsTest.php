<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Intake\Actions\StoreIntakeAttachment;
use App\Modules\Intake\Models\IntakeForm;
use App\Modules\Intake\Models\IntakeSubmission;
use App\Modules\Integration\Support\AgentIntakeRecords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AgentIntakeRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_intake_uses_staff_permissions_and_matches_both_current_form_and_submission_ownership(): void
    {
        $org = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (['intake.view', 'intake.manage', 'client.view'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('fixture', ['nexum.mcp.use'], now()->addHour());
        $native = $actor->createToken('native fixture', ['intake.forms.write'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'kind' => 'employee', 'user_id' => $actor->id,
            'organization_id' => $org, 'environment' => 'test', 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $client = Client::factory()->create();
        $foreign = Client::factory()->create();
        $call = function ($tool, $arguments = []) use ($client, $headers) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/nexum.intake.'.$tool,
                ['arguments' => $arguments + ['client_id' => $client->id]], $headers);
        };
        $makeForm = fn ($slug, $scope) => IntakeForm::create(['name' => $slug, 'slug' => $slug, 'status' => 'draft',
            'target_type' => 'review_only', 'metadata' => ['scope' => $scope]]);
        $owned = $makeForm('local-form', ['type' => 'client', 'client_id' => (string) $client->id]);
        $other = $makeForm('foreign-form', ['type' => 'client', 'client_id' => $foreign->id]);
        $makeForm('global-form', ['type' => 'global', 'client_id' => $client->id]);
        $submission = fn ($form, $customer) => IntakeSubmission::create(['intake_form_id' => $form->id,
            'matched_client_id' => $customer->id, 'status' => 'new', 'raw_payload' => ['message' => 'private text'],
            'normalized_payload' => [], 'submitted_at' => now()]);
        $local = $submission($owned, $client);
        $submission($owned, $foreign);
        $mismatch = $submission($other, $client);
        $local->events()->create(['type' => 'received', 'message' => 'private text']);
        $call('forms')->assertForbidden();
        foreach (array_keys(AgentIntakeRecords::definitions()) as $name) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'tool' => $name,
                'client_id' => $client->id, 'object_id' => 0]);
        }
        Auth::forgetGuards();
        $defaults = $this->getJson('/api/v1/intake/forms/context', ['Authorization' => 'Bearer '.$native->plainTextToken])->assertOk()->json();
        $call('form_defaults')->assertOk()->assertExactJson($defaults);
        $call('summary')->assertOk()->assertJsonPath('data.form_count', 1)->assertJsonPath('data.open_submission_count', 1);
        $call('forms')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $owned->id);
        $call('form', ['intake_form_id' => $owned->id])->assertOk()->assertJsonPath('data.slug', 'local-form')->assertJsonMissingPath('data.submissions_count');
        $call('submissions')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $local->id);
        $target = ['submission_id' => $local->id];
        $call('submission', $target)->assertOk()->assertJsonMissingPath('data.raw_payload');
        $call('events', $target)->assertOk()->assertJsonPath('items.0.type', 'received')->assertJsonMissingPath('items.0.message');
        $call('attachments', $target)->assertOk()->assertJsonCount(0, 'items');
        Storage::fake('local');
        $field = $owned->fields()->create(['key' => 'note', 'label' => 'Attachment', 'field_type' => 'file']);
        $file = app(StoreIntakeAttachment::class)->handle($local, $field, UploadedFile::fake()->createWithContent('note.txt', 'sample'));
        $download = $target + ['attachment_id' => $file->id];
        $call('download_attachment', $download)->assertOk()->assertJsonPath('content_base64', base64_encode('sample'));
        $call('download_attachment', $download + ['offset' => 2])->assertOk()->assertJsonPath('content_base64', base64_encode('mple'));
        $call('download_attachment', $download + ['offset' => 99])->assertUnprocessable();
        $file->update(['path' => str_replace('/'.$local->id.'/', '/'.$mismatch->id.'/', $file->path)]);
        $call('download_attachment', $download)->assertNotFound();
        $call('submission', ['submission_id' => $mismatch->id])->assertNotFound();
        $call('form', ['intake_form_id' => $other->id])->assertNotFound();
        $call('form', ['client_id' => $foreign->id, 'intake_form_id' => $other->id])->assertForbidden();
        $owned->update(['metadata' => ['scope' => ['type' => 'client', 'client_id' => $foreign->id]]]);
        $call('events', $target)->assertNotFound();
        $actor->revokePermissionTo('client.view');
        $call('forms')->assertForbidden();
    }
}
