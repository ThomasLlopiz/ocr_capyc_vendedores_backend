<?php

namespace Tests\Feature;

use App\Models\DocumentoOcr;
use App\Services\InputPdfInventory;
use App\Services\PdfArchive;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\WorkflowTestCase;

class PdfArchiveTest extends WorkflowTestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareOrders();
        Cache::flush();
        $this->asRole('control');
        $this->root = storage_path('framework/testing/pdf-archive-'.Str::uuid());
        mkdir($this->root.'/input', 0775, true);
        mkdir($this->root.'/processed');
        mkdir($this->root.'/historical');
        config(['ocr.pdfs_historicos_dir' => $this->root.'/historical']);
        config(['ocr.pdfs_dir' => $this->root.'/input', 'ocr.pdfs_procesados_dir' => $this->root.'/processed']);
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root)) {
            // Only this test's freshly generated directory can be removed.
            $base = realpath(storage_path('framework/testing'));
            $resolved = realpath($this->root);
            if ($base && $resolved && dirname($resolved) === $base && str_starts_with(basename($resolved), 'pdf-archive-')) {
                File::deleteDirectory($resolved);
            }
        }
        parent::tearDown();
    }

    private function pdf(string $file = 'sample.pdf', string $content = 'synthetic'): DocumentoOcr
    {
        $path = $this->root.'/input/'.$file;
        file_put_contents($path, '%PDF-1.4 '.$content);

        return $this->document([$this->verifiedArticle()], ['status' => 'accepted', 'original_name' => 'sample.pdf', 'storage_path' => $path, 'sha256' => hash_file('sha256', $path)]);
    }

    private function order(DocumentoOcr $doc, string $number = '000010', string $filial = '010104', int $csv = 0, int $deleted = 0): void
    {
        DB::table('sc5010')->insert(['r_e_c_n_o_' => DB::table('sc5010')->count() + 1, 'c5_filial' => $filial, 'c5_num' => $number,
            'c5_cliente' => '003426', 'c5_lojacli' => '17', 'c5_xoccli' => 'TEST', 'c5_xpdf' => $doc->original_name, 'estado_ocs' => $csv, 'r_e_c_d_e_l_' => $deleted]);
        DB::table('document_order_links')->insert(['filial' => $filial, 'order_number' => $number, 'document_id' => $doc->id]);
    }

    public function test_csv_read_does_not_archive_but_confirmation_moves_pdf_preserves_data_and_viewer_and_is_idempotent(): void
    {
        $doc = $this->pdf();
        $this->order($doc);
        $source = $doc->storage_path;
        $data = $doc->extracted;
        $this->getJson('/api/order-export/000010?filial=010104')->assertOk();
        $this->assertFileExists($source);
        $this->assertSame(0, DB::table('document_pdf_archives')->count());
        $this->putJson('/api/update-order/000010', ['filial' => '010104', 'estado_ocs' => 1])->assertOk()->assertJsonPath('pdf_archive.state', 'archived');
        $target = $doc->fresh()->storage_path;
        $this->assertFileExists($target);
        $this->assertFileDoesNotExist($source);
        $this->assertSame($doc->sha256, hash_file('sha256', $target));
        $this->assertSame('sample.pdf', $doc->fresh()->original_name);
        $this->assertSame($data, $doc->fresh()->extracted);
        $this->get('/api/documents/'.$doc->id.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->postJson('/api/orders/010104/000010/archive-pdf')->assertOk()->assertJsonPath('state', 'archived')->assertJsonPath('attempts', 1);
        $this->assertSame($target, $doc->fresh()->storage_path);
        $this->assertSame([], (new InputPdfInventory)->entries());
    }

    public function test_split_waits_for_every_active_part_and_same_number_in_another_branch_does_not_block(): void
    {
        $doc = $this->pdf();
        $this->order($doc);
        $this->order($doc, '000011');
        $this->order($doc, '000012', '010104', 0, 1);
        DB::table('sc5010')->insert(['r_e_c_n_o_' => 4, 'c5_filial' => '010103', 'c5_num' => '000010', 'estado_ocs' => 0]);
        $this->putJson('/api/update-order/000010', ['filial' => '010104', 'estado_ocs' => 1])->assertJsonPath('pdf_archive.state', 'waiting_csv');
        $this->assertFileExists($doc->storage_path);
        $this->putJson('/api/update-order/000011', ['filial' => '010104', 'estado_ocs' => 1])->assertJsonPath('pdf_archive.state', 'archived');
        $this->getJson('/api/orders/010104/000010')->assertJsonPath('document_id', $doc->id)->assertJsonPath('pdf_archive.state', 'archived');
        $this->getJson('/api/orders/010104/000011')->assertJsonPath('document_id', $doc->id)->assertJsonPath('pdf_archive.state', 'archived');
        $this->assertSame(0, (int) DB::table('sc5010')->where('c5_filial', '010103')->value('estado_ocs'));
    }

    public function test_existing_names_are_not_overwritten_and_two_originals_with_the_same_name_get_distinct_destinations(): void
    {
        file_put_contents($this->root.'/processed/sample.pdf', 'existing');
        $one = $this->pdf('one.pdf', 'one');
        $two = $this->pdf('two.pdf', 'two');
        $this->order($one, '000010', '010104', 1);
        $this->order($two, '000011', '010104', 1);
        $this->postJson('/api/orders/010104/000010/archive-pdf')->assertJsonPath('state', 'archived');
        $this->postJson('/api/orders/010104/000011/archive-pdf')->assertJsonPath('state', 'archived');
        $this->assertNotSame($one->fresh()->storage_path, $two->fresh()->storage_path);
        $this->assertSame('existing', file_get_contents($this->root.'/processed/sample.pdf'));
    }

    public function test_removal_failure_keeps_original_pointer_and_recognizes_verified_archive_without_another_move(): void
    {
        $doc = $this->pdf();
        $this->order($doc);
        $broken = new class extends PdfArchive
        {
            protected function removeSource(string $source): void
            {
                throw new \RuntimeException('Simulated move failure');
            }
        };
        $this->app->instance(PdfArchive::class, $broken);
        $this->putJson('/api/update-order/000010', ['filial' => '010104', 'estado_ocs' => 1])->assertOk()->assertJsonPath('pdf_archive.state', 'failed');
        $this->assertSame($doc->storage_path, $doc->fresh()->storage_path);
        $this->assertFileExists($doc->storage_path);
        $this->assertSame(1, (int) DB::table('sc5010')->value('estado_ocs'));
        $this->assertStringContainsString('Simulated', DB::table('document_pdf_archives')->value('last_error'));
        $this->get('/api/documents/'.$doc->id.'/pdf')->assertOk();
        $this->app->instance(PdfArchive::class, new PdfArchive);
        $this->postJson('/api/orders/010104/000010/archive-pdf')->assertJsonPath('state', 'archived')->assertJsonPath('attempts', 1);
    }

    public function test_commit_failure_restores_original_and_existing_archive_prevents_another_move(): void
    {
        $doc = $this->pdf();
        $this->order($doc, '000010', '010104', 1);
        $source = $doc->storage_path;
        $failOnce = true;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionCommitting::class, function ($event) use (&$failOnce, $source) {
            if (! $failOnce || $event->connectionName !== 'ocr_capyc_vendedores') {
                return;
            }
            $failOnce = false;
            $this->assertFileDoesNotExist($source);
            // Simulate a database rejection which rolls back the pointer at commit time.
            $event->connection->rollBack();
            throw new \RuntimeException('Simulated database commit failure');
        });
        $this->postJson('/api/orders/010104/000010/archive-pdf')->assertJsonPath('state', 'failed');
        $this->assertFileExists($source);
        $this->assertSame($source, $doc->fresh()->storage_path);
        $this->assertSame($doc->sha256, hash_file('sha256', $source));
        $this->postJson('/api/orders/010104/000010/archive-pdf')->assertJsonPath('state', 'archived');
        $this->assertFileExists($source);
        $this->assertSame($source, $doc->fresh()->storage_path);
    }

    public function test_missing_source_stays_failed_without_changing_path_or_ocr_error_and_recovers_when_restored(): void
    {
        $doc = $this->pdf();
        $source = $doc->storage_path;
        $doc->update(['error' => 'Original OCR message']);
        unlink($source);
        $this->order($doc, '000010', '010104', 1);
        $this->postJson('/api/orders/010104/000010/archive-pdf')->assertJsonPath('state', 'failed');
        $this->assertSame($source, $doc->fresh()->storage_path);
        $this->assertSame('Original OCR message', $doc->fresh()->error);
        file_put_contents($source, '%PDF-1.4 synthetic');
        $this->postJson('/api/orders/010104/000010/archive-pdf')->assertJsonPath('state', 'archived');
    }

    public function test_interrupted_copy_uses_another_target_and_interruption_after_source_removal_keeps_pdf_viewable(): void
    {
        $doc = $this->pdf();
        $this->order($doc, '000010', '010104', 1);
        $partial = $this->root.'/processed/partial.pdf';
        file_put_contents($partial, 'partial');
        DB::table('document_pdf_archives')->insert(['document_id' => $doc->id, 'source_path' => $doc->storage_path, 'target_path' => $partial, 'status' => 'pending', 'attempts' => 1]);
        $this->postJson('/api/orders/010104/000010/archive-pdf')->assertJsonPath('state', 'archived');
        $this->assertNotSame($partial, $doc->fresh()->storage_path);
        $this->assertSame('partial', file_get_contents($partial));
        // Simulate a process interruption after moving the file but before committing the pointer.
        DB::table('documentos_ocr')->where('id', $doc->id)->update(['storage_path' => $doc->storage_path]);
        DB::table('document_pdf_archives')->where('document_id', $doc->id)->update(['status' => 'pending']);
        $this->get('/api/documents/'.$doc->id.'/pdf')->assertOk();
        $this->postJson('/api/orders/010104/000010/archive-pdf')->assertJsonPath('state', 'archived');
        $this->assertFileExists($doc->fresh()->pdfAbsolutePath());
    }

    public function test_current_and_historical_archives_need_no_ledger_or_move_and_preserve_paths(): void
    {
        foreach (['processed', 'historical'] as $index => $folder) {
            $doc = $this->pdf($folder.'.pdf', $folder);
            $path = $this->root.'/'.$folder.'/'.$folder.'.pdf';
            rename($doc->storage_path, $path);
            $doc->update(['storage_path' => $path]);
            $number = '00001'.($index + 3);
            $this->order($doc, $number, '010104', 1);
            if ($folder === 'historical') {
                DB::table('document_pdf_archives')->insert(['document_id' => $doc->id, 'source_path' => $path, 'status' => 'failed', 'attempts' => 2, 'last_error' => 'Old failure']);
            }
            $this->getJson('/api/orders/010104/'.$number)->assertJsonPath('pdf_archive.state', 'archived')->assertJsonPath('pdf_archive.can_retry', false)->assertJsonPath('pdf_archive.error', null);
            $this->postJson('/api/orders/010104/'.$number.'/archive-pdf')->assertJsonPath('state', 'archived');
            $this->assertSame($path, $doc->fresh()->storage_path);
            $this->get('/api/documents/'.$doc->id.'/pdf')->assertOk();
        }
        $this->assertSame(0, app(PdfArchive::class)->retryPending());
        $this->assertSame(1, DB::table('document_pdf_archives')->count());
    }

    public function test_automatic_retry_after_copy_failure_preserves_csv_and_waits_for_split(): void
    {
        $doc = $this->pdf();
        $this->order($doc, '000010', '010104', 1);
        $this->order($doc, '000011', '010104', 0);
        $this->assertSame(0, app(PdfArchive::class)->retryPending());
        DB::table('sc5010')->where('c5_num', '000011')->update(['estado_ocs' => 1]);
        $broken = new class extends PdfArchive
        {
            protected function copyExclusive(string $source, string $target): void
            {
                throw new \RuntimeException('Simulated copy failure');
            }
        };
        $this->app->instance(PdfArchive::class, $broken);
        $this->assertSame(1, $broken->retryPending());
        $this->assertSame('failed', DB::table('document_pdf_archives')->value('status'));
        $this->assertFileExists($doc->storage_path);
        $data = $doc->extracted;
        $this->app->instance(PdfArchive::class, new PdfArchive);
        $this->artisan('pdfs:archive-pending')->assertExitCode(0);
        $this->assertSame('archived', DB::table('document_pdf_archives')->value('status'));
        $this->assertSame(2, (int) DB::table('document_pdf_archives')->value('attempts'));
        $this->assertSame($data, $doc->fresh()->extracted);
        $this->assertSame(2, DB::table('sc5010')->where('estado_ocs', 1)->count());
        $this->assertFileDoesNotExist($doc->storage_path);
        $this->get('/api/documents/'.$doc->id.'/pdf')->assertOk();
    }

    public function test_missing_pointer_finds_only_matching_archived_content(): void
    {
        $doc = $this->pdf();
        $target = $this->root.'/historical/sample.pdf';
        rename($doc->storage_path, $target);
        $this->get('/api/documents/'.$doc->id.'/pdf')->assertOk();
        $this->assertSame(realpath($target), realpath($doc->fresh()->pdfAbsolutePath()));
        file_put_contents($target, 'Different document');
        $this->assertFalse($doc->fresh()->pdfExists());
    }

    public function test_code_validation_and_verification_can_view_pdf_in_input_with_an_outdated_saved_path(): void
    {
        $doc = $this->pdf();
        $source = $doc->storage_path;
        $data = $doc->extracted;
        $data['_workflow_stage'] = 'codes';
        $doc->update(['storage_path' => '/previous-server/pdfs/sample.pdf', 'extracted' => $data]);
        $this->asRole('operador');
        $this->get('/api/documents/'.$doc->id.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(realpath($source), realpath($doc->fresh()->pdfAbsolutePath()));
        $data['_workflow_stage'] = 'verification';
        $doc->update(['extracted' => $data]);
        $this->get('/api/documents/'.$doc->id.'/pdf')->assertForbidden();
        $this->asRole('verificador');
        $this->get('/api/documents/'.$doc->id.'/pdf')->assertOk();
        $this->assertSame('/previous-server/pdfs/sample.pdf', $doc->fresh()->storage_path);
        $this->assertSame(0, DB::table('document_pdf_archives')->count());
        $this->assertFileExists($source);
    }

    public function test_input_fallback_rejects_another_pdf_with_the_same_name(): void
    {
        $doc = $this->pdf();
        $doc->update(['storage_path' => '/old-server/sample.pdf']);
        file_put_contents($this->root.'/input/sample.pdf', '%PDF-1.4 different customer');
        $this->get('/api/documents/'.$doc->id.'/pdf')->assertNotFound();
        $this->assertFalse($doc->fresh()->pdfExists());
    }

    public function test_input_pdf_is_found_after_renaming_or_extension_and_case_changes(): void
    {
        $doc = $this->pdf();
        $renamed = $this->root.'/input/OrdendeCompra_190455.PDF';
        rename($doc->storage_path, $renamed);
        $doc->update(['original_name' => 'ordendecompra_190455', 'storage_path' => '/old-server/ordendecompra_190455.pdf']);
        $this->get('/api/documents/'.$doc->id.'/pdf')->assertOk();
        $this->assertSame(realpath($renamed), realpath($doc->fresh()->pdfAbsolutePath()));
        rename($renamed, $this->root.'/input/renamed-by-user.pdf');
        $this->get('/api/documents/'.$doc->id.'/pdf')->assertOk();
        $this->assertSame('/old-server/ordendecompra_190455.pdf', $doc->fresh()->storage_path);
    }

    public function test_missing_input_directory_reports_the_pdf_name_and_logs_server_diagnostics(): void
    {
        $doc = $this->pdf();
        $doc->update(['storage_path' => '/missing/sample.pdf']);
        config(['ocr.pdfs_dir' => $this->root.'/missing-input']);
        \Illuminate\Support\Facades\Log::spy();
        $this->getJson('/api/documents/'.$doc->id.'/pdf')->assertNotFound()->assertJsonPath('message', 'No se encontró una copia disponible del PDF sample.pdf. Revisá la carpeta de entrada configurada y los permisos del servidor.');
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('Document PDF unavailable', \Mockery::on(fn ($data) => $data['document_id'] === $doc->id && $data['input_exists'] === false))->once();
    }

    public function test_archived_directory_cannot_be_input_and_readers_cannot_trigger_archival(): void
    {
        $doc = $this->pdf();
        $this->order($doc, '000010', '010104', 1);
        config(['ocr.pdfs_procesados_dir' => $this->root.'/input']);
        $this->postJson('/api/orders/010104/000010/archive-pdf')->assertJsonPath('state', 'failed');
        $this->assertFileExists($doc->storage_path);
        $this->asRole('operador');
        $this->postJson('/api/orders/010104/000010/archive-pdf')->assertForbidden();
    }
}
