<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
class AuthController extends Controller
{
    // 1. Buscar vendedores en TOTVS
    public function buscarVendedores(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 1) {
            return response()->json(['data' => []]);
        }

        $query = DB::connection('totvs')
            ->table('sa3010')
            ->selectRaw('TRIM(a3_cod) as codigo, TRIM(a3_nome) as nombre')
            ->where(function ($qry) use ($q) {
                $qry->whereRaw('UPPER(TRIM(a3_nome)) LIKE ?', ['%' . mb_strtoupper($q) . '%'])
                    ->orWhereRaw('TRIM(a3_cod) LIKE ?', ['%' . $q . '%']);
            })
            ->groupByRaw('TRIM(a3_cod), TRIM(a3_nome)')
            ->orderBy('nombre')
            ->limit(20)
            ->get();

        return response()->json(['data' => $query]);
    }
    // 2. Crear usuario desde el panel de Admin
    public function store(Request $request)
    {
        abort_unless($request->user()->role === 'admin', 403);
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:6',
            'role' => 'required|in:admin,operador,vendedor,verificador,control',
            'code' => 'nullable|array',
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => $request->role,
            'code' => $request->code ?: null,
            'email_verified_at' => now(), // Lo damos por verificado al crearlo desde admin
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return response()->json($user, 201);
    }
    public function index(Request $request)
    {
        $currentUser = $request->user();
        Log::info('Users endpoint hit', [
            'user_id' => $currentUser->id,
            'user_role' => $currentUser->role,
        ]);

        if ($currentUser->role !== 'admin') {
            Log::warning('Unauthorized access attempt to users endpoint', ['user_id' => $currentUser->id]);
            return response()->json(['message' => 'Acceso denegado: Solo administradores pueden listar usuarios.'], 403);
        }

        $users = User::where(function ($query) {
            $query->where('role', '!=', 'admin')
                ->orWhereNull('role')
                ->orWhere('role', '');
        })
            ->select(['id', 'name', 'email', 'role', 'code', 'email_verified_at', 'created_at', 'updated_at'])
            ->get();

        Log::info('Users retrieved', [
            'count' => $users->count(),
            'users' => $users->toArray(),
        ]);

        return response()->json([
            'message' => 'Lista de usuarios obtenida exitosamente',
            'users' => $users,
        ], 200);
    }

    public function register(Request $request)
    {
        Log::info('Register endpoint hit', ['request' => $request->all()]);

        try {
            $request->validate([
                'name' => 'required|string|max:255|unique:users,name',
                'email' => 'required|string|email|unique:users,email',
                'password' => 'required|string|confirmed|min:8',
                'code' => 'nullable|string|size:6|unique:users,code',
            ], [
                'name.required' => 'El nombre es obligatorio.',
                'name.unique' => 'El nombre ya está registrado.',
                'email.required' => 'El correo es obligatorio.',
                'email.email' => 'El correo debe ser una dirección válida.',
                'email.unique' => 'El correo ya está registrado.',
                'password.required' => 'La contraseña es obligatoria.',
                'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
                'password.confirmed' => 'La confirmación de la contraseña no coincide.',
                'code.size' => 'El código debe tener exactamente 6 caracteres.',
                'code.unique' => 'El código ya está en uso por otro usuario.',
            ]);

            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'code' => $request->code ?? null,
            ]);

            $user->sendEmailVerificationNotification();

            $token = $user->createToken('api-token')->plainTextToken;

            return response()->json([
                'message' => 'Usuario creado exitosamente. Revisa tu email para confirmar.',
                'user' => $user,
                'token' => $token,
            ], 201)->header('Content-Type', 'application/json');
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        }
    }

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|string|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', $request->email)->first();

        if (!$user) {
            throw ValidationException::withMessages([
                'email' => ['No existe este email en la base de datos'],
            ]);
        }

        if (!$user->email_verified_at) {
            throw ValidationException::withMessages([
                'email' => ['Email no verificado. Por favor, verifica tu email'],
            ]);
        }

        if (!Auth::guard('web')->attempt($request->only(['email', 'password']))) {
            throw ValidationException::withMessages([
                'email' => ['Contraseña incorrecta'],
            ]);
        }

        $user = Auth::guard('web')->user();
        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'message' => 'Inicio de sesión exitoso',
            'user' => $user,
            'token' => $token,
        ]);
    }

    public function update(Request $request)
    {
        abort_unless($request->user()->role === 'admin', 403);
        try {
            $request->validate([
                'email' => 'required|email|exists:users,email',
                'name' => 'required|string|max:255',
                // CAMBIAMOS ESTO: Ahora acepta un array de códigos
                'code' => 'nullable|array',
                'code.*' => 'string|size:6',
                'role' => 'nullable|string|in:user,vendedor,admin,operador,verificador,control',
            ], [
                'email.required' => 'El correo es obligatorio.',
                'email.email' => 'El correo debe ser una dirección válida.',
                'email.exists' => 'El correo no existe en la base de datos.',
                'name.required' => 'El nombre es obligatorio.',
                'code.array' => 'El código debe ser una lista.',
                'code.*.size' => 'Cada código debe tener exactamente 6 caracteres.',
                'role.in' => 'El rol seleccionado no es válido.',
            ]);

            $user = User::where('email', $request->email)->firstOrFail();

            if ($request->user()->role !== 'admin') {
                return response()->json(['message' => 'Solo administradores pueden actualizar usuarios.'], 403);
            }

            // ACTUALIZAMOS: Guardamos el array y el rol
            $user->update([
                'name' => $request->name,
                'code' => $request->exists('code') ? ($request->code ?: null) : $user->code,
                'role' => $request->role ?? $user->role,
            ]);

            return response()->json(['message' => 'Usuario actualizado exitosamente'], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al actualizar usuario: ' . $e->getMessage(),
            ], 500);
        }
    }
    public function delete(Request $request)
    {
        abort_unless($request->user()->role === 'admin', 403);
        Log::info('Delete user endpoint hit', ['request' => $request->all()]);

        $request->validate([
            'email' => 'required|string|email|exists:users,email',
        ], [
            'email.required' => 'El correo es obligatorio.',
            'email.email' => 'El correo debe ser una dirección válida.',
            'email.exists' => 'El correo no existe en la base de datos.',
        ]);

        $authenticatedUser = $request->user();
        $targetUser = User::where('email', $request->email)->first();

        if ($authenticatedUser->email === $request->email) {
            throw ValidationException::withMessages([
                'email' => ['No puedes eliminar tu propio usuario.'],
            ]);
        }

        if ($targetUser->role === 'admin') {
            throw ValidationException::withMessages([
                'email' => ['No se puede eliminar un administrador.'],
            ]);
        }

        $targetUser->delete();

        return response()->json([
            'message' => 'Usuario eliminado exitosamente',
        ], 200);
    }

    public function forgotPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $status = Password::sendResetLink($request->only('email'));

        return $status === Password::RESET_LINK_SENT
            ? response()->json(['message' => 'Enlace de recuperación enviado'])
            : response()->json(['message' => 'Error al enviar el enlace'], 400);
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|string|confirmed|min:8',
        ]);

        $status = Password::reset(
            $request->only(['email', 'password', 'password_confirmation', 'token']),
            function ($user, $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();
            }
        );

        return $status === Password::PASSWORD_RESET
            ? response()->json(['message' => 'Contraseña restablecida'])
            : response()->json(['message' => 'Error al restablecer la contraseña'], 400);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Sesión cerrada exitosamente']);
    }
}
