<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Verifikasi token Google reCAPTCHA v2.
     */
    private function verifyRecaptcha(string $token): void
    {
        $secret = config('services.recaptcha.secret_key') ?: env('RECAPTCHA_SECRET_KEY');

        if (empty($secret)) {
            return;
        }

        $response = Http::asForm()->post('https://www.google.com/recaptcha/api/siteverify', [
            'secret' => $secret,
            'response' => $token,
        ]);

        if (!$response->successful() || !($response->json('success') === true)) {
            throw ValidationException::withMessages([
                'captcha_token' => ['Verifikasi reCAPTCHA gagal. Silakan centang ulang kotak keamanan.'],
            ]);
        }
    }

    /**
     * Registrasi akun baru (Participant / Organizer).
     */
    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:150|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
            'role_id' => 'nullable|integer|in:2,3',
            'captcha_token' => 'nullable|string',
        ]);

        if (!empty($validated['captcha_token'])) {
            $this->verifyRecaptcha($validated['captcha_token']);
        }

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role_id' => $validated['role_id'] ?? 3, // Default: Participant
        ]);

        if (method_exists($user, 'role')) {
            $user->load('role');
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Registrasi berhasil.',
            'token' => $token,
            'user' => $user,
        ], 201);
    }

    /**
     * Login dan terbitkan token Sanctum.
     */
    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'captcha_token' => 'required|string',
        ]);

        $this->verifyRecaptcha($validated['captcha_token']);

        $user = User::where('email', $validated['email'])->first();

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Email atau password yang Anda masukkan salah.'],
            ]);
        }

        if (method_exists($user, 'role')) {
            $user->load('role');
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Login berhasil.',
            'token' => $token,
            'user' => $user,
        ]);
    }

    /**
     * Logout & hapus token aktif saat ini.
     */
    public function logout(Request $request)
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json([
            'message' => 'Logout berhasil.',
        ]);
    }

    /**
     * Ambil data profil akun yang sedang login.
     */
    public function profile(Request $request)
    {
        $user = $request->user();

        if ($user && method_exists($user, 'role')) {
            $user->load('role');
        }

        return response()->json($user);
    }

    /**
     * Perbarui nama dan email akun yang sedang login.
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'email' => [
                'required',
                'email',
                'max:150',
                Rule::unique('users', 'email')->ignore($user->user_id, 'user_id'),
            ],
        ]);

        $user->update($validated);

        $freshUser = $user->fresh();
        if (method_exists($freshUser, 'role')) {
            $freshUser->load('role');
        }

        return response()->json([
            'message' => 'Profil berhasil diperbarui.',
            'user' => $freshUser,
        ]);
    }

    /**
     * Ubah password akun yang sedang login.
     */
    public function updatePassword(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        if (!Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'message' => 'Password saat ini tidak sesuai.',
            ], 422);
        }

        $user->update([
            'password' => Hash::make($request->password),
        ]);

        return response()->json([
            'message' => 'Password berhasil diubah.',
        ]);
    }
}