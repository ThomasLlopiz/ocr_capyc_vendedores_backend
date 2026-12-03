<?php

namespace Tests\Unit;

use App\Helpers\Totvs;
use App\Services\OcrProductCode;
use App\Services\OrderBoxSplit;
use App\Services\ProductPackaging;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProductPackagingTest extends TestCase
{
    public function test_flexo_uses_xesp_without_scaling_or_requiring_conv(): void
    {
        foreach ([400 => 20, 600 => 30, 960 => 48, 1000 => 50] as $quantity => $boxes) {
            $data = ProductPackaging::calculate($quantity, ['b1_um' => 'KG', 'b1_conv' => 0, 'b1_xesp' => 20, 'b1_cxxpl' => 48]);
            $this->assertEquals($boxes, $data['boxes_exact']);
            $this->assertSame($boxes, $data['boxes_complete']);
            $this->assertEquals(960, $data['quantity_per_pallet']);
            $this->assertEquals($boxes / 48, $data['pallets']);
        }
        foreach ([17, 18, 16, 12, 25, 9, 13] as $capacity) {
            $data = ProductPackaging::calculate($capacity * 2.5, ['b1_um' => 'KG', 'b1_conv' => 0, 'b1_xesp' => $capacity]);
            $this->assertEquals(2.5, $data['boxes_exact']);
            $this->assertSame(3, $data['boxes_complete']);
            $this->assertNull($data['pallets']);
            $this->assertNotEmpty($data['warning']);
        }
    }

    public function test_envases_uses_conv_and_allows_missing_pallet_configuration(): void
    {
        $data = ProductPackaging::calculate(500544, ['b1_um' => 'UN', 'b1_conv' => 1056, 'b1_xesp' => 20, 'b1_cxxpl' => 48]);
        $this->assertEquals(474, $data['boxes_exact']);
        $this->assertEquals(50688, $data['quantity_per_pallet']);
        $this->assertEquals(9.875, $data['pallets']);
        $data = ProductPackaging::calculate(20.5, ['b1_um' => 'KG', 'b1_xesp' => 17, 'b1_cxxpl' => 0]);
        $this->assertEquals(20.5 / 17, $data['boxes_exact']);
        $this->assertNull($data['quantity_per_pallet']);
    }

    public function test_invalid_packaging_has_specific_errors_and_never_returns_nonfinite_values(): void
    {
        foreach ([0, -1, null, 'bad', INF, NAN] as $value) {
            foreach (['UN' => 'b1_conv', 'KG' => 'b1_xesp'] as $unit => $field) {
                try {
                    ProductPackaging::calculate(400, ['b1_um' => $unit, $field => $value]);
                    $this->fail('Invalid capacity accepted');
                } catch (ValidationException $e) {
                    $this->assertStringContainsString($field, $e->getMessage());
                }
            }
        }
    }

    public function test_303_e_example_and_decimal_kg_split(): void
    {
        $parts = OrderBoxSplit::calculate([
            ['c6_item' => '01', 'c6_produto' => '303-E', 'c6_qtdven' => 500544, 'b1_um' => 'UN', 'b1_conv' => 1056, 'b1_cxxpl' => 48, 'c6_prcven' => 2],
            ['c6_item' => '02', 'c6_produto' => '327F-Ñ', 'c6_qtdven' => 400.5, 'b1_um' => 'KG', 'b1_conv' => 0, 'b1_xesp' => 17, 'b1_cxxpl' => 0, 'c6_prcven' => 3],
        ], 30);
        $this->assertEquals(350592, $parts[0]['original']['c6_qtdven']);
        $this->assertEquals(151008, $parts[0]['new']['c6_qtdven']);
        $this->assertEquals(1056, $parts[0]['additional_units']);
        $this->assertEquals(289, $parts[1]['original']['c6_qtdven']);
        $this->assertEquals(136, $parts[1]['new']['c6_qtdven']);
        $this->assertEquals(24.5, $parts[1]['additional_units']);
        $this->assertNull($parts[1]['new_pallets']);
    }

    public function test_enie_patterns_and_encoding_are_preserved(): void
    {
        $pattern = OcrProductCode::pattern('(?P<codigo>[A-Z0-9-]+)');
        $this->assertStringContainsString('A-ZÑ', $pattern);
        $this->assertSame($pattern, OcrProductCode::pattern($pattern));
        $this->assertSame('[^A-Z]', OcrProductCode::pattern('[^A-Z]'));
        $this->assertSame('327F-Ñ', Totvs::str('327F-Ñ'));
        $this->assertSame('327F-Ñ', Totvs::str("327F-\xD1"));
        config(['database.connections.totvs.charset' => 'WIN1252']);
        $this->assertSame("327F-\xD1", Totvs::binding('327F-Ñ'));
    }

    public function test_decimal_kg_splits_in_all_requested_proportions(): void
    {
        foreach ([50 => [220, 220], 30 => [300, 140], 70 => [140, 300]] as $percent => [$original, $new]) {
            $part = OrderBoxSplit::calculate([['c6_item' => '01', 'c6_produto' => '327F-Y', 'c6_qtdven' => 400.5, 'b1_um' => 'KG', 'b1_conv' => 0, 'b1_xesp' => 20, 'b1_cxxpl' => 48, 'c6_prcven' => 3]], $percent)[0];
            $this->assertEquals($original, $part['original']['c6_qtdven']);
            $this->assertEquals($new, $part['new']['c6_qtdven']);
            $this->assertEquals(39.5, $part['additional_units']);
            $this->assertEquals($new * 3, $part['new']['c6_valor']);
            $this->assertEquals($new / 20 / 48, $part['new_pallets']);
        }
    }
}
