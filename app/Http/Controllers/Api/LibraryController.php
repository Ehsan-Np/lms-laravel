<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LibraryBook;
use App\Models\LibraryCopy;
use App\Models\LibraryLoan;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Services\AuditLogger;
use App\Services\StudentAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class LibraryController extends Controller
{
    public function books(Request $request)
    {
        $filters = $request->validate([
            'q' => 'sometimes|nullable|string|max:120',
            'subject' => 'sometimes|nullable|string|max:120',
            'grade_level' => 'sometimes|nullable|string|max:60',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        $organization = $request->attributes->get('organization');
        $query = LibraryBook::query()->where('organization_id', $organization->id)
            ->when(! $this->canManage($request), fn (Builder $books) => $books->where('status', 'active'))
            ->when(! empty($filters['q']), fn (Builder $books) => $books->where(fn (Builder $search) => $search
                ->where('title', 'like', '%'.$filters['q'].'%')
                ->orWhere('author', 'like', '%'.$filters['q'].'%')
                ->orWhere('publisher', 'like', '%'.$filters['q'].'%')
                ->orWhere('isbn', 'like', '%'.$filters['q'].'%')))
            ->when(! empty($filters['subject']), fn (Builder $books) => $books->where('subject', $filters['subject']))
            ->when(! empty($filters['grade_level']), fn (Builder $books) => $books->where('grade_level', $filters['grade_level']))
            ->withCount([
                'copies as total_copies_count' => fn (Builder $copies) => $copies->where('organization_id', $organization->id)->whereNotIn('status', ['retired']),
                'copies as available_copies_count' => fn (Builder $copies) => $copies->where('organization_id', $organization->id)->where('status', 'available'),
            ])->orderBy('title');

        $page = $query->paginate($filters['per_page'] ?? 50)
            ->through(fn (LibraryBook $book) => $this->presentBook($book));

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function storeBook(Request $request, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $data = $this->validateBook($request, $organization->id);
        $book = DB::transaction(function () use ($request, $organization, $data, $audit): LibraryBook {
            $this->lockManagerMembership($request, $organization->id);
            $book = LibraryBook::create($data + [
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'status' => 'active',
                'created_by' => $request->user()->id,
            ]);
            $audit->record('library.book_created', $organization->id, $book, ['status' => $book->status]);

            return $book;
        }, 3);

        return response()->json(['book' => $this->presentBook($book)], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function updateBook(Request $request, string $book, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $data = $this->validateBook($request, $organization->id, $book, true);
        $updated = DB::transaction(function () use ($request, $organization, $book, $data, $audit): LibraryBook {
            $this->lockManagerMembership($request, $organization->id);
            $record = LibraryBook::query()->where('organization_id', $organization->id)->whereKey($book)->lockForUpdate()->firstOrFail();
            $beforeStatus = $record->status;
            $record->fill($data)->save();
            $audit->record('library.book_updated', $organization->id, $record, [
                'changed_fields' => array_keys($data),
                'status_changed' => $beforeStatus !== $record->status,
            ]);

            return $record->fresh();
        }, 3);

        return response()->json(['book' => $this->presentBook($updated)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function addCopies(Request $request, string $book, AuditLogger $audit)
    {
        $data = $request->validate([
            'barcodes' => 'required|array|min:1|max:250',
            'barcodes.*' => 'required|string|min:1|max:80|distinct',
        ]);
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);

        $copies = DB::transaction(function () use ($request, $organization, $book, $data, $audit) {
            $this->lockManagerMembership($request, $organization->id);
            $record = LibraryBook::query()->where('organization_id', $organization->id)->whereKey($book)->lockForUpdate()->firstOrFail();
            abort_unless($record->status === 'active', 422, 'برای عنوان بایگانی‌شده نمی‌توان نسخهٔ جدید افزود.');
            $barcodes = collect($data['barcodes'])->map(fn (string $barcode) => trim($barcode))->values();
            abort_if($barcodes->contains(''), 422, 'بارکد نمی‌تواند خالی باشد.');
            abort_if($barcodes->unique()->count() !== $barcodes->count(), 422, 'بارکدهای ورودی پس از حذف فاصله‌های ابتدا و انتها باید یکتا باشند.');
            $duplicates = LibraryCopy::query()->where('organization_id', $organization->id)->whereIn('barcode', $barcodes)->exists();
            abort_if($duplicates, 422, 'یک یا چند بارکد قبلاً در این مدرسه ثبت شده‌اند.');
            $now = now();
            $rows = $barcodes->map(fn (string $barcode) => [
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'book_id' => $record->id,
                'barcode' => $barcode,
                'status' => 'available',
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            foreach (array_chunk($rows, 250) as $chunk) {
                LibraryCopy::insert($chunk);
            }
            $audit->record('library.copies_added', $organization->id, $record, ['copies_added' => count($rows)]);

            return LibraryCopy::query()->where('organization_id', $organization->id)->where('book_id', $record->id)
                ->whereIn('barcode', $barcodes)->orderBy('barcode')->get();
        }, 3);

        return response()->json(['copies' => $copies->map(fn (LibraryCopy $copy) => $this->presentCopy($copy))], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function copies(Request $request, string $book)
    {
        $filters = $request->validate(['status' => 'sometimes|in:available,loaned,lost,retired,all', 'page' => 'sometimes|integer|min:1']);
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        abort_unless(LibraryBook::query()->where('organization_id', $organization->id)->whereKey($book)->exists(), 404);
        $page = LibraryCopy::query()->where('organization_id', $organization->id)->where('book_id', $book)
            ->when(($filters['status'] ?? 'all') !== 'all', fn (Builder $copies) => $copies->where('status', $filters['status']))
            ->with(['loans' => fn ($loans) => $loans->where('organization_id', $organization->id)->where('status', 'open')
                ->with('student:id,organization_id,first_name,last_name,student_number,grade')])
            ->orderBy('barcode')->paginate(100)
            ->through(fn (LibraryCopy $copy) => $this->presentCopy($copy));

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function updateCopy(Request $request, string $copy, AuditLogger $audit)
    {
        $data = $request->validate(['status' => 'required|in:available,lost,retired']);
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $updated = DB::transaction(function () use ($request, $organization, $copy, $data, $audit): LibraryCopy {
            $this->lockManagerMembership($request, $organization->id);
            $record = LibraryCopy::query()->where('organization_id', $organization->id)->whereKey($copy)->lockForUpdate()->firstOrFail();
            $openLoan = LibraryLoan::query()->where('organization_id', $organization->id)
                ->where('book_copy_id', $record->id)->where('status', 'open')->exists();
            abort_if($openLoan, 409, 'وضعیت نسخه تا زمان ثبت عودت امانت فعال قابل تغییر نیست.');
            $before = $record->status;
            $record->update(['status' => $data['status']]);
            $audit->record('library.copy_status_changed', $organization->id, $record, [
                'from' => $before,
                'to' => $record->status,
            ]);

            return $record->fresh();
        }, 3);

        return response()->json(['copy' => $this->presentCopy($updated)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function studentOptions(Request $request)
    {
        $filters = $request->validate(['q' => 'sometimes|nullable|string|max:120', 'page' => 'sometimes|integer|min:1']);
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $search = trim((string) ($filters['q'] ?? ''));
        $page = Student::query()->where('organization_id', $organization->id)->where('registration_status', 'active')
            ->when($search !== '', fn (Builder $students) => $students->where(fn (Builder $match) => $match
                ->where('first_name', 'like', '%'.$search.'%')
                ->orWhere('last_name', 'like', '%'.$search.'%')
                ->orWhere('student_number', 'like', '%'.$search.'%')))
            ->orderBy('last_name')->orderBy('first_name')
            ->paginate(50, ['id', 'first_name', 'last_name', 'student_number', 'grade']);
        $page->getCollection()->transform(fn (Student $student) => [
            'id' => $student->id,
            'name' => trim($student->first_name.' '.$student->last_name),
            'student_number' => $student->student_number,
            'grade' => $student->grade,
        ]);

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function loans(Request $request)
    {
        $filters = $request->validate([
            'status' => 'sometimes|in:open,returned,all',
            'q' => 'sometimes|nullable|string|max:120',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $query = LibraryLoan::query()->where('organization_id', $organization->id)
            ->when(($filters['status'] ?? 'open') !== 'all', fn (Builder $loans) => $loans->where('status', $filters['status'] ?? 'open'))
            ->when(! empty($filters['q']), fn (Builder $loans) => $loans->whereHas('student', fn (Builder $students) => $students
                ->where('organization_id', $organization->id)
                ->where(fn (Builder $match) => $match->where('first_name', 'like', '%'.$filters['q'].'%')
                    ->orWhere('last_name', 'like', '%'.$filters['q'].'%')
                    ->orWhere('student_number', 'like', '%'.$filters['q'].'%'))))
            ->with([
                'copy:id,organization_id,book_id,barcode,status',
                'copy.book:id,organization_id,title,author',
                'student:id,organization_id,first_name,last_name,student_number,grade',
            ])->orderByDesc('issued_on')->orderByDesc('created_at');
        $page = $query->paginate($filters['per_page'] ?? 50)->through(fn (LibraryLoan $loan) => $this->presentLoan($loan));

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function issue(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'copy_id' => 'required|ulid',
            'student_id' => 'required|ulid',
            'due_on' => 'required|date_format:Y-m-d|after_or_equal:today',
        ]);
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $loan = DB::transaction(function () use ($request, $organization, $data, $audit): LibraryLoan {
            $this->lockManagerMembership($request, $organization->id);
            $copy = LibraryCopy::query()->where('organization_id', $organization->id)->whereKey($data['copy_id'])->lockForUpdate()->firstOrFail();
            $book = LibraryBook::query()->where('organization_id', $organization->id)->whereKey($copy->book_id)->lockForUpdate()->firstOrFail();
            abort_unless($copy->status === 'available' && $book->status === 'active', 409, 'نسخه برای امانت در دسترس نیست.');
            $student = Student::query()->where('organization_id', $organization->id)->whereKey($data['student_id'])
                ->where('registration_status', 'active')->lockForUpdate()->firstOrFail();
            $existingOpenLoan = LibraryLoan::query()->where('organization_id', $organization->id)
                ->where('book_copy_id', $copy->id)->where('status', 'open')->exists();
            abort_if($existingOpenLoan, 409, 'این نسخه هم‌اکنون امانت داده شده است.');
            $loan = LibraryLoan::create([
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'book_copy_id' => $copy->id,
                'student_id' => $student->id,
                'issued_by' => $request->user()->id,
                'issued_on' => today()->toDateString(),
                'due_on' => $data['due_on'],
                'status' => 'open',
            ]);
            $copy->update(['status' => 'loaned']);
            $audit->record('library.loan_issued', $organization->id, $loan, ['book_id' => $book->id, 'due_on' => $loan->due_on->format('Y-m-d')]);

            return $loan->fresh()->load(['copy.book', 'student']);
        }, 3);

        return response()->json(['loan' => $this->presentLoan($loan)], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function renew(Request $request, string $loan, AuditLogger $audit)
    {
        $data = $request->validate(['due_on' => 'required|date_format:Y-m-d|after:today']);
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $renewed = DB::transaction(function () use ($request, $organization, $loan, $data, $audit): LibraryLoan {
            $this->lockManagerMembership($request, $organization->id);
            $record = LibraryLoan::query()->where('organization_id', $organization->id)->whereKey($loan)->lockForUpdate()->firstOrFail();
            abort_unless($record->status === 'open', 409, 'فقط امانت فعال قابل تمدید است.');
            abort_unless($data['due_on'] > $record->due_on->format('Y-m-d'), 422, 'تاریخ تمدید باید پس از موعد فعلی باشد.');
            $record->update(['due_on' => $data['due_on'], 'renewal_count' => $record->renewal_count + 1]);
            $audit->record('library.loan_renewed', $organization->id, $record, ['renewal_count' => $record->renewal_count, 'due_on' => $data['due_on']]);

            return $record->fresh()->load(['copy.book', 'student']);
        }, 3);

        return response()->json(['loan' => $this->presentLoan($renewed)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function returnLoan(Request $request, string $loan, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $returned = DB::transaction(function () use ($request, $organization, $loan, $audit): LibraryLoan {
            $this->lockManagerMembership($request, $organization->id);
            $record = LibraryLoan::query()->where('organization_id', $organization->id)->whereKey($loan)->lockForUpdate()->firstOrFail();
            abort_unless($record->status === 'open', 409, 'این امانت قبلاً عودت داده شده است.');
            $copy = LibraryCopy::query()->where('organization_id', $organization->id)->whereKey($record->book_copy_id)->lockForUpdate()->firstOrFail();
            abort_unless($copy->status === 'loaned', 409, 'وضعیت نسخه با امانت فعال سازگار نیست.');
            $record->update(['status' => 'returned', 'returned_on' => today()->toDateString(), 'received_by' => $request->user()->id]);
            $copy->update(['status' => 'available']);
            $audit->record('library.loan_returned', $organization->id, $record, ['returned_on' => today()->toDateString()]);

            return $record->fresh()->load(['copy.book', 'student']);
        }, 3);

        return response()->json(['loan' => $this->presentLoan($returned)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function mine(Request $request, StudentAccessScope $studentScope)
    {
        $filters = $request->validate([
            'student_id' => 'sometimes|nullable|ulid',
            'status' => 'sometimes|in:open,returned,all',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless(in_array($membership?->role_key, ['student', 'guardian'], true), 403);
        $students = $studentScope->forActiveRole($organization->id, $request->user(), $membership);
        if (! empty($filters['student_id'])) {
            abort_unless($students->whereKey($filters['student_id'])->exists(), 403, 'این دانش‌آموز به حساب شما مرتبط نیست.');
            $students->whereKey($filters['student_id']);
        }
        $studentIds = $students->pluck('id');
        $page = LibraryLoan::query()->where('organization_id', $organization->id)->whereIn('student_id', $studentIds)
            ->when(($filters['status'] ?? 'open') !== 'all', fn (Builder $loans) => $loans->where('status', $filters['status'] ?? 'open'))
            ->with([
                'copy:id,organization_id,book_id,barcode,status',
                'copy.book:id,organization_id,title,author',
                'student:id,organization_id,first_name,last_name,student_number,grade',
            ])->orderByDesc('issued_on')->orderByDesc('created_at')
            ->paginate($filters['per_page'] ?? 50)
            ->through(fn (LibraryLoan $loan) => $this->presentLoan($loan, false));

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    private function validateBook(Request $request, string $organizationId, ?string $bookId = null, bool $partial = false): array
    {
        $isbnRule = Rule::unique('library_books', 'isbn')->where(fn ($query) => $query->where('organization_id', $organizationId));
        if ($bookId) {
            $isbnRule->ignore($bookId);
        }
        $rules = [
            'title' => [$partial ? 'sometimes' : 'required', 'string', 'max:240'],
            'author' => 'sometimes|nullable|string|max:180',
            'publisher' => 'sometimes|nullable|string|max:180',
            'isbn' => [
                'sometimes', 'nullable', 'string', 'max:24',
                $isbnRule,
            ],
            'subject' => 'sometimes|nullable|string|max:120',
            'grade_level' => 'sometimes|nullable|string|max:60',
            'language' => 'sometimes|nullable|string|max:40',
            'description' => 'sometimes|nullable|string|max:1500',
        ];
        if ($partial) {
            $rules['status'] = 'sometimes|in:active,archived';
        }

        return $request->validate($rules);
    }

    private function canManage(Request $request): bool
    {
        $membership = $request->attributes->get('membership');

        return $request->user()->is_platform_admin
            || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true)
            || $membership?->hasPermission('library.manage');
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($this->canManage($request), 403, 'مدیریت کتابخانه مجاز نیست.');
    }

    private function lockManagerMembership(Request $request, string $organizationId): void
    {
        $membership = $request->attributes->get('membership');
        if (! $membership) {
            abort_unless($request->user()->is_platform_admin, 403);

            return;
        }
        $active = OrganizationMembership::query()->whereKey($membership->id)
            ->where('organization_id', $organizationId)->where('user_id', $request->user()->id)
            ->where('role_key', $membership->role_key)->activeAt()->lockForUpdate()->first();
        abort_unless($active, 403, 'عضویت یا نقش فعال شما تغییر کرده است.');
        $request->attributes->set('membership', $active);
        $this->authorizeManage($request);
    }

    private function presentBook(LibraryBook $book): array
    {
        return [
            'id' => $book->id,
            'title' => $book->title,
            'author' => $book->author,
            'publisher' => $book->publisher,
            'isbn' => $book->isbn,
            'subject' => $book->subject,
            'grade_level' => $book->grade_level,
            'language' => $book->language,
            'description' => $book->description,
            'status' => $book->status,
            'total_copies_count' => $book->total_copies_count ?? null,
            'available_copies_count' => $book->available_copies_count ?? null,
        ];
    }

    private function presentCopy(LibraryCopy $copy): array
    {
        $openLoan = $copy->relationLoaded('loans') ? $copy->loans->first() : null;

        return [
            'id' => $copy->id,
            'book_id' => $copy->book_id,
            'barcode' => $copy->barcode,
            'status' => $copy->status,
            'current_loan' => $openLoan ? [
                'id' => $openLoan->id,
                'due_on' => $openLoan->due_on?->format('Y-m-d'),
                'student' => $openLoan->student ? [
                    'name' => trim($openLoan->student->first_name.' '.$openLoan->student->last_name),
                    'student_number' => $openLoan->student->student_number,
                    'grade' => $openLoan->student->grade,
                ] : null,
            ] : null,
        ];
    }

    private function presentLoan(LibraryLoan $loan, bool $includeBarcode = true): array
    {
        return [
            'id' => $loan->id,
            'status' => $loan->status,
            'issued_on' => $loan->issued_on?->format('Y-m-d'),
            'due_on' => $loan->due_on?->format('Y-m-d'),
            'returned_on' => $loan->returned_on?->format('Y-m-d'),
            'renewal_count' => $loan->renewal_count,
            'is_overdue' => $loan->status === 'open' && $loan->due_on?->lt(today()),
            'book' => $loan->copy?->book ? [
                'id' => $loan->copy->book->id,
                'title' => $loan->copy->book->title,
                'author' => $loan->copy->book->author,
            ] : null,
            'copy' => $loan->copy ? [
                'id' => $loan->copy->id,
                'barcode' => $includeBarcode ? $loan->copy->barcode : null,
                'status' => $loan->copy->status,
            ] : null,
            'student' => $loan->student ? [
                'id' => $loan->student->id,
                'name' => trim($loan->student->first_name.' '.$loan->student->last_name),
                'student_number' => $loan->student->student_number,
                'grade' => $loan->student->grade,
            ] : null,
        ];
    }
}
