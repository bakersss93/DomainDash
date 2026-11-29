<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;
use App\Support\Security\StaffPermissions;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    /**
     * Roles an API key may assign. Only Customer is assignable with users.write; the staff roles
     * (Technician, Administrator) need the explicit users.admin scope, because a staff account
     * can see every client's data.
     */
    private function assignableRoles(Request $request): array
    {
        $key = $request->attributes->get('api_key');
        $roles = ['Customer'];

        if ($key && $key->allowsScope('users.admin')) {
            $roles[] = 'Technician';
            $roles[] = 'Administrator';
        }

        // Only roles that actually exist.
        return array_values(array_intersect($roles, Role::pluck('name')->all()));
    }

    private function typeOf(?string $role): ?string
    {
        return $role === null ? null : (in_array($role, StaffPermissions::STAFF_ROLES, true) ? 'staff' : 'client');
    }

    /** Staff roles never come with client organisations; customer-class roles need at least one. No role: no rule. */
    private function assertTypeRules(?string $role, array $clientIds): void
    {
        $type = $this->typeOf($role);
        if ($type === 'staff' && $clientIds !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['client_ids' => 'Staff accounts cannot be linked to client organisations.']);
        }
        if ($type === 'client' && $clientIds === []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['client_ids' => 'A client account needs at least one client organisation (client_ids).']);
        }
        if ($type === null && $clientIds !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['role' => 'A customer role is required to link a user to client organisations.']);
        }
    }

    private function canManageTarget(Request $request, User $user): bool
    {
        $key = $request->attributes->get('api_key');

        // Any staff-role holder (Administrator or Technician) needs the explicit users.admin scope.
        return ! $user->hasAnyRole(\App\Support\Security\StaffPermissions::STAFF_ROLES) || ($key && $key->allowsScope('users.admin'));
    }

    public function index(Request $request): JsonResponse
    {
        $q = User::with('roles');

        if ($request->filled('search')) {
            $s = $request->search;
            $q->where(fn($query) => $query->where('name', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%"));
        }

        $paginated = $q->orderBy('name')->paginate(min(100, max(1, (int) $request->get('per_page', 100))));

        $paginated->getCollection()->transform(fn($user) => $this->format($user));

        return response()->json($paginated);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name'                  => 'required|string|max:255',
            'email'                 => 'required|email|unique:users,email',
            'password'              => ['required', 'string', \Illuminate\Validation\Rules\Password::defaults(), 'confirmed'],
            'password_confirmation' => 'required|string',
            'is_active'             => 'nullable|boolean',
            'role'                  => ['nullable', 'string', Rule::in($this->assignableRoles($request))],
            'client_ids'            => 'nullable|array',
            'client_ids.*'          => 'integer|exists:clients,id',
        ]);
        $this->assertTypeRules($data['role'] ?? null, $data['client_ids'] ?? []);

        $user = User::create([
            'name'      => $data['name'],
            'email'     => $data['email'],
            'password'  => Hash::make($data['password']),
            'is_active' => $data['is_active'] ?? true,
            'mfa_preference' => 'enforced', // API-created users must enrol MFA
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        if (!empty($data['role'])) {
            $user->syncRoles([$data['role']]);
        }
        if (! empty($data['client_ids'])) {
            $user->clients()->sync($data['client_ids']); // only reachable for client (customer-class) roles, see assertTypeRules
        }

        \App\Services\AuditLogger::logSystem('user.create', "User {$user->email} created via API.", [
            'service' => 'api', 'function' => 'user.create',
        ], ['new_values' => ['id' => $user->id, 'email' => $user->email, 'role' => $data['role'] ?? null]]);

        return response()->json($this->format($user->load('roles')), 201);
    }

    public function show(User $user): JsonResponse
    {
        return response()->json($this->format($user->load('roles')));
    }

    public function update(Request $request, User $user): JsonResponse
    {
        if (! $this->canManageTarget($request, $user)) {
            return response()->json(['message' => 'Staff accounts cannot be modified through the API without the users.admin scope.'], 403);
        }

        $data = $request->validate([
            'name'      => 'sometimes|required|string|max:255',
            'email'     => 'sometimes|required|email|unique:users,email,' . $user->id,
            'is_active' => 'nullable|boolean',
            'role'      => ['nullable', 'string', Rule::in($this->assignableRoles($request))],
            'client_ids'   => 'nullable|array',
            'client_ids.*' => 'integer|exists:clients,id',
        ]);

        // Same Staff / Client rules as the Users screen. Roles and organisations are judged together, as they will be after the save.
        $finalRole = array_key_exists('role', $data) ? ($data['role'] ?: null) : $user->roles->first()?->name;
        $finalClients = array_key_exists('client_ids', $data) ? ($data['client_ids'] ?? []) : $user->clients()->pluck('clients.id')->all();
        if (array_key_exists('role', $data) || array_key_exists('client_ids', $data)) {
            $this->assertTypeRules($finalRole, $finalClients);
        }

        // Changing a sign-in address lets the caller take over the account via password reset.
        $key = $request->attributes->get('api_key');
        if (isset($data['email']) && strcasecmp($data['email'], (string) $user->email) !== 0
            && ! ($key && $key->allowsScope('users.admin'))) {
            return response()->json(['message' => 'Changing a user email address requires the users.admin scope.'], 403);
        }

        $previousType = $this->typeOf($user->roles->first()?->name);
        $user->fill(array_intersect_key($data, array_flip(['name', 'email', 'is_active'])));
        $user->save();

        if (array_key_exists('role', $data)) {
            $user->syncRoles($data['role'] ? [$data['role']] : []);
        }
        if (array_key_exists('client_ids', $data) || ($finalRole && in_array($finalRole, StaffPermissions::STAFF_ROLES, true))) {
            $user->clients()->sync($finalClients);
        }
        if (isset($previousType) && $previousType !== $this->typeOf($finalRole)) {
            \App\Support\SessionRevoker::revoke($user);
        }

        return response()->json($this->format($user->load('roles')));
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        if (! $this->canManageTarget($request, $user)) {
            return response()->json(['message' => 'Staff accounts cannot be deleted through the API without the users.admin scope.'], 403);
        }

        if ($user->hasRole('Administrator') && User::role('Administrator')->count() <= 1) {
            return response()->json(['message' => 'The last administrator cannot be deleted.'], 422);
        }

        \App\Services\AuditLogger::logSystem('user.delete', "User {$user->email} deleted via API.", [
            'service' => 'api', 'function' => 'user.delete',
        ], ['old_values' => ['id' => $user->id, 'email' => $user->email]]);

        $user->delete();

        return response()->json(null, 204);
    }

    private function format(User $user): array
    {
        return [
            'id'             => $user->id,
            'name'           => $user->name,
            'email'          => $user->email,
            'is_active'      => (bool) $user->is_active,
            'mfa_preference' => $user->mfa_preference,
            'roles'          => $user->roles->pluck('name'),
            'created_at'     => $user->created_at,
            'updated_at'     => $user->updated_at,
        ];
    }
}
