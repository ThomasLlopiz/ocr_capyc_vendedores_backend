<?php

namespace Tests\Feature;

use App\Services\EnteredOrdersReport;
use Illuminate\Support\Facades\DB;
use Tests\WorkflowTestCase;
use ZipArchive;

class EnteredOrdersReportTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareOrders();
        $this->asRole('control');
        // Both connections are isolated SQLite databases supplied by WorkflowTestCase.
        // Give the TOTVS fixture the SC5/SC6 structure without touching a real server.
        DB::connection('totvs')->statement('DROP TABLE sc5010');
        foreach (['sc5010', 'sc6010'] as $table) {
            $sql = DB::connection('ocr_capyc_vendedores')->selectOne('SELECT sql FROM sqlite_master WHERE name = ?', [$table])->sql;
            DB::connection('totvs')->statement($sql);
        }
        DB::connection('totvs')->statement("CREATE TABLE sa3010 (a3_cod TEXT, a3_nome TEXT, r_e_c_d_e_l_ INTEGER DEFAULT 0, d_e_l_e_t_ TEXT DEFAULT '')");
        DB::connection('totvs')->table('sa3010')->insert(['a3_cod' => '000001', 'a3_nome' => 'Vendedor de prueba']);
    }

    private function order(string $number, string $branch = '010103', string $date = '20261214', array $extra = []): void
    {
        DB::connection('totvs')->table('sc5010')->insert(array_replace(['r_e_c_n_o_' => DB::connection('totvs')->table('sc5010')->count() + 1, 'c5_filial' => $branch, 'c5_num' => $number,
            'c5_emissao' => $date, 'c5_cliente' => '000003', 'c5_xnomcli' => 'Cliente de prueba', 'c5_xoccli' => '000045', 'c5_vend1' => '000001'], $extra));
    }

    private function item(string $number, string $branch, string $unit, string $quantity, string $date = '20270102', array $extra = []): void
    {
        DB::connection('totvs')->table('sc6010')->insert(array_replace(['r_e_c_n_o_' => DB::connection('totvs')->table('sc6010')->count() + 1, 'c6_filial' => $branch, 'c6_num' => $number,
            'c6_item' => '01', 'c6_um' => $unit, 'c6_qtdven' => $quantity, 'c6_entreg' => $date], $extra));
    }

    public function test_dates_inclusive_split_orders_branch_identity_units_and_totals_before_pagination(): void
    {
        $this->order('000001', '010103', '20261201');
        $this->item('000001', '010103', 'UN', '100');
        $this->item('000001', '010103', 'KG', '900');
        $this->item('000001', '010103', 'UN', '900', '20270102', ['r_e_c_d_e_l_' => 1]);
        $this->order('000001', '010104', '20261231');
        $this->item('000001', '010104', 'kg ', '12.375');
        $this->order('000002', '010103', '20261214', ['c5_ocduplicada' => '000001']);
        $this->item('000002', '010103', 'UN', '50');
        foreach (['20261130', '20270101'] as $i => $date) {
            $this->order('00000'.($i + 3), '010103', $date);
            $this->item('00000'.($i + 3), '010103', 'UN', '800');
        }
        $this->order('000006', '010103', '20261214', ['d_e_l_e_t_' => '*']);
        $this->item('000006', '010103', 'UN', '800');
        $this->order('000007', '010103', '20261214', ['r_e_c_d_e_l_' => 7]);
        $response = $this->getJson('/api/reports/entered-orders?desde=2026-12-01&hasta=2026-12-31&per_page=1');
        $response->assertOk()->assertJsonPath('total', 3)->assertJsonPath('last_page', 3)->assertJsonPath('totals.envases', '150.0')->assertJsonPath('totals.flexo', '12.375');
        $response->assertJsonPath('data.0.filial', '010104')->assertJsonPath('data.0.number', '000001')->assertJsonPath('data.0.quantity', '12.375')->assertJsonPath('data.0.seller', 'Vendedor de prueba');
        $this->getJson('/api/reports/entered-orders?desde=2026-12-01&hasta=2026-12-31&modalidad=envases')->assertJsonPath('total', 2)->assertJsonPath('totals.flexo', '0')->assertJsonPath('inconsistent_orders', 1);
        $this->getJson('/api/reports/entered-orders?desde=2026-12-01&hasta=2026-12-01')->assertJsonPath('total', 1);
        $this->getJson('/api/reports/entered-orders?hasta=2026-12-01')->assertOk()->assertJsonPath('total', 2);
    }

    public function test_client_filters_missing_dates_seller_fallback_and_duplicate_headers(): void
    {
        $this->order('000001', '010103', '20261214', ['c5_vend1' => '000099']);
        $this->order('000001', '010103', '20261214', ['c5_vend1' => '000099']);
        $this->item('000001', '010103', 'UN', '4', '20270102');
        $this->item('000001', '010103', 'UN', '5', '20270109');
        $this->item('000001', '010103', 'UN', '0.0000001', '20270230');
        $result = $this->getJson('/api/reports/entered-orders?cliente=cliente')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.seller', '000099')
            ->assertJsonPath('data.0.estimated_delivery', '2027-01-09')->assertJsonPath('data.0.requested_delivery', null)->assertJsonPath('data.0.days_difference', null)->assertJsonPath('data.0.technical_at', null);
        $this->assertCount(2, $result->json('data.0.warnings'));
        $this->getJson('/api/reports/entered-orders?cliente=000003')->assertJsonPath('total', 1);
        $this->getJson('/api/reports/entered-orders?cliente=%25')->assertJsonPath('total', 0);
        $this->getJson('/api/reports/entered-orders?cliente=otro')->assertJsonPath('total', 0);
    }

    public function test_report_reads_totvs_orders_and_quantities_without_local_fallback(): void
    {
        DB::connection('ocr_capyc_vendedores')->table('sc5010')->insert(['r_e_c_n_o_' => 1, 'c5_filial' => '010103', 'c5_num' => '000001', 'c5_emissao' => '20261214']);
        DB::connection('ocr_capyc_vendedores')->table('sc6010')->insert(['r_e_c_n_o_' => 1, 'c6_filial' => '010103', 'c6_num' => '000001', 'c6_um' => 'UN', 'c6_qtdven' => 99999]);
        $this->getJson('/api/reports/entered-orders')->assertOk()->assertJsonPath('total', 0);
        $this->order('000001');
        $this->item('000001', '010103', 'UN', '17');
        $this->getJson('/api/reports/entered-orders')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.quantity', '17.0')->assertJsonPath('totals.envases', '17.0');
        $response = $this->get('/api/reports/entered-orders/export')->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $zip = new ZipArchive;
            $zip->open($path);
            $xml = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
            $xml->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertSame('17.0', (string) $xml->xpath('//s:c[@r="H2"]')[0]->v);
            $zip->close();
        } finally {
            @unlink($path);
        }
    }

    public function test_win1252_names_and_customer_orders_are_utf8_in_json_and_excel_with_seller_filters(): void
    {
        $this->order('000001', '010104', '20261214', ['c5_xnomcli' => "Mu\xF1oz Caf\xE9", 'c5_xoccli' => "OC-\xD1-001"]);
        $this->item('000001', '010104', 'KG', '12.375');
        DB::connection('totvs')->table('sa3010')->update(['a3_nome' => "Jos\xE9 Pe\xF1a\x90"]);
        $this->order('000002', '010103', '20261214', ['c5_vend1' => '000099']);
        $this->item('000002', '010103', 'UN', '999');
        $this->getJson('/api/reports/entered-orders?vendedor=Jos%C3%A9')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.client', 'Muñoz Café')->assertJsonPath('data.0.customer_order', 'OC-Ñ-001')
            ->assertJsonPath('data.0.seller', 'José Peña')->assertJsonPath('totals.envases', '0')->assertJsonPath('totals.flexo', '12.375');
        $this->getJson('/api/reports/entered-orders?vendedor=000099')->assertJsonPath('total', 1)->assertJsonPath('data.0.number', '000002');
        $this->getJson('/api/reports/entered-orders?vendedor=nadie')->assertJsonPath('total', 0);
        $response = $this->get('/api/reports/entered-orders/export?vendedor=Jos%C3%A9')->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $zip = new ZipArchive;
            $zip->open($path);
            $content = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertStringContainsString('Muñoz Café', $content);
            $this->assertStringContainsString('José Peña', $content);
            $this->assertStringNotContainsString('000002', $content);
            $this->assertNotFalse(simplexml_load_string($content));
            $zip->close();
        } finally {
            @unlink($path);
        }
    }

    public function test_comex_filters_store_21_without_forcing_branch_and_preserves_envases_in_excel(): void
    {
        $this->order('000001', '010106', '20261214', ['c5_lojacli' => '21 ']);
        $this->item('000001', '010106', 'UN', '100');
        $this->item('000001', '010106', 'KG', '12.375');
        $this->item('000001', '010106', 'CJ', '900');
        $this->item('000001', '010106', 'UN', '900', '20270102', ['r_e_c_d_e_l_' => 1]);
        $this->order('000002', '010106', '20261214', ['c5_lojacli' => '20']);
        $this->item('000002', '010106', 'UN', '800');
        $this->order('000003', '010106', '20261214', ['c5_lojacli' => '21', 'd_e_l_e_t_' => '*']);
        $this->order('000001', '010103', '20261214', ['c5_lojacli' => '21']);
        $this->item('000001', '010103', 'UN', '50');
        $this->getJson('/api/reports/entered-orders')->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('totals.envases', '150.0')->assertJsonPath('totals.flexo', '0');
        $this->getJson('/api/reports/entered-orders?modalidad=comex&desde=2026-12-14&hasta=2026-12-14')->assertOk()
            ->assertJsonPath('total', 2)->assertJsonPath('data.0.modality', 'ENVASES')->assertJsonPath('data.0.quantity', '50.0');
        $this->getJson('/api/reports/entered-orders?modalidad=envases')->assertJsonPath('total', 2)->assertJsonPath('totals.envases', '150.0');
        $response = $this->get('/api/reports/entered-orders/export?modalidad=envases&c5_lojacli=21')->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $zip = new ZipArchive;
            $zip->open($path);
            $xml = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
            $xml->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertCount(3, $xml->xpath('//s:row'));
            $this->assertSame('ENVASES', (string) $xml->xpath('//s:c[@r="B2"]')[0]->is->t);
            $this->assertSame('100.0', (string) $xml->xpath('//s:c[@r="H3"]')[0]->v);
            $this->getJson('/api/reports/entered-orders?modalidad=envases&c5_lojacli=21')->assertJsonPath('total', 2)->assertJsonPath('totals.envases', '150.0');
            $zip->close();
        } finally {
            @unlink($path);
        }
    }

    public function test_decimal_totals_do_not_round_small_quantities(): void
    {
        $this->order('000001', '010104');
        $this->item('000001', '010104', 'KG', '0.0000001');
        $this->getJson('/api/reports/entered-orders')->assertOk()->assertJsonPath('data.0.quantity', '0.00000010')->assertJsonPath('totals.flexo', '0.00000010');
    }

    public function test_unavailable_seller_lookup_and_missing_dates_do_not_block_totvs_report(): void
    {
        DB::connection('totvs')->statement('DROP TABLE sa3010');
        $this->order('000001', '010103', '        ');
        $this->item('000001', '010103', 'UN', '1', '20260230');
        $this->getJson('/api/reports/entered-orders')->assertOk()->assertJsonPath('data.0.seller', '000001')
            ->assertJsonPath('data.0.entered_at', null)->assertJsonPath('data.0.estimated_delivery', null);
        $this->getJson('/api/reports/entered-orders?desde=2026-01-01')->assertJsonPath('total', 0);
    }

    public function test_filter_validation_and_permissions_match_processed_orders(): void
    {
        $this->getJson('/api/reports/entered-orders?desde=2026-12-31&hasta=2026-12-01')->assertUnprocessable();
        $this->getJson('/api/reports/entered-orders?desde=2026-02-30')->assertUnprocessable();
        $this->getJson('/api/reports/entered-orders?modalidad=otro')->assertUnprocessable();
        $this->getJson('/api/reports/entered-orders/export?hasta=invalid')->assertUnprocessable();
        foreach (['operador', 'verificador'] as $role) {
            $this->asRole($role);
            $this->getJson('/api/reports/entered-orders')->assertForbidden();
            $this->getJson('/api/reports/entered-orders/export')->assertForbidden();
        }
        foreach (['admin', 'vendedor'] as $role) {
            $this->asRole($role);
            $this->getJson('/api/reports/entered-orders')->assertOk();
        }
    }

    public function test_excel_contains_all_filtered_rows_with_typed_dates_numbers_and_text_identifiers(): void
    {
        for ($i = 1; $i <= 23; $i++) {
            $number = str_pad((string) $i, 6, '0', STR_PAD_LEFT);
            $this->order($number, '010104');
            $this->item($number, '010104', 'KG', '12.375');
        }
        $this->order('999999', '010103');
        $this->item('999999', '010103', 'UN', '99');
        $list = $this->getJson('/api/reports/entered-orders?modalidad=flexo')->assertJsonPath('total', 23)->assertJsonCount(20, 'data');
        $response = $this->get('/api/reports/entered-orders/export?modalidad=flexo&page=2')->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $xml = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
            $xml->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertCount(24, $xml->xpath('//s:row'));
            $this->assertCount(8, $xml->xpath('//s:row[@r="1"]/s:c'));
            $titles = array_map(fn ($cell) => (string) $cell->is->t, $xml->xpath('//s:row[@r="1"]/s:c'));
            $this->assertSame(EnteredOrdersReport::COLUMNS, $titles);
            $this->assertSame('inlineStr', (string) $xml->xpath('//s:c[@r="A2"]')[0]['t']);
            $this->assertSame('000001', (string) $xml->xpath('//s:c[@r="A2"]')[0]->is->t);
            $this->assertSame('000045', (string) $xml->xpath('//s:c[@r="F2"]')[0]->is->t);
            $this->assertSame('1', (string) $xml->xpath('//s:c[@r="D2"]')[0]['s']);
            $this->assertSame('12.375', (string) $xml->xpath('//s:c[@r="H2"]')[0]->v);
            $this->assertSame('2', (string) $xml->xpath('//s:c[@r="H2"]')[0]['s']);
            $this->assertSame($list->json('data.0.quantity'), (string) $xml->xpath('//s:c[@r="H2"]')[0]->v);
            $this->assertCount(8, $xml->xpath('//s:row[@r="2"]/s:c'));
            $summary = simplexml_load_string($zip->getFromName('xl/worksheets/sheet2.xml'));
            $summary->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertSame($list->json('totals.flexo'), (string) $summary->xpath('//s:c[@r="B2"]')[0]->v);
            $serial = (new \DateTimeImmutable('1899-12-30'))->diff(new \DateTimeImmutable('2026-12-14'))->days;
            $this->assertSame((string) $serial, (string) $xml->xpath('//s:c[@r="D2"]')[0]->v);
            $zip->close();
        } finally {
            @unlink($path);
        }
    }
}
