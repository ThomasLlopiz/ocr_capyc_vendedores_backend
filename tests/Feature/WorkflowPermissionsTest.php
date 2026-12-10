<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\WorkflowTestCase;

class WorkflowPermissionsTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareOrders();
    }

    public function test_operators_and_verifiers_only_access_pending_codes_and_verification(): void
    {
        foreach (['operador', 'verificador'] as $role) {
            $this->asRole($role)->update(['code' => null]);
            $article = array_replace($this->verifiedArticle(), ['c6_prcven' => 3]);
            $document = $this->document([$article], ['status' => 'accepted', 'assigned_seller_code' => '999999', 'extracted' => array_replace($this->document([$article])->extracted, ['_workflow_stage' => $role === 'operador' ? 'codes' : 'verification'])]);
            if ($role === 'operador') {
                $this->getJson('/api/pending-codes')->assertOk();
                $this->getJson('/api/documents?scope=verification')->assertForbidden();
            } else {
                $this->getJson('/api/pending-codes')->assertForbidden();
                $this->getJson('/api/documents?scope=verification')->assertOk();
            }
            $this->getJson('/api/documents/'.$document->id)->assertOk();
            $this->putJson('/api/documents/'.$document->id.'/seller-items', ['articulos' => [$article]])->assertOk();
            $this->getJson('/api/empresas/totvs')->assertOk();
            if ($role === 'verificador') {
                $this->postJson('/api/documents/'.$document->id.'/orders')->assertCreated();
            } else {
                $this->postJson('/api/documents/'.$document->id.'/orders')->assertForbidden();
            }
            foreach (['/api/workflow-dashboard', '/api/input-pdfs', '/api/documents?scope=ocr', '/api/sc5010', '/api/sc6010', '/api/users', '/api/ocr-configurations', '/api/order-export/000001', '/api/orders/010104/000001', '/api/json/test'] as $url) {
                $this->getJson($url)->assertForbidden();
            }
            if ($role === 'operador') {
                $this->postJson('/api/documents/'.$document->id.'/accept')->assertOk();
            } else {
                $this->postJson('/api/documents/'.$document->id.'/accept')->assertForbidden();
            }
            $this->putJson('/api/update-order/000001', ['filial' => '010104'])->assertForbidden();
            $this->postJson('/api/split-order/000001', ['filial' => '010104'])->assertForbidden();
        }
    }

    public function test_control_accesses_the_operational_workflow_but_cannot_administer_users_or_ocr_configuration(): void
    {
        $this->asRole('control')->update(['code' => null]);
        $this->document([$this->verifiedArticle()], ['status' => 'accepted']);
        foreach (['/api/workflow-dashboard', '/api/input-pdfs', '/api/documents?scope=ocr', '/api/documents?scope=verification', '/api/pending-codes', '/api/sc5010', '/api/sc6010'] as $url) {
            $this->getJson($url)->assertOk();
        }
        $this->getJson('/api/users')->assertForbidden();
        $this->postJson('/api/users', [])->assertForbidden();
        $this->putJson('/api/user', [])->assertForbidden();
        $this->deleteJson('/api/user', [])->assertForbidden();
        $this->getJson('/api/ocr-configurations')->assertForbidden();
        $this->postJson('/api/ocr-configurations', [])->assertForbidden();
    }

    public function test_admin_can_assign_control_without_codes(): void
    {
        $this->asRole('admin');
        $this->postJson('/api/users', ['name' => 'Control', 'email' => 'control-new@example.test', 'password' => 'test-password', 'role' => 'control', 'code' => []])->assertCreated()->assertJsonPath('role', 'control')->assertJsonPath('code', null);
        $this->putJson('/api/user', ['email' => 'control-new@example.test', 'name' => 'Control editado', 'role' => 'control'])->assertOk();
        $this->assertSame('control', User::where('email', 'control-new@example.test')->firstOrFail()->role);
    }
}
