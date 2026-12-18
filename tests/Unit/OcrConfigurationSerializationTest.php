<?php

namespace Tests\Unit;

use App\Models\ConfiguracionOcr;
use App\Services\DespachadorOcr;
use Tests\TestCase;

class OcrConfigurationSerializationTest extends TestCase
{
    public function test_cli_configuration_serializes_numeric_id_without_changing_priority(): void
    {
        $config = new ConfiguracionOcr;
        $config->forceFill(['id' => 10, 'active' => true, 'nombre' => '', 'priority' => 3,
            'formato_numerico' => 'int_sin', 'modo_extraccion' => 'codigo_cantidad']);
        $serialized = app(DespachadorOcr::class)->formatearParaCli($config);
        $json = json_decode(json_encode([$serialized], JSON_THROW_ON_ERROR), true);
        $this->assertSame(10, $json[0]['id']);
        $this->assertTrue($json[0]['active']);
        $this->assertSame(3, $json[0]['priority']);
        $this->assertSame('', $json[0]['nombre']);
    }
}
