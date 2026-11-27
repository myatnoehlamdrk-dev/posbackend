<?php

namespace App\Http\Controllers;

use App\Http\Resources\ShopResource;
use App\Models\Shop;
use App\Services\FuzzySearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = trim((string) $request->input('q', ''));

        if ($query === '') {
            return response()->json(ShopResource::collection(Shop::latest()->paginate(20)));
        }

        $matches = Shop::latest()->get()
            ->filter(function (Shop $shop) use ($query) {
                return FuzzySearchService::matchesAllTokens($query, [
                    $shop->shop_name,
                    $shop->shop_physical_address,
                    $shop->owner_name,
                ]);
            })
            ->map(fn (Shop $shop) => [
                'shop' => $shop,
                'score' => FuzzySearchService::queryScore($query, [
                    $shop->shop_name,
                    $shop->shop_physical_address,
                    $shop->owner_name,
                ]),
            ])
            ->sortByDesc(fn (array $entry) => [$entry['score'], $entry['shop']->shop_name])
            ->take(20)
            ->map(fn (array $entry) => $entry['shop']);

        return response()->json(ShopResource::collection($matches->values()));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        // A shop is created during registration, in the same transaction as its
        // owner. This route stays for admin/tooling, but it must not hand a
        // second shop to somebody who already belongs to one: `users.shop_id`
        // is a single FK, so a second shop would be ownerless and unreachable.
        if ($user->shop_id !== null) {
            return response()->json([
                'message' => 'You already belong to a shop.',
            ], 403);
        }

        $data = $request->validate([
            'logoUrl' => ['nullable', 'string'],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['nullable', 'string'],
            'physicalAddress' => ['nullable', 'string'],
            'ownerInformation' => ['nullable', 'array'],
            'ownerInformation.name' => ['nullable', 'string'],
            'ownerInformation.email' => ['nullable', 'email'],
            'ownerInformation.phone' => ['nullable', 'string'],
        ]);

        $shop = Shop::create([
            'shop_image' => $data['logoUrl'] ?? null,
            'shop_name' => $data['name'],
            'shop_type' => $data['type'] ?? null,
            'shop_physical_address' => $data['physicalAddress'] ?? null,
            'owner_name' => $data['ownerInformation']['name'] ?? null,
            'owner_email' => $data['ownerInformation']['email'] ?? null,
            'owner_phone' => $data['ownerInformation']['phone'] ?? null,
        ]);

        // Whoever creates the shop owns it, exactly as on the registration
        // path. Without this the shop would exist with no owner and nobody
        // could ever edit it.
        $shop->update(['owner_user_id' => $user->id]);
        $user->update([
            'shop_id' => $shop->id,
            'role' => \App\Enums\UserRole::OWNER->value,
            'status' => \App\Enums\MembershipStatus::ACTIVE->value,
        ]);

        return response()->json(new ShopResource($shop->fresh()), 201);
    }

    public function show(Request $request, Shop $shop): JsonResponse
    {
        $this->abortUnlessOwnShop($request, $shop);

        return response()->json(new ShopResource($shop));
    }

    public function update(Request $request, Shop $shop): JsonResponse
    {
        $this->abortUnlessOwnShop($request, $shop);

        if ((int) $shop->owner_user_id !== (int) $request->user()->id) {
            return response()->json(['message' => 'Only the shop owner can update shop data.'], 403);
        }

        $data = $request->validate([
            'logoUrl' => ['nullable', 'string'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'type' => ['nullable', 'string'],
            'physicalAddress' => ['nullable', 'string'],
            'ownerInformation' => ['nullable', 'array'],
            'ownerInformation.name' => ['nullable', 'string'],
            'ownerInformation.email' => ['nullable', 'email'],
            'ownerInformation.phone' => ['nullable', 'string'],
        ]);

        $shop->update([
            'shop_image' => $data['logoUrl'] ?? $shop->shop_image,
            'shop_name' => $data['name'] ?? $shop->shop_name,
            'shop_type' => $data['type'] ?? $shop->shop_type,
            'shop_physical_address' => $data['physicalAddress'] ?? $shop->shop_physical_address,
            'owner_name' => $data['ownerInformation']['name'] ?? $shop->owner_name,
            'owner_email' => $data['ownerInformation']['email'] ?? $shop->owner_email,
            'owner_phone' => $data['ownerInformation']['phone'] ?? $shop->owner_phone,
        ]);

        return response()->json(new ShopResource($shop));
    }

    public function destroy(Request $request, Shop $shop): JsonResponse
    {
        $this->abortUnlessOwnShop($request, $shop);

        if ((int) $shop->owner_user_id !== (int) $request->user()->id) {
            return response()->json(['message' => 'Only the shop owner can delete the shop.'], 403);
        }

        $shop->delete();

        return response()->json(['message' => 'Shop deleted successfully.']);
    }

    /**
     * Every route that takes a `{shop}` must answer only for the caller's own
     * shop. 404 rather than 403: a 403 would confirm that a shop with that id
     * exists, which the public directory does not need to leak any further.
     */
    private function abortUnlessOwnShop(Request $request, Shop $shop): void
    {
        abort_unless(
            $request->user() !== null
                && (int) $request->user()->shop_id === (int) $shop->id,
            404
        );
    }
}
