<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\WorkflowTestCase;

class OrderClientFilterTest extends WorkflowTestCase
{
    public function test_client_filter_uses_existing_column_preserves_zeroes_and_filters_before_pagination(): void
    {
        $this->prepareOrders();
        $this->asRole('control');
        $rows = [
            ['c5_filial' => '010103', 'c5_cliente' => '003426 '],
            ['c5_filial' => '010104', 'c5_cliente' => '003426'],
            ['c5_filial' => '010103', 'c5_cliente' => '003426', 'r_e_c_d_e_l_' => 3],
            ['c5_filial' => '010103', 'c5_cliente' => '003426', 'd_e_l_e_t_' => '*'],
            ['c5_filial' => '010103', 'c5_cliente' => '009999'],
        ];
        foreach ($rows as $i => $values) {
            DB::table('sc5010')->insert(array_merge(['r_e_c_n_o_' => $i + 1, 'c5_num' => '000010', 'estado_ocs' => 0], $values));
        }
        $this->getJson('/api/sc5010?cliente_num=003426&limit=1')->assertOk()->assertJsonPath('total', 2)->assertJsonCount(1, 'data')->assertJsonPath('last_page', 2);
        $this->getJson('/api/sc5010?cliente_num=%20003426%20')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/api/sc5010?cliente_num=00')->assertOk()->assertJsonPath('total', 3);
        $this->getJson('/api/sc5010?cliente_num=009999')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/sc5010?cliente_num=%25')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/sc5010?cliente_num=3426')->assertOk()->assertJsonPath('total', 2);
    }
}
