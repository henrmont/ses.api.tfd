<?php

namespace App\Services;

use App\Models\Module;
use App\Models\Professional;
use App\Models\User;
use Exception;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;

class UserService
{
    private const MODULE_NAME = 'tfd';
    private const AUTH_CONNECTION = 'auth';
    private const FALLBACK_DEFAULT_PASSWORD = '3c0#54ud3#m7';
    private const PROFESSIONAL_FIELDS = [
        'name',
        'cns',
        'registration',
        'professional_register',
        'cbo',
    ];

    protected ?Module $module;

    public function __construct(
        protected AuditService $auditService
    ) {
        $this->module = Module::where('name', self::MODULE_NAME)->first();
    }

    private function tfd(): Connection
    {
        return DB::connection();
    }

    private function auth(): Connection
    {
        return DB::connection(self::AUTH_CONNECTION);
    }

    private function resolveDefaultPassword(): string
    {
        $password = config('services.users.default_password', self::FALLBACK_DEFAULT_PASSWORD);

        return is_string($password) && $password !== ''
            ? $password
            : self::FALLBACK_DEFAULT_PASSWORD;
    }

    public function createUser(Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();
            $this->auth()->beginTransaction();

            $user = User::where('email', $request->email)->first();
            $professionalPayload = $this->getProfessionalPayload($request);
            $createdNewUser = false;

            if (!$user) {
                $createdNewUser = true;

                $userId = $this->auth()
                    ->table('users')
                    ->insertGetId([
                        'email'     => $request->email,
                        'name'      => $request->email,
                        'password'  => Hash::make($this->resolveDefaultPassword()),
                        'module_id' => $this->module?->id,
                    ]);
            } else {
                $user->update([
                    'is_valid'  => true,
                    'module_id' => $this->module?->id,
                ]);
            }

            $targetUserId = $user ? $user->id : $userId;

            $this->auth()
                ->table('user_modules')
                ->insert([
                    'user_id'   => $targetUserId,
                    'module_id' => $this->module?->id,
                ]);

            $professional = Professional::create(array_merge(
                ['user_id' => $targetUserId],
                $professionalPayload
            ));

            if ($request->has('types') && is_array($request->types)) {
                foreach ($request->types as $type) {
                    $professional->types()->create([
                        'type' => $type,
                    ]);
                }
            }

            $this->tfd()->commit();
            $this->auth()->commit();

            $this->auditService->log('createUser', [
                'target_user_id'   => $targetUserId,
                'target_email'     => $request->email,
                'created_new_user' => $createdNewUser,
                'professional_id'  => $professional->id,
                'cns'              => $professionalPayload['cns'] ?? null,
                'types'            => $request->input('types', []),
            ], $request);

            return response()->json(['message' => 'Usuário criado com sucesso.'], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            $this->auth()->rollBack();

            Log::error('Erro ao criar usuário: ' . $e->getMessage(), [
                'actor_id'     => auth()->id(),
                'ip'           => $request->ip(),
                'target_email' => $request->email,
                'trace'        => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function lockUser(User $user): JsonResponse
    {
        try {
            $this->auth()->beginTransaction();

            $userModule = $user->userModule()
                ->where('module_id', $this->module?->id)
                ->firstOrFail();

            $previousEditable = (bool) $userModule->is_editable;
            $nextEditable = !$previousEditable;
            $userModule->update(['is_editable' => $nextEditable]);

            $this->auth()->commit();

            $this->auditService->log('lockUser', [
                'target_user_id'    => $user->id,
                'target_email'      => $user->email,
                'previous_editable' => $previousEditable,
                'next_editable'     => $nextEditable,
            ]);

            $statusText = $nextEditable ? 'destravado' : 'travado';

            return response()->json([
                'message' => "Usuário {$statusText} com sucesso.",
            ], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->auth()->rollBack();
            Log::error('Erro ao alternar trava do usuário: ' . $e->getMessage(), [
                'actor_id'       => auth()->id(),
                'ip'             => request()->ip(),
                'target_user_id' => $user->id,
                'trace'          => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function validateUser(User $user): JsonResponse
    {
        try {
            $this->auth()->beginTransaction();

            $userModule = $user->userModule()
                ->where('module_id', $this->module?->id)
                ->firstOrFail();

            $previousValid = (bool) $userModule->is_valid;
            $nextValid = !$previousValid;
            $userModule->update(['is_valid' => $nextValid]);

            if (!$nextValid && $user->module_id === $this->module?->id) {
                $user->update(['module_id' => null]);
            }

            $hasAnyValidModule = $user->userModule()->where('is_valid', true)->exists();
            $user->update(['is_valid' => $hasAnyValidModule]);

            $this->auth()->commit();

            $this->auditService->log('validateUser', [
                'target_user_id'        => $user->id,
                'target_email'          => $user->email,
                'previous_module_valid' => $previousValid,
                'next_module_valid'     => $nextValid,
                'user_global_is_valid'  => $hasAnyValidModule,
            ]);

            $statusText = $nextValid ? 'validado' : 'invalidado';

            return response()->json([
                'message' => "Usuário {$statusText} com sucesso.",
            ], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->auth()->rollBack();
            Log::error('Erro ao alternar validação do usuário: ' . $e->getMessage(), [
                'actor_id'       => auth()->id(),
                'ip'             => request()->ip(),
                'target_user_id' => $user->id,
                'trace'          => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function updateUser(User $user, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $payload = $this->getProfessionalPayload($request);

            $professional = $user->professional()->updateOrCreate(
                ['user_id' => $user->id],
                $payload
            );

            if ($request->has('types') && is_array($request->types)) {
                $professional->types()->delete();

                $newTypes = array_map(function ($type) {
                    return ['type' => $type];
                }, $request->types);

                $professional->types()->createMany($newTypes);
            }

            $this->tfd()->commit();

            $this->auditService->log('updateUser', [
                'target_user_id'  => $user->id,
                'target_email'    => $user->email,
                'professional_id' => $professional->id,
                'updated_fields'  => array_keys($payload),
                'types'           => $request->has('types') ? $request->input('types', []) : null,
            ], $request);

            return response()->json(['message' => 'Usuário atualizado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao atualizar usuário: ' . $e->getMessage(), [
                'actor_id'       => auth()->id(),
                'ip'             => $request->ip(),
                'target_user_id' => $user->id,
                'trace'          => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function deleteUser(User $user): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();
            $this->auth()->beginTransaction();

            $targetEmail = $user->email;
            $removedModuleId = null;

            $userModule = $user->userModule()
                ->where('module_id', $this->module?->id)
                ->first();

            if ($userModule) {
                $removedModuleId = $userModule->module_id;

                if ($user->module_id === $userModule->module_id) {
                    $user->update(['module_id' => null]);
                }

                $userModule->delete();
            }

            $deletedProfessionalsCount = $user->professional()->delete();

            $stillHasAnyValidModule = $user->userModule()->where('is_valid', true)->exists();
            if ($user->userModule()->doesntExist()) {
                $user->update(['is_valid' => false]);
            }

            $this->tfd()->commit();
            $this->auth()->commit();

            $this->auditService->log('deleteUser', [
                'target_user_id'              => $user->id,
                'target_email'                => $targetEmail,
                'removed_module_id'           => $removedModuleId,
                'deleted_professionals_count' => $deletedProfessionalsCount,
                'still_has_any_valid_module'  => $stillHasAnyValidModule,
            ]);

            return response()->json(['message' => 'Usuário excluído com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            $this->auth()->rollBack();
            Log::error('Erro ao excluir usuário: ' . $e->getMessage(), [
                'actor_id'       => auth()->id(),
                'ip'             => request()->ip(),
                'target_user_id' => $user->id,
                'trace'          => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function rolesUser(User $user, Request $request): JsonResponse
    {
        try {
            $rawRoles = $request->has('roles') ? $request->input('roles', []) : $request->all();
            $roleIds = collect($rawRoles)->map(fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item)->filter()->all();

            $roles = Role::findMany($roleIds);
            $user->syncRoles($roles);

            $this->auditService->log('rolesUser', [
                'target_user_id' => $user->id,
                'target_email'   => $user->email,
                'role_ids'       => $roles->pluck('id')->values()->all(),
                'role_names'     => $roles->pluck('name')->values()->all(),
            ], $request);

            return response()->json(['message' => 'Regras do usuário atualizadas com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            Log::error('Erro ao atualizar regras do usuário: ' . $e->getMessage(), [
                'actor_id'       => auth()->id(),
                'ip'             => $request->ip(),
                'target_user_id' => $user->id,
                'trace'          => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    private function getProfessionalPayload(Request $request): array
    {
        return $request->only(self::PROFESSIONAL_FIELDS);
    }
}