<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $user = \App\Models\User::where('email', $request->email)->first();

        if ($user && ! $user->isBlocked()) {
            Password::sendResetLink($request->only('email'));
        }

        // Même réponse que le compte existe ou non : on ne révèle pas les emails inscrits
        return back()->with('status', 'Si un compte existe avec cet email, un lien sécurisé pour réinitialiser votre mot de passe vient d\'être envoyé. Vérifiez votre boîte de réception (et les spams).');
    }
}
