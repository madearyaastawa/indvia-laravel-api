<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    public function index()
    {
        $users = User::with('role')->get();
        return response()->json($users);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:100|unique:users,email',
            'password' => 'required|string|min:8|max:100',
            'role_id' => 'required|exists:roles,role_id',
        ]);

        $user = User::create([
            'name' => trim($validated['name']),
            'email' => strtolower(trim($validated['email'])),
            'password' => Hash::make($validated['password']),
            'role_id' => $validated['role_id'],
        ]);

        return response()->json($user->load('role'), 201);
    }

    public function show(string $id)
    {
        $user = User::with('role')->findOrFail($id);
        return response()->json($user);
    }

    public function update(Request $request, string $id)
    {
        $user = User::with('role')->findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:100',
            'email' => 'sometimes|required|email|max:100|unique:users,email,' . $id . ',user_id',
            'password' => 'sometimes|nullable|string|min:8|max:100',
            'role_id' => 'sometimes|required|exists:roles,role_id',
        ]);

        if (!empty($validated['password'])) {
            $validated['password'] = Hash::make($validated['password']);
        } else {
            unset($validated['password']);
        }

        if (isset($validated['email'])) {
            $validated['email'] = strtolower(trim($validated['email']));
        }

        $user->update($validated);

        return response()->json($user->fresh('role'));
    }

    public function destroy(Request $request, string $id)
    {
        if ((int) $request->user()?->user_id === (int) $id) {
            return response()->json([
                'message' => 'Anda tidak dapat menghapus akun yang sedang digunakan login.',
            ], 422);
        }

        $user = User::find($id);
        if (!$user) {
            return response()->json([
                'message' => 'User not found',
            ], 404);
        }

        try {
            $user->delete();
            return response()->json([
                'message' => 'User deleted successfully',
            ]);
        } catch (QueryException $e) {
            return response()->json([
                'message' => 'Pengguna tidak dapat dihapus karena masih memiliki data acara atau pendaftaran aktif.',
            ], 422);
        }
    }

    /**
     * Statistik global platform & daftar akun untuk Dashboard Administrator.
     */
    public function overview(\Illuminate\Http\Request $request)
    {
        if ((int) $request->user()->role_id !== 1) {
            return response()->json(['message' => 'Akses khusus Administrator.'], 403);
        }

        // Kedaluwarsakan pendaftaran pending > 2 jam sebelum menghitung statistik
        \Illuminate\Support\Facades\DB::table('registrations')
            ->whereIn('status', ['pending', 'pending_payment'])
            ->where('created_at', '<=', now()->subHours(2))
            ->update([
                'status' => 'expired',
                'cancelled_at' => now(),
                'updated_at' => now(),
            ]);

        $totalRevenue = (int) \Illuminate\Support\Facades\DB::table('registrations')
            ->join('events', 'registrations.event_id', '=', 'events.event_id')
            ->whereIn('registrations.status', ['approved', 'paid'])
            ->sum(\Illuminate\Support\Facades\DB::raw('registrations.quantity * events.price'));

        $stats = [
            'total_users' => \Illuminate\Support\Facades\DB::table('users')->where('role_id', 3)->count(),
            'total_organizers' => \Illuminate\Support\Facades\DB::table('users')->where('role_id', 2)->count(),
            'total_events' => \Illuminate\Support\Facades\DB::table('events')->count(),
            'events_by_status' => \Illuminate\Support\Facades\DB::table('events')
                ->select('status', \Illuminate\Support\Facades\DB::raw('count(*) as total'))
                ->groupBy('status')
                ->pluck('total', 'status'),
            'total_tickets_sold' => (int) \Illuminate\Support\Facades\DB::table('registrations')
                ->whereIn('status', ['approved', 'paid'])
                ->sum('quantity'),
            'total_platform_revenue' => $totalRevenue,
        ];

        $accounts = \Illuminate\Support\Facades\DB::table('users')
            ->select(
                'users.user_id',
                'users.name',
                'users.email',
                'users.role_id',
                'users.created_at',
                \Illuminate\Support\Facades\DB::raw('(SELECT COUNT(*) FROM events WHERE events.organizer_id = users.user_id) as events_count'),
                \Illuminate\Support\Facades\DB::raw('(SELECT COUNT(*) FROM registrations WHERE registrations.user_id = users.user_id) as registrations_count')
            )
            ->orderByDesc('users.created_at')
            ->get();

        return response()->json([
            'stats' => $stats,
            'accounts' => $accounts,
        ]);
    }
}