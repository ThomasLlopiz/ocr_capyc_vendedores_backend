<?php

namespace Tests;

use App\Models\DocumentoOcr;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WorkflowTestConnection extends SQLiteConnection
{
    public function select($query, $bindings = [], $useReadPdo = true)
    {
        return parent::select(str_replace([' ~ ', ' ILIKE ', '::text'], [' REGEXP ', ' LIKE ', ''], $query), $bindings, $useReadPdo);
    }

    public function statement($query, $bindings = [])
    {
        return str_starts_with($query, 'LOCK TABLE') ? true : parent::statement($query, $bindings);
    }
}

abstract class WorkflowTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::extend('workflow_test', function ($config, $name) {
            $pdo = new \PDO('sqlite::memory:');
            $pdo->sqliteCreateFunction('regexp', fn ($pattern, $value) => preg_match('/'.$pattern.'/', $value));

            return new WorkflowTestConnection($pdo, ':memory:', '', ['name' => $name]);
        });
        foreach (['ocr_capyc_vendedores', 'totvs'] as $name) {
            config(["database.connections.$name" => ['driver' => 'workflow_test']]);
            DB::purge($name);
        }
        config(['database.default' => 'ocr_capyc_vendedores']);
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role')->nullable();
            $table->text('code')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_10_31_095536_create_documentos_ocr_table.php'))->up();
        (require base_path('database/migrations/2026_12_10_150000_create_document_pdf_archives.php'))->up();
        (require base_path('database/migrations/2026_10_31_095612_create_ejecuciones_ocr_table.php'))->up();
        (require base_path('database/migrations/2026_12_04_120000_create_document_workflow_tracking.php'))->up();
        (require base_path('database/migrations/2025_06_13_133404_create_personal_access_tokens_table.php'))->up();
        $this->mock(\App\Services\InputPdfInventory::class)->shouldReceive('entries')->andReturn([]);
    }

    protected function asRole(string $role): User
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role.'@example.test', 'role' => $role, 'code' => ['000001']]);
        $this->actingAs($user);

        return $user;
    }

    protected function document(array $articles = [], array $attributes = []): DocumentoOcr
    {
        return DocumentoOcr::create(array_replace([
            'original_name' => 'sample.pdf', 'storage_path' => 'sample.pdf', 'sha256' => hash('sha256', uniqid('', true)),
            'status' => 'review', 'extracted' => ['empresa' => 'Empresa de prueba', 'codigo' => '003426', 'tienda' => '17', 'filial' => '010104', 'vendedor' => '000001', 'oc_cliente' => 'TEST-OC', 'articulos' => $articles],
        ], $attributes));
    }

    protected function verifiedArticle(): array
    {
        return ['Codigo' => '327F-Ñ', 'cant.' => '400.5', '_found' => 'ok', 'b1_cod' => '327F-Ñ', 'b1_desc' => 'Producto de prueba', 'b1_um' => 'KG', 'b1_conv' => 0, 'b1_xesp' => 20, 'b1_cxxpl' => 48];
    }

    protected function prepareOrders(): void
    {
        foreach (['sc5010', 'sc6010'] as $name) {
            preg_match_all('/\$table->(string|double|bigInteger|integer|binary)\(\x27([^\x27]+)\x27/', file_get_contents(base_path('database/migrations/2025_08_25_092146_create_'.$name.'_table.php')), $matches, PREG_SET_ORDER);
            Schema::create($name, function (Blueprint $table) use ($matches, $name) {
                $created = [];
                foreach ($matches as $match) {
                    $field = $match[2];
                    if (isset($created[$field])) {
                        continue;
                    }
                    $created[$field] = true;
                    $column = $table->{$match[1]}($field)->nullable();
                    if ($field === 'r_e_c_d_e_l_') {
                        $column->default(0);
                    }
                    if ($field === 'd_e_l_e_t_') {
                        $column->default('');
                    }
                }
                if ($name === 'sc5010') {
                    foreach (['c5_tes', 'c5_ocduplicada', 'c5_xpdf'] as $field) {
                        if (! isset($created[$field])) {
                            $table->string($field)->nullable();
                        }
                    }
                    if (! isset($created['estado_ocs'])) {
                        $table->integer('estado_ocs')->default(0);
                    }
                }
                $table->timestamps();
            });
        }
        (require base_path('database/migrations/2026_12_03_120000_create_order_item_packaging_table.php'))->up();
        $totvs = DB::connection('totvs');
        $totvs->statement('CREATE TABLE sc5010 (c5_filial TEXT, c5_num TEXT, c5_cliente TEXT, c5_lojacli TEXT, c5_xoccli TEXT, d_e_l_e_t_ TEXT DEFAULT \'\', r_e_c_d_e_l_ INTEGER DEFAULT 0)');
        $totvs->statement('CREATE TABLE sb1010 (b1_cod TEXT, b1_xcodcli TEXT, b1_desc TEXT, b1_um TEXT, b1_segum TEXT, b1_conv NUMERIC, b1_xesp NUMERIC, b1_cxxpl NUMERIC, b1_ts TEXT, b1_locpad TEXT, b1_xcenvli TEXT, b1_msblql TEXT, d_e_l_e_t_ TEXT, r_e_c_d_e_l_ INTEGER DEFAULT 0)');
        $totvs->table('sb1010')->insert(['b1_cod' => '327F-Ñ', 'b1_desc' => 'Producto de prueba', 'b1_um' => 'KG', 'b1_segum' => 'CJ', 'b1_conv' => 0, 'b1_xesp' => 20, 'b1_cxxpl' => 48, 'b1_ts' => '507', 'b1_locpad' => '72']);
        $totvs->statement('CREATE TABLE sa1010 (a1_cod TEXT, a1_loja TEXT, a1_nome TEXT, a1_tipo TEXT, a1_cond TEXT, a1_est TEXT, a1_pais TEXT, a1_tabela TEXT)');
        $totvs->table('sa1010')->insert(['a1_cod' => '003426', 'a1_loja' => '17', 'a1_nome' => 'Empresa de prueba', 'a1_tipo' => 'I', 'a1_cond' => 'C03', 'a1_est' => 'SF', 'a1_pais' => 'ARG']);
        $totvs->statement('CREATE TABLE da1010 (da1_codtab TEXT, da1_codpro TEXT, da1_prcven NUMERIC, da1_datvig TEXT, r_e_c_n_o_ INTEGER, r_e_c_d_e_l_ INTEGER DEFAULT 0)');
        $totvs->table('da1010')->insert(['da1_codtab' => 'AFB', 'da1_codpro' => '327F-Ñ', 'da1_prcven' => 3, 'da1_datvig' => now()->format('Ymd'), 'r_e_c_n_o_' => 1]);
    }
}
