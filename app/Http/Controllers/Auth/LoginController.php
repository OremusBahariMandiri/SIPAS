<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\SsoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class LoginController extends Controller
{
    public function __construct()
    {
        $this->middleware('guest')->except('logout');
        $this->middleware('auth')->only('logout');
    }

    /**
     * Logout lalu kembali ke Portal SSO.
     * Activity log dicatat oleh listener LogSuccessfulLogout.
     */
    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $this->redirectToPortal();
    }

    /**
     * Halaman login lokal dinonaktifkan — aplikasi ini full SSO lewat
     * Portal Oremus Group. GET maupun POST /login (form lama) langsung
     * dilempar ke halaman login Portal.
     */
    public function redirectToPortal()
    {
        $portalLoginUrl = SsoService::portalLoginUrl();

        if ($portalLoginUrl === null) {
            Log::error('SSO_PORTAL_URL / SSO_APP_CODE belum diset di .env aplikasi ini.');

            return response()->view('auth.sso-error', [
                'message' => 'Konfigurasi SSO aplikasi ini belum lengkap. Hubungi administrator.',
                'portalUrl' => null,
            ], 500);
        }

        return redirect()->away($portalLoginUrl);
    }
}
