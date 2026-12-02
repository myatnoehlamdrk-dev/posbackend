<?php

namespace App\Http\Controllers;

use App\Enums\MembershipStatus;
use App\Models\ShopRole;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The shop's own role catalogue.
 *
 * Only the owner and managers may read or change it. A custom role is a label
 * stored in `users.role`; it does not widen what that account may do, because
 * every permission check still looks for the built-in `owner` / `manager`.
 */
class ShopRoleController extends Controller
{
    /** Built-in names a shop must not shadow with a custom role. */
    private const RESERVED = [
        'owner',
        'admin',
        'manager',
        'cashier',
        'viewer',
    ];

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actorOrFail($request);

        return response()->json([
            'roles' => ShopRole::catalogue($actor->shop_id),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actorOrFail($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'label' => ['nullable', 'string', 'max:60'],
        ]);

        $label = $this->cleanLabel((string) ($data['label'] ?? $data['name']));
        $name = $this->slug($label);

        if ($label === '' || $name === '') {
            throw ValidationException::withMessages([
                'name' => ['Use at least one letter or number.'],
            ]);
        }

        if (in_array($name, self::RESERVED, true)) {
            throw ValidationException::withMessages([
                'name' => ['That name is reserved for a built-in role.'],
            ]);
        }

        $exists = ShopRole::query()
            ->where('shop_id', $actor->shop_id)
            ->where('name', $name)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'name' => ['This role already exists.'],
            ]);
        }

        $role = ShopRole::create([
            'shop_id' => $actor->shop_id,
            'name' => $name,
            'label' => $label,
            'created_by' => $actor->id,
        ]);

        return response()->json($role->toCatalogueArray(), 201);
    }

    public function destroy(Request $request, ShopRole $role): JsonResponse
    {
        $actor = $this->actorOrFail($request);

        // Another shop's role answers 404 so the endpoint cannot be used to
        // probe for role ids elsewhere.
        abort_unless((int) $role->shop_id === (int) $actor->shop_id, 404);

        $inUse = User::query()
            ->where('shop_id', $actor->shop_id)
            ->whereRaw('LOWER(TRIM(role)) = ?', [$role->name])
            // A rejected/removed row keeps its old role as history, but it can
            // no longer sign in, so it must not keep a role undeletable.
            ->where(function ($query): void {
                $query->whereIn('status', [
                    MembershipStatus::ACTIVE->value,
                    MembershipStatus::PENDING->value,
                ])->orWhereNull('status');
            })
            ->exists();

        if ($inUse) {
            throw ValidationException::withMessages([
                'role' => ['Move the members using this role before deleting it.'],
            ]);
        }

        $role->delete();

        return response()->json(['message' => 'Role deleted.']);
    }

    private function actorOrFail(Request $request): User
    {
        $actor = $request->user();

        abort_if($actor === null, 401);
        abort_unless(
            $actor->canApproveMembers(),
            403,
            'Only the shop owner or a manager can manage roles.'
        );
        abort_if(
            $actor->shop_id === null,
            403,
            'Your account is not attached to a shop.'
        );

        return $actor;
    }

    private function cleanLabel(string $raw): string
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', $raw));

        return mb_substr($label, 0, 60, 'UTF-8');
    }

    /**
     * A URL-safe but Unicode-preserving key for `users.role`.
     *
     * `Str::slug()` strips non-Latin scripts, which would turn a Burmese or
     * Thai role name into an empty string. Keeping letters and numbers from any
     * script lets the label the owner typed survive.
     */
    private function slug(string $label): string
    {
        $slug = mb_strtolower($label, 'UTF-8');
        $slug = (string) preg_replace('/[^\p{L}\p{N}_-]+/u', '-', $slug);
        $slug = (string) preg_replace('/-+/', '-', $slug);
        $slug = mb_substr($slug, 0, 50, 'UTF-8');

        return trim($slug, '-_');
    }
}
