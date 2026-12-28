<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductReport;
use App\Support\PublicStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductReportController extends Controller
{
    public const REASONS = [
        'scam',
        'fake',
        'prohibited',
        'inappropriate',
        'wrong_info',
        'other',
    ];

    public function store(Request $request, Product $product): JsonResponse
    {
        $user = $request->user();

        if ($product->user_id === $user->id) {
            return response()->json([
                'message' => __('Vous ne pouvez pas signaler votre propre annonce.'),
            ], 422);
        }

        $data = $request->validate([
            'reason' => ['required', 'string', Rule::in(self::REASONS)],
            'details' => ['nullable', 'string', 'max:1000'],
        ]);

        $alreadyOpen = ProductReport::query()
            ->where('product_id', $product->id)
            ->where('user_id', $user->id)
            ->where('status', 'open')
            ->exists();

        if ($alreadyOpen) {
            return response()->json([
                'message' => __('Vous avez déjà signalé cette annonce. Notre équipe va la vérifier.'),
            ], 422);
        }

        $report = ProductReport::create([
            'product_id' => $product->id,
            'user_id' => $user->id,
            'reason' => $data['reason'],
            'details' => $data['details'] ?? null,
            'status' => 'open',
        ]);

        return response()->json([
            'id' => $report->id,
            'status' => $report->status,
            'message' => __('Merci, votre signalement a bien été envoyé à l’équipe Soukna.'),
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $query = ProductReport::query()
            ->with([
                'product:id,title,image,status,user_id',
                'product.seller:id,name,email,city',
                'reporter:id,name,email',
            ])
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $status = $request->string('status')->toString();
            if (in_array($status, ['open', 'resolved', 'dismissed'], true)) {
                $query->where('status', $status);
            }
        }

        $perPage = min(max($request->integer('per_page', 20), 1), 100);
        $paginator = $query->paginate($perPage);

        $paginator->through(fn (ProductReport $r) => [
            'id' => $r->id,
            'reason' => $r->reason,
            'details' => $r->details,
            'status' => $r->status,
            'created_at' => $r->created_at?->toIso8601String(),
            'product' => $r->product ? [
                'id' => $r->product->id,
                'title' => $r->product->title,
                'image' => PublicStorage::url($r->product->image),
                'status' => $r->product->status,
                'seller' => $r->product->seller ? [
                    'id' => $r->product->seller->id,
                    'name' => $r->product->seller->name,
                    'email' => $r->product->seller->email,
                    'city' => $r->product->seller->city,
                ] : null,
            ] : null,
            'reporter' => $r->reporter ? [
                'id' => $r->reporter->id,
                'name' => $r->reporter->name,
                'email' => $r->reporter->email,
            ] : null,
        ]);

        return response()->json([
            'data' => $paginator->items(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function update(Request $request, ProductReport $report): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', Rule::in(['open', 'resolved', 'dismissed'])],
        ]);

        $report->status = $data['status'];
        $report->save();

        return response()->json([
            'id' => $report->id,
            'status' => $report->status,
            'message' => __('Signalement mis à jour.'),
        ]);
    }
}
