<?php

namespace App\Services;

use App\Http\Resources\FeedbackResource;
use App\Jobs\SendFeedbackThankYouJob;
use App\Models\Feedback;
use App\Repositories\Contracts\FeedbackRepositoryInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FeedbackService
{
    public function __construct(
        protected FeedbackRepositoryInterface $feedbackRepository,
    ) {}

    /**
     * The newest feedback the app's own users sent, for the public marketing
     * carousel. Bug reports are left out because they often describe internal
     * details; comments and suggestions are the public-facing feedback.
     */
    public function listPublic(): JsonResponse
    {
        $items = Feedback::query()
            ->with(['user:id,name', 'shop:id,shop_name'])
            ->whereIn('type', [Feedback::TYPE_COMMENT, Feedback::TYPE_SUGGESTION])
            ->whereRaw('LENGTH(TRIM(message)) > 0')
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(static function (Feedback $feedback): array {
                return [
                    'id' => (string) $feedback->id,
                    'type' => $feedback->type,
                    'message' => (string) $feedback->message,
                    'rating' => (int) ($feedback->rating ?? 5),
                    'name' => (string) ($feedback->user?->name ?? ''),
                    'shopName' => (string) ($feedback->shop?->shop_name ?? ''),
                    'createdAt' => $feedback->created_at?->toISOString(),
                ];
            })
            ->values();

        return response()
            ->json(['data' => $items])
            ->header('Cache-Control', 'public, max-age=60');
    }

    public function listForShop(Request $request): JsonResponse
    {
        $paginator = $this->feedbackRepository->listForShop($request);

        return response()->json([
            'data' => FeedbackResource::collection($paginator),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ]);
    }

    public function show(int $id, int $shopId): JsonResponse
    {
        $feedback = $this->feedbackRepository->findForShop($id, $shopId);

        if (! $feedback) {
            return response()->json(['message' => 'Feedback not found'], 404);
        }

        return response()->json(new FeedbackResource($feedback));
    }

    public function create(array $data, int $userId, int $shopId): JsonResponse
    {
        $feedback = $this->feedbackRepository->create([
            'user_id' => $userId,
            'shop_id' => $shopId,
            'type' => $data['type'] ?? Feedback::TYPE_COMMENT,
            'message' => $data['message'],
            'rating' => $data['rating'] ?? 5,
        ]);

        // Acknowledgement only: the push is queued after the row exists so
        // the detail screen behind it can always find the feedback it names.
        SendFeedbackThankYouJob::dispatch(
            $shopId,
            $userId,
            (string) ($feedback->user?->name ?? ''),
            (int) $feedback->id,
            (string) $feedback->type,
            (string) $feedback->message,
        );

        return response()->json(new FeedbackResource($feedback), 201);
    }

    public function delete(int $id, int $shopId): JsonResponse
    {
        $feedback = $this->feedbackRepository->findForShop($id, $shopId);

        if (! $feedback) {
            return response()->json(['message' => 'Feedback not found'], 404);
        }

        $this->feedbackRepository->delete($feedback);

        return response()->json(null, 204);
    }
}
