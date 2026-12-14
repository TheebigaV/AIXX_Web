<?php

namespace App\Http\Controllers\Api\Learner;

use App\Http\Controllers\Controller;
use App\Models\PaymentTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentHistoryController extends Controller
{
    /**
     * GET /api/me/payments — The signed-in learner's own payments, newest first.
     * The raw provider payload is never returned.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['per_page' => 'nullable|integer|min:1|max:100']);

        $page = PaymentTransaction::where('student_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'data' => collect($page->items())->map(fn (PaymentTransaction $t) => [
                'id' => $t->id,
                'provider' => $t->provider,
                'reference' => $t->external_id,
                'event_type' => $t->event_type,
                'amount' => $t->amount !== null ? (float) $t->amount : null,
                'currency' => $t->currency,
                'status' => $t->status,
                'created_at' => $t->created_at?->toIso8601String(),
            ]),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }
}
