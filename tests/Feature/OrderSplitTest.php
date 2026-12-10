<?php

namespace Tests\Feature;

use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use App\Services\OrderPackaging;

// Isolated in-memory databases: never connect to the configured business databases.
class SplitTestConnection extends SQLiteConnection
{
    public bool $failItemInsert = false;
    public bool $failPackagingInsert = false;

    public function select($query, $bindings = [], $useReadPdo = true)
    {
        return parent::select(str_replace([' ~ ', ' ILIKE ', '::text'], [' REGEXP ', ' LIKE ', ''], $query), $bindings, $useReadPdo);
    }

    public function statement($query, $bindings = [])
    {
        if (str_starts_with($query, 'LOCK TABLE')) {
            return true; // PostgreSQL table locks have no SQLite equivalent.
        }
        if ($this->failItemInsert && str_starts_with($query, 'insert into "sc6010"')) {
            throw new \RuntimeException('Simulated insert failure');
        }
        if ($this->failPackagingInsert && str_starts_with($query, 'insert into "order_item_packaging"')) {
            throw new \RuntimeException('Simulated packaging insert failure');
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
            $pdo->sqliteCreateFunction('convert_to', fn ($value, $encoding) => $value);
            $pdo->sqliteCreateFunction('convert_from', fn ($value, $encoding) => $value);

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
        (require base_path('database/migrations/2026_12_03_120000_create_order_item_packaging_table.php'))->up();
        (require base_path('database/migrations/2026_12_04_120000_create_document_workflow_tracking.php'))->up();
        foreach (['sc5010', 'sc6010'] as $table) {
            $migration = file_get_contents(base_path('database/migrations/2025_08_25_092146_create_'.$table.'_table.php'));
            preg_match_all('/\$table->(?:string|double|bigInteger|integer|binary)\(\x27([^\x27]+)\x27/', $migration, $matches);
            $existing = array_column($db->select('PRAGMA table_info('.$table.')'), 'name');
            foreach (array_diff($matches[1], $existing) as $field) {
                $db->statement('ALTER TABLE '.$table.' ADD COLUMN "'.$field.'" TEXT');
            }
        }
        DB::connection('totvs')->statement('CREATE TABLE sb1010 (b1_cod TEXT, b1_xcodcli TEXT, b1_desc TEXT, b1_um TEXT, b1_segum TEXT, b1_conv NUMERIC, b1_xesp NUMERIC, b1_cxxpl NUMERIC, b1_ts TEXT, b1_locpad TEXT, b1_xcenvli TEXT, b1_msblql TEXT, d_e_l_e_t_ TEXT DEFAULT \'\', r_e_c_d_e_l_ INTEGER DEFAULT 0)');
        foreach (['SAMPLE' => 1056, 'SECOND' => 12, 'INVALID' => 0] as $code => $conv) {
            DB::connection('totvs')->table('sb1010')->insert(['b1_cod' => $code, 'b1_um' => 'UN', 'b1_conv' => $conv, 'b1_cxxpl' => 48, 'b1_ts' => '507', 'b1_locpad' => '01']);
        }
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
            DB::connection('totvs')->table('sb1010')->where('b1_cod', 'INVALID')->update(['b1_conv' => $invalid]);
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

    private function flexoProduct(): array
    {
        return ['b1_cod' => '327F-Ñ', 'b1_xcodcli' => 'CLIENT-Ñ', 'b1_desc' => 'Embalaje de prueba', 'b1_um' => 'KG', 'b1_segum' => 'CJ', 'b1_conv' => 0, 'b1_xesp' => 20, 'b1_cxxpl' => 48, 'b1_ts' => '507', 'b1_locpad' => '72', 'b1_xcenvli' => '0'];
    }

    private function prepareClient(): void
    {
        $db = DB::connection('totvs');
        $db->statement('CREATE TABLE sa1010 (a1_cod TEXT, a1_loja TEXT, a1_nome TEXT, a1_tipo TEXT, a1_cond TEXT, a1_est TEXT, a1_pais TEXT)');
        $db->table('sa1010')->insert(['a1_cod' => '003426', 'a1_loja' => '17', 'a1_nome' => 'Cliente de prueba', 'a1_tipo' => 'I', 'a1_cond' => 'C03', 'a1_est' => 'SF', 'a1_pais' => 'ARG']);
        $db->table('sb1010')->insert($this->flexoProduct());
    }

    public function test_creation_preserves_decimal_kg_master_conversion_and_normal_tes(): void
    {
        $this->prepareClient();
        $this->postJson('/api/create-order', [
            'client_code' => '003426', 'store' => '17', 'filial' => '01', 'oc_cliente' => 'TEST',
            'c5_tes' => '1', 'c5_xpdf' => 'sample.pdf',
            'articulos' => [['product_code' => '327F-Ñ', 'quantity' => 400.5, 'c6_prcven' => 3, 'c6_tes' => '522', 'c6_entreg' => '20270102']],
        ])->assertCreated();
        $this->getJson('/api/sc6010?c6_num=000021&c6_filial=01')->assertOk()
            ->assertJsonPath('data.0.c6_produto', '327F-Ñ')->assertJsonPath('data.0.c6_qtdven', 400.5)
            ->assertJsonPath('data.0.c6_qtdemp2', 21)->assertJsonPath('data.0.c6_xconv', 0)
            ->assertJsonPath('data.0.c6_tes', '522')->assertJsonPath('data.0.b1_xesp', 20);
        $db = DB::connection('ocr_capyc_vendedores');
        $this->assertEquals(1201.5, $db->table('sc6010')->where('c6_num', '000021')->value('c6_valor'));
        $this->assertSame('1', $db->table('sc5010')->where('c5_num', '000021')->value('c5_tes'));
        DB::connection('totvs')->table('sb1010')->where('b1_cod', '327F-Ñ')->update(['b1_xesp' => 25]);
        $this->getJson('/api/sc6010?c6_num=000021&c6_filial=01')->assertJsonPath('data.0.b1_xesp', 20);
        $this->getJson('/api/order-export/000021?filial=01')->assertOk()
            ->assertJsonPath('items.0.c6_entreg', '20270102')->assertJsonPath('items.0.c6_tes', '522');
    }

    public function test_kg_split_is_atomic_and_assigns_only_new_items_tes_557(): void
    {
        DB::connection('totvs')->table('sb1010')->insert($this->flexoProduct());
        $db = DB::connection('ocr_capyc_vendedores');
        $db->table('sc6010')->where('r_e_c_n_o_', 1)->update(['c6_produto' => '327F-Ñ', 'c6_qtdven' => 400.5, 'c6_xconv' => 0, 'c6_tes' => '551', 'c6_entreg' => '20261203']);
        $data = ['filial' => '01', 'percent' => 30];
        $preview = $this->postJson('/api/split-order/000010', $data + ['preview' => true])->assertOk()
            ->assertJsonPath('items.0.unit', 'KG')->assertJsonPath('additional_by_unit.KG', 39.5)->json();
        $this->postJson('/api/split-order/000010', $data + ['version' => $preview['version']])->assertCreated();
        $this->getJson('/api/sc6010?c6_num=000010&c6_filial=01')->assertJsonPath('data.0.c6_tes', '551')->assertJsonPath('data.0.c6_qtdven', 300);
        $this->getJson('/api/sc6010?c6_num=000021&c6_filial=01')->assertJsonPath('data.0.c6_tes', '557')->assertJsonPath('data.0.c6_qtdven', 140)
            ->assertJsonPath('data.0.c6_qtdemp2', 7)->assertJsonPath('data.0.b1_xesp', 20);
        $this->assertSame('1', $db->table('sc5010')->where('c5_filial', '01')->where('c5_num', '000010')->value('c5_tes'));
        $this->assertSame('2', $db->table('sc5010')->where('c5_num', '000021')->value('c5_tes'));
        $this->putJson('/api/update-order/000010', ['filial' => '01', 'c5_tes' => '522'])->assertUnprocessable();
        $this->putJson('/api/update-order-item/000021/01', ['filial' => '01', 'c6_tes' => '557', 'c6_qtdven' => 140, 'c6_prcven' => 3])->assertOk();
        $this->getJson('/api/order-export/000021?filial=01')->assertOk()->assertJsonPath('items.0.c6_entreg', '20261203')->assertJsonPath('items.0.c6_valor', 420);
    }

    public function test_product_verification_preserves_kg_packaging_and_excludes_disabled_products(): void
    {
        $totvs = DB::connection('totvs');
        $totvs->table('sb1010')->insert($this->flexoProduct());
        foreach (['BLOCKED' => ['b1_msblql' => '1'], 'DELETED' => ['r_e_c_d_e_l_' => 1], 'STAR' => ['d_e_l_e_t_' => '*']] as $code => $flags) {
            $totvs->table('sb1010')->insert(array_replace($this->flexoProduct(), ['b1_cod' => $code, 'b1_xcodcli' => $code], $flags));
            $this->postJson('/api/buscar-codigo', ['codigo' => $code])->assertNotFound();
        }
        $this->postJson('/api/buscar-codigo', ['codigo' => '327F-Ñ'])->assertOk()->assertJsonPath('data.0.b1_xesp', 20)->assertJsonPath('data.0.b1_segum', 'CJ');
        config(['database.default' => 'sqlite']);
        DB::connection()->statement('CREATE TABLE documentos_ocr (id INTEGER PRIMARY KEY, original_name TEXT, status TEXT, extracted TEXT, created_at TEXT, updated_at TEXT)');
        $document = \App\Models\DocumentoOcr::create(['original_name' => 'sample.pdf', 'status' => 'review', 'extracted' => ['articulos' => [['Codigo' => '327F-Ñ', 'cant.' => '400.5']]]]);
        $request = \Illuminate\Http\Request::create('/verify', 'POST');
        $request->setUserResolver(fn () => (object) ['role' => 'admin']);
        $controller = app(\App\Http\Controllers\Api\EspacioTrabajoController::class);
        $verified = $controller->verifyProducts($request, $document);
        $this->assertSame('ok', $verified->extracted['articulos'][0]['_found']);
        $this->assertSame('20', $verified->extracted['articulos'][0]['b1_xesp']);
        $save = \Illuminate\Http\Request::create('/save', 'PUT', ['codigo' => '003426', 'vendedor' => '1', 'articulos' => $verified->extracted['articulos']]);
        $save->setUserResolver(fn () => (object) ['role' => 'admin']);
        $saved = $controller->saveDocument($save, $verified);
        $this->assertSame('20', $saved->extracted['articulos'][0]['b1_xesp']);
        $this->assertSame('0', $saved->extracted['articulos'][0]['b1_conv']);
    }

    public function test_snapshot_failure_also_rolls_back_items_header_and_links(): void
    {
        $data = ['filial' => '01', 'percent' => 30];
        $version = $this->postJson('/api/split-order/000010', $data + ['preview' => true])->assertOk()->json('version');
        $db = DB::connection('ocr_capyc_vendedores');
        $db->failPackagingInsert = true;
        $this->postJson('/api/split-order/000010', $data + ['version' => $version])->assertStatus(500);
        $this->assertSame(2, $db->table('sc5010')->count());
        $this->assertSame(2, $db->table('sc6010')->count());
        $this->assertEquals(300960, $db->table('sc6010')->where('r_e_c_n_o_', 1)->value('c6_qtdven'));
        $this->assertNull($db->table('sc5010')->where('r_e_c_n_o_', 1)->value('c5_ocduplicada'));
        $this->assertSame(0, $db->table('order_item_packaging')->count());
    }

    public function test_resource_details_never_mix_orders_with_the_same_number_in_other_branches(): void
    {
        $this->getJson('/api/sc5010/2')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.c6_filial', '02');
        $this->getJson('/api/sc6010/2')->assertOk()->assertJsonPath('order.c5_filial', '02')->assertJsonPath('b1_conv', 1056);
        $this->getJson('/api/order-export/000010?filial=02')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.c6_filial', '02')->assertJsonPath('header.c5_filial', '02');
    }

    public function test_normal_creation_rejects_invalid_kg_packaging_and_disabled_master_products(): void
    {
        $this->prepareClient();
        $totvs = DB::connection('totvs');
        $payload = ['client_code' => '003426', 'store' => '17', 'filial' => '01', 'oc_cliente' => 'TEST', 'articulos' => [['product_code' => '327F-Ñ', 'quantity' => 400.5, 'c6_prcven' => 3]]];
        $totvs->table('sb1010')->where('b1_cod', '327F-Ñ')->update(['b1_xesp' => 0]);
        $this->postJson('/api/create-order', $payload)->assertUnprocessable()->assertJsonValidationErrors('packaging');
        $totvs->table('sb1010')->where('b1_cod', '327F-Ñ')->update(['b1_xesp' => 20, 'b1_msblql' => '1']);
        $this->postJson('/api/create-order', $payload)->assertUnprocessable()->assertJsonValidationErrors('articulos');
        $this->assertSame(2, DB::connection('ocr_capyc_vendedores')->table('sc5010')->count());
        $this->assertSame(0, DB::connection('ocr_capyc_vendedores')->table('order_item_packaging')->count());
    }
}
