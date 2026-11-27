<?php

namespace App\Http\Controllers;

use App\Enums\MembershipStatus;
use App\Enums\UserRole;
use App\Http\Requests\ApproveUserRequest;
use App\Http\Resources\ShopResource;
use App\Http\Resources\UserResource;
use App\Models\FcmToken;
use App\Models\Shop;
use App\Models\User;
use App\Services\AdminDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    public function __construct(
        private readonly AdminDashboardService $dashboardService,
    ) {}

    // ── Dashboard ──

    public function dashboard(): JsonResponse
    {
        return response()->json($this->dashboardService->getStats());
    }

    public function salesChart(Request $request): JsonResponse
    {
        $days = $request->integer('days', 7);
        return response()->json($this->dashboardService->getSalesChart($days));
    }

    public function topProducts(Request $request): JsonResponse
    {
        $limit = $request->integer('limit', 10);
        return response()->json($this->dashboardService->getTopProducts($limit));
    }

    // ── Shops ──

    public function shops(Request $request): JsonResponse
    {
        $query = Shop::withCount('users');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('shop_name', 'like', "%{$search}%")
                  ->orWhere('owner_name', 'like', "%{$search}%")
                  ->orWhere('owner_email', 'like', "%{$search}%");
            });
        }

        if ($request->filled('type')) {
            $query->where('shop_type', $request->input('type'));
        }

        if ($request->filled('active')) {
            $query->where('is_active', $request->boolean('active'));
        }

        $perPage = $request->integer('per_page', 20);
        $shops = $query->orderByDesc('id')->paginate($perPage);

        return response()->json([
            'shops' => $shops->getCollection()->map(fn ($shop) => [
                'id' => (string) $shop->id,
                'shopName' => $shop->shop_name,
                'shopType' => $shop->shop_type,
                'shopImage' => $shop->shop_image,
                'shopPhysicalAddress' => $shop->shop_physical_address,
                'ownerName' => $shop->owner_name,
                'ownerEmail' => $shop->owner_email,
                'ownerPhone' => $shop->owner_phone,
                'isActive' => $shop->is_active,
                'usersCount' => $shop->users_count,
                'createdAt' => $shop->created_at->toIso8601String(),
            ]),
            'pagination' => [
                'total' => $shops->total(),
                'per_page' => $shops->perPage(),
                'current_page' => $shops->currentPage(),
                'last_page' => $shops->lastPage(),
            ],
        ]);
    }

    public function toggleShopActive(Shop $shop): JsonResponse
    {
        $shop->update(['is_active' => ! $shop->is_active]);

        return response()->json(new ShopResource($shop->fresh()));
    }

    public function destroyShop(Shop $shop): JsonResponse
    {
        $shop->users()->update(['shop_id' => null]);
        $shop->delete();

        return $this->deleted();
    }

    // ── Users ──

    public function users(Request $request): JsonResponse
    {
        $query = User::with('shop');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        if ($request->filled('role')) {
            $query->where('role', $request->input('role'));
        }

        if ($request->filled('active')) {
            $query->where('active_status', $request->boolean('active'));
        }

        if ($request->filled('shop_id')) {
            $query->where('shop_id', $request->input('shop_id'));
        }

        $perPage = $request->integer('per_page', 20);
        $users = $query->orderByDesc('id')->paginate($perPage);

        return response()->json([
            'users' => $users->getCollection()->map(fn ($user) => UserResource::make($user)->resolve($request)),
            'pagination' => [
                'total' => $users->total(),
                'per_page' => $users->perPage(),
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
            ],
        ]);
    }

    public function pendingUsers(): JsonResponse
    {
        $users = User::with('shop')
            ->where('active_status', false)
            ->where('is_verified', true)
            ->orderByDesc('id')
            ->get();

        return response()->json(
            $users->map(fn ($user) => UserResource::make($user)->resolve(request()))
        );
    }

    public function approveUser(ApproveUserRequest $request, User $user): JsonResponse
    {
        $user->update([
            'active_status' => true,
            // A platform admin approving an account also clears the shop-level
            // membership gate, so the member can actually sign in. The shop
            // owner is still the authority for who belongs in their shop; this
            // endpoint is the recovery path when the owner is unreachable.
            'status' => MembershipStatus::ACTIVE->value,
            'shop_id' => $request->input('shop_id'),
        ]);

        return response()->json(UserResource::make($user->fresh()->load('shop'))->resolve($request));
    }

    public function toggleUserActive(User $user): JsonResponse
    {
        $becomingActive = ! $user->active_status;

        $user->update(['active_status' => $becomingActive]);

        // Deactivating has to end the sessions, not just block the next login.
        // Tokens are independent of `active_status`, so flipping the flag on
        // its own leaves a dismissed cashier signed in until the token happens
        // to expire -- which, before tokens carried an expiry, was never.
        if (! $becomingActive) {
            $user->tokens()->delete();
            FcmToken::where('user_id', $user->id)->update(['active' => false]);
        }

        return response()->json(UserResource::make($user->fresh()->load('shop'))->resolve(request()));
    }

    /**
     * Revoke every session belonging to a user, on request.
     *
     * The counterpart to a lost handset: the account is fine, the device is
     * not, and the token has to die without touching the user's access.
     */
    public function revokeUserSessions(User $user): JsonResponse
    {
        $revoked = $user->tokens()->delete();
        FcmToken::where('user_id', $user->id)->update(['active' => false]);

        return response()->json([
            'message' => 'Revoked all active sessions for this user.',
            'revoked' => $revoked,
        ]);
    }

    public function updateUserRole(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'role' => ['required', Rule::enum(UserRole::class)],
        ]);

        $role = UserRole::from($data['role']);

        // Shop ownership is not a role an admin should be able to hand out from
        // the platform console: it is bound to `shops.owner_user_id`, and
        // setting the string alone would create an "owner" with no shop to own.
        if ($role === UserRole::OWNER) {
            throw ValidationException::withMessages([
                'role' => ['Shop owners are assigned by the shop itself, not from here.'],
            ]);
        }

        // Demoting an admin who is making the request would lock them out of
        // the very screen they are standing on, and an account that can strip
        // its own admin role is a lateral-movement path. Refuse it and let
        // them hand the role to someone else first.
        if ($role !== UserRole::ADMIN && $request->user()->id === $user->id) {
            throw ValidationException::withMessages([
                'role' => ['You cannot remove your own admin access. Ask another admin to do it.'],
            ]);
        }

        $user->update(['role' => $role->value]);

        // Permissions changed, so every session issued under the old role is
        // now carrying the wrong authority. Re-issue is the user's job; the
        // safe default is to end them all.
        $user->tokens()->delete();
        FcmToken::where('user_id', $user->id)->update(['active' => false]);

        return response()->json([
            'message' => 'Role updated. All sessions for this user were revoked.',
            'user' => UserResource::make($user->fresh()->load('shop'))->resolve($request),
        ]);
    }

    public function destroyUser(User $user): JsonResponse
    {
        $user->tokens()->delete();
        FcmToken::where('user_id', $user->id)->delete();
        $user->delete();

        return $this->deleted();
    }
}
