<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/** Entrada a la API con token (Sanctum, tabla «tokens_acceso»). 2026-12-08: tabla «usuarios» (nombre, activo). */
class AuthController
{
    public function login(Request $request)
    {
        $d = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $u = User::where('email', mb_strtolower($d['email']))->where('activo', true)->first();
        if (! $u || ! Hash::check($d['password'], $u->password)) {
            return response()->json(['message' => 'Credenciales inválidas.'], 422);
        }
        $u->forceFill(['ultimo_acceso_en' => now()])->save();

        return response()->json(['token' => $u->createToken('plantillas-api')->plainTextToken, 'usuario' => $u->only('id', 'nombre', 'email')]);
    }

    public function me(Request $request)
    {
        return response()->json($request->user()->load('roles.permisos', 'departamentos'));
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->noContent();
    }
}
