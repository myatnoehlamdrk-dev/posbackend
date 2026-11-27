<?php

namespace App\Http\Controllers;

use App\Enums\MembershipStatus;
use App\Enums\UserRole;
use App\Http\Resources\ShopResource;
use App\Http\Resources\UserResource;
use App\Mail\OtpMail;
use App\Mail\ShopMemberMail;
use App\Mail\ShopOwnerNoticeMail;
use App\Models\FcmToken;
use App\Models\Shop;
use App\Models\User;
use App\Rules\MyanmarNrc;
use App\Services\ImageBudget;
use App\Services\ImgBBService;
use App\Services\LocalUploads;
use App\Services\LoginAttemptService;
use App\Services\OtpService;
use App\Services\TokenToucher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(
        protected LoginAttemptService $loginAttempts,
        protected OtpService $otp,
        protected ImgBBService $imgbb,
    ) {}
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fullName' => ['required', 'string', 'max:255'],
            // Uniqueness is against *active* accounts only. An inactive row
            // (`active_status = 0` -- dismissed staff, or a sign-up that was
            // never approved) no longer owns its address, and treating the
            // email as taken forever would leave that person with no way to
            // sign up again. The inactive row is parked inside the
            // transaction below, so the table's UNIQUE constraint still holds
            // by the time the new account is inserted.
            'email' => [
                'required',
                'email',
                Rule::unique('users', 'email')->where('active_status', true),
            ],
            'password' => ['required', 'string', 'min:6'],
            'phone' => ['nullable', 'string'],
            'social' => ['nullable', 'string'],
            'address' => ['nullable', 'string'],
            // Myanmar NRC, optional but format-checked when present:
            // 12/KHA(N)191445 -- see App\Rules\MyanmarNrc. Persisted
            // normalized (trimmed, uppercased) below.
            'nrc' => ['nullable', 'string', 'max:255', new MyanmarNrc()],
            'billingWay' => ['nullable', 'max:255'],
            'dob' => ['nullable', 'string'],
            'gender' => ['nullable', 'string'],
            'shopId' => ['nullable', 'exists:shops,id'],

            // A registrant has no token yet, so the shop cannot be created
            // through POST /shops -- that route sits behind auth:sanctum and
            // 401s every first-time sign-up. The shop therefore travels with
            // the account and is written in the same transaction as the user,
            // which also keeps a shop from existing without its owner if the
            // user insert fails. `shopId` stays valid for the other order:
            // picking a shop that already exists.
            'shop' => ['nullable', 'array'],
            'shop.name' => ['required_with:shop', 'string', 'max:255'],
            'shop.type' => ['nullable', 'string', 'max:255'],
            'shop.physicalAddress' => ['nullable', 'string', 'max:255'],
            'shop.logoUrl' => ['nullable', 'string', 'max:1024'],
            // Capped only so a runaway payload is refused with a field error
            // instead of vanishing into `post_max_size` (an empty body the
            // validator then reports as "the shop field is required"). The
            // real budget is applied to the bytes by ImageBudget.
            'shop.logoData' => ['nullable', 'string', 'max:8000000'],
            'shop.ownerInformation' => ['nullable', 'array'],
            'shop.ownerInformation.name' => ['nullable', 'string', 'max:255'],
            'shop.ownerInformation.email' => ['nullable', 'email', 'max:255'],
            'shop.ownerInformation.phone' => ['nullable', 'string', 'max:50'],
        ]);

        // `role` is deliberately absent from the validated payload. It used to
        // be accepted from the request and written straight through, which let
        // anyone POST `{"role": "admin"}` at this endpoint and walk into the
        // admin group on their first sign-in. Roles are assigned by the server
        // -- `owner` for whoever creates the shop, `cashier` for a link request
        // until a manager approves it -- and never by the registrant. Installed
        // builds still send a `role` field; it is ignored, not rejected, so
        // they keep working.
        //
        // A sign-up must resolve to a shop: either it creates one (and becomes
        // its owner) or it links to an existing one. Without that rule an
        // account could exist with no shop at all, which every screen then
        // renders as an empty dashboard.
        if (($data['shopId'] ?? null) === null && ! isset($data['shop'])) {
            throw ValidationException::withMessages([
                'shop' => ['Choose the shop you belong to, or create one.'],
            ]);
        }

        // The logo is resolved before the transaction opens: uploading to ImgBB
        // is an outbound HTTP call, and holding a write transaction across it
        // would keep the users and shops tables locked for the length of the
        // round trip -- or for its timeout, if ImgBB is slow.
        $shopLogo = ($data['shopId'] ?? null) === null && isset($data['shop'])
            ? $this->resolveShopLogo($request, $data['shop'])
            : null;

        // First account of a new shop owns it; a link request waits for the
        // owner to approve. The flag exists only as a rollout escape hatch for
        // terminals that have not received the build with the approval screens
        // yet -- with it off, linking behaves as it did before this change.
        $creatingShop = ($data['shopId'] ?? null) === null && isset($data['shop']);
        $approvalRequired = (bool) config('security.membership_approval', true);

        [$user, $shop] = DB::transaction(function () use ($data, $shopLogo, $creatingShop, $approvalRequired) {
            $shop = null;
            $shopId = $data['shopId'] ?? null;

            // Park the inactive account that held this address, if any. The
            // row itself survives intact -- sales, orders and audit logs keep
            // pointing at it -- but its email becomes an undeliverable
            // tombstone, which is what frees the address for the account
            // being created here while `users.email` stays UNIQUE. The random
            // suffix means even re-registering with a tombstoned address
            // cannot collide with the row it once belonged to.
            $inactive = User::query()
                ->where('email', $data['email'])
                ->where('active_status', false)
                ->first();

            if ($inactive !== null) {
                $inactive->update([
                    'email' => sprintf(
                        'deactivated-%d-%s@parked.invalid',
                        $inactive->id,
                        Str::random(6),
                    ),
                ]);
            }

            if ($creatingShop) {
                $shop = Shop::create([
                    'shop_image' => $shopLogo,
                    'shop_name' => $this->uniqueShopName($data['shop']['name']),
                    'shop_type' => $data['shop']['type'] ?? null,
                    'shop_physical_address' => $data['shop']['physicalAddress'] ?? null,
                    'owner_name' => $data['shop']['ownerInformation']['name'] ?? null,
                    'owner_email' => $data['shop']['ownerInformation']['email'] ?? null,
                    'owner_phone' => $data['shop']['ownerInformation']['phone'] ?? null,
                ]);
                $shopId = $shop->id;
            }

            $user = User::create([
                'name' => $data['fullName'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'phone' => $data['phone'] ?? null,
                'social' => $data['social'] ?? null,
                // Server-assigned: the creator owns the shop, a link request
                // starts at the bottom of the ladder. Never read from the body.
                'role' => $creatingShop ? UserRole::OWNER->value : UserRole::CASHIER->value,
                // `status` is the membership state. A creator is immediately a
                // member (subject only to email verification); a link request
                // is pending until the owner or a manager approves it.
                'status' => $creatingShop || ! $approvalRequired
                    ? MembershipStatus::ACTIVE->value
                    : MembershipStatus::PENDING->value,
                'address' => $data['address'] ?? null,
                'nrc_no' => MyanmarNrc::normalize($data['nrc'] ?? null),
                'billing_way' => $data['billingWay'] ?? null,
                'date_of_birth' => $data['dob'] ?? null,
                'gender' => $data['gender'] ?? null,
                'shop_id' => $shopId,
                'is_verified' => false,
            ]);

            // Ownership is this column, not the role string. Written after the
            // user row so the foreign key has something to point at, and inside
            // the same transaction so a failed account insert also removes the
            // shop rather than leaving an ownerless one behind.
            if ($creatingShop) {
                $shop->update(['owner_user_id' => $user->id]);
            }

            return [$user, $shop];
        });

        // Verification code, stored in its own table and confirmed by
        // EmailVerificationController. Previously written to
        // `password_reset_tokens` alongside password-reset codes, so the two
        // flows for one address overwrote each other. Deliberately outside the
        // transaction and caught: a mail provider that cannot be reached must
        // not roll back -- or 500 -- an account that was otherwise created.
        // The client still opens the verify screen, where "Resend" reports a
        // send failure it actually sees instead of leaving a dead form.
        try {
            $this->otp->send(
                $user->email,
                OtpService::VERIFICATION_TABLE,
                new OtpMail(OtpMail::PURPOSE_VERIFICATION),
            );
        } catch (\Throwable $e) {
            Log::warning('Verification OTP failed to send after registration.', [
                'user_id' => $user->id,
                'email' => $user->email,
                'error' => $e->getMessage(),
            ]);
        }

        // Heads-up to the shop's owner address, which belongs to the shop and
        // not to the account: `shop.ownerInformation.email` is a free-typed
        // field, so it may well be somebody else's inbox. If that somebody did
        // not ask to be listed as owner, this notice is the only thing that
        // tells them. It is deliberately a separate mail from the verification
        // code above -- nothing to confirm, nothing that gates the sign-up --
        // so a mail server that cannot be reached is logged and swallowed,
        // exactly like a failed logo upload. The account was already created
        // and must stay created either way.
        if ($shop !== null && filled($shop->owner_email)) {
            try {
                Mail::to($shop->owner_email)->send(new ShopOwnerNoticeMail(
                    shopName: $shop->shop_name,
                    ownerName: $shop->owner_name,
                ));
            } catch (\Throwable $e) {
                Log::warning('Owner notice email failed to send after registration.', [
                    'shop_id' => $shop->id,
                    'owner_email' => $shop->owner_email,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // A link request is visible to the owner in the app; this mail is the
        // nudge for an owner who is not staring at Settings. Addressed to the
        // owning account (`shops.owner_user_id`), not the free-typed
        // `owner_email` field, which may belong to somebody else entirely.
        // Failures are logged and swallowed: the request already exists, and an
        // unreachable mail host must not fail a sign-up.
        if ($user->isPendingMember()) {
            $targetShop = Shop::with('ownerUser')->find($user->shop_id);
            $recipient = $targetShop?->ownerUser?->email ?? $targetShop?->owner_email;

            if (filled($recipient)) {
                try {
                    Mail::to($recipient)->send(new ShopMemberMail(
                        ShopMemberMail::PURPOSE_REQUESTED,
                        (string) ($targetShop?->shop_name ?? ''),
                        $user->name,
                    ));
                } catch (\Throwable $e) {
                    Log::warning('Join request email failed to send to the shop owner.', [
                        'shop_id' => $user->shop_id,
                        'user_id' => $user->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return response()->json([
            'message' => $user->isPendingMember()
                ? 'Registration successful. The shop owner must approve your request before you can sign in.'
                : 'Registration successful. Please verify your email.',
            'email' => $data['email'],
            'id' => (string) $user->id,
            'fullName' => $user->name,
            'shopId' => $user->shop_id !== null ? (string) $user->shop_id : null,
            'membershipStatus' => $user->membershipStatus()->value,
            'requiresApproval' => $user->isPendingMember(),
            'shop' => $shop !== null ? new ShopResource($shop) : null,
        ], 201);

    }

    /**
     * Resolves the shop image from a registration payload.
     *
     * The logo reaches this endpoint as raw base64 because the authenticated
     * `/images` upload cannot be called before the account exists, so this does
     * server-side what that endpoint does. The storage order matches
     * `ImageController::store`: ImgBB first whenever it is the configured
     * store (the default when a key exists), with this server's own disk as
     * the fallback that keeps a sign-up alive when the CDN is unreachable.
     *
     * A failed write of either kind must not fail a sign-up, so the last
     * resort is always the other host -- and if neither takes it, the payload
     * is dropped rather than the account.
     *
     * $request is carried through only so the local path can name the host
     * the sign-up actually arrived on.
     */
    private function resolveShopLogo(Request $request, array $shop): ?string
    {
        $encoded = $shop['logoData'] ?? null;
        if (! is_string($encoded) || $encoded === '') {
            return $shop['logoUrl'] ?? null;
        }

        // Budget the logo before it leaves this machine. Nothing re-encodes a
        // stored image afterwards, and the registration screen sends the camera
        // original -- which is how a 3.4MB shop logo ended up on disk. Bytes
        // the server cannot decode (an HEIC, say) pass through untouched:
        // losing the logo is worse than storing an unoptimised one.
        $decoded = base64_decode($encoded, true);
        if ($decoded !== false && $decoded !== '') {
            $fit = ImageBudget::fit($decoded, 'jpg');

            if ($fit['resized']) {
                Log::info('Registration logo was over the budget; shrinking before upload.', [
                    'was_bytes' => strlen($decoded),
                    'stored' => $fit['stored'],
                ]);
                $encoded = base64_encode($fit['bytes']);
            }
        }

        if ((string) config('services.images.store', 'local') !== 'imgbb') {
            $local = $this->storeLogoLocally($request, $encoded);
            if ($local !== null) {
                return $local;
            }

            Log::warning('Local storage failed for the registration logo; trying ImgBB.');
        }

        try {
            $url = $this->imgbb->upload($encoded, 'shop_logo')['url'] ?? null;
            if (is_string($url) && $url !== '') {
                return $url;
            }

            Log::warning('ImgBB returned no url for the registration logo; falling back to local storage.');
        } catch (\Throwable $e) {
            Log::warning('Registration logo upload to ImgBB failed; falling back to local storage', [
                'error' => $e->getMessage(),
            ]);
        }

        return $this->storeLogoLocally($request, $encoded) ?? $shop['logoUrl'] ?? null;
    }

    /**
     * Writes the decoded logo to `storage/app/uploads` and returns its absolute
     * URL.
     *
     * Returns null rather than throwing when the payload is not usable base64:
     * a logo that cannot be read is not a reason to reject the account.
     */
    private function storeLogoLocally(Request $request, string $encoded): ?string
    {
        $binary = base64_decode($encoded, true);
        if ($binary === false || $binary === '') {
            Log::warning('Registration logo was not valid base64; saving the shop without it.');

            return null;
        }

        $extension = match (true) {
            str_starts_with($binary, "\xFF\xD8") => 'jpg',
            str_starts_with($binary, "\x89PNG") => 'png',
            str_starts_with($binary, 'GIF8') => 'gif',
            str_starts_with($binary, 'RIFF') => 'webp',
            default => 'png',
        };

        // Usually a no-op by now -- `resolveShopLogo` shrinks the payload
        // before it is ever encoded -- but this is the last write to disk, so
        // the budget is asserted here too rather than trusted from upstream.
        $fit = ImageBudget::fit($binary, $extension);
        if ($fit['resized']) {
            Log::info('Registration logo was over the budget; resizing before writing.', [
                'was_bytes' => strlen($binary),
                'stored' => $fit['stored'],
            ]);
            $binary = $fit['bytes'];
            $extension = $fit['ext'];
        }

        try {
            $filename = LocalUploads::store($binary, $extension, 'shop_');
        } catch (\Throwable $e) {
            Log::error('Could not write the registration logo to disk', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        // Absolute: the shop is read back from other devices than the one that
        // signed up, and they cannot resolve a bare `/uploads/...` unless they
        // are talking to this exact host. The Flutter client rewrites a stale
        // host onto its configured origin anyway; this is for every consumer
        // that has no such rule.
        return rtrim($request->getSchemeAndHttpHost(), '/').'/uploads/'.$filename;
    }

    private function uniqueShopName(string $name): string
    {
        $candidate = $name;
        $suffix = 0;

        while (Shop::where('shop_name', $candidate)->exists()) {
            $suffix++;
            $candidate = "{$name}({$suffix})";
        }

        return $candidate;
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            // Names the session so an admin can see which till is signed in and
            // revoke one device without touching the rest.
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $deviceName = $data['device_name'] ?? 'mobile';
        $user = User::where('email', $data['email'])->first();

        // Checked before the password so a locked account cannot be used to
        // work through the remaining guesses. The message names the account
        // as locked, which does confirm it exists -- but `forgot-password` and
        // `register/send-otp` already answer "no such email" plainly, so
        // hiding it here would cost the cashier a support call and buy nothing.
        if ($user && $user->isLockedOut()) {
            $this->loginAttempts->record($request, $user, $data['email'], false, 'locked_out', $deviceName);

            throw ValidationException::withMessages([
                'email' => ["Too many failed attempts. Try again in {$user->lockoutMinutesRemaining()} minute(s)."],
            ]);
        }

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            $this->loginAttempts->registerFailure($user);
            $this->loginAttempts->record($request, $user, $data['email'], false, 'bad_credentials', $deviceName);

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! $user->is_verified) {
            $this->loginAttempts->record($request, $user, $data['email'], false, 'unverified', $deviceName);

            throw ValidationException::withMessages([
                'email' => ['Please verify your email first. Check your inbox for the verification code.'],
            ]);
        }

        // Membership is decided before `active_status`, because a rejection
        // clears both: "your account is inactive, contact the administrator"
        // is the wrong story for somebody whose shop declined them. A member
        // the owner later disabled keeps `status = active`, so they still get
        // the inactive message below.
        //
        // No token is issued here. A pending account must not be able to reach
        // a single shop endpoint, and a token with a "pending" ability would
        // still be a token to protect.
        if (! $user->isActiveMember()) {
            $rejected = $user->membershipStatus() === MembershipStatus::REJECTED;

            // Tokens can only exist here if the account was a member before
            // (or was flipped to pending by hand). Revoke them either way.
            $user->tokens()->delete();
            FcmToken::where('user_id', $user->id)->update(['active' => false]);

            $this->loginAttempts->record(
                $request,
                $user,
                $data['email'],
                false,
                $rejected ? 'membership_rejected' : 'membership_pending',
                $deviceName,
            );

            return response()->json([
                'code' => $rejected ? 'membership_rejected' : 'membership_pending',
                'message' => $rejected
                    ? 'This account was not approved for the shop.'
                    : 'This account is waiting for the shop owner to approve it.',
                'shop' => $user->shop_id === null ? null : [
                    'id' => (string) $user->shop_id,
                    'name' => (string) ($user->shop?->shop_name ?? ''),
                    'ownerName' => (string) ($user->shop?->owner_name ?? ''),
                ],
            ], 403);
        }

        if (! $user->active_status) {
            // Treated exactly like a deactivation: the tokens issued before
            // this moment must die with the account, otherwise a dismissed
            // cashier keeps a working token until it expires on its own.
            if ($user->tokens()->exists()) {
                $user->tokens()->delete();
            }

            $this->loginAttempts->record($request, $user, $data['email'], false, 'inactive', $deviceName);

            throw ValidationException::withMessages([
                'email' => ['Your account is inactive. Please contact administrator for access.'],
            ]);
        }

        $this->loginAttempts->registerSuccess($user, $request);

        $token = $user->createToken(
            $deviceName,
            // `*` keeps every existing endpoint working while making the
            // mechanism explicit. Narrowing this to per-role abilities is the
            // next step, and it needs a migration plan for tokens already
            // issued, because a token minted without the ability would start
            // failing `can()` checks the moment any policy started reading it.
            ['*'],
            now()->addMinutes((int) config('security.token_ttl_minutes')),
        )->plainTextToken;

        $this->loginAttempts->record($request, $user, $data['email'], true, null, $deviceName);

        return response()->json(array_merge(UserResource::make($user)->resolve(request()), [
            'access_token' => $token,
            'token_type' => 'Bearer',
        ]));
    }

    /**
     * Withdraw a pending join request.
     *
     * Deliberately unauthenticated: a pending account cannot log in, so it has
     * no bearer token to present. The email/password pair is the proof, checked
     * with the same hash comparison as login, and the route carries the login
     * throttle so this cannot be used to brute-force an address.
     *
     * Marks the account rejected and inactive, which lets the existing
     * registration logic park the email and free it for a fresh sign-up.
     */
    public function withdrawMembershipRequest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! $user->isPendingMember()) {
            throw ValidationException::withMessages([
                'email' => ['There is no pending shop request for this account.'],
            ]);
        }

        DB::transaction(function () use ($user): void {
            $user->update([
                'status' => MembershipStatus::REJECTED->value,
                'active_status' => false,
            ]);

            $user->tokens()->delete();
            FcmToken::where('user_id', $user->id)->update(['active' => false]);
        });

        return response()->json([
            'message' => 'Your request was withdrawn. You can register again with this email.',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fcm_token' => ['nullable', 'string'],
            'device_id' => ['nullable', 'string'],
        ]);

        if (! empty($validated['fcm_token'])) {
            FcmToken::where('token', $validated['fcm_token'])
                ->update(['active' => false]);
        }

        if (! empty($validated['device_id'])) {
            FcmToken::where('user_id', $request->user()->id)
                ->where('device_id', $validated['device_id'])
                ->update(['active' => false]);
        }

        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out successfully.']);
    }

    /**
     * Revoke every session for the signed-in user, on every device.
     *
     * The ordinary logout only ends the session that made the request, which
     * is the right default but leaves a stolen handset signed in.
     */
    public function logoutAll(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->tokens()->delete();

        FcmToken::where('user_id', $user->id)->update(['active' => false]);

        return response()->json(['message' => 'Signed out of all devices.']);
    }

    /**
     * The caller's live sessions, newest first.
     *
     * `name` is the device label supplied at login and `last_used_at` is
     * Sanctum's own tracking, so this answers "which till is currently
     * signed in to this account" without any extra bookkeeping.
     */
    public function sessions(Request $request): JsonResponse
    {
        return response()->json(
            $request->user()->tokens()
                ->latest('last_used_at')
                ->get(['id', 'name', 'abilities', 'last_used_at', 'created_at', 'expires_at'])
        );
    }

    /**
     * Answer "is this session still valid, and who is it" in one round trip.
     *
     * This is the app's launch-time probe: SplashScreen calls it before
     * deciding whether to go straight to the dashboard or back to sign-in, and
     * a 401 here is what sends the user to the login screen. It therefore also
     * slides the token's expiry, so opening the app is what keeps the session
     * alive -- see TokenToucher.
     */
    public function me(Request $request): JsonResponse
    {
        TokenToucher::touch($request);

        return response()->json(UserResource::make($request->user()->load('shop')));
    }
}
