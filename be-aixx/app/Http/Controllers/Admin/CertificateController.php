<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CertificateAttempt;
use App\Models\Student;
use App\Models\Training;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CertificateController extends Controller
{
    /**
     * GET /api/admin/certificates — Issued certificates, newest first.
     * Filters: search (name, email, registration id, token), training_id, status (active|revoked), per_page.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:255',
            'training_id' => 'nullable|integer',
            'status' => 'nullable|in:active,revoked',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = CertificateAttempt::with(['student:id,full_name,email,registration_id', 'training:id,name,slug'])
            ->where('passed', true)
            ->whereNotNull('certificate_token');

        if (!empty($validated['training_id'])) {
            $query->where('training_id', $validated['training_id']);
        }
        if (($validated['status'] ?? null) === 'active') {
            $query->whereNull('revoked_at');
        } elseif (($validated['status'] ?? null) === 'revoked') {
            $query->whereNotNull('revoked_at');
        }
        if (!empty($validated['search'])) {
            $term = '%' . $validated['search'] . '%';
            $query->where(function ($q) use ($term) {
                $q->where('certificate_token', 'like', $term)
                    ->orWhereHas('student', fn ($s) => $s->where('full_name', 'like', $term)
                        ->orWhere('email', 'like', $term)
                        ->orWhere('registration_id', 'like', $term));
            });
        }

        $page = $query->orderByDesc('issued_at')->orderByDesc('id')->paginate($validated['per_page'] ?? 15);
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        return response()->json([
            'data' => collect($page->items())->map(fn (CertificateAttempt $a) => [
                'id' => $a->id,
                'student' => $a->student ? [
                    'id' => $a->student->id,
                    'full_name' => $a->student->full_name,
                    'email' => $a->student->email,
                    'registration_id' => $a->student->registration_id,
                ] : null,
                'training' => $a->training ? ['id' => $a->training->id, 'name' => $a->training->name, 'slug' => $a->training->slug] : null,
                'score' => $a->score,
                'certificate_token' => $a->certificate_token,
                'verify_url' => "{$frontend}/certificate/verify/{$a->certificate_token}",
                'issued_at' => $a->issued_at?->toIso8601String(),
                'revoked_at' => $a->revoked_at?->toIso8601String(),
                'status' => $a->revoked_at ? 'revoked' : 'active',
            ]),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * POST /api/admin/certificate/issue — Manually issue certificate.
     */
    public function issue(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => 'required|exists:students,id',
            'training_id' => 'required|exists:trainings,id',
            'score' => 'nullable|integer|min:0|max:100',
        ]);

        $student = Student::findOrFail($validated['student_id']);
        $training = Training::findOrFail($validated['training_id']);

        $attempt = CertificateAttempt::updateOrCreate(
            ['student_id' => $student->id, 'training_id' => $training->id, 'is_completed' => true],
            [
                'score' => $validated['score'] ?? 100,
                'passed' => true,
                'completed_at' => now(),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Certificate issued successfully.',
            'data' => [
                'attempt_id' => $attempt->id,
                'certificate_token' => $attempt->certificate_token,
                'issued_at' => $attempt->issued_at?->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * PATCH /api/admin/certificate/{id}/revoke — Revoke a certificate.
     */
    public function revoke(int $id): JsonResponse
    {
        $attempt = CertificateAttempt::findOrFail($id);
        $attempt->update(['revoked_at' => now()]);

        return response()->json(['success' => true, 'message' => 'Certificate revoked.'], 200);
    }
}
