<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Tymon\JWTAuth\Facades\JWTAuth;

class UserController extends Controller
{
    // ─── Helper: get JWT authenticated user ────────────────────────
    private function jwtUser()
    {
        return JWTAuth::setToken(request()->cookie('jwt_token'))->authenticate();
    }

    // ─── Helper: clean a list (trim, drop blanks/duplicates), null if empty ──
    private function normalizeList($value): ?array
    {
        if ($value === null) {
            return null;
        }

        $list = collect((array) $value)
            ->map(fn($v) => trim((string) $v))
            ->filter(fn($v) => $v !== '')
            ->unique()
            ->values()
            ->all();

        return empty($list) ? null : $list;
    }

    // ─── Helper: role names a given set of role-names is NOT allowed to assign ──
    private function restrictedRoleNamesFor(array $userRoleNames): array
    {
        $restrictions = [
            'super-admin' => [],
            'admin'       => ['super-admin'],
            'editor'      => ['admin', 'super-admin'],
            'reviewer'    => ['admin', 'super-admin'],
            'author'      => ['admin', 'super-admin'],
        ];

        if (empty($userRoleNames)) {
            return [];
        }

        $forbiddenSets = array_map(function ($roleName) use ($restrictions) {
            $roleName = strtolower($roleName);
            return $restrictions[$roleName] ?? [];
        }, $userRoleNames);

        $intersection = array_reduce($forbiddenSets, function ($carry, $set) {
            return $carry === null ? $set : array_intersect($carry, $set);
        }, null);

        return array_values($intersection ?? []);
    }

    // ─── Helper: department & expertise are mandatory only for "reviewer" ──
    private function reviewerFieldErrors(array $roleIds, ?array $departments, ?array $areas): array
    {
        if (empty($roleIds)) {
            return [];
        }

        $isReviewer = Role::whereIn('id', $roleIds)
            ->pluck('name')
            ->map(fn($n) => strtolower($n))
            ->contains('reviewer');

        if (!$isReviewer) {
            return [];
        }

        $errors = [];
        if (empty($departments)) {
            $errors['department'] = ['At least one department is required for the Reviewer role.'];
        }
        if (empty($areas)) {
            $errors['areas_of_research_expertise'] = ['At least one area of research expertise is required for the Reviewer role.'];
        }

        return $errors;
    }

    // ─── Web view only ─────────────────────────────────────────────
    public function index()
    {
        try {
            return view('admin.users');
        } catch (\Exception $e) {
            Log::error('Failed to load users view', ['error' => $e->getMessage()]);
            return back()->with('error', 'Failed to load users page.');
        }
    }

    // ─── API: current logged-in user's roles ───────────────────────
    public function me()
    {
        try {
            $user = $this->jwtUser();

            return response()->json([
                'status' => true,
                'roles'  => $user->getRoleNames(), // Collection of role name strings
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to fetch current user', ['error' => $e->getMessage()]);
            return response()->json([
                'status'  => false,
                'message' => 'Failed to fetch current user.',
            ], 500);
        }
    }

    // ─── API: List users ───────────────────────────────────────────
    public function adminIndex(Request $request)
    {
        try {
            $currentUser = $this->jwtUser();

            $query = User::with(['roles.permissions'])
                         ->where('id', '!=', $currentUser->id);

            if ($request->filled('search')) {
                $query->where(function ($q) use ($request) {
                    $q->where('name',    'like', '%' . $request->search . '%')
                      ->orWhere('email', 'like', '%' . $request->search . '%')
                      ->orWhere('department', 'like', '%' . $request->search . '%')
                      ->orWhere('areas_of_research_expertise', 'like', '%' . $request->search . '%');
                });
            }

            $perPage = (int) $request->get('per_page', 10);
            $users   = $query->orderBy('id', 'desc')->paginate($perPage);

            return response()->json([
                'status' => true,
                'data'   => $users->map(fn($u) => [
                    'id'                          => $u->id,
                    'name'                        => $u->name,
                    'email'                       => $u->email,
                    'department'                  => $u->department ?? [],                  // array
                    'areas_of_research_expertise' => $u->areas_of_research_expertise ?? [], // array
                    'roles' => $u->roles->map(fn($r) => [
                        'id'          => $r->id,
                        'name'        => $r->name,
                        'permissions' => $r->permissions->map(fn($p) => [
                            'id'   => $p->id,
                            'name' => $p->name,
                        ]),
                    ]),
                ]),
                'meta' => [
                    'current_page' => $users->currentPage(),
                    'last_page'    => $users->lastPage(),
                    'per_page'     => $users->perPage(),
                    'total'        => $users->total(),
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to fetch users', ['error' => $e->getMessage()]);
            return response()->json([
                'status'  => false,
                'message' => 'Failed to fetch users.',
            ], 500);
        }
    }

    // ─── API: Roles list for modals (with their permissions) ───────
    public function rolesAndPermissions()
    {
        try {
            $roles = Role::with('permissions')->orderBy('name')->get()
                ->map(fn($r) => [
                    'id'          => $r->id,
                    'name'        => $r->name,
                    'permissions' => $r->permissions->map(fn($p) => [
                        'id'   => $p->id,
                        'name' => $p->name,
                    ]),
                ]);

            return response()->json([
                'status' => true,
                'roles'  => $roles,
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to fetch roles for users meta', ['error' => $e->getMessage()]);
            return response()->json([
                'status'  => false,
                'message' => 'Failed to fetch roles.',
            ], 500);
        }
    }

    // ─── API: Departments list (live from RNTU API, with fallback) ──
    public function departments()
    {
        // Fallback copy of https://rntu.ac.in/api/v1/departments
        $fallback = [
            'Department Of Physical Education',
            'Department of Civil Engineering',
            'Department of Commerce',
            'Department of Computer Science & Engineering',
            'Department of CS/IT',
            'Department of Education',
            'Department of Electrical & Electronics Engineering',
            'Department of Electronics and Communication Engineering',
            'Department of Humanities and Liberal Arts',
            'Department of Law',
            'Department of Life Science',
            'Department of Management',
            'Department of Mechanical Engineering',
            'Department of Nursing',
            'Department of Paramedical sciences',
            'Department of Pharmacy',
            'Department of Physical Science',
            'Department of Public Health',
            'Department of Yoga',
            'Tagore Institute of Rural Management',
            'Tagore National School of Drama',
        ];

        try {
            $names = Cache::get('rntu_departments');

            if (empty($names)) {
                $res = Http::timeout(8)
                    ->acceptJson()
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; JournalApp/1.0)'])
                    ->withoutVerifying() // avoids SSL errors on local/XAMPP servers
                    ->get('https://rntu.ac.in/api/v1/departments');

                if (!$res->successful()) {
                    throw new \RuntimeException('Departments API returned HTTP ' . $res->status());
                }

                $names = collect($res->json('data', []))
                    ->pluck('name')
                    ->filter()
                    ->sort()
                    ->values()
                    ->all();

                if (empty($names)) {
                    throw new \RuntimeException('Departments API returned an empty list');
                }

                Cache::put('rntu_departments', $names, 3600);
            }

            return response()->json([
                'status'      => true,
                'source'      => 'api',
                'departments' => $names,
            ]);

        } catch (\Throwable $e) {
            Log::warning('Departments API failed, using fallback list', ['error' => $e->getMessage()]);

            return response()->json([
                'status'      => true,
                'source'      => 'fallback',
                'departments' => $fallback,
            ]);
        }
    }

    // ─── API: Store new user ───────────────────────────────────────
    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'name'                          => 'required|string|max:255',
                'email'                         => 'required|email|unique:users,email',
                'password'                      => 'required|string|min:8|confirmed',
                'department'                    => 'nullable|array',
                'department.*'                  => 'nullable|string|max:255',
                'areas_of_research_expertise'   => 'nullable|array',
                'areas_of_research_expertise.*' => 'nullable|string|max:255',
                'roles'                         => 'nullable|array',
                'roles.*'                       => 'integer|exists:roles,id',
            ]);

            $departments = $this->normalizeList($validated['department'] ?? null);
            $areas       = $this->normalizeList($validated['areas_of_research_expertise'] ?? null);

            // ─── Reviewer needs department + expertise ──────────────
            $reviewerErrors = $this->reviewerFieldErrors($validated['roles'] ?? [], $departments, $areas);

            if (!empty($reviewerErrors)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Validation failed.',
                    'errors'  => $reviewerErrors,
                ], 422);
            }

            // ─── Enforce role-assignment restrictions ───────────────
            if (!empty($validated['roles'])) {
                $currentUser      = $this->jwtUser();
                $currentRoleNames = $currentUser->getRoleNames()->toArray();
                $forbiddenNames   = $this->restrictedRoleNamesFor($currentRoleNames);

                $requestedRoleNames = Role::whereIn('id', $validated['roles'])
                    ->pluck('name')
                    ->map(fn($n) => strtolower($n))
                    ->toArray();

                $violations = array_intersect($requestedRoleNames, $forbiddenNames);

                if (!empty($violations)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'You are not allowed to assign one or more of the selected roles.',
                    ], 403);
                }
            }

            $user = User::create([
                'name'                        => $validated['name'],
                'email'                       => $validated['email'],
                'password'                    => $validated['password'], // 'hashed' cast handles hashing
                'department'                  => $departments, // array cast → JSON
                'areas_of_research_expertise' => $areas,       // array cast → JSON
            ]);

            if (!empty($validated['roles'])) {
                $roleNames = Role::whereIn('id', $validated['roles'])
                                 ->pluck('name')
                                 ->toArray();
                $user->syncRoles($roleNames);
            }

            // No direct permissions — inherited from roles only
            $user->syncPermissions([]);

            Log::info('User created', [
                'by'       => $this->jwtUser()->id,
                'new_user' => $user->id,
            ]);

            return response()->json([
                'status'  => true,
                'message' => 'User "' . $user->name . '" created successfully!',
                'data'    => [
                    'id'                          => $user->id,
                    'name'                        => $user->name,
                    'email'                       => $user->email,
                    'department'                  => $user->department ?? [],
                    'areas_of_research_expertise' => $user->areas_of_research_expertise ?? [],
                ],
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed.',
                'errors'  => $e->errors(),
            ], 422);

        } catch (\Exception $e) {
            Log::error('Failed to create user', ['error' => $e->getMessage()]);
            return response()->json([
                'status'  => false,
                'message' => 'Failed to create user.',
            ], 500);
        }
    }

    // ─── API: Update roles only (roles are source of truth) ────────
    public function updateRoles(Request $request, $id)
    {
        try {
            $currentUser = $this->jwtUser();
            $user        = User::findOrFail($id);

            if ($user->id === $currentUser->id) {
                return response()->json([
                    'status'  => false,
                    'message' => 'You cannot change your own roles.',
                ], 403);
            }

            $validated = $request->validate([
                'department'                    => 'nullable|array',
                'department.*'                  => 'nullable|string|max:255',
                'areas_of_research_expertise'   => 'nullable|array',
                'areas_of_research_expertise.*' => 'nullable|string|max:255',
                'roles'                         => 'nullable|array',
                'roles.*'                       => 'integer|exists:roles,id',
            ]);

            // Fall back to the values already stored if the form didn't send them
            $departments = $request->has('department')
                ? $this->normalizeList($validated['department'] ?? null)
                : $this->normalizeList($user->department);

            $areas = $request->has('areas_of_research_expertise')
                ? $this->normalizeList($validated['areas_of_research_expertise'] ?? null)
                : $this->normalizeList($user->areas_of_research_expertise);

            // ─── Reviewer needs department + expertise ──────────────
            $reviewerErrors = $this->reviewerFieldErrors($validated['roles'] ?? [], $departments, $areas);

            if (!empty($reviewerErrors)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Validation failed.',
                    'errors'  => $reviewerErrors,
                ], 422);
            }

            // ─── Enforce role-assignment restrictions ───────────────
            if (!empty($validated['roles'])) {
                $currentRoleNames = $currentUser->getRoleNames()->toArray();
                $forbiddenNames   = $this->restrictedRoleNamesFor($currentRoleNames);

                $requestedRoleNames = Role::whereIn('id', $validated['roles'])
                    ->pluck('name')
                    ->map(fn($n) => strtolower($n))
                    ->toArray();

                $violations = array_intersect($requestedRoleNames, $forbiddenNames);

                if (!empty($violations)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'You are not allowed to assign one or more of the selected roles.',
                    ], 403);
                }
            }

            $roleNames = Role::whereIn('id', $validated['roles'] ?? [])
                             ->pluck('name')
                             ->toArray();

            $user->syncRoles($roleNames);

            $user->update([
                'department'                  => $departments,
                'areas_of_research_expertise' => $areas,
            ]);

            // Wipe direct permissions — roles are the single source of truth
            $user->syncPermissions([]);

            Log::info('User roles updated', [
                'by'      => $currentUser->id,
                'user_id' => $user->id,
                'roles'   => $roleNames,
            ]);

            return response()->json([
                'status'  => true,
                'message' => $user->name . "'s roles updated successfully!",
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'User not found.',
            ], 404);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed.',
                'errors'  => $e->errors(),
            ], 422);

        } catch (\Exception $e) {
            Log::error('Failed to update user roles', [
                'user_id' => $id,
                'error'   => $e->getMessage(),
            ]);
            return response()->json([
                'status'  => false,
                'message' => 'Failed to update roles.',
            ], 500);
        }
    }

    // ─── API: Destroy user ─────────────────────────────────────────
    public function destroy($id)
    {
        try {
            $currentUser = $this->jwtUser();
            $user        = User::findOrFail($id);

            if ($user->id === $currentUser->id) {
                return response()->json([
                    'status'  => false,
                    'message' => 'You cannot delete yourself.',
                ], 403);
            }

            $userName = $user->name;
            $user->delete();

            Log::info('User deleted', [
                'by'        => $currentUser->id,
                'user_id'   => $id,
                'user_name' => $userName,
            ]);

            return response()->json([
                'status'  => true,
                'message' => 'User "' . $userName . '" deleted successfully!',
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'User not found.',
            ], 404);

        } catch (\Exception $e) {
            Log::error('Failed to delete user', [
                'user_id' => $id,
                'error'   => $e->getMessage(),
            ]);
            return response()->json([
                'status'  => false,
                'message' => 'Failed to delete user.',
            ], 500);
        }
    }
}