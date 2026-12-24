<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Concerns\HasPerPage;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    use HasPerPage;

    public function index(Request $request)
    {
        $query = User::with(['roles', 'branch']);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $role = $request->input('role');
        if ($role !== null && $role !== '' && strtolower((string) $role) !== 'all') {
            $query->whereHas('roles', function ($rq) use ($role) {
                $rq->where('name', $role);
            });
        }

        $branchId = $request->input('branch_id');
        if ($branchId !== null && $branchId !== '' && strtolower((string) $branchId) !== 'all') {
            $query->where('branch_id', $branchId);
        }

        $statusInput = $request->input('status');
        if ($statusInput !== null && $statusInput !== '' && strtolower((string) $statusInput) !== 'all') {
            if ($statusInput === '1' || $statusInput === 'active' || (int) $statusInput === 1) {
                $query->where('is_active', true);
            } elseif ($statusInput === '0' || $statusInput === 'inactive' || (int) $statusInput === 0) {
                $query->where('is_active', false);
            }
        }

        $users = $query->orderBy('name')->paginate($this->perPage())->withQueryString();
        $roles = Role::orderBy('name')->pluck('name');
        $branches = Branch::orderBy('name')->get();

        return view('master.users.index', compact('users', 'roles', 'branches'));
    }

    public function create()
    {
        return view('master.users.create', $this->formOptions());
    }

    public function show(User $user)
    {
        // This is a management screen, not a public profile — "viewing" a user just
        // means editing them; no separate read-only detail page.
        return redirect()->route('master.users.edit', $user);
    }

    public function store(Request $request)
    {
        $data = $this->validateData($request);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'], // 'hashed' cast on the model hashes this automatically
            'branch_id' => $data['branch_id'] ?? null,
            'is_active' => isset($data['is_active']) ? (bool) $data['is_active'] : true,
            'time_in' => $data['time_in'] ?? null,
            'time_out' => $data['time_out'] ?? null,
        ]);
        $user->assignRole($data['role']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return redirect()->route('master.users.index')->with('status', 'User created successfully.');
    }

    public function edit(User $user)
    {
        return view('master.users.edit', array_merge(['user' => $user], $this->formOptions()));
    }

    public function update(Request $request, User $user)
    {
        $data = $this->validateData($request, $user);

        $isActive = isset($data['is_active']) ? (bool) $data['is_active'] : true;

        if ($request->user() && $request->user()->id === $user->id && ! $isActive) {
            throw ValidationException::withMessages(['is_active' => 'You cannot deactivate your own account.']);
        }

        if ($user->hasRole('Owner') && ! $isActive && User::role('Owner')->where('is_active', true)->count() <= 1) {
            throw ValidationException::withMessages(['is_active' => 'Cannot deactivate the only active Owner.']);
        }

        $update = [
            'name' => $data['name'],
            'email' => $data['email'],
            'branch_id' => $data['branch_id'] ?? null,
            'is_active' => $isActive,
            'time_in' => $data['time_in'] ?? null,
            'time_out' => $data['time_out'] ?? null,
        ];
        // Blank password on edit means "keep current" — never overwrite with an empty hash.
        if (! empty($data['password'])) {
            $update['password'] = $data['password'];
        }

        $user->update($update);
        $user->syncRoles([$data['role']]);
        if (! $isActive) {
            $user->tokens()->delete();
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return redirect()->route('master.users.index')->with('status', 'User updated successfully.');
    }

    public function destroy(Request $request, User $user)
    {
        if ($request->user() && $request->user()->id === $user->id) {
            throw \Illuminate\Validation\ValidationException::withMessages(['user' => 'You cannot delete your own account.']);
        }

        if ($user->hasRole('Owner') && User::role('Owner')->count() <= 1) {
            throw \Illuminate\Validation\ValidationException::withMessages(['user' => 'Cannot delete the only remaining Owner.']);
        }

        $user->roles()->detach();
        $user->delete();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return redirect()->route('master.users.index')->with('status', 'User deleted successfully.');
    }

    private function formOptions(): array
    {
        return [
            'branches' => Branch::where('status', true)->orderBy('name')->pluck('name', 'id'),
            'roles' => Role::orderBy('name')->pluck('name', 'name'),
        ];
    }

    private function validateData(Request $request, ?User $user = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('users', 'name')->ignore($user?->id)],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user?->id)],
            'password' => [$user ? 'nullable' : 'required', 'string', 'min:8', 'confirmed'],
            'branch_id' => ['nullable', 'exists:branches,id'],
            'role' => ['required', 'string', Rule::exists('roles', 'name')],
            'is_active' => ['nullable', 'boolean'],
            'time_in' => ['nullable', 'date_format:H:i'],
            'time_out' => ['nullable', 'date_format:H:i'],
        ]);
    }
}
