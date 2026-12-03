<?php

namespace Tests\Unit;

use App\Services\OrderBoxSplit;
use PHPUnit\Framework\TestCase;

class OrderBoxSplitTest extends TestCase
{
    public function test_each_product_uses_its_own_box_capacity(): void
    {
        $items = [];
        foreach ([[300960, 1056], [101, 12], [100, 10], [10.5, 2.5]] as $index => [$units, $conv]) {
            $items[] = ['c6_item' => (string) $index, 'c6_produto' => 'SAMPLE', 'c6_qtdven' => $units, 'b1_um' => 'UN', 'b1_conv' => $conv, 'c6_xconv' => $conv, 'c6_prcven' => 2];
        }
        $parts = OrderBoxSplit::calculate($items, 30);
        $this->assertSame([200, 6, 7, 3], array_column(array_column($parts, 'original'), 'c6_qtdemp2'));
        $this->assertSame([86, 3, 3, 2], array_column(array_column($parts, 'new'), 'c6_qtdemp2'));
        $this->assertEquals([1056, 7, 0, 2], array_column($parts, 'additional_units'));
    }
}
