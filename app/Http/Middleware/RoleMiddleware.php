<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated. Silakan login terlebih dahulu.',
            ], 401);
        }

        // Pemetaan sesuai RoleSeeder: 1 = Administrator, 2 = Organizer, 3 = Participant, 4 = Checker
        $roleMap = [
            1 => ['admin', 'administrator'],
            2 => ['organizer'],
            3 => ['participant'],
            4 => ['checker'],
        ];

        $allowedForUser = $roleMap[(int)$user->role_id] ?? [];
        $normalizedRoles = array_map(fn (string$r) => strtolower(trim($r)),$roles);

        if (empty(array_intersect($allowedForUser,$normalizedRoles))) {
            return response()->json([
                'message' => 'Akses ditolak. Anda tidak memiliki izin untuk melakukan tindakan ini.',
            ], 403);
        }

        return $next($request);
    }
}