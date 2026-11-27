<?php

namespace App\Http\Controllers;

use App\Enums\MembershipStatus;
use App\Enums\UserRole;
use App\Http\Resources\ShopMemberResource;
use App\Mail\ShopMemberMail;
use App\Models\FcmToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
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
 *  - manager: approve, reject, change/disable/remove cashiers and viewers, but
 *    cannot promote anyone to manager and cannot touch another manager or the
 *    owner.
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
                $q->whereIn('status', [
                    MembershipStatus::ACTIVE->value,
                    MembershipStatus::REJECTED->value,
                ])->orWhereNull('status');
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return response()->json([
            'pending' => ShopMemberResource::collection($pending)->resolve($request),
            'members' => ShopMemberResource::collection($members)->resolve($request),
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
            'role' => ['required', Rule::in(self::ASSIGNABLE_ROLES)],
        ]);

        if (! $user->isPendingMember()) {
            throw ValidationException::withMessages([
                'role' => ['This request is no longer pending.'],
            ]);
        }

        $this->ensureRoleAssignable($actor, $data['role']);

        $user->update([
            'status' => MembershipStatus::ACTIVE->value,
            'role' => $data['role'],
            'active_status' => true,
            // Approving does not touch verification: the member still has to
            // confirm their email before login clears the `is_verified` gate.
        ]);

        // Any token issued before the decision carries the old authority.
        $user->tokens()->delete();

        $this->sendMail(ShopMemberMail::PURPOSE_APPROVED, $user, $data['role']);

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
            'role' => ['sometimes', Rule::in(self::ASSIGNABLE_ROLES)],
            'active_status' => ['sometimes', 'boolean'],
        ]);

        if ($user->isPendingMember()) {
            throw ValidationException::withMessages([
                'user' => ['Approve or decline this request first.'],
            ]);
        }

        $changes = [];

        if (array_key_exists('role', $data)) {
            $this->ensureRoleAssignable($actor, $data['role']);
            $changes['role'] = $data['role'];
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
