<?php

namespace App\Http\Controllers\Api\Mobile\Career;

use App\Http\Controllers\Controller;
use App\Models\StudentCertification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Phase 1/2 — qualifications the learner holds from outside AIXX. Learners add them as
 * self-declared (optionally with a certificate file); institution-verified ones are
 * created automatically on course completion and cannot be edited or removed here.
 */
class QualificationController extends Controller
{
    /** GET /api/me/certifications */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $request->user()->certifications()->get()->map(fn ($c) => $c->present())->values()]);
    }

    /** POST /api/me/certifications (multipart if a file is attached) */
    public function store(Request $request): JsonResponse
    {
        $data = $this->rules($request, true);
        $data['file_path'] = $this->storeFile($request);
        $cert = $request->user()->certifications()->create(array_filter($data, fn ($v) => $v !== null) + ['verification_status' => 'self_declared']);

        return response()->json(['success' => true, 'data' => $cert->present()], 201);
    }

    /** POST /api/me/certifications/{id} (multipart-friendly update) — also PUT */
    public function update(int $id, Request $request): JsonResponse
    {
        $cert = $this->editable($id, $request);
        $data = $this->rules($request, false);
        if ($path = $this->storeFile($request)) {
            if ($cert->file_path) {
                Storage::disk('public')->delete($cert->file_path);
            }
            $data['file_path'] = $path;
        }
        $cert->update($data);

        return response()->json(['success' => true, 'data' => $cert->fresh()->present()]);
    }

    /** DELETE /api/me/certifications/{id} */
    public function destroy(int $id, Request $request): JsonResponse
    {
        $cert = $this->editable($id, $request);
        if ($cert->file_path) {
            Storage::disk('public')->delete($cert->file_path);
        }
        $cert->delete();

        return response()->json(['success' => true, 'message' => 'Deleted.']);
    }

    protected function editable(int $id, Request $request): StudentCertification
    {
        $cert = StudentCertification::where('student_id', $request->user()->id)->findOrFail($id);
        abort_if($cert->verification_status === 'verified', response()->json([
            'success' => false, 'code' => 'verified_locked', 'message' => 'Verified qualifications are managed by the issuing institution.',
        ], 422));

        return $cert;
    }

    protected function rules(Request $request, bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return collect($request->validate([
            'name' => "$req|string|max:255",
            'issuer' => 'sometimes|nullable|string|max:255',
            'issued_at' => 'sometimes|nullable|date|before_or_equal:today',
            'expires_at' => 'sometimes|nullable|date|after_or_equal:issued_at',
            'credential_id' => 'sometimes|nullable|string|max:255',
            'credential_url' => 'sometimes|nullable|url|max:500',
            'file' => 'sometimes|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]))->except('file')->all();
    }

    protected function storeFile(Request $request): ?string
    {
        return $request->hasFile('file') ? $request->file('file')->store('certifications', 'public') : null;
    }
}
