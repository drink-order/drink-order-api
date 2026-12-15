<?php

namespace App\Http\Controllers;

use App\Models\PhoneOtp;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\TwilioService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class AuthController extends Controller
{
    /** The one answer /register gives to every valid sign-up. */
    public const REGISTERED_MESSAGE = 'Thanks for signing up. Please sign in to continue.';

    protected $twilioService;

    public function __construct(TwilioService $twilioService)
    {
        $this->twilioService = $twilioService;
    }

    /**
     * Login with email/phone and password
     */
    public function login(Request $request)
    {
        // Handle both old format (email field) and new format (email/phone fields)
        $request->validate([
            'email' => 'nullable|string',
            'phone' => 'nullable|string',
            'identifier' => 'nullable|string', // For backward compatibility
            'password' => 'required|string',
            'device_name' => 'nullable|string',
        ]);

        $user = null;

        // Priority: specific email/phone fields, then identifier field
        if ($request->email) {
            // Email login
            $user = User::where('email', $request->email)->first();
        } elseif ($request->phone) {
            // Phone login - normalize the phone number
            $normalizedPhone = $this->normalizePhoneNumber($request->phone);
            
            $user = User::where('phone', $normalizedPhone)->first();
        } elseif ($request->identifier) {
            // Legacy support - check if identifier is email or phone
            $identifier = $request->identifier;
            
            if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
                $user = User::where('email', $identifier)->first();
            } else {
                $normalizedPhone = $this->normalizePhoneNumber($identifier);
                $user = User::where('phone', $normalizedPhone)->first();
            }
        } else {
            throw ValidationException::withMessages([
                'identifier' => ['Email, phone, or identifier is required.'],
            ]);
        }

        // Same answer, and a password hash check either way, whether or not
        // the account exists, so the login form can't be used to find accounts.
        $passwordMatches = Hash::check($request->password, $user?->password ?? self::dummyPasswordHash());

        if (!$user || !$passwordMatches) {
            throw ValidationException::withMessages([
                'identifier' => ['The provided credentials are incorrect.'],
            ]);
        }

        $deviceName = $request->device_name ?? ($request->userAgent() ?? 'unknown');
        $token = $user->createToken($deviceName)->plainTextToken;

        return response()->json([
            'user' => $user,
            'token' => $token
        ]);
    }

    /**
     * A hash to check against when no account matches, so both cases take
     * about the same time.
     */
    private static function dummyPasswordHash(): string
    {
        static $hash;

        return $hash ??= Hash::make(Str::random(32));
    }

    /**
     * Normalize Cambodian phone number to international format
     */
    private function normalizePhoneNumber($phone)
    {
        if (empty($phone)) {
            return $phone;
        }

        // Remove any spaces, dashes, parentheses, or other non-digit characters except +
        $cleaned = preg_replace('/[^\d+]/', '', $phone);
        
        Log::info('Phone normalization - Input: ' . $phone . ', Cleaned: ' . $cleaned);
        
        // If starts with +855, keep as is
        if (str_starts_with($cleaned, '+855')) {
            Log::info('Phone already in +855 format');
            return $cleaned;
        }
        
        // If starts with 855, add +
        if (str_starts_with($cleaned, '855')) {
            $result = '+' . $cleaned;
            Log::info('Added + to 855 format: ' . $result);
            return $result;
        }
        
        // If starts with 0 (Cambodian local format), replace with +855
        if (str_starts_with($cleaned, '0')) {
            $result = '+855' . substr($cleaned, 1);
            Log::info('Converted 0 format to +855: ' . $result);
            return $result;
        }
        
        // If just the number without country code (8-9 digits), add +855
        if (strlen($cleaned) >= 8 && strlen($cleaned) <= 9 && !str_contains($cleaned, '+')) {
            $result = '+855' . $cleaned;
            Log::info('Added +855 to bare number: ' . $result);
            return $result;
        }
        
        Log::info('No normalization applied, returning: ' . $cleaned);
        // Return as is if none of the above patterns match
        return $cleaned;
    }

    /**
     * Register a new user.
     *
     * The answer is the same whether or not the email or phone is already
     * used, so sign-up can't be used to find out who has an account. An
     * account is only created when both are free, and no token is returned:
     * the new user signs in to get one.
     */
    public function register(Request $request)
    {
        $fields = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255',
            'password' => 'required|string|min:8|confirmed',
            'phone' => 'nullable|string|max:20',
        ]);

        $normalizedPhone = empty($fields['phone']) ? null : $this->normalizePhoneNumber($fields['phone']);

        // Hash on every path, so a taken email doesn't answer faster.
        $passwordHash = Hash::make($fields['password']);

        $taken = User::where('email', $fields['email'])
            ->when($normalizedPhone, fn ($query) => $query->orWhere('phone', $normalizedPhone))
            ->exists();

        if (!$taken) {
            try {
                User::create([
                    'name' => $fields['name'],
                    'email' => $fields['email'],
                    'password' => $passwordHash,
                    'phone' => $normalizedPhone,
                    'role' => 'user',
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // Someone registered the same email or phone at the same moment.
            }
        }

        return response()->json([
            'message' => self::REGISTERED_MESSAGE,
        ], 201);
    }

    public function getAllUsers()
    {
        $user = Auth::user();
        
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        
        if ($user->role === 'admin') {
            $users = User::all();
        } elseif ($user->role === 'shop_owner') {
            $users = User::where('role', 'staff')->get();
        } else {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        
        return response()->json($users);
    }

    /**
     * Send OTP for phone authentication
     */
    public function sendOtp(Request $request)
    {
        $request->validate([
            'phone' => 'required|string|max:20',
            'name' => 'required|string|max:255',
        ]);
    
        $phone = $this->normalizePhoneNumber($request->phone);
        $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    
        PhoneOtp::updateOrCreate(
            ['phone' => $phone],
            [
                'otp' => $otp,
                'expires_at' => now()->addMinutes(10),
                'name' => $request->name, // Store the name
            ]
        );
    
        $smsSent = $this->twilioService->sendOTP($phone, $otp);
    
        if (!$smsSent) {
            return response()->json([
                'message' => 'Failed to send OTP. Please try again later.',
            ], 500);
        }
    
        return response()->json([
            'message' => 'OTP sent successfully to your phone'
        ]);
    }

    /**
     * Verify OTP and login or register user
     */
    public function verifyOtp(Request $request)
    {
        $request->validate([
            'phone' => 'required|string|max:20',
            'otp' => 'required|string|max:6',
            'password' => 'nullable|string|min:8', // Add password validation
        ]);

        $phone = $this->normalizePhoneNumber($request->phone);
        $phoneOtp = PhoneOtp::where('phone', $phone)
            ->where('otp', $request->otp)
            ->first();

        if (!$phoneOtp || !$phoneOtp->isValid()) {
            throw ValidationException::withMessages([
                'otp' => ['The provided OTP is invalid or expired.'],
            ]);
        }

        $user = User::where('phone', $phone)->first();

        if (!$user) {
            if (!$phoneOtp->name) {
                return response()->json([
                    'message' => 'New user requires name',
                    'requires_registration' => true
                ], 422);
            }

            // Check if password is provided for new user registration
            if (!$request->password) {
                return response()->json([
                    'message' => 'Password is required for new user registration',
                    'requires_password' => true
                ], 422);
            }

            $uniqueId = uniqid();
            $email = 'phone_user_' . preg_replace('/[^0-9]/', '', $phone) . '_' . $uniqueId . '@example.com';

            $user = User::create([
                'name' => $phoneOtp->name,
                'phone' => $phone,
                'phone_verified_at' => now(),
                'role' => 'user',
                'email' => $email,
                'password' => Hash::make($request->password), // Use provided password!
            ]);
        } else {
            $user->phone_verified_at = now();
            $user->save();
        }

        // Clean up the OTP record
        $phoneOtp->delete();

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'OTP verified successfully',
            'token' => $token,
            'user' => $user
        ]);
    }
    
    /**
     * Redirect to Google OAuth
     */
    public function redirectToGoogle()
    {
        // Create the redirect response but don't return it yet
        $redirectResponse = Socialite::driver('google')->redirect();
        
        // Get the redirect URL from the response
        $redirectUrl = $redirectResponse->getTargetUrl();
        
        // Log the actual URL being sent to Google
        Log::info('Actual Google OAuth URL: ' . $redirectUrl);
        
        // Extract and log just the redirect_uri parameter
        $parsedUrl = parse_url($redirectUrl);
        parse_str($parsedUrl['query'], $queryParams);
        Log::info('Redirect URI parameter sent to Google: ' . ($queryParams['redirect_uri'] ?? 'NOT FOUND'));
        
        return $redirectResponse;
    }

    /**
     * Handle Google callback
     */
    public function handleGoogleCallback()
    {
        try {
            $googleUser = Socialite::driver('google')->user();
            
            $user = User::where('email', $googleUser->email)->first();
            
            if (!$user) {
                $user = User::create([
                    'name' => $googleUser->name,
                    'email' => $googleUser->email,
                    'google_id' => $googleUser->id,
                    'role' => 'user',
                    'password' => Hash::make(Str::random(16)),
                    'email_verified_at' => now(),
                ]);
            } else {
                $user->google_id = $googleUser->id;
                $user->email_verified_at = $user->email_verified_at ?? now();
                $user->save();
            }
            
            $token = $user->createToken('google_auth')->plainTextToken;
            
            // For SPA integration, redirect with token
            return redirect()->away(env('SPA_URL', 'http://localhost:3000') . '/auth/callback?token=' . $token);
            
        } catch (\Exception $e) {
            Log::error('Google OAuth Error: ' . $e->getMessage());
            return redirect()->away(env('SPA_URL', 'http://localhost:3000') . '/auth/callback?error=google_login_failed');
        }
    }

    /**
     * Logout and revoke token
     */
    public function logout(Request $request)
    {
        // Revoke the token that was used to authenticate the current request
        $request->user()->currentAccessToken()->delete();
        
        return response()->json([
            'message' => 'Logged out successfully'
        ]);
    }

    /**
     * Get authenticated user
     */
    public function user(Request $request)
    {
        return response()->json($request->user());
    }

    /**
     * Verify the guest session represented by the current access token.
     */
    public function verifyGuestSession(Request $request)
    {
        $user = $request->user();
        $token = $user->currentAccessToken();

        if (!$user->isGuest() || !$token instanceof \Laravel\Sanctum\PersonalAccessToken ||
            !str_starts_with($token->name, 'session_')) {
            return response()->json(['message' => 'Invalid guest session.'], 403);
        }

        $expirationAbility = collect($token->abilities)->first(
            fn ($ability) => str_starts_with($ability, 'expires_at:')
        );

        if (!$expirationAbility) {
            return response()->json(['message' => 'Invalid guest session.'], 403);
        }

        return response()->json([
            'session_id' => substr($token->name, strlen('session_')),
            'table_number' => $user->table_number,
            'expires_at' => \Carbon\Carbon::createFromTimestamp(
                (int) substr($expirationAbility, strlen('expires_at:'))
            )->toISOString(),
        ]);
    }

/**
     * Handle invitation authentication
     */
    public function handleInvitation(string $token, ?Request $request = null)
    {
        if (!$request) {
            $request = request();
        }

        $invitation = UserInvitation::where('token', $token)
            ->with('user')
            ->first();

        if (!$invitation) {
            return response()->json([
                'message' => 'Invalid invitation link.'
            ], 404);
        }

        if (!$invitation->isValid()) {
            return response()->json([
                'message' => 'This invitation has expired or already been used.'
            ], 400);
        }

        // If it's a GET request, just return invitation info
        if ($request->isMethod('GET')) {
            return response()->json([
                'message' => 'Valid invitation found',
                'restaurant' => $invitation->user->name ?? 'Restaurant',
                'table_number' => $invitation->table_number, // Include table number
                'invitation_valid' => true,
                'expires_at' => $invitation->expires_at,
                'next_step' => $invitation->table_number ? 
                    'Click continue to access Table ' . $invitation->table_number : 
                    'Please provide your table number to continue'
            ]);
        }

        // If it's a POST request, automatically use table number from invitation
        $tableNumber = $invitation->table_number;
        
        // If no table number in invitation, try to get from URL or request as fallback
        if (!$tableNumber) {
            $tableNumber = $request->query('table') ?? $request->input('table_number');
        }

        if (!$tableNumber) {
            return response()->json([
                'message' => 'Table number not found. Please check your invitation link.',
                'requires_table_number' => true
            ], 422);
        }

        // Validate table number format
        if (strlen($tableNumber) > 10) {
            return response()->json([
                'message' => 'Invalid table number format.'
            ], 422);
        }

        // Get or create guest user for this table
        $guestUser = $this->getOrCreateTableGuest($invitation->user_id, $tableNumber);

        // Generate unique session ID
        $sessionId = uniqid('sess_', true);
        $expiresAt = now()->addHours(2); // 2 hours for guest session
        
        // Create token with custom expiration stored in abilities
        $authToken = $guestUser->createToken("session_{$sessionId}", [
            'guest:order',
            'guest:read',
            'expires_at:' . $expiresAt->timestamp
        ])->plainTextToken;

        return response()->json([
            'user' => $guestUser,
            'token' => $authToken,
            'session_id' => $sessionId,
            'table_number' => $guestUser->table_number,
            'expires_at' => $expiresAt->toISOString(),
            'expires_in' => 7200, // 2 hours in seconds
            'message' => 'Session created successfully for Table ' . $tableNumber . '. Multiple users can order from this table.'
        ]);
    }

    private function getOrCreateTableGuest($restaurantUserId, $tableNumber)
    {
        // Find existing guest user for this table
        $guestUser = User::where('role', 'guest')
            ->where('table_number', $tableNumber)
            ->first();

        if (!$guestUser) {
            // Create new guest user for this table
            $guestUser = User::create([
                'name' => "Table {$tableNumber}",
                'email' => "table_{$tableNumber}_" . time() . '@temp.local',
                'password' => Hash::make(Str::random(32)),
                'role' => 'guest',
                'table_number' => $tableNumber,
                'expires_at' => now()->addHours(12), // Table guest account expires in 12 hours
                'email_verified_at' => now(),
            ]);

            Log::info('New table guest user created', [
                'user_id' => $guestUser->id,
                'table_number' => $tableNumber
            ]);
        }

        return $guestUser;
    }
}
