<?php

namespace App\Http\Controllers;

use App\Enums\MembershipStatus;
use App\Enums\UserRole;
use App\Http\Resources\ShopMemberResource;
use App\Mail\ShopMemberMail;
use App\Models\Category;
use App\Models\FcmToken;
use App\Models\Package;
use App\Models\Product;
use App\Models\ShopRole;
use App\Models\User;
use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Membership management for the signed-in user's own shop.
 *
 * The shop is always resolved from the actor's `shop_id`, never from the route
 * or the body. A member row belonging to another shop answers 404 rather than
 * 403 so the endpoint cannot be used to confirm that a user id exists somewhere
 * else.
 *
 * Who may do what:
 *  - owner: approve, reject, change roles, disable, remove, assign manager;
 *  - manager: approve, reject, change/disable/remove cashiers, viewers and
 *    custom-role members, but cannot promote anyone to manager and cannot
 *    touch another manager or the owner.
 *
 * Custom roles (see ShopRoleController) are labels. They are assignable here
 * but never satisfy `canApproveMembers()`, so they grant no team authority.
 */
class ShopMemberController extends Controller
{
    private const ASSIGNABLE_ROLES = [
        UserRole::MANAGER->value,
        UserRole::CASHIER->value,
        UserRole::VIEWER->value,
    ];

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actorOrFail($request);

        $query = User::query()->where('shop_id', $actor->shop_id);

        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($like): void {
                $q->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like);
            });
        }

        $pending = (clone $query)
            ->where('status', MembershipStatus::PENDING->value)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $members = (clone $query)
            ->where(function ($q): void {
                $q->where('status', MembershipStatus::ACTIVE->value)
                    ->orWhereNull('status');
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return response()->json([
            'pending' => ShopMemberResource::collection($pending)->resolve($request),
            'members' => ShopMemberResource::collection($members)->resolve($request),
            // Sent with the list so the screen can render its role pickers in
            // the same round trip as the members.
            'roles' => ShopRole::catalogue($actor->shop_id),
            'counts' => [
                'pending' => $pending->count(),
                'active' => $members
                    ->filter(fn (User $user) => $user->isActiveMember())
                    ->count(),
            ],
        ]);
    }

    public function approve(Request $request, User $user): JsonResponse
    {
        $actor = $this->actorOrFail($request);
        $user = $this->memberOrFail($actor, $user);
        $this->ensureTargetManageable($actor, $user);

        $data = $request->validate([
            'role' => ['required', 'string', 'max:60'],
        ]);

        if (! $user->isPendingMember()) {
            throw ValidationException::withMessages([
                'role' => ['This request is no longer pending.'],
            ]);
        }

        $role = $this->resolveAssignableRole($actor, $data['role']);

        $user->update([
            'status' => MembershipStatus::ACTIVE->value,
            'role' => $role,
            'active_status' => true,
            // Approving does not touch verification: the member still has to
            // confirm their email before login clears the `is_verified` gate.
        ]);

        // Any token issued before the decision carries the old authority.
        $user->tokens()->delete();

        $this->sendMail(ShopMemberMail::PURPOSE_APPROVED, $user, $role);

        return response()->json(
            (new ShopMemberResource($user->fresh()))->resolve($request)
        );
    }

    public function reject(Request $request, User $user): JsonResponse
    {
        $actor = $this->actorOrFail($request);
        $user = $this->memberOrFail($actor, $user);
        $this->ensureTargetManageable($actor, $user);

        if (! $user->isPendingMember()) {
            throw ValidationException::withMessages([
                'user' => ['This request is no longer pending.'],
            ]);
        }

        $this->deactivate($user, MembershipStatus::REJECTED);
        $this->sendMail(ShopMemberMail::PURPOSE_REJECTED, $user, null);

        return response()->json(['message' => 'Request declined.']);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $actor = $this->actorOrFail($request);
        $user = $this->memberOrFail($actor, $user);
        $this->ensureTargetManageable($actor, $user);

        $data = $request->validate([
            'role' => ['sometimes', 'string', 'max:60'],
            'active_status' => ['sometimes', 'boolean'],
        ]);

        if ($user->isPendingMember()) {
            throw ValidationException::withMessages([
                'user' => ['Approve or decline this request first.'],
            ]);
        }

        $changes = [];

        if (array_key_exists('role', $data)) {
            $changes['role'] = $this->resolveAssignableRole($actor, $data['role']);
        }

        if (array_key_exists('active_status', $data)) {
            $changes['active_status'] = (bool) $data['active_status'];
        }

        if ($changes === []) {
            throw ValidationException::withMessages([
                'user' => ['Nothing to change.'],
            ]);
        }

        $user->update($changes);

        // A role or access change invalidates the sessions issued under the old
        // one. Re-issuing is the member's job, by signing in again.
        $user->tokens()->delete();
        if (($changes['active_status'] ?? true) === false) {
            FcmToken::where('user_id', $user->id)->update(['active' => false]);
        }

        return response()->json(
            (new ShopMemberResource($user->fresh()))->resolve($request)
        );
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        $actor = $this->actorOrFail($request);
        $user = $this->memberOrFail($actor, $user);
        $this->ensureTargetManageable($actor, $user);

        // The member's private ("self") categories and their packages belong to
        // them alone, so they must not linger in the dashboard after the account
        // is removed. Detach the products first: without a package they fall
        // into the "Uncategorized" bucket, which the shop-wide product scope
        // already exposes to every member (and therefore to quick sale).
        $privateCategoryIds = Category::query()
            ->where('user_id', $user->id)
            ->whereHas('inventory', fn ($q) => $q->where('type', 'self'))
            ->pluck('id');

        if ($privateCategoryIds->isNotEmpty()) {
            $privatePackageIds = Package::query()
                ->whereIn('category_id', $privateCategoryIds)
                ->pluck('id');

            if ($privatePackageIds->isNotEmpty()) {
                Product::query()
                    ->whereIn('package_id', $privatePackageIds)
                    ->update([
                        'package_id' => null,
                        'created_by' => $actor->id,
                    ]);

                Package::query()
                    ->whereIn('id', $privatePackageIds)
                    ->update(['active' => false]);
            }

            Category::query()
                ->whereIn('id', $privateCategoryIds)
                ->update(['active' => false]);
        }

        // Re-attribute every remaining product the member created to the actor
        // so the orphan scope keeps resolving it to this shop even after the
        // removed account is eventually deleted.
        Product::query()
            ->where('created_by', $user->id)
            ->update(['created_by' => $actor->id]);

        // These are bulk query updates, so no model events fire to invalidate
        // the dashboard's cached category/package/product counts.
        DashboardService::bust();

        $this->deactivate($user, MembershipStatus::REJECTED);

        return response()->json(['message' => 'Member removed.']);
    }

    private function actorOrFail(Request $request): User
    {
        $actor = $request->user();

        abort_if($actor === null, 401);
        abort_unless(
            $actor->canApproveMembers(),
            403,
            'Only the shop owner or a manager can manage team members.'
        );
        abort_if(
            $actor->shop_id === null,
            403,
            'Your account is not attached to a shop.'
        );

        return $actor;
    }

    /**
     * The target must be in the actor's shop, and must not be the actor or the
     * shop's owner.
     */
    private function memberOrFail(User $actor, User $target): User
    {
        abort_unless((int) $target->shop_id === (int) $actor->shop_id, 404);
        abort_if((int) $target->id === (int) $actor->id, 403, 'You cannot change your own membership here.');

        $ownerId = (int) ($actor->shop?->owner_user_id ?? 0);
        abort_if(
            $target->isShopOwner() || ($ownerId !== 0 && (int) $target->id === $ownerId),
            403,
            'The shop owner cannot be changed here.'
        );

        return $target;
    }

    private function ensureTargetManageable(User $actor, User $target): void
    {
        if ($actor->isShopOwner()) {
            return;
        }

        abort_if(
            strtolower(trim((string) $target->role)) === UserRole::MANAGER->value,
            403,
            'Only the shop owner can manage a manager.'
        );
    }

    private function ensureRoleAssignable(User $actor, string $role): void
    {
        if ($role === UserRole::MANAGER->value) {
            abort_unless(
                $actor->isShopOwner(),
                403,
                'Only the shop owner can assign the manager role.'
            );
        }
    }

    /**
     * Accept a built-in assignable role or one the actor's shop defined.
     *
     * Custom roles carry no extra authority; they are only a label on the
     * member. Keeping this check per shop also stops a request from assigning
     * a role that exists in a different shop.
     */
    private function resolveAssignableRole(User $actor, string $raw): string
    {
        $role = strtolower(trim($raw));

        if (in_array($role, self::ASSIGNABLE_ROLES, true)) {
            $this->ensureRoleAssignable($actor, $role);

            return $role;
        }

        $exists = ShopRole::query()
            ->where('shop_id', $actor->shop_id)
            ->where('name', $role)
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'role' => ['Choose a role that belongs to this shop.'],
            ]);
        }

        return $role;
    }

    private function deactivate(User $user, MembershipStatus $status): void
    {
        $user->update([
            'status' => $status->value,
            'active_status' => false,
        ]);

        $user->tokens()->delete();
        FcmToken::where('user_id', $user->id)->update(['active' => false]);
    }

    private function sendMail(string $purpose, User $user, ?string $role): void
    {
        try {
            Mail::to($user->email)->send(new ShopMemberMail(
                $purpose,
                (string) ($user->shop?->shop_name ?? ''),
                $user->name,
                $role,
            ));
        } catch (\Throwable $e) {
            // The membership change is already committed; a mail host that is
            // down must not turn a successful approval into a 500.
            Log::warning('Shop membership mail failed to send.', [
                'purpose' => $purpose,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
