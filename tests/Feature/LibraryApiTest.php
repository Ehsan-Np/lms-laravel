<?php

namespace Tests\Feature;

use App\Models\BotConnection;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\LibraryBook;
use App\Models\LibraryCopy;
use App\Models\LibraryLoan;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class LibraryApiTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function organization(string $name): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    private function membership(Organization $organization, User $user, string $role, array $permissions = []): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => $permissions, 'status' => 'active']);
    }

    private function book(Organization $organization, User $creator, string $title = 'Reading book', string $status = 'active'): LibraryBook
    {
        return LibraryBook::create([
            'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'title' => $title,
            'author' => 'Author', 'isbn' => null, 'status' => $status, 'created_by' => $creator->id,
        ]);
    }

    private function student(Organization $organization, User $account, string $number, ?string $familyId = null): Student
    {
        return Student::create([
            'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'family_id' => $familyId,
            'user_id' => $account->id, 'student_number' => $number, 'first_name' => 'Book', 'last_name' => $number,
            'grade' => 'grade-7', 'registration_status' => 'active',
        ]);
    }

    public function test_manager_can_catalog_inventory_issue_return_and_prevent_double_issue(): void
    {
        $organization = $this->organization('Library workflow school');
        $manager = $this->user('Library manager');
        $studentUser = $this->user('Library student');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $studentUser, 'student');
        $student = $this->student($organization, $studentUser, 'LIB-ST-1');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];

        $bookResponse = $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/library/books', [
            'title' => 'The Library Book', 'author' => 'Writer', 'publisher' => 'School Press', 'isbn' => '978-600-0000000', 'subject' => 'Literature', 'grade_level' => 'grade-7',
        ])->assertCreated()->assertJsonPath('book.status', 'active');
        $bookId = $bookResponse->json('book.id');
        $copies = $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/library/books/'.$bookId.'/copies', ['barcodes' => ['LIB-001', 'LIB-002']])->assertCreated()->json('copies');
        $this->assertCount(2, $copies);
        $copyId = $copies[0]['id'];
        $dueOn = today()->addDays(14)->format('Y-m-d');

        $loanResponse = $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/library/loans', [
            'copy_id' => $copyId, 'student_id' => $student->id, 'due_on' => $dueOn,
        ])->assertCreated()->assertJsonPath('loan.status', 'open');
        $loanId = $loanResponse->json('loan.id');
        $this->assertDatabaseHas('library_copies', ['id' => $copyId, 'organization_id' => $organization->id, 'status' => 'loaned']);
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/library/loans', [
            'copy_id' => $copyId, 'student_id' => $student->id, 'due_on' => $dueOn,
        ])->assertConflict();

        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/library/loans/'.$loanId.'/renew', ['due_on' => today()->addDays(21)->format('Y-m-d')])->assertOk()->assertJsonPath('loan.renewal_count', 1);
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/library/loans/'.$loanId.'/return')->assertOk()->assertJsonPath('loan.status', 'returned');
        $this->assertDatabaseHas('library_copies', ['id' => $copyId, 'status' => 'available']);
        $this->assertDatabaseHas('library_loans', ['id' => $loanId, 'status' => 'returned', 'received_by' => $manager->id]);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'library.loan_issued']);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'library.loan_returned']);
    }

    public function test_library_manager_permission_is_tenant_scoped_and_can_be_revoked(): void
    {
        $organization = $this->organization('Library permission school');
        $otherOrganization = $this->organization('Other library school');
        $librarian = $this->user('Delegated librarian');
        $this->membership($organization, $librarian, 'staff', ['library.manage' => true]);
        $book = $this->book($organization, $librarian, 'Visible book');
        $otherBook = $this->book($otherOrganization, $librarian, 'Foreign book');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'staff'];

        $this->actingAs($librarian)->withHeaders($headers)->getJson('/api/library/books')->assertOk()->assertJsonFragment(['title' => $book->title])->assertJsonMissing(['title' => $otherBook->title]);
        $librarian->memberships()->where('organization_id', $organization->id)->firstOrFail()->update(['permissions' => []]);
        $this->actingAs($librarian)->withHeaders($headers)->postJson('/api/admin/library/books', ['title' => 'Not allowed'])->assertForbidden();
        $this->actingAs($librarian)->withHeaders($headers)->postJson('/api/admin/library/books/'.$otherBook->id.'/copies', ['barcodes' => ['X-1']])->assertForbidden();
        $this->assertDatabaseCount('library_copies', 0);
    }

    public function test_student_and_guardian_can_only_read_loans_of_linked_students_in_their_tenant(): void
    {
        $organization = $this->organization('Library privacy school');
        $otherOrganization = $this->organization('Foreign library school');
        $manager = $this->user('Library privacy manager');
        $studentUser = $this->user('Linked student');
        $guardian = $this->user('Linked guardian');
        $unrelatedGuardian = $this->user('Unrelated guardian');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $studentUser, 'student');
        $this->membership($organization, $guardian, 'guardian');
        $this->membership($organization, $unrelatedGuardian, 'guardian');
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'created_by' => $guardian->id, 'title' => 'Student family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $guardian->id, 'platform' => 'telegram', 'external_chat_id' => 'lib-guardian-'.Str::random(8), 'status' => 'active', 'connected_at' => now()]);
        $student = $this->student($organization, $studentUser, 'LIB-MINE', $family->id);
        $otherFamily = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'created_by' => $unrelatedGuardian->id, 'title' => 'Other family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $otherFamily->id, 'user_id' => $unrelatedGuardian->id, 'name' => 'Other guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $unrelatedGuardian->id, 'platform' => 'telegram', 'external_chat_id' => 'lib-other-guardian-'.Str::random(8), 'status' => 'active', 'connected_at' => now()]);
        $otherStudentUser = $this->user('Other child');
        $this->membership($organization, $otherStudentUser, 'student');
        $otherStudent = $this->student($organization, $otherStudentUser, 'LIB-OTHER', $otherFamily->id);
        $book = $this->book($organization, $manager, 'Privacy title');
        $copy = LibraryCopy::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'book_id' => $book->id, 'barcode' => 'PRIV-1', 'status' => 'loaned']);
        $loan = LibraryLoan::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'book_copy_id' => $copy->id, 'student_id' => $student->id, 'issued_by' => $manager->id, 'issued_on' => today()->toDateString(), 'due_on' => today()->addDays(14)->toDateString(), 'status' => 'open']);
        $returnedCopy = LibraryCopy::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'book_id' => $book->id, 'barcode' => 'PRIV-2', 'status' => 'available']);
        LibraryLoan::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'book_copy_id' => $returnedCopy->id, 'student_id' => $student->id, 'issued_by' => $manager->id, 'issued_on' => today()->subDays(10)->toDateString(), 'due_on' => today()->subDays(3)->toDateString(), 'returned_on' => today()->subDays(2)->toDateString(), 'status' => 'returned']);
        $otherOrgBook = $this->book($otherOrganization, $manager, 'Foreign title');
        $otherOrgCopy = LibraryCopy::create(['id' => (string) Str::ulid(), 'organization_id' => $otherOrganization->id, 'book_id' => $otherOrgBook->id, 'barcode' => 'FOREIGN-1', 'status' => 'loaned']);
        LibraryLoan::create(['id' => (string) Str::ulid(), 'organization_id' => $otherOrganization->id, 'book_copy_id' => $otherOrgCopy->id, 'student_id' => $otherStudent->id, 'issued_by' => $manager->id, 'issued_on' => today()->toDateString(), 'due_on' => today()->addDays(14)->toDateString(), 'status' => 'open']);

        $studentHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($studentUser)->withHeaders($studentHeaders)->getJson('/api/library/my-loans')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $loan->id);
        $this->actingAs($studentUser)->withHeaders($studentHeaders)->getJson('/api/library/my-loans?status=all')->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($studentUser)->withHeaders($studentHeaders)->getJson('/api/library/my-loans?student_id='.$otherStudent->id)->assertForbidden();
        $guardianHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'guardian'];
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/library/my-loans')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.student.id', $student->id);
        $this->actingAs($unrelatedGuardian)->withHeaders($guardianHeaders)->getJson('/api/library/my-loans?student_id='.$student->id)->assertForbidden();
    }

    public function test_archived_titles_are_hidden_from_catalog_and_normal_roles_cannot_manage_copies(): void
    {
        $organization = $this->organization('Library archive school');
        $manager = $this->user('Archive manager');
        $student = $this->user('Archive student');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $student, 'student');
        $active = $this->book($organization, $manager, 'Active title');
        $archived = $this->book($organization, $manager, 'Archived title', 'archived');
        $this->actingAs($student)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'student'])->getJson('/api/library/books')->assertOk()->assertJsonFragment(['title' => $active->title])->assertJsonMissing(['title' => $archived->title]);
        $this->actingAs($student)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'student'])->postJson('/api/admin/library/books', ['title' => 'Student book'])->assertForbidden();
        $this->actingAs($manager)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'])->postJson('/api/admin/library/books/'.$archived->id.'/copies', ['barcodes' => ['ARC-1']])->assertUnprocessable();
    }

    public function test_copy_barcodes_are_trimmed_and_duplicate_barcodes_are_rejected_without_partial_writes(): void
    {
        $organization = $this->organization('Library barcode school');
        $manager = $this->user('Barcode manager');
        $this->membership($organization, $manager, 'school_manager');
        $book = $this->book($organization, $manager, 'Barcode title');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];

        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/library/books/'.$book->id.'/copies', ['barcodes' => [' A-1 ', 'A-1']])->assertUnprocessable();
        $this->assertDatabaseCount('library_copies', 0);
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/library/books/'.$book->id.'/copies', ['barcodes' => [' A-1 ', 'B-2']])->assertCreated();
        $this->assertDatabaseHas('library_copies', ['organization_id' => $organization->id, 'barcode' => 'A-1']);
    }
}
