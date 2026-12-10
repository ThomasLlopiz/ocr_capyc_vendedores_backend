<?php

namespace Tests\Feature;

use App\Services\DocumentWorkflow;
use Illuminate\Support\Facades\DB;
use Tests\WorkflowTestCase;

class FourStageWorkflowTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareOrders();
        DB::connection('totvs')->table('sa1010')->update(['a1_tabela' => 'AFB']);
    }

    private function ocrDocument(array $articles)
    {
        $document = $this->document($articles);
        $document->update(['extracted' => array_replace($document->extracted, ['_workflow_stage' => 'ocr'])]);

        return $document;
    }

    public function test_verified_ocr_goes_directly_to_verification_and_creates_one_order_with_the_customer_price_table(): void
    {
        $this->asRole('control');
        $document = $this->ocrDocument([$this->verifiedArticle()]);
        $this->getJson('/api/documents?scope=ocr')->assertJsonPath('total', 1);
        $this->postJson('/api/documents/'.$document->id.'/advance')->assertOk()->assertJsonPath('workflow_stage', 'verification')->assertJsonPath('status', 'accepted');
        $this->getJson('/api/documents?scope=ocr')->assertJsonPath('total', 0);
        $this->getJson('/api/pending-codes')->assertJsonPath('total', 0);
        $this->asRole('verificador');
        $this->getJson('/api/documents?scope=verification')->assertJsonPath('total', 1);
        $this->postJson('/api/documents/'.$document->id.'/orders')->assertCreated();
        $this->postJson('/api/documents/'.$document->id.'/orders')->assertStatus(409);
        $this->getJson('/api/documents?scope=verification')->assertJsonPath('total', 0);
        $this->assertSame(1, DB::table('sc5010')->count());
        $this->assertSame('AFB', DB::table('sc5010')->value('c5_tabela'));
        $this->assertSame('sample.pdf', DB::table('sc5010')->value('c5_xpdf'));
    }

    public function test_unresolved_codes_stay_in_the_validation_queue_until_saved_reverified_and_sent(): void
    {
        $this->asRole('control');
        $document = $this->ocrDocument([['Codigo' => 'WRONG', 'cant.' => '400.5']]);
        $this->postJson('/api/documents/'.$document->id.'/advance')->assertOk()->assertJsonPath('workflow_stage', 'codes')->assertJsonPath('extracted.articulos.0._found', 'missing');
        $this->getJson('/api/documents?scope=verification')->assertJsonPath('total', 0);
        $this->asRole('operador');
        $this->getJson('/api/documents?scope=codes')->assertJsonPath('total', 1);
        $this->getJson('/api/documents/'.$document->id.'/pdf')->assertNotFound(); // Authorized, synthetic PDF omitted.
        $this->postJson('/api/documents/'.$document->id.'/advance')->assertJsonPath('workflow_stage', 'codes');
        $this->postJson('/api/documents/'.$document->id.'/orders')->assertForbidden();
        $this->putJson('/api/documents/'.$document->id.'/seller-items', ['articulos' => [['Codigo' => '327F-Ñ', 'cant.' => '400.5', '_found' => 'unverified']]])->assertOk();
        $this->postJson('/api/documents/'.$document->id.'/verify-products')->assertOk()->assertJsonPath('extracted.articulos.0._found', 'ok');
        $this->getJson('/api/pending-codes')->assertJsonPath('data.0.state', 'ready');
        $this->postJson('/api/documents/'.$document->id.'/advance')->assertJsonPath('workflow_stage', 'verification');
        $this->getJson('/api/pending-codes')->assertJsonPath('total', 0);
        $this->asRole('verificador');
        $this->getJson('/api/documents?scope=verification')->assertJsonPath('total', 1);
        $this->postJson('/api/documents/'.$document->id.'/orders')->assertCreated();
        $this->assertSame('327F-Ñ', DB::table('sc6010')->value('c6_produto'));
        $this->assertSame(21.0, (float) DB::table('sc6010')->value('c6_qtdemp2'));
    }

    public function test_ambiguous_selection_is_rechecked_and_blocked_deleted_or_invalid_packaging_cannot_advance(): void
    {
        $this->asRole('control');
        $totvs = DB::connection('totvs');
        $totvs->table('sb1010')->update(['b1_xcodcli' => 'COMMON']);
        $totvs->table('sb1010')->insert(['b1_cod' => 'SECOND', 'b1_xcodcli' => 'COMMON', 'b1_desc' => 'Otro', 'b1_um' => 'UN', 'b1_conv' => 12, 'b1_cxxpl' => 48]);
        $document = $this->ocrDocument([['Codigo' => 'COMMON', 'cant.' => 400]]);
        $this->postJson('/api/documents/'.$document->id.'/advance')->assertJsonPath('workflow_stage', 'codes')->assertJsonPath('extracted.articulos.0._found', 'ambiguous');
        $article = array_replace($this->verifiedArticle(), ['Codigo' => 'COMMON', 'cant.' => 400]);
        $this->putJson('/api/documents/'.$document->id.'/seller-items', ['articulos' => [$article]])->assertOk();
        $this->postJson('/api/documents/'.$document->id.'/advance')->assertJsonPath('workflow_stage', 'verification')->assertJsonPath('extracted.articulos.0.b1_cod', '327F-Ñ');
        foreach ([['b1_msblql' => '1'], ['d_e_l_e_t_' => '*'], ['b1_xesp' => 0]] as $invalid) {
            $totvs->table('sb1010')->where('b1_cod', '327F-Ñ')->update(['b1_msblql' => '', 'd_e_l_e_t_' => '', 'b1_xesp' => 20]);
            $totvs->table('sb1010')->where('b1_cod', '327F-Ñ')->update($invalid);
            $doc = $this->ocrDocument([$this->verifiedArticle()]);
            $this->postJson('/api/documents/'.$doc->id.'/advance')->assertJsonPath('workflow_stage', 'codes');
            $this->assertSame('codes', DocumentWorkflow::stage($doc->fresh()));
        }
    }

    public function test_missing_required_header_is_rejected_without_changing_the_document(): void
    {
        $this->asRole('control');
        $document = $this->ocrDocument([$this->verifiedArticle()]);
        $document->update(['extracted' => array_replace($document->extracted, ['tienda' => ''])]);
        $before = $document->fresh()->getAttributes();
        $this->postJson('/api/documents/'.$document->id.'/advance')->assertUnprocessable();
        $this->assertSame($before, $document->fresh()->getAttributes());
    }

    public function test_legacy_document_without_stage_remains_accessible_to_operator_until_explicitly_sent(): void
    {
        $this->asRole('operador');
        $document = $this->document([['Codigo' => 'WRONG', 'cant.' => 400.5, '_found' => 'missing']]);
        $this->assertArrayNotHasKey('_workflow_stage', $document->extracted);
        $this->putJson('/api/documents/'.$document->id.'/seller-items', ['articulos' => [['Codigo' => '327F-Ñ', 'cant.' => 400.5, '_found' => 'unverified']]])->assertOk();
        $this->postJson('/api/documents/'.$document->id.'/verify-products')->assertOk();
        $this->getJson('/api/documents/'.$document->id)->assertOk();
        $this->postJson('/api/documents/'.$document->id.'/advance')->assertOk()->assertJsonPath('workflow_stage', 'verification');
    }

    public function test_verification_preserves_associated_prices_and_does_not_allow_price_updates(): void
    {
        $this->asRole('verificador');
        $article = array_replace($this->verifiedArticle(), ['c6_prcven' => 3, 'c6_prunit' => 3]);
        $document = $this->document([$article], ['status' => 'accepted']);
        $document->update(['extracted' => array_replace($document->extracted, ['c5_tabela' => 'AFB'])]);
        $before = $document->fresh()->extracted;
        $this->putJson('/api/documents/'.$document->id.'/seller-items', ['articulos' => [array_replace($article, ['c6_prcven' => 9])]])->assertUnprocessable();
        $this->putJson('/api/documents/'.$document->id.'/seller-items', ['articulos' => [$article], 'c5_tabela' => 'OTHER'])->assertUnprocessable();
        $this->postJson('/api/buscar-precio', ['codtab' => 'AFB', 'codpro' => '327F-Ñ'])->assertForbidden();
        $this->assertSame($before, $document->fresh()->extracted);
    }
}
