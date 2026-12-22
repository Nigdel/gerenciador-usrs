<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * El personal `dp` (Departamento Pessoal) no usa la API con tokens.
 *
 * Las rutas de `api.php` se autorizan por abilities del token y no por el
 * rol de su dueño, así que sin esta guarda un token emitido para un usuario
 * `dp` —o emitido antes de asignarle ese rol— funcionaría igual que
 * cualquiera. Va después de `auth:sanctum`, cuando el usuario ya está
 * resuelto.
 */
class DenyDpApiAccess
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->user()?->isDp(), 403);

        return $next($request);
    }
}
