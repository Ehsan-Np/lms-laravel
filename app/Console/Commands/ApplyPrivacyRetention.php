<?php

namespace App\Console\Commands;

use App\Models\FamilyDocument;
use App\Models\OrganizationRetentionPolicy;
use App\Services\AuditLogger;
use App\Services\PrivateFilePruneQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ApplyPrivacyRetention extends Command
{
    protected $signature = 'privacy:retention
        {--execute : Perform permanent deletion; default is a read-only dry run}
        {--confirm= : Must equal PRIVACY-RETENTION-EXECUTION to permit deletion}
        {--batch=100 : Maximum records per batch}';

    protected $description = 'Report or apply approved retention rules to soft-deleted non-sensitive family documents and messages in conversations not linked to a student.';

    public function handle(PrivateFilePruneQueue $fileQueue, AuditLogger $audit): int
    {
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT);
        if ($batch === false || $batch < 1 || $batch > 1000) {
            $this->error('Batch must be an integer from 1 to 1000.');

            return self::INVALID;
        }

        $policies = OrganizationRetentionPolicy::query()->with('organization:id,name')->orderBy('organization_id')->get();
        $rows = [];
        $eligiblePolicies = $policies->filter(fn (OrganizationRetentionPolicy $policy) => $policy->approved_for_permanent_deletion);
        foreach ($policies as $policy) {
            $approved = (bool) $policy->approved_for_permanent_deletion;
            foreach ([
                ['soft-deleted non-sensitive family documents', 'family_documents_days', true],
                ['soft-deleted messages in non-student conversations without moderation reports', 'deleted_messages_days', false],
            ] as [$label, $column, $documents]) {
                $days = $policy->{$column};
                $query = $documents ? FamilyDocument::onlyTrashed()->where('organization_id', $policy->organization_id)
                    ->whereIn('document_type', ['identity', 'birth_certificate', 'guardianship', 'address']) : DB::table('messages')->whereNotNull('messages.deleted_at')
                    ->whereExists(fn ($q) => $q->selectRaw('1')->from('conversations')->whereColumn('conversations.id', 'messages.conversation_id')->where('conversations.organization_id', $policy->organization_id)->whereNull('conversations.student_id'));
                if ($days === null || ! $approved) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->where('deleted_at', '<=', now()->subDays($days))
                        ->where(fn ($q) => $q->whereNull('retention_hold_until')->orWhere('retention_hold_until', '<=', now()));
                    if (! $documents) {
                        $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('message_reports')->whereColumn('message_reports.message_id', 'messages.id'));
                    }
                }
                $rows[] = [
                    $policy->organization?->name ?? $policy->organization_id,
                    $label,
                    (clone $query)->count(),
                    $documents ? (int) (clone $query)->sum('size_bytes') : '—',
                    $days === null ? 'غیرفعال: بدون دوره' : ($approved ? "{$days} days; approved; legal holds respected" : "{$days} days; NOT approved"),
                ];
            }
        }
        $this->table(['School/organization', 'Category', 'Eligible', 'Private bytes', 'Policy'], $rows ?: [['—', '—', 0, '—', 'No school retention policy configured']]);
        $queuedBefore = DB::table('attachment_prune_queue')->count();
        $this->line("Private-file deletion queue currently contains {$queuedBefore} item(s).");

        if (! $this->option('execute')) {
            $this->info('Dry run only. No records or files were changed.');

            return self::SUCCESS;
        }
        if ($this->option('confirm') !== 'PRIVACY-RETENTION-EXECUTION') {
            $this->error('Permanent deletion is gated. Re-run with --confirm=PRIVACY-RETENTION-EXECUTION after policy approval and backup verification.');

            return self::FAILURE;
        }
        if ($eligiblePolicies->isEmpty()) {
            $this->warn('No organization has an approved retention policy; nothing to delete.');

            return self::SUCCESS;
        }

        $deletedDocuments = 0;
        $deletedMessages = 0;
        $failed = 0;
        foreach ($eligiblePolicies as $policy) {
            $orgId = $policy->organization_id;
            $orgDeletedDocuments = 0;
            $orgDeletedMessages = 0;
            $docDays = $policy->family_documents_days;
            if ($docDays !== null) {
                $docQuery = FamilyDocument::onlyTrashed()->where('organization_id', $orgId)
                    ->whereIn('document_type', ['identity', 'birth_certificate', 'guardianship', 'address'])
                    ->where('deleted_at', '<=', now()->subDays($docDays))
                    ->where(fn ($q) => $q->whereNull('retention_hold_until')->orWhere('retention_hold_until', '<=', now()));
                $docQuery->orderBy('id')->chunkById($batch, function ($documents) use (&$deletedDocuments, &$orgDeletedDocuments, &$failed, $docDays, $orgId) {
                    foreach ($documents as $document) {
                        try {
                            $deleted = DB::transaction(function () use ($document, $docDays, $orgId) {
                                $locked = FamilyDocument::withTrashed()->where('organization_id', $orgId)->whereKey($document->id)->lockForUpdate()->first();
                                if (! $locked || ! $locked->trashed() || $locked->deleted_at->gt(now()->subDays($docDays)) || ($locked->retention_hold_until && $locked->retention_hold_until->isFuture())) {
                                    return false;
                                }
                                if ($locked->disk_path !== '') {
                                    DB::table('attachment_prune_queue')->insert(['id' => (string) Str::ulid(), 'attachment_id' => $locked->id, 'disk_path' => $locked->disk_path, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
                                }
                                $locked->forceDelete();

                                return true;
                            }, 3);
                            if ($deleted) {
                                $deletedDocuments++;
                                $orgDeletedDocuments++;
                            }
                        } catch (Throwable $error) {
                            $failed++;
                            logger()->warning('Privacy retention could not remove a family document', ['document_id' => $document->id, 'exception' => get_class($error)]);
                        }
                    }
                });
            }

            $messageDays = $policy->deleted_messages_days;
            if ($messageDays !== null) {
                $messageQuery = DB::table('messages')->whereNotNull('messages.deleted_at')
                    ->whereExists(fn ($q) => $q->selectRaw('1')->from('conversations')->whereColumn('conversations.id', 'messages.conversation_id')->where('conversations.organization_id', $orgId)->whereNull('conversations.student_id'))
                    ->where('messages.deleted_at', '<=', now()->subDays($messageDays))
                    ->where(fn ($q) => $q->whereNull('retention_hold_until')->orWhere('retention_hold_until', '<=', now()))
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('message_reports')->whereColumn('message_reports.message_id', 'messages.id'));
                $messageQuery->select('messages.*')->orderBy('messages.id')->chunkById($batch, function ($messages) use (&$deletedMessages, &$orgDeletedMessages, &$failed, $messageDays, $orgId) {
                    foreach ($messages as $message) {
                        try {
                            $deleted = DB::transaction(function () use ($message, $messageDays, $orgId) {
                                $locked = DB::table('messages')->where('id', $message->id)
                                    ->whereExists(fn ($q) => $q->selectRaw('1')->from('conversations')->whereColumn('conversations.id', 'messages.conversation_id')->where('conversations.organization_id', $orgId)->whereNull('conversations.student_id'))
                                    ->lockForUpdate()->first();
                                if (! $locked || ! $locked->deleted_at || now()->parse($locked->deleted_at)->gt(now()->subDays($messageDays))) {
                                    return false;
                                }
                                if ($locked->retention_hold_until && now()->parse($locked->retention_hold_until)->isFuture()) {
                                    return false;
                                }
                                if (DB::table('message_reports')->where('message_id', $locked->id)->exists()) {
                                    return false;
                                }
                                $attachmentIds = json_decode((string) $locked->attachments, true) ?: [];
                                foreach (array_unique(array_filter($attachmentIds, 'is_string')) as $attachmentId) {
                                    $attachment = DB::table('attachments')->where('id', $attachmentId)->where('conversation_id', $locked->conversation_id)->whereNull('assignment_submission_id')->whereNull('course_lesson_id')->first();
                                    if (! $attachment) {
                                        continue;
                                    }
                                    $stillReferenced = DB::table('messages')->where('id', '!=', $locked->id)->whereJsonContains('attachments', $attachmentId)->exists();
                                    if ($stillReferenced) {
                                        continue;
                                    }
                                    DB::table('attachment_prune_queue')->insert(['id' => (string) Str::ulid(), 'attachment_id' => $attachment->id, 'disk_path' => $attachment->disk_path, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
                                    DB::table('attachments')->where('id', $attachment->id)->delete();
                                }
                                DB::table('messages')->where('id', $locked->id)->delete();

                                return true;
                            }, 3);
                            if ($deleted) {
                                $deletedMessages++;
                                $orgDeletedMessages++;
                            }
                        } catch (Throwable $error) {
                            $failed++;
                            logger()->warning('Privacy retention could not remove a soft-deleted message', ['message_id' => $message->id, 'exception' => get_class($error)]);
                        }
                    }
                });
            }
            $audit->record('privacy.retention.executed', $orgId, $policy, [
                'family_documents_deleted' => $orgDeletedDocuments,
                'deleted_messages_removed' => $orgDeletedMessages,
                'policy_approved_at' => $policy->approved_at?->toIso8601String(),
            ]);
        }

        [$filesDeleted, $fileFailures] = $fileQueue->process();
        $this->info("Removed {$deletedDocuments} already-soft-deleted family document record(s) and {$deletedMessages} already-soft-deleted message(s); {$filesDeleted} private file(s) deleted; {$fileFailures} file(s) remain queued for retry; {$failed} record operation(s) failed.");

        return ($failed || $fileFailures) ? self::FAILURE : self::SUCCESS;
    }
}
