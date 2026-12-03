<?php

namespace Tests\Feature;

use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Isolated in-memory databases: never connect to the configured business databases.
class SplitTestConnection extends SQLiteConnection
{
    public bool $failItemInsert = false;

    public function select($query, $bindings = [], $useReadPdo = true)
    {
        return parent::select(str_replace(' ~ ', ' REGEXP ', $query), $bindings, $useReadPdo);
    }

    public function statement($query, $bindings = [])
    {
        if (str_starts_with($query, 'LOCK TABLE')) {
            return true; // PostgreSQL table locks have no SQLite equivalent.
        }
        if ($this->failItemInsert && str_starts_with($query, 'insert into "sc6010"')) {
            throw new \RuntimeException('Simulated insert failure');
        }

        return parent::statement($query, $bindings);
    }
}

class OrderSplitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        DB::extend('split_test', function ($config, $name) {
            $pdo = new \PDO('sqlite::memory:');
            $pdo->sqliteCreateFunction('regexp', fn ($pattern, $value) => preg_match('/'.$pattern.'/', $value));

            return new SplitTestConnection($pdo, ':memory:', '', ['name' => $name]);
        });
        foreach (['ocr_capyc_vendedores', 'totvs'] as $name) {
            config(["database.connections.$name" => ['driver' => 'split_test']]);
            DB::purge($name);
            $db = DB::connection($name);
            $db->statement('CREATE TABLE sc5010 (r_e_c_n_o_ INTEGER PRIMARY KEY, c5_filial TEXT, c5_num TEXT, c5_tes TEXT, c5_ocduplicada TEXT, c5_xpdf TEXT, estado_ocs INTEGER DEFAULT 0, r_e_c_d_e_l_ INTEGER DEFAULT 0)');
            $db->statement('CREATE TABLE sc6010 (r_e_c_n_o_ INTEGER PRIMARY KEY, c6_filial TEXT, c6_num TEXT, c6_item TEXT, c6_produto TEXT, c6_qtdven NUMERIC, c6_qtdlib NUMERIC, c6_qtdemp NUMERIC, c6_qtdemp2 NUMERIC, c6_unsven NUMERIC, c6_xconv NUMERIC, c6_prcven NUMERIC, c6_valor NUMERIC, c6_tes TEXT, c6_entreg TEXT, r_e_c_d_e_l_ INTEGER DEFAULT 0)');
        }
        $db = DB::connection('ocr_capyc_vendedores');
        foreach (['01', '02'] as $index => $branch) {
            $db->table('sc5010')->insert(['r_e_c_n_o_' => $index + 1, 'c5_filial' => $branch, 'c5_num' => '000010', 'c5_tes' => '1', 'c5_xpdf' => 'sample.pdf']);
            $db->table('sc6010')->insert(['r_e_c_n_o_' => $index + 1, 'c6_filial' => $branch, 'c6_num' => '000010', 'c6_item' => '01', 'c6_produto' => 'SAMPLE', 'c6_qtdven' => 300960, 'c6_xconv' => 1056, 'c6_prcven' => 2, 'c6_tes' => '507']);
        }
        DB::connection('totvs')->table('sc5010')->insert(['r_e_c_n_o_' => 1, 'c5_filial' => '01', 'c5_num' => '000020']);
        DB::connection('totvs')->table('sc5010')->insert(['r_e_c_n_o_' => 2, 'c5_filial' => '02', 'c5_num' => '009999']);
    }

    public function test_splits_and_persists_each_percentage_without_touching_other_branches(): void
    {
        foreach ([50 => [143, 143], 30 => [200, 86], 70 => [86, 200]] as $percent => [$oldBoxes, $newBoxes]) {
            $this->setUpDatabasesForNextSplit();
            $preview = $this->postJson('/api/split-order/000010', ['filial' => '01', 'percent' => $percent, 'preview' => true])
                ->assertOk()->assertJsonPath('additional_units', 1056)->json();
            $this->postJson('/api/split-order/000010', ['filial' => '01', 'percent' => $percent, 'version' => $preview['version']])
                ->assertCreated()->assertJsonPath('order_number', '000021');
            $db = DB::connection('ocr_capyc_vendedores');
            foreach (['000010' => $oldBoxes, '000021' => $newBoxes] as $number => $boxes) {
                $item = $db->table('sc6010')->where('c6_filial', '01')->where('c6_num', $number)->first();
                foreach (['c6_qtdven', 'c6_qtdlib', 'c6_qtdemp'] as $field) {
                    $this->assertEquals($boxes * 1056, $item->$field);
                }
                $this->assertEquals($boxes, $item->c6_qtdemp2);
                $this->assertEquals($boxes * 1056 * 2, $item->c6_valor);
                $header = $db->table('sc5010')->where('c5_filial', '01')->where('c5_num', $number)->first();
                $this->assertSame('sample.pdf', $header->c5_xpdf);
                $this->assertSame($number === '000010' ? '000021' : '000010', $header->c5_ocduplicada);
            }
            $this->assertEquals(300960, $db->table('sc6010')->where('c6_filial', '02')->value('c6_qtdven'));
        }
    }

    private function setUpDatabasesForNextSplit(): void
    {
        $db = DB::connection('ocr_capyc_vendedores');
        $db->table('sc5010')->where('c5_num', '000021')->delete();
        $db->table('sc6010')->where('c6_num', '000021')->delete();
        $db->table('sc5010')->where('c5_filial', '01')->update(['c5_ocduplicada' => null]);
        $db->table('sc6010')->where('c6_filial', '01')->update(['c6_qtdven' => 300960]);
    }

    public function test_all_conversions_are_validated_before_any_write(): void
    {
        $db = DB::connection('ocr_capyc_vendedores');
        $db->table('sc6010')->insert(['r_e_c_n_o_' => 3, 'c6_filial' => '01', 'c6_num' => '000010', 'c6_item' => '02', 'c6_produto' => 'INVALID', 'c6_qtdven' => 100, 'c6_xconv' => 0, 'c6_prcven' => 1]);
        $this->postJson('/api/split-order/000010', ['filial' => '01', 'percent' => 30, 'version' => 'unused'])->assertUnprocessable();
        $this->assertEquals(300960, $db->table('sc6010')->where('r_e_c_n_o_', 1)->value('c6_qtdven'));
        $this->assertSame(2, $db->table('sc5010')->count());
        foreach ([null, -1, 'invalid'] as $invalid) {
            $db->table('sc6010')->where('r_e_c_n_o_', 3)->update(['c6_xconv' => $invalid]);
            $this->postJson('/api/split-order/000010', ['filial' => '01', 'percent' => 30, 'preview' => true])->assertUnprocessable();
        }
    }

    public function test_a_failed_insert_rolls_back_the_entire_split(): void
    {
        $data = ['filial' => '01', 'percent' => 30];
        $version = $this->postJson('/api/split-order/000010', $data + ['preview' => true])->assertOk()->json('version');
        $db = DB::connection('ocr_capyc_vendedores');
        $db->failItemInsert = true;
        $this->postJson('/api/split-order/000010', $data + ['version' => $version])->assertStatus(500);
        $this->assertSame(2, $db->table('sc5010')->count());
        $this->assertEquals(300960, $db->table('sc6010')->where('r_e_c_n_o_', 1)->value('c6_qtdven'));
        $this->assertNull($db->table('sc5010')->where('r_e_c_n_o_', 1)->value('c5_ocduplicada'));
    }

    public function test_changed_preview_and_missing_branch_are_rejected(): void
    {
        $data = ['filial' => '01', 'percent' => 30];
        $version = $this->postJson('/api/split-order/000010', $data + ['preview' => true])->assertOk()->json('version');
        DB::connection('ocr_capyc_vendedores')->table('sc6010')->where('r_e_c_n_o_', 1)->update(['c6_xconv' => 100]);
        $this->postJson('/api/split-order/000010', $data + ['version' => $version])->assertStatus(409);
        $this->postJson('/api/split-order/000010', ['percent' => 30, 'preview' => true])->assertUnprocessable();
        $this->putJson('/api/update-order/000010', ['c5_tes' => '507'])->assertUnprocessable();
        $this->putJson('/api/update-order-item/000010/01', ['c6_tes' => '507'])->assertUnprocessable();
    }

    public function test_tes_persists_per_item_and_respects_order_type_and_branch(): void
    {
        $data = ['filial' => '01', 'percent' => 30];
        $version = $this->postJson('/api/split-order/000010', $data + ['preview' => true])->json('version');
        $this->postJson('/api/split-order/000010', $data + ['version' => $version])->assertCreated();
        $this->putJson('/api/update-order-item/000010/01', ['filial' => '01', 'c6_tes' => '522'])->assertOk();
        $this->getJson('/api/sc6010?c6_num=000010&c6_filial=01')->assertOk()->assertJsonPath('data.0.c6_tes', '522');
        $this->getJson('/api/sc6010?c6_num=000010&c6_filial=02')->assertOk()->assertJsonPath('data.0.c6_tes', '507');
        $this->getJson('/api/sc6010?c6_num=000021&c6_filial=01')->assertOk()->assertJsonPath('data.0.c6_tes', '557');
        $this->putJson('/api/update-order-item/000021/01', ['filial' => '01', 'c6_tes' => '507'])->assertUnprocessable();
    }

    public function test_local_numbering_and_mixed_conversions(): void
    {
        $db = DB::connection('ocr_capyc_vendedores');
        $db->table('sc5010')->insert(['r_e_c_n_o_' => 3, 'c5_filial' => '01', 'c5_num' => '000030']);
        $db->table('sc6010')->insert(['r_e_c_n_o_' => 3, 'c6_filial' => '01', 'c6_num' => '000010', 'c6_item' => '02', 'c6_produto' => 'SECOND', 'c6_qtdven' => 101, 'c6_xconv' => 12, 'c6_prcven' => 3, 'c6_tes' => '507']);
        $data = ['filial' => '01', 'percent' => 30];
        $preview = $this->postJson('/api/split-order/000010', $data + ['preview' => true])->assertOk()
            ->assertJsonPath('additional_units', 1063)->json();
        $this->postJson('/api/split-order/000010', $data + ['version' => $preview['version']])->assertCreated()->assertJsonPath('order_number', '000031');
        $item = $db->table('sc6010')->where('c6_num', '000031')->where('c6_item', '02')->first();
        $this->assertEquals(36, $item->c6_qtdven);
        $this->assertEquals(3, $item->c6_qtdemp2);
        $this->assertEquals(108, $item->c6_valor);
    }

    public function test_generated_orders_cannot_be_split_or_edited(): void
    {
        DB::connection('ocr_capyc_vendedores')->table('sc5010')->where('c5_filial', '01')->update(['estado_ocs' => 1]);
        $this->postJson('/api/split-order/000010', ['filial' => '01', 'percent' => 30, 'preview' => true])->assertUnprocessable();
        $this->putJson('/api/update-order-item/000010/01', ['filial' => '01', 'c6_tes' => '522'])->assertUnprocessable();
        $this->putJson('/api/update-order/000010', ['filial' => '01', 'c5_tes' => '522'])->assertUnprocessable();
    }
}
