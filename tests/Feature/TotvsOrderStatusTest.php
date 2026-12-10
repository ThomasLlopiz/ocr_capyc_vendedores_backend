<?php

namespace Tests\Feature;

use App\Services\OrderDocumentRelations;
use App\Services\TotvsOrderStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\WorkflowTestCase;

class TotvsOrderStatusTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareOrders();
        Cache::flush();
    }

    private function header(array $values = []): object
    {
        return (object) array_replace(['c5_filial' => '010104', 'c5_num' => '000010', 'c5_cliente' => '003426', 'c5_lojacli' => '17', 'c5_xoccli' => 'TEST-OC', 'estado_ocs' => 1], $values);
    }

    private function state(object $header, bool $refresh = true): string
    {
        return app(TotvsOrderStatus::class)->check(collect([$header]), $refresh)[OrderDocumentRelations::key($header->c5_filial, $header->c5_num)]['state'];
    }

    private function incorporate(object $header, array $values = []): void
    {
        $data = (array) $header;
        unset($data['estado_ocs']);
        DB::connection('totvs')->table('sc5010')->insert(array_replace($data, $values));
    }

    public function test_import_requires_only_active_branch_and_number_regardless_of_customer_store_or_purchase_order(): void
    {
        $header = $this->header();
        $this->assertSame('csv_pending', $this->state($this->header(['estado_ocs' => 0])));
        $this->assertSame('csv_generated', $this->state($header));
        $this->incorporate($header, ['c5_filial' => '010103']);
        $this->assertSame('csv_generated', $this->state($header));
        foreach (['c5_cliente' => '999999', 'c5_xoccli' => 'ANOTHER-OC', 'c5_lojacli' => '99'] as $column => $value) {
            DB::connection('totvs')->table('sc5010')->where('c5_filial', '010104')->delete();
            $this->incorporate($header, [$column => $value]);
            $this->assertSame('incorporated', $this->state($header));
        }
        DB::connection('totvs')->table('sc5010')->where('c5_filial', '010104')->delete();
        $this->incorporate($header, ['c5_num' => '000010   ', 'c5_xoccli' => 'TEST-OC   ']);
        $this->assertSame('incorporated', $this->state($header));
        $this->assertSame('incorporated', $this->state($this->header(['c5_cliente' => '', 'c5_lojacli' => '', 'c5_xoccli' => ''])));
    }

    public function test_only_active_record_flag_matters_and_duplicate_active_matches_confirm_existence(): void
    {
        $header = $this->header();
        $this->incorporate($header, ['r_e_c_d_e_l_' => 1]);
        $this->assertSame('csv_generated', $this->state($header));
        $this->incorporate($header, ['d_e_l_e_t_' => '*']);
        $this->assertSame('incorporated', $this->state($header));
        $this->incorporate($header);
        $this->assertSame('incorporated', $this->state($header));
        DB::connection('totvs')->statement('DROP TABLE sc5010'); // Only the isolated test database.
        $this->assertSame('unknown', $this->state($header));
    }

    public function test_only_the_four_supported_statuses_are_returned_and_legacy_comparison_cache_is_not_used(): void
    {
        $this->assertSame(['csv_pending', 'csv_generated', 'incorporated', 'unknown'], array_keys(TotvsOrderStatus::LABELS));
        $header = $this->header();
        $identity = collect([[$header->c5_filial, $header->c5_num, $header->c5_cliente, $header->c5_lojacli, $header->c5_xoccli, 1]]);
        Cache::put('totvs-orders:initial:'.hash('sha256', $identity->toJson()), ['010104:000010' => ['state' => 'mismatch']], 30);
        $this->incorporate($header, ['c5_cliente' => '', 'c5_lojacli' => '', 'c5_xoccli' => '']);
        $this->assertSame('incorporated', $this->state($header, false));
    }

    public function test_manual_refresh_bypasses_cache_without_changing_local_export_state_or_totvs_records(): void
    {
        $this->asRole('control');
        $header = $this->header();
        DB::table('sc5010')->insert((array) $header + ['r_e_c_n_o_' => 1]);
        $this->assertSame('csv_generated', $this->state($header, false));
        $this->incorporate($header);
        $this->assertSame('csv_generated', $this->state($header, false));
        $before = DB::connection('totvs')->table('sc5010')->get()->toJson();
        $this->getJson('/api/orders/010104/000010/totvs?refresh=1')->assertOk()->assertJsonPath('state', 'incorporated');
        $this->assertSame(1, (int) DB::table('sc5010')->value('estado_ocs'));
        $this->assertSame($before, DB::connection('totvs')->table('sc5010')->get()->toJson());
    }

    public function test_split_oc_is_hidden_only_after_every_active_order_is_confirmed_and_counts_cover_all_rows(): void
    {
        $this->asRole('control');
        $document = $this->document([$this->verifiedArticle()], ['status' => 'accepted']);
        foreach (['000010', '000011'] as $index => $number) {
            DB::table('sc5010')->insert((array) $this->header(['c5_num' => $number]) + ['r_e_c_n_o_' => $index + 1]);
            DB::table('sc6010')->insert(['c6_filial' => '010104', 'c6_num' => $number, 'c6_item' => '01', 'r_e_c_n_o_' => $index + 1]);
            DB::table('document_order_links')->insert(['filial' => '010104', 'order_number' => $number, 'document_id' => $document->id]);
        }
        $this->getJson('/api/workflow-dashboard')->assertJsonPath('counts.csv_generated', 1)->assertJsonPath('total', 1);
        $this->incorporate($this->header(), ['c5_cliente' => 'OTHER', 'c5_lojacli' => '99', 'c5_xoccli' => 'OTHER-OC']);
        Cache::flush();
        $this->getJson('/api/workflow-dashboard')->assertJsonPath('counts.incorporated', 0)->assertJsonPath('data.0.reason', '1 de 2 pedidos pendientes en TOTVS.');
        $this->incorporate($this->header(['c5_num' => '000011']), ['c5_cliente' => 'OTHER', 'c5_xoccli' => 'OTHER-OC']);
        Cache::flush();
        $this->getJson('/api/workflow-dashboard')->assertJsonPath('counts.incorporated', 1)->assertJsonPath('total', 0);
    }
}
