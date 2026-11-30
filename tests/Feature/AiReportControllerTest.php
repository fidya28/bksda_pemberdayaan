<?php

namespace Tests\Feature;

use App\Models\Kelompok;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiReportControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.ai.provider', 'gemini');
        config()->set('services.groq.api_key', '');
    }

    public function test_report_index_renders_filters_for_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('ai.reports.index'))
            ->assertOk()
            ->assertSee('Jenis Laporan')
            ->assertSee('Kelompok');
    }

    public function test_monev_report_without_notes_displays_notice_without_calling_gemini(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->create(['role' => 'admin']);
        Kelompok::query()->create(['nama_kelompok' => 'Kelompok Tanpa Catatan']);

        $this->actingAs($admin)
            ->post(route('ai.reports.preview'), ['type' => 'monev'])
            ->assertOk()
            ->assertSee('Data catatan Monev belum tersedia')
            ->assertSee('Kelompok Tanpa Catatan');

        Http::assertNothingSent();
    }

    public function test_admin_can_preview_and_export_a_database_report_as_word(): void
    {
        Http::preventStrayRequests();
        config()->set('services.gemini.api_key', 'test-api-key');
        config()->set('services.gemini.model', 'gemini-report-test');
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'pendahuluan' => '**Laporan ini** merangkum data kelompok binaan.',
                            'gambaran_umum' => "# Gambaran umum\nTerdapat satu kelompok dalam cakupan laporan.",
                            'hasil_analisis' => 'Data bantuan dan `anggota` dihitung dari database.',
                            'kesimpulan' => '__Informasi kelompok__ tersedia untuk ditinjau.',
                            'rekomendasi' => ['- Perbarui **data kelompok** secara berkala.'],
                        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    ]]],
                ]],
            ]),
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        Kelompok::query()->create([
            'nama_kelompok' => 'Kelompok Laporan',
            'tahun_pembinaan' => 2024,
            'jumlah_anggota_laki_laki' => 2,
            'jumlah_anggota_perempuan' => 3,
            'jumlah_bantuan' => 1000000,
        ]);

        $preview = $this->actingAs($admin)
            ->post(route('ai.reports.preview'), [
                'type' => 'groups',
                'period_start' => 2024,
                'period_end' => 2024,
            ])
            ->assertOk()
            ->assertSee('Laporan Kelompok Binaan')
            ->assertSee('Kelompok Laporan')
            ->assertSee('Perbarui data kelompok secara berkala.');

        Http::assertSent(function (Request $request): bool {
            $sentContent = data_get($request->data(), 'contents.0.parts.0.text', '');
            $systemInstruction = data_get($request->data(), 'systemInstruction.parts.0.text', '');

            return $request->hasHeader('x-goog-api-key', 'test-api-key')
                && str_contains($request->url(), '/models/gemini-report-test:generateContent')
                && data_get($request->data(), 'generationConfig.responseMimeType') === 'application/json'
                && str_contains($systemInstruction, 'tanpa sintaks Markdown')
                && str_contains($sentContent, '"summary":{"total":1')
                && str_contains($sentContent, '"male_members":2,"female_members":3');
        });

        $sections = $preview->viewData('report')['sections'];
        $this->assertSame('Laporan ini merangkum data kelompok binaan.', $sections['pendahuluan']);
        $this->assertSame("Gambaran umum\nTerdapat satu kelompok dalam cakupan laporan.", $sections['gambaran_umum']);
        $this->assertSame('Data bantuan dan anggota dihitung dari database.', $sections['hasil_analisis']);
        $this->assertSame('Informasi kelompok tersedia untuk ditinjau.', $sections['kesimpulan']);
        $this->assertSame(['Perbarui data kelompok secara berkala.'], $sections['rekomendasi']);

        $reportId = $preview->viewData('reportId');
        $this->assertIsString($reportId);

        $this->get(route('ai.reports.word', $reportId))
            ->assertOk()
            ->assertHeader('content-type', 'application/msword; charset=UTF-8');
    }

    public function test_gemini_api_error_keeps_statistics_in_the_report_preview(): void
    {
        Http::preventStrayRequests();
        config()->set('services.gemini.api_key', 'test-api-key');
        config()->set('services.gemini.model', 'gemini-report-primary');
        config()->set('services.gemini.fallback_model', 'gemini-report-fallback');
        config()->set('services.gemini.max_attempts', 1);
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent' => Http::response([
                'error' => ['code' => 503, 'status' => 'UNAVAILABLE'],
            ], 503),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        Kelompok::query()->create([
            'nama_kelompok' => 'Kelompok Statistik',
            'tahun_pembinaan' => 2024,
        ]);

        $preview = $this->actingAs($admin)
            ->from(route('ai.reports.index'))
            ->post(route('ai.reports.preview'), [
                'type' => 'groups',
                'period_start' => 2024,
            ])
            ->assertOk()
            ->assertSee('Statistik terhitung dari database')
            ->assertSee('Narasi AI tidak berhasil dibuat');

        $report = $preview->viewData('report');
        $this->assertSame(1, $report['summary']['total']);
        $this->assertNull($report['sections']);
        $this->assertSame(2024, $preview->viewData('filters')['period_start']);

        $reportId = $preview->viewData('reportId');
        $this->assertIsString($reportId);
        $word = $this->get(route('ai.reports.word', $reportId))
            ->assertOk()
            ->assertHeader('content-type', 'application/msword; charset=UTF-8');
        $this->assertStringContainsString('Statistik Database', $word->streamedContent());
        $this->assertStringContainsString('Narasi AI tidak berhasil dibuat', $word->streamedContent());
    }

    public function test_gemini_empty_response_keeps_statistics_in_the_report_preview(): void
    {
        Http::preventStrayRequests();
        config()->set('services.gemini.api_key', 'test-api-key');
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => '']]],
                ]],
            ]),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $preview = $this->actingAs($admin)
            ->from(route('ai.reports.index'))
            ->post(route('ai.reports.preview'), ['type' => 'groups'])
            ->assertOk()
            ->assertSee('Statistik terhitung dari database')
            ->assertSee('Narasi AI tidak berhasil dibuat');

        $this->assertSame([], $preview->viewData('report')['records']);
    }

    public function test_gemini_timeout_keeps_statistics_in_the_report_preview(): void
    {
        Http::preventStrayRequests();
        config()->set('services.gemini.api_key', 'test-api-key');
        config()->set('services.gemini.model', 'gemini-report-primary');
        config()->set('services.gemini.fallback_model', 'gemini-report-fallback');
        config()->set('services.gemini.max_attempts', 1);
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent' => Http::failedConnection(
                'The request timed out.',
            ),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $preview = $this->actingAs($admin)
            ->from(route('ai.reports.index'))
            ->post(route('ai.reports.preview'), ['type' => 'groups'])
            ->assertOk()
            ->assertSee('Statistik terhitung dari database')
            ->assertSee('Narasi AI tidak berhasil dibuat');

        $this->assertSame(0, $preview->viewData('report')['summary']['total']);
    }

    public function test_report_period_must_be_in_ascending_order(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('ai.reports.index'))
            ->post(route('ai.reports.preview'), [
                'type' => 'groups',
                'period_start' => 2025,
                'period_end' => 2024,
            ])
            ->assertRedirect(route('ai.reports.index'))
            ->assertSessionHasErrors([
                'period_end' => 'Akhir periode harus sama atau lebih besar dari awal periode.',
            ]);
    }
}
