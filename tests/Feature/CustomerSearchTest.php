<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\WorkflowTestCase;

class CustomerSearchTest extends WorkflowTestCase
{
    public function test_search_matches_partial_customer_codes_excludes_blocked_and_deleted_and_converts_names(): void
    {
        $this->asRole('control');
        $db = DB::connection('totvs');
        $db->statement("CREATE TABLE sa1010 (a1_filial TEXT, a1_cod TEXT, a1_loja TEXT, a1_nome TEXT, a1_nreduz TEXT, a1_cgc TEXT, a1_vend TEXT, a1_msblql TEXT, d_e_l_e_t_ TEXT DEFAULT '', r_e_c_d_e_l_ INTEGER DEFAULT 0)");
        $row = ['a1_filial' => '0101', 'a1_cod' => '009999', 'a1_loja' => '21', 'a1_nome' => "Mu\xF1oz Caf\xE9", 'a1_nreduz' => 'MUNOZ', 'a1_vend' => '000003'];
        $db->table('sa1010')->insert($row);
        $db->table('sa1010')->insert(array_replace($row, ['a1_loja' => '18', 'a1_msblql' => '1']));
        $db->table('sa1010')->insert(array_replace($row, ['a1_loja' => '17', 'd_e_l_e_t_' => '*']));
        $db->table('sa1010')->insert(array_replace($row, ['a1_loja' => '16', 'r_e_c_d_e_l_' => 1]));
        $this->getJson('/api/empresas/totvs?q=999')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.a1_nome', 'Muñoz Café')->assertJsonPath('data.0.a1_cod', '009999')->assertJsonPath('data.0.a1_loja', '21');
        $this->getJson('/api/empresas/totvs?q=MUNOZ')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/empresas/totvs?q=9')->assertOk()->assertJsonCount(0, 'data');
    }
}
