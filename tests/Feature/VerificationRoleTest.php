<?php

namespace Tests\Feature;

use Tests\WorkflowTestCase;

class VerificationRoleTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareOrders();
    }

    public function test_verificador_sees_accepted_documents_from_all_commercial_sellers(): void
    {
        $this->asRole('verificador');
        $first = $this->document([$this->verifiedArticle()], ['status' => 'accepted', 'seller_portfolio' => true, 'assigned_seller_code' => '000001']);
        $second = $this->document([array_replace($this->verifiedArticle(), ['c6_prcven' => 3])], ['status' => 'accepted', 'seller_portfolio' => true, 'assigned_seller_code' => '999999']);
        $second->update(['extracted' => array_replace($second->extracted, ['c5_tabela' => 'AFB'])]);
        $review = $this->document([$this->verifiedArticle()]);
        $this->getJson('/api/documents?scope=verification')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/api/documents/'.$second->id)->assertOk();
        $this->getJson('/api/documents/'.$review->id)->assertForbidden();
        $this->getJson('/api/documents?scope=ocr')->assertForbidden();
        $this->postJson('/api/documents/'.$first->id.'/accept')->assertForbidden();
        $this->getJson('/api/documents/'.$second->id.'/pdf')->assertNotFound(); // Authorized; synthetic file doesn't exist.
        $this->putJson('/api/documents/'.$second->id.'/seller-items', ['articulos' => [array_replace($this->verifiedArticle(), ['cant.' => '600.5', 'c6_prcven' => 3])], 'c5_tabela' => 'AFB'])
            ->assertOk()->assertJsonPath('extracted.articulos.0.c6_prcven', 3)->assertJsonPath('extracted.c5_tabela', 'AFB');
        $this->assertSame('600.5', $second->fresh()->extracted['articulos'][0]['cant.']);
        $this->assertSame('999999', $second->fresh()->assigned_seller_code);
    }

    public function test_administrator_can_assign_new_role_and_verificador_cannot_manage_users(): void
    {
        $this->asRole('admin');
        $this->postJson('/api/users', ['name' => 'Nuevo verificador', 'email' => 'nuevo@example.test', 'password' => 'test-password', 'role' => 'verificador'])->assertCreated()->assertJsonPath('role', 'verificador');
        $this->assertNotNull(\App\Models\User::where('email', 'nuevo@example.test')->value('email_verified_at'));
        $this->postJson('/api/login', ['email' => 'nuevo@example.test', 'password' => 'test-password'])->assertOk()->assertJsonPath('user.role', 'verificador');
        $this->asRole('verificador');
        $this->postJson('/api/users', ['name' => 'No permitido', 'email' => 'denied@example.test', 'password' => 'test-password', 'role' => 'admin'])->assertForbidden();
        $this->deleteJson('/api/user', ['email' => 'nuevo@example.test'])->assertForbidden();
        $this->postJson('/api/create-order', ['oc_cliente' => 'TEST'])->assertForbidden(); // Creation is restricted to the accepted-document workflow.
        $this->asRole('operador');
        $this->postJson('/api/create-order', [])->assertForbidden();
    }

    public function test_existing_seller_permissions_and_data_are_preserved(): void
    {
        $this->asRole('vendedor');
        $own = $this->document([$this->verifiedArticle()], ['status' => 'accepted', 'seller_portfolio' => true, 'assigned_seller_code' => '000001']);
        $other = $this->document([$this->verifiedArticle()], ['status' => 'accepted', 'seller_portfolio' => true, 'assigned_seller_code' => '999999']);
        $this->getJson('/api/documents?scope=seller')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $own->id);
        $this->getJson('/api/documents/'.$other->id)->assertForbidden();
    }

    public function test_acceptance_rejects_unresolved_products_and_missing_required_fields(): void
    {
        $this->asRole('control');
        foreach ([['Codigo' => 'MISSING', '_found' => 'missing'], array_replace($this->verifiedArticle(), ['b1_xesp' => 0])] as $index => $article) {
            if ($index === 1) {
                \Illuminate\Support\Facades\DB::connection('totvs')->table('sb1010')->update(['b1_xesp' => 0]);
            }
            $document = $this->document([$article]);
            $this->postJson('/api/documents/'.$document->id.'/accept')->assertUnprocessable();
            $this->assertSame('review', $document->fresh()->status);
        }
        \Illuminate\Support\Facades\DB::connection('totvs')->table('sb1010')->update(['b1_xesp' => 20]);
        $document = $this->document([$this->verifiedArticle()]);
        $document->update(['extracted' => array_replace($document->extracted, ['filial' => '0'])]);
        $this->postJson('/api/documents/'.$document->id.'/accept')->assertUnprocessable();
        $document->update(['extracted' => array_replace($document->extracted, ['filial' => '010104'])]);
        $this->postJson('/api/documents/'.$document->id.'/accept')->assertOk()->assertJsonPath('status', 'accepted');
    }
}
