<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AssignmentSubmission;
use App\Models\Attachment;
use App\Models\Classroom;
use App\Models\Conversation;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\FamilyGuardian;
use App\Models\Message;
use App\Models\MessageReport;
use App\Models\Note;
use App\Models\OrganizationMembership;
use App\Models\Reminder;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\AnnouncementPublisher;
use App\Services\AuditLogger;
use App\Services\NotificationDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CommunicationController extends Controller
{
    public function announcements(Request $request)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $roles = $membership?->role_key ? [$membership->role_key] : [];
        if (in_array($membership?->role_key, ['organization_admin', 'school_manager', 'teacher', 'staff', 'finance'], true)) {
            $roles[] = 'staff';
        }
        $query = Announcement::where('organization_id', $org->id)->where('status', 'published');
        if (! $request->user()->is_platform_admin) {
            $query->where(function ($q) use ($roles) {
                $q->whereNull('audience');
                foreach (array_unique($roles) as $role) {
                    $q->orWhereJsonContains('audience', $role);
                }
            });
        }

        return $query->latest('published_at')->paginate(20);
    }

    public function managedAnnouncements(Request $request)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $canManage = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('comms.manage') ?? false);
        abort_unless($canManage || ($membership?->hasPermission('comms.publish') ?? false), 403, 'دسترسی مدیریت اعلان‌ها لازم است.');
        $filters = $request->validate(['status' => 'nullable|in:draft,scheduled,published,cancelled']);
        $query = Announcement::where('organization_id', $org->id);
        if (! $canManage) {
            $query->where('author_id', $request->user()->id);
        }if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->latest()->paginate(30);
    }

    public function updateAnnouncement(Request $request, string $announcementId, AuditLogger $audit, NotificationDispatcher $dispatcher)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $announcement = Announcement::where('organization_id', $org->id)->whereKey($announcementId)->firstOrFail();
        $canManage = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('comms.manage') ?? false);
        abort_unless($canManage || ($announcement->author_id === $request->user()->id && ($membership?->hasPermission('comms.publish') ?? false)), 403);
        abort_unless(in_array($announcement->status, ['draft', 'scheduled'], true), 409, 'اعلان منتشرشده قابل ویرایش نیست.');
        $data = $request->validate(['title' => 'required|string|max:200', 'body' => 'required|string|max:10000', 'audience' => 'required|array|min:1', 'audience.*' => 'in:student,guardian,teacher,staff', 'channels' => 'sometimes|nullable|array', 'channels.*' => 'in:in_app,bot,sms', 'scheduled_at' => 'nullable|date']);
        $status = empty($data['scheduled_at']) || now()->greaterThanOrEqualTo($data['scheduled_at']) ? 'published' : 'scheduled';
        $announcement->update([...$data, 'status' => $status, 'published_at' => $status === 'published' ? now() : null]);
        $audit->record('announcement.updated', $org->id, $announcement, ['status' => $status, 'changed_fields' => array_keys($data)]);
        if ($status === 'published') {
            $this->notifyAudience($announcement, $dispatcher);
        }

        return response()->json(['announcement' => $announcement->fresh()]);
    }

    public function deleteAnnouncement(Request $request, string $announcementId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $announcement = Announcement::where('organization_id', $org->id)->whereKey($announcementId)->firstOrFail();
        $canManage = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('comms.manage') ?? false);
        abort_unless($canManage || ($announcement->author_id === $request->user()->id && ($membership?->hasPermission('comms.publish') ?? false)), 403);
        abort_unless(in_array($announcement->status, ['draft', 'scheduled'], true), 409, 'اعلان منتشرشده قابل حذف نیست.');
        $announcement->delete();
        $audit->record('announcement.deleted', $org->id, $announcement, ['previous_status' => $announcement->status]);

        return response()->json(['status' => 'deleted']);
    }

    public function createAnnouncement(Request $request, AuditLogger $audit, NotificationDispatcher $dispatcher)
    {
        $org = $request->attributes->get('organization');
        $this->requirePermission($request, 'comms.publish');
        $data = $request->validate(['title' => 'required|string|max:200', 'body' => 'required|string|max:10000', 'audience' => 'required|array|min:1', 'audience.*' => 'in:student,guardian,teacher,staff', 'channels' => 'sometimes|array', 'channels.*' => 'in:in_app,bot,sms', 'scheduled_at' => 'nullable|date']);
        $status = empty($data['scheduled_at']) || now()->greaterThanOrEqualTo($data['scheduled_at']) ? 'published' : 'scheduled';
        $announcement = Announcement::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'author_id' => $request->user()->id, 'title' => $data['title'], 'body' => $data['body'], 'audience' => $data['audience'], 'channels' => $data['channels'] ?? null, 'status' => $status, 'scheduled_at' => $data['scheduled_at'] ?? null, 'published_at' => $status === 'published' ? now() : null]);
        $audit->record('announcement.created', $org->id, $announcement, ['status' => $status, 'audience' => $data['audience']]);
        if ($status === 'published') {
            $this->notifyAudience($announcement, $dispatcher);
        }

        return response()->json(['announcement' => $announcement], 201);
    }

    public function conversations(Request $request)
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $role = $request->attributes->get('membership')?->role_key;
        $query = $user->is_platform_admin ? Conversation::where('conversations.organization_id', $org->id) : $user->conversations()->where('conversations.organization_id', $org->id);
        if ($role === 'guardian') {
            $familyIds = FamilyGuardian::where('user_id', $user->id)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->pluck('family_id');
            $studentIds = Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereIn('family_id', $familyIds)->pluck('id');
            $query->whereNull('conversations.classroom_id')->where(fn ($q) => $q->whereNull('conversations.student_id')->orWhereIn('conversations.student_id', $studentIds));
        } elseif ($role === 'student') {
            $studentIds = Student::where('organization_id', $org->id)->where('user_id', $user->id)->where('registration_status', 'active')->pluck('id');
            $classroomIds = StudentEnrollment::where('organization_id', $org->id)->whereIn('student_id', $studentIds)->where('status', 'active')->where(fn ($q) => $q->whereNull('starts_on')->orWhereDate('starts_on', '<=', today()))->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()))->whereHas('classroom', fn ($q) => $q->where('organization_id', $org->id)->where('status', 'active'))->pluck('classroom_id')->filter()->unique();
            $query->where(fn ($q) => $q->whereNull('conversations.student_id')->orWhereIn('conversations.student_id', $studentIds))->where(fn ($q) => $q->whereNull('conversations.classroom_id')->orWhereIn('conversations.classroom_id', $classroomIds));
        } elseif ($role === 'teacher') {
            $classroomIds = Classroom::where('organization_id', $org->id)->where('status', 'active')->whereHas('teachers', fn ($q) => $q->where('users.id', $user->id)->whereHas('memberships', fn ($m) => $m->where('organization_id', $org->id)->where('role_key', 'teacher')->activeAt()))->pluck('id');
            $query->where(fn ($q) => $q->whereNull('conversations.classroom_id')->orWhereIn('conversations.classroom_id', $classroomIds));
        }

        return $query->with(['latestMessage.sender', 'members:id,name'])->orderByDesc('updated_at')->paginate(30);
    }

    public function eligibleConversationMembers(Request $request)
    {
        $org = $request->attributes->get('organization');
        $role = $request->attributes->get('membership')?->role_key;
        $studentInitiator = $role === 'student' && Student::where('organization_id', $org->id)->where('user_id', $request->user()->id)->where('registration_status', 'active')->exists();
        abort_unless($studentInitiator || $this->canStartConversations($request), 403, 'ساخت گفت‌وگو مجاز نیست.');
        $filters = $request->validate(['q' => 'sometimes|nullable|string|max:120']);
        if ($studentInitiator) {
            $ids = $this->studentConversationTargetIds($request);
        } else {
            $membershipIds = $this->activeMemberships($org->id)->pluck('user_id');
            $studentIds = Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereNotNull('user_id')->pluck('user_id');
            $guardianIds = FamilyGuardian::whereNotNull('user_id')->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->pluck('user_id');
            $ids = $membershipIds->merge($studentIds)->merge($guardianIds)->unique()->reject(fn ($id) => $id === $request->user()->id)->values();
        }
        $users = User::whereIn('id', $ids)->where('status', 'active')->when(! empty($filters['q']), fn ($q) => $q->where('name', 'like', '%'.trim($filters['q']).'%'))->orderBy('name')->paginate(50, ['id', 'name']);
        $pageIds = $users->getCollection()->pluck('id');
        $roles = $this->activeMemberships($org->id)->whereIn('user_id', $pageIds)->get(['user_id', 'role_key'])->groupBy('user_id');
        $students = Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereIn('user_id', $pageIds)->pluck('user_id')->flip();
        $guardians = FamilyGuardian::whereIn('user_id', $pageIds)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->pluck('user_id')->flip();
        $users->getCollection()->transform(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'roles' => array_values(array_unique(array_merge($roles->get($u->id, collect())->pluck('role_key')->all(), $students->has($u->id) ? ['student'] : [], $guardians->has($u->id) ? ['guardian'] : [])))]);

        return response()->json($users)->header('Cache-Control', 'no-store, private');
    }

    public function createConversation(Request $request, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $data = $request->validate(['title' => 'nullable|string|max:200', 'type' => 'sometimes|in:direct,group,student_support', 'student_id' => 'nullable|ulid', 'participant_ids' => 'required|array|min:1|max:30', 'participant_ids.*' => 'required|ulid|distinct']);
        $this->assertCanStartConversations($request);
        $studentInitiator = $request->attributes->get('membership')?->role_key === 'student';
        if ($studentInitiator) {
            abort_if(! empty($data['student_id']) || ($data['type'] ?? 'direct') === 'student_support', 422, 'دانش‌آموز فقط می‌تواند گفت‌وگوی مستقیم یا گروهی بسازد.');
            $this->assertStudentConversationTargets($request, $data['participant_ids']);
        }
        if (! empty($data['student_id'])) {
            Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereKey($data['student_id'])->firstOrFail();
        }
        $ids = array_values(array_unique(array_merge([$request->user()->id], $data['participant_ids'])));
        $eligible = $this->activeMemberships($org->id)->whereIn('user_id', $ids)->pluck('user_id')->all();
        $studentIds = Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereIn('user_id', $ids)->pluck('user_id')->filter()->all();
        $guardianIds = FamilyGuardian::whereIn('user_id', $ids)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->pluck('user_id')->all();
        $activeUsers = User::whereIn('id', $ids)->where('status', 'active')->pluck('id')->all();
        abort_unless(count(array_unique(array_merge($eligible, $studentIds, $guardianIds))) === count($ids) && count($activeUsers) === count($ids), 422, 'همه‌ی اعضا باید حساب کاربری فعال و مجاز در همین سازمان داشته باشند.');
        $classroomId = $this->assertConversationClassScope($request, $ids);
        $conversation = DB::transaction(function () use ($org, $request, $data, $ids, $classroomId) {
            $conversation = Conversation::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'type' => $data['type'] ?? (count($ids) > 2 ? 'group' : 'direct'), 'title' => $data['title'] ?? null, 'student_id' => $data['student_id'] ?? null, 'classroom_id' => $classroomId, 'created_by' => $request->user()->id]);
            foreach ($ids as $id) {
                $conversation->members()->attach($id, ['member_role' => $id === $request->user()->id ? 'owner' : 'member']);
            }

            return $conversation;
        }, 3);
        $audit->record('chat.conversation_created', $org->id, $conversation, ['member_count' => count($ids)]);

        return response()->json(['conversation' => $conversation->load('members:id,name')], 201);
    }

    public function addConversationMembers(Request $request, string $conversationId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $conversation = Conversation::where('organization_id', $org->id)->whereKey($conversationId)->firstOrFail();
        $this->authorizeConversationManager($request, $conversation);
        $data = $request->validate(['participant_ids' => 'required|array|min:1|max:30', 'participant_ids.*' => 'required|ulid|distinct']);
        if ($request->attributes->get('membership')?->role_key === 'student') {
            $this->assertStudentConversationTargets($request, $data['participant_ids']);
        }$ids = array_values(array_diff(array_unique($data['participant_ids']), [$request->user()->id]));
        $memberships = $this->activeMemberships($org->id)->whereIn('user_id', $ids)->pluck('user_id')->all();
        $students = Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereIn('user_id', $ids)->pluck('user_id')->filter()->all();
        $guardians = FamilyGuardian::whereIn('user_id', $ids)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->pluck('user_id')->all();
        $activeUsers = User::whereIn('id', $ids)->where('status', 'active')->pluck('id')->all();
        abort_unless(count(array_unique(array_merge($memberships, $students, $guardians))) === count($ids) && count($activeUsers) === count($ids), 422, 'همه‌ی اعضا باید حساب کاربری فعال و مجاز در همین سازمان داشته باشند.');
        $added = DB::transaction(function () use ($conversation, $ids, $request, $org) {
            $locked = Conversation::where('organization_id', $org->id)->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $this->authorizeConversationManager($request, $locked);
            $memberships = $this->activeMemberships($org->id)->whereIn('user_id', $ids)->pluck('user_id')->all();
            $students = Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereIn('user_id', $ids)->pluck('user_id')->filter()->all();
            $guardians = FamilyGuardian::whereIn('user_id', $ids)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->pluck('user_id')->all();
            $activeUsers = User::whereIn('id', $ids)->where('status', 'active')->pluck('id')->all();
            abort_unless(count(array_unique(array_merge($memberships, $students, $guardians))) === count($ids) && count($activeUsers) === count($ids), 422, 'همه‌ی اعضا باید حساب کاربری فعال و مجاز در همین سازمان داشته باشند.');
            $currentIds = $locked->members()->pluck('users.id');
            $allMembers = $currentIds->merge($ids)->merge([$request->user()->id])->unique()->values()->all();
            $classroomId = $this->assertConversationClassScope($request, $allMembers, $locked->classroom_id);
            if (! $locked->classroom_id && $classroomId) {
                $locked->update(['classroom_id' => $classroomId]);
            }$existing = $locked->members()->whereIn('users.id', $ids)->pluck('users.id')->all();
            $attach = [];
            foreach (array_diff($ids, $existing) as $id) {
                $attach[$id] = ['member_role' => 'member'];
            }if ($attach) {
                $locked->members()->attach($attach);
            }

            return count($attach);
        }, 3);
        $conversation->refresh()->load('members:id,name');
        $audit->record('chat.members_added', $org->id, $conversation, ['added_count' => $added]);

        return response()->json(['conversation' => $conversation, 'added_count' => $added]);
    }

    public function transferConversationOwnership(Request $request, string $conversationId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $conversation = Conversation::where('organization_id', $org->id)->whereKey($conversationId)->firstOrFail();
        $this->authorizeConversationManager($request, $conversation);
        $targetId = $request->validate(['user_id' => 'required|ulid'])['user_id'];
        abort_unless($conversation->members()->where('users.id', $targetId)->exists(), 422, 'مالک جدید باید عضو فعلی گفتگو باشد.');
        abort_if($targetId === $conversation->created_by, 422, 'این کاربر مالک فعلی گفتگو است.');
        $updated = DB::transaction(function () use ($conversation, $request, $targetId) {
            $locked = Conversation::where('organization_id', $conversation->organization_id)->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $this->authorizeConversationManager($request, $locked);
            abort_unless($locked->members()->where('users.id', $targetId)->exists(), 409, 'عضویت کاربر تغییر کرده است؛ صفحه را تازه کنید.');
            $previous = $locked->created_by;
            $locked->members()->updateExistingPivot($previous, ['member_role' => 'member']);
            $locked->members()->updateExistingPivot($targetId, ['member_role' => 'owner']);
            $locked->update(['created_by' => $targetId]);

            return ['conversation' => $locked->fresh()->load('members:id,name'), 'previous_owner_id' => $previous];
        }, 3);
        $audit->record('chat.owner_transferred', $org->id, $updated['conversation'], ['previous_owner_id' => $updated['previous_owner_id'], 'new_owner_id' => $targetId]);

        return response()->json(['conversation' => $updated['conversation'], 'previous_owner_id' => $updated['previous_owner_id']]);
    }

    public function leaveConversation(Request $request, string $conversationId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $result = DB::transaction(function () use ($request, $conversationId, $org) {
            $conversation = Conversation::where('organization_id', $org->id)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            abort_unless($conversation->members()->where('users.id', $request->user()->id)->exists(), 403);
            abort_if($conversation->created_by === $request->user()->id, 409, 'مالک گفتگو باید ابتدا مالکیت را به عضو دیگری منتقل کند.');
            $conversation->members()->detach($request->user()->id);

            return ['conversation' => $conversation, 'remaining_member_count' => $conversation->members()->count()];
        }, 3);
        $audit->record('chat.member_left', $org->id, $result['conversation'], ['remaining_member_count' => $result['remaining_member_count']]);

        return response()->json(['status' => 'left', 'conversation_id' => $result['conversation']->id]);
    }

    public function removeConversationMember(Request $request, string $conversationId, string $userId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $conversation = DB::transaction(function () use ($request, $conversationId, $userId, $org) {
            $conversation = Conversation::where('organization_id', $org->id)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            $this->authorizeConversationManager($request, $conversation);
            abort_if($userId === $conversation->created_by, 409, 'مالک گفتگو را نمی‌توان حذف کرد.');
            $conversation->members()->where('users.id', $userId)->firstOrFail();
            $conversation->members()->detach($userId);

            return $conversation->fresh()->load('members:id,name');
        }, 3);
        $audit->record('chat.member_removed', $org->id, $conversation, ['removed_user_id' => $userId]);

        return response()->json(['conversation' => $conversation, 'removed_user_id' => $userId]);
    }

    public function messages(Request $request, string $conversationId)
    {
        $conversation = Conversation::where('organization_id', $request->attributes->get('organization')->id)->whereKey($conversationId)->firstOrFail();
        abort_unless($this->canAccessConversation($request, $conversation), 403);
        $filters = $request->validate(['q' => 'sometimes|nullable|string|max:200']);
        $query = $conversation->messages()->with('sender:id,name');
        if (! empty($filters['q'])) {
            $query->where('body', 'like', '%'.$filters['q'].'%');
        }$page = $query->latest()->paginate(50);
        $orgId = $request->attributes->get('organization')->id;
        $page->getCollection()->transform(function ($message) use ($orgId, $conversation) {
            $ids = $message->attachments ?? [];
            $message->setAttribute('attachment_files', $ids ? Attachment::where('organization_id', $orgId)->where('conversation_id', $conversation->id)->whereIn('id', $ids)->get(['id', 'original_name', 'mime_type', 'size_bytes'])->map(fn ($f) => ['id' => $f->id, 'name' => $f->original_name, 'mime' => $f->mime_type, 'size' => $f->size_bytes])->values() : []);

            return $message;
        });

        return $page;
    }

    public function reportMessage(Request $request, string $messageId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $data = $request->validate(['reason' => 'required|string|min:5|max:1000']);
        $message = Message::whereKey($messageId)->whereHas('conversation', fn ($q) => $q->where('organization_id', $org->id))->firstOrFail();
        $conversation = $message->conversation()->firstOrFail();
        abort_unless($this->canAccessConversation($request, $conversation), 403);
        abort_if($message->deleted_at, 409, 'پیام حذف‌شده قابل گزارش نیست.');
        $report = DB::transaction(function () use ($message, $conversation, $org, $request, $data) {
            Message::whereKey($message->id)->whereHas('conversation', fn ($q) => $q->where('organization_id', $org->id))->lockForUpdate()->firstOrFail();
            $existing = MessageReport::where('message_id', $message->id)->where('reporter_id', $request->user()->id)->lockForUpdate()->first();
            abort_if($existing, 409, 'این پیام را قبلاً گزارش کرده‌اید.');

            return MessageReport::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'conversation_id' => $conversation->id, 'message_id' => $message->id, 'reporter_id' => $request->user()->id, 'reason' => trim($data['reason']), 'status' => 'open']);
        }, 3);
        $audit->record('chat.message_reported', $org->id, $report, ['conversation_id' => $conversation->id, 'message_id' => $message->id]);

        return response()->json(['report' => $report], 201);
    }

    public function messageReports(Request $request)
    {
        $this->requirePermission($request, 'comms.moderate');
        $org = $request->attributes->get('organization');
        $filters = $request->validate(['status' => 'sometimes|in:open,resolved,dismissed']);

        return MessageReport::where('organization_id', $org->id)->whereHas('conversation', fn ($conversation) => $conversation->where('organization_id', $org->id))->whereHas('message', fn ($message) => $message->whereHas('conversation', fn ($conversation) => $conversation->where('organization_id', $org->id)))->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))->with(['reporter:id,name', 'reviewer:id,name', 'conversation' => fn ($conversation) => $conversation->where('organization_id', $org->id)->select(['id', 'organization_id', 'title']), 'message' => fn ($message) => $message->whereHas('conversation', fn ($conversation) => $conversation->where('organization_id', $org->id))->with('sender:id,name')])->latest()->paginate(50);
    }

    public function reviewMessageReport(Request $request, string $reportId, AuditLogger $audit)
    {
        $this->requirePermission($request, 'comms.moderate');
        $org = $request->attributes->get('organization');
        $report = MessageReport::where('organization_id', $org->id)->whereHas('conversation', fn ($conversation) => $conversation->where('organization_id', $org->id))->whereHas('message', fn ($message) => $message->whereHas('conversation', fn ($conversation) => $conversation->where('organization_id', $org->id)))->whereKey($reportId)->firstOrFail();
        $data = $request->validate(['status' => 'required|in:resolved,dismissed', 'resolution_note' => 'required|string|min:3|max:1000']);
        abort_unless($report->status === 'open', 409, 'گزارش قبلاً بررسی شده است.');
        $report = DB::transaction(function () use ($report, $data, $request, $org) {
            $locked = MessageReport::where('organization_id', $org->id)->whereHas('conversation', fn ($conversation) => $conversation->where('organization_id', $org->id))->whereHas('message', fn ($message) => $message->whereHas('conversation', fn ($conversation) => $conversation->where('organization_id', $org->id)))->whereKey($report->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'open', 409, 'گزارش قبلاً بررسی شده است.');
            $locked->update(['status' => $data['status'], 'resolution_note' => trim($data['resolution_note']), 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);

            return $locked->fresh();
        }, 3);
        $audit->record('chat.message_report_reviewed', $org->id, $report, ['status' => $report->status]);

        return response()->json(['report' => $report->load(['reporter:id,name', 'reviewer:id,name', 'message.sender:id,name'])]);
    }

    public function lockConversation(Request $request, string $conversationId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $this->requirePermission($request, 'comms.manage');
        $lockedState = (bool) $request->validate(['locked' => 'required|boolean'])['locked'];
        $conversation = DB::transaction(function () use ($request, $org, $conversationId, $lockedState) {
            $conversation = Conversation::where('organization_id', $org->id)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            $this->authorizeConversationManager($request, $conversation);
            $conversation->update(['is_locked' => $lockedState]);

            return $conversation->fresh();
        }, 3);
        $audit->record($lockedState ? 'chat.conversation_locked' : 'chat.conversation_unlocked', $org->id, $conversation);

        return response()->json(['conversation_id' => $conversation->id, 'is_locked' => $conversation->is_locked]);
    }

    public function markConversationRead(Request $request, string $conversationId)
    {
        $org = $request->attributes->get('organization');
        $conversation = Conversation::where('organization_id', $org->id)->whereKey($conversationId)->firstOrFail();
        abort_unless($this->canAccessConversation($request, $conversation), 403);
        $conversation->members()->updateExistingPivot($request->user()->id, ['last_read_at' => now()]);

        return response()->json(['last_read_at' => now()]);
    }

    public function sendMessage(Request $request, string $conversationId, AuditLogger $audit, NotificationDispatcher $dispatcher)
    {
        $org = $request->attributes->get('organization');
        $data = $request->validate(['body' => 'required|string|max:10000', 'attachments' => 'sometimes|array|max:5', 'attachments.*' => 'required|ulid']);
        $attachmentIds = $data['attachments'] ?? [];
        [$conversation,$message] = DB::transaction(function () use ($org, $conversationId, $request, $data, $attachmentIds) {
            $conversation = Conversation::where('organization_id', $org->id)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            abort_unless($this->canAccessConversation($request, $conversation), 403);
            abort_if($conversation->is_locked, 423, 'این گفت‌وگو توسط مسئول مربوط قفل شده است.');
            $attachments = Attachment::where('organization_id', $org->id)->where('uploader_id', $request->user()->id)->whereNull('conversation_id')->whereNull('assignment_submission_id')->whereNull('course_lesson_id')->whereIn('id', $attachmentIds)->lockForUpdate()->get();
            abort_unless($attachments->count() === count(array_unique($attachmentIds)), 422, 'ضمیمه‌ای نامعتبر یا متعلق به حساب دیگری انتخاب شده است.');
            $message = Message::create(['id' => (string) Str::ulid(), 'conversation_id' => $conversation->id, 'sender_id' => $request->user()->id, 'body' => $data['body'], 'attachments' => $attachmentIds, 'status' => 'sent']);
            if ($attachments->isNotEmpty()) {
                Attachment::whereIn('id', $attachments->pluck('id'))->update(['conversation_id' => $conversation->id]);
            }$conversation->touch();

            return [$conversation, $message];
        }, 3);
        $audit->record('chat.message_sent', $org->id, $message, ['conversation_id' => $conversation->id]);
        foreach ($conversation->members()->where('users.id', '!=', $request->user()->id)->get() as $recipient) {
            $isGuardian = $this->activeMemberships($org->id)->where('user_id', $recipient->id)->where('role_key', 'guardian')->exists();
            if ($isGuardian) {
                $guardianAccess = FamilyGuardian::where('user_id', $recipient->id)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->when($conversation->student_id, function ($q) use ($conversation) {
                    $q->where('family_id', Student::whereKey($conversation->student_id)->value('family_id'));
                })->exists();
                if (! $guardianAccess) {
                    continue;
                }
            }
            $audience = $isGuardian ? 'guardian' : (Student::where('organization_id', $org->id)->where('user_id', $recipient->id)->where('registration_status', 'active')->exists() ? 'student' : 'user');
            $dispatcher->notify($recipient, $org, 'chat.message', 'پیام جدید در گفتگو', mb_substr($request->user()->name.': '.$data['body'], 0, 300), ['conversation_id' => $conversation->id, 'message_id' => $message->id], $audience);
        }
        $message->load('sender:id,name');
        $message->setAttribute('attachment_files', Attachment::where('organization_id', $org->id)->where('conversation_id', $conversation->id)->whereIn('id', $attachmentIds)->get(['id', 'original_name', 'mime_type', 'size_bytes'])->map(fn ($f) => ['id' => $f->id, 'name' => $f->original_name, 'mime' => $f->mime_type, 'size' => $f->size_bytes])->values());

        return response()->json(['message' => $message], 201);
    }

    public function removeMessageAttachment(Request $request, string $messageId, string $attachmentId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $moderator = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('comms.moderate') ?? false);
        $message = Message::whereKey($messageId)->whereHas('conversation', fn ($q) => $q->where('organization_id', $org->id))->firstOrFail();
        $conversation = $message->conversation()->firstOrFail();
        abort_unless($moderator || $this->canAccessConversation($request, $conversation), 403);
        abort_if($message->deleted_at, 409, 'پیام حذف‌شده قابل ویرایش نیست.');
        abort_unless($moderator || ($message->sender_id === $request->user()->id && $message->created_at->gt(now()->subMinutes(15))), 403, 'حذف پیوست فقط برای فرستنده تا ۱۵ دقیقه یا مدیر مجاز است.');
        DB::transaction(function () use ($message, $attachmentId, $conversation, $org, $request, $audit) {
            $locked = Message::whereKey($message->id)->whereHas('conversation', fn ($q) => $q->where('organization_id', $org->id))->lockForUpdate()->firstOrFail();
            $ids = $locked->attachments ?? [];
            abort_unless(in_array($attachmentId, $ids, true), 404, 'پیوست به این پیام متصل نیست.');
            $file = Attachment::where('organization_id', $org->id)->where('conversation_id', $conversation->id)->whereKey($attachmentId)->lockForUpdate()->firstOrFail();
            $remaining = array_values(array_filter($ids, fn ($id) => $id !== $attachmentId));
            $locked->update(['attachments' => $remaining]);
            DB::table('attachment_prune_queue')->insert(['id' => (string) Str::ulid(), 'attachment_id' => $file->id, 'disk_path' => $file->disk_path, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $file->forceDelete();
            $audit->record('chat.message_attachment_removed', $org->id, $locked, ['conversation_id' => $conversation->id, 'moderator' => $request->user()->id !== $locked->sender_id]);
        }, 3);

        return response()->json(['status' => 'deleted', 'message_id' => $message->id, 'attachment_id' => $attachmentId]);
    }

    public function editMessage(Request $request, string $messageId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $data = $request->validate(['body' => 'required|string|max:10000']);
        $message = Message::whereKey($messageId)->whereHas('conversation', fn ($q) => $q->where('organization_id', $org->id))->firstOrFail();
        $conversation = $message->conversation()->firstOrFail();
        abort_unless($this->canAccessConversation($request, $conversation), 403);
        abort_if($conversation->is_locked || $message->deleted_at, 409, 'پیام قفل یا حذف شده است.');
        abort_unless($message->sender_id === $request->user()->id && $message->created_at->gt(now()->subMinutes(15)), 403);
        $message->update(['body' => $data['body'], 'edited_at' => now()]);
        $audit->record('chat.message_edited', $org->id, $message, ['conversation_id' => $conversation->id]);

        return response()->json(['message' => $message->fresh()->load('sender:id,name')]);
    }

    public function deleteMessage(Request $request, string $messageId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $message = Message::whereKey($messageId)->whereHas('conversation', fn ($q) => $q->where('organization_id', $org->id))->firstOrFail();
        $conversation = $message->conversation()->firstOrFail();
        $moderator = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('comms.moderate') ?? false);
        $isMember = $this->canAccessConversation($request, $conversation);
        abort_unless($moderator || $isMember, 403);
        abort_unless($moderator || ($message->sender_id === $request->user()->id && $message->created_at->gt(now()->subMinutes(15))), 403);
        abort_if($message->deleted_at, 409);
        Attachment::where('organization_id', $org->id)->where('conversation_id', $conversation->id)->whereIn('id', $message->attachments ?? [])->update(['conversation_id' => null]);
        $message->update(['body' => 'پیام حذف شد.', 'deleted_at' => now(), 'status' => 'deleted', 'attachments' => []]);
        $audit->record('chat.message_deleted', $org->id, $message, ['conversation_id' => $conversation->id, 'moderator' => $moderator]);

        return response()->json(['status' => 'deleted']);
    }

    public function storeNote(Request $request, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $data = $request->validate(['student_id' => 'nullable|ulid', 'title' => 'nullable|string|max:200', 'body' => 'required|string|max:10000', 'visibility' => 'required|in:private,staff,guardian']);
        $membership = $request->attributes->get('membership');
        $staff = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'teacher'], true) || ($membership?->hasPermission('notes.manage') ?? false);
        abort_unless($staff || $data['visibility'] === 'private', 403, 'یادداشت‌های staff/guardian فقط برای کارمند مجاز قابل ثبت است.');
        if (! empty($data['student_id'])) {
            $student = Student::where('organization_id', $org->id)->whereKey($data['student_id'])->firstOrFail();
            $own = $student->user_id === $request->user()->id || FamilyGuardian::where('family_id', $student->family_id)->where('user_id', $request->user()->id)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->exists();
            abort_unless($staff || ($own && $data['visibility'] === 'private'), 403);
        }
        $note = Note::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_id' => $data['student_id'] ?? null, 'author_id' => $request->user()->id, 'title' => $data['title'] ?? null, 'body' => $data['body'], 'visibility' => $data['visibility']]);
        $audit->record('note.created', $org->id, $note, ['visibility' => $note->visibility]);

        return response()->json(['note' => $note], 201);
    }

    public function notes(Request $request)
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $query = Note::where('organization_id', $org->id)->where(function ($q) use ($user, $membership, $org) {
            $q->where('author_id', $user->id);
            $staff = $user->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'teacher'], true) || ($membership?->hasPermission('notes.manage') ?? false);
            if ($staff) {
                $q->orWhereIn('visibility', ['staff', 'guardian']);
            }
            $familyIds = FamilyGuardian::where('user_id', $user->id)->where('is_deceased', false)->whereHas('family', fn ($f) => $f->where('organization_id', $org->id)->where('registration_status', 'approved'))->pluck('family_id');
            if ($familyIds->isNotEmpty()) {
                $q->orWhere(fn ($n) => $n->where('visibility', 'guardian')->whereHas('student', fn ($s) => $s->whereIn('family_id', $familyIds)));
            }
        });

        return $query->with('author:id,name')->latest()->paginate(30);
    }

    public function updateNote(Request $request, string $noteId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $staff = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'teacher'], true) || ($membership?->hasPermission('notes.manage') ?? false);
        $note = Note::where('organization_id', $org->id)->whereKey($noteId)->firstOrFail();
        abort_unless($staff || $note->author_id === $request->user()->id, 403);
        $data = $request->validate(['title' => 'sometimes|nullable|string|max:200', 'body' => 'sometimes|required|string|max:10000', 'visibility' => 'sometimes|in:private,staff,guardian']);
        if (! $staff && $note->student_id && ($data['visibility'] ?? $note->visibility) !== 'private') {
            abort(403, 'یادداشت مرتبط با دانش‌آموز فقط به‌صورت خصوصی قابل تغییر است.');
        }
        $note->update($data);
        $audit->record('note.updated', $org->id, $note, ['changed_fields' => array_keys($data)]);

        return response()->json(['note' => $note->fresh()]);
    }

    public function deleteNote(Request $request, string $noteId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $note = Note::where('organization_id', $org->id)->whereKey($noteId)->firstOrFail();
        $staff = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('notes.manage') ?? false);
        abort_unless($staff || $note->author_id === $request->user()->id, 403);
        $note->delete();
        $audit->record('note.deleted', $org->id, $note);

        return response()->json(['status' => 'deleted']);
    }

    public function createReminder(Request $request, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $data = $request->validate(['student_id' => 'nullable|ulid', 'title' => 'required|string|max:200', 'body' => 'nullable|string|max:2000', 'remind_at' => 'required|date|after:now', 'channels' => 'sometimes|array', 'channels.*' => 'in:in_app,bot,sms', 'recurrence' => 'nullable|in:daily,weekly,monthly', 'recurrence_until' => 'nullable|required_with:recurrence|date|after:remind_at']);
        if (! empty($data['recurrence']) && CarbonImmutable::parse($data['recurrence_until'])->gt(CarbonImmutable::parse($data['remind_at'])->addYear())) {
            throw ValidationException::withMessages(['recurrence_until' => 'تکرار یادآوری حداکثر تا یک سال آینده قابل تنظیم است.']);
        }
        if (empty($data['recurrence']) && ! empty($data['recurrence_until'])) {
            throw ValidationException::withMessages(['recurrence_until' => 'برای تاریخ پایان، نوع تکرار را انتخاب کنید.']);
        }
        if (! empty($data['student_id'])) {
            $student = Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereKey($data['student_id'])->firstOrFail();
            $membership = $request->attributes->get('membership');
            $staff = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'teacher'], true) || ($membership?->hasPermission('reminders.manage') ?? false);
            $ownStudent = $student->user_id === $request->user()->id || FamilyGuardian::where('family_id', $student->family_id)->where('user_id', $request->user()->id)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->exists();
            abort_unless($staff || $ownStudent, 403);
        }
        $reminder = Reminder::create(['id' => (string) Str::ulid(), 'series_id' => ! empty($data['recurrence']) ? (string) Str::ulid() : null, 'organization_id' => $org->id, 'created_by' => $request->user()->id, 'student_id' => $data['student_id'] ?? null, 'title' => $data['title'], 'body' => $data['body'] ?? null, 'remind_at' => $data['remind_at'], 'recurrence' => $data['recurrence'] ?? null, 'recurrence_until' => $data['recurrence_until'] ?? null, 'channels' => $data['channels'] ?? null, 'status' => 'scheduled']);
        $audit->record('reminder.created', $org->id, $reminder);

        return response()->json(['reminder' => $reminder], 201);
    }

    public function reminders(Request $request)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $query = Reminder::where('organization_id', $org->id);
        $staff = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'teacher'], true) || ($membership?->hasPermission('reminders.manage') ?? false);
        if (! $staff) {
            $query->where('created_by', $request->user()->id);
        }

        return $query->latest('remind_at')->paginate(30);
    }

    public function cancelReminder(Request $request, string $reminderId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $reminder = Reminder::where('organization_id', $org->id)->whereKey($reminderId)->firstOrFail();
        $staff = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'teacher'], true) || ($membership?->hasPermission('reminders.manage') ?? false);
        abort_unless($staff || $reminder->created_by === $request->user()->id, 403);
        abort_unless($reminder->status === 'scheduled', 409, 'یادآوری ارسال‌شده یا لغوشده قابل لغو نیست.');
        $cancelled = DB::transaction(function () use ($reminder) {
            $query = Reminder::where('organization_id', $reminder->organization_id)->where('status', 'scheduled');
            if ($reminder->series_id) {
                $query->where('series_id', $reminder->series_id);
            } else {
                $query->whereKey($reminder->id);
            }$items = $query->lockForUpdate()->get();
            foreach ($items as $item) {
                $item->update(['status' => 'cancelled']);
            }

            return $items->count();
        }, 3);
        $audit->record('reminder.cancelled', $org->id, $reminder, ['cancelled_occurrences' => $cancelled, 'series' => ! is_null($reminder->series_id)]);

        return response()->json(['status' => 'cancelled', 'cancelled_occurrences' => $cancelled]);
    }

    public function uploadAttachment(Request $request, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $file = $request->validate(['file' => 'required|file|max:10240|mimes:pdf,jpg,jpeg,png,doc,docx,xls,xlsx,mp3,mp4,webm'])['file'];
        $id = (string) Str::ulid();
        $path = $file->storeAs('attachments/'.$org->id.'/'.$request->user()->id, $id.'.'.($file->guessExtension() ?: 'bin'), 'private');
        abort_unless(is_string($path) && $path !== '', 503, 'ذخیره‌سازی فایل در دسترس نیست.');
        try {
            $attachment = DB::transaction(function () use ($id, $org, $file, $path, $request, $audit) {
                $attachment = Attachment::create(['id' => $id, 'organization_id' => $org->id, 'uploader_id' => $request->user()->id, 'disk_path' => $path, 'original_name' => basename($file->getClientOriginalName()), 'mime_type' => $file->getMimeType() ?: 'application/octet-stream', 'size_bytes' => $file->getSize()]);
                $audit->record('attachment.uploaded', $org->id, $attachment, ['size_bytes' => $attachment->size_bytes, 'mime_type' => $attachment->mime_type]);

                return $attachment;
            }, 3);
        } catch (\Throwable $e) {
            Storage::disk('private')->delete($path);
            throw $e;
        }

        return response()->json(['id' => $attachment->id, 'name' => $attachment->original_name, 'mime' => $attachment->mime_type, 'size' => $attachment->size_bytes], 201);
    }

    public function deleteDraftAttachment(Request $request, string $attachmentId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $file = DB::transaction(function () use ($request, $attachmentId, $org, $audit) {
            $attachment = Attachment::where('organization_id', $org->id)->where('uploader_id', $request->user()->id)->whereKey($attachmentId)->lockForUpdate()->firstOrFail();
            abort_if($attachment->conversation_id || $attachment->assignment_submission_id || $attachment->course_lesson_id, 409, 'پیوست متصل به محتوای ارسال‌شده از این مسیر حذف نمی‌شود.');
            abort_if(Message::whereJsonContains('attachments', $attachment->id)->whereHas('conversation', fn ($conversation) => $conversation->where('organization_id', $org->id))->exists(), 409, 'پیوست در پیام موجود استفاده شده است.');
            DB::table('attachment_prune_queue')->insert(['id' => (string) Str::ulid(), 'attachment_id' => $attachment->id, 'disk_path' => $attachment->disk_path, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $audit->record('attachment.draft_deletion_queued', $org->id, $attachment, ['size_bytes' => $attachment->size_bytes]);
            $attachment->forceDelete();

            return ['id' => $attachment->id];
        }, 3);

        return response()->json(['status' => 'deletion_queued', 'attachment_id' => $file['id']]);
    }

    public function downloadAttachment(Request $request, string $attachmentId)
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $attachment = Attachment::where('organization_id', $org->id)->whereKey($attachmentId)->firstOrFail();
        $manager = $user->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true);
        $attachmentManager = $manager || ($membership?->hasPermission('attachments.manage') ?? false);
        $allowed = false;
        if ($attachment->assignment_submission_id) {
            $submission = AssignmentSubmission::whereKey($attachment->assignment_submission_id)->whereHas('assignment.course', fn ($q) => $q->where('organization_id', $org->id))->with('assignment.course')->firstOrFail();
            $student = Student::where('organization_id', $org->id)->whereKey($submission->student_id)->firstOrFail();
            $own = $student->user_id === $user->id || FamilyGuardian::where('family_id', $student->family_id)->where('user_id', $user->id)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->exists();
            $courseManager = $manager || ($membership?->hasPermission('courses.manage') ?? false) || ($membership?->role_key === 'teacher' && $submission->assignment->course->created_by === $user->id);
            $allowed = $own || $courseManager;
        } elseif ($attachment->course_lesson_id) {
            $lesson = CourseLesson::whereKey($attachment->course_lesson_id)->withTrashed()->firstOrFail();
            $course = Course::where('organization_id', $org->id)->whereKey($lesson->course_id)->firstOrFail();
            $courseManager = $manager || ($membership?->hasPermission('courses.manage') ?? false) || ($membership?->role_key === 'teacher' && $course->created_by === $user->id);
            if ($courseManager) {
                $allowed = true;
            } elseif ($course->status === 'published' && ! $lesson->trashed() && $lesson->is_published) {
                $familyIds = FamilyGuardian::where('user_id', $user->id)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->pluck('family_id');
                $students = Student::where('organization_id', $org->id)->where('registration_status', 'active')->where(fn ($q) => $q->where('user_id', $user->id)->orWhereIn('family_id', $familyIds))->get(['id', 'family_id', 'user_id', 'grade']);
                $audience = $course->audience ?? [];
                foreach ($students as $student) {
                    if (empty($audience) || in_array($student->id, $audience, true) || in_array($student->grade, $audience, true) || CourseEnrollment::where('course_id', $course->id)->where('student_id', $student->id)->where('status', 'active')->exists()) {
                        $allowed = true;
                        break;
                    }
                }
            }
        } elseif ($attachment->conversation_id) {
            $conversation = $attachment->conversation()->where('organization_id', $org->id)->first();
            $allowed = (bool) ($conversation && $this->canAccessConversation($request, $conversation));
        } else {
            $allowed = $attachment->uploader_id === $user->id || $attachmentManager;
        }
        abort_unless($allowed, 403);
        abort_unless(Storage::disk('private')->exists($attachment->disk_path), 404);

        return Storage::disk('private')->download($attachment->disk_path, $attachment->original_name, ['Content-Type' => $attachment->mime_type, 'X-Content-Type-Options' => 'nosniff']);
    }

    private function notifyAudience(Announcement $announcement, NotificationDispatcher $dispatcher): void
    {
        app(AnnouncementPublisher::class)->dispatch($announcement, $dispatcher);
    }

    private function canAccessConversation(Request $request, Conversation $conversation): bool
    {
        if ($request->user()->is_platform_admin) {
            return true;
        }
        if (! $conversation->members()->where('users.id', $request->user()->id)->exists()) {
            return false;
        }
        $role = $request->attributes->get('membership')?->role_key;
        $org = $request->attributes->get('organization');
        $today = today();
        $ownStudent = Student::where('organization_id', $org->id)->where('user_id', $request->user()->id)->where('registration_status', 'active')->first();
        if ($role === 'student' && (! $ownStudent || ($conversation->student_id && $conversation->student_id !== $ownStudent->id))) {
            return false;
        }
        if ($conversation->classroom_id) {
            if ($role === 'student') {
                return StudentEnrollment::where('organization_id', $org->id)->where('student_id', $ownStudent->id)->where('classroom_id', $conversation->classroom_id)->where('status', 'active')->where(fn ($query) => $query->whereNull('starts_on')->orWhereDate('starts_on', '<=', $today))->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))->whereHas('classroom', fn ($query) => $query->where('organization_id', $org->id)->where('status', 'active'))->exists();
            }
            if ($role === 'teacher') {
                return Classroom::where('organization_id', $org->id)->where('status', 'active')->whereKey($conversation->classroom_id)->whereHas('teachers', fn ($query) => $query->where('users.id', $request->user()->id)->whereHas('memberships', fn ($membership) => $membership->where('organization_id', $org->id)->where('role_key', 'teacher')->activeAt()))->exists();
            }
            if (! in_array($role, ['school_manager', 'organization_admin'], true)) {
                return false;
            }
        } else {
            $memberIds = $conversation->members()->pluck('users.id');
            $studentMembers = Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereIn('user_id', $memberIds)->exists();
            if ($studentMembers && $role === 'guardian') {
                if (! $conversation->student_id) {
                    return false;
                }
            } elseif ($studentMembers) {
                try {
                    $classroomId = $this->assertConversationClassScope($request, $memberIds->all());
                } catch (HttpException) {
                    return false;
                }
                if ($role === 'student') {
                    return $classroomId ? StudentEnrollment::where('organization_id', $org->id)->where('student_id', $ownStudent->id)->where('classroom_id', $classroomId)->where('status', 'active')->where(fn ($query) => $query->whereNull('starts_on')->orWhereDate('starts_on', '<=', $today))->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))->exists() : true;
                }
                if ($role === 'teacher') {
                    return $classroomId && Classroom::where('organization_id', $org->id)->where('status', 'active')->whereKey($classroomId)->whereHas('teachers', fn ($query) => $query->where('users.id', $request->user()->id)->whereHas('memberships', fn ($membership) => $membership->where('organization_id', $org->id)->where('role_key', 'teacher')->activeAt()))->exists();
                }

                return in_array($role, ['school_manager', 'organization_admin'], true);
            }
        }
        if (! $conversation->student_id) {
            return true;
        }
        if ($role === 'student') {
            return Student::where('organization_id', $org->id)->where('user_id', $request->user()->id)->where('registration_status', 'active')->whereKey($conversation->student_id)->exists();
        }
        if ($role !== 'guardian') {
            return true;
        }
        $student = Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereKey($conversation->student_id)->first();
        if (! $student || ! $student->family_id) {
            return false;
        }

        return FamilyGuardian::where('family_id', $student->family_id)->where('user_id', $request->user()->id)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->exists();
    }

    private function authorizeConversationManager(Request $request, Conversation $conversation): void
    {
        $membership = $request->attributes->get('membership');
        if ($request->user()->is_platform_admin) {
            return;
        }$isMember = $conversation->members()->where('users.id', $request->user()->id)->exists();
        $creatorCanManage = $conversation->created_by === $request->user()->id && $isMember && $this->canAccessConversation($request, $conversation);
        $roleCanManage = $isMember && (in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('comms.manage') ?? false));
        abort_unless($roleCanManage || $creatorCanManage, 403, 'مدیریت اعضای این گفتگو مجاز نیست.');
    }

    private function activeMemberships(string $organizationId)
    {
        return OrganizationMembership::where('organization_id', $organizationId)->activeAt()->whereHas('user', fn ($q) => $q->where('status', 'active'));
    }

    private function canStartConversations(Request $request): bool
    {
        $membership = $request->attributes->get('membership');

        return $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('comms.create') ?? false);
    }

    private function assertCanStartConversations(Request $request): void
    {
        $role = $request->attributes->get('membership')?->role_key;
        $studentCanStart = $role === 'student' && Student::where('organization_id', $request->attributes->get('organization')->id)->where('user_id', $request->user()->id)->where('registration_status', 'active')->exists();
        abort_unless($studentCanStart || $this->canStartConversations($request), 403, 'ساخت گفت‌وگو مجاز نیست.');
    }

    private function assertStudentConversationTargets(Request $request, array $participantIds): void
    {
        $allowedIds = $this->studentConversationTargetIds($request);
        abort_unless(collect($participantIds)->every(fn ($id) => $allowedIds->contains($id)), 422, 'دانش‌آموز فقط می‌تواند با هم‌کلاسی‌های کلاس فعال خودش، معلمان همان کلاس و مدیران همین مدرسه گفتگو کند.');
    }

    private function assertConversationClassScope(Request $request, array $participantIds, ?string $expectedClassroomId = null): ?string
    {
        $organization = $request->attributes->get('organization');
        $today = today();
        $ids = collect($participantIds)->unique()->values();
        $studentRecords = Student::where('organization_id', $organization->id)->where('registration_status', 'active')->whereNotNull('user_id')->whereIn('user_id', $ids)->whereHas('account', fn ($query) => $query->where('status', 'active'))->get(['id', 'user_id']);
        if ($studentRecords->isEmpty()) {
            return $expectedClassroomId;
        }
        $enrollments = StudentEnrollment::where('organization_id', $organization->id)->whereIn('student_id', $studentRecords->pluck('id'))->where('status', 'active')->where(fn ($query) => $query->whereNull('starts_on')->orWhereDate('starts_on', '<=', $today))->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))->whereHas('classroom', fn ($query) => $query->where('organization_id', $organization->id)->where('status', 'active'))->get(['student_id', 'classroom_id']);
        $roomMap = $studentRecords->mapWithKeys(fn ($student) => [$student->id => $enrollments->where('student_id', $student->id)->pluck('classroom_id')->filter()->unique()->values()]);
        $sharedRooms = null;
        foreach ($roomMap as $rooms) {
            $sharedRooms = $sharedRooms === null ? $rooms : $sharedRooms->intersect($rooms)->values();
        }
        if ($expectedClassroomId) {
            $classroomActive = Classroom::where('organization_id', $organization->id)->where('status', 'active')->whereKey($expectedClassroomId)->exists();
            abort_unless($classroomActive, 403, 'کلاس مرتبط با گفتگو دیگر فعال نیست.');
            abort_unless($roomMap->every(fn ($rooms) => $rooms->contains($expectedClassroomId)), 403, 'همه‌ی دانش‌آموزان باید هنوز عضو کلاس مرتبط با گفتگو باشند.');
            $candidateRooms = collect([$expectedClassroomId]);
        } else {
            $candidateRooms = $sharedRooms ?? collect();
        }
        if ($studentRecords->count() > 1) {
            abort_unless($candidateRooms->isNotEmpty(), 403, 'گفت‌وگوی چنددانش‌آموزی فقط در یک کلاس مشترک مجاز است.');
        }
        $studentUserIds = $studentRecords->pluck('user_id');
        $others = $ids->diff($studentUserIds);
        $managerIds = $this->activeMemberships($organization->id)->whereIn('role_key', ['school_manager', 'organization_admin'])->pluck('user_id');
        $platformAdminIds = User::where('is_platform_admin', true)->where('status', 'active')->pluck('id');
        $managers = $managerIds->merge($platformAdminIds)->unique();
        $teacherParticipants = $others->diff($managers);
        $classes = $candidateRooms->isEmpty() ? collect() : Classroom::where('organization_id', $organization->id)->where('status', 'active')->whereIn('id', $candidateRooms)->with(['teachers' => fn ($query) => $query->where('users.status', 'active')->whereHas('memberships', fn ($membership) => $membership->where('organization_id', $organization->id)->where('role_key', 'teacher')->activeAt())])->get();
        $qualifiedRooms = $classes->filter(fn ($classroom) => $teacherParticipants->every(fn ($teacherId) => $classroom->teachers->contains('id', $teacherId)))->pluck('id')->values();
        abort_unless($teacherParticipants->isEmpty() || $qualifiedRooms->isNotEmpty(), 403, 'در گفت‌وگوی دانش‌آموزی فقط معلم تخصیص‌یافته به همان کلاس می‌تواند عضو باشد.');
        if ($teacherParticipants->isNotEmpty()) {
            return $qualifiedRooms->first();
        }

        return $expectedClassroomId ?? $candidateRooms->first();
    }

    private function studentConversationTargetIds(Request $request)
    {
        $organization = $request->attributes->get('organization');
        $student = Student::where('organization_id', $organization->id)->where('user_id', $request->user()->id)->where('registration_status', 'active')->first();
        abort_unless($student, 403, 'حساب دانش‌آموز فعال در این مدرسه لازم است.');
        $today = today();
        $classroomIds = StudentEnrollment::where('organization_id', $organization->id)->where('student_id', $student->id)->where('status', 'active')->where(fn ($query) => $query->whereNull('starts_on')->orWhereDate('starts_on', '<=', $today))->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))->whereHas('classroom', fn ($query) => $query->where('organization_id', $organization->id)->where('status', 'active'))->pluck('classroom_id')->filter()->unique();
        $studentMemberIds = $this->activeMemberships($organization->id)->where('role_key', 'student')->pluck('user_id');
        $peerIds = $classroomIds->isEmpty() ? collect() : Student::where('organization_id', $organization->id)->where('registration_status', 'active')->whereNotNull('user_id')->whereHas('account', fn ($query) => $query->where('status', 'active'))->whereHas('enrollments', fn ($query) => $query->where('organization_id', $organization->id)->whereIn('classroom_id', $classroomIds)->where('status', 'active')->where(fn ($dates) => $dates->whereNull('starts_on')->orWhereDate('starts_on', '<=', $today))->where(fn ($dates) => $dates->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today)))->pluck('user_id')->intersect($studentMemberIds);
        $teacherIds = $classroomIds->isEmpty() ? collect() : Classroom::where('organization_id', $organization->id)->where('status', 'active')->whereIn('id', $classroomIds)->with(['teachers' => fn ($query) => $query->where('users.status', 'active')->whereHas('memberships', fn ($membership) => $membership->where('organization_id', $organization->id)->where('role_key', 'teacher')->activeAt())])->get()->flatMap(fn ($classroom) => $classroom->teachers->pluck('id'));
        $managerIds = $this->activeMemberships($organization->id)->whereIn('role_key', ['school_manager', 'organization_admin'])->pluck('user_id');

        return $peerIds->merge($teacherIds)->merge($managerIds)->unique()->reject(fn ($id) => $id === $request->user()->id)->values();
    }

    private function requirePermission(Request $request, string $permission): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission($permission) ?? false), 403);
    }
}
