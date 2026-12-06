<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\AvatarService;
use App\Services\SecurityAuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class ComplianceController extends Controller
{
    public function __construct(
        private readonly AvatarService $avatarService,
        private readonly SecurityAuditService $audit,
    ) {}

    public function privacy(): View
    {
        return view('compliance.privacy');
    }

    public function terms(): View
    {
        return view('compliance.terms');
    }

    public function showDeleteAccount(): View
    {
        return view('compliance.delete_account');
    }

    public function processDeleteAccount(Request $request): RedirectResponse
    {
        $correo = strtolower(trim((string) $request->input('correo', '')));
        $password = (string) $request->input('password', '');

        if (! filter_var($correo, FILTER_VALIDATE_EMAIL) || $password === '') {
            return back()->withErrors(['error' => 'Ingresa tu correo y contraseña válidos.']);
        }

        $user = DB::table('usuarios')->where('correo', $correo)->first(['id', 'password_hash', 'foto_perfil']);
        if (! $user || ! Hash::check($password, $user->password_hash)) {
            return back()->withErrors(['error' => 'Correo o contraseña incorrectos.']);
        }

        $this->avatarService->deleteIfLocal($user->foto_perfil);

        DB::transaction(function () use ($user) {
            DB::table('aura_fox_mascotas')->where('user_id', $user->id)->delete();
            DB::table('tokens_api')->where('usuario_id', $user->id)->delete();
            DB::table('password_reset_codes')->where('usuario_id', $user->id)->delete();
            DB::table('usuarios')->where('id', $user->id)->delete();
        });

        $this->audit->log('cuenta_eliminada_web', null, ['usuario_id_eliminado' => (int) $user->id], $request);

        return back()->with('success', 'Tu cuenta y todos tus datos asociados en Aura han sido eliminados permanentemente.');
    }
}
