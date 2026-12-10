<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\WorkflowTestCase;

class UserEmptyCodesTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('users', function (Blueprint $table) {
            $table->unique('code');
        });
        $this->asRole('admin');
        User::create(['name' => 'Anterior', 'email' => 'anterior@example.test', 'role' => 'operador', 'code' => []]);
    }

    public function test_multiple_users_can_be_created_without_seller_codes_with_the_existing_unique_index(): void
    {
        foreach ([['code' => []], ['code' => null], [], ['code' => []]] as $index => $codes) {
            $this->postJson('/api/users', $codes + [
                'name' => 'Usuario '.$index,
                'email' => 'user'.$index.'@example.test',
                'password' => 'test-password',
                'role' => $index % 2 ? 'verificador' : 'operador',
            ])->assertCreated()->assertJsonPath('code', null);
        }
        $this->assertSame([], User::where('email', 'anterior@example.test')->firstOrFail()->code);
    }

    public function test_multiple_users_can_be_saved_with_empty_codes_and_old_codes_are_preserved_when_omitted(): void
    {
        foreach (['000002', '000003'] as $index => $code) {
            $user = User::create(['name' => 'Existente '.$index, 'email' => 'existing'.$index.'@example.test', 'role' => 'verificador', 'code' => [$code]]);
            $this->putJson('/api/user', ['email' => $user->email, 'name' => $user->name.' editado'])->assertOk();
            $this->assertSame([$code], $user->fresh()->code);
            $this->assertSame('verificador', $user->fresh()->role);
            $this->putJson('/api/user', ['email' => $user->email, 'name' => $user->name, 'role' => 'verificador', 'code' => []])->assertOk();
            $this->assertNull($user->fresh()->code);
        }
    }
}
