<?php

namespace Tests\Feature;

use App\Services\InputPdfInventory;
use App\Services\TotvsOrderStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\WorkflowTestCase;

class WorkflowStageAdjustmentsTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareOrders();
        Cache::flush();
    }

    public function test_advance_requires_six_ocr_headers_and_codes_stage_rejects_unresolved_products(): void
    {
        $control = $this->asRole('control');
        $doc = $this->document([['Codigo' => 'UNKNOWN', 'cant.' => 1]]);
        $doc->update(['extracted' => array_replace($doc->extracted, ['oc_cliente' => 'TEST-OC', '_workflow_stage' => 'ocr'])]);
        $this->postJson('/api/documents/'.$doc->id.'/advance')->assertOk()->assertJsonPath('workflow_stage', 'codes');
        $this->asRole('operador');
        $this->postJson('/api/documents/'.$doc->id.'/advance')->assertUnprocessable();
        $this->assertSame('codes', $doc->fresh()->extracted['_workflow_stage']);
        foreach (['empresa', 'codigo', 'tienda', 'filial', 'vendedor', 'oc_cliente'] as $field) {
            $this->actingAs($control);
            $missing = $this->document([$this->verifiedArticle()]);
            $missing->update(['extracted' => array_replace($missing->extracted, ['_workflow_stage' => 'ocr', $field => ''])]);
            $this->postJson('/api/documents/'.$missing->id.'/advance')->assertUnprocessable();
            $this->assertSame('ocr', $missing->fresh()->extracted['_workflow_stage']);
        }
    }

    public function test_ocr_header_rejects_whitespace_zero_values_and_unknown_branches_before_any_change(): void
    {
        $this->asRole('control');
        foreach ([['empresa', '   '], ['codigo', ' 000000 '], ['tienda', '  '], ['vendedor', '000000'], ['vendedor', true], ['filial', '010105'], ['filial', '0'], ['oc_cliente', '   '], ['oc_cliente', '000'], ['oc_cliente', str_repeat('A', 91)]] as [$field, $value]) {
            $doc = $this->document([['Codigo' => 'UNKNOWN', 'cant.' => 1]]);
            $doc->update(['extracted' => array_replace($doc->extracted, ['_workflow_stage' => 'ocr', $field => $value])]);
            $before = $doc->fresh()->getAttributes();
            $this->postJson('/api/documents/'.$doc->id.'/advance')->assertUnprocessable();
            $this->assertSame($before, $doc->fresh()->getAttributes());
        }
    }

    public function test_both_permitted_branches_allow_unresolved_codes_to_advance_with_customer_purchase_order(): void
    {
        $this->asRole('control');
        foreach (['010103', '010104'] as $branch) {
            $doc = $this->document([['Codigo' => 'UNKNOWN', 'cant.' => 1]]);
            $doc->update(['extracted' => array_replace($doc->extracted, ['_workflow_stage' => 'ocr', 'filial' => $branch, 'oc_cliente' => 'TEST-OC'])]);
            $this->postJson('/api/documents/'.$doc->id.'/advance')->assertOk()->assertJsonPath('workflow_stage', 'codes');
        }
    }

    public function test_empty_articles_do_not_skip_code_validation_and_ocr_header_can_be_saved(): void
    {
        $this->asRole('control');
        $doc = $this->document([]);
        $data = array_replace($doc->extracted, ['_workflow_stage' => 'ocr']);
        $doc->update(['extracted' => $data]);
        $this->putJson('/api/documents/'.$doc->id, $data)->assertOk();
        $this->postJson('/api/documents/'.$doc->id.'/advance')->assertOk()->assertJsonPath('workflow_stage', 'codes');
        $this->getJson('/api/pending-codes?document_id='.$doc->id)->assertJsonPath('total', 1);
        $this->postJson('/api/documents/'.$doc->id.'/advance')->assertUnprocessable();
    }

    public function test_inventory_excludes_advanced_and_created_orders_and_links_existing_records(): void
    {
        $this->asRole('control');
        $ocr = $this->document([$this->verifiedArticle()]);
        $verification = $this->document([$this->verifiedArticle()], ['status' => 'accepted']);
        $this->mock(InputPdfInventory::class)->shouldReceive('entries')->andReturn([
            ['name' => 'new.pdf', 'id' => 'new.pdf', 'sha256' => hash('sha256', 'new')],
            ['name' => 'processed.pdf', 'id' => 'processed.pdf', 'sha256' => $ocr->sha256],
            ['name' => 'advanced.pdf', 'id' => 'advanced.pdf', 'sha256' => $verification->sha256],
        ]);
        $this->getJson('/api/input-pdfs')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.document_id', $ocr->id);
        $this->getJson('/api/input-pdfs/pdf?name=../private.pdf')->assertUnprocessable();
        $this->asRole('operador');
        $this->getJson('/api/input-pdfs/pdf?name=new.pdf')->assertForbidden();
    }

    public function test_named_endpoints_use_the_expected_methods_and_role_checks(): void
    {
        $this->assertSame('/api/documents/119/advance', route('documents.advance', ['document' => 119], false));
        $this->assertSame('/api/orders/010103/603477/totvs', route('orders.totvs', ['filial' => '010103', 'number' => '603477'], false));
        $this->asRole('verificador');
        $doc = $this->document([$this->verifiedArticle()], ['status' => 'accepted']);
        $this->postJson('/api/documents/'.$doc->id.'/advance')->assertForbidden();
        $this->getJson('/api/orders/010103/603477/totvs')->assertForbidden();
    }

    public function test_totvs_is_checked_in_batches_with_selects_and_manual_refresh_invalidates_dashboard_cache(): void
    {
        $headers = collect(range(1, 205))->map(fn ($n) => (object) ['c5_filial' => '010104', 'c5_num' => str_pad($n, 6, '0', STR_PAD_LEFT), 'c5_cliente' => '003426', 'c5_lojacli' => '17', 'c5_xoccli' => 'TEST', 'estado_ocs' => 1]);
        $db = DB::connection('totvs');
        $db->enableQueryLog();
        $service = app(TotvsOrderStatus::class);
        $statuses = $service->check($headers);
        $queries = $db->getQueryLog();
        $this->assertCount(3, $queries);
        foreach ($queries as $query) {
            $this->assertStringStartsWith('select', strtolower($query['query']));
        }
        $this->assertCount(205, $statuses);
        $header = (array) $headers->first();
        unset($header['estado_ocs']);
        $db->table('sc5010')->insert($header);
        $service->check(collect([$headers->first()]), true);
        $this->assertSame('incorporated', $service->check($headers)['010104:000001']['state']);
        $this->assertSame('pending', $service->check($headers)['010104:000002']['state']);
    }
}
