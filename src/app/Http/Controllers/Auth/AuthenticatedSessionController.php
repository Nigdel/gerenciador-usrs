<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        // `dp` no tiene dashboard: su destino es el listado de gestores. La
        // URL a la que iba antes de iniciar sesión solo se respeta si no es
        // el dashboard; si lo es, esa página le daría 403 al aterrizar.
        $destino = route('dashboard', absolute: false);

        if ($request->user()?->isDp()) {
            $destino = route('gestor-users.index', absolute: false);

            $intended = $request->session()->pull('url.intended');

            if (is_string($intended) && $intended !== '' && ! str_contains($intended, '/dashboard')) {
                return redirect()->to($intended);
            }

            return redirect()->to($destino);
        }

        return redirect()->intended($destino);
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
