<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Helpers\Totvs;

class PrecioController extends Controller
{
    public function buscarPrecio(Request $request)
    {
        $request->validate(['codtab' => 'required|string|max:30', 'codpro' => 'required|string|max:40']);
        $codtab = trim((string) $request->input('codtab', ''));
        $codpro = trim((string) $request->input('codpro', ''));

        // Convertir los parámetros a la codificación de TOTVS.
        $codtabTotvs = Totvs::binding($codtab);
        $codproTotvs = Totvs::binding($codpro);

        $precio = DB::connection('totvs')
            ->table('da1010')
            ->whereRaw('TRIM(da1_codtab) = ?', [$codtabTotvs])
            ->whereRaw('TRIM(da1_codpro) = ?', [$codproTotvs])
            ->where('r_e_c_d_e_l_', 0)
            ->where('da1_datvig', '<=', now()->format('Ymd'))
            ->orderByDesc('da1_datvig')
            ->orderByDesc('r_e_c_n_o_')
            ->value('da1_prcven');

        \Log::info('Precio encontrado en TOTVS', [
            'codtab' => $codtab,
            'codpro' => $codpro,
            'codpro_totvs_hex' => bin2hex($codproTotvs),
            'precio' => $precio,
        ]);

        return response()->json(['precio' => $precio], 200);
    }
}
