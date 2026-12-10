<?php

namespace Tests\Feature;

use Tests\WorkflowTestCase;

class PendingCodesTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareOrders();
    }

    public function test_pending_articles_are_individual_read_only_and_disappear_when_corrected(): void
    {
        $this->asRole('admin');
        $document = $this->document([
            ['Codigo' => 'SAMPLE', 'cant.' => 1], ['Codigo' => 'SAMPLE', 'cant.' => 2, '_found' => 'missing'],
            ['Codigo' => 'BLOCK', '_found' => 'blocked'], ['Codigo' => 'MULTI', '_found' => 'ambiguous'],
            array_replace($this->verifiedArticle(), ['b1_xesp' => 0]), $this->verifiedArticle(),
        ]);
        $data = $this->getJson('/api/pending-codes')->assertOk()->assertJsonPath('total', 5)->json('data');
        $this->assertSame(['unverified', 'missing', 'blocked', 'ambiguous', 'packaging'], array_column($data, 'state'));
        $this->assertCount(5, array_unique(array_column($data, 'id')));
        $this->putJson('/api/pending-codes', [])->assertStatus(405);
        $document->update(['extracted' => array_replace($document->extracted, ['articulos' => [$this->verifiedArticle()]])]);
        $this->getJson('/api/pending-codes')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_backend_filters_search_all_documents_before_pagination(): void
    {
        $this->asRole('operador');
        $old = $this->document([['Codigo' => 'ONLY-OLD', 'cant.' => 5]], ['original_name' => 'old-sample.pdf', 'updated_at' => now()->subDays(2)]);
        for ($i = 0; $i < 25; $i++) {
            $this->document([['Codigo' => 'NEW-'.$i, 'cant.' => 1]]);
        }
        $this->getJson('/api/pending-codes')->assertOk()->assertJsonPath('total', 26)->assertJsonCount(20, 'data');
        $this->getJson('/api/pending-codes?product=ONLY-OLD&pdf=old&company=prueba&customer_order=TEST-OC')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.document_id', $old->id);
        $this->getJson('/api/pending-codes?page=2')->assertOk()->assertJsonCount(6, 'data');
    }

    public function test_pending_list_permissions(): void
    {
        $this->asRole('verificador');
        $this->getJson('/api/pending-codes')->assertForbidden();
        $this->asRole('vendedor');
        $this->getJson('/api/pending-codes')->assertForbidden();
    }
}
