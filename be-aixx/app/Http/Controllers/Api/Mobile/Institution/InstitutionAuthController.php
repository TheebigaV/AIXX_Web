<?php

namespace App\Http\Controllers\Api\Mobile\Institution;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use App\Models\InstitutionUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Phase 2 — institution accounts. A new institution starts as 'pending'; its courses are
 * only public once an AIXX admin approves it (PATCH /api/admin/institutions/{id}/status).
 */
class InstitutionAuthController extends Controller
{
    public const TYPES = ['university', 'training_centre', 'professional_body', 'vocational', 'other'];

    /** POST /api/institution/register */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'institution_name' => 'required|string|max:255',
            'type' => ['required', Rule::in(self::TYPES)],
            'registration_number' => 'nullable|string|max:100',
            'institution_email' => 'required|email|max:255',
            'phone' => 'nullable|string|max:30',
            'website' => 'nullable|url|max:255',
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:5000',
            'contact_name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:institution_users,email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        [$institution, $user] = DB::transaction(function () use ($data) {
            $slug = Str::slug($data['institution_name']);
            $institution = Institution::create([
                'name' => $data['institution_name'],
                'slug' => Institution::where('slug', $slug)->exists() ? $slug . '-' . Str::lower(Str::random(5)) : $slug,
                'type' => $data['type'],
                'registration_number' => $data['registration_number'] ?? null,
                'email' => $data['institution_email'],
                'phone' => $data['phone'] ?? null,
                'website' => $data['website'] ?? null,
                'address' => $data['address'] ?? null,
                'city' => $data['city'] ?? null,
                'description' => $data['description'] ?? null,
            ]);
            $user = $institution->users()->create([
                'name' => $data['contact_name'], 'email' => $data['email'], 'password' => $data['password'], 'role' => 'owner',
            ]);

            return [$institution, $user];
        });

        return response()->json([
            'success' => true,
            'message' => 'Institution registered. Your courses will be visible to learners after AIXX approves your account.',
            'data' => ['token' => $user->createToken('institution')->plainTextToken, 'user' => $this->presentUser($user), 'institution' => $institution->fresh()->present(true)],
        ], 201);
    }

    /** POST /api/institution/login */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $user = InstitutionUser::where('email', $data['email'])->first();
        if (!$user || !Hash::check($data['password'], $user->password)) {
            return response()->json(['success' => false, 'message' => 'Invalid email or password.'], 401);
        }
        if ($user->institution->status === 'suspended') {
            return response()->json(['success' => false, 'code' => 'suspended', 'message' => 'This institution account is suspended. Contact AIXX support.'], 403);
        }
        $user->update(['last_login_at' => now()]);

        return response()->json(['success' => true, 'data' => [
            'token' => $user->createToken('institution')->plainTextToken, 'user' => $this->presentUser($user), 'institution' => $user->institution->present(true),
        ]]);
    }

    /** POST /api/institution/logout */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['success' => true, 'message' => 'Logged out.']);
    }

    /** GET /api/institution/me */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['success' => true, 'data' => [
            'user' => $this->presentUser($user),
            'institution' => $user->institution->present(true) + ['status_note' => $user->institution->status_note],
            'stats' => [
                'courses' => $user->institution->courses()->count(),
                'published_courses' => $user->institution->courses()->where('status', 'published')->count(),
                'open_applications' => \App\Models\CourseApplication::whereIn('status', ['submitted', 'under_review'])
                    ->whereHas('course', fn ($q) => $q->where('institution_id', $user->institution_id))->count(),
            ],
        ]]);
    }

    /** PUT /api/institution/profile (multipart allowed for logo) */
    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'type' => ['sometimes', Rule::in(self::TYPES)],
            'registration_number' => 'sometimes|nullable|string|max:100',
            'email' => 'sometimes|email|max:255',
            'phone' => 'sometimes|nullable|string|max:30',
            'website' => 'sometimes|nullable|url|max:255',
            'address' => 'sometimes|nullable|string|max:255',
            'city' => 'sometimes|nullable|string|max:100',
            'description' => 'sometimes|nullable|string|max:5000',
            'logo' => 'sometimes|image|max:2048',
        ]);
        $institution = $request->user()->institution;
        if ($request->hasFile('logo')) {
            if ($institution->logo_path) {
                Storage::disk('public')->delete($institution->logo_path);
            }
            $data['logo_path'] = $request->file('logo')->store('institutions', 'public');
        }
        unset($data['logo']);
        $institution->update($data);

        return response()->json(['success' => true, 'data' => $institution->fresh()->present(true)]);
    }

    protected function presentUser(InstitutionUser $u): array
    {
        return ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role];
    }
}
