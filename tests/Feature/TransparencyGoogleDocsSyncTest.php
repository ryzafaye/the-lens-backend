<?php

namespace Tests\Feature;

use App\Models\FinancialRecord;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TransparencyGoogleDocsSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUserWithRole(string $roleName, string $studentNo): User
    {
        $role = Role::firstOrCreate(['role_name' => $roleName]);

        return User::create([
            'role_id' => $role->id,
            'student_number' => $studentNo,
            'full_name' => $roleName . ' Tester',
            'email' => strtolower(str_replace(' ', '.', $roleName)) . '.' . $studentNo . '@example.test',
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
        ]);
    }

    public function test_google_docs_url_and_school_year_parsers_behave_strictly(): void
    {
        $this->assertSame('2026-2027', FinancialRecord::normalizeSchoolYear('S.Y. 2026 - 2027'));
        $this->assertSame('2024-2025', FinancialRecord::normalizeSchoolYear('2024-2025'));
        $this->assertNull(FinancialRecord::normalizeSchoolYear('2023-2024'));
        $this->assertNull(FinancialRecord::normalizeSchoolYear('2025-2027'));
        $this->assertNull(FinancialRecord::normalizeSchoolYear('invalid'));

        $std = FinancialRecord::parseGoogleDocUrl('https://docs.google.com/document/d/1AbCdEfGhIjKlMnOpQrStUvWxYz123456/edit?usp=sharing');
        $this->assertNotNull($std);
        $this->assertSame('https://docs.google.com/document/d/1AbCdEfGhIjKlMnOpQrStUvWxYz123456/preview', $std['preview_url']);
        $this->assertSame('https://docs.google.com/document/d/1AbCdEfGhIjKlMnOpQrStUvWxYz123456/view', $std['open_url']);
        $this->assertSame('https://docs.google.com/document/d/1AbCdEfGhIjKlMnOpQrStUvWxYz123456/export?format=pdf', $std['download_url']);

        $pub = FinancialRecord::parseGoogleDocUrl('https://docs.google.com/document/d/e/2PACX-1vTestPublishedDocId987654321/pub');
        $this->assertNotNull($pub);
        $this->assertSame('https://docs.google.com/document/d/e/2PACX-1vTestPublishedDocId987654321/pub?embedded=true', $pub['preview_url']);
        $this->assertSame('https://docs.google.com/document/d/e/2PACX-1vTestPublishedDocId987654321/pub', $pub['open_url']);
        $this->assertNull($pub['download_url']);

        $this->assertNull(FinancialRecord::parseGoogleDocUrl('https://docs.google.com/spreadsheets/d/1AbCdEfGhIjKlMnOp/edit'));
        $this->assertNull(FinancialRecord::parseGoogleDocUrl('https://example.com/financial.pdf'));
    }

    public function test_auditor_can_store_update_delete_one_google_doc_per_school_year_and_syncs_with_public(): void
    {
        $auditor = $this->makeUserWithRole('Auditor', '2026-0001');
        $treasurer = $this->makeUserWithRole('Treasurer', '2026-0002');
        $docUrl = 'https://docs.google.com/document/d/1FinancialDocIdForTest20262027ABC/edit?usp=sharing';

        // 1. Store S.Y. 2026-2027 Google Doc
        $createRes = $this->actingAs($auditor)->postJson('/api/executive/transparency', [
            'school_year' => 'S.Y. 2026 - 2027',
            'title' => 'S.Y. 2026-2027 Publication Financial Ledger',
            'google_doc_url' => $docUrl,
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('record.school_year', '2026-2027')
            ->assertJsonPath('record.is_google_doc', true)
            ->assertJsonPath('record.preview_url', 'https://docs.google.com/document/d/1FinancialDocIdForTest20262027ABC/preview')
            ->assertJsonPath('record.open_url', 'https://docs.google.com/document/d/1FinancialDocIdForTest20262027ABC/view')
            ->assertJsonPath('record.download_url', 'https://docs.google.com/document/d/1FinancialDocIdForTest20262027ABC/export?format=pdf');

        $recordId = $createRes->json('record.id');

        // 2. Public About transparency endpoint receives synced record immediately
        $publicRes = $this->getJson('/api/public/transparency');
        $publicRes->assertOk()
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.school_year', '2026-2027')
            ->assertJsonPath('records.0.download_url', 'https://docs.google.com/document/d/1FinancialDocIdForTest20262027ABC/export?format=pdf');

        // 3. Reject second document for same School Year 2026-2027
        $duplicateRes = $this->actingAs($treasurer)->postJson('/api/executive/transparency', [
            'school_year' => '2026-2027',
            'title' => 'Duplicate Document',
            'google_doc_url' => 'https://docs.google.com/document/d/1AnotherValidGoogleDocId999999/edit',
        ]);
        $duplicateRes->assertStatus(422)
            ->assertJsonValidationErrors('school_year');

        // 4. Reject non-Google Docs URL
        $badUrlRes = $this->actingAs($treasurer)->postJson('/api/executive/transparency', [
            'school_year' => '2025-2026',
            'title' => 'Invalid SpreadSheet URL',
            'google_doc_url' => 'https://docs.google.com/spreadsheets/d/1SheetNotAllowed123456/edit',
        ]);
        $badUrlRes->assertStatus(422)
            ->assertJsonValidationErrors('google_doc_url');

        // 5. Treasurer can update the existing 2026-2027 record link and public sync updates
        $newUrl = 'https://docs.google.com/document/d/1UpdatedLedgerDocId20262027XYZ/view';
        $updateRes = $this->actingAs($treasurer)->putJson("/api/executive/transparency/{$recordId}", [
            'school_year' => '2026-2027',
            'title' => 'S.Y. 2026-2027 Updated Audit Ledger',
            'google_doc_url' => $newUrl,
        ]);
        $updateRes->assertOk()
            ->assertJsonPath('record.title', 'S.Y. 2026-2027 Updated Audit Ledger')
            ->assertJsonPath('record.preview_url', 'https://docs.google.com/document/d/1UpdatedLedgerDocId20262027XYZ/preview');

        $this->getJson('/api/public/transparency')
            ->assertOk()
            ->assertJsonPath('records.0.title', 'S.Y. 2026-2027 Updated Audit Ledger')
            ->assertJsonPath('records.0.open_url', 'https://docs.google.com/document/d/1UpdatedLedgerDocId20262027XYZ/view');

        // 6. Delete removes from both DB and public endpoint
        $deleteRes = $this->actingAs($auditor)->deleteJson("/api/executive/transparency/{$recordId}");
        $deleteRes->assertOk();

        $this->getJson('/api/public/transparency')
            ->assertOk()
            ->assertJsonCount(0, 'records');
    }

    public function test_non_auditor_or_treasurer_cannot_mutate_transparency_records(): void
    {
        $president = $this->makeUserWithRole('President', '2026-0003');

        $this->actingAs($president)->postJson('/api/executive/transparency', [
            'school_year' => '2026-2027',
            'title' => 'Unauthorized',
            'google_doc_url' => 'https://docs.google.com/document/d/1AbCdEfGhIjKlMnOpQrStUvWxYz123456/edit',
        ])->assertStatus(403);
    }
}
