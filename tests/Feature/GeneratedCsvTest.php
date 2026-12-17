<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\WorkflowTestCase;

class GeneratedCsvTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareOrders();
        Cache::flush();
        $this->asRole('verificador');
    }

    private function order(string $number, string $branch = '010104', int $csv = 1, int $deleted = 0): void
    {
        DB::table('sc5010')->insert(['r_e_c_n_o_' => DB::table('sc5010')->count() + 1, 'c5_filial' => $branch, 'c5_num' => $number,
            'c5_cliente' => '003426', 'c5_xnomcli' => 'Cliente prueba', 'c5_xoccli' => 'TEST-OC', 'estado_ocs' => $csv, 'r_e_c_d_e_l_' => $deleted]);
    }

    public function test_lists_only_generated_active_orders_pending_in_totvs_before_pagination(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->order(str_pad((string) $i, 6, '0', STR_PAD_LEFT));
        }
        $this->order('000025', '010103');
        $this->order('999999', '010104', 0);
        $this->order('999998', '010104', 1, 1);
        foreach (['000001' => 0, '000002' => 2] as $num => $deleted) {
            DB::connection('totvs')->table('sc5010')->insert(['c5_filial' => '010104', 'c5_num' => $num, 'r_e_c_d_e_l_' => $deleted]);
        }
        $this->getJson('/api/generated-csv')->assertOk()->assertJsonPath('total', 24)->assertJsonCount(20, 'data')->assertJsonPath('last_page', 2);
        $this->getJson('/api/generated-csv?page=2')->assertJsonCount(4, 'data');
        $this->getJson('/api/generated-csv?q=000025')->assertJsonPath('total', 2);
        $this->getJson('/api/generated-csv?q=TEST-OC')->assertJsonPath('total', 24);
        $this->getJson('/api/generated-csv?q=999999')->assertJsonPath('total', 0);
        DB::connection('totvs')->statement('DROP TABLE sc5010');
        Cache::flush();
        $this->getJson('/api/generated-csv')->assertJsonPath('total', 0);
    }

    public function test_download_uses_saved_branch_items_and_does_not_change_generation_or_other_branch(): void
    {
        $this->order('000010');
        $this->order('000010', '010103');
        foreach (['010104' => '557', '010103' => '507'] as $branch => $tes) {
            DB::table('sc6010')->insert(['r_e_c_n_o_' => DB::table('sc6010')->count() + 1, 'c6_filial' => $branch, 'c6_num' => '000010',
                'c6_item' => '01', 'c6_produto' => '327F-Ñ', 'c6_tes' => $tes, 'c6_qtdven' => 400, 'c6_entreg' => '20270102']);
        }
        DB::table('sc6010')->insert(['r_e_c_n_o_' => 3, 'c6_filial' => '010104', 'c6_num' => '000010', 'c6_item' => '02', 'd_e_l_e_t_' => '*']);
        $this->getJson('/api/generated-csv/010104/000010/export')->assertOk()->assertJsonPath('header.c5_filial', '010104')
            ->assertJsonPath('items.0.c6_tes', '557')->assertJsonPath('items.0.c6_entreg', '20270102')->assertJsonCount(1, 'items');
        $this->getJson('/api/generated-csv/010103/000010/export')->assertJsonPath('items.0.c6_tes', '507');
        $this->assertSame(2, DB::table('sc5010')->where('estado_ocs', 1)->count());
        $this->assertSame(0, DB::table('document_pdf_archives')->count());
        $this->order('000011', '010104', 0);
        $this->getJson('/api/generated-csv/010104/000011/export')->assertNotFound();
        DB::connection('totvs')->table('sc5010')->insert(['c5_filial' => '010104', 'c5_num' => '000010']);
        Cache::flush();
        $this->getJson('/api/generated-csv/010104/000010/export')->assertStatus(409);
        $this->getJson('/api/generated-csv/010104/000010/pdf')->assertStatus(409);
    }

    public function test_verifier_can_validate_codes_and_advance_only_resolved_documents(): void
    {
        $doc = $this->document([['Codigo' => 'MISSING', 'cant.' => 400]], ['extracted' => ['empresa' => 'Empresa prueba', 'codigo' => '003426', 'tienda' => '17', 'filial' => '010104', 'vendedor' => '000001', 'oc_cliente' => 'TEST', '_workflow_stage' => 'codes', 'articulos' => [['Codigo' => 'MISSING', 'cant.' => 400]]]]);
        $this->getJson('/api/documents?scope=codes')->assertOk();
        $this->getJson('/api/pending-codes')->assertOk();
        $this->postJson('/api/documents/'.$doc->id.'/advance')->assertUnprocessable();
        $data = $doc->fresh()->extracted;
        $data['articulos'] = [$this->verifiedArticle()];
        $doc->update(['extracted' => $data]);
        $this->postJson('/api/documents/'.$doc->id.'/advance')->assertOk()->assertJsonPath('workflow_stage', 'verification');
        $this->getJson('/api/documents/'.$doc->id)->assertOk();
        $this->getJson('/api/sc5010')->assertForbidden();
        $this->putJson('/api/update-order/000010', ['filial' => '010104'])->assertForbidden();
        $this->asRole('operador');
        $this->getJson('/api/generated-csv')->assertForbidden();
        $this->getJson('/api/generated-csv/010104/000010/export')->assertForbidden();
        $this->getJson('/api/generated-csv/010104/000010/pdf')->assertForbidden();
    }
}
