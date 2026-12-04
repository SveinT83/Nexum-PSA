<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Modules\Intake\Controllers\Api\V1\IntakeWorkspaceController;
use App\Modules\Intake\Models\IntakeForm;
use App\Modules\Intake\Models\IntakeSubmission;
use App\Modules\Intake\Support\IntakeApiAccess;
use App\Modules\Intake\Support\IntakeApiPayload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class AgentIntakeRecords
{
    private const FORMS = 'nexum.intake.forms';
    private const FORM = 'nexum.intake.form';
    private const DEFAULTS = 'nexum.intake.form_defaults';
    private const SUMMARY = 'nexum.intake.summary';
    private const SUBMISSIONS = 'nexum.intake.submissions';
    private const SUBMISSION = 'nexum.intake.submission';
    private const EVENTS = 'nexum.intake.events';
    private const FILES = 'nexum.intake.attachments';
    private const DOWNLOAD = 'nexum.intake.download_attachment';

    private const ROUTES = [
        self::FORMS => ['forms', 'Find forms explicitly assigned to the customer by name or slug.'],
        self::FORM => ['forms/{form}', 'Read the customer form settings and fields, including its current revision.'],
        self::DEFAULTS => ['forms/context', 'Read the native Intake form defaults, field types and validation options.'],
        self::SUMMARY => ['context', 'Count customer forms and open submissions matched to those forms.'],
        self::SUBMISSIONS => ['submissions', 'List submission statuses and dates matched to this customer and a customer-owned form.'],
        self::SUBMISSION => ['submissions/{submission}', 'Read the status and dates of one submission under its matched customer and form.'],
        self::EVENTS => ['submissions/{submission}/events', 'Read the event types and dates for this submission.'],
        self::FILES => ['submissions/{submission}/attachments', 'List filenames, sizes and content types for this submission.'],
        self::DOWNLOAD => ['submissions/{submission}/attachments/{attachment}', 'Read an attachment from its original submission directory in chunks of up to 512 KiB. Use next_offset to continue.'],
    ];

    public static function definitions(): array
    {
        $tools = [];
        foreach (self::ROUTES as $name => [$route, $description]) {
            $fields = ['client_id' => 'id'];
            if ($name === self::FORM) {
                $fields['intake_form_id'] = 'id';
            }
            if (in_array($name, [self::SUBMISSION, self::EVENTS, self::FILES, self::DOWNLOAD], true)) {
                $fields['submission_id'] = 'id';
            }
            if ($name === self::DOWNLOAD) {
                $fields += ['attachment_id' => 'id', 'offset' => 'cursor?'];
            }
            if (in_array($name, [self::FORMS, self::SUBMISSIONS, self::EVENTS, self::FILES], true)) {
                $fields += ['after' => 'cursor?', 'limit' => 'limit?'];
            }
            if ($name === self::FORMS) {
                $fields['q'] = 'query?';
            }
            $tools[$name] = ['pack' => 'intake_records', 'principal_kinds' => ['employee'],
                'permission' => $name === self::DEFAULTS ? 'intake.manage' : 'intake.view',
                'description' => $description, 'fields' => $fields];
        }

        return $tools;
    }

    public static function nativeOperations(): array
    {
        $mappings = [];
        foreach (self::ROUTES as $name => [$route, $description]) {
            $parity = $name === self::DEFAULTS
                ? ['status' => 'verified', 'evidence' => 'AgentIntakeRecordsTest compares the complete native form defaults with the direct response.']
                : ['status' => 'partial', 'evidence' => $description];
            $mappings[$name] = ['method' => 'GET', 'path' => '/api/v1/intake/'.$route, 'parity' => $parity];
        }

        return $mappings;
    }

    private static function forms(int $client): Builder
    {
        return IntakeForm::query()->where('metadata->scope->type', IntakeForm::SCOPE_CLIENT)
            ->where(fn (Builder $form) => $form->where('metadata->scope->client_id', $client)
                ->orWhere('metadata->scope->client_id', (string) $client))
            ->whereNull('metadata->scope->campaign_key')->whereNull('metadata->scope->service_id');
    }

    private static function submissions(int $client): Builder
    {
        return IntakeSubmission::query()->where('matched_client_id', $client)
            ->whereIn('intake_form_id', self::forms($client)->select('id'));
    }

    public static function scope(string $field, int $client, int $id): IntakeForm|IntakeSubmission
    {
        $query = $field === 'intake_form_id' ? self::forms($client) : self::submissions($client);

        return $query->findOrFail($id);
    }

    public static function read(string $name, array $args, Request $request): array
    {
        $client = (int) $args['client_id'];
        Client::query()->findOrFail($client);
        IntakeApiAccess::require($request->user(), 'client.view');
        if ($name === self::DEFAULTS) {
            $native = Request::create('/api/v1/intake/forms/context');
            $native->setUserResolver($request->getUserResolver());

            return app(IntakeWorkspaceController::class)->formContext($native)->getData(true);
        }
        $forms = self::forms($client);
        $submissions = self::submissions($client);
        $formFields = ['id', 'name', 'slug', 'status', 'target_type'];
        $submissionFields = ['id', 'status', 'submitted_at', 'reviewed_at'];
        if ($name === self::SUMMARY) {
            return ['data' => ['form_count' => $forms->count(), 'open_submission_count' => $submissions
                ->whereIn('status', [IntakeSubmission::STATUS_NEW, IntakeSubmission::STATUS_ROUTING_SKIPPED])->count(),
                'statuses' => IntakeSubmission::statusLabels()]];
        }
        if ($name === self::FORMS) {
            return AgentRecordPage::read($forms, ['name', 'slug'], $args, fn ($form) => $form->only($formFields));
        }
        if ($name === self::FORM) {
            $form = $forms->findOrFail($args['intake_form_id']);

            return ['data' => Arr::only(IntakeApiPayload::form($form), [...$formFields, 'description', 'language',
                'fields', 'routing_mode', 'submit_button_label', 'allowed_mime_types', 'max_files', 'max_file_size_kb', 'revision'])];
        }
        if ($name === self::SUBMISSIONS) {
            return AgentRecordPage::read($submissions, [], $args, fn ($row) => $row->only($submissionFields));
        }
        $submission = $submissions->findOrFail($args['submission_id']);
        if ($name === self::EVENTS) {
            return AgentRecordPage::read($submission->events()->getQuery()->reorder(), [], $args,
                fn ($event) => $event->only(['id', 'type', 'created_at']));
        }
        if ($name === self::FILES) {
            return AgentRecordPage::read($submission->attachments()->getQuery(), [], $args,
                fn ($file) => Arr::only(IntakeApiPayload::attachment($file), ['id', 'submission_id', 'filename', 'content_type', 'size_bytes']));
        }
        if ($name === self::DOWNLOAD) {
            $file = $submission->attachments()->findOrFail($args['attachment_id']);
            $prefix = 'intake/submissions/'.$submission->id.'/';
            $nameOnDisk = Str::after((string) $file->path, $prefix);
            abort_unless($file->disk === 'local' && Str::startsWith($file->path, $prefix)
                && Str::isUuid(substr($nameOnDisk, 0, 36)) && substr($nameOnDisk, 36) === '-'.$file->filename
                && $file->filename !== '' && ! preg_match('~[/\\\\\x00-\x1f]~', $nameOnDisk), 404);
            $disk = Storage::disk('local');
            abort_unless($disk->exists($file->path), 404);

            return ['attachment_id' => $file->id, 'filename' => $file->original_filename ?: $file->filename,
                'checksum_sha1' => $file->checksum_sha1] + AgentFileChunk::read($disk->readStream($file->path), (int) ($args['offset'] ?? 0));
        }

        return ['data' => $submission->only($submissionFields)];
    }
}
