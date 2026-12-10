<?php

namespace Tests\Feature;

use App\Services\InputPdfInventory;
use App\Services\WorkflowDashboard;
use Illuminate\Support\Facades\DB;
use Tests\WorkflowTestCase;

class WorkflowDashboardTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareOrders();
    }

    private function order($document, string $number, int $generated = 0, ?string $filial = null): void
    {
        $db = DB::connection('ocr_capyc_vendedores');
        $data = $document->extracted;
        $filial ??= $data['filial'];
        $db->table('sc5010')->insert(['r_e_c_n_o_' => (int) $db->table('sc5010')->max('r_e_c_n_o_') + 1, 'c5_filial' => $filial, 'c5_num' => $number, 'c5_xpdf' => $document->original_name, 'c5_cliente' => $data['codigo'], 'c5_lojacli' => $data['tienda'], 'c5_vend1' => $data['vendedor'], 'c5_xoccli' => $data['oc_cliente'], 'c5_tes' => '1', 'estado_ocs' => $generated]);
        $db->table('sc6010')->insert(['r_e_c_n_o_' => (int) $db->table('sc6010')->max('r_e_c_n_o_') + 1, 'c6_filial' => $filial, 'c6_num' => $number, 'c6_item' => '01', 'c6_produto' => '327F-Ñ', 'c6_qtdven' => 400.5, 'c6_prcven' => 3, 'c6_tes' => '507', 'c6_um' => 'KG', 'c6_xconv' => 0, 'c6_entreg' => '20261204']);
        $db->table('document_order_links')->insert(['document_id' => $document->id, 'filial' => $filial, 'order_number' => $number]);
    }

    public function test_all_seven_stages_and_counts_use_actual_documents_and_orders(): void
    {
        $this->asRole('admin');
        $this->mock(InputPdfInventory::class)->shouldReceive('entries')->andReturn([
            ['name' => 'input.pdf', 'sha256' => hash('sha256', 'test-input'), 'modified_at' => '2026-12-04T12:00:00Z'],
            ['name' => 'same-input.pdf', 'sha256' => hash('sha256', 'test-input'), 'modified_at' => '2026-12-04T12:00:00Z'],
        ]);
        $this->document([], ['status' => 'failed', 'error' => 'No se pudieron extraer cantidades']);
        $this->document([['Codigo' => 'MISSING', 'cant.' => 1, '_found' => 'missing']]);
        $this->document([$this->verifiedArticle()]);
        $this->document([$this->verifiedArticle()], ['status' => 'accepted', 'seller_portfolio' => true]);
        $pending = $this->document([$this->verifiedArticle()], ['status' => 'accepted']);
        $this->order($pending, '000010');
        $complete = $this->document([$this->verifiedArticle()], ['status' => 'accepted']);
        $this->order($complete, '000011', 1);
        $imported = $this->document([$this->verifiedArticle()], ['status' => 'accepted']);
        $this->order($imported, '000012', 1);
        DB::connection('totvs')->table('sc5010')->insert(['c5_filial' => '010104', 'c5_num' => '000012', 'c5_cliente' => '003426', 'c5_lojacli' => '17', 'c5_xoccli' => 'TEST-OC']);
        $response = $this->getJson('/api/workflow-dashboard')->assertOk()->assertJsonPath('total', 7);
        foreach (array_keys(WorkflowDashboard::STAGES) as $stage) {
            $response->assertJsonPath('counts.'.$stage, $stage === 'unverified' ? 2 : ($stage === 'deleted' ? 0 : 1));
        }
        $rows = collect($response->json('data'))->keyBy('state');
        $this->assertStringContainsString('No se pudieron extraer cantidades', $rows['ocr_error']['reason']);
        $this->assertSame('/verificacion?document='.$rows['unverified']['document_id'], $rows['unverified']['url']);
        $this->assertStringContainsString('filial=010104', $rows['csv_pending']['url']);
        $this->assertStringContainsString('pendientes en TOTVS', $rows['csv_generated']['reason']);
    }

    public function test_split_is_complete_only_when_all_active_orders_have_csv_and_branch_is_part_of_identity(): void
    {
        $this->asRole('admin');
        $document = $this->document([$this->verifiedArticle()], ['status' => 'accepted']);
        $this->order($document, '000010');
        $this->order($document, '000011');
        $other = $this->document([$this->verifiedArticle()], ['status' => 'accepted', 'original_name' => 'other.pdf']);
        $this->order($other, '000010', 1, '010103');
        $this->getJson('/api/workflow-dashboard?pdf=sample')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.state', 'csv_pending')->assertJsonCount(2, 'data.0.orders');
        $db = DB::connection('ocr_capyc_vendedores');
        $db->table('sc5010')->where('c5_filial', '010104')->where('c5_num', '000010')->update(['estado_ocs' => 1]);
        $this->getJson('/api/workflow-dashboard?pdf=sample')->assertJsonPath('data.0.reason', '1 de 2 pedidos pendientes de exportación.');
        $db->table('sc5010')->where('c5_filial', '010104')->where('c5_num', '000011')->update(['estado_ocs' => 1]);
        $this->getJson('/api/workflow-dashboard?pdf=sample')->assertJsonPath('data.0.state', 'csv_generated');
        $db->table('sc5010')->where('c5_filial', '010104')->where('c5_num', '000011')->update(['r_e_c_d_e_l_' => 1]);
        $this->getJson('/api/workflow-dashboard?pdf=sample')->assertJsonCount(1, 'data.0.orders')->assertJsonPath('data.0.state', 'csv_generated');
    }

    public function test_filters_and_indicators_are_not_limited_to_current_page(): void
    {
        $this->asRole('admin');
        for ($i = 0; $i < 26; $i++) {
            $this->document([$this->verifiedArticle()], ['original_name' => 'sample-'.$i.'.pdf']);
        }
        $this->getJson('/api/workflow-dashboard')->assertOk()->assertJsonPath('total', 26)->assertJsonPath('counts.unverified', 26)->assertJsonCount(20, 'data');
        $this->getJson('/api/workflow-dashboard?page=2')->assertJsonPath('counts.unverified', 26)->assertJsonCount(6, 'data');
        $this->getJson('/api/workflow-dashboard?pdf=sample-25&company=prueba&client=003426&seller=000001&filial=010104&customer_order=TEST-OC&state=unverified')->assertJsonPath('total', 1);
        $this->getJson('/api/workflow-dashboard?state=csv_generated')->assertJsonPath('total', 0)->assertJsonPath('counts.unverified', 26);
    }

    public function test_navigation_respects_roles_and_unknown_roles_are_denied(): void
    {
        $this->asRole('verificador');
        $this->document([$this->verifiedArticle()]);
        $accepted = $this->document([$this->verifiedArticle()], ['status' => 'accepted', 'assigned_seller_code' => '999999']);
        $this->getJson('/api/workflow-dashboard')->assertForbidden();
        $this->asRole('control');
        $rows = collect($this->getJson('/api/workflow-dashboard')->assertOk()->json('data'))->keyBy('state');
        $this->assertSame(2, $this->getJson('/api/workflow-dashboard')->json('counts.unverified'));
        $this->assertSame('/verificacion?document='.$accepted->id, $rows['unverified']['url']);
        $this->asRole('user');
        $this->getJson('/api/workflow-dashboard')->assertForbidden();
    }

    public function test_full_document_to_order_and_split_flow_keeps_links_pdf_tes_and_responsible_user(): void
    {
        $control = $this->asRole('control');
        $document = $this->document([array_replace($this->verifiedArticle(), ['c6_prcven' => 3])]);
        $this->postJson('/api/documents/'.$document->id.'/accept')->assertOk();
        $this->asRole('verificador');
        $this->postJson('/api/buscar-precio', ['codtab' => 'AFB', 'codpro' => '327F-Ñ'])->assertForbidden();
        $document->update(['extracted' => array_replace($document->extracted, ['c5_tabela' => 'AFB'])]);
        $this->postJson('/api/documents/'.$document->id.'/orders')->assertCreated()->assertJsonPath('order_number', '000001');
        $this->postJson('/api/documents/'.$document->id.'/orders')->assertStatus(409);
        $this->actingAs($control);
        $this->getJson('/api/workflow-dashboard')->assertOk()->assertJsonPath('data.0.state', 'csv_pending')->assertJsonPath('data.0.responsible', 'Verificador');
        $data = ['filial' => '010104', 'percent' => 30];
        $version = $this->postJson('/api/split-order/000001', $data + ['preview' => true])->assertOk()->json('version');
        $this->postJson('/api/split-order/000001', $data + ['version' => $version])->assertCreated()->assertJsonPath('order_number', '000002');
        $this->getJson('/api/workflow-dashboard')->assertJsonCount(2, 'data.0.orders');
        $this->getJson('/api/orders/010104/000002')->assertOk()->assertJsonPath('c5_xpdf', 'sample.pdf')->assertJsonPath('c5_tes', '2')->assertJsonPath('document_id', $document->id);
        $this->getJson('/api/documents/'.$document->id)->assertOk();
        $this->getJson('/api/documents?scope=verification')->assertJsonPath('total', 0);
        $this->getJson('/api/sc6010?c6_filial=010104&c6_num=000002')->assertOk()->assertJsonPath('data.0.c6_tes', '557');
        $this->putJson('/api/update-order/000001', ['filial' => '010104', 'estado_ocs' => 1])->assertOk();
        $this->getJson('/api/workflow-dashboard')->assertJsonPath('data.0.reason', '1 de 2 pedidos pendientes de exportación.');
        $this->putJson('/api/update-order/000002', ['filial' => '010104', 'estado_ocs' => 1])->assertOk();
        $this->getJson('/api/workflow-dashboard')->assertJsonPath('data.0.state', 'csv_generated');
        $this->assertSame('000001', $document->fresh()->extracted['vendedor']);
        $this->assertSame('AFB', DB::connection('ocr_capyc_vendedores')->table('sc5010')->where('c5_num', '000001')->value('c5_tabela'));
        DB::connection('ocr_capyc_vendedores')->table('sc5010')->update(['d_e_l_e_t_' => '*']);
        $this->getJson('/api/documents?scope=verification')->assertJsonPath('total', 1);
        $this->assertSame(2, DB::connection('ocr_capyc_vendedores')->table('document_order_links')->count());
    }

    public function test_historical_pdf_and_duplicate_links_are_resolved_without_backfilling_records(): void
    {
        $this->asRole('admin');
        $document = $this->document([$this->verifiedArticle()], ['status' => 'accepted']);
        foreach (['000010', '000011', '000012'] as $number) {
            $this->order($document, $number);
        }
        $db = DB::connection('ocr_capyc_vendedores');
        $db->table('document_order_links')->delete(); // Isolated fixture simulating pre-existing orders.
        $db->table('sc5010')->where('c5_num', '000010')->update(['c5_ocduplicada' => '000011']);
        $db->table('sc5010')->where('c5_num', '000011')->update(['c5_ocduplicada' => '000012', 'c5_xpdf' => '']);
        $db->table('sc5010')->where('c5_num', '000012')->update(['c5_ocduplicada' => '000011', 'c5_xpdf' => '']);
        $events = $db->table('workflow_events')->count();
        $this->getJson('/api/workflow-dashboard')->assertOk()->assertJsonPath('total', 1)->assertJsonCount(3, 'data.0.orders');
        $this->assertSame(0, $db->table('document_order_links')->count());
        $this->assertSame($events, $db->table('workflow_events')->count());
        $this->getJson('/api/orders/010104/000012')->assertOk()->assertJsonPath('document_id', $document->id);
    }

    public function test_ambiguous_pdf_names_do_not_duplicate_or_assign_an_order_to_the_wrong_document(): void
    {
        $this->asRole('admin');
        $first = $this->document([$this->verifiedArticle()], ['status' => 'accepted']);
        $this->document([$this->verifiedArticle()], ['status' => 'accepted']);
        $this->order($first, '000010');
        DB::connection('ocr_capyc_vendedores')->table('document_order_links')->delete();
        $rows = $this->getJson('/api/workflow-dashboard')->assertOk()->assertJsonPath('total', 3)->json('data');
        $this->assertSame(1, array_sum(array_map(fn ($row) => count($row['orders']), $rows)));
        $orphan = collect($rows)->firstWhere('state', 'csv_pending');
        $this->assertNull($orphan['document_id']);
        $this->assertStringContainsString('inequívoca', $orphan['reason']);
        $this->getJson('/api/orders/010104/000010')->assertOk()->assertJsonPath('document_id', null);
    }

    public function test_ocr_error_corrected_product_and_reverification_update_both_lists(): void
    {
        $control = $this->asRole('control');
        $document = $this->document([], ['status' => 'failed', 'error' => 'No se pudieron extraer artículos']);
        $this->getJson('/api/workflow-dashboard')->assertJsonPath('data.0.state', 'ocr_error');
        $this->mock(\App\Services\DespachadorOcr::class)->shouldReceive('procesar')->once()->andReturnUsing(function ($doc) {
            $doc->update(['status' => 'review', 'error' => null, 'extracted' => array_replace($doc->extracted, ['articulos' => [['Codigo' => 'WRONG', 'cant.' => '400.5', '_found' => 'missing']]])]);

            return $doc;
        });
        $this->postJson('/api/documents/'.$document->id.'/retry')->assertOk();
        $this->getJson('/api/pending-codes')->assertJsonPath('total', 1);
        $this->getJson('/api/workflow-dashboard')->assertJsonPath('data.0.state', 'code_issue');
        $data = $document->fresh()->extracted;
        $data['articulos'][0]['Codigo'] = '327F-Ñ';
        $this->putJson('/api/documents/'.$document->id, $data)->assertOk();
        $this->postJson('/api/documents/'.$document->id.'/verify-products')->assertOk()->assertJsonPath('extracted.articulos.0._found', 'ok');
        $this->getJson('/api/pending-codes')->assertJsonPath('data.0.state', 'ready');
        $this->getJson('/api/workflow-dashboard')->assertJsonPath('data.0.state', 'code_issue');
        $this->postJson('/api/documents/'.$document->id.'/accept')->assertOk();
        $this->asRole('verificador');
        $this->getJson('/api/documents?scope=verification')->assertJsonPath('total', 1);
        $this->actingAs($control);
        $this->getJson('/api/workflow-dashboard')->assertJsonPath('data.0.state', 'unverified');
    }

    public function test_unknown_roles_cannot_mutate_orders_or_configure_ocr(): void
    {
        $this->asRole('user');
        $this->putJson('/api/update-order/000010', ['filial' => '010104'])->assertForbidden();
        $this->postJson('/api/split-order/000010', ['filial' => '010104'])->assertForbidden();
        $this->asRole('verificador');
        $this->postJson('/api/ocr-configurations', [])->assertForbidden();
    }
}
