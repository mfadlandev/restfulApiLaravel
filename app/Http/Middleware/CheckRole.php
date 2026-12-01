<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckRole
{
    public function handle(
        Request $request,
        Closure $next,
        string ...$roles
    ): Response {
        // Pastikan user sudah login
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated',
            ], 401);
        }

        // Ambil nama role user
        $userRole = $user->role->name ?? null;

        // Periksa apakah role sesuai
        if (!$userRole || !in_array($userRole, $roles)) {
            return response()->json([
                'message' => 'Forbidden',
                'user_role' => $userRole,
                'allowed_roles' => $roles,
            ], 403);
        }

        return $next($request);
    }
}
